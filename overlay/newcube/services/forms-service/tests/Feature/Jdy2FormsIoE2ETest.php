<?php

namespace Tests\Feature;

use App\Domain\Forms\MessagePush\FormMessagePushService;
use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * jdy2 overlay（第四波 Z1）：Excel 导入导出在**真实 MySQL + MongoDB** 上端到端跑（经 HTTP 内核）。
 *
 * 只在显式给出临时租户时运行（默认跳过，不碰任何库）：
 *   JDY2_E2E_COMPANY_ID=1、JDY2_E2E_COMPANY_B=2、TENANT_DB_PREFIX=jdy2_tmp_z1_ → 库 jdy2_tmp_z1_1 / jdy2_tmp_z1_2（MySQL 与 Mongo 同名），
 *   库里预先建好 form_designer_definitions / form_instances_index / system_columns / form_serial_sequences / iam_user / org_dept
 *   （结构照线上租户库 mysqldump --no-data，不带数据）。跑法见交接单 product/lowcode-handoff/Z1.md 第 4 节。
 */
class Jdy2FormsIoE2ETest extends TestCase
{
    private const SYSTEM = 1;

    private int $company = 0;

    private int $columnId = 0;

    private int $definitionId = 0;

    private string $tag = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = (int) env('JDY2_E2E_COMPANY_ID', 0);
        if ($this->company <= 0) {
            $this->markTestSkipped('JDY2_E2E_COMPANY_ID 未设置：真实库端到端测试只在服务器 /tmp 临时库上跑');
        }
        config(['jdy2_audit.internal_token' => 'e2e-token', 'tenant.enabled' => true, 'jdy2_billing.enabled' => false, 'jdy2_forms_io.import_enabled' => true, 'jdy2_forms_io.export_enabled' => true]);
        Http::preventStrayRequests();
        $push = \Mockery::mock(FormMessagePushService::class);
        $push->shouldReceive('captureAuthorization')->andReturn('');
        $push->shouldReceive('deferAfterInstanceSaved')->andReturnNull();
        $this->app->instance(FormMessagePushService::class, $push);

        $this->tag = substr(bin2hex(random_bytes(4)), 0, 6);
        [$this->columnId, $this->definitionId] = $this->seedForm($this->company, 'form', 'Z1客户'.$this->tag, self::schema());
    }

    private static function schema(): array
    {
        return [
            ['id' => 'f_name', 'code' => 'name', 'type' => 'input_text', 'label' => '名称', 'required' => true, 'order' => 1],
            ['id' => 'f_amount', 'code' => 'amount', 'type' => 'number', 'label' => '金额', 'order' => 2],
            ['id' => 'f_status', 'code' => 'status', 'type' => 'radio', 'label' => '状态', 'order' => 3,
                'specialSettings' => ['options' => [['label' => '跟进', 'value' => 'follow'], ['label' => '关闭', 'value' => 'closed']]]],
            ['id' => 'f_day', 'code' => 'day', 'type' => 'date_time', 'label' => '日期', 'order' => 4, 'specialSettings' => ['dateFormat' => 'YYYY-MM-DD']],
            ['id' => 'f_owner', 'code' => 'owner', 'type' => 'member_picker', 'label' => '负责人', 'order' => 5],
            ['id' => 'f_dept', 'code' => 'dept', 'type' => 'department_picker', 'label' => '部门', 'order' => 6],
            ['id' => 'f_sn', 'code' => 'sn', 'type' => 'serial_number', 'label' => '编号', 'order' => 7],
            ['id' => 'sf', 'code' => 'lines', 'type' => 'subform', 'label' => '明细', 'order' => 8],
            ['id' => 'c_price', 'code' => 'price', 'type' => 'number', 'label' => '单价', 'parentId' => 'sf'],
        ];
    }

    /** @return array{0: int, 1: int} [栏目 id, 定义 id] */
    private function seedForm(int $company, string $nodeType, string $name, array $fieldSchema): array
    {
        $conns = app(TenantConnectionManager::class);
        $conns->configureMysql($company);
        $db = $conns->tenantMysqlDatabaseName($company);
        $this->assertStringContainsString('tmp', $db, '端到端测试只许跑在临时库上');
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $now = now();
        $columnId = (int) DB::connection($conn)->table('system_columns')->insertGetId([
            'system_app_id' => self::SYSTEM, 'parent_id' => null, 'node_type' => $nodeType, 'name' => $name, 'sort_no' => 1,
            'status' => 'active', 'created_by_user_id' => 1, 'updated_by_user_id' => 1, 'version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $oid = app(TenantMongoWriter::class)->insertDocument($db, 'form_designer_schemas', ['schema' => ['fieldSchema' => $fieldSchema]]);
        $defId = (int) DB::connection($conn)->table('form_designer_definitions')->insertGetId([
            'system_id' => self::SYSTEM, 'column_id' => $columnId, 'mongo_object_id' => $oid, 'form_key' => 'z1_'.$columnId,
            'title' => $name, 'version' => 1, 'status' => 'published', 'created_by' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return [$columnId, $defId];
    }

    private function seedUser(string $name, string $no, int $status = 1): int
    {
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $now = now();

        return (int) DB::connection($conn)->table('iam_user')->insertGetId([
            'company_id' => $this->company, 'user_id' => random_int(100000, 999999999), 'display_name' => $name, 'employee_no' => $no, 'employment_status' => $status,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function seedDept(string $name, int $parent = 0): int
    {
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $now = now();

        return (int) DB::connection($conn)->table('org_dept')->insertGetId([
            'company_id' => $this->company, 'parent_id' => $parent > 0 ? $parent : null, 'name' => $name, 'path' => '/', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /**
     * 网关会算好的头。
     *
     * @param  array<string, string>  $over
     */
    private function h(array $over = [], ?int $company = null): array
    {
        $this->flushHeaders();

        return array_merge([
            'X-Company-Id' => (string) ($company ?? $this->company), 'X-User-Id' => '7', 'Accept' => 'application/json',
            'X-Form-Access-Enforce' => '1', 'X-Form-Data-Scope' => 'all', 'X-Form-Created-By-In' => '*',
            'X-Form-Can-Create' => '1', 'X-Form-Can-Read' => '1', 'X-Form-Can-Mutate' => '1', 'X-Form-Is-Super-Admin' => '0',
            'X-Jdy2-Io-Admin' => '0', 'X-Internal-Service-Token' => (string) config('jdy2_audit.internal_token'),
        ], $over);
    }

    private function scope(array $extra = []): array
    {
        return array_merge(['definition_id' => $this->definitionId, 'system_id' => self::SYSTEM, 'column_id' => $this->columnId], $extra);
    }

    private function io(string $path, array $body, array $headers = [], ?int $company = null): TestResponse
    {
        return $this->withHeaders($this->h($headers, $company))->postJson('/api/v1/forms/instances'.$path, $this->scope($body));
    }

    private function settings(array $headers = []): TestResponse
    {
        return $this->withHeaders($this->h($headers))->getJson('/api/v1/forms/instances/io-settings?'.http_build_query($this->scope()));
    }

    private function startJob(int $rows, string $mode = 'skip', array $dedupe = ['name'], array $headers = []): int
    {
        $r = $this->io('/import/start', ['file_name' => 'a.xlsx', 'total_rows' => $rows, 'dedupe_fields' => $dedupe, 'dedupe_mode' => $mode], $headers);
        $r->assertOk();

        return (int) $r->json('data.job_id');
    }

    /** @param list<array<string, mixed>> $values */
    private function rows(array $values): array
    {
        $out = [];
        foreach ($values as $i => $v) {
            $out[] = ['row_no' => $i + 2, 'values' => $v];
        }

        return $out;
    }

    private function import(array $values, string $mode = 'skip', array $dedupe = ['name'], array $headers = []): TestResponse
    {
        $job = $this->startJob(count($values), $mode, $dedupe, $headers);
        $r = $this->io('/import/commit', ['job_id' => $job, 'batch_no' => 1, 'rows' => $this->rows($values)], $headers);
        $r->assertOk();
        $this->io('/import/finish', ['job_id' => $job], $headers)->assertOk();

        return $r;
    }

    private function mongoDocs(): array
    {
        $db = app(TenantConnectionManager::class)->tenantMysqlDatabaseName($this->company);

        return app(TenantMongoWriter::class)->findLimitedSorted($db, 'form_instances', ['column_id' => $this->columnId, 'status' => ['$ne' => 'deleted']], ['_id' => 1], 1000);
    }

    // ------------------------------------------------------------------ 设置 / 权限

    public function test_settings_lists_fields_and_permissions(): void
    {
        $r = $this->settings()->assertOk();
        $this->assertTrue($r->json('data.can_import'));
        $this->assertFalse($r->json('data.can_export'), '默认只有管理员能导出');
        $this->assertSame('admins', $r->json('data.export_scope'));
        $codes = array_column((array) $r->json('data.fields'), 'importable', 'code');
        $this->assertTrue($codes['name']);
        $this->assertFalse($codes['sn']);
        $this->assertFalse($codes['lines']);
        $this->assertArrayNotHasKey('price', $codes);
        $this->assertTrue($this->settings(['X-Jdy2-Io-Admin' => '1'])->json('data.can_export'));

        // 非管理员不能改导出范围；管理员改成 readers 后普通人能导出
        $this->withHeaders($this->h())->putJson('/api/v1/forms/instances/io-settings', $this->scope(['export_scope' => 'readers']))
            ->assertStatus(403)->assertJsonPath('code', 'FORM_IO_ADMIN_REQUIRED');
        $this->withHeaders($this->h(['X-Jdy2-Io-Admin' => '1']))->putJson('/api/v1/forms/instances/io-settings', $this->scope(['export_scope' => 'readers']))
            ->assertOk()->assertJsonPath('data.before', 'admins');
        $this->assertTrue($this->settings()->json('data.can_export'));
        $this->assertFalse($this->settings(['X-Form-Can-Read' => '0'])->json('data.can_export'));
    }

    public function test_requests_without_gateway_access_or_identity_are_refused(): void
    {
        $this->withHeaders($this->h(['X-Form-Access-Enforce' => '']))->postJson('/api/v1/forms/instances/export', $this->scope())
            ->assertStatus(403)->assertJsonPath('code', 'FORM_IO_ACCESS_REQUIRED');
        $this->withHeaders($this->h(['X-User-Id' => '']))->postJson('/api/v1/forms/instances/export', $this->scope())
            ->assertStatus(422);
        // 声明的栏目和定义不一致（权限头是按别的栏目算的）
        $this->withHeaders($this->h())->postJson('/api/v1/forms/instances/export', $this->scope(['column_id' => $this->columnId + 100000]))
            ->assertStatus(403);
        // 没有新增权限不能导入；没有查看权限不能导出
        $this->io('/import/start', ['file_name' => 'a.xlsx', 'total_rows' => 1, 'dedupe_mode' => 'skip'], ['X-Form-Can-Create' => '0'])
            ->assertStatus(403)->assertJsonPath('code', 'FORM_IMPORT_DENIED');
        $this->io('/import/preview', ['rows' => $this->rows([['name' => 'x']]), 'dedupe_mode' => 'skip'], ['X-Form-Can-Create' => '0'])
            ->assertStatus(403);
        $this->io('/export', [], ['X-Jdy2-Io-Admin' => '1', 'X-Form-Can-Read' => '0'])->assertStatus(403)->assertJsonPath('code', 'FORM_EXPORT_DENIED');
        $this->io('/export', [])->assertStatus(403)->assertJsonPath('code', 'FORM_EXPORT_DENIED');
    }

    public function test_feature_switches_return_404(): void
    {
        config(['jdy2_forms_io.import_enabled' => false, 'jdy2_forms_io.export_enabled' => false]);
        $this->io('/import/start', ['file_name' => 'a.xlsx', 'total_rows' => 1, 'dedupe_mode' => 'skip'])->assertStatus(404);
        $this->io('/import/preview', ['rows' => $this->rows([['name' => 'x']]), 'dedupe_mode' => 'skip'])->assertStatus(404);
        $this->io('/export', [], ['X-Jdy2-Io-Admin' => '1'])->assertStatus(404);
        $s = $this->settings()->assertOk();
        $this->assertFalse($s->json('data.can_import'));
        $this->assertFalse($s->json('data.can_export'));
    }

    public function test_flow_form_cannot_import_but_can_export(): void
    {
        [$col, $def] = $this->seedForm($this->company, 'flow_form', 'Z1流程'.$this->tag, self::schema());
        $scope = ['definition_id' => $def, 'system_id' => self::SYSTEM, 'column_id' => $col];
        $this->withHeaders($this->h())->postJson('/api/v1/forms/instances/import/start', $scope + ['file_name' => 'a.xlsx', 'total_rows' => 1, 'dedupe_mode' => 'skip'])
            ->assertStatus(422)->assertJsonPath('code', 'FORM_IMPORT_FLOW_UNSUPPORTED');
        $this->withHeaders($this->h(['X-Jdy2-Io-Admin' => '1']))->postJson('/api/v1/forms/instances/export', $scope)
            ->assertOk()->assertJsonPath('data.total', 0);
    }

    public function test_other_company_cannot_reach_this_form(): void
    {
        $b = (int) env('JDY2_E2E_COMPANY_B', 0);
        if ($b <= 0) {
            $this->markTestSkipped('JDY2_E2E_COMPANY_B 未设置');
        }
        $this->import([['name' => 'A公司数据'.$this->tag]]);
        foreach (['/export', '/import/start'] as $path) {
            $r = $this->io($path, ['file_name' => 'a.xlsx', 'total_rows' => 1, 'dedupe_mode' => 'skip'], ['X-Jdy2-Io-Admin' => '1'], $b);
            $this->assertContains($r->status(), [403, 404, 422], $r->getContent());
            $this->assertStringNotContainsString('A公司数据', (string) $r->getContent());
        }
        $r = $this->withHeaders($this->h([], $b))->getJson('/api/v1/forms/instances/io-jobs?'.http_build_query($this->scope()));
        $this->assertContains($r->status(), [403, 404, 422], $r->getContent());
    }

    // ------------------------------------------------------------------ 导入

    public function test_preview_converts_and_reports_errors_and_duplicates(): void
    {
        $uid = $this->seedUser('张三'.$this->tag, 'E'.$this->tag);
        $this->seedUser('李四'.$this->tag, 'L1'.$this->tag);
        $this->seedUser('李四'.$this->tag, 'L2'.$this->tag);
        $this->import([['name' => '已有'.$this->tag]]);

        $r = $this->io('/import/preview', ['dedupe_fields' => ['name'], 'dedupe_mode' => 'skip', 'rows' => $this->rows([
            ['name' => '新的'.$this->tag, 'amount' => '1,200', 'status' => '跟进', 'day' => 45356, 'owner' => '张三'.$this->tag],
            ['name' => '已有'.$this->tag],
            ['name' => '新的'.$this->tag],
            ['name' => 'x', 'amount' => 'abc'],
            ['name' => 'y', 'status' => '不存在'],
            ['name' => 'z', 'owner' => '李四'.$this->tag],
            ['amount' => 1],
            ['name' => str_repeat('长', 60)],
        ])])->assertOk();
        $rows = (array) $r->json('data.rows');
        $this->assertSame('ok', $rows[0]['status'], json_encode($rows[0], JSON_UNESCAPED_UNICODE));
        $this->assertSame('duplicate', $rows[1]['status']);
        $this->assertSame('existing', $rows[1]['duplicate_of']);
        $this->assertSame('duplicate', $rows[2]['status']);
        $this->assertSame('row', $rows[2]['duplicate_of']);
        $this->assertSame(2, $rows[2]['duplicate_row']);
        foreach ([3 => 'amount', 4 => 'status', 5 => 'owner', 6 => 'name', 7 => 'name'] as $i => $field) {
            $this->assertSame('error', $rows[$i]['status'], json_encode($rows[$i], JSON_UNESCAPED_UNICODE));
            $this->assertContains($field, array_column($rows[$i]['errors'], 'field'));
        }
        $this->assertSame(['ok' => 1, 'error' => 5, 'duplicate' => 2], $r->json('data.counts'));
        $this->assertGreaterThan(0, $uid);
    }

    /**
     * FD8 E02 F-01：带「选择数据」列的预览不再 500（SelectDataMatcher 回三元素）；F-09：被关联表单的草稿不参与匹配。
     */
    public function test_preview_with_select_data_column(): void
    {
        [$srcCol, $srcDef] = $this->seedForm($this->company, 'form', 'Z1产品'.$this->tag, [
            ['id' => 'p_name', 'code' => 'pname', 'type' => 'input_text', 'label' => '产品名称', 'order' => 1],
        ]);
        $db = app(TenantConnectionManager::class)->tenantMysqlDatabaseName($this->company);
        $mongo = app(TenantMongoWriter::class);
        $doc = fn (string $name, string $status) => ['system_id' => self::SYSTEM, 'column_id' => $srcCol, 'definition_id' => $srcDef,
            'status' => $status, 'created_by' => 7, 'root_values' => ['pname' => $name]];
        $mongo->insertDocument($db, 'form_instances', $doc('螺丝'.$this->tag, 'submitted'));
        $mongo->insertDocument($db, 'form_instances', $doc('螺母'.$this->tag, 'submitted'));
        $mongo->insertDocument($db, 'form_instances', $doc('螺母'.$this->tag, 'draft'));   // 草稿：不该让「螺母」变成多条
        $mongo->insertDocument($db, 'form_instances', $doc('垫片'.$this->tag, 'draft'));   // 只有草稿：找不到

        // 带选择数据字段的客户表
        [$this->columnId, $this->definitionId] = $this->seedForm($this->company, 'form', 'Z1客户SD'.$this->tag, [
            ['id' => 'f_name', 'code' => 'name', 'type' => 'input_text', 'label' => '名称', 'required' => true, 'order' => 1],
            ['id' => 'f_prod', 'code' => 'prod', 'type' => 'select_data', 'label' => '关联产品', 'order' => 2,
                'specialSettings' => ['sourceSystemId' => self::SYSTEM, 'sourceColumnId' => $srcCol, 'formDisplayFields' => ['产品名称']]],
        ]);
        config(['services.company.url' => 'http://company.stub']);
        Http::fake(fn () => Http::response(['can_read' => true, 'created_by_user_ids' => null], 200));

        $r = $this->io('/import/preview', ['dedupe_fields' => ['name'], 'dedupe_mode' => 'skip', 'rows' => $this->rows([
            ['name' => 'a'.$this->tag, 'prod' => '螺丝'.$this->tag],
            ['name' => 'b'.$this->tag, 'prod' => '螺母'.$this->tag],
            ['name' => 'c'.$this->tag, 'prod' => '垫片'.$this->tag],
            ['name' => 'd'.$this->tag, 'prod' => '不存在'.$this->tag],
            ['name' => 'e'.$this->tag],
        ])]);
        $r->assertOk();
        $rows = (array) $r->json('data.rows');
        $this->assertSame('ok', $rows[0]['status'], json_encode($rows[0], JSON_UNESCAPED_UNICODE));
        $this->assertSame('ok', $rows[1]['status'], json_encode($rows[1], JSON_UNESCAPED_UNICODE));
        $this->assertSame('error', $rows[2]['status']);
        $this->assertStringContainsString('找不到', $rows[2]['errors'][0]['message']);
        $this->assertSame('error', $rows[3]['status']);
        $this->assertSame('ok', $rows[4]['status']);

        $this->import([['name' => 'a'.$this->tag, 'prod' => '螺丝'.$this->tag]]);
        $saved = array_values(array_filter($this->mongoDocs(), fn ($d) => ($d['root_values']['name'] ?? '') === 'a'.$this->tag));
        $this->assertCount(1, $saved);
        $this->assertSame(24, strlen((string) ($saved[0]['root_values']['prod']['mongoInstanceId'] ?? '')));
        $this->assertSame('螺丝'.$this->tag, $saved[0]['root_values']['prod']['displaySnapshot']['产品名称'] ?? null);
    }

    public function test_commit_create_skip_update_and_create_modes(): void
    {
        $uid = $this->seedUser('王五'.$this->tag, 'W'.$this->tag);
        $dept = $this->seedDept('销售部'.$this->tag);
        $r = $this->import([
            ['name' => '甲'.$this->tag, 'amount' => '10', 'status' => '跟进', 'day' => '2024/3/5', 'owner' => '王五'.$this->tag, 'dept' => '销售部'.$this->tag],
            ['name' => '乙'.$this->tag, 'amount' => 'bad'],
            ['name' => '甲'.$this->tag, 'amount' => '99'],
        ]);
        $this->assertSame(['created_count' => 1, 'updated_count' => 0, 'skipped_count' => 1, 'failed_count' => 1], $r->json('data.counts'));
        $this->assertSame(1, $r->json('data.job.created_count'));
        $docs = $this->mongoDocs();
        $this->assertCount(1, $docs);
        $root = $docs[0]['root_values'];
        $this->assertSame('甲'.$this->tag, $root['name']);
        $this->assertEquals(10, $root['amount']);
        $this->assertSame('follow', $root['status']);
        $this->assertSame('2024-03-05', $root['day']);
        $this->assertSame((string) $uid, (string) $root['owner']['id']);
        $this->assertSame((string) $dept, (string) $root['dept']['id']);
        $this->assertSame('submitted', $docs[0]['status']);
        $this->assertSame(7, (int) $docs[0]['created_by']);

        // 合并更新：只覆盖有值的字段
        $u = $this->import([['name' => '甲'.$this->tag, 'amount' => '20', 'status' => '']], 'update');
        $this->assertSame(1, $u->json('data.counts.updated_count'));
        $root = $this->mongoDocs()[0]['root_values'];
        $this->assertEquals(20, $root['amount']);
        $this->assertSame('follow', $root['status']);

        // 仍然新增
        $c = $this->import([['name' => '甲'.$this->tag]], 'create');
        $this->assertSame(1, $c->json('data.counts.created_count'));
        $this->assertCount(2, $this->mongoDocs());
        // 现在有两条同名：更新模式无法确定更新哪条
        $x = $this->import([['name' => '甲'.$this->tag, 'amount' => '30']], 'update');
        $this->assertSame(1, $x->json('data.counts.failed_count'));
        $this->assertStringContainsString('无法确定', (string) $x->json('data.rows.0.errors.0.message'));

        // 记录里能看到
        $jobs = $this->withHeaders($this->h())->getJson('/api/v1/forms/instances/io-jobs?'.http_build_query($this->scope()))->assertOk();
        $this->assertGreaterThanOrEqual(4, (int) $jobs->json('data.total'));
        $this->assertSame('done', $jobs->json('data.items.0.status'));
    }

    public function test_update_outside_data_scope_is_refused(): void
    {
        $this->import([['name' => '别人的'.$this->tag, 'amount' => '1']], 'skip', ['name'], ['X-User-Id' => '99']);
        $scoped = ['X-Form-Created-By-In' => '7', 'X-Form-Data-Scope' => 'self'];
        $r = $this->import([['name' => '别人的'.$this->tag, 'amount' => '2']], 'update', ['name'], $scoped);
        // S05-01：看不到的记录不参与匹配，也不说「已有相同记录」；那条记录不动，这一行当新数据建
        $this->assertSame(1, $r->json('data.counts.created_count'));
        $this->assertStringNotContainsString('数据范围', (string) $r->getContent());
        $theirs = array_values(array_filter($this->mongoDocs(), static fn (array $d): bool => (int) $d['created_by'] === 99));
        $this->assertCount(1, $theirs);
        $this->assertEquals(1, $theirs[0]['root_values']['amount']);
        // 导出也看不到别人的
        $this->withHeaders($this->h(['X-Jdy2-Io-Admin' => '1']))->putJson('/api/v1/forms/instances/io-settings', $this->scope(['export_scope' => 'readers']))->assertOk();
        $e = $this->io('/export', [], $scoped)->assertOk();
        $this->assertSame(1, $e->json('data.total'));
        $this->assertEquals(2, $e->json('data.items.0.root_values.amount'));
        $all = $this->io('/export', [])->assertOk();
        $this->assertSame(2, $all->json('data.total'));
    }

    /** S05-01：预览对「撞上看不到的记录」和「没撞上」回答一样；跳过模式不回别人的记录编号 */
    public function test_import_does_not_reveal_records_out_of_scope(): void
    {
        $this->import([['name' => '机密客户'.$this->tag]], 'skip', ['name'], ['X-User-Id' => '99']);
        $theirs = (string) $this->mongoDocs()[0]['_id'];
        $scoped = ['X-Form-Created-By-In' => '7', 'X-Form-Data-Scope' => 'self'];
        $ask = fn (string $name) => $this->io('/import/preview', ['rows' => $this->rows([['name' => $name]]), 'dedupe_fields' => ['name'], 'dedupe_mode' => 'skip'], $scoped)
            ->assertOk()->json('data.rows.0.status');
        $this->assertSame($ask('没有的'.$this->tag), $ask('机密客户'.$this->tag));
        $r = $this->import([['name' => '机密客户'.$this->tag]], 'skip', ['name'], $scoped);
        $this->assertStringNotContainsString($theirs, (string) $r->getContent());
        // 自己的重复照样跳过
        $again = $this->import([['name' => '机密客户'.$this->tag]], 'skip', ['name'], $scoped);
        $this->assertSame(1, $again->json('data.counts.skipped_count'));
    }

    public function test_commit_batches_are_owned_and_not_replayed(): void
    {
        $job = $this->startJob(2);
        $this->io('/import/commit', ['job_id' => $job, 'batch_no' => 1, 'rows' => $this->rows([['name' => 'r1'.$this->tag]])])->assertOk();
        $this->io('/import/commit', ['job_id' => $job, 'batch_no' => 1, 'rows' => $this->rows([['name' => 'r1'.$this->tag]])])
            ->assertStatus(409)->assertJsonPath('code', 'FORM_IMPORT_BATCH_DONE');
        // 别人拿不到这个任务
        $this->io('/import/commit', ['job_id' => $job, 'batch_no' => 2, 'rows' => $this->rows([['name' => 'r2']])], ['X-User-Id' => '8'])
            ->assertStatus(404);
        // 超过登记的行数
        $this->io('/import/commit', ['job_id' => $job, 'batch_no' => 2, 'rows' => $this->rows([['name' => 'a'], ['name' => 'b']])])
            ->assertStatus(422);
        $this->io('/import/finish', ['job_id' => $job])->assertOk()->assertJsonPath('data.job.status', 'done');
        $this->io('/import/commit', ['job_id' => $job, 'batch_no' => 3, 'rows' => $this->rows([['name' => 'r3']])])->assertStatus(409);
    }

    public function test_limits_and_input_validation(): void
    {
        $this->io('/import/start', ['file_name' => 'a.xlsx', 'total_rows' => 5001, 'dedupe_mode' => 'skip'])
            ->assertStatus(422)->assertJsonPath('code', 'FORM_IMPORT_TOO_MANY');
        $this->io('/import/start', ['file_name' => 'a.xlsx', 'total_rows' => 1, 'dedupe_mode' => 'skip', 'dedupe_fields' => ['lines']])
            ->assertStatus(422)->assertJsonPath('code', 'FORM_IMPORT_DEDUPE_INVALID');
        $this->io('/import/start', ['file_name' => 'a.xlsx', 'total_rows' => 1, 'dedupe_mode' => 'skip', 'dedupe_fields' => ['name', 'amount', 'status', 'day']])
            ->assertStatus(422);
        $many = array_fill(0, 501, ['name' => 'x']);
        $this->io('/import/preview', ['rows' => $this->rows($many), 'dedupe_mode' => 'skip'])->assertStatus(422);
        $job = $this->startJob(300);
        $this->io('/import/commit', ['job_id' => $job, 'batch_no' => 1, 'rows' => $this->rows(array_fill(0, 201, ['name' => 'x']))])->assertStatus(422);
        // 单元格只能是标量；字段标识要规整
        $this->io('/import/preview', ['rows' => [['row_no' => 2, 'values' => ['name' => ['$gt' => '']]]], 'dedupe_mode' => 'skip'])->assertStatus(422);
        $this->io('/import/preview', ['rows' => [['row_no' => 2, 'values' => ['$where' => 'x']]], 'dedupe_mode' => 'skip'])->assertStatus(422);
        $wide = [];
        for ($i = 0; $i < 101; $i++) {
            $wide['c'.$i] = 'x';
        }
        $this->io('/import/preview', ['rows' => [['row_no' => 2, 'values' => $wide]], 'dedupe_mode' => 'skip'])->assertStatus(422);
        // 不能导入的字段（流水号、子表单）塞进来：这一行报错
        $p = $this->io('/import/preview', ['rows' => $this->rows([['name' => 'a', 'sn' => '1'], ['name' => 'b', 'price' => 1]]), 'dedupe_mode' => 'skip'])->assertOk();
        $this->assertSame('error', $p->json('data.rows.0.status'));
        $this->assertSame('error', $p->json('data.rows.1.status'));
        // 超长单元格
        config(['jdy2_forms_io.max_cell_chars' => 10]);
        $p = $this->io('/import/preview', ['rows' => $this->rows([['name' => str_repeat('a', 11)]]), 'dedupe_mode' => 'skip'])->assertOk();
        $this->assertSame('error', $p->json('data.rows.0.status'));

        // 导出上限
        $this->import([['name' => 'e1'.$this->tag], ['name' => 'e2'.$this->tag]], 'create', []);
        config(['jdy2_forms_io.max_export_rows' => 1]);
        $this->io('/export', [], ['X-Jdy2-Io-Admin' => '1'])->assertStatus(422)->assertJsonPath('code', 'FORM_EXPORT_TOO_MANY');
    }

    public function test_export_uses_list_filters_and_keeps_raw_values(): void
    {
        $this->import([
            ['name' => '=HYPERLINK("x")'.$this->tag, 'amount' => '5', 'status' => '关闭'],
            ['name' => '普通'.$this->tag, 'amount' => '8', 'status' => '跟进'],
        ], 'create', []);
        $r = $this->io('/export', [
            'filters' => [['fieldId' => 'status', 'operator' => 'eq', 'value' => 'closed']], 'filter_match_mode' => 'all',
            'field_types' => ['status' => 'radio'], 'sort_field' => 'amount', 'sort_order' => 'desc',
        ], ['X-Jdy2-Io-Admin' => '1'])->assertOk();
        $this->assertSame(1, $r->json('data.total'), (string) $r->getContent());
        // 原值返回（公式样式的文字由前端写文件时加引号）
        $this->assertSame('=HYPERLINK("x")'.$this->tag, $r->json('data.items.0.root_values.name'));
        $this->assertSame('Z1客户'.$this->tag, $r->json('data.form_title'));
        $this->assertStringNotContainsString('closed', (string) $r->json('data.filter_summary'));
        $k = $this->io('/export', ['keyword' => '普通', 'keyword_field_ids' => ['name']], ['X-Jdy2-Io-Admin' => '1'])->assertOk();
        $this->assertSame(1, $k->json('data.total'));
        $jobs = $this->withHeaders($this->h())->getJson('/api/v1/forms/instances/io-jobs?'.http_build_query($this->scope()))->assertOk();
        $this->assertSame('export', $jobs->json('data.items.0.type'));
    }

    // ------------------------------------------------------------------ 套餐接入（billing 全部 Http::fake）

    /** @var list<array{path: string, body: array<string, mixed>}> */
    private array $billingCalls = [];

    /**
     * @param  array<string, mixed>  $snapshot  权益快照（只放用得到的项）
     * @param  array<string, array{0: int, 1: array<string, mixed>}>  $check  /check 按 meter 回什么 [状态, body]
     */
    private array $bSnapshot = [];

    private array $bCheck = [];

    private bool $bDown = false;

    private bool $bFaked = false;

    /**
     * Http::fake 只装一次（多次 fake 会按装的先后匹配），之后改属性即可。
     *
     * @param  array<string, mixed>  $snapshot  权益快照（只放用得到的项）
     * @param  array<string, array{0: int, 1: array<string, mixed>}>  $check  /check 按 meter 回什么 [状态, body]
     */
    private function fakeBilling(array $snapshot, array $check = [], bool $down = false): void
    {
        config(['jdy2_billing.enabled' => true, 'jdy2_billing.url' => 'http://billing.stub', 'jdy2_billing.token' => 't', 'jdy2_billing.cache_ttl' => 60, 'jdy2_billing.down_seconds' => 0]);
        Cache::flush();
        $this->billingCalls = [];
        $this->bSnapshot = $snapshot;
        $this->bCheck = $check;
        $this->bDown = $down;
        if ($this->bFaked) {
            return;
        }
        $this->bFaked = true;
        Http::fake(function (ClientRequest $r) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            $this->billingCalls[] = ['path' => $path, 'body' => $r->data()];
            if ($this->bDown) {
                return Http::response('down', 503);
            }
            if (str_contains($path, '/entitlements/')) {
                return Http::response(['code' => 'OK', 'data' => $this->bSnapshot], 200);
            }
            if (str_ends_with($path, '/check')) {
                [$st, $body] = $this->bCheck[(string) ($r->data()['meter'] ?? '')] ?? [200, ['code' => 'OK', 'data' => ['allowed' => true]]];

                return Http::response($body, $st);
            }
            if (str_ends_with($path, '/commit')) {
                return Http::response(['code' => 'OK', 'data' => ['ok' => true]], 200);
            }

            return Http::response(['message' => 'unexpected'], 500);
        });
    }

    private static function snap(array $features, array $meters, bool $exempt = false, bool $enforce = true): array
    {
        return ['company_id' => 1, 'edition' => 'FREE', 'exempt' => $exempt, 'enforce' => $enforce, 'features' => $features, 'meters' => $meters];
    }

    /** @return list<array<string, mixed>> */
    private function commits(): array
    {
        return array_values(array_map(static fn ($c) => $c['body'], array_filter($this->billingCalls, static fn ($c) => str_ends_with($c['path'], '/commit'))));
    }

    public function test_billing_free_plan_cannot_import(): void
    {
        $denied = [403, ['code' => 'FEATURE_NOT_IN_PLAN', 'message' => '当前套餐未开通该功能', 'data' => ['feature' => 'f_form_import', 'upgrade_to' => 'BASIC']]];
        $this->fakeBilling(self::snap(['f_form_import' => 0, 'f_form_export' => 1], [
            'form_import_rows' => ['type' => 'FLOW', 'limit' => 0, 'used' => 0, 'available' => 0],
            'form_export_max_rows' => ['type' => 'CAP', 'limit' => 1000],
        ]), ['f_form_import' => $denied]);
        $s = $this->settings()->assertOk();
        $this->assertFalse($s->json('data.billing.import_allowed'));
        $this->assertSame(0, $s->json('data.billing.import_remaining'));
        $this->assertSame(1000, $s->json('data.billing.export_limit'));
        $this->assertTrue($s->json('data.can_import'), '权限仍是能导入，按钮显示，点开再提示升级');
        $this->io('/import/start', ['file_name' => 'a.xlsx', 'total_rows' => 1, 'dedupe_mode' => 'skip'])
            ->assertStatus(403)->assertJsonPath('code', 'FEATURE_NOT_IN_PLAN')->assertJsonPath('data.upgrade_to', 'BASIC');
        $this->io('/import/preview', ['rows' => $this->rows([['name' => 'x']]), 'dedupe_mode' => 'skip'])
            ->assertStatus(403)->assertJsonPath('code', 'FEATURE_NOT_IN_PLAN');
        $this->assertSame([], $this->mongoDocs());
    }

    public function test_billing_quota_exhausted_rejects_whole_batch_and_replay_is_not_counted_twice(): void
    {
        $this->fakeBilling(self::snap(['f_form_import' => 1, 'f_form_export' => 1], [
            'form_import_rows' => ['type' => 'FLOW', 'limit' => 3, 'used' => 1, 'available' => 2],
        ]), ['form_import_rows' => [402, ['code' => 'QUOTA_EXCEEDED', 'message' => '额度不足', 'data' => ['meter' => 'form_import_rows', 'limit' => 3, 'used' => 1, 'need' => 3, 'upgrade_to' => 'PRO']]]]);
        $this->assertSame(2, $this->settings()->json('data.billing.import_remaining'));

        $job = $this->startJob(5);
        // 这一批 3 行 > 剩余 2 行：整批拒绝，什么都不写
        $r = $this->io('/import/commit', ['job_id' => $job, 'batch_no' => 1, 'rows' => $this->rows([['name' => 'q1'.$this->tag], ['name' => 'q2'.$this->tag], ['name' => 'q3'.$this->tag]])]);
        $r->assertStatus(402)->assertJsonPath('code', 'QUOTA_EXCEEDED')->assertJsonPath('data.remaining', 2)->assertJsonPath('data.upgrade_to', 'PRO');
        $this->assertStringContainsString('剩余可导入 2 行', (string) $r->json('message'));
        $this->assertSame([], $this->mongoDocs());
        $this->assertSame([], $this->commits());

        // 2 行（1 新增 + 1 跳过）：放行，按实际新增+更新记 1 行
        $this->io('/import/commit', ['job_id' => $job, 'batch_no' => 2, 'rows' => $this->rows([['name' => 'q1'.$this->tag], ['name' => 'q1'.$this->tag]])])->assertOk()
            ->assertJsonPath('data.counts.created_count', 1);
        $commits = $this->commits();
        $this->assertCount(1, $commits);
        $this->assertSame('form_import_rows', $commits[0]['meter']);
        $this->assertSame(1, $commits[0]['qty']);
        $this->assertSame('forms-import:'.$this->company.':'.$job.':2', $commits[0]['idempotency_key']);
        // 重放同一批：409，不再记用量
        $this->io('/import/commit', ['job_id' => $job, 'batch_no' => 2, 'rows' => $this->rows([['name' => 'q1'.$this->tag]])])->assertStatus(409);
        $this->assertCount(1, $this->commits());
        $this->assertCount(1, $this->mongoDocs());
    }

    public function test_billing_switched_off_or_platform_company_is_not_limited(): void
    {
        $meters = [
            'form_import_rows' => ['type' => 'FLOW', 'limit' => 0, 'used' => 0, 'available' => 0],
            'form_export_max_rows' => ['type' => 'CAP', 'limit' => 1],
        ];
        $deny = ['f_form_import' => [403, ['code' => 'FEATURE_NOT_IN_PLAN', 'message' => 'x', 'data' => []]],
            'form_import_rows' => [402, ['code' => 'QUOTA_EXCEEDED', 'message' => 'x', 'data' => []]],
            'form_export_max_rows' => [402, ['code' => 'QUOTA_EXCEEDED', 'message' => 'x', 'data' => []]]];
        foreach (['enforce_off' => self::snap(['f_form_import' => 0], $meters, false, false), 'platform' => self::snap(['f_form_import' => 0], $meters, true)] as $case => $snap) {
            $this->fakeBilling($snap, $deny);
            $s = $this->settings()->assertOk();
            $this->assertTrue($s->json('data.billing.import_allowed'), $case);
            $this->assertSame(-1, $s->json('data.billing.import_remaining'), $case);
            $this->assertSame(10000, $s->json('data.billing.export_limit'), $case);
            $this->import([['name' => $case.$this->tag.'a'], ['name' => $case.$this->tag.'b']], 'create', []);
            $this->assertSame([], array_values(array_filter($this->billingCalls, static fn ($c) => str_ends_with($c['path'], '/check'))), $case);
        }
        $this->io('/export', [], ['X-Jdy2-Io-Admin' => '1'])->assertOk()->assertJsonPath('data.total', 4);
    }

    public function test_billing_export_limit_comes_from_plan(): void
    {
        $this->import([['name' => 'x1'.$this->tag], ['name' => 'x2'.$this->tag]], 'create', []);
        $this->fakeBilling(self::snap(['f_form_import' => 1, 'f_form_export' => 1], [
            'form_export_max_rows' => ['type' => 'CAP', 'limit' => 1],
        ]), ['form_export_max_rows' => [402, ['code' => 'QUOTA_EXCEEDED', 'message' => '单次导出最多行数额度不足', 'data' => ['meter' => 'form_export_max_rows', 'limit' => 1, 'need' => 2, 'upgrade_to' => 'BASIC']]]]);
        $this->assertSame(1, $this->settings(['X-Jdy2-Io-Admin' => '1'])->json('data.billing.plan_export_limit'));
        $this->io('/export', [], ['X-Jdy2-Io-Admin' => '1'])->assertStatus(402)->assertJsonPath('code', 'QUOTA_EXCEEDED')->assertJsonPath('data.limit', 1);
        // 套餐不含导出
        $this->fakeBilling(self::snap(['f_form_export' => 0], []), ['f_form_export' => [403, ['code' => 'FEATURE_NOT_IN_PLAN', 'message' => 'x', 'data' => []]]]);
        $this->io('/export', [], ['X-Jdy2-Io-Admin' => '1'])->assertStatus(403)->assertJsonPath('code', 'FEATURE_NOT_IN_PLAN');
        // billing 问不到：放行（同现有 forms 配额）
        $this->fakeBilling([], [], true);
        $this->io('/export', [], ['X-Jdy2-Io-Admin' => '1'])->assertOk()->assertJsonPath('data.total', 2);
    }
}
