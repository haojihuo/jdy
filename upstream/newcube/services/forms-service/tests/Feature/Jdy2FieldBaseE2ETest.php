<?php

namespace Tests\Feature;

use App\Domain\Forms\MessagePush\FormMessagePushService;
use App\Domain\Forms\WorkflowRuntimeClient;
use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Jdy2\FieldBase;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** jdy2 overlay：保存时逐字段比对。审批服务用替身。真实 MySQL + MongoDB 临时库；没给 JDY2_E2E_COMPANY_ID 就跳过。 */
class Jdy2FieldBaseE2ETest extends TestCase
{
    private const CONN = TenantConnectionManager::MYSQL_CONNECTION;

    private int $company = 0;

    private int $def = 0;

    private int $column = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = (int) env('JDY2_E2E_COMPANY_ID', 0);
        if ($this->company <= 0) {
            $this->markTestSkipped('JDY2_E2E_COMPANY_ID 未设置');
        }
        config(['tenant.enabled' => true, 'jdy2_billing.enabled' => false, 'jdy2_form_rules.enabled' => true, 'jdy2_automation.enabled' => true, 'jdy2_automation.companies' => []]);
        Http::preventStrayRequests();
        $push = \Mockery::mock(FormMessagePushService::class);
        $push->shouldReceive('captureAuthorization')->andReturn('');
        $push->shouldReceive('deferAfterInstanceSaved')->andReturnNull();
        $this->app->instance(FormMessagePushService::class, $push);
        $this->assertStringContainsString('tmp', $this->conn()->getDatabaseName(), '只许跑在临时库上');
        $this->form('form');
    }

    private function conn(): \Illuminate\Database\Connection
    {
        app(TenantConnectionManager::class)->configureMysql($this->company);

        return DB::connection(self::CONN);
    }

    private function form(string $type): void
    {
        $db = $this->conn();
        $now = now();
        $this->column = (int) $db->table('system_columns')->insertGetId(['system_app_id' => 1, 'parent_id' => null, 'node_type' => $type, 'name' => 't', 'sort_no' => 1, 'status' => 'active',
            'created_by_user_id' => 1, 'updated_by_user_id' => 1, 'version' => 1, 'created_at' => $now, 'updated_at' => $now]);
        $oid = app(TenantMongoWriter::class)->insertDocument($db->getDatabaseName(), 'form_designer_schemas', ['schema' => ['fieldSchema' => [
            ['id' => 'f_a', 'code' => 'a', 'type' => 'input_text', 'label' => '意见'], ['id' => 'f_b', 'code' => 'b', 'type' => 'input_text', 'label' => '备注'],
            ['id' => 'f_n', 'code' => 'n', 'type' => 'number', 'label' => '金额'], ['id' => 'f_rich', 'code' => 'rich', 'type' => 'rich_text', 'label' => '说明'],
            ['id' => 'f_pick', 'code' => 'pick', 'type' => 'select_multiple', 'label' => '多选'], ['id' => 'f_secret', 'code' => 'secret', 'type' => 'input_text', 'label' => '底价'],
            ['id' => 'f_day', 'code' => 'day', 'type' => 'date', 'label' => '日期'],
            ['id' => 'sf', 'code' => 'lines', 'type' => 'subform', 'label' => '明细'], ['id' => 'c', 'code' => 'c', 'type' => 'input_text', 'label' => '列', 'parentId' => 'sf'],
            ['id' => 'q', 'code' => 'q', 'type' => 'number', 'label' => '数', 'parentId' => 'sf']]]]);
        $this->def = (int) $db->table('form_designer_definitions')->insertGetId(['system_id' => 1, 'column_id' => $this->column, 'mongo_object_id' => $oid, 'form_key' => 't_'.$this->column, 'title' => 't',
            'version' => 1, 'status' => 'published', 'created_by' => 1, 'created_at' => $now, 'updated_at' => $now]);
    }

    /** 只看得到自己数据的人：审批人多半是这样 */
    private array $access = [];

    private function send(string $method, array $body, int $user = 7): TestResponse
    {
        $this->flushHeaders();

        return $this->withHeaders($this->access + ['Authorization' => 'Bearer x', 'X-Company-Id' => (string) $this->company, 'X-User-Id' => (string) $user, 'X-System-Id' => '1', 'Accept' => 'application/json'])
            ->json($method, '/api/v1/forms/instances', ['definition_id' => $this->def] + $body);
    }

    /** 建一张已提交的单；流程表单不经过启动审批，直接改状态 */
    private function create(array $root = ['a' => '1', 'b' => '1'], array $lines = [['c' => 'x', 'q' => 1], ['c' => 'y', 'q' => 2]]): string
    {
        $id = (string) $this->send('POST', ['submit_mode' => 'draft', 'root_values' => $root, 'subform_values' => ['sf' => $lines]])->assertSuccessful()->json('mongo_instance_id');
        $this->raw($id, ['status' => 'submitted']);
        $this->conn()->table('form_instances_index')->where('mongo_instance_id', $id)->update(['status' => 'submitted']);

        return $id;
    }

    private function patchIt(string $id, array $body, int $user = 7): TestResponse
    {
        return $this->send('PATCH', ['mongo_instance_id' => $id] + $body, $user);
    }

    private function doc(string $id): array
    {
        $db = $this->conn()->getDatabaseName();
        $m = new Manager('mongodb://127.0.0.1:27017');
        $d = json_decode(json_encode($m->executeQuery($db.'.form_instances', new Query(['_id' => new ObjectId($id)]))->toArray()[0]), true);
        $d['lines'] = array_map(static fn ($l) => json_decode(json_encode($l->values), true), $m->executeQuery($db.'.form_instance_lines', new Query(['instance_id' => new ObjectId($id)], ['sort' => ['line_no' => 1]]))->toArray());

        return $d;
    }

    private function raw(string $id, array $set): void
    {
        $w = new BulkWrite;
        $w->update(['_id' => new ObjectId($id)], ['$set' => $set]);
        (new Manager('mongodb://127.0.0.1:27017'))->executeBulkWrite($this->conn()->getDatabaseName().'.form_instances', $w);
    }

    public function test_values_that_count_as_the_same(): void
    {
        $same = [[1, '1'], [1.5, '1.50'], [0, '0'], [null, ''], [null, []], ['', []], [' a ', 'a'], [1.0, 1], [['x' => 1, 'y' => null], ['y' => '', 'x' => '1']], [[1, 2], ['1', '2']], [['x' => []], []], [[['q' => 1]], [['q' => '1', 'z' => null]]]];
        $diff = [[0, null], [0, ''], [false, null], [false, 0], [true, 1], ['007', '7'], ['a', 'A'], [[1, 2], [2, 1]], [[1], [1, 2]], [['a' => 1], ['a' => 2]], ['2026-12-23', '2026-12-24'], [1, 2], [0.1, 0.2], [9007199254740993, 9007199254740992]];
        foreach ($same as [$a, $b]) {
            $this->assertTrue(FieldBase::same($a, $b) && FieldBase::same($b, $a), json_encode([$a, $b]));
        }
        foreach ($diff as [$a, $b]) {
            $this->assertFalse(FieldBase::same($a, $b) || FieldBase::same($b, $a), json_encode([$a, $b]));
        }
    }

    public function test_without_the_parameter_nothing_changes(): void
    {
        $id = $this->create();
        $this->patchIt($id, ['root_values' => ['a' => '甲']])->assertOk();
        $this->patchIt($id, ['root_values' => ['a' => '乙'], 'subform_values' => ['sf' => [['c' => 'only']]]])->assertOk();
        $this->assertSame(['乙', 1], [$this->doc($id)['root_values']['a'], count($this->doc($id)['lines'])]);
        $this->assertSame(0, $this->doc($id)[FieldBase::LINES]['at'], '写完明细记号要归零');
        $this->patchIt($id, ['root_values' => ['a' => '丙'], 'base_values' => []])->assertOk();
        $this->patchIt($id, ['root_values' => ['a' => '丁'], 'base_values' => null, 'base_subform_values' => null])->assertOk();
        // 多带了这次没改的字段：不比
        $this->patchIt($id, ['root_values' => ['a' => '戊'], 'base_values' => ['b' => '不对的旧值'], 'base_subform_values' => ['sf' => []]])->assertOk();
    }

    public function test_conflict_names_the_field_and_writes_nothing(): void
    {
        $id = $this->create();
        $this->patchIt($id, ['root_values' => ['a' => '甲'], 'base_values' => ['a' => '1']])->assertOk();
        $was = $this->doc($id);
        $r = $this->patchIt($id, ['root_values' => ['a' => '乙', 'b' => '乙'], 'base_values' => ['a' => '1', 'b' => '1']])->assertStatus(409)->assertJsonPath('code', 'INSTANCE_FIELD_CONFLICT')
            ->assertJsonPath('message', '「意见」已被别人改过，没有保存')->assertJsonPath('data.conflicts', [['field' => 'a', 'label' => '意见']]);
        $this->assertStringNotContainsString('甲', json_encode($r->json(), JSON_UNESCAPED_UNICODE));
        $this->assertSame($was, $this->doc($id));
        // 只改没被动过的字段：两边都留下。存完以后页面没换「意见」的旧值，接着改「意见」照样拦住
        $this->patchIt($id, ['root_values' => ['b' => '乙'], 'base_values' => ['b' => '1']])->assertOk();
        $this->patchIt($id, ['root_values' => ['a' => '丙'], 'base_values' => ['a' => '1']])->assertStatus(409);
        // 要存的已经是库里的样子：算成功
        $this->patchIt($id, ['root_values' => ['a' => '甲'], 'base_values' => ['a' => '1']])->assertOk();
        $this->assertSame(['甲', '乙'], [$this->doc($id)['root_values']['a'], $this->doc($id)['root_values']['b']]);
        // 清空也算改
        $this->patchIt($id, ['root_values' => ['a' => ''], 'base_values' => ['a' => '甲']])->assertOk();
        $this->patchIt($id, ['root_values' => ['a' => '丙'], 'base_values' => ['a' => '甲']])->assertStatus(409);
    }

    public function test_lines_are_compared_as_a_whole(): void
    {
        $id = $this->create();
        $base = [['c' => 'x', 'q' => '1'], ['q' => 2, 'c' => 'y', 'other' => '']];
        $this->patchIt($id, ['subform_values' => ['sf' => [['c' => 'x', 'q' => 1], ['c' => 'y', 'q' => 2], ['c' => 'z', 'q' => 3]]], 'base_subform_values' => ['sf' => $base]])->assertOk();
        $was = $this->doc($id);
        foreach ([[['c' => 'x', 'q' => 9]], []] as $rows) {
            $this->patchIt($id, ['subform_values' => ['sf' => $rows], 'base_subform_values' => ['sf' => $base]])->assertStatus(409)->assertJsonPath('data.conflicts', [['field' => 'sf', 'label' => '明细']]);
        }
        $this->assertSame($was, $this->doc($id));
        $this->patchIt($id, ['root_values' => ['a' => '不碰明细'], 'base_values' => ['a' => '1']])->assertOk();
        $this->assertCount(3, $this->doc($id)['lines']);
    }

    /** 老数据、富文本、日期、多选：页面原样带回来的旧值不能误报 */
    public function test_no_false_alarm_for_untouched_values(): void
    {
        $id = $this->create(['a' => 'x', 'n' => '12.50', 'rich' => '<p>好<script>alert(1)</script></p>', 'pick' => ['1', '2'], 'day' => '2026-12-23']);
        $this->raw($id, ['root_values.rich' => '<p onclick="x()">老数据</p><script>1</script>', 'root_values.a' => '  两头有空格 ', 'root_values.b' => null]);
        $now = $this->doc($id)['root_values'];
        $new = ['a' => 'y', 'n' => 13, 'rich' => '<p>新</p>', 'pick' => ['2'], 'day' => '2026-12-24', 'b' => '填了'];
        $this->patchIt($id, ['root_values' => $new, 'base_values' => array_intersect_key($now, $new)])->assertOk();
        $this->patchIt($id, ['root_values' => ['rich' => '<p>再新</p>'], 'base_values' => ['rich' => '<p>新</p><script>2</script>']])->assertOk();
    }

    public function test_approver_hidden_fields_and_failed_sync(): void
    {
        $this->form('flow_form');
        $ok = true;
        $sent = [];
        $wf = \Mockery::mock(WorkflowRuntimeClient::class)->shouldIgnoreMissing(['ok' => true]);
        $wf->shouldReceive('instanceState')->andReturnUsing(fn () => ['ok' => true, 'status' => 'running', 'initiator_id' => 1, 'resume_mode' => null, 'editable_field_ids' => ['f_a', 'sf'], 'hidden_field_ids' => ['f_secret', 'q']]);
        $wf->shouldReceive('syncFormData')->andReturnUsing(function (...$a) use (&$ok, &$sent): array {
            $sent[] = $a[4];

            return ['ok' => $ok, 'error' => '断了'];
        });
        $this->app->instance(WorkflowRuntimeClient::class, $wf);
        $id = $this->create(['a' => '1', 'secret' => '100', 'b' => '1']);
        // 没权限的字段、隐藏的字段带了旧值也不比、不提
        $this->patchIt($id, ['root_values' => ['a' => '2', 'secret' => '1', 'b' => '9'], 'base_values' => ['a' => '1', 'secret' => '错的', 'b' => '错的']])->assertOk();
        $this->assertSame(['2', '100', '1'], [$this->doc($id)['root_values']['a'], $this->doc($id)['root_values']['secret'], $this->doc($id)['root_values']['b']]);
        // 明细里有隐藏列：页面带来的旧值里没有它，不能因此误报
        $this->patchIt($id, ['subform_values' => ['sf' => [['c' => 'x'], ['c' => 'y']]], 'base_subform_values' => ['sf' => [['c' => 'x'], ['c' => 'y']]]])->assertOk();
        $n = count($sent);
        $r = $this->patchIt($id, ['root_values' => ['a' => '3'], 'base_values' => ['a' => '1']])->assertStatus(409);
        $this->assertStringNotContainsString('底价', (string) $r->json('message'));
        $this->assertSame([$n + 1, '2'], [count($sent), end($sent)['a']], '拦下时把审批里的旧值补成单子上的，不带这次要改的');
        // 同步失败：单子已经存上，再点一次不能被拦
        $ok = false;
        $this->patchIt($id, ['root_values' => ['a' => '4'], 'base_values' => ['a' => '2']])->assertStatus(502)->assertJsonPath('code', 'APPROVAL_SYNC_FAILED')->assertJsonPath('saved', true);
        $this->assertSame('4', $this->doc($id)['root_values']['a']);
        $ok = true;
        $this->patchIt($id, ['root_values' => ['a' => '4'], 'base_values' => ['a' => '2']])->assertOk();
        $this->assertSame('4', end($sent)['a']);
    }

    /** 同一个人接连存两次：第一次的值服务端整理过，也不能把自己拦住 */
    public function test_saving_twice_never_blocks_yourself(): void
    {
        $id = $this->create();
        $day = ['value' => '2026-12-23 08:00', 'timezone' => ''];
        $steps = [['n', ' 12.50 ', '13'], ['a', "  两边有空格\t", 'x'], ['rich', '<p onclick="x()">好<script>1</script></p>', '<p>改</p>'], ['pick', [], ['1']], ['pick', ['1', null], ['2']], ['b', '', 'y'], ['day', $day, '2026-12-24']];
        foreach ($steps as [$code, $first, $second]) {
            $this->patchIt($id, ['root_values' => [$code => $first], 'base_values' => [$code => $this->doc($id)['root_values'][$code] ?? null]])->assertOk();
            $this->patchIt($id, ['root_values' => [$code => $second], 'base_values' => [$code => $first]])->assertOk();
        }
        $rows = [['c' => ' 甲 ', 'q' => '1.50'], ['c' => '', 'q' => null]];
        $this->patchIt($id, ['subform_values' => ['sf' => $rows], 'base_subform_values' => ['sf' => $this->doc($id)['lines']]])->assertOk()->assertJsonPath('subform_values.sf.0.q', 1.5);
        $this->patchIt($id, ['subform_values' => ['lines' => [['c' => '乙']]], 'base_subform_values' => ['lines' => $rows]])->assertOk();
        $this->patchIt($id, ['subform_values' => ['lines' => [['c' => '丙']]], 'base_subform_values' => ['lines' => $rows]])->assertStatus(409);
    }

    /** 别人明细写到一半断了：记号一分钟内让人稍后再试，过了就不认 */
    public function test_line_mark_expires(): void
    {
        $id = $this->create();
        $body = ['subform_values' => ['sf' => [['c' => 'k', 'q' => 5]]], 'base_subform_values' => ['sf' => [['c' => 'x', 'q' => 1], ['c' => 'y', 'q' => 2]]]];
        $this->raw($id, [FieldBase::LINES => ['id' => 'other', 'at' => time()]]);
        $this->patchIt($id, $body)->assertStatus(409)->assertJsonPath('code', 'INSTANCE_STALE');
        $this->patchIt($id, ['root_values' => ['a' => '主表照存'], 'base_values' => ['a' => '1']])->assertOk();
        $this->raw($id, [FieldBase::LINES => ['id' => 'other', 'at' => time() - 61]]);
        $this->patchIt($id, $body)->assertOk();
        $this->assertCount(1, $this->doc($id)['lines']);
    }

    private function rule(array $x): void
    {
        $this->flushHeaders();
        $this->withHeaders(['X-Company-Id' => (string) $this->company, 'X-User-Id' => '7', 'Accept' => 'application/json'])
            ->postJson('/api/v1/forms/rules', ['system_id' => 1, 'column_id' => $this->column] + $x)->assertStatus(201);
    }

    private function approver(array $editable, string $mode = 'running'): void
    {
        $wf = \Mockery::mock(WorkflowRuntimeClient::class)->shouldIgnoreMissing(['ok' => true]);
        $wf->shouldReceive('instanceState')->andReturn(['ok' => true, 'status' => $mode, 'initiator_id' => 7, 'resume_mode' => null, 'editable_field_ids' => $editable, 'hidden_field_ids' => ['f_secret']]);
        $wf->shouldReceive('syncFormData')->andReturn(['ok' => true, 'changed' => 1]);
        $this->app->instance(WorkflowRuntimeClient::class, $wf);
    }

    /** 审批人保存也过校验规则；没改到的字段上本来就有的问题，不挡他 */
    public function test_approver_save_obeys_rules_and_returns_no_document(): void
    {
        $this->form('flow_form');
        $id = $this->create(['a' => '1', 'n' => 5, 'secret' => 'S-100']);   // 备注没填
        $this->rule(['type' => 'range', 'config' => ['field' => 'n', 'max' => ['kind' => 'value', 'value' => 100]]]);
        $this->rule(['type' => 'required_if', 'config' => ['when' => ['field' => 'secret', 'op' => 'eq', 'value' => 'S-100'], 'fields' => ['b']]]);
        $this->approver(['f_a', 'f_n']);
        $this->access = ['X-User-Id' => '8', 'X-Form-Access-Enforce' => '1', 'X-Form-Data-Scope' => 'self', 'X-Form-Created-By-In' => '8', 'X-Form-Can-Create' => '1', 'X-Form-Can-Read' => '1', 'X-Form-Can-Mutate' => '1'];
        $this->patchIt($id, ['root_values' => ['n' => 99999], 'base_values' => ['n' => 5]])->assertStatus(422)->assertJsonPath('code', 'FORM_RULE_VIOLATION');
        $this->assertSame(5, $this->doc($id)['root_values']['n']);
        $r = $this->patchIt($id, ['root_values' => ['n' => ' 50 '], 'base_values' => ['n' => 5]])->assertOk();
        $this->assertSame([['n' => 50], true], [$r->json('root_values'), ! str_contains($r->getContent(), 'S-100')], '只回这次存的');
        $r = $this->patchIt($id, ['root_values' => ['a' => '2']])->assertOk();
        $this->assertSame([null, null], [$r->json('root_values'), $r->json('subform_values')]);
    }

    /** 授权只写了整张明细、没写到列：行能增能删能改，不能悄悄还原 */
    public function test_approver_granted_the_whole_table(): void
    {
        $this->form('flow_form');
        $id = $this->create();
        $this->approver(['sf']);
        $this->patchIt($id, ['subform_values' => ['sf' => [['c' => '改', 'q' => 9], ['c' => 'y', 'q' => 2], ['c' => '加', 'q' => 3]]]])->assertOk();
        $this->assertSame([['c' => '改', 'q' => 9], ['c' => 'y', 'q' => 2], ['c' => '加', 'q' => 3]], $this->doc($id)['lines']);
        // 路由里缓存着旧控制器，不清掉会接着用上一次的授权
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            $route->flushController();
        }
        $this->approver(['q']);   // 只授权了一列：别的列不动，不能加行
        $this->patchIt($id, ['subform_values' => ['sf' => [['c' => 'H', 'q' => 1], ['c' => 'H', 'q' => 1], ['c' => 'H', 'q' => 1]]]])->assertOk();
        $this->assertSame(['改', 'y', '加'], array_column($this->doc($id)['lines'], 'c'));
        $this->assertSame([1, 1, 1], array_column($this->doc($id)['lines'], 'q'));
        $this->patchIt($id, ['subform_values' => ['sf' => [['q' => 1]]]])->assertStatus(422);
    }

    /** 整张明细可编辑、有一列对他隐藏：看得见的列能改、隐藏列不动、行不能增删；不能回成功却没存 */
    public function test_approver_granted_a_table_with_a_hidden_column(): void
    {
        $this->form('flow_form');
        $id = $this->create();
        $wf = \Mockery::mock(WorkflowRuntimeClient::class)->shouldIgnoreMissing(['ok' => true]);
        $wf->shouldReceive('instanceState')->andReturn(['ok' => true, 'status' => 'running', 'initiator_id' => 1, 'resume_mode' => null, 'editable_field_ids' => ['sf'], 'hidden_field_ids' => ['q']]);
        $wf->shouldReceive('syncFormData')->andReturn(['ok' => true]);
        $this->app->instance(WorkflowRuntimeClient::class, $wf);
        $r = $this->patchIt($id, ['subform_values' => ['sf' => [['c' => '改'], ['c' => 'y']]], 'base_subform_values' => ['sf' => [['c' => 'x'], ['c' => 'y']]]])->assertOk();
        $this->assertSame([['c' => '改', 'q' => 1], ['c' => 'y', 'q' => 2]], $this->doc($id)['lines']);
        $this->assertSame([['c' => '改'], ['c' => 'y']], $r->json('subform_values.sf'));
        foreach ([[['c' => '改']], [['c' => '改'], ['c' => 'y'], ['c' => 'z']]] as $rows) {
            $this->patchIt($id, ['subform_values' => ['sf' => $rows]])->assertStatus(422);
        }
    }

    /** 明细删光了，审批那边也要收到「没有行」；只授权一列、行数被别人改过，是「被别人改过」不是「你加了行」 */
    public function test_rows_removed_or_added_reach_the_approval(): void
    {
        $this->form('flow_form');
        $id = $this->create();
        $sent = [];
        $grant = ['sf'];
        $wf = \Mockery::mock(WorkflowRuntimeClient::class)->shouldIgnoreMissing(['ok' => true]);
        $wf->shouldReceive('instanceState')->andReturnUsing(function () use (&$grant): array {
            return ['ok' => true, 'status' => 'running', 'initiator_id' => 1, 'resume_mode' => null, 'editable_field_ids' => $grant, 'hidden_field_ids' => []];
        });
        $wf->shouldReceive('syncFormData')->andReturnUsing(function (...$a) use (&$sent): array {
            $sent[] = [$a[4], $a[5] ?? false];

            return ['ok' => true];
        });
        $this->app->instance(WorkflowRuntimeClient::class, $wf);
        $two = [['c' => 'x', 'q' => 1], ['c' => 'y', 'q' => 2]];
        $this->patchIt($id, ['subform_values' => ['sf' => []], 'base_subform_values' => ['sf' => $two]])->assertOk();
        $this->assertSame([[], []], [end($sent)[0]['lines'] ?? '没带', end($sent)[0]['_subforms']['sf'] ?? '没带']);
        $this->patchIt($id, ['subform_values' => ['sf' => $two], 'base_subform_values' => ['sf' => []]])->assertOk();
        // 别人又加了一行，这个人的页面上还是两行，只能改「数」
        $this->patchIt($id, ['subform_values' => ['sf' => [...$two, ['c' => '新', 'q' => 3]]], 'base_subform_values' => ['sf' => $two]])->assertOk();
        $grant = ['q'];
        $n = count($sent);
        $mine = [['c' => 'x', 'q' => 9], ['c' => 'y', 'q' => 2]];
        $hist = fn (): int => count((new Manager('mongodb://127.0.0.1:27017'))->executeQuery($this->conn()->getDatabaseName().'.jdy2_instance_history', new Query([]))->toArray());
        $seen = $hist();
        $this->assertGreaterThan(0, $seen, '存成功的有留痕');
        $this->patchIt($id, ['subform_values' => ['sf' => $mine], 'base_subform_values' => ['sf' => $two]])->assertStatus(409)->assertJsonPath('code', 'INSTANCE_FIELD_CONFLICT')->assertJsonPath('data.conflicts.0.label', '明细');
        $this->assertSame([$n + 1, true, 3], [count($sent), end($sent)[1], count(end($sent)[0]['lines'])], '拦下时把行数补给审批');
        $this->assertSame($seen, $hist(), '被拦下、只是补旧值：修改历史不能多一条');
        $this->patchIt($id, ['subform_values' => ['sf' => [$two[0]]], 'base_subform_values' => ['sf' => $two]])->assertStatus(422);
        $this->patchIt($id, ['subform_values' => ['sf' => $mine]])->assertStatus(422);
    }

    /** 撤回以后存草稿：还没填完也能存，只查锁定 */
    public function test_draft_after_revoke_only_checks_locks(): void
    {
        $this->form('flow_form');
        $id = $this->create(['a' => '1', 'n' => 500]);
        $this->rule(['type' => 'range', 'config' => ['field' => 'n', 'max' => ['kind' => 'value', 'value' => 100]]]);
        $this->approver([], 'revoked');
        $this->patchIt($id, ['root_values' => ['b' => '先存着'], 'submit_mode' => 'draft'])->assertOk();
        $this->assertSame('draft', $this->doc($id)['status']);
    }

    public static function races(): array
    {
        return ['同一个字段' => ['same'], '三个人改不同字段' => ['apart'], '同一张明细' => ['lines'], '一个改明细一个改主表' => ['mixed'], '老页面没带旧值和新页面同时改明细' => ['old'], '两个老页面都没带旧值' => ['bare'], '两个人改成一样的' => ['equal'], '一边改一边删' => ['delete'],
            '配了校验规则改不同字段' => ['ruled'], '同一次明细保存连点三下' => ['thrice'], '老页面整单照存和新页面改明细' => ['whole']];
    }

    #[DataProvider('races')]
    public function test_race(string $kind): void
    {
        $flow = $kind !== 'delete' && $kind !== 'ruled';
        $flow && $this->form('flow_form');
        if ($kind === 'ruled') {
            $this->flushHeaders();
            $this->withHeaders(['X-Company-Id' => (string) $this->company, 'X-User-Id' => '7', 'Accept' => 'application/json'])
                ->postJson('/api/v1/forms/rules', ['system_id' => 1, 'column_id' => $this->column, 'type' => 'range', 'config' => ['field' => 'n', 'max' => ['kind' => 'value', 'value' => 100]]])->assertStatus(201);
        }
        $lines0 = [['c' => 'x', 'q' => 1], ['c' => 'y', 'q' => 2]];
        for ($k = 2; $k < (int) env('JDY2_E2E_LINES', 2); $k++) {
            $lines0[] = ['c' => 'x'.$k, 'q' => $k];
        }
        $one = fn (string $id, array $b, int $u): array => ['PATCH', ['definition_id' => $this->def, 'mongo_instance_id' => $id] + $b, $u];
        $this->serve(function (\Closure $fire, string $dir) use ($kind, $flow, $lines0, $one): void {
            $tally = [];
            $bad = [];
            for ($i = 0; $i < (int) env('JDY2_E2E_ROUNDS', 20); $i++) {
                $id = $this->create(['a' => '1', 'b' => '1', 'n' => 1], $lines0);
                $la = [['c' => 'A', 'q' => 1], ['c' => 'A2', 'q' => 1], ['c' => 'A3', 'q' => 1]];
                $lb = [['c' => 'B', 'q' => 2]];
                $a = fn (string $v, int $u): array => $one($id, ['root_values' => ['a' => $v], 'base_values' => ['a' => '1']], $u);
                $jobs = match ($kind) {
                    'same' => [$a('甲', 7), $a('乙', 8), $a('丙', 9)],
                    'apart', 'ruled' => [$a('甲', 7), $one($id, ['root_values' => ['b' => '乙'], 'base_values' => ['b' => '1']], 8), $one($id, ['root_values' => ['n' => 9], 'base_values' => ['n' => 1]], 9)],
                    'lines' => [$one($id, ['subform_values' => ['sf' => $la], 'base_subform_values' => ['sf' => $lines0]], 7), $one($id, ['subform_values' => ['sf' => $lb], 'base_subform_values' => ['sf' => $lines0]], 8)],
                    'mixed' => [$one($id, ['subform_values' => ['sf' => $la], 'base_subform_values' => ['sf' => $lines0]], 7), $a('乙', 8)],
                    'old' => [$one($id, ['subform_values' => ['sf' => $la]], 7), $one($id, ['subform_values' => ['sf' => $lb], 'base_subform_values' => ['sf' => $lines0]], 8)],
                    'bare' => [$one($id, ['subform_values' => ['sf' => $la]], 7), $one($id, ['subform_values' => ['sf' => $lb]], 8)],
                    'thrice' => array_fill(0, 3, $one($id, ['subform_values' => ['sf' => $la], 'base_subform_values' => ['sf' => $lines0]], 7)),
                    'whole' => [$one($id, ['root_values' => ['a' => '甲'], 'subform_values' => ['sf' => $lines0]], 7), $one($id, ['subform_values' => ['sf' => $la], 'base_subform_values' => ['sf' => $lines0]], 8)],
                    'equal' => [$a('同', 7), $a('同', 8)],
                    'delete' => [$a('甲', 7), ['DELETE', ['definition_id' => $this->def, 'mongo_instance_id' => $id], 8]],
                };
                $r = $fire($jobs);
                $codes = array_column($r, 0);
                $say = [];
                foreach ($r as [$c, $body]) {
                    $k = $c.($c === 409 ? ' '.(json_decode($body, true)['code'] ?? '') : '');
                    $tally[$k] = ($tally[$k] ?? 0) + 1;
                    in_array($c, [200, 204, 404, 409], true) || $say[] = "意外的返回 {$c} ".mb_substr($body, 0, 300);
                }
                $ok = array_keys(array_filter($codes, static fn (int $c): bool => $c < 300));
                $d = $this->doc($id);
                $root = $d['root_values'];
                $c = array_column($d['lines'], 'c');
                $win = implode(',', array_map(static fn (int $k): string => ['甲', '乙', '丙'][$k], $ok));
                // 不带旧值的保存写明细时互相不排队，两边的行可能混在一起：这是原来就有的，只数一数，不算这次的错
                if (in_array($kind, ['old', 'bare', 'whole'], true) && count(array_unique(array_map(static fn (string $x): string => $x[0], $c))) > 1) {
                    $tally['老页面把行混在一起'] = ($tally['老页面把行混在一起'] ?? 0) + 1;

                    continue;
                }
                $right = match ($kind) {
                    'bare' => count($ok) > 0,
                    'same' => count($ok) === 1 && $root['a'] === $win,
                    'apart', 'ruled' => $codes === [200, 200, 200] && [$root['a'], $root['b'], $root['n']] === ['甲', '乙', 9],
                    'lines' => count($ok) === 1 && $c === ($ok === [0] ? ['A', 'A2', 'A3'] : ['B']),
                    'mixed' => $codes === [200, 200] && $root['a'] === '乙' && $c === ['A', 'A2', 'A3'],
                    'old' => $ok !== [] && $c === ($ok[0] === 0 ? ['A', 'A2', 'A3'] : ['B']),   // 老页面存成了，最后就得是老页面的：新页面不能在它后面盖掉
                    'thrice' => $codes === [200, 200, 200] && $c === ['A', 'A2', 'A3'],
                    'whole' => $codes[1] === 200 && ($codes[0] === 200 || $codes[0] === 409) && (count($c) === count($lines0) || $c === ['A', 'A2', 'A3']),
                    'equal' => $codes === [200, 200] && $root['a'] === '同',
                    'delete' => $codes[1] < 300 ? $d['status'] === 'deleted' : $d['status'] === 'submitted' && $root['a'] === '甲',
                };
                $right || $say[] = json_encode([$codes, $d['status'], $root, $c], JSON_UNESCAPED_UNICODE);
                ($d[FieldBase::LINES]['at'] ?? 0) !== 0 && $say[] = '明细记号没归零';
                if ($flow) {   // 审批那边最后收到的，要和单子一样
                    $snap = (array) json_decode((string) @file_get_contents($dir.'/'.$id.'.json'), true);
                    @unlink($dir.'/'.$id.'.json');
                    [$snap['a'] ?? null, $snap['b'] ?? null] === [$root['a'], $root['b']] || $say[] = '审批快照是旧的：'.json_encode([$snap, $root], JSON_UNESCAPED_UNICODE);
                }
                $say === [] || $bad[] = "第 {$i} 轮 ".implode('；', $say);
            }
            ksort($tally);
            fwrite(STDERR, "\n{$kind} {$i} 轮：".json_encode($tally, JSON_UNESCAPED_UNICODE).'；对不上的 '.count($bad)."\n".implode("\n", array_slice($bad, 0, 5))."\n");
            $this->assertSame([], $bad);
        });
    }

    private function serve(\Closure $run): void
    {
        $port = (int) env('JDY2_E2E_PORT', 0);
        if ($port < 19400 || $port > 19498) {
            $this->markTestSkipped('JDY2_E2E_PORT（194xx）未设置');
        }
        $dir = storage_path('app/wfstub');
        @mkdir($dir, 0775, true);
        $env = array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '6', 'BILLING_ENABLED' => 'false', 'CRONTAB_API_BASE_URL' => '', 'APP_ENV' => 'testing', 'WORKFLOW_SERVICE_URL' => 'http://127.0.0.1:'.($port + 1), 'STUB_DIR' => $dir]);
        $null = [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
        $procs = [proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$port, '-t', base_path('public')], $null, $p1, base_path(), $env),
            proc_open([PHP_BINARY, '-S', '127.0.0.1:'.($port + 1), base_path('tests/Fixtures/jdy2_workflow_stub.php')], $null, $p2, base_path(), $env)];
        try {
            foreach ([$port, $port + 1] as $p) {
                for ($i = 0, $up = false; $i < 50 && ! $up; $i++) {
                    usleep(100000);
                    $up = @fsockopen('127.0.0.1', $p) !== false;
                }
                $this->assertTrue($up, 'php -S 没起来');
            }
            $run(function (array $jobs) use ($port): array {
                $mh = curl_multi_init();
                $hs = [];
                foreach ($jobs as [$method, $body, $user]) {
                    $ch = curl_init('http://127.0.0.1:'.$port.'/api/v1/forms/instances');
                    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
                        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'X-Company-Id: '.$this->company, 'X-User-Id: '.$user, 'X-System-Id: 1'], CURLOPT_POSTFIELDS => json_encode($body)]);
                    $hs[] = $ch;
                    curl_multi_add_handle($mh, $ch);
                }
                do {
                    curl_multi_exec($mh, $on);
                    curl_multi_select($mh, 0.05);
                } while ($on > 0);

                return array_map(static fn ($ch) => [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), (string) curl_multi_getcontent($ch)], $hs);
            }, $dir);
        } finally {
            array_map(proc_terminate(...), $procs);
            array_map(proc_close(...), $procs);
        }
    }
}
