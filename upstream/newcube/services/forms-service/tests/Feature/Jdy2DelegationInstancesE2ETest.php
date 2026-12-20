<?php

namespace Tests\Feature;

use App\Domain\Forms\FormInstanceService;
use App\Domain\Forms\MessagePush\FormMessagePushService;
use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（委托第二批 W3，F §5 第 20 条）：forms 回滚三个内部口在**真实 MySQL + MongoDB** 上端到端跑。
 *
 * 只在显式给出临时租户时运行（默认跳过，不碰任何库）：
 *   JDY2_E2E_COMPANY_ID=<n>  且 TENANT_DB_PREFIX + n = 一个专门建的临时库名（MySQL 与 Mongo 同名），
 *   库里预先建好 form_designer_definitions / form_instances_index / system_columns / form_serial_sequences 四张表（结构照线上租户库）。
 * 运行脚本见交接单 W3.md 第 2 节；跑完整库删除。
 *
 * 委托人的操作直接调上游 FormInstanceService（store / updateInstance / deleteInstance，即网关转发后真正执行的代码），
 * 前镜像取 getInstanceDetail（网关记账本时存的就是 detail 响应）；回滚请求的票据内容按 partner DataChanges 的形状构造，
 * partner 兑换口用 Http::fake 代替，其余外呼一律禁止（消息推送换成空实现，免得测试往线上消息中心发东西）。
 */
class Jdy2DelegationInstancesE2ETest extends TestCase
{
    private const SYSTEM = 1;

    private const SCHEMA = [
        ['id' => 'f_name', 'code' => 'name', 'type' => 'input_text', 'label' => '名称'],
        ['id' => 'f_qty', 'code' => 'qty', 'type' => 'number', 'label' => '数量'],
        ['id' => 'f_lock', 'code' => 'locked', 'type' => 'input_text', 'label' => '只读', 'readonly' => true],
        ['id' => 'sf', 'code' => 'lines', 'type' => 'subform', 'label' => '明细'],
        ['id' => 'c_price', 'code' => 'price', 'type' => 'number', 'label' => '单价', 'parentId' => 'sf'],
        ['id' => 'c_lock', 'code' => 'c_lock', 'type' => 'input_text', 'label' => '只读列', 'parentId' => 'sf', 'readonly' => true],
    ];

    private int $company = 0;

    private int $definitionId = 0;

    private ?array $ticket = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = (int) env('JDY2_E2E_COMPANY_ID', 0);
        if ($this->company <= 0) {
            $this->markTestSkipped('JDY2_E2E_COMPANY_ID 未设置：真实库端到端测试只在服务器 /tmp 临时库上跑');
        }
        config([
            'tenant.enabled' => true,
            'jdy2_delegation.partner_internal_token' => 'ptok',
            'jdy2_delegation.partner_url' => 'http://partner.stub',
        ]);
        Http::preventStrayRequests();
        Http::fake(['partner.stub/*' => fn () => Http::response(['code' => 'OK', 'message' => 'ok', 'data' => $this->ticket], 200)]);
        $push = \Mockery::mock(FormMessagePushService::class);
        $push->shouldReceive('captureAuthorization')->andReturn('');
        $push->shouldReceive('deferAfterInstanceSaved')->andReturnNull();
        $this->app->instance(FormMessagePushService::class, $push);

        $this->definitionId = $this->seedDefinition();
    }

    /** 每个用例一个新栏目 + 新定义，互不干扰 */
    private function seedDefinition(): int
    {
        $conns = app(TenantConnectionManager::class);
        $conns->configureMysql($this->company);
        $db = $conns->tenantMysqlDatabaseName($this->company);
        $this->assertStringContainsString('tmp', $db, '端到端测试只许跑在临时库上');
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $now = now();
        $columnId = (int) DB::connection($conn)->table('system_columns')->insertGetId([
            'system_app_id' => self::SYSTEM, 'parent_id' => null, 'node_type' => 'form', 'name' => 'e2e', 'sort_no' => 1,
            'status' => 'active', 'created_by_user_id' => 1, 'updated_by_user_id' => 1, 'version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $oid = app(TenantMongoWriter::class)->insertDocument($db, 'form_designer_schemas', ['schema' => ['fieldSchema' => self::SCHEMA]]);

        return (int) DB::connection($conn)->table('form_designer_definitions')->insertGetId([
            'system_id' => self::SYSTEM, 'column_id' => $columnId, 'mongo_object_id' => $oid, 'form_key' => 'e2e_'.$columnId,
            'title' => 'e2e', 'version' => 1, 'status' => 'published', 'created_by' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function svc(): FormInstanceService
    {
        return app(FormInstanceService::class);
    }

    /** @return array<string, mixed> 与网关账本里存的一样：forms detail 响应 */
    private function detail(string $id): array
    {
        return $this->svc()->getInstanceDetail($this->company, $this->definitionId, $id, self::SYSTEM);
    }

    private function create(array $root, array $sub = []): string
    {
        $r = $this->svc()->store($this->company, 9, $this->definitionId, 'submit', $root, $sub, self::SYSTEM);

        return (string) $r['mongo_instance_id'];
    }

    private function mongoMain(string $id): array
    {
        $conns = app(TenantConnectionManager::class);

        return (array) app(TenantMongoWriter::class)->findOneById($conns->tenantMysqlDatabaseName($this->company), 'form_instances', $id);
    }

    /** @param array<string, mixed> $payload 票据内容（partner DataChanges 会放进 dlg_rollback_tickets 的那份） */
    private function rb(string $action, array $payload): array
    {
        $this->ticket = $payload + ['company_id' => $this->company, 'system_id' => self::SYSTEM, 'definition_id' => $this->definitionId, 'delegation_id' => 1];
        $r = $this->withHeaders(['X-Partner-Internal-Token' => 'ptok'])->postJson('/api/v1/internal/jdy2/instances/'.$action, ['ticket' => 't-'.$action]);
        $r->assertOk();

        return (array) $r->json('data.items.0');
    }

    public function test_update_then_delete_is_fully_restored(): void
    {
        $id = $this->create(['f_name' => '原名', 'f_qty' => 5], ['sf' => [['c_price' => 3]]]);
        $before = $this->detail($id);                       // 第一次修改前的前镜像
        $this->svc()->updateInstance($this->company, $this->definitionId, $id, ['f_name' => '委托人改的', 'f_qty' => 99], ['sf' => [['c_price' => 8], ['c_price' => 9]]], null, self::SYSTEM, null, 9, (string) $before['updated_at']);
        $mid = $this->detail($id);
        $this->svc()->deleteInstance($this->company, $this->definitionId, $id, self::SYSTEM);

        // partner 的 revertOne：最后一次是删除、之前有修改 → restore 带 revert（第一次修改前的值）
        $item = $this->rb('restore', [
            'instance_ids' => [$id], 'statuses' => [$id => (string) $mid['status']],
            'revert' => [$id => ['values' => $before['root_values'], 'subform_values' => $before['subform_values']]],
        ]);
        $this->assertSame('ok', $item['result'], json_encode($item, JSON_UNESCAPED_UNICODE));

        $after = $this->detail($id);
        $this->assertSame('submitted', $after['status']);
        $this->assertSame('原名', $after['root_values']['f_name']);
        $this->assertEquals(5, $after['root_values']['f_qty']);
        $lines = array_values((array) ($after['subform_values']['sf'] ?? []));
        $this->assertCount(1, $lines);
        $this->assertEquals(3, $lines[0]['c_price'] ?? null);
        $this->assertSame('submitted', $this->mongoMain($id)['status']);
    }

    /** 委托人删掉一行明细，撤销后那一行的只读列也要回来（RT2-N4：平时写入不收只读列，撤销是原样写回） */
    public function test_revert_brings_back_readonly_columns_of_deleted_rows(): void
    {
        $rows = [['c_price' => 1, 'c_lock' => '甲'], ['c_price' => 2, 'c_lock' => '乙']];
        $id = (string) $this->svc()->store($this->company, 9, $this->definitionId, 'submit', ['f_name' => 'a'], ['sf' => $rows], self::SYSTEM, 'none')['mongo_instance_id'];
        $before = $this->detail($id);
        $this->svc()->updateInstance($this->company, $this->definitionId, $id, null, ['sf' => [['c_price' => 2, 'c_lock' => '假']]], null, self::SYSTEM, null, 9);
        $after = $this->detail($id);
        $this->assertEquals([['c_price' => 2, 'c_lock' => '乙']], $after['subform_values']['sf']);
        $item = $this->rb('revert', ['instance_id' => $id, 'values' => $before['root_values'], 'subform_values' => $before['subform_values'], 'expect_updated_at' => (string) $after['updated_at']]);
        $this->assertSame('ok', $item['result'], json_encode($item, JSON_UNESCAPED_UNICODE));
        $this->assertEquals($rows, $this->detail($id)['subform_values']['sf']);
    }

    public function test_restore_without_revert_keeps_old_behaviour(): void
    {
        $id = $this->create(['f_name' => 'a', 'f_qty' => 1]);
        $d = $this->detail($id);
        $this->svc()->updateInstance($this->company, $this->definitionId, $id, ['f_name' => 'b'], null, null, self::SYSTEM, null, 9, (string) $d['updated_at']);
        $this->svc()->deleteInstance($this->company, $this->definitionId, $id, self::SYSTEM);

        $this->assertSame('ok', $this->rb('restore', ['instance_ids' => [$id], 'statuses' => [$id => 'submitted']])['result']);
        $this->assertSame('b', $this->detail($id)['root_values']['f_name']); // 只撤删除（旧 partner 的调用方式不受影响）
        // 再来一次：已经不是删除状态 → 跳过，不重复写
        $this->assertSame('NOT_DELETED', $this->rb('restore', ['instance_ids' => [$id]])['reason']);
    }

    public function test_revert_after_restore_failure_reports_partial_and_keeps_record_restored(): void
    {
        $id = $this->create(['f_name' => 'a', 'f_qty' => 1]);
        $this->svc()->deleteInstance($this->company, $this->definitionId, $id, self::SYSTEM);
        // 前镜像过不了当前定义的校验（数字字段给了文本）：删除照样撤销，修改撤不掉 → 照实报 PARTIAL_RESTORED_ONLY
        $item = $this->rb('restore', ['instance_ids' => [$id], 'revert' => [$id => ['values' => ['f_qty' => 'not-a-number']]]]);
        $this->assertSame('skipped', $item['result']);
        $this->assertSame('PARTIAL_RESTORED_ONLY', $item['reason']);
        $this->assertNotSame('', (string) ($item['detail'] ?? ''));
        $this->assertSame('submitted', $this->detail($id)['status']);
    }

    public function test_revert_update_with_version_check(): void
    {
        $id = $this->create(['f_name' => '原', 'f_qty' => 1]);
        $before = $this->detail($id);
        sleep(1); // updated_at 是秒级：让「委托人改完」与「之后别人又改」落在不同的秒
        $this->svc()->updateInstance($this->company, $this->definitionId, $id, ['f_name' => '委托改'], null, null, self::SYSTEM, null, 9, (string) $before['updated_at']);
        $after = $this->detail($id);

        $item = $this->rb('revert', ['instance_id' => $id, 'values' => $before['root_values'], 'subform_values' => null, 'expect_updated_at' => (string) $after['updated_at']]);
        $this->assertSame('ok', $item['result'], json_encode($item, JSON_UNESCAPED_UNICODE));
        $now = $this->detail($id);
        $this->assertSame('原', $now['root_values']['f_name']);

        // 回滚之后别人又改了：再拿委托人的后镜像版本去回退 → CHANGED_AFTER，不覆盖
        sleep(1);
        $this->svc()->updateInstance($this->company, $this->definitionId, $id, ['f_name' => '客户自己改'], null, null, self::SYSTEM, null, 1, (string) $now['updated_at']);
        $item = $this->rb('revert', ['instance_id' => $id, 'values' => $before['root_values'], 'expect_updated_at' => (string) $after['updated_at']]);
        $this->assertSame(['skipped', 'CHANGED_AFTER'], [$item['result'], $item['reason']]);
        $this->assertSame('客户自己改', $this->detail($id)['root_values']['f_name']);
    }

    public function test_soft_delete_undoes_create_and_respects_later_edits(): void
    {
        $id = $this->create(['f_name' => '委托新增']);
        $d = $this->detail($id);
        $this->assertSame('ok', $this->rb('soft-delete', ['instance_ids' => [$id], 'expect_updated_at' => [$id => (string) $d['updated_at']]])['result']);
        $this->assertSame('deleted', $this->mongoMain($id)['status']);
        $this->assertSame('ALREADY_DELETED', $this->rb('soft-delete', ['instance_ids' => [$id]])['reason']);

        $id2 = $this->create(['f_name' => '委托新增2']);
        $d2 = $this->detail($id2);
        sleep(1);
        $this->svc()->updateInstance($this->company, $this->definitionId, $id2, ['f_name' => '客户接着改'], null, null, self::SYSTEM, null, 1, (string) $d2['updated_at']);
        $this->assertSame('CHANGED_AFTER', $this->rb('soft-delete', ['instance_ids' => [$id2], 'expect_updated_at' => [$id2 => (string) $d2['updated_at']]])['reason']);
        $this->assertSame('submitted', $this->mongoMain($id2)['status']);
    }

    public function test_ticket_company_scopes_everything(): void
    {
        $id = $this->create(['f_name' => 'x']);
        $this->svc()->deleteInstance($this->company, $this->definitionId, $id, self::SYSTEM);
        // 票据里是别家企业（库不存在）→ 不会落到本企业：本企业的记录仍是删除状态
        $this->ticket = ['company_id' => $this->company + 100000, 'system_id' => self::SYSTEM, 'definition_id' => $this->definitionId, 'instance_ids' => [$id]];
        $r = $this->withHeaders(['X-Partner-Internal-Token' => 'ptok'])->postJson('/api/v1/internal/jdy2/instances/restore', ['ticket' => 'x', 'company_id' => $this->company]);
        $this->assertFalse($r->status() === 200 && $r->json('data.items.0.result') === 'ok');
        $this->assertSame('deleted', $this->mongoMain($id)['status']);
    }
}
