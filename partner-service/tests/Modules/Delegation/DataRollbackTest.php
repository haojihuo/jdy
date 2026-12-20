<?php

namespace Tests\Modules\Delegation;

use Illuminate\Support\Facades\DB;

/** 数据变更账本与逆序回滚 */
class DataRollbackTest extends DelegationTestCase
{
    private int $id;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->id = $this->accepted();
    }

    private function change(string $op, string $inst, ?array $before, ?array $after, ?string $batch = null): int
    {
        $rid = 'req-'.(++$this->seq);
        $cid = $this->postJson('/api/v1/internal/partner/data-changes', [
            'request_id' => $rid, 'delegation_id' => $this->id, 'user_id' => 61, 'company_id' => 500, 'system_id' => 11, 'column_id' => 101,
            'definition_id' => 5, 'instance_id' => $op === 'create' ? null : $inst, 'op' => $op, 'before' => $before, 'batch_id' => $batch,
        ], $this->internal())->assertOk()->json('data.id');
        $this->putJson("/api/v1/internal/partner/data-changes/$cid", ['status' => 'applied', 'after' => $after, 'instance_id' => $inst, 'http_status' => 200], $this->internal())->assertOk();

        return (int) $cid;
    }

    public function test_rollback_reverts_each_instance_to_earliest_image_in_reverse_order(): void
    {
        $a = str_repeat('a', 24);
        $b = str_repeat('b', 24);
        $c = str_repeat('c', 24);
        $e = str_repeat('e', 24);
        // a：改两次 → 回到最早的前镜像，版本校验用最晚的后镜像
        $this->change('update', $a, ['data' => ['root_values' => ['f' => 1], 'subform_values' => ['s' => []], 'status' => 'submitted', 'updated_at' => 't0']], ['root_values' => ['f' => 2], 'updated_at' => 't1']);
        $this->change('update', $a, ['root_values' => ['f' => 2], 'updated_at' => 't1'], ['root_values' => ['f' => 3], 'updated_at' => 't2']);
        // b：新增 → 撤销新增
        $this->change('create', $b, null, ['root_values' => ['f' => 9], 'updated_at' => 'tb']);
        // c：删除 → 恢复，状态还原成删除前
        $this->change('delete', $c, ['root_values' => ['f' => 5], 'status' => 'draft', 'updated_at' => 'tc'], null);
        // e：新增后又删 → 什么都不用做
        $this->change('create', $e, null, ['updated_at' => 'te']);
        $this->change('delete', $e, ['updated_at' => 'te', 'status' => 'submitted'], null);
        // 失败的写不进回滚
        $failed = $this->postJson('/api/v1/internal/partner/data-changes', ['request_id' => 'rf', 'delegation_id' => $this->id, 'user_id' => 61, 'company_id' => 500, 'definition_id' => 5, 'instance_id' => $a, 'op' => 'update', 'before' => []], $this->internal())->json('data.id');
        $this->putJson("/api/v1/internal/partner/data-changes/$failed", ['status' => 'failed', 'http_status' => 422], $this->internal())->assertOk();

        $this->up = [];
        $res = $this->postJson("/api/v1/partner/delegations/customer/{$this->id}/data-changes/rollback", ['all' => true], $this->gw(500, 50))->assertOk()->json('data');
        $this->assertSame(6, $res['ok']);
        $forms = $this->calls('forms', 'POST', '/api/v1/internal/jdy2/instances/');
        // 逆序：c（restore）→ b（soft-delete）→ a（revert）；e 不调下游
        $this->assertSame(['/api/v1/internal/jdy2/instances/restore', '/api/v1/internal/jdy2/instances/soft-delete', '/api/v1/internal/jdy2/instances/revert'], array_column($forms, 'path'));
        $this->assertSame(['statuses' => [$c => 'draft']], array_intersect_key($forms[0]['body'], ['statuses' => 1]));
        $this->assertSame([$b => 'tb'], $forms[1]['body']['expect_updated_at']);
        $this->assertSame(['f' => 1], $forms[2]['body']['values']);
        $this->assertSame(['s' => []], $forms[2]['body']['subform_values']);
        $this->assertSame('t2', $forms[2]['body']['expect_updated_at']);
        $this->assertSame(500, $forms[2]['body']['company_id']);
        $this->assertSame('test-internal-token', $forms[0]['headers']['partner']);

        // 已回滚的不再回滚（幂等）
        $this->up = [];
        $res2 = $this->postJson("/api/v1/partner/delegations/customer/{$this->id}/data-changes/rollback", ['all' => true], $this->gw(500, 50))->assertOk()->json('data');
        $this->assertSame(0, $res2['ok']);
        $this->assertSame([], $this->calls('forms', 'POST', '/'));
    }

    /** W3 / W4（F §5 第 20 条）：同一实例先改后删 → restore 带上第一次修改前的前镜像（revert），完整恢复，不再记 PARTIAL_RESTORED_ONLY */
    public function test_update_then_delete_restores_with_revert_snapshot(): void
    {
        $a = str_repeat('a', 24);
        $this->change('update', $a, ['root_values' => ['f' => 1], 'subform_values' => ['s' => [['x' => 1]]], 'status' => 'submitted', 'updated_at' => 't0'], ['root_values' => ['f' => 2], 'updated_at' => 't1']);
        $this->change('delete', $a, ['root_values' => ['f' => 2], 'status' => 'draft', 'updated_at' => 't1'], null);
        $this->up = [];
        $res = $this->postJson("/api/v1/partner/delegations/customer/{$this->id}/data-changes/rollback", ['all' => true], $this->gw(500, 50))->assertOk()->json('data');
        $this->assertSame(2, $res['ok']);
        $this->assertSame([], $res['skipped']);
        $forms = $this->calls('forms', 'POST', '/api/v1/internal/jdy2/instances/');
        $this->assertSame(['/api/v1/internal/jdy2/instances/restore'], array_column($forms, 'path'), '只调一次 restore（带 revert），不再单独 revert');
        $this->assertSame([$a => 'draft'], $forms[0]['body']['statuses']);
        $this->assertSame([$a => ['values' => ['f' => 1], 'subform_values' => ['s' => [['x' => 1]]]]], $forms[0]['body']['revert']);
        // revert 进了一次性票据（forms 以票据为准）
        $payload = json_decode((string) DB::table('dlg_rollback_tickets')->orderByDesc('id')->value('payload_json'), true);
        $this->assertSame(['f' => 1], $payload['revert'][$a]['values']);

        // forms 回写失败时回 PARTIAL_RESTORED_ONLY（跳过，不算成功）
        $b = str_repeat('b', 24);
        $this->change('update', $b, ['root_values' => ['f' => 1], 'updated_at' => 't0'], ['root_values' => ['f' => 2], 'updated_at' => 't1'], 'B2');
        $this->change('delete', $b, ['root_values' => ['f' => 2], 'updated_at' => 't1'], null, 'B2');
        $this->formsResult = 'skipped';
        $res2 = $this->postJson("/api/v1/partner/delegations/customer/{$this->id}/data-changes/rollback", ['batch_id' => 'B2'], $this->gw(500, 50))->assertOk()->json('data');
        $this->assertSame(0, $res2['ok']);
        $this->assertNotEmpty($res2['skipped']);
    }

    public function test_conflict_is_skipped_not_overwritten_and_can_retry(): void
    {
        $a = str_repeat('a', 24);
        $this->change('update', $a, ['root_values' => ['f' => 1], 'updated_at' => 't0'], ['root_values' => ['f' => 2], 'updated_at' => 't1'], 'B1');
        $this->formsResult = 'skipped';
        $res = $this->postJson("/api/v1/partner/delegations/customer/{$this->id}/data-changes/rollback", ['batch_id' => 'B1'], $this->gw(500, 50))->assertOk()->json('data');
        $this->assertSame(0, $res['ok']);
        $this->assertSame('CONFLICT', $res['skipped'][0]['reason']);
        $this->assertNull(DB::table('dlg_data_changes')->where('batch_id', 'B1')->value('rolled_back_at'));
    }

    public function test_customer_change_between_partner_edits_is_skipped(): void
    {
        // XB2（RB2 P2-4）：伙伴改（t0→t1）、客户改（t1→t5）、伙伴再删（前镜像 t5）——账本链断了，整组跳过，不抹掉客户的修改
        $a = str_repeat('d', 24);
        $this->change('update', $a, ['root_values' => ['f' => 1], 'updated_at' => 't0'], ['root_values' => ['f' => 2], 'updated_at' => 't1'], 'B3');
        $this->change('delete', $a, ['root_values' => ['f' => 7], 'status' => 'submitted', 'updated_at' => 't5'], null, 'B3');
        // 纯修改路径同理
        $b = str_repeat('e', 24);
        $this->change('update', $b, ['root_values' => ['f' => 1], 'updated_at' => 't0'], ['root_values' => ['f' => 2], 'updated_at' => 't1'], 'B3');
        $this->change('update', $b, ['root_values' => ['f' => 8], 'updated_at' => 't6'], ['root_values' => ['f' => 9], 'updated_at' => 't7'], 'B3');
        $res = $this->postJson("/api/v1/partner/delegations/customer/{$this->id}/data-changes/rollback", ['batch_id' => 'B3'], $this->gw(500, 50))->assertOk()->json('data');
        $this->assertSame(0, $res['ok']);
        $this->assertSame(['CHANGED_BETWEEN'], array_values(array_unique(array_column($res['skipped'], 'reason'))));
        $this->assertSame([], $this->calls('forms', 'POST', '/api/v1/internal/jdy2/instances/'), '一次都不调 forms');
        $this->assertNull(DB::table('dlg_data_changes')->where('batch_id', 'B3')->whereNotNull('rolled_back_at')->value('id'));
    }

    public function test_rollback_requires_manager_and_window(): void
    {
        $this->postJson("/api/v1/partner/delegations/customer/{$this->id}/data-changes/rollback", ['all' => true], $this->gw(500, 52, 'member'))->assertStatus(403);
        $this->postJson("/api/v1/partner/delegations/customer/{$this->id}/data-changes/rollback", [], $this->gw(500, 50))->assertStatus(422);
        // 终止后 14 天内仍可回滚，过期不行
        $this->postJson("/api/v1/partner/delegations/customer/{$this->id}/terminate", ['reason' => 'x'], $this->gw(500, 50))->assertOk();
        $this->postJson("/api/v1/partner/delegations/customer/{$this->id}/data-changes/rollback", ['all' => true], $this->gw(500, 50))->assertOk();
        DB::table('dlg_delegations')->where('id', $this->id)->update(['terminated_at' => now()->subDays(15)]);
        $this->postJson("/api/v1/partner/delegations/customer/{$this->id}/data-changes/rollback", ['all' => true], $this->gw(500, 50))->assertStatus(409);
        // 终止后网关不能再登记变更
        $this->postJson('/api/v1/internal/partner/data-changes', ['request_id' => 'late', 'delegation_id' => $this->id, 'user_id' => 61, 'company_id' => 500, 'op' => 'update'], $this->internal())->assertStatus(409);
    }
}
