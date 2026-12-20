<?php

namespace Tests\Feature;

use App\Domain\Forms\MessagePush\FormMessagePushService;
use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Jdy2Rules\FormRuleEngine;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * jdy2 overlay（第四波 Z2）：表单校验规则在**真实 MySQL + MongoDB** 上端到端跑（经 HTTP 内核走上游 FormInstancesController）。
 *
 * 只在显式给出临时租户时运行（默认跳过，不碰任何库）：
 *   JDY2_E2E_COMPANY_ID=1、JDY2_E2E_COMPANY_B=2、TENANT_DB_PREFIX=jdy2_tmp_z2_ → 库 jdy2_tmp_z2_1 / jdy2_tmp_z2_2（MySQL 与 Mongo 同名），
 *   库里预先建好 form_designer_definitions / form_instances_index / system_columns / form_serial_sequences（结构照线上租户库，不带数据）。
 *   并发用例另需 JDY2_E2E_PORT（194xx），会起一个临时 php -S。
 * 跑法见交接单 product/lowcode-handoff/Z2.md 第 4 节。
 */
class Jdy2FormRulesE2ETest extends TestCase
{
    private const SYSTEM = 1;

    private int $company = 0;

    private int $columnId = 0;

    private int $definitionId = 0;

    private int $customerColumn = 0;

    private int $customerDefinition = 0;

    private static function schema(int $customerColumn): array
    {
        return [
            ['id' => 'f_name', 'code' => 'name', 'type' => 'input_text', 'label' => '名称'],
            ['id' => 'f_city', 'code' => 'city', 'type' => 'input_text', 'label' => '城市'],
            ['id' => 'f_credit', 'code' => 'credit', 'type' => 'input_text', 'label' => '信用代码'],
            ['id' => 'f_idno', 'code' => 'idno', 'type' => 'input_text', 'label' => '身份证'],
            ['id' => 'f_amount', 'code' => 'amount', 'type' => 'number', 'label' => '金额'],
            ['id' => 'f_start', 'code' => 'start', 'type' => 'date_time', 'label' => '开始日期'],
            ['id' => 'f_end', 'code' => 'end', 'type' => 'date_time', 'label' => '结束日期'],
            ['id' => 'f_status', 'code' => 'status', 'type' => 'radio', 'label' => '状态',
                'specialSettings' => ['options' => [['label' => '跟进'], ['label' => '重点跟进'], ['label' => '关闭']]]],
            ['id' => 'f_remark', 'code' => 'remark', 'type' => 'textarea', 'label' => '备注'],
            ['id' => 'f_cust', 'code' => 'cust', 'type' => 'select_data', 'label' => '客户',
                'specialSettings' => ['sourceSystemId' => self::SYSTEM, 'sourceColumnId' => $customerColumn]],
            ['id' => 'sf', 'code' => 'lines', 'type' => 'subform', 'label' => '明细'],
            ['id' => 'c_price', 'code' => 'price', 'type' => 'number', 'label' => '单价', 'parentId' => 'sf'],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = (int) env('JDY2_E2E_COMPANY_ID', 0);
        if ($this->company <= 0) {
            $this->markTestSkipped('JDY2_E2E_COMPANY_ID 未设置：真实库端到端测试只在服务器 /tmp 临时库上跑');
        }
        config(['tenant.enabled' => true, 'jdy2_billing.enabled' => false, 'jdy2_form_rules.enabled' => true]);
        Http::preventStrayRequests();
        $push = \Mockery::mock(FormMessagePushService::class);
        $push->shouldReceive('captureAuthorization')->andReturn('');
        $push->shouldReceive('deferAfterInstanceSaved')->andReturnNull();
        $this->app->instance(FormMessagePushService::class, $push);

        [$this->customerColumn, $this->customerDefinition] = $this->seedForm($this->company, 'customer', [
            ['id' => 'k_name', 'code' => 'cname', 'type' => 'input_text', 'label' => '客户名'],
            ['id' => 'k_status', 'code' => 'cstatus', 'type' => 'radio', 'label' => '处置状态'],
        ]);
        [$this->columnId, $this->definitionId] = $this->seedForm($this->company, 'opportunity', self::schema($this->customerColumn));
    }

    /** @return array{0: int, 1: int} [栏目 id, 定义 id]；每个用例新栏目，互不干扰 */
    private function seedForm(int $company, string $name, array $fieldSchema, ?int $columnId = null): array
    {
        $conns = app(TenantConnectionManager::class);
        $conns->configureMysql($company);
        $db = $conns->tenantMysqlDatabaseName($company);
        $this->assertStringContainsString('tmp', $db, '端到端测试只许跑在临时库上');
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $now = now();
        if ($columnId === null) {
            $columnId = (int) DB::connection($conn)->table('system_columns')->insertGetId([
                'system_app_id' => self::SYSTEM, 'parent_id' => null, 'node_type' => 'form', 'name' => $name, 'sort_no' => 1,
                'status' => 'active', 'created_by_user_id' => 1, 'updated_by_user_id' => 1, 'version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $oid = app(TenantMongoWriter::class)->insertDocument($db, 'form_designer_schemas', ['schema' => ['fieldSchema' => $fieldSchema]]);
        $defId = (int) DB::connection($conn)->table('form_designer_definitions')->insertGetId([
            'system_id' => self::SYSTEM, 'column_id' => $columnId, 'mongo_object_id' => $oid, 'form_key' => $name.'_'.$columnId,
            'title' => $name, 'version' => 1, 'status' => 'published', 'created_by' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return [$columnId, $defId];
    }

    /** 每次请求的头都从零开始（withHeaders 会在测试实例上累积） */
    private function h(array $extra = [], ?int $company = null): array
    {
        $this->flushHeaders();

        return array_merge(['X-Company-Id' => (string) ($company ?? $this->company), 'X-User-Id' => '7', 'Accept' => 'application/json'], $extra);
    }

    private function addRule(array $rule, int $expect = 201, ?int $column = null): array
    {
        $r = $this->withHeaders($this->h())->postJson('/api/v1/forms/rules', $rule + ['system_id' => self::SYSTEM, 'column_id' => $column ?? $this->columnId]);
        $r->assertStatus($expect);

        return (array) $r->json('data.rule');
    }

    private function submit(array $root, string $mode = 'submit', array $headers = [], ?int $definitionId = null): TestResponse
    {
        return $this->withHeaders($this->h($headers))->postJson('/api/v1/forms/instances', [
            'definition_id' => $definitionId ?? $this->definitionId, 'submit_mode' => $mode, 'root_values' => $root,
        ]);
    }

    private function patchInst(string $id, array $root, ?string $mode = null, array $headers = []): TestResponse
    {
        $body = ['definition_id' => $this->definitionId, 'mongo_instance_id' => $id, 'root_values' => $root];
        if ($mode !== null) {
            $body['submit_mode'] = $mode;
        }

        return $this->withHeaders($this->h($headers))->patchJson('/api/v1/forms/instances', $body);
    }

    private function deleteInst(string $id, array $headers = []): TestResponse
    {
        return $this->withHeaders($this->h($headers))->deleteJson('/api/v1/forms/instances', [
            'definition_id' => $this->definitionId, 'mongo_instance_id' => $id,
        ]);
    }

    private function ok(TestResponse $r): string
    {
        $this->assertContains($r->status(), [200, 201], $r->getContent());

        return (string) ($r->json('mongo_instance_id') ?? '');
    }

    private function violation(TestResponse $r, ?string $field = null): array
    {
        $r->assertStatus(422);
        $this->assertSame('FORM_RULE_VIOLATION', $r->json('code'), $r->getContent());
        $errors = (array) $r->json('data.errors');
        $this->assertNotEmpty($errors);
        if ($field !== null) {
            $this->assertContains($field, array_column($errors, 'field'), $r->getContent());
        }

        return $errors;
    }

    // ------------------------------------------------------------------ 配置接口

    public function test_rule_crud_validation_order_and_listing(): void
    {
        $this->withHeaders($this->h())->postJson('/api/v1/forms/rules', [
            'system_id' => self::SYSTEM, 'column_id' => $this->columnId, 'type' => 'unique', 'config' => ['fields' => ['nope']],
        ])->assertStatus(422)->assertJsonPath('code', 'FORM_RULE_INVALID');
        $this->withHeaders($this->h())->postJson('/api/v1/forms/rules', [
            'system_id' => self::SYSTEM, 'column_id' => $this->columnId, 'type' => 'pattern',
            'config' => ['field' => 'name', 'preset' => 'custom', 'regex' => '(a+)+$'],
        ])->assertStatus(422)->assertJsonPath('data.errors', ['config.regex' => '自定义正则过于复杂（可能导致性能问题），请简化']);
        // 子表列不能用
        $this->addRule(['type' => 'unique', 'config' => ['fields' => ['price']]], 422);

        $a = $this->addRule(['type' => 'unique', 'name' => '名称唯一', 'config' => ['fields' => ['name']]]);
        $b = $this->addRule(['type' => 'range', 'config' => ['field' => 'amount', 'min' => ['kind' => 'value', 'value' => 0]]]);
        $this->assertNotSame($a['id'], $b['id']);

        $list = $this->withHeaders($this->h())->getJson('/api/v1/forms/rules?system_id=1&column_id='.$this->columnId)->assertOk();
        $this->assertSame([$a['id'], $b['id']], array_column((array) $list->json('data.rules'), 'id'));
        $this->assertContains('name', array_column((array) $list->json('data.fields'), 'code'));
        $this->assertNotContains('price', array_column((array) $list->json('data.fields'), 'code'));

        $this->withHeaders($this->h())->putJson('/api/v1/forms/rules/order', ['system_id' => 1, 'column_id' => $this->columnId, 'ids' => [$b['id'], $a['id']]])
            ->assertOk()->assertJsonPath('data.before.order', [$a['id'], $b['id']]);
        $patched = $this->withHeaders($this->h())->patchJson('/api/v1/forms/rules/'.$a['id'], ['system_id' => 1, 'column_id' => $this->columnId, 'message' => '名称重复啦'])
            ->assertOk();
        $this->assertSame('', $patched->json('data.before.message'));
        $this->assertSame('名称重复啦', $patched->json('data.rule.message'));
        $this->assertSame([$b['id'], $a['id']], array_column((array) $this->withHeaders($this->h())->getJson('/api/v1/forms/rules?system_id=1&column_id='.$this->columnId)->json('data.rules'), 'id'));

        $this->withHeaders($this->h())->deleteJson('/api/v1/forms/rules/'.$b['id'].'?system_id=1&column_id='.$this->columnId)->assertOk()
            ->assertJsonPath('data.before.id', $b['id']);
        // 别的栏目下删不到
        $this->withHeaders($this->h())->deleteJson('/api/v1/forms/rules/'.$a['id'].'?system_id=1&column_id='.$this->customerColumn)->assertStatus(404);

        // 试算（按试算的人对这张表的数据范围来，范围问 company-service）
        Http::fake(['*/publish/effective-access' => Http::response(['can_read' => true, 'created_by_user_ids' => null])]);
        $this->ok($this->submit(['name' => 'Dry']));
        $dry = $this->withHeaders($this->h())->postJson('/api/v1/forms/rules/dry-run', ['system_id' => 1, 'column_id' => $this->columnId, 'values' => ['name' => ' dry ']])->assertOk();
        $this->assertFalse($dry->json('data.passed'));
        $this->assertSame('名称重复啦', $dry->json('data.errors.0.message'));
        $dry2 = $this->withHeaders($this->h())->postJson('/api/v1/forms/rules/dry-run', ['system_id' => 1, 'column_id' => $this->columnId, 'values' => ['credit' => 'x'],
            'rule' => ['type' => 'pattern', 'config' => ['field' => 'credit', 'preset' => 'uscc']]])->assertOk();
        $this->assertSame('credit', $dry2->json('data.errors.0.field'));
    }

    public function test_other_company_cannot_see_or_touch_rules(): void
    {
        $b = (int) env('JDY2_E2E_COMPANY_B', 0);
        if ($b <= 0) {
            $this->markTestSkipped('JDY2_E2E_COMPANY_B 未设置');
        }
        $rule = $this->addRule(['type' => 'unique', 'config' => ['fields' => ['name']]]);
        // 别的企业：同样的 system / column 号在它的租户库里没有这张表单，看不到也改不了
        $this->withHeaders($this->h([], $b))->getJson('/api/v1/forms/rules?system_id=1&column_id='.$this->columnId)
            ->assertOk()->assertJsonPath('data.rules', []);
        $this->withHeaders($this->h([], $b))->patchJson('/api/v1/forms/rules/'.$rule['id'], ['system_id' => 1, 'column_id' => $this->columnId, 'enabled' => false])
            ->assertStatus(404);
        $this->withHeaders($this->h([], $b))->deleteJson('/api/v1/forms/rules/'.$rule['id'].'?system_id=1&column_id='.$this->columnId)->assertStatus(404);
        $this->assertTrue($this->withHeaders($this->h())->getJson('/api/v1/forms/rules?system_id=1&column_id='.$this->columnId)->json('data.rules.0.enabled'));
    }

    // ------------------------------------------------------------------ 六种规则

    public function test_unique_normalized_drafts_edit_delete(): void
    {
        $this->addRule(['type' => 'unique', 'config' => ['fields' => ['name']]]);
        $first = $this->ok($this->submit(['name' => 'ACME 1', 'city' => '杭州']));
        $this->violation($this->submit(['name' => ' ａｃｍｅ　１ ']), 'name');
        $this->violation($this->submit(['name' => 'acme 1']), 'name');
        // 草稿不校验；空值不参与
        $draft = $this->ok($this->submit(['name' => 'acme 1'], 'draft'));
        $this->ok($this->submit(['name' => '']));
        $this->ok($this->submit(['city' => '只有城市']));
        // 编辑自己：值不变、改大小写都可以
        $this->ok($this->patchInst($first, ['city' => '宁波']));
        $this->ok($this->patchInst($first, ['name' => 'Acme 1']));
        // 别的记录改成重复值不行
        $other = $this->ok($this->submit(['name' => 'Other']));
        $this->violation($this->patchInst($other, ['name' => 'ACME 1']), 'name');
        // 草稿转提交：按新提交查重
        $this->violation($this->patchInst($draft, [], 'submit'), 'name');
        // 删掉原记录后可以再用
        $this->ok($this->deleteInst($first));
        $this->ok($this->submit(['name' => 'acme 1']));
    }

    public function test_unique_combination_and_include_drafts(): void
    {
        $this->addRule(['type' => 'unique', 'config' => ['fields' => ['name', 'city'], 'include_drafts' => true]]);
        $this->ok($this->submit(['name' => '甲', 'city' => '杭州'], 'draft'));
        $this->violation($this->submit(['name' => '甲', 'city' => '杭州']), 'name');
        $this->ok($this->submit(['name' => '甲', 'city' => '宁波']));
        $this->ok($this->submit(['name' => '甲']));     // 组合里有空值：不参与
        $this->ok($this->submit(['name' => '甲']));
    }

    public function test_range_value_and_field(): void
    {
        $this->addRule(['type' => 'range', 'config' => ['field' => 'amount', 'min' => ['kind' => 'value', 'value' => 0], 'max' => ['kind' => 'value', 'value' => 100]]]);
        $this->addRule(['type' => 'range', 'config' => ['field' => 'end', 'min' => ['kind' => 'field', 'field' => 'start']]]);
        $this->ok($this->submit(['amount' => '50', 'start' => '2026-01-01', 'end' => '2026-01-31']));
        $e = $this->violation($this->submit(['amount' => '150']), 'amount');
        $this->assertStringContainsString('0 到 100', $e[0]['message']);
        $this->violation($this->submit(['amount' => -1]), 'amount');
        $e = $this->violation($this->submit(['start' => '2026-02-01', 'end' => '2026-01-31']), 'end');
        $this->assertStringContainsString('开始日期', $e[0]['message']);
        $this->ok($this->submit(['end' => '2026-01-31']));   // 引用的字段为空：不判
    }

    public function test_pattern_presets_and_custom(): void
    {
        $this->addRule(['type' => 'pattern', 'config' => ['field' => 'credit', 'preset' => 'uscc']]);
        $this->addRule(['type' => 'pattern', 'config' => ['field' => 'idno', 'preset' => 'id_card']]);
        $this->addRule(['type' => 'pattern', 'message' => '城市编码不对', 'config' => ['field' => 'city', 'preset' => 'custom', 'regex' => '^[A-Z]{2}\d{2}$', 'ignore_case' => true]]);
        $this->ok($this->submit(['credit' => '91350100M000100Y43', 'idno' => '11010519491231002X', 'city' => 'hz01']));
        $errors = $this->violation($this->submit(['credit' => '91350100M000100Y44', 'idno' => '110105194912310021', 'city' => 'hz1']));
        $this->assertSame(['credit', 'idno', 'city'], array_column($errors, 'field'));
        $this->assertSame('城市编码不对', $errors[2]['message']);
        // 很长的输入不会拖住
        $this->violation($this->submit(['city' => str_repeat('a', 3000)]), 'city');
    }

    public function test_required_if(): void
    {
        $this->addRule(['type' => 'required_if', 'config' => ['when' => ['field' => 'status', 'op' => 'in', 'value' => ['重点跟进', '关闭']], 'fields' => ['remark', 'amount']]]);
        $this->ok($this->submit(['status' => '跟进']));
        $errors = $this->violation($this->submit(['status' => '关闭']));
        $this->assertSame(['remark', 'amount'], array_column($errors, 'field'));
        $this->ok($this->submit(['status' => '关闭', 'remark' => '原因', 'amount' => 0]));
        // apply_on 默认含编辑：编辑时同样生效
        $id = $this->ok($this->submit(['status' => '跟进']));
        $this->violation($this->patchInst($id, ['status' => '关闭']), 'remark');
    }

    public function test_ref_precondition(): void
    {
        $db = app(TenantConnectionManager::class)->tenantMysqlDatabaseName($this->company);
        $mk = fn (string $status) => $this->ok($this->submit(['cname' => '客户'.$status, 'cstatus' => $status], 'submit', [], $this->customerDefinition));
        $good = $mk('重点跟进');
        $bad = $mk('一般');
        $this->addRule(['type' => 'ref_precondition', 'config' => ['field' => 'cust', 'target_field' => 'cstatus', 'op' => 'eq', 'value' => '重点跟进']]);
        $ref = fn (string $id) => ['mongoInstanceId' => $id, 'definitionId' => $this->customerDefinition, 'displaySnapshot' => []];
        $this->ok($this->submit(['cust' => $ref($good)]));
        $e = $this->violation($this->submit(['cust' => $ref($bad)]), 'cust');
        $this->assertStringContainsString('处置状态', $e[0]['message']);
        $this->violation($this->submit(['cust' => [$ref($good), $ref($bad)]]), 'cust');
        // 被关联记录删除后不允许
        $this->withHeaders($this->h())->deleteJson('/api/v1/forms/instances', ['definition_id' => $this->customerDefinition, 'mongo_instance_id' => $good])->assertOk();
        $this->violation($this->submit(['cust' => $ref($good)]), 'cust');
        // 指向别的表单的记录（伪造 id）不认
        $foreign = $this->ok($this->submit(['name' => '不是客户']));
        $this->violation($this->submit(['cust' => $ref($foreign)]), 'cust');
        $this->ok($this->submit(['cust' => null]));
        $this->assertNotSame('', $db);
    }

    public function test_lock_fields_whole_delete_and_super_admin(): void
    {
        $this->addRule(['type' => 'lock', 'config' => ['when' => ['field' => 'status', 'op' => 'eq', 'value' => '关闭'], 'fields' => ['amount']]]);
        $id = $this->ok($this->submit(['status' => '关闭', 'amount' => 10, 'remark' => 'a']));
        $this->violation($this->patchInst($id, ['amount' => 11]), 'amount');
        $this->ok($this->patchInst($id, ['remark' => 'b', 'amount' => '10']));       // 值没变不算改
        $this->ok($this->deleteInst($id));                                             // 没勾锁删除
        $open = $this->ok($this->submit(['status' => '跟进', 'amount' => 10]));
        $this->ok($this->patchInst($open, ['amount' => 12]));                          // 不满足锁定条件

        $whole = $this->addRule(['type' => 'lock', 'config' => ['date' => ['field' => 'start', 'days' => 0, 'mode' => 'expired'], 'lock_delete' => true, 'exempt_super_admin' => true]]);
        $old = $this->ok($this->submit(['start' => '2020-01-01', 'remark' => 'x']));
        $e = $this->violation($this->patchInst($old, ['remark' => 'y']));
        $this->assertNull($e[0]['field']);
        $this->violation($this->deleteInst($old));
        // 改子表行也算改记录
        $this->violation($this->withHeaders($this->h())->postJson('/api/v1/forms/instances/subform-lines', [
            'definition_id' => $this->definitionId, 'mongo_instance_id' => $old, 'subform_field_id' => 'sf', 'values' => ['price' => 1],
        ]));
        // 草稿编辑同样受锁
        $draft = $this->ok($this->submit(['start' => '2020-01-01'], 'draft'));
        $this->violation($this->patchInst($draft, ['remark' => 'z'], 'draft'));
        // 企业超管不受限（权限头由网关算好带来）
        $admin = ['X-Form-Access-Enforce' => '1', 'X-Form-Created-By-In' => '*', 'X-Form-Can-Create' => '1', 'X-Form-Can-Read' => '1',
            'X-Form-Can-Mutate' => '1', 'X-Form-Is-Super-Admin' => '1'];
        $this->ok($this->patchInst($old, ['remark' => 'y'], null, $admin));
        $this->ok($this->deleteInst($old, $admin));
        $this->assertNotSame('', $whole['id']);
        // 未来日期不锁
        $future = $this->ok($this->submit(['start' => date('Y-m-d', strtotime('+3 days'))]));
        $this->ok($this->patchInst($future, ['remark' => 'ok']));
    }

    public function test_draft_only_checks_lock_and_permissions_come_first(): void
    {
        $this->addRule(['type' => 'pattern', 'config' => ['field' => 'credit', 'preset' => 'uscc']]);
        $draft = $this->ok($this->submit(['credit' => 'bad'], 'draft'));
        $this->ok($this->patchInst($draft, ['credit' => 'still bad'], 'draft'));
        $this->violation($this->patchInst($draft, [], 'submit'), 'credit');

        // 没有新增权限：返回 403，而不是先报规则错误
        $noCreate = ['X-Form-Access-Enforce' => '1', 'X-Form-Created-By-In' => '*', 'X-Form-Can-Create' => '0', 'X-Form-Can-Read' => '1', 'X-Form-Can-Mutate' => '1'];
        $this->submit(['credit' => 'bad'], 'submit', $noCreate)->assertStatus(403);
        // 记录不在数据范围内：交给控制器（404），不泄露规则判断
        $id = $this->ok($this->submit(['credit' => '91350100M000100Y43']));
        $scoped = ['X-Form-Access-Enforce' => '1', 'X-Form-Created-By-In' => '999', 'X-Form-Can-Create' => '1', 'X-Form-Can-Read' => '1', 'X-Form-Can-Mutate' => '1'];
        $r = $this->patchInst($id, ['credit' => 'bad'], null, $scoped);
        $this->assertContains($r->status(), [403, 404], $r->getContent());
    }

    public function test_disabled_rule_switch_and_broken_field(): void
    {
        $rule = $this->addRule(['type' => 'pattern', 'config' => ['field' => 'credit', 'preset' => 'uscc']]);
        $this->violation($this->submit(['credit' => 'bad']));
        $this->withHeaders($this->h())->patchJson('/api/v1/forms/rules/'.$rule['id'], ['system_id' => 1, 'column_id' => $this->columnId, 'enabled' => false])->assertOk();
        $this->ok($this->submit(['credit' => 'bad']));
        $this->withHeaders($this->h())->patchJson('/api/v1/forms/rules/'.$rule['id'], ['system_id' => 1, 'column_id' => $this->columnId, 'enabled' => true])->assertOk();

        // 表单新版本删掉了 credit 字段：规则自动不生效、列表里标出被删字段
        $schema = array_values(array_filter(self::schema($this->customerColumn), static fn ($f) => $f['code'] !== 'credit'));
        $this->seedForm($this->company, 'opportunity', $schema, $this->columnId);
        $this->ok($this->submit(['credit' => 'bad']));
        $list = $this->withHeaders($this->h())->getJson('/api/v1/forms/rules?system_id=1&column_id='.$this->columnId)->assertOk();
        $this->assertSame(['credit'], $list->json('data.rules.0.broken_fields'));
        $this->assertFalse($list->json('data.rules.0.effective'));

        // 总开关关掉：接口 404，提交不校验
        $this->addRule(['type' => 'unique', 'config' => ['fields' => ['name']]]);
        $this->ok($this->submit(['name' => 'dup']));
        config(['jdy2_form_rules.enabled' => false]);
        $this->withHeaders($this->h())->getJson('/api/v1/forms/rules?system_id=1&column_id='.$this->columnId)->assertStatus(404)
            ->assertJsonPath('code', 'FORM_RULES_DISABLED');
        $this->ok($this->submit(['name' => 'dup']));
    }

    public function test_engine_api_for_import(): void
    {
        $rule = $this->addRule(['type' => 'unique', 'config' => ['fields' => ['name', 'city']]]);
        $this->addRule(['type' => 'pattern', 'apply_on' => ['create', 'update'], 'config' => ['field' => 'credit', 'preset' => 'uscc']]);
        $this->ok($this->submit(['name' => 'A', 'city' => 'B']));

        $engine = app(FormRuleEngine::class)->forCompany($this->company);
        $this->assertSame([['name', 'city']], $engine->uniqueFieldGroups(self::SYSTEM, $this->columnId));
        $fs = (array) $engine->latestFieldSchema(self::SYSTEM, $this->columnId);
        $errors = $engine->validate(self::SYSTEM, $this->columnId, $fs, ['name' => 'a', 'city' => 'b', 'credit' => 'bad'], null, 'import', null, 7, false);
        // 格式规则不在导入场景：只报唯一
        $this->assertSame([['field' => 'name', 'rule_id' => $rule['id'], 'message' => '「名称」+「城市」的组合已存在相同的值，不能重复']], $errors);
        $this->assertSame([], $engine->validate(self::SYSTEM, $this->columnId, $fs, ['name' => 'a', 'city' => 'c'], null, 'import', null, 7, false));
        $this->assertSame('ran', $engine->withUniqueLocks(self::SYSTEM, $this->columnId, ['name' => 'x', 'city' => 'y'], fn () => 'ran'));
        // 嵌套（同一连接上同名锁可重入）
        $this->assertSame('inner', $engine->withUniqueLocks(self::SYSTEM, $this->columnId, ['name' => 'x', 'city' => 'y'],
            fn () => $engine->withUniqueLocks(self::SYSTEM, $this->columnId, ['name' => ' X ', 'city' => 'Y'], fn () => 'inner')));
    }

    // ------------------------------------------------------------------ 并发

    /** 起一个多 worker 的 php -S，同时发 N 个相同值的提交：唯一规则下只能成功 1 个 */
    public function test_unique_is_concurrency_safe_over_real_http(): void
    {
        $port = (int) env('JDY2_E2E_PORT', 0);
        if ($port < 19400 || $port > 19499) {
            $this->markTestSkipped('JDY2_E2E_PORT（194xx）未设置');
        }
        $this->addRule(['type' => 'unique', 'config' => ['fields' => ['name']]]);

        $env = array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '8', 'BILLING_ENABLED' => 'false', 'CRONTAB_API_BASE_URL' => '', 'APP_ENV' => 'testing']);
        $proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$port, '-t', base_path('public')], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, base_path(), $env);
        $this->assertIsResource($proc);
        try {
            $up = false;
            for ($i = 0; $i < 50 && ! $up; $i++) {
                usleep(100000);
                $up = @fsockopen('127.0.0.1', $port) !== false;
            }
            $this->assertTrue($up, 'php -S 没起来');

            $n = 8;
            $mh = curl_multi_init();
            $handles = [];
            for ($i = 0; $i < $n; $i++) {
                $ch = curl_init('http://127.0.0.1:'.$port.'/api/v1/forms/instances');
                curl_setopt_array($ch, [
                    CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'X-Company-Id: '.$this->company, 'X-User-Id: 7'],
                    CURLOPT_POSTFIELDS => json_encode(['definition_id' => $this->definitionId, 'submit_mode' => 'submit', 'root_values' => ['name' => $i % 2 ? '并发客户' : ' 并发客户 ']]),
                ]);
                curl_multi_add_handle($mh, $ch);
                $handles[] = $ch;
            }
            do {
                curl_multi_exec($mh, $running);
                curl_multi_select($mh, 0.2);
            } while ($running > 0);
            $codes = array_map(static fn ($ch) => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), $handles);
            $bodies = array_map(static fn ($ch) => (string) curl_multi_getcontent($ch), $handles);
            curl_multi_close($mh);

            sort($codes);
            $this->assertSame(1, count(array_filter($codes, static fn ($c) => $c === 201)), implode(',', $codes).' '.implode(' | ', $bodies));
            $this->assertSame($n - 1, count(array_filter($codes, static fn ($c) => $c === 422)), implode(',', $codes));
            // 库里确实只有一条
            $db = app(TenantConnectionManager::class)->tenantMysqlDatabaseName($this->company);
            $count = app(TenantMongoWriter::class)->countDocuments($db, 'form_instances', ['column_id' => $this->columnId, 'root_values.name' => ['$in' => ['并发客户', ' 并发客户 ']], 'status' => 'submitted']);
            $this->assertSame(1, $count);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
        }
    }
}
