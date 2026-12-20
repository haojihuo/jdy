<?php

namespace Tests\Feature;

use App\Domain\Forms\MessagePush\FormMessagePushService;
use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Jdy2History\HistoryStore;
use App\Jdy2History\InstanceHistoryRecorder;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use MongoDB\Driver\Command;
use MongoDB\Driver\Manager;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（第四波 Z3 数据修改留痕）：在**真实 MySQL + MongoDB 临时库**上走 HTTP 路由端到端。
 *
 * 只在显式给出临时租户时运行（默认跳过，不碰任何库）：
 *   JDY2_E2E_COMPANY_ID=<n>，TENANT_DB_PREFIX + n 是专门建的临时库名（MySQL 与 Mongo 同名，名字里必须有 tmp）。
 *   缺的表（system_columns、form_designer_definitions）测试自己建；form_instances_index 由上游代码懒建。
 * 跑法见交接单 product/lowcode-handoff/Z3.md 第 4 节。消息推送换成空实现；workflow 用 Http::fake，其余外呼一律禁止。
 */
class Jdy2FormHistoryE2ETest extends TestCase
{
    private const SYSTEM = 1;

    private const SCHEMA = [
        ['id' => 'f_name', 'code' => 'name', 'type' => 'input_text', 'label' => '名称'],
        ['id' => 'f_qty', 'code' => 'qty', 'type' => 'number', 'label' => '数量'],
        ['id' => 'f_level', 'code' => 'level', 'type' => 'radio', 'label' => '等级',
            'specialSettings' => ['options' => [['label' => '重点', 'value' => 'a'], ['label' => '一般', 'value' => 'b']]]],
        ['id' => 'f_lock', 'code' => 'locked', 'type' => 'input_text', 'label' => '回写值', 'readonly' => true],
        ['id' => 'sf', 'code' => 'lines', 'type' => 'subform', 'label' => '明细'],
        ['id' => 'c_src', 'code' => 'src', 'type' => 'select_data', 'label' => '来源', 'parentId' => 'sf'],
        ['id' => 'c_price', 'code' => 'price', 'type' => 'number', 'label' => '单价', 'parentId' => 'sf'],
    ];

    private int $company = 0;

    private int $columnId = 0;

    private int $definitionId = 0;

    private string $db = '';

    /** @var list<string> */
    private array $wfCalls = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = (int) env('JDY2_E2E_COMPANY_ID', 0);
        if ($this->company <= 0) {
            $this->markTestSkipped('JDY2_E2E_COMPANY_ID 未设置：真实库端到端测试只在服务器 /tmp 临时库上跑');
        }
        config([
            'tenant.enabled' => true,
            'docgen.internal_token' => 'dg-test-token',
            'services.workflow.url' => 'http://wf.stub',
            'jdy2_form_history.enabled' => true,
            'jdy2_form_history.retention_days' => 0,
        ]);
        $this->wfCalls = [];
        Http::preventStrayRequests();
        Http::fake(['wf.stub/*' => function (ClientRequest $r) {
            $this->wfCalls[] = $r->url();
            if (str_contains($r->url(), '/approval-runtime/instance-state')) {
                return Http::response(['status' => 'running', 'initiator_id' => 9, 'editable_field_ids' => ['f_name'], 'hidden_field_ids' => []], 200);
            }

            return Http::response(['ok' => true], 200);
        }]);
        $push = \Mockery::mock(FormMessagePushService::class);
        $push->shouldReceive('captureAuthorization')->andReturn('');
        $push->shouldReceive('deferAfterInstanceSaved')->andReturnNull();
        $this->app->instance(FormMessagePushService::class, $push);

        $conns = app(TenantConnectionManager::class);
        $this->db = $conns->tenantMysqlDatabaseName($this->company);
        $this->assertStringContainsString('tmp', $this->db, '端到端测试只许跑在临时库上');
        $this->seedFixtures();
        app(HistoryStore::class)->dropForTests($this->company);
    }

    private function seedFixtures(): void
    {
        $conns = app(TenantConnectionManager::class);
        $conns->configureMysql($this->company);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $s = Schema::connection($conn);
        if (! $s->hasTable('system_columns')) {
            $s->create('system_columns', function ($t): void {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('system_app_id');
                $t->string('node_type', 32);
                $t->string('name', 128);
                $t->timestamps();
            });
        }
        if (! $s->hasTable('form_designer_definitions')) {
            $s->create('form_designer_definitions', function ($t): void {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('system_id');
                $t->unsignedBigInteger('column_id');
                $t->string('mongo_object_id', 24);
                $t->string('form_key', 64)->nullable();
                $t->string('title', 255)->nullable();
                $t->unsignedInteger('version')->default(1);
                $t->string('status', 32)->default('draft');
                $t->unsignedBigInteger('created_by')->default(0);
                $t->timestamps();
            });
        }
        $now = now();
        $this->columnId = (int) DB::connection($conn)->table('system_columns')->insertGetId([
            'system_app_id' => self::SYSTEM, 'node_type' => 'form', 'name' => 'z3', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $oid = app(TenantMongoWriter::class)->insertDocument($this->db, 'form_designer_schemas', ['schema' => ['fieldSchema' => self::SCHEMA]]);
        $this->definitionId = (int) DB::connection($conn)->table('form_designer_definitions')->insertGetId([
            'system_id' => self::SYSTEM, 'column_id' => $this->columnId, 'mongo_object_id' => $oid, 'form_key' => 'z3_'.$this->columnId,
            'title' => 'z3', 'version' => 1, 'status' => 'draft', 'created_by' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::purge($conn);
    }

    /** 每个请求只带这次给的头（测试基类的 withHeaders 会累积到后续请求上） */
    private function fresh(array $headers): static
    {
        $this->flushHeaders();

        return $this->withHeaders($headers);
    }

    /** @return array<string, string> */
    private function h(int $user = 9, array $extra = []): array
    {
        return ['X-Company-Id' => (string) $this->company, 'X-User-Id' => (string) $user, 'Authorization' => 'Bearer t'] + $extra;
    }

    /** @return array<string, string> 网关算好的权限头 */
    private function access(string $createdBy = '*', bool $read = true): array
    {
        return [
            'X-Form-Access-Enforce' => '1', 'X-Form-Data-Scope' => 'manage_all', 'X-Form-Created-By-In' => $createdBy,
            'X-Form-Can-Create' => '1', 'X-Form-Can-Read' => $read ? '1' : '0', 'X-Form-Can-Mutate' => '1', 'X-Form-Is-Super-Admin' => '0',
        ];
    }

    private function create(array $root, array $sub = [], int $user = 9): string
    {
        $r = $this->fresh($this->h($user))->postJson('/api/v1/forms/instances', [
            'definition_id' => $this->definitionId, 'submit_mode' => 'submit', 'root_values' => $root, 'subform_values' => $sub,
        ]);
        $r->assertStatus(201);

        return (string) $r->json('mongo_instance_id');
    }

    private function upd(string $id, array $body, int $user = 9): \Illuminate\Testing\TestResponse
    {
        return $this->fresh($this->h($user))->patchJson('/api/v1/forms/instances', [
            'definition_id' => $this->definitionId, 'mongo_instance_id' => $id,
        ] + $body);
    }

    /** @return list<array<string, mixed>> 最新在前 */
    private function history(string $id): array
    {
        return app(HistoryStore::class)->page($this->company, ['instance_id' => $id], 1, 50)['items'];
    }

    private function row(array $v): array
    {
        return array_merge(['src' => ['mongoInstanceId' => str_repeat('a', 24)], 'price' => 1], $v);
    }

    public function test_create_update_nochange_delete(): void
    {
        $id = $this->create(['name' => '甲', 'qty' => 5, 'level' => 'a'], ['sf' => [$this->row(['price' => 1]), $this->row(['price' => 2])]]);
        $h = $this->history($id);
        $this->assertCount(1, $h);
        $this->assertSame('create', $h[0]['op']);
        $this->assertSame('web', $h[0]['source']);
        $this->assertSame(9, $h[0]['actor_user_id']);
        $this->assertSame(9, $h[0]['instance_created_by']);
        $this->assertSame(['level', 'name', 'qty'], collect($h[0]['changes'])->pluck('code')->sort()->values()->all());

        // 改名称、数量不变（字符串数字）、子表第 2 行改价并加一行
        $this->upd($id, ['root_values' => ['name' => '乙', 'qty' => '5'],
            'subform_values' => ['sf' => [$this->row(['price' => 1]), $this->row(['price' => 20]), $this->row(['price' => 3])]]])->assertOk();
        $h = $this->history($id);
        $this->assertCount(2, $h);
        $this->assertSame('update', $h[0]['op']);
        $this->assertSame([['code' => 'name', 'label' => '名称', 'type' => 'input_text', 'before' => '甲', 'after' => '乙']], $h[0]['changes']);
        $sf = $h[0]['subform_summary'][0];
        $this->assertSame(['明细', 1, 1, 0], [$sf['label'], $sf['modified'], $sf['added'], $sf['removed']]);
        $this->assertSame(['row' => 2, 'code' => 'price', 'before' => 2, 'after' => 20], array_intersect_key($sf['cells'][0], array_flip(['row', 'code', 'before', 'after'])));
        $this->assertNotSame('', $h[0]['request_id']);

        // 原样再存一次：不记
        $this->upd($id, ['root_values' => ['name' => '乙', 'qty' => 5],
            'subform_values' => ['sf' => [$this->row(['price' => 1]), $this->row(['price' => 20]), $this->row(['price' => 3])]]])->assertOk();
        $this->assertCount(2, $this->history($id));

        // 校验失败（不写）：不记
        $this->upd($id, ['submit_mode' => 'bogus'])->assertStatus(422);
        $this->assertCount(2, $this->history($id));

        $this->fresh($this->h(11))->deleteJson('/api/v1/forms/instances', ['definition_id' => $this->definitionId, 'mongo_instance_id' => $id])->assertOk();
        $h = $this->history($id);
        $this->assertSame('delete', $h[0]['op']);
        $this->assertSame(11, $h[0]['actor_user_id']);
        $this->assertSame([], $h[0]['changes']);
    }

    public function test_draft_submit_records_status_change(): void
    {
        $r = $this->fresh($this->h())->postJson('/api/v1/forms/instances', [
            'definition_id' => $this->definitionId, 'submit_mode' => 'draft', 'root_values' => ['name' => 'x'],
        ])->assertStatus(201);
        $id = (string) $r->json('mongo_instance_id');
        $this->upd($id, ['submit_mode' => 'submit'])->assertOk();
        $h = $this->history($id);
        $this->assertSame(['from' => 'draft', 'to' => 'submitted'], $h[0]['status_change']);
        $this->assertSame([], $h[0]['changes']);
    }

    public function test_subform_line_endpoints(): void
    {
        $id = $this->create(['name' => 'a'], ['sf' => [$this->row(['price' => 1])]]);
        $this->fresh($this->h())->postJson('/api/v1/forms/instances/subform-lines', [
            'definition_id' => $this->definitionId, 'mongo_instance_id' => $id, 'subform_field_id' => 'sf', 'values' => $this->row(['price' => 7]),
        ])->assertStatus(201);
        $h = $this->history($id);
        $this->assertSame('subform_create', $h[0]['op']);
        $this->assertSame(1, $h[0]['subform_summary'][0]['added']);

        $lines = app(TenantMongoWriter::class)->findLimitedSorted($this->db, 'form_instance_lines', ['instance_id' => new \MongoDB\BSON\ObjectId($id)], ['line_no' => 1], 10);
        $lineId = (string) $lines[0]['_id'];
        $this->fresh($this->h())->patchJson('/api/v1/forms/instances/subform-lines', [
            'definition_id' => $this->definitionId, 'mongo_instance_id' => $id, 'mongo_line_id' => $lineId, 'values' => $this->row(['price' => 99]),
        ])->assertOk();
        $h = $this->history($id);
        $this->assertSame('subform_update', $h[0]['op']);
        $this->assertSame(99, $h[0]['subform_summary'][0]['cells'][0]['after']);

        $this->fresh($this->h())->deleteJson('/api/v1/forms/instances/subform-lines', [
            'definition_id' => $this->definitionId, 'mongo_instance_id' => $id, 'mongo_line_id' => $lineId,
        ])->assertOk();
        $h = $this->history($id);
        $this->assertSame('subform_delete', $h[0]['op']);
        $this->assertSame(1, $h[0]['subform_summary'][0]['removed']);
        $this->assertCount(4, $h);
    }

    public function test_docgen_writeback_fields_and_rows(): void
    {
        $key = str_repeat('b', 24);
        $id = $this->create(['name' => 'a'], ['sf' => [['src' => ['mongoInstanceId' => $key], 'price' => 1]]]);
        $base = ['company_id' => $this->company, 'system_id' => self::SYSTEM, 'column_id' => $this->columnId,
            'definition_id' => $this->definitionId, 'record_id' => $id];
        $hdr = ['X-Docgen-Internal-Token' => 'dg-test-token'];

        $this->fresh($hdr)->patchJson('/api/v1/internal/docgen/instances/fields', $base + ['set' => ['locked' => 'DG-001']])->assertOk();
        $h = $this->history($id);
        $this->assertSame(['system', 'docgen', 0, '系统'], [$h[0]['op'], $h[0]['source'], $h[0]['actor_user_id'], $h[0]['actor_name']]);
        $this->assertSame('DG-001', $h[0]['changes'][0]['after']);

        // 同样的值再写一遍：不记
        $this->fresh($hdr)->patchJson('/api/v1/internal/docgen/instances/fields', $base + ['set' => ['locked' => 'DG-001']])->assertOk();
        $this->assertCount(2, $this->history($id));

        // 跟随来源：改子表一行
        $this->fresh($hdr)->patchJson('/api/v1/internal/docgen/instances/rows', $base + [
            'subform_id' => 'sf', 'key_code' => 'src', 'rows' => [['key' => $key, 'set' => ['price' => 8]]],
        ])->assertOk();
        $h = $this->history($id);
        $this->assertSame('system', $h[0]['op']);
        $this->assertSame(8, $h[0]['subform_summary'][0]['cells'][0]['after']);
    }

    public function test_approver_edit_is_recorded_as_approval(): void
    {
        $id = $this->create(['name' => 'a', 'qty' => 1]);
        $conns = app(TenantConnectionManager::class);
        $conns->configureMysql($this->company);
        DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->table('system_columns')->where('id', $this->columnId)->update(['node_type' => 'flow_form']);
        DB::purge(TenantConnectionManager::MYSQL_CONNECTION);

        // 审批人 77 只被授权改 f_name；qty 被上游裁掉
        $this->upd($id, ['root_values' => ['name' => '审批改', 'qty' => 2]], 77)->assertOk();
        $this->assertTrue(collect($this->wfCalls)->contains(fn ($u) => str_contains($u, 'sync-form-data')));
        $h = $this->history($id);
        $this->assertSame(['approval', 'approval', 77], [$h[0]['op'], $h[0]['source'], $h[0]['actor_user_id']]);
        $this->assertSame(['name'], array_column($h[0]['changes'], 'code'));
    }

    public function test_history_failure_does_not_break_write(): void
    {
        $id = $this->create(['name' => 'a']);
        $broken = \Mockery::mock(HistoryStore::class);
        $broken->shouldReceive('insert')->andThrow(new \RuntimeException('mongo down'));
        $this->app->instance(HistoryStore::class, $broken);
        $this->app->forgetInstance(InstanceHistoryRecorder::class);

        $this->upd($id, ['root_values' => ['name' => 'b']])->assertOk();
        $main = app(TenantMongoWriter::class)->findOneById($this->db, 'form_instances', $id);
        $this->assertSame('b', $main['root_values']['name']);
    }

    public function test_disabled_switch(): void
    {
        config(['jdy2_form_history.enabled' => false]);
        $id = $this->create(['name' => 'a']);
        $this->upd($id, ['root_values' => ['name' => 'b']])->assertOk();
        $this->assertSame([], $this->history($id));
        $this->fresh($this->h() + $this->access())->getJson('/api/v1/forms/instances/history?definition_id='.$this->definitionId.'&mongo_instance_id='.$id)
            ->assertNotFound();
    }

    public function test_query_permissions(): void
    {
        $id = $this->create(['name' => 'a'], [], 9);
        $this->upd($id, ['root_values' => ['name' => 'b']])->assertOk();
        $url = '/api/v1/forms/instances/history?definition_id='.$this->definitionId.'&mongo_instance_id='.$id;

        $ok = $this->fresh($this->h() + $this->access())->getJson($url)->assertOk();
        $this->assertSame(2, $ok->json('total'));
        $this->assertSame('update', $ok->json('items.0.op'));
        // 按栏目查也行（网关不带 definition_id 时）
        $this->fresh($this->h() + $this->access('9'))
            ->getJson('/api/v1/forms/instances/history?system_id='.self::SYSTEM.'&column_id='.$this->columnId.'&mongo_instance_id='.$id)
            ->assertOk()->assertJsonPath('total', 2);

        // 没有网关权限头：拒绝（不像上游实例接口那样不设限）
        $this->fresh($this->h())->getJson($url)->assertForbidden();
        // 没有查看权
        $this->fresh($this->h() + $this->access('*', false))->getJson($url)->assertForbidden();
        // 数据范围外（只能看 12 号建的）
        $this->fresh($this->h() + $this->access('12'))->getJson($url)->assertNotFound();
        $this->fresh($this->h() + $this->access(''))->getJson($url)->assertNotFound();
        // 声明别的栏目：权限头是按别的栏目算的，看不到这个栏目的记录
        $this->fresh($this->h() + $this->access())
            ->getJson('/api/v1/forms/instances/history?system_id='.self::SYSTEM.'&column_id='.($this->columnId + 1000).'&mongo_instance_id='.$id)
            ->assertNotFound();
        // definition_id 和声明的栏目对不上：Jdy2FormAccessColumnGuard 拒绝
        $this->fresh($this->h() + $this->access())->getJson($url.'&column_id='.($this->columnId + 1000))->assertForbidden();
        // 别的企业：它的库里没有这条记录
        $this->fresh(['X-Company-Id' => (string) ($this->company + 100000), 'X-User-Id' => '9'] + $this->access())
            ->getJson('/api/v1/forms/instances/history?system_id='.self::SYSTEM.'&column_id='.$this->columnId.'&mongo_instance_id='.$id)
            ->assertNotFound();
        // 删除后：没有回收站，查不到
        $this->fresh($this->h())->deleteJson('/api/v1/forms/instances', ['definition_id' => $this->definitionId, 'mongo_instance_id' => $id])->assertOk();
        $this->fresh($this->h() + $this->access())->getJson($url)->assertNotFound();

        // 按表单查最近修改：按字段、操作人、数据范围筛
        $recent = '/api/v1/forms/instances/history/recent?definition_id='.$this->definitionId;
        $this->fresh($this->h() + $this->access())->getJson($recent)->assertOk()->assertJsonPath('total', 3);
        $this->fresh($this->h() + $this->access())->getJson($recent.'&field=name&op=update')->assertOk()->assertJsonPath('total', 1);
        $this->fresh($this->h() + $this->access())->getJson($recent.'&actor_user_id=123')->assertOk()->assertJsonPath('total', 0);
        $this->fresh($this->h() + $this->access('12'))->getJson($recent)->assertOk()->assertJsonPath('total', 0);
        $this->fresh($this->h() + $this->access())->getJson($recent.'&from='.now('Asia/Shanghai')->format('Y-m-d'))->assertOk()->assertJsonPath('total', 3);
        $this->fresh($this->h() + $this->access())->getJson($recent.'&to=2000-01-01')->assertOk()->assertJsonPath('total', 0);
        $this->fresh($this->h())->getJson($recent)->assertForbidden();
    }

    public function test_recorder_api_for_import(): void
    {
        $rec = app(InstanceHistoryRecorder::class);
        $iid = str_repeat('c', 24);
        $rec->record(self::SYSTEM, $this->columnId, $iid, 'import_update', ['name' => 'a', 'qty' => 1], ['name' => 'b', 'qty' => 1],
            self::SCHEMA, 9, 'import', ['company_id' => $this->company, 'subform_summary' => []]);
        $rec->record(self::SYSTEM, $this->columnId, $iid, 'import_update', ['name' => 'b'], ['name' => 'b'], self::SCHEMA, 9, 'import', ['company_id' => $this->company]);
        $rec->record(self::SYSTEM, $this->columnId, $iid, 'import_create', null, ['name' => 'z', 'level' => 'a'], self::SCHEMA, 9, 'import', ['company_id' => $this->company]);
        // 没给企业、也没有请求头：不记、不抛
        $rec->record(self::SYSTEM, $this->columnId, $iid, 'import_create', null, ['name' => 'z'], self::SCHEMA, 9, 'import');
        $h = $this->history($iid);
        $this->assertCount(2, $h);
        $this->assertSame(['import_create', 'import'], [$h[0]['op'], $h[0]['source']]);
        $this->assertSame(['name' => 'b'], ['name' => $h[1]['changes'][0]['after']]);
        $this->assertSame('等级', collect($h[0]['changes'])->firstWhere('code', 'level')['label']);
        $this->assertSame(9, $h[0]['instance_created_by']);

        // Z1 不传 company_id / instance_created_by 时：企业取请求头，创建人读主单
        $real = $this->create(['name' => 'r'], [], 9);
        $this->app['request']->headers->set('X-Company-Id', (string) $this->company);
        $rec->record(self::SYSTEM, $this->columnId, $real, 'import_update', ['name' => 'r'], ['name' => 's'], self::SCHEMA, 5, 'import', ['job_id' => 7]);
        $h = $this->history($real);
        $this->assertSame(['import_update', 5, 9, 7], [$h[0]['op'], $h[0]['actor_user_id'], $h[0]['instance_created_by'], $h[0]['job_id']]);
    }

    public function test_retention_ttl_index(): void
    {
        config(['jdy2_form_history.retention_days' => 30]);
        app(HistoryStore::class)->dropForTests($this->company);
        $id = $this->create(['name' => 'a']);
        $h = $this->history($id);
        $this->assertCount(1, $h);
        $m = new Manager(app(TenantConnectionManager::class)->buildMongoDsn());
        $idx = $m->executeCommand($this->db, new Command(['listIndexes' => HistoryStore::COLLECTION]))->toArray();
        $ttl = collect($idx)->first(fn ($i) => ($i->name ?? '') === 'jdy2_hist_ttl');
        $this->assertNotNull($ttl);
        $this->assertSame(0, (int) $ttl->expireAfterSeconds);
    }
}
