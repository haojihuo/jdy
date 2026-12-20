<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Tenant\OssClient;
use App\Tenant\OssCopier;
use App\Tenant\PackageStore;
use App\Tenant\TenantConnections;
use App\Tenant\WriterFactory;
use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Reader\TenantReader;
use Jdy2\TenantKit\Snapshot\SnapshotVerifier;
use Jdy2\TenantKit\Tests\Support\EmulatedWriter;
use Jdy2\TenantKit\Tests\Support\Fixture;
use Tests\Support\FakeTenants;
use Tests\Support\FakeWriters;
use Tests\TestCase;

/**
 * W1：灰度找不到审核人 → 只发布给超管；回滚按原 id 恢复打印模板、删掉另存的定义；残留清理单条重试；oss 图片复制与改写。
 */
final class W1PublishTest extends TestCase
{
    private const PROD = 11;

    private const SBX = 900;

    private FakeTenants $tenants;

    private FakeWriters $writers;

    private array $ids;

    private array $basePkg;

    /** 假 oss：两家企业的文件表 */
    public static array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenants = new FakeTenants();
        $this->writers = new FakeWriters($this->tenants);
        $this->app->instance(TenantConnections::class, $this->tenants);
        $this->app->instance(WriterFactory::class, $this->writers);
        self::$files = [5 => ['owner' => self::PROD, 'name' => 'logo.png'], 6 => ['owner' => self::PROD, 'name' => 'seal.png']];
        $this->app->instance(OssClient::class, new class extends OssClient
        {
            public function download(int $companyId, int $fileId): array
            {
                $f = W1PublishTest::$files[$fileId] ?? null;
                if ($f === null || $f['owner'] !== $companyId) {
                    throw new \App\Support\InstallerException('OSS_NOT_OWNER', 'not owner', 409);
                }

                return ['name' => $f['name'], 'mime' => 'image/png', 'bytes' => 'PNG'.$fileId];
            }

            public function owner(int $companyId, int $fileId): int
            {
                return (int) (W1PublishTest::$files[$fileId]['owner'] ?? 0);
            }

            public function upload(int $companyId, int $operatorId, string $name, string $mime, string $bytes, string $bizDomain): int
            {
                $id = max(array_keys(W1PublishTest::$files)) + 100;
                W1PublishTest::$files[$id] = ['owner' => $companyId, 'name' => $name, 'biz' => $bizDomain];

                return $id;
            }
        });

        $this->ids = Fixture::seed($this->emu(self::PROD), $this->tenants->db(self::PROD));
        Fixture::seed($this->emu(self::SBX), $this->tenants->db(self::SBX));
        $sbx = $this->tenants->db(self::SBX);
        foreach (['system_apps', 'system_columns', 'form_designer_definitions', 'form_publish', 'form_publish_scope', 'dashboard_definitions', 'system_'.$this->ids['app'].'_approval_flows', 'system_'.$this->ids['app'].'_print_templates'] as $t) {
            $sbx->exec('DELETE FROM sqlite_sequence WHERE name = ?', [$t]);
            $sbx->exec('INSERT INTO sqlite_sequence (name, seq) VALUES (?, 999999999)', [$t]);
        }
        $this->tenants->db(self::PROD)->exec("CREATE TABLE iam_user (id INTEGER PRIMARY KEY, user_id INTEGER, permission_level TEXT DEFAULT 'employee', deleted_at TEXT)");
        $this->tenants->db(self::PROD)->exec("INSERT INTO iam_user (id, user_id, permission_level) VALUES (1, 400, 'super_admin'), (2, 500, 'employee'), (4, 402, 'super_admin')");
    }

    private function emu(int $cid): EmulatedWriter
    {
        return new EmulatedWriter($this->tenants->db($cid), $this->tenants->docs($cid), $cid);
    }

    private function read(int $cid, array $ossMap = []): LogicalPackage
    {
        return (new TenantReader($this->tenants->db($cid), $this->tenants->docs($cid)))->withOssMap($ossMap)->read([$this->ids['app']]);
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
        $data = $this->postJson('/api/v1/internal/installer/tasks', ['kind' => 'delegation_snapshot', 'idempotency_key' => 'snap:1', 'run_now' => true, 'payload' => ['origin_company_id' => self::PROD, 'sandbox_company_id' => self::SBX, 'system_ids' => [$this->ids['app']], 'base_package' => $this->basePkg, 'submission_id' => 1]], $this->token())
            ->assertStatus(201)->json('data');
        $this->assertSame('SUCCEEDED', $data['status'], json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, (int) Task::query()->findOrFail($data['id'])->lock_company_id, '只读快照不加企业锁');

        return $data['result'];
    }

    private function publish(array $sub, array $options, string $key = 'pub:1'): Task
    {
        $id = $this->create('delegation_publish', $key, ['origin_company_id' => self::PROD, 'operator_user_id' => 2, 'delegation_id' => 7, 'sandbox_company_id' => self::SBX, 'base_package' => $this->basePkg, 'submission_package' => $sub['submission_package'], 'options' => $options + ['gray_release' => true]]);
        $this->assertSame(self::PROD, (int) Task::query()->findOrFail($id)->lock_company_id);

        return $this->run_($id);
    }

    private function base(): void
    {
        $this->basePkg = app(PackageStore::class)->save(1, 'base', $this->read(self::SBX, app(OssCopier::class)->sandboxToOrigin(self::SBX)));
    }

    public function test_gray_without_reviewers_goes_to_super_admins_and_rollback_is_exact(): void
    {
        $this->base();
        $new = Fixture::partnerEdits($this->emu(self::SBX), $this->ids);
        $this->emu(self::SBX)->deletePrintTemplate($this->ids['app'], $this->ids['print']);
        $preDef = $this->emu(self::PROD)->latestDefinitionId($this->ids['app'], $this->ids['hazard']);
        $pre = $this->read(self::PROD);
        $sub = $this->snapshot();

        $pub = $this->publish($sub, ['reviewer_iam_user_ids' => [], 'reviewer_user_ids' => [999]]);
        $this->assertSame('SUCCEEDED', $pub->status, json_encode($pub->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('super_admins', $pub->result['gray_audience']);
        $prodCol = $pub->result['id_map']['col:'.$new['new_col']];
        $after = $this->read(self::PROD);
        $this->assertSame([1, 4], array_merge(...array_column($after->get('publish:'.$prodCol)['data']['scopes'], 'iam_user_ids')), '只发布给超管');
        $this->assertTrue((bool) array_filter($pub->result['changes'], static fn ($c) => str_contains($c, '只发布给超管')));
        $this->assertTrue(DB::table('installer_task_logs')->where('task_id', $pub->id)->where('step', 'gray')->exists());

        $rid = $this->create('delegation_rollback', 'rb:1', ['publish_task_id' => $pub->id, 'operator_user_id' => 2]);
        $this->assertSame(self::PROD, (int) Task::query()->findOrFail($rid)->lock_company_id);
        $rb = $this->run_($rid);
        $this->assertSame('SUCCEEDED', $rb->status, json_encode($rb->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $rb->result['mismatches'], '打印模板按原 id 恢复、定义删掉后，与发布前快照逐对象一致');
        $this->assertSame([], $rb->result['rollback']['incomplete_entries']);
        $this->assertSame($preDef, $this->emu(self::PROD)->latestDefinitionId($this->ids['app'], $this->ids['hazard']));
        $this->assertSame([], (new SnapshotVerifier())->mismatches($pre, $this->read(self::PROD), [], true));
    }

    public function test_gray_with_reviewer_keeps_reviewers_only(): void
    {
        $this->base();
        Fixture::partnerEdits($this->emu(self::SBX), $this->ids);
        $pub = $this->publish($this->snapshot(), ['reviewer_iam_user_ids' => [], 'reviewer_user_ids' => [500]]);
        $this->assertSame('reviewers', $pub->result['gray_audience']);
    }

    public function test_residual_cleanup_retries_single_entries(): void
    {
        $app = $this->ids['app'];
        $col = $this->ids['area'];
        $def = $this->emu(self::PROD)->createDefinition($app, $col, ['formSchema' => ['title' => 'x'], 'fieldSchema' => []]);
        $this->tenants->db(self::PROD)->insert('form_instances_index', ['definition_id' => $def, 'mongo_instance_id' => 'm', 'system_id' => $app, 'column_id' => $col, 'status' => 'submitted']);
        $entry = ['op' => 'definition_saved', 'app' => $app, 'col' => $col, 'def' => $def, 'old_schema' => null, 'col_is_new' => false];

        $this->postJson('/api/v1/internal/installer/tasks', ['kind' => 'residual_cleanup', 'idempotency_key' => 'res:bad', 'payload' => ['origin_company_id' => self::PROD, 'operator_user_id' => 2, 'items' => [['residual_id' => 1, 'entry' => ['op' => 'drop_database', 'app' => 1]]]]], $this->token())->assertStatus(422);

        // XB2（RB2 P1-2）：条目不在该企业任何发布任务的 journal 里 → 不执行
        $t0 = $this->run_($this->create('residual_cleanup', 'res:0', ['origin_company_id' => self::PROD, 'operator_user_id' => 2, 'items' => [['residual_id' => 11, 'entry' => $entry]]]));
        $this->assertFalse($t0->result['results'][0]['ok']);
        $this->assertStringContainsString('不属于企业', $t0->result['results'][0]['message']);
        $this->tenants->db(self::PROD)->exec('DELETE FROM form_instances_index WHERE definition_id = ?', [$def]);
        $this->run_($this->create('residual_cleanup', 'res:0b', ['origin_company_id' => self::PROD, 'operator_user_id' => 2, 'items' => [['residual_id' => 11, 'entry' => $entry]]]));
        $this->assertNotNull($this->tenants->db(self::PROD)->first('SELECT id FROM form_designer_definitions WHERE id = ?', [$def]), '没登记的条目一个都不撤');
        $this->tenants->db(self::PROD)->insert('form_instances_index', ['definition_id' => $def, 'mongo_instance_id' => 'm', 'system_id' => $app, 'column_id' => $col, 'status' => 'submitted']);
        // 别的企业的发布任务登记过同一条也不算
        Task::query()->create(['kind' => 'delegation_publish', 'status' => 'SUCCEEDED', 'idempotency_key' => 'pub:other', 'payload' => ['origin_company_id' => self::PROD + 1000], 'lock_company_id' => self::PROD + 1000, 'journal_json' => json_encode([$entry])]);
        $this->assertFalse($this->run_($this->create('residual_cleanup', 'res:0c', ['origin_company_id' => self::PROD, 'operator_user_id' => 2, 'items' => [['residual_id' => 11, 'entry' => $entry]]]))->result['results'][0]['ok']);
        Task::query()->create(['kind' => 'delegation_publish', 'status' => 'SUCCEEDED', 'idempotency_key' => 'pub:this', 'payload' => ['origin_company_id' => self::PROD], 'lock_company_id' => self::PROD, 'journal_json' => json_encode([['op' => 'app_renamed', 'app' => $app, 'old' => 'x'], $entry])]);

        $t1 = $this->run_($this->create('residual_cleanup', 'res:1', ['origin_company_id' => self::PROD, 'operator_user_id' => 2, 'items' => [['residual_id' => 11, 'entry' => $entry]]]));
        $this->assertSame('SUCCEEDED', $t1->status);
        $this->assertFalse($t1->result['results'][0]['ok'], '数据还在：仍撤不掉');
        $this->assertSame(11, $t1->result['results'][0]['residual_id']);

        $this->tenants->db(self::PROD)->exec('DELETE FROM form_instances_index WHERE definition_id = ?', [$def]);
        $t2 = $this->run_($this->create('residual_cleanup', 'res:2', ['origin_company_id' => self::PROD, 'operator_user_id' => 2, 'items' => [['residual_id' => 11, 'entry' => $entry]]]));
        $this->assertTrue($t2->result['results'][0]['ok'], json_encode($t2->result, JSON_UNESCAPED_UNICODE));
        $this->assertNull($this->tenants->db(self::PROD)->first('SELECT id FROM form_designer_definitions WHERE id = ?', [$def]));
    }

    public function test_oss_images_copied_into_sandbox_mapped_back_and_new_ones_copied_to_production(): void
    {
        $app = $this->ids['app'];
        $body = ['cells' => [[['binding' => ['type' => 'static_image', 'dataUrl' => '/api/v1/oss/files/5/raw']]]], 'logo' => ['fileId' => 6]];
        $this->emu(self::PROD)->updatePrintTemplate($app, $this->ids['print'], '带图模板', $body);
        $this->emu(self::SBX)->updatePrintTemplate($app, $this->ids['print'], '带图模板', $body); // 克隆的效果：沙箱与生产一样

        $logs = [];
        $r = app(OssCopier::class)->copyForClone(self::PROD, self::SBX, 2, $this->tenants->db(self::SBX), $this->tenants->docs(self::SBX), $this->tenants->names(), [$app], function ($m) use (&$logs) {
            $logs[] = $m;
        });
        $this->assertSame(['refs' => 2, 'copied' => 2, 'failed' => []], $r);
        $map = app(OssCopier::class)->sandboxToOrigin(self::SBX);
        $this->assertCount(2, $map);
        foreach (array_keys($map) as $sid) {
            $this->assertSame(self::SBX, self::$files[$sid]['owner'], '复制进沙箱企业');
        }
        $k = 'print:'.$app.'/'.$this->ids['print'];
        $this->assertNotSame($this->read(self::PROD)->hashOf($k), $this->read(self::SBX)->hashOf($k), '沙箱正文已改写成沙箱文件 id');
        $this->assertSame($this->read(self::PROD)->hashOf($k), $this->read(self::SBX, $map)->hashOf($k), '按映射读回 = 生产（回环比对不受影响）');
        // 重跑不重复复制
        $this->assertSame(0, app(OssCopier::class)->copyForClone(self::PROD, self::SBX, 2, $this->tenants->db(self::SBX), $this->tenants->docs(self::SBX), $this->tenants->names(), [$app], fn () => null)['copied']);

        // 伙伴在沙箱里新传了一张图
        $this->base();
        self::$files[77] = ['owner' => self::SBX, 'name' => 'new.png'];
        $sbxBody = $this->read(self::SBX)->get($k)['data']['body'];
        $sbxBody['extra'] = ['fileId' => 77];
        $this->emu(self::SBX)->updatePrintTemplate($app, $this->ids['print'], '带图模板', $sbxBody);
        $sub = $this->snapshot();
        $pub = $this->publish($sub, ['reviewer_iam_user_ids' => [2]]);
        $this->assertSame('SUCCEEDED', $pub->status, json_encode($pub->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $pub->result['oss_copied']);
        $prodBody = $this->read(self::PROD)->get($k)['data']['body'];
        $this->assertSame('/api/v1/oss/files/5/raw', $prodBody['cells'][0][0]['binding']['dataUrl'], '复制过的换回生产 id');
        $newId = $prodBody['extra']['fileId'];
        $this->assertNotSame(77, $newId);
        $this->assertSame(self::PROD, self::$files[$newId]['owner'], '沙箱新传的图复制进生产，生产不引用沙箱文件');
    }
}
