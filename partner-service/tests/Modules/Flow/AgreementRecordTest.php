<?php

namespace Tests\Modules\Flow;

use App\Modules\Flow\Runtime\Engine;
use Illuminate\Support\Facades\DB;

/** 同意协议时，把「当时有没有正文」记进提交记录；没有正文也不拦提交 */
class AgreementRecordTest extends FlowTestCase
{
    /** @return array{0:string, 1:array} 申请单号、协议节点页面 */
    private function toAgreement(array $agreement = []): array
    {
        $mid = (int) $this->co('POST', 'memberships', ['role_type_code' => 'PARTNER', 'plan_code' => 'PT_BASIC'])->assertStatus(201)->json('data.membership.id');
        $i = DB::table('pf_instances')->where('membership_id', $mid)->first();
        if ($agreement !== []) {
            // 每张申请用自己存下的流程快照
            $c = json_decode($i->compiled_snapshot, true);
            foreach ($c['nodes'] as $k => $n) {
                if ($n['type'] === 'self_check') {
                    $c['nodes'][$k]['config']['agreement'] = $agreement + $n['config']['agreement'];
                }
            }
            DB::table('pf_instances')->where('id', $i->id)->update(['compiled_snapshot' => json_encode($c, JSON_UNESCAPED_UNICODE)]);
        }
        $this->submitCurrent($i->instance_no, ['values' => ['industries' => ['制造业'], 'regions' => '杭州', 'team_size' => 5]])->assertOk();
        DB::table('pf_node_runs')->where('id', $this->currentRun($i->instance_no)->id)->update(['entered_at' => now()->subMinute()]);

        return [$i->instance_no, $this->co('GET', "flow/applications/{$i->instance_no}/nodes/{$this->currentRun($i->instance_no)->id}")->assertOk()->json('data')];
    }

    private function accept(string $no, array $more = []): array
    {
        $id = $this->currentRun($no)->id;
        $this->submitCurrent($no, ['checked' => ['truthful'], 'agreement_accepted' => true] + $more)->assertOk();

        return json_decode(DB::table('pf_node_runs')->where('id', $id)->value('data'), true);
    }

    public function test_missing_text_is_recorded_and_does_not_block(): void
    {
        [$no, $page] = $this->toAgreement();
        $this->assertSame('none', $page['agreement_source']);
        // 页面自己传的记录不算数
        $d = $this->accept($no, ['agreement_record' => ['source' => 'content', 'needs_reconfirm' => false]]);
        $this->assertTrue($d['agreement_accepted']);
        $this->assertSame(['none', true, null], [$d['agreement_record']['source'], $d['agreement_record']['needs_reconfirm'], $d['agreement_record']['content_sha256']]);
        $this->assertNotSame('', $d['agreement_record']['title']);
        $this->assertNotEmpty($d['agreement_record']['accepted_at']);
        // 平台审核时看得到
        $this->assertStringContainsString('"needs_reconfirm":true', $this->adm('GET', "instances/{$no}")->assertOk()->getContent());
        // 退回重交：再记一次，照样能交
        $this->review($no, 'return', ['target_node_id' => 'agree', 'comment' => '重签'])->assertOk();
        DB::table('pf_node_runs')->where('id', $this->currentRun($no)->id)->update(['entered_at' => now()->subMinute()]);
        $this->assertTrue($this->accept($no)['agreement_record']['needs_reconfirm']);
    }

    public function test_text_present_is_fingerprinted(): void
    {
        $html = '<p>第一条 测试正文</p>';
        [$no, $page] = $this->toAgreement(['content' => $html]);
        $this->assertSame('content', $page['agreement_source']);
        $r = $this->accept($no)['agreement_record'];
        $this->assertSame(['content', false, hash('sha256', $html)], [$r['source'], $r['needs_reconfirm'], $r['content_sha256']]);
    }

    public function test_source_ignores_empty_markup(): void
    {
        foreach (['' => 'none', '<p><br></p>' => 'none', "<p>&nbsp;\u{200B} </p>" => 'none', '<p>甲</p>' => 'content', '<p><img src="a.png"></p>' => 'content', '0' => 'content'] as $html => $want) {
            $this->assertSame($want, Engine::agreementSource(['content' => (string) $html]), (string) $html);
        }
        $this->assertSame('url', Engine::agreementSource(['content' => '<p></p>', 'url' => 'https://example.com/a']));
        $this->assertSame('none', Engine::agreementSource(['url' => '  ']));
    }
}
