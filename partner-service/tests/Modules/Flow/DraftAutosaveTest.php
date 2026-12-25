<?php

namespace Tests\Modules\Flow;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** 入驻申请：自动保存草稿、两人同时填、被驳回后的说明、协议阅读剩余秒数 */
class DraftAutosaveTest extends FlowTestCase
{
    private function join(int $company = self::CO): string
    {
        $mid = (int) $this->co('POST', 'memberships', ['role_type_code' => 'PARTNER', 'plan_code' => 'PT_BASIC'], $company)->assertStatus(201)->json('data.membership.id');

        return (string) DB::table('pf_instances')->where('membership_id', $mid)->value('instance_no');
    }

    private function draft(string $no, array $values, int $rev, ?string $client = 'page-a', int $user = 10, string $role = 'super_admin'): TestResponse
    {
        return $this->co('PUT', "flow/applications/{$no}/nodes/{$this->currentRun($no)->id}/draft", ['data' => ['values' => $values], 'rev' => $rev, 'client_id' => $client], self::CO, $user, $role);
    }

    private function page(string $no): array
    {
        return $this->co('GET', "flow/applications/{$no}/nodes/{$this->currentRun($no)->id}")->assertOk()->json('data');
    }

    private function toReview(string $no): void
    {
        $this->submitCurrent($no, ['values' => ['industries' => ['制造业'], 'regions' => '杭州', 'team_size' => 5]])->assertOk();
        DB::table('pf_node_runs')->where('id', $this->currentRun($no)->id)->update(['entered_at' => now()->subMinute()]);
        $this->submitCurrent($no, ['checked' => ['truthful'], 'agreement_accepted' => true])->assertOk();
    }

    public function test_draft_is_read_back_without_internal_marks(): void
    {
        $no = $this->join();
        $r = $this->draft($no, ['regions' => '杭州'], 0)->assertOk()->json('data');
        $this->assertSame(1, $r['rev']);
        $this->assertNotEmpty($r['saved_at']);
        $p = $this->page($no);
        $this->assertSame(['values' => ['regions' => '杭州']], $p['draft']);
        $this->assertSame($r['saved_at'], $p['draft_saved_at']);
        $this->assertStringNotContainsString('page-a', json_encode($p));
        $this->assertStringNotContainsString('page-a', $this->co('GET', "flow/applications/{$no}")->assertOk()->getContent());
        $this->assertStringNotContainsString('page-a', $this->adm('GET', "instances/{$no}")->getContent());
    }

    public function test_same_content_does_not_bump_rev_and_events_do_not_pile_up(): void
    {
        $no = $this->join();
        $this->draft($no, ['regions' => '1'], 0)->assertOk();
        $this->draft($no, ['regions' => '1'], 1)->assertOk()->assertJsonPath('data.rev', 1);
        $this->draft($no, ['regions' => '01'], 1)->assertOk()->assertJsonPath('data.rev', 2); // 不能当成一样
        $this->draft($no, ['regions' => '012'], 2)->assertOk();
        $this->assertSame('012', $this->page($no)['draft']['values']['regions']);
        $this->assertSame(1, DB::table('pf_events')->where('event_type', 'draft_saved')->count());
        $this->draft($no, ['regions' => '0123'], 3, 'page-b', 11)->assertOk();
        $this->assertSame(2, DB::table('pf_events')->where('event_type', 'draft_saved')->count(), '换人保存要再记一条');
    }

    public function test_second_editor_never_overwrites_silently(): void
    {
        $no = $this->join();
        $this->draft($no, ['regions' => '甲写的'], 0, 'page-a', 10)->assertOk();
        // 乙打开时版本还是 0：被拒，甲的内容还在；乙的页面标识、换成甲的标识都不行（标识和人一起认）
        foreach (['page-b', 'page-a', null, ''] as $client) {
            $this->draft($no, ['regions' => '乙写的'], 0, $client, 11)->assertStatus(409)->assertJsonPath('data.state', 'STALE_REV')->assertJsonPath('data.current_rev', 1);
        }
        // 同一个人开了两个页面，也不能互相盖
        $this->draft($no, ['regions' => '甲的另一个页面'], 0, 'page-c', 10)->assertStatus(409);
        $this->assertSame('甲写的', $this->page($no)['draft']['values']['regions']);
        // 看过以后用新版本号明确覆盖，可以
        $this->draft($no, ['regions' => '乙写的'], 1, 'page-b', 11)->assertOk()->assertJsonPath('data.rev', 2);
        // 甲接着自动保存：被拒
        $this->draft($no, ['regions' => '甲又写'], 1, 'page-a', 10)->assertStatus(409);
        // 乙还没提交，甲拿旧版本提交也被拒
        $run = $this->currentRun($no);
        $this->co('POST', "flow/applications/{$no}/nodes/{$run->id}/submit", ['data' => ['values' => ['industries' => ['制造业'], 'regions' => '甲', 'team_size' => 1]], 'rev' => 1])->assertStatus(409);
    }

    public function test_resend_after_lost_response_is_accepted_only_for_the_same_page(): void
    {
        $no = $this->join();
        $this->draft($no, ['regions' => '杭'], 0)->assertOk(); // 回包丢了，页面手里还是 0
        $this->draft($no, ['regions' => '杭州'], 0)->assertOk()->assertJsonPath('data.rev', 2);
        $this->draft($no, ['regions' => '杭州'], 0)->assertOk()->assertJsonPath('data.rev', 2);
        $this->assertSame('杭州', $this->page($no)['draft']['values']['regions']);
    }

    public function test_draft_is_refused_for_others_and_after_submit(): void
    {
        $no = $this->join();
        $run = $this->currentRun($no);
        $uri = "flow/applications/{$no}/nodes/{$run->id}/draft";
        $b = ['data' => ['values' => ['regions' => 'x']], 'rev' => 0, 'client_id' => 'p'];
        $this->co('PUT', $uri, $b, self::OTHER)->assertStatus(404);
        $this->co('PUT', $uri, $b, self::CO, 55, 'member')->assertStatus(403);
        DB::table('pt_company_staff')->insert(['company_id' => self::CO, 'user_id' => 56, 'role' => 'FINANCE', 'created_at' => now(), 'updated_at' => now()]);
        $this->co('PUT', $uri, $b, self::CO, 56, 'member')->assertStatus(403);
        $this->submitCurrent($no, ['values' => ['industries' => ['制造业'], 'regions' => '杭州', 'team_size' => 5]])->assertOk();
        $this->co('PUT', $uri, ['rev' => 1] + $b)->assertStatus(409);
        $this->assertSame('杭州', json_decode(DB::table('pf_node_runs')->where('id', $run->id)->value('data'), true)['values']['regions']);
    }

    public function test_file_draft_survives_and_is_submitted(): void
    {
        [, $i] = $this->apply();
        $no = $i->instance_no;
        $this->submitCurrent($no, $this->profileData())->assertOk();
        $run = $this->currentRun($no);
        $this->co('PUT', "flow/applications/{$no}/nodes/{$run->id}/draft", ['data' => $this->filesData(), 'rev' => 0, 'client_id' => 'p'])->assertOk();
        $this->assertSame('f1', $this->page($no)['draft']['slots']['license'][0]['id']);
    }

    public function test_read_countdown_restarts_after_return(): void
    {
        $no = $this->join();
        $this->submitCurrent($no, ['values' => ['industries' => ['制造业'], 'regions' => '杭州', 'team_size' => 5]])->assertOk();
        $s = $this->page($no)['read_remaining_seconds'];
        $this->assertTrue($s >= 8 && $s <= 10, (string) $s);
        DB::table('pf_node_runs')->where('id', $this->currentRun($no)->id)->update(['entered_at' => now()->subSeconds(10)]);
        $this->assertSame(0, $this->page($no)['read_remaining_seconds']);
        $this->submitCurrent($no, ['checked' => ['truthful'], 'agreement_accepted' => true])->assertOk(); // 显示 0 时一定交得上
        $this->review($no, 'return', ['target_node_id' => 'agree', 'comment' => '重签'])->assertOk();
        $this->assertGreaterThanOrEqual(8, $this->page($no)['read_remaining_seconds']);
    }

    public function test_rejection_reason_and_date_are_told_in_advance(): void
    {
        $no = $this->join();
        $this->assertNull($this->co('GET', 'me')->json('data.last_rejection'));
        $this->toReview($no);
        $this->review($no, 'reject', ['comment' => '服务地区和营业执照对不上'])->assertOk();
        $x = $this->co('GET', 'me')->assertOk()->json('data.last_rejection');
        $this->assertSame([$no, 'PARTNER', '服务地区和营业执照对不上', true], [$x['instance_no'], $x['role_type_code'], $x['reason'], $x['cooling']]);
        $this->assertSame(date('Y-m-d', strtotime('+30 days')), substr($x['reapply_at'], 0, 10));
        $this->co('GET', "flow/applications/{$no}")->assertJsonPath('data.reject_comment', '服务地区和营业执照对不上');
        // 普通员工、别家企业看不到原因
        $this->assertArrayNotHasKey('last_rejection', $this->co('GET', 'me', [], self::CO, 55, 'member')->json('data') ?? []);
        $this->assertNull($this->co('GET', 'me', [], self::OTHER)->json('data.last_rejection'));
        // 页面说的日期和真正拦人的是同一个
        $this->co('POST', 'memberships', ['role_type_code' => 'PARTNER', 'plan_code' => 'PT_BASIC'])->assertStatus(409)->assertJsonPath('data.until', $x['reapply_at']);
        DB::table('pf_instances')->where('instance_no', $no)->update(['cooldown_until' => now()->subMinute()]);
        $this->assertFalse($this->co('GET', 'me')->json('data.last_rejection.cooling'));
        $this->join();
        $this->assertNull($this->co('GET', 'me')->json('data.last_rejection'), '重新申请后不再提旧的驳回');
    }
}
