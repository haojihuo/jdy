<?php

namespace Tests\Feature;

use App\Docgen\Generate\JobRunner;
use App\Docgen\Rules\LockSync;
use App\Docgen\Tenancy\CompanyContext;
use App\Models\DgJob;
use App\Models\DgJobItem;
use App\Models\DgLink;
use App\Models\DgRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\FakePlatform;
use Tests\TestCase;

class DocgenFlowTest extends TestCase
{
    use RefreshDatabase;

    private const SNAP = 'aaaaaaaaaaaaaaaaaaaa0001';

    private FakePlatform $platform;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platform = new FakePlatform;
        $this->platform->install();
    }

    private function api(string $method, string $uri, array $data = [], int $company = 1, int $user = 1): TestResponse
    {
        return $this->json($method, '/api/v1/docgen'.$uri, $data, [
            'X-Docgen-Gateway-Token' => FakePlatform::TOKEN,
            'X-Company-Id' => (string) $company,
            'X-User-Id' => (string) $user,
        ]);
    }

    private function enabledRule(array $override = [], int $company = 1, int $user = 1): int
    {
        $id = $this->api('POST', '/rules', FakePlatform::ruleInput($override), $company, $user)->assertCreated()->json('rule.id');
        $this->api('POST', "/rules/{$id}/enable", [], $company, $user)->assertOk();

        return $id;
    }

    private function work(): void
    {
        $runner = app(JobRunner::class);
        while (($job = $runner->claim()) !== null) {
            $runner->run($job);
        }
    }

    private function rows(): array
    {
        return [
            ['h_description' => '配电箱门未关', 'h_category' => '电气安全', 'h_risk_level' => '较大'],
            ['h_description' => '灭火器过期', 'h_category' => '消防安全', 'h_risk_level' => '一般'],
        ];
    }

    public function test_requires_gateway_token_and_context(): void
    {
        $this->getJson('/api/v1/docgen/rules')->assertStatus(403);
        $this->getJson('/api/v1/docgen/rules', ['X-Docgen-Gateway-Token' => 'wrong', 'X-Company-Id' => '1', 'X-User-Id' => '1'])->assertStatus(403);
        $this->getJson('/api/v1/docgen/rules', ['X-Docgen-Gateway-Token' => FakePlatform::TOKEN])->assertStatus(401);
    }

    public function test_only_admin_can_configure_rules(): void
    {
        $this->api('POST', '/rules', FakePlatform::ruleInput(), 1, 2)->assertStatus(403);
        $this->api('GET', '/rules', [], 1, 2)->assertStatus(403);
        $this->api('GET', '/meta/fields?system_id=4&column_id=188', [], 1, 2)->assertStatus(403);
    }

    /** DG1：发布记录有、definition_id 为空（AI 导入写的 form_publish / 栏目页点发布）时，按栏目最新保存的定义算已发布 */
    public function test_published_without_definition_id_falls_back_to_latest_definition(): void
    {
        $this->platform->published[1] = [188 => 0, 185 => 0] + $this->platform->published[1];

        // 来源、目标都只有发布记录没有版本号：字段能读，规则能存能启用
        $this->api('GET', '/meta/fields?system_id=4&column_id=188')->assertOk()->assertJsonPath('definition_id', 201);
        $this->api('GET', '/meta/fields?system_id=4&column_id=185')->assertOk()->assertJsonPath('definition_id', 200);
        $ruleId = $this->enabledRule();
        $this->assertGreaterThan(0, $ruleId);
        $this->assertGreaterThan(0, $this->platform->latestLookups);

        // 有版本号的照旧直接用，不去按栏目查
        $this->platform->published[1] = [188 => 201, 185 => 200] + $this->platform->published[1];
        $before = $this->platform->latestLookups;
        $this->api('GET', '/meta/fields?system_id=4&column_id=188')->assertOk()->assertJsonPath('definition_id', 201);
        $this->assertSame($before, $this->platform->latestLookups);
    }

    /** DG1：回退只在「有发布记录」时生效；没发布、栏目没保存过表单、系统对不上、表单服务出错、非管理员都照旧不行 */
    public function test_null_definition_id_fallback_keeps_guards(): void
    {
        // 真没发布（没有发布记录）
        $this->platform->published[1][185] = null;
        $this->api('GET', '/meta/fields?system_id=4&column_id=185')->assertStatus(422)->assertJsonPath('code', 'DOCGEN_NOT_PUBLISHED');
        $this->api('POST', '/rules', FakePlatform::ruleInput())->assertStatus(422);

        // 有发布记录、但栏目从没保存过表单定义
        $this->platform->published[1][999] = 0;
        $this->api('GET', '/meta/fields?system_id=4&column_id=999')->assertStatus(422);

        // 返回的定义不属于问的那个系统
        $this->platform->published[1][188] = 0;
        $this->api('GET', '/meta/fields?system_id=5&column_id=188')->assertStatus(422);

        // 表单服务出错：当没发布，不放行
        $this->platform->latestDown = true;
        $this->api('GET', '/meta/fields?system_id=4&column_id=188')->assertStatus(422);
        $this->platform->latestDown = false;

        // 非管理员照旧 403
        $this->api('GET', '/meta/fields?system_id=4&column_id=188', [], 1, 2)->assertStatus(403);
    }

    public function test_rule_validation(): void
    {
        // 漏了必填的目标字段
        $input = FakePlatform::ruleInput();
        $input['config']['mappings'] = array_values(array_filter($input['config']['mappings'], fn ($m) => $m['target'] !== 'description'));
        $this->api('POST', '/rules', $input)->assertStatus(422)->assertJsonPath('code', 'DOCGEN_RULE_INVALID');

        // 类型对不上：图片 → 文字
        $input = FakePlatform::ruleInput();
        $input['config']['mappings'][2] = ['target' => 'area', 'source' => ['kind' => 'root', 'field' => 'photos']];
        $this->api('POST', '/rules', $input)->assertStatus(422);

        // 流水号不能当目标
        $input = FakePlatform::ruleInput();
        $input['config']['mappings'][] = ['target' => 'hazard_no', 'source' => ['kind' => 'root', 'field' => 'snap_no']];
        $this->api('POST', '/rules', $input)->assertStatus(422);

        // 固定值不在选项里
        $input = FakePlatform::ruleInput();
        $input['config']['mappings'][0]['source']['value'] = '不存在的来源';
        $this->api('POST', '/rules', $input)->assertStatus(422);

        // 行里的字段不在所选子表里（按记录生成时不能取行的值）
        $this->api('POST', '/rules', FakePlatform::ruleInput(['split_mode' => 'record', 'source_subform_id' => null]))->assertStatus(422);

        // 没发布的目标
        $this->platform->published[1][185] = null;
        $this->api('POST', '/rules', FakePlatform::ruleInput())->assertStatus(422);
    }

    public function test_generate_one_record_per_row(): void
    {
        $ruleId = $this->enabledRule();
        $this->platform->addSnap(1, self::SNAP, 1, $this->rows());

        $preview = $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP]])->assertOk();
        $preview->assertJsonPath('new_count', 2)->assertJsonMissingPath('items.0.values');
        $token = $preview->json('run_token');
        $keys = array_column($preview->json('items'), 'key');

        $run = $this->api('POST', '/run', ['run_token' => $token, 'keys' => $keys])->assertCreated();
        $jobId = $run->json('job.id');
        // 同一次点击重发：还是那个任务
        $this->api('POST', '/run', ['run_token' => $token, 'keys' => $keys])->assertOk()->assertJsonPath('job.id', $jobId)->assertJsonPath('created', false);
        $this->assertSame(1, DgJob::acrossCompanies()->count());

        $this->work();

        $job = $this->api('GET', "/jobs/{$jobId}")->assertOk();
        $job->assertJsonPath('job.status', 'done')->assertJsonPath('job.ok_count', 2);
        $this->assertCount(2, $this->platform->creates);
        $first = $this->platform->creates[0];
        $this->assertSame(1, $first['company_id']);
        $this->assertSame(1, $first['created_by']);
        $this->assertSame(200, $first['definition_id']);
        $this->assertSame('submit', $first['submit_mode']);
        $this->assertSame('配电箱门未关', $first['root_values']['description']);
        $this->assertSame('较大', $first['root_values']['risk_level']);
        $this->assertSame('员工随手拍', $first['root_values']['source']);
        $this->assertSame('SP0001', $first['root_values']['snap_ref']);   // 只读字段也带上了
        $this->assertSame([['id' => 7, 'name' => 'a.jpg']], $first['root_values']['photos']);
        $this->assertStringStartsWith('dg:', $first['idem_key']);
        $this->assertSame(2, DgLink::acrossCompanies()->where('status', 'active')->count());

        // 再预览：两张都是已生成，不能再生成
        $again = $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP]])->assertOk();
        $again->assertJsonPath('new_count', 0)->assertJsonPath('items.0.status', 'done');
        $this->api('POST', '/run', ['run_token' => $again->json('run_token'), 'keys' => $keys])->assertStatus(409);
        $this->assertCount(2, $this->platform->creates);

        // 上查下查
        $down = $this->api('GET', '/links?system_id=4&column_id=188&record_id='.self::SNAP)->assertOk();
        $this->assertCount(2, $down->json('down'));
        $this->assertSame('HD1', $down->json('down.0.title'));
        $target = $down->json('down.0.record_id');
        $up = $this->api('GET', "/links?system_id=4&column_id=185&record_id={$target}")->assertOk();
        $this->assertSame(self::SNAP, $up->json('up.0.record_id'));
        $this->assertSame('SP0001', $up->json('up.0.title'));
    }

    public function test_identical_rows_and_added_rows(): void
    {
        $ruleId = $this->enabledRule();
        $row = ['h_description' => '灭火器过期', 'h_category' => '消防安全', 'h_risk_level' => '一般'];
        $this->platform->addSnap(1, self::SNAP, 1, [$row, $row, ['h_description' => '', 'h_category' => null]]);

        $preview = $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP]])->assertOk();
        $preview->assertJsonPath('new_count', 2);   // 两行一样的各算一张，空行不算
        $keys = array_column($preview->json('items'), 'key');
        $this->assertCount(2, array_unique($keys));
        $this->api('POST', '/run', ['run_token' => $preview->json('run_token'), 'keys' => [$keys[0]]])->assertCreated();
        $this->work();

        // 只生成了第一张；后来又加了一行
        $this->platform->records[1][188][self::SNAP]['subform_values']['hazards'][] = ['h_description' => '通道堵塞', 'h_category' => '消防安全', 'h_risk_level' => '较大'];
        $preview = $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP]])->assertOk();
        $this->assertSame(['done', 'new', 'new'], array_column($preview->json('items'), 'status'));
    }

    public function test_invalid_items_are_not_generated(): void
    {
        $ruleId = $this->enabledRule();
        $rows = $this->rows();
        $rows[1]['h_category'] = '不在选项里的类别';
        $this->platform->addSnap(1, self::SNAP, 1, $rows, ['location' => str_repeat('长', 101)]);

        $preview = $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP]])->assertOk();
        $preview->assertJsonPath('new_count', 0)->assertJsonPath('items.0.status', 'invalid');
        $this->assertNotEmpty($preview->json('items.1.problems'));
        $keys = array_column($preview->json('items'), 'key');
        $this->api('POST', '/run', ['run_token' => $preview->json('run_token'), 'keys' => $keys])->assertStatus(409);
        $this->assertSame(0, DgJob::acrossCompanies()->count());

        // 草稿不能生成
        $this->platform->addSnap(1, self::SNAP, 1, $this->rows(), [], 'draft');
        $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP]])
            ->assertOk()->assertJsonPath('records.0.status', 'draft')->assertJsonCount(0, 'items');
    }

    public function test_data_scope_is_respected(): void
    {
        $ruleId = $this->enabledRule();
        $this->platform->addSnap(1, self::SNAP, 1, $this->rows());                    // 管理员建的
        $this->platform->addSnap(1, 'aaaaaaaaaaaaaaaaaaaa0002', 2, $this->rows());    // 成员 2 建的

        // 成员 2 只能看自己建的：管理员那条当不存在
        $preview = $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP, 'aaaaaaaaaaaaaaaaaaaa0002']], 1, 2)->assertOk();
        $this->assertSame(['missing', 'ok'], array_column($preview->json('records'), 'status'));
        $preview->assertJsonPath('new_count', 2);

        // 成员 3 对来源栏目没有权限
        $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP]], 1, 3)->assertStatus(403);
        $this->api('GET', '/rules/available?system_id=4&column_id=188', [], 1, 3)->assertOk()->assertJsonCount(0, 'items');
        $this->api('GET', '/rules/available?system_id=4&column_id=188', [], 1, 2)->assertOk()->assertJsonCount(1, 'items');

        // 成员 2 生成：单据建在他名下
        $keys = array_column($preview->json('items'), 'key');
        $jobId = $this->api('POST', '/run', ['run_token' => $preview->json('run_token'), 'keys' => $keys], 1, 2)->assertCreated()->json('job.id');
        $this->work();
        $this->assertSame(2, $this->platform->creates[0]['created_by']);
        // 别人的预览凭证不能用；别人的任务看不到（管理员可以）
        $this->api('POST', '/run', ['run_token' => $preview->json('run_token'), 'keys' => $keys], 1, 3)->assertStatus(409);
        $this->api('GET', "/jobs/{$jobId}", [], 1, 3)->assertStatus(404);
        $this->api('GET', "/jobs/{$jobId}", [], 1, 1)->assertOk();

        // 管理员给自己那条也生成；成员 2 上查下查时看不到管理员名下的单据，只知道有几张看不到
        $p = $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP]])->assertOk();
        $this->api('POST', '/run', ['run_token' => $p->json('run_token'), 'keys' => array_column($p->json('items'), 'key')])->assertCreated();
        $this->work();
        $this->api('GET', '/links?system_id=4&column_id=188&record_id='.self::SNAP, [], 1, 2)
            ->assertOk()->assertJsonCount(0, 'down')->assertJsonPath('hidden', 0);   // 来源那条他都看不到：什么都不给
        $this->platform->access[1][2][188]['created_by_user_ids'] = null;            // 放开来源，目标仍只能看自己的
        $this->api('GET', '/links?system_id=4&column_id=188&record_id='.self::SNAP, [], 1, 2)
            ->assertOk()->assertJsonCount(0, 'down')->assertJsonPath('hidden', 2);
    }

    public function test_companies_are_isolated(): void
    {
        $ruleId = $this->enabledRule();
        $this->platform->addSnap(1, self::SNAP, 1, $this->rows());
        $p = $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP]])->assertOk();
        $jobId = $this->api('POST', '/run', ['run_token' => $p->json('run_token'), 'keys' => array_column($p->json('items'), 'key')])->assertCreated()->json('job.id');
        $this->work();
        $linkId = DgLink::acrossCompanies()->value('id');

        // 企业 2 的管理员：企业 1 的规则、任务、关系一概不存在
        $this->api('GET', '/rules', [], 2, 9)->assertOk()->assertJsonCount(0, 'items');
        $this->api('GET', "/rules/{$ruleId}", [], 2, 9)->assertStatus(404);
        $this->api('PUT', "/rules/{$ruleId}", FakePlatform::ruleInput(), 2, 9)->assertStatus(404);
        $this->api('DELETE', "/rules/{$ruleId}", [], 2, 9)->assertStatus(404);
        $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP]], 2, 9)->assertStatus(404);
        $this->api('POST', '/run', ['run_token' => $p->json('run_token'), 'keys' => ['x']], 2, 9)->assertStatus(409);
        $this->api('GET', "/jobs/{$jobId}", [], 2, 9)->assertStatus(404);
        $this->api('POST', "/links/{$linkId}/void", [], 2, 9)->assertStatus(404);
        $this->api('GET', '/links?system_id=4&column_id=188&record_id='.self::SNAP, [], 2, 9)->assertOk()->assertJsonCount(0, 'down');
        $this->api('GET', '/rules/available?system_id=4&column_id=188', [], 2, 9)->assertOk()->assertJsonCount(0, 'items');
        $this->assertSame('enabled', DgRule::acrossCompanies()->whereKey($ruleId)->value('status'));

        // 企业 2 在同样编号的栏目上建自己的规则、生成：建单请求带的是企业 2
        $rule2 = $this->enabledRule([], 2, 9);
        $this->platform->addSnap(2, self::SNAP, 9, $this->rows());
        $p2 = $this->api('POST', '/preview', ['rule_id' => $rule2, 'record_ids' => [self::SNAP]], 2, 9)->assertOk()->assertJsonPath('new_count', 2);
        $this->api('POST', '/run', ['run_token' => $p2->json('run_token'), 'keys' => array_column($p2->json('items'), 'key')], 2, 9)->assertCreated();
        $this->work();
        $this->assertSame([1, 1, 2, 2], array_column($this->platform->creates, 'company_id'));
        $this->assertSame(2, DgLink::acrossCompanies()->where('company_id', 2)->count());

        // 请求体里塞别的企业号没有用
        $this->api('POST', '/rules', FakePlatform::ruleInput() + ['company_id' => 1], 2, 9)->assertCreated();
        $this->assertSame(1, DgRule::acrossCompanies()->where('company_id', 1)->count());
    }

    public function test_models_refuse_to_work_without_company_context(): void
    {
        $this->expectException(LogicException::class);
        DgRule::query()->count();
    }

    public function test_model_cannot_be_written_into_another_company(): void
    {
        app(CompanyContext::class)->set(1);
        $this->expectException(LogicException::class);
        DgRule::query()->create(['company_id' => 2, 'name' => 'x', 'source_system_id' => 1, 'source_column_id' => 1, 'source_definition_id' => 1,
            'target_system_id' => 1, 'target_column_id' => 2, 'target_definition_id' => 2, 'split_mode' => 'record', 'config' => [], 'created_by' => 1, 'updated_by' => 1]);
    }

    public function test_uncertain_item_needs_confirmation(): void
    {
        $ruleId = $this->enabledRule();
        $this->platform->addSnap(1, self::SNAP, 1, [$this->rows()[0]]);
        $p = $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP]])->assertOk();
        $jobId = $this->api('POST', '/run', ['run_token' => $p->json('run_token'), 'keys' => array_column($p->json('items'), 'key')])->assertCreated()->json('job.id');
        $this->platform->nextCreate = 'uncertain';
        $this->work();

        $job = $this->api('GET', "/jobs/{$jobId}")->assertOk()->assertJsonPath('job.status', 'failed')->assertJsonPath('job.items.0.status', 'uncertain');
        $itemId = $job->json('job.items.0.id');
        // 这张待确认期间不能另起一个任务生成它
        $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP]])->assertOk()->assertJsonPath('items.0.status', 'uncertain');
        // 不确认不能重试
        $this->api('POST', "/jobs/{$jobId}/items/{$itemId}/retry")->assertStatus(422);
        $this->api('POST', "/jobs/{$jobId}/items/{$itemId}/retry", ['confirm_not_created' => true])->assertOk()->assertJsonPath('job.status', 'queued');
        $this->work();
        $this->api('GET', "/jobs/{$jobId}")->assertOk()->assertJsonPath('job.status', 'done');
        // 重试用的是新一轮的防重复键
        $this->assertStringEndsWith(':a1', $this->platform->creates[0]['idem_key']);
        $this->assertStringEndsWith(':a2', $this->platform->creates[1]['idem_key']);
    }

    public function test_failed_item_retry_and_replay(): void
    {
        $ruleId = $this->enabledRule();
        $this->platform->addSnap(1, self::SNAP, 1, [$this->rows()[0]]);
        $p = $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP]])->assertOk();
        $jobId = $this->api('POST', '/run', ['run_token' => $p->json('run_token'), 'keys' => array_column($p->json('items'), 'key')])->assertCreated()->json('job.id');
        $this->platform->nextCreate = 'invalid';
        $this->work();
        $job = $this->api('GET', "/jobs/{$jobId}")->assertOk()->assertJsonPath('job.status', 'failed');
        $this->assertStringContainsString('不能超过', $job->json('job.items.0.error'));

        // 假设上回其实建成了（表单服务那边键已经在）：重试拿回同一条，不多建
        $key = $this->platform->creates[0]['idem_key'];
        $this->platform->idem[1][$key] = 'bbbbbbbbbbbbbbbbbbbbbbbb';
        $this->api('POST', "/jobs/{$jobId}/items/".$job->json('job.items.0.id').'/retry')->assertOk();
        $this->work();
        $this->api('GET', "/jobs/{$jobId}")->assertOk()->assertJsonPath('job.status', 'done')
            ->assertJsonPath('job.items.0.target_record_id', 'bbbbbbbbbbbbbbbbbbbbbbbb');
        $this->assertSame($key, $this->platform->creates[1]['idem_key']);
    }

    public function test_void_link_allows_regeneration(): void
    {
        $ruleId = $this->enabledRule();
        $this->platform->addSnap(1, self::SNAP, 1, [$this->rows()[0]]);
        $p = $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP]])->assertOk();
        $this->api('POST', '/run', ['run_token' => $p->json('run_token'), 'keys' => array_column($p->json('items'), 'key')])->assertCreated();
        $this->work();
        $linkId = DgLink::acrossCompanies()->value('id');

        $this->api('POST', "/links/{$linkId}/void", ['reason' => '建错了'], 1, 2)->assertStatus(403);
        $this->api('POST', "/links/{$linkId}/void", ['reason' => '建错了'])->assertOk();
        $p2 = $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP]])->assertOk()->assertJsonPath('new_count', 1);
        $this->assertNotSame($p->json('items.0.key'), $p2->json('items.0.key'));
        $this->api('POST', '/run', ['run_token' => $p2->json('run_token'), 'keys' => array_column($p2->json('items'), 'key')])->assertCreated();
        $this->work();
        $this->assertCount(2, $this->platform->creates);
        $this->assertSame(1, DgLink::acrossCompanies()->where('status', 'active')->count());
    }

    public function test_disabled_rule_and_republished_target(): void
    {
        $ruleId = $this->enabledRule();
        $this->platform->addSnap(1, self::SNAP, 1, $this->rows());

        // 目标表单重新发布，加了一个规则没配的必填字段：不让生成，说清楚原因
        $fields = FakePlatform::hazardFields();
        $fields[] = ['id' => 'new_required', 'code' => 'new_required', 'label' => '新必填', 'type' => 'input_text', 'parentId' => null, 'required' => true, 'readonly' => false, 'specialSettings' => []];
        $this->platform->definitions[1][210] = ['column_id' => 185, 'fields' => $fields];
        $this->platform->published[1][185] = 210;
        $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP]])->assertStatus(409);

        // 重新发布但字段对应还对得上：自动跟上新的定义号
        $this->platform->definitions[1][211] = ['column_id' => 185, 'fields' => FakePlatform::hazardFields()];
        $this->platform->published[1][185] = 211;
        $p = $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP]])->assertOk()->assertJsonPath('new_count', 2);
        $this->api('POST', '/run', ['run_token' => $p->json('run_token'), 'keys' => array_column($p->json('items'), 'key')])->assertCreated();

        // 排队期间规则被停用：一张都不生成
        $this->api('POST', "/rules/{$ruleId}/disable")->assertOk();
        $this->work();
        $this->assertCount(0, $this->platform->creates);
        $this->assertSame(2, DgJobItem::acrossCompanies()->where('status', 'failed')->count());
        $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::SNAP]])->assertStatus(409);
    }

    public function test_cycle_is_rejected(): void
    {
        $this->enabledRule();
        // 反过来：隐患 → 随手拍记录（按记录生成）
        $back = [
            'name' => '反向', 'source_system_id' => 4, 'source_column_id' => 185, 'target_system_id' => 4, 'target_column_id' => 188,
            'split_mode' => 'record', 'source_subform_id' => null,
            'config' => ['mappings' => [['target' => 'location', 'source' => ['kind' => 'root', 'field' => 'location']]]],
        ];
        $id = $this->api('POST', '/rules', $back)->assertCreated()->json('rule.id');
        $this->api('POST', "/rules/{$id}/enable")->assertStatus(422)->assertJsonPath('code', 'DOCGEN_RULE_CYCLE');
    }

    public function test_lock_target_is_synced_per_company(): void
    {
        $lock = ['config' => ['lock_target' => true]];
        $last = fn (): array => $this->platform->lockPushes[count($this->platform->lockPushes) - 1];

        // 存成草稿不锁；启用才锁，而且只说自己这家企业
        $id = $this->api('POST', '/rules', FakePlatform::ruleInput($lock))->assertCreated()->json('rule.id');
        $this->assertCount(0, $this->platform->lockPushes);
        $warnings = $this->api('POST', "/rules/{$id}/enable")->assertOk()->json('warnings');
        $this->assertStringNotContainsString('没有同步到平台', implode('|', $warnings));
        $this->assertSame(['companies' => [['company_id' => 1, 'locks' => [['system_id' => 4, 'column_id' => 185]]]], 'complete' => false], $last());

        // 企业 2 启用一条不锁的规则：推过去的是企业 2 的空名单，碰不到企业 1
        $this->enabledRule([], 2, 9);
        $this->assertSame(['companies' => [['company_id' => 2, 'locks' => []]], 'complete' => false], $last());

        // 关掉开关、停用、删除，都解锁
        $input = FakePlatform::ruleInput(['config' => ['lock_target' => false]]);
        $this->api('PUT', "/rules/{$id}", $input)->assertOk();
        $this->assertSame([], $last()['companies'][0]['locks']);
        $this->api('PUT', "/rules/{$id}", FakePlatform::ruleInput($lock))->assertOk();
        $this->assertCount(1, $last()['companies'][0]['locks']);
        $this->api('POST', "/rules/{$id}/disable")->assertOk();
        $this->assertSame(['company_id' => 1, 'locks' => []], $last()['companies'][0]);
        $this->api('POST', "/rules/{$id}/enable")->assertOk();
        $this->api('DELETE', "/rules/{$id}")->assertOk();
        $this->assertSame(['company_id' => 1, 'locks' => []], $last()['companies'][0]);
    }

    public function test_lock_sync_failure_warns_and_reconcile_covers_all_companies(): void
    {
        $lock = ['config' => ['lock_target' => true]];
        $this->platform->locksDown = true;
        $id = $this->api('POST', '/rules', FakePlatform::ruleInput($lock))->assertCreated()->json('rule.id');
        // 同步不过去：规则照样启用，但要说一声
        $warnings = $this->api('POST', "/rules/{$id}/enable")->assertOk()->assertJsonPath('rule.status', 'enabled')->json('warnings');
        $this->assertStringContainsString('没有同步到平台', implode('|', $warnings));
        // 不牵涉锁的规则同步失败不打扰人
        $id2 = $this->api('POST', '/rules', FakePlatform::ruleInput(), 2, 9)->assertCreated()->json('rule.id');
        $warnings = $this->api('POST', "/rules/{$id2}/enable", [], 2, 9)->assertOk()->json('warnings');
        $this->assertStringNotContainsString('没有同步到平台', implode('|', $warnings));
        $this->assertCount(0, $this->platform->lockPushes);

        // 平台恢复后 worker 对账：一次把所有企业说全，没有锁的企业不在名单里（那边按 complete 解锁）
        $this->platform->locksDown = false;
        $sync = app(LockSync::class);
        $this->assertTrue($sync->reconcileIfDue());
        $this->assertSame(['companies' => [['company_id' => 1, 'locks' => [['system_id' => 4, 'column_id' => 185]]]], 'complete' => true], $this->platform->lockPushes[0]);
        // 没到时间不重复做
        $this->assertNull($sync->reconcileIfDue());
        $this->assertCount(1, $this->platform->lockPushes);
    }
}
