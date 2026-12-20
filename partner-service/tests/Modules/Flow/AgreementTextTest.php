<?php

namespace Tests\Modules\Flow;

use App\Modules\Flow\Support\AgreementText;
use Illuminate\Support\Facades\DB;

/** 协议没有正文时不能让申请人同意；平台补好后在办的申请接着走；「上线准备」列为待办 */
class AgreementTextTest extends FlowTestCase
{
    /** 走到签协议这一步，返回申请编号 */
    private function atAgreement(): string
    {
        $mid = (int) $this->co('POST', 'memberships', ['role_type_code' => 'PARTNER', 'plan_code' => 'PT_BASIC'])->assertStatus(201)->json('data.membership.id');
        $no = DB::table('pf_instances')->where('membership_id', $mid)->value('instance_no');
        $this->submitCurrent($no, ['values' => ['industries' => ['制造业'], 'regions' => '杭州', 'team_size' => 5, 'promotion_plan' => '本地制造业']])->assertOk();
        $this->assertSame('agree', $this->currentRun($no)->node_id);
        DB::table('pf_node_runs')->where('id', $this->currentRun($no)->id)->update(['entered_at' => now()->subMinute()]);

        return $no;
    }

    /** @return array<string, mixed> */
    private function page(string $no): array
    {
        return $this->co('GET', "flow/applications/{$no}")->assertOk()->json('data.current');
    }

    private function card(): array
    {
        return collect($this->getJson('/api/v1/launch', $this->admin())->assertOk()->json('data.items'))->firstWhere('item', 'AGREEMENT');
    }

    public function test_empty_agreement_cannot_be_accepted(): void
    {
        $no = $this->atAgreement();
        $this->assertFalse($this->page($no)['config']['agreement']['ready']);
        $r = $this->submitCurrent($no, ['checked' => ['truthful'], 'agreement_accepted' => true])->assertStatus(422);
        $this->assertStringContainsString('请联系平台', (string) $r->json('message'));
        $this->assertSame('agree', $this->currentRun($no)->node_id);
        $this->assertNull($this->currentRun($no)->data);

        // 只有空标签、空格的正文也算没有
        $this->fillAgreements("<p>&nbsp; <br></p>\u{3000}\n");
        $this->submitCurrent($no, ['checked' => ['truthful'], 'agreement_accepted' => true])->assertStatus(422);
    }

    public function test_running_application_continues_after_platform_publishes_the_text(): void
    {
        $no = $this->atAgreement();
        $this->fillAgreements('<p>第一条 双方权利义务</p>');
        // 实例锁的是发起时的版本：那一版没有正文，用现在生效的
        $a = $this->page($no)['config']['agreement'];
        $this->assertTrue($a['ready']);
        $this->assertSame('<p>第一条 双方权利义务</p>', $a['content']);
        $this->submitCurrent($no, ['checked' => ['truthful'], 'agreement_accepted' => false])->assertStatus(422);
        $this->submitCurrent($no, ['checked' => ['truthful'], 'agreement_accepted' => true])->assertOk();
        $this->assertSame('review', $this->currentRun($no)->node_id);
        $data = json_decode((string) DB::table('pf_node_runs')->where('instance_id', $this->inst($no)->id)->where('node_id', 'agree')->value('data'), true);
        $this->assertSame(1, $data['agreement_flow_version']);
    }

    public function test_instance_keeps_its_own_text_when_it_has_one(): void
    {
        $this->fillAgreements('<p>旧正文</p>');
        $no = $this->atAgreement();
        $this->fillAgreements('<p>新正文</p>');
        $this->assertSame('<p>旧正文</p>', $this->page($no)['config']['agreement']['content']);
    }

    public function test_link_counts_as_text(): void
    {
        $this->assertTrue(AgreementText::ready(['title' => 'x', 'url' => 'https://example.test/a.pdf']));
        foreach ([null, [], ['title' => 'x'], ['url' => 'javascript:alert(1)'], ['content' => '<p></p>', 'url' => ' ']] as $bad) {
            $this->assertFalse(AgreementText::ready($bad));
        }
    }

    public function test_launch_page_lists_missing_agreements(): void
    {
        $c = $this->card();
        $this->assertSame('EMPTY', $c['state']);
        $this->assertStringContainsString('《合作伙伴协议》', $c['message']);
        $this->fillAgreements();
        $this->assertSame('OK', $this->card()['state']);
    }
}
