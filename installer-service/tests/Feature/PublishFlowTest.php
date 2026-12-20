<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Tenant\PackageStore;
use App\Tenant\TenantConnections;
use App\Tenant\WriterFactory;
use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Reader\TenantReader;
use Jdy2\TenantKit\Snapshot\SnapshotVerifier;
use Jdy2\TenantKit\Tests\Support\EmulatedWriter;
use Jdy2\TenantKit\Tests\Support\Fixture;
use Tests\Support\FakeTenants;
use Tests\Support\FakeWriters;
use Tests\TestCase;

/**
 * 提交审核 → 发布 → 回滚 的整条任务链（SQLite 模拟租户库，生产写口 = EmulatedWriter）。
 * 生产 11、沙箱 900；两边 id 一致（= ID 保真克隆），沙箱自增抬到 10 亿。
 */
final class PublishFlowTest extends TestCase
{
    private const PROD = 11;

    private const SBX = 900;

    private FakeTenants $tenants;

    private FakeWriters $writers;

    private array $ids;

    private array $basePkg;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenants = new FakeTenants();
        $this->writers = new FakeWriters($this->tenants);
        $this->app->instance(TenantConnections::class, $this->tenants);
        $this->app->instance(WriterFactory::class, $this->writers);

        $this->ids = Fixture::seed($this->emu(self::PROD), $this->tenants->db(self::PROD));
        Fixture::seed($this->emu(self::SBX), $this->tenants->db(self::SBX));
        $sbx = $this->tenants->db(self::SBX);
        foreach (['system_apps', 'system_columns', 'form_designer_definitions', 'form_publish', 'form_publish_scope', 'dashboard_definitions', 'system_'.$this->ids['app'].'_approval_flows', 'system_'.$this->ids['app'].'_print_templates'] as $t) {
            $sbx->exec('DELETE FROM sqlite_sequence WHERE name = ?', [$t]);
            $sbx->exec('INSERT INTO sqlite_sequence (name, seq) VALUES (?, 999999999)', [$t]);
        }
        // 克隆任务的产物：基线包
        $this->basePkg = app(PackageStore::class)->save(1, 'base', $this->read(self::SBX));
    }

    private function emu(int $cid): EmulatedWriter
    {
        return new EmulatedWriter($this->tenants->db($cid), $this->tenants->docs($cid), $cid);
    }

    private function read(int $cid): LogicalPackage
    {
        return (new TenantReader($this->tenants->db($cid), $this->tenants->docs($cid)))->read([$this->ids['app']]);
    }

    private function create(string $kind, string $key, array $payload): int
    {
        return $this->postJson('/api/v1/internal/installer/tasks', ['kind' => $kind, 'idempotency_key' => $key, 'payload' => $payload], $this->token())
            ->assertStatus(201)->json('data.id');
    }

    private function run_(int $id): Task
    {
        $this->artisan('installer:work')->assertExitCode(0);

        return Task::query()->findOrFail($id);
    }

    private function snapshot(): array
    {
        // 只读任务 run_now：接口里立即执行，不等 worker
        $data = $this->postJson('/api/v1/internal/installer/tasks', ['kind' => 'delegation_snapshot', 'idempotency_key' => 'snap:1', 'run_now' => true, 'payload' => ['origin_company_id' => self::PROD, 'sandbox_company_id' => self::SBX, 'system_ids' => [$this->ids['app']], 'base_package' => $this->basePkg, 'submission_id' => 1]], $this->token())
            ->assertStatus(201)->json('data');
        $this->assertSame('SUCCEEDED', $data['status']);
        $this->assertNotEmpty($data['result']['tree']);
        $t = Task::query()->findOrFail($data['id']);
        $this->assertSame('SUCCEEDED', $t->status, json_encode($t->result, JSON_UNESCAPED_UNICODE));

        return $t->result;
    }

    private function publish(array $sub, string $key = 'pub:1', array $options = []): Task
    {
        $id = $this->create('delegation_publish', $key, ['origin_company_id' => self::PROD, 'operator_user_id' => 2, 'delegation_id' => 7, 'base_package' => $this->basePkg, 'submission_package' => $sub['submission_package'], 'options' => $options + ['gray_release' => true, 'reviewer_iam_user_ids' => [2]]]);

        return $this->run_($id);
    }

    public function test_snapshot_publish_rollback_roundtrip(): void
    {
        $new = Fixture::partnerEdits($this->emu(self::SBX), $this->ids);
        $pre = $this->read(self::PROD);

        $sub = $this->snapshot();
        $this->assertGreaterThan(0, $sub['summary']['added']);
        $this->assertSame(0, $sub['summary']['lint_errors']);
        $this->assertNotEmpty($sub['tree']);

        // 审核人只给平台账号：installer 按生产 iam_user.user_id 换成成员 id 做灰度范围
        $this->tenants->db(self::PROD)->exec('CREATE TABLE iam_user (id INTEGER PRIMARY KEY, user_id INTEGER, deleted_at TEXT)');
        $this->tenants->db(self::PROD)->exec('INSERT INTO iam_user (id, user_id) VALUES (2, 500), (3, 501)');
        $pub = $this->publish($sub, 'pub:1', ['reviewer_iam_user_ids' => [], 'reviewer_user_ids' => [500]]);
        $this->assertSame('SUCCEEDED', $pub->status, json_encode($pub->result, JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($pub->journal());
        $prodCol = $pub->result['id_map']['col:'.$new['new_col']];
        $this->assertLessThan(1_000_000_000, $prodCol);
        $after = $this->read(self::PROD);
        $this->assertTrue($after->has('col:'.$prodCol));
        $this->assertSame([2], array_merge(...array_column($after->get('publish:'.$prodCol)['data']['scopes'], 'iam_user_ids')));
        $this->assertNotSame($pre->hashOf('flow:'.$this->ids['hazard']), $after->hashOf('flow:'.$this->ids['hazard']));
        // 生产只经写口改：每个写操作都过了 EmulatedWriter
        $this->assertGreaterThan(0, $this->writers->made[0]->calls);

        // 回滚：重复申请同一个幂等键不会建第二个
        $rid = $this->create('delegation_rollback', 'rb:1', ['publish_task_id' => $pub->id, 'operator_user_id' => 2]);
        $this->postJson('/api/v1/internal/installer/tasks', ['kind' => 'delegation_rollback', 'idempotency_key' => 'rb:1', 'payload' => ['publish_task_id' => $pub->id, 'operator_user_id' => 2]], $this->token())->assertOk()->assertJsonPath('data.id', $rid);
        $rb = $this->run_($rid);
        $this->assertSame('SUCCEEDED', $rb->status, json_encode($rb->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $rb->result['mismatches']);
        $this->assertSame([], (new SnapshotVerifier())->mismatches($pre, $this->read(self::PROD), [], true));
        $this->assertFalse($this->read(self::PROD)->has('col:'.$prodCol));
    }

    public function test_critical_failure_auto_compensates(): void
    {
        Fixture::partnerEdits($this->emu(self::SBX), $this->ids);
        $pre = $this->read(self::PROD);
        $sub = $this->snapshot();
        $this->writers->failOn = 'createDefinition';
        $pub = $this->publish($sub);
        $this->assertSame('COMPENSATED', $pub->status, json_encode($pub->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('PUBLISH_FAILED', $pub->error);
        $this->assertTrue($pub->result['rollback']['ok']);
        $this->assertSame([], (new SnapshotVerifier())->mismatches($pre, $this->read(self::PROD), [], true));
        // 失败的发布不能再申请回滚
        $this->postJson('/api/v1/internal/installer/tasks', ['kind' => 'delegation_rollback', 'idempotency_key' => 'rb:x', 'payload' => ['publish_task_id' => $pub->id, 'operator_user_id' => 2]], $this->token())->assertStatus(409);
    }

    public function test_killed_worker_publish_is_rolled_back_from_persisted_journal(): void
    {
        Fixture::partnerEdits($this->emu(self::SBX), $this->ids);
        $pre = $this->read(self::PROD);
        $sub = $this->snapshot();
        $pub = $this->publish($sub);
        $this->assertSame('SUCCEEDED', $pub->status);
        // 模拟：worker 写到一半被杀 —— 任务停在 RUNNING，补偿记录已逐步落库
        $pub->forceFill(['status' => 'RUNNING'])->save();
        $this->artisan('installer:work');
        $pub->refresh();
        $this->assertSame('COMPENSATED', $pub->status, json_encode($pub->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('WORKER_INTERRUPTED', $pub->result['error']);
        $this->assertSame([], (new SnapshotVerifier())->mismatches($pre, $this->read(self::PROD), [], true));
    }

    public function test_lint_error_blocks_publish_and_tampered_package_refused(): void
    {
        $w = $this->emu(self::SBX);
        $schema = Fixture::hazardAfterEdit($this->ids);
        $schema['fieldSchema'][1]['specialSettings']['customScopeMembers'] = [['id' => 9000000001]];
        $w->createDefinition($this->ids['app'], $this->ids['hazard'], $schema);
        $pre = $this->read(self::PROD);
        $sub = $this->snapshot();
        $this->assertGreaterThan(0, $sub['summary']['lint_errors']);
        $pub = $this->publish($sub);
        $this->assertSame('FAILED', $pub->status);
        $this->assertSame('LINT_BLOCKED', $pub->result['error']);
        $this->assertSame($pre->hashes(), $this->read(self::PROD)->hashes());

        // 包被改过 → 哈希对不上，不能拿去合并
        file_put_contents($sub['submission_package']['path'], str_replace('隐患', '隐 患', (string) file_get_contents($sub['submission_package']['path'])));
        $t = $this->publish($sub, 'pub:2');
        $this->assertNotSame('SUCCEEDED', $t->status);
        $this->assertSame($pre->hashes(), $this->read(self::PROD)->hashes());
    }

    public function test_precheck_reports_conflict_and_publish_requires_resolution(): void
    {
        Fixture::partnerEdits($this->emu(self::SBX), $this->ids);
        $sub = $this->snapshot();
        $this->assertSame(['new_systems' => 0, 'forms_per_system' => ['sys:'.$this->ids['app'] => 3]], $sub['quota']);
        // 超管强制解锁后在生产改了栏目名
        $this->emu(self::PROD)->renameColumn($this->ids['app'], $this->ids['hazard'], '生产里改的名字');
        $pc = $this->postJson('/api/v1/internal/installer/precheck', ['origin_company_id' => self::PROD, 'base_package' => $this->basePkg, 'submission_package' => $sub['submission_package']], $this->token())
            ->assertOk()->json('data');
        $this->assertSame(['col:'.$this->ids['hazard']], array_column($pc['conflicts'], 'key'));
        $this->assertSame([], $pc['blocking_lint']);
        $this->postJson('/api/v1/internal/installer/precheck', ['origin_company_id' => self::PROD], $this->token())->assertStatus(422);

        $before = $this->read(self::PROD)->hashes();
        $t = $this->publish($sub);
        $this->assertSame('FAILED', $t->status);
        $this->assertSame('CONFLICT_UNRESOLVED', $t->result['error']);
        $this->assertSame($before, $this->read(self::PROD)->hashes(), '冲突未处理：一笔都不写');

        $t2 = $this->publish($sub, 'pub:2', ['conflict_resolutions' => ['col:'.$this->ids['hazard'] => 'skip']]);
        $this->assertSame('SUCCEEDED', $t2->status, json_encode($t2->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('生产里改的名字', $this->read(self::PROD)->get('col:'.$this->ids['hazard'])['name']);
    }
}
