<?php

namespace Tests\Feature;

use App\Docgen\Auto\TriggerRunner;
use App\Docgen\Auto\TriggerScanner;
use App\Docgen\Generate\JobRunner;
use App\Models\DgJob;
use App\Models\DgLink;
use App\Models\DgRule;
use App\Models\DgTrigger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\FakePlatform;
use Tests\TestCase;

/**
 * 自动生成：来源单据的审批流程结束 → 按规则生成下一张；生成条件；带条件的回头路。
 * 假平台里：栏目 190 整改单、191 检查单（都是流程表单），组织成员号 101 / 102 / 103 对应平台用户 1 / 2 / 3。
 */
class DocgenAutoTest extends TestCase
{
    use RefreshDatabase;

    private const R1 = 'cccccccccccccccccccc0001';

    private const R2 = 'cccccccccccccccccccc0002';

    private const C1 = 'dddddddddddddddddddd0001';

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

    private function enabledRule(array $input, int $company = 1, int $user = 1): int
    {
        $id = $this->api('POST', '/rules', $input, $company, $user)->assertCreated()->json('rule.id');
        $this->api('POST', "/rules/{$id}/enable", [], $company, $user)->assertOk();

        return $id;
    }

    /** worker 的一圈：问一轮结束的流程 → 处理触发 → 执行生成任务 */
    private function tick(): void
    {
        app(TriggerScanner::class)->scan(300);
        $this->drain();
    }

    private function drain(): void
    {
        $triggers = app(TriggerRunner::class);
        while (($t = $triggers->claim()) !== null) {
            $triggers->run($t);
        }
        $runner = app(JobRunner::class);
        while (($job = $runner->claim()) !== null) {
            $runner->run($job);
        }
    }

    private function member(int $orgId): array
    {
        return ['id' => $orgId, 'name' => '成员'.$orgId];
    }

    /** 一张整改单：整改人组织成员 102（用户 2），检查人 103（用户 3） */
    private function rectify(string $id, array $root = [], int $company = 1, int $createdBy = 1): void
    {
        $this->platform->addRecord($company, 190, $id, $createdBy, $root + [
            'r_no' => 'ZG'.substr($id, -4), 'title' => '配电箱门未关', 'handler' => $this->member(102), 'checker' => $this->member(103), 'result' => '已整改',
        ]);
    }

    private function triggers(int $ruleId, int $company = 1, int $user = 1): array
    {
        return $this->api('GET', "/rules/{$ruleId}/triggers", [], $company, $user)->assertOk()->json('items');
    }

    public function test_approved_flow_generates_next_record_once(): void
    {
        $ruleId = $this->enabledRule(FakePlatform::rectifyToCheck());
        $this->assertNotNull(DgRule::acrossCompanies()->whereKey($ruleId)->value('auto_since'));
        $this->rectify(self::R1);
        $this->platform->finishFlow(1, 4, 190, self::R1);

        $this->tick();
        $this->assertCount(1, $this->platform->creates);
        $create = $this->platform->creates[0];
        $this->assertSame(1, $create['company_id']);
        $this->assertSame(221, $create['definition_id']);
        // 以「检查人」的名义：成员字段里是组织成员号 103，换成平台用户 3（不是把 103 当用户号）
        $this->assertSame(3, $create['created_by']);
        $this->assertSame('配电箱门未关', $create['root_values']['title']);
        $job = DgJob::acrossCompanies()->first();
        $this->assertSame('auto', $job->trigger_type);
        $this->assertSame(0, $job->triggered_by);

        // 同一个流程再问到多少次都只有一行、只生成一张
        $this->tick();
        $this->tick();
        $this->assertCount(1, $this->platform->creates);
        $this->assertSame(1, DgTrigger::acrossCompanies()->count());
        $items = $this->triggers($ruleId);
        $this->assertSame('done', $items[0]['status']);
        $this->assertSame('approved', $items[0]['flow_status']);
        $this->assertSame('ZG0001', $items[0]['record_title']);
        $this->assertCount(1, $items[0]['targets']);
        $this->api('GET', '/rules')->assertOk()->assertJsonPath('items.0.auto_failed', 0);

        // 同一张来源单据换了一个审批实例又通过一次（撤回重提）：已经生成过，不再生成
        $this->platform->finishFlow(1, 4, 190, self::R1);
        $this->tick();
        $this->assertCount(1, $this->platform->creates);
        $this->assertSame('skipped', $this->triggers($ruleId)[0]['status']);

        // 上查下查接得上
        $up = $this->api('GET', '/links?system_id=4&column_id=191&record_id='.$items[0]['targets'][0])->assertOk();
        $this->assertSame(self::R1, $up->json('up.0.record_id'));

        // 手工生成没开：列表上没有这条规则的按钮，预览也不行
        $this->api('GET', '/rules/available?system_id=4&column_id=190')->assertOk()->assertJsonCount(0, 'items');
        $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::R1]])->assertStatus(409);
    }

    public function test_worker_command_does_the_whole_round(): void
    {
        $ruleId = $this->enabledRule(FakePlatform::rectifyToCheck());
        $this->rectify(self::R1);
        $this->platform->finishFlow(1, 4, 190, self::R1);

        // 真的 worker 命令：问一轮 → 处理触发 → 执行任务
        $this->artisan('docgen:work', ['--once' => true])->assertSuccessful();
        $this->assertCount(1, $this->platform->creates);
        $this->assertSame('done', $this->triggers($ruleId)[0]['status']);
        // 平时往回看 5 分钟；头一轮顺带做大对账，往回看一天
        $this->assertSame('86400', (string) $this->platform->workflowQueries[0]['lookback']);
        $this->assertSame('approved', $this->platform->workflowQueries[0]['statuses']);
        $this->assertSame('190', (string) $this->platform->workflowQueries[0]['column_ids']);

        // 没到间隔不重复问
        $this->artisan('docgen:work', ['--once' => true])->assertSuccessful();
        $this->assertCount(1, $this->platform->workflowQueries);
    }

    public function test_only_the_chosen_ending_triggers(): void
    {
        // 规则甲：整改单「通过时」→ 检查单；规则乙：检查单「被拒绝时」→ 整改单
        $onApproved = $this->enabledRule(FakePlatform::rectifyToCheck());
        $rejected = FakePlatform::checkToRectify(['config' => ['auto' => ['on' => 'rejected']]]);
        $rejected['config']['conditions'] = [];
        $onRejected = $this->enabledRule($rejected);

        // 整改单被拒绝、被撤回：规则甲不触发
        $this->rectify(self::R1);
        $this->platform->finishFlow(1, 4, 190, self::R1, 'rejected');
        $this->platform->finishFlow(1, 4, 190, self::R1, 'revoked');
        $this->tick();
        $this->assertCount(0, $this->platform->creates);
        $this->assertSame(0, DgTrigger::acrossCompanies()->count());

        // 检查单通过：规则乙不触发；被拒绝：触发，以「整改人」（组织成员 102 → 用户 2）的名义生成新的整改单
        $this->platform->addRecord(1, 191, self::C1, 3, ['c_no' => 'JC0001', 'title' => '配电箱门未关', 'handler' => $this->member(102), 'checker' => $this->member(103)]);
        $this->platform->finishFlow(1, 4, 191, self::C1, 'approved');
        $this->tick();
        $this->assertCount(0, $this->platform->creates);
        $this->platform->finishFlow(1, 4, 191, self::C1, 'rejected');
        $this->tick();
        $this->assertCount(1, $this->platform->creates);
        $this->assertSame(220, $this->platform->creates[0]['definition_id']);
        $this->assertSame(2, $this->platform->creates[0]['created_by']);
        $this->assertCount(0, $this->triggers($onApproved));
        $this->assertSame('rejected', $this->triggers($onRejected)[0]['flow_status']);
    }

    public function test_flows_finished_before_enabling_are_not_backfilled(): void
    {
        $this->rectify(self::R1);
        $this->platform->finishFlow(1, 4, 190, self::R1, 'approved', time() - 60);
        $ruleId = $this->enabledRule(FakePlatform::rectifyToCheck());
        $this->tick();
        $this->assertCount(0, $this->platform->creates);

        // 停用期间结束的流程，重新启用以后也不补
        $this->api('POST', "/rules/{$ruleId}/disable")->assertOk()->assertJsonPath('rule.auto_since', null);
        $this->rectify(self::R2);
        $this->platform->finishFlow(1, 4, 190, self::R2, 'approved', time() - 5);
        $this->platform->workflowQueries = [];
        $this->tick();
        $this->assertCount(0, $this->platform->workflowQueries);   // 没有开着自动生成的规则，就不去问审批服务
        $this->api('POST', "/rules/{$ruleId}/enable")->assertOk();
        $this->tick();
        $this->assertCount(0, $this->platform->creates);
        $this->assertSame(0, DgTrigger::acrossCompanies()->count());
    }

    public function test_required_field_empty_is_recorded_and_can_be_retried(): void
    {
        $ruleId = $this->enabledRule(FakePlatform::rectifyToCheck(['config' => ['actor' => ['mode' => 'source_creator']]]));
        $this->rectify(self::R1, ['checker' => null]);
        $this->platform->finishFlow(1, 4, 190, self::R1);
        $this->tick();

        // 检查人空着：不生成，记成「没成」，原因写清楚
        $this->assertCount(0, $this->platform->creates);
        $item = $this->triggers($ruleId)[0];
        $this->assertSame('failed', $item['status']);
        $this->assertStringContainsString('检查人', $item['reason']);
        $this->assertTrue($item['can_retry']);
        $this->api('GET', '/rules')->assertOk()->assertJsonPath('items.0.auto_failed', 1);
        // 不会自己反复重试
        $this->tick();
        $this->assertSame('failed', $this->triggers($ruleId)[0]['status']);

        // 普通成员看不到、点不了
        $this->api('GET', "/rules/{$ruleId}/triggers", [], 1, 2)->assertStatus(403);
        $this->api('POST', "/triggers/{$item['id']}/retry", [], 1, 2)->assertStatus(403);

        // 补上检查人，管理员点重试
        $this->platform->records[1][190][self::R1]['root_values']['checker'] = $this->member(103);
        $this->api('POST', "/triggers/{$item['id']}/retry")->assertOk();
        $this->drain();
        $this->assertCount(1, $this->platform->creates);
        $this->assertSame(1, $this->platform->creates[0]['created_by']);   // 来源单据的创建人
        $this->assertSame('done', $this->triggers($ruleId)[0]['status']);
        $this->api('POST', "/triggers/{$item['id']}/retry")->assertStatus(409);
        $this->api('GET', '/rules')->assertOk()->assertJsonPath('items.0.auto_failed', 0);
    }

    public function test_actor_from_member_field_must_be_one_member_of_this_company(): void
    {
        $ruleId = $this->enabledRule(FakePlatform::rectifyToCheck(['config' => ['require' => []]]));

        // 没填
        $this->rectify('cccccccccccccccccccc0011', ['checker' => null]);
        // 选了两个人
        $this->rectify('cccccccccccccccccccc0012', ['checker' => [$this->member(102), $this->member(103)]]);
        // 组织里没有这个成员号（比如别的企业的成员号）
        $this->rectify('cccccccccccccccccccc0013', ['checker' => $this->member(999)]);
        // 组织成员号 101 在企业 1 是用户 1（在企业 2 是用户 9）：只按本企业的组织表换算
        $this->rectify('cccccccccccccccccccc0014', ['checker' => $this->member(101)]);
        foreach (['0011', '0012', '0013', '0014'] as $tail) {
            $this->platform->finishFlow(1, 4, 190, 'cccccccccccccccccccc'.$tail);
        }
        $this->tick();

        $byRecord = [];
        foreach ($this->triggers($ruleId) as $item) {
            $byRecord[substr($item['record_id'], -4)] = $item;
        }
        $this->assertStringContainsString('没有填', $byRecord['0011']['reason']);
        $this->assertStringContainsString('不止一个人', $byRecord['0012']['reason']);
        $this->assertStringContainsString('不是本企业的成员', $byRecord['0013']['reason']);
        $this->assertSame('done', $byRecord['0014']['status']);
        $this->assertCount(1, $this->platform->creates);
        $this->assertSame(1, $this->platform->creates[0]['created_by']);
    }

    public function test_condition_and_conditional_way_back(): void
    {
        // 整改 → 检查（无条件），检查结论「不通过」→ 整改（带条件的回头路）：两条都能启用
        $forward = $this->enabledRule(FakePlatform::rectifyToCheck());
        $back = $this->enabledRule(FakePlatform::checkToRectify());

        // 把回头路的条件去掉就成了停不下来的圈：不让保存
        $noCondition = FakePlatform::checkToRectify();
        $noCondition['config']['conditions'] = [];
        $this->api('PUT', "/rules/{$back}", $noCondition)->assertStatus(422)->assertJsonPath('code', 'DOCGEN_RULE_CYCLE');
        // 没有条件的反向规则也启用不了
        $plain = $this->api('POST', '/rules', $noCondition)->assertCreated()->json('rule.id');
        $this->api('POST', "/rules/{$plain}/enable")->assertStatus(422)->assertJsonPath('code', 'DOCGEN_RULE_CYCLE');

        // 第一轮：整改单通过 → 检查单
        $this->rectify(self::R1);
        $this->platform->finishFlow(1, 4, 190, self::R1);
        $this->tick();
        $this->assertCount(1, $this->platform->creates);
        $check1 = $this->triggers($forward)[0]['targets'][0];

        // 检查结论「通过」：流程结束了，但不满足条件，不生成（记成不用生成，不算出错）
        $this->platform->records[1][191][$check1]['root_values']['verdict'] = '通过';
        $inst = $this->platform->finishFlow(1, 4, 191, $check1);
        $this->tick();
        $this->assertCount(1, $this->platform->creates);
        $skipped = $this->triggers($back)[0];
        $this->assertSame('skipped', $skipped['status']);
        $this->assertStringContainsString('生成条件', $skipped['reason']);
        $this->assertFalse($skipped['can_retry']);
        $this->api('GET', '/rules')->assertOk()->assertJsonPath('items.0.auto_failed', 0);
        $this->assertGreaterThan(0, $inst);

        // 另一张：检查结论「不通过」→ 生成新的整改单（以整改人的名义）→ 它通过以后又生成检查单
        $this->rectify(self::R2);
        $this->platform->finishFlow(1, 4, 190, self::R2);
        $this->tick();
        $check2 = $this->triggers($forward)[0]['targets'][0];
        $this->platform->records[1][191][$check2]['root_values']['verdict'] = '不通过';
        $this->platform->finishFlow(1, 4, 191, $check2);
        $this->tick();
        $this->assertCount(3, $this->platform->creates);
        $this->assertSame(220, $this->platform->creates[2]['definition_id']);
        $this->assertSame(2, $this->platform->creates[2]['created_by']);
        $rectify2 = $this->triggers($back)[0]['targets'][0];
        $this->platform->finishFlow(1, 4, 190, $rectify2);
        $this->tick();
        $this->assertCount(4, $this->platform->creates);
        $this->assertSame(221, $this->platform->creates[3]['definition_id']);

        // 关系一层一层接得上：整改 R2 → 检查 → 整改 → 检查
        $this->assertSame(4, DgLink::acrossCompanies()->where('status', 'active')->count());
    }

    public function test_chain_stops_at_depth_limit(): void
    {
        config(['docgen.auto_max_depth' => 2]);
        $forward = $this->enabledRule(FakePlatform::rectifyToCheck());
        $back = $this->enabledRule(FakePlatform::checkToRectify());

        $this->rectify(self::R1);
        $this->platform->finishFlow(1, 4, 190, self::R1);
        $this->tick();                                                   // 第 1 层：检查单
        $check = $this->triggers($forward)[0]['targets'][0];
        $this->platform->records[1][191][$check]['root_values']['verdict'] = '不通过';
        $this->platform->finishFlow(1, 4, 191, $check);
        $this->tick();                                                   // 第 2 层：新的整改单
        $this->assertCount(2, $this->platform->creates);
        $rectify = $this->triggers($back)[0]['targets'][0];
        $this->platform->finishFlow(1, 4, 190, $rectify);
        $this->tick();                                                   // 到上限：不再生成

        $this->assertCount(2, $this->platform->creates);
        $stopped = $this->triggers($forward)[0];
        $this->assertSame('failed', $stopped['status']);
        $this->assertStringContainsString('第 2 层', $stopped['reason']);
    }

    public function test_companies_are_isolated(): void
    {
        $rule1 = $this->enabledRule(FakePlatform::rectifyToCheck());
        $rule2 = $this->enabledRule(FakePlatform::rectifyToCheck(['config' => ['actor' => ['mode' => 'source_creator'], 'require' => []]]), 2, 9);

        // 两家企业里编号一样的栏目、一样的记录号，各结束一个流程
        $this->rectify(self::R1);
        $this->rectify(self::R1, ['title' => '企业 2 的整改单'], 2, 9);
        $this->platform->finishFlow(1, 4, 190, self::R1);
        $this->platform->finishFlow(2, 4, 190, self::R1);
        $this->tick();

        // 各问各的、各记各的、各建各的
        $this->assertEqualsCanonicalizing([1, 2], array_map('intval', array_column($this->platform->workflowQueries, 'company_id')));
        $this->assertCount(2, $this->platform->creates);
        $byCompany = array_column($this->platform->creates, null, 'company_id');
        $this->assertSame(3, $byCompany[1]['created_by']);
        $this->assertSame('配电箱门未关', $byCompany[1]['root_values']['title']);
        $this->assertSame(9, $byCompany[2]['created_by']);
        $this->assertSame('企业 2 的整改单', $byCompany[2]['root_values']['title']);
        $this->assertSame(1, DgTrigger::acrossCompanies()->where('company_id', 1)->count());
        $this->assertSame(1, DgTrigger::acrossCompanies()->where('company_id', 2)->count());

        // 企业 2 的管理员看不到、重试不了企业 1 的自动生成记录
        $triggerId = DgTrigger::acrossCompanies()->where('company_id', 1)->value('id');
        $this->api('GET', "/rules/{$rule1}/triggers", [], 2, 9)->assertStatus(404);
        $this->api('POST', "/triggers/{$triggerId}/retry", [], 2, 9)->assertStatus(404);
        $this->assertCount(1, $this->triggers($rule2, 2, 9));

        // 只有企业 2 有流程结束时，企业 1 不会多出东西
        $this->rectify(self::R2, [], 2, 9);
        $this->platform->finishFlow(2, 4, 190, self::R2);
        $this->tick();
        $this->assertSame(1, DgTrigger::acrossCompanies()->where('company_id', 1)->count());
        $this->assertSame(2, DgTrigger::acrossCompanies()->where('company_id', 2)->count());
    }

    public function test_platform_outage_does_not_lose_or_duplicate(): void
    {
        $ruleId = $this->enabledRule(FakePlatform::rectifyToCheck());
        $this->rectify(self::R1);
        $this->platform->finishFlow(1, 4, 190, self::R1);

        // 审批服务问不到：这一轮什么都不记，下一轮再问
        $this->platform->workflowDown = true;
        $this->assertSame([0, false], app(TriggerScanner::class)->scan(300));
        $this->assertSame(0, DgTrigger::acrossCompanies()->count());
        $this->platform->workflowDown = false;

        // 表单服务读不到来源单据：留着，过一会儿再试，不记成失败
        $this->platform->detailDown = true;
        $this->tick();
        $this->assertCount(0, $this->platform->creates);
        $trigger = DgTrigger::acrossCompanies()->first();
        $this->assertSame('pending', $trigger->status);
        $this->assertSame(1, $trigger->tries);
        // 没到再试的时间不会被认领
        $this->assertNull(app(TriggerRunner::class)->claim());

        // 恢复以后，到时间再试：生成一张
        $this->platform->detailDown = false;
        DgTrigger::acrossCompanies()->whereKey($trigger->id)->update(['locked_at' => now()->subMinutes(5)]);
        $this->tick();
        $this->assertCount(1, $this->platform->creates);
        $this->assertSame('done', $this->triggers($ruleId)[0]['status']);
    }

    public function test_uncertain_result_needs_confirmation_before_retry(): void
    {
        $ruleId = $this->enabledRule(FakePlatform::rectifyToCheck());
        $this->rectify(self::R1);
        $this->platform->finishFlow(1, 4, 190, self::R1);
        $this->platform->nextCreate = 'uncertain';
        $this->tick();

        $item = $this->triggers($ruleId)[0];
        $this->assertSame('failed', $item['status']);
        $this->assertTrue($item['needs_confirm']);
        // 不会自己重试；不确认也不能重试
        $this->tick();
        $this->assertCount(1, $this->platform->creates);
        $this->api('POST', "/triggers/{$item['id']}/retry")->assertStatus(422)->assertJsonPath('code', 'DOCGEN_CONFIRM_REQUIRED');
        $this->api('POST', "/triggers/{$item['id']}/retry", ['confirm_not_created' => true])->assertOk();
        $this->drain();
        $this->assertCount(2, $this->platform->creates);
        $this->assertStringEndsWith(':a1', $this->platform->creates[0]['idem_key']);
        $this->assertStringEndsWith(':a2', $this->platform->creates[1]['idem_key']);   // 新一轮的防重复键
        $this->assertSame('done', $this->triggers($ruleId)[0]['status']);
        $this->assertSame(1, DgLink::acrossCompanies()->count());
    }

    public function test_rule_disabled_or_record_deleted_before_processing(): void
    {
        $ruleId = $this->enabledRule(FakePlatform::rectifyToCheck());
        $this->rectify(self::R1);
        $this->rectify(self::R2);
        $this->platform->finishFlow(1, 4, 190, self::R1);
        app(TriggerScanner::class)->scan(300);

        // 来源单据在处理之前被删了
        unset($this->platform->records[1][190][self::R1]);
        $this->drain();
        $this->assertStringContainsString('不存在', $this->triggers($ruleId)[0]['reason']);
        $this->assertSame('failed', $this->triggers($ruleId)[0]['status']);

        // 记上了、还没处理，规则就被停用了：不生成，也不算出错
        $this->platform->finishFlow(1, 4, 190, self::R2);
        app(TriggerScanner::class)->scan(300);
        $this->api('POST', "/rules/{$ruleId}/disable")->assertOk();
        $this->drain();
        $this->assertCount(0, $this->platform->creates);
        $this->assertSame('skipped', $this->triggers($ruleId)[0]['status']);
    }

    public function test_links_in_approval_detail_follow_participation_and_form_access(): void
    {
        $this->enabledRule(FakePlatform::rectifyToCheck());
        $this->rectify(self::R1);
        $this->rectify(self::R2);
        $inst = $this->platform->finishFlow(1, 4, 190, self::R1);
        $this->platform->finishFlow(1, 4, 190, self::R2);
        $this->platform->finished[1][4][0]['participants'] = [2];   // 成员 2 是 R1 这个审批实例的审批人
        $this->tick();
        $this->assertCount(2, $this->platform->creates);
        $links = fn (string $record, int $user, int $instance = 0) => $this->api(
            'GET', "/links?system_id=4&column_id=190&record_id={$record}".($instance > 0 ? "&approval_instance_id={$instance}" : ''), [], 1, $user,
        )->assertOk();

        // 成员 2 对整改单、检查单两个栏目都没有表单权限：数据列表那条路什么都不给
        $links(self::R1, 2)->assertJsonCount(0, 'down')->assertJsonPath('hidden', 0);
        // 从审批详情进来（带审批实例号）：认他看得到这张整改单；生成的检查单他没有权限，只告诉他有 1 张看不到
        $links(self::R1, 2, $inst)->assertJsonCount(0, 'down')->assertJsonPath('hidden', 1);
        // 给了检查单栏目的查看权限以后才看得到那一张
        $this->platform->access[1][2][191] = ['data_scope' => 'manage_all', 'created_by_user_ids' => null, 'can_create' => false, 'can_read' => true, 'can_mutate' => false, 'is_super_admin' => false];
        $seen = $links(self::R1, 2, $inst)->assertJsonCount(1, 'down')->assertJsonPath('hidden', 0);
        $this->assertSame('配电箱门未关', $seen->json('down.0.title'));
        $this->assertFalse($seen->json('can_void'));

        // 拿这个实例号去套别的单据不行
        $links(self::R2, 2, $inst)->assertJsonCount(0, 'down')->assertJsonPath('hidden', 0);
        // 不是参与人的成员 3 带着实例号也不行
        $links(self::R1, 3, $inst)->assertJsonCount(0, 'down')->assertJsonPath('hidden', 0);
        // 别的企业的人带着这个实例号：什么都没有
        $this->api('GET', '/links?system_id=4&column_id=190&record_id='.self::R1."&approval_instance_id={$inst}", [], 2, 9)
            ->assertOk()->assertJsonCount(0, 'down')->assertJsonPath('hidden', 0);
    }

    public function test_rule_validation_for_auto_settings(): void
    {
        $bad = function (array $input, string $needle): void {
            $resp = $this->api('POST', '/rules', $input)->assertStatus(422)->assertJsonPath('code', 'DOCGEN_RULE_INVALID');
            $this->assertStringContainsString($needle, implode('|', $resp->json('errors')));
        };

        // 来源是普通表单（188）：不能开自动生成
        $bad(FakePlatform::ruleInput(['config' => ['auto' => ['enabled' => true], 'actor' => ['mode' => 'source_creator']]]), '流程表单');
        // 自动生成时没有「点生成的人」
        $bad(FakePlatform::rectifyToCheck(['config' => ['actor' => ['mode' => 'trigger']]]), '点生成的人');
        // 手工、自动都没开
        $bad(FakePlatform::rectifyToCheck(['config' => ['auto' => ['enabled' => false]]]), '至少要开一个');
        // 触发时机只有两种
        $bad(FakePlatform::rectifyToCheck(['config' => ['auto' => ['on' => 'revoked']]]), '流程通过时、流程被拒绝时，或表单提交后');
        // 以谁的名义：要选成员字段
        $bad(FakePlatform::rectifyToCheck(['config' => ['actor' => ['field' => 'title']]]), '成员字段');
        // 必须有值的字段、生成条件：字段要在来源表单的主表里；选项要对得上；成员字段只能判断空不空
        $bad(FakePlatform::rectifyToCheck(['config' => ['require' => ['nope']]]), '必须有值的字段');
        $bad(FakePlatform::rectifyToCheck(['config' => ['conditions' => [['field' => 'result', 'op' => 'eq', 'value' => '没有这个选项']]]]), '这个选项');
        $bad(FakePlatform::rectifyToCheck(['config' => ['conditions' => [['field' => 'handler', 'op' => 'eq', 'value' => 'x']]]]), '为空 / 不为空');
        $bad(FakePlatform::rectifyToCheck(['config' => ['conditions' => [['field' => 'result', 'op' => 'like', 'value' => 'x']]]]), '怎么比');

        // 都对：存下来的是整理过的样子
        $ok = $this->api('POST', '/rules', FakePlatform::rectifyToCheck(['config' => [
            'conditions' => [['field' => 'result', 'op' => 'eq', 'value' => '已整改'], ['field' => 'handler', 'op' => 'not_empty', 'value' => '多余的']],
        ]]))->assertCreated();
        $ok->assertJsonPath('rule.config.auto', ['enabled' => true, 'on' => 'approved'])
            ->assertJsonPath('rule.config.conditions.1', ['field' => 'handler', 'op' => 'not_empty', 'value' => ''])
            ->assertJsonPath('rule.config.actor', ['mode' => 'field', 'user_id' => 0, 'field' => 'checker'])
            ->assertJsonPath('rule.auto_since', null);   // 草稿：还没起算
    }

    public function test_conditions_and_required_fields_also_apply_to_manual_generation(): void
    {
        $input = FakePlatform::ruleInput(['config' => [
            'conditions' => [['field' => 'area', 'op' => 'eq', 'value' => '仓库']],
            'require' => ['location'],
        ]]);
        $ruleId = $this->enabledRule($input);
        $row = [['h_description' => '灭火器过期', 'h_category' => '消防安全', 'h_risk_level' => '一般']];
        $this->platform->addSnap(1, 'aaaaaaaaaaaaaaaaaaaa0001', 1, $row);                                        // 生产车间：不满足条件
        $this->platform->addSnap(1, 'aaaaaaaaaaaaaaaaaaaa0002', 1, $row, ['area' => '仓库', 'location' => '']);   // 满足条件，但位置空着
        $this->platform->addSnap(1, 'aaaaaaaaaaaaaaaaaaaa0003', 1, $row, ['area' => '仓库']);

        $preview = $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [
            'aaaaaaaaaaaaaaaaaaaa0001', 'aaaaaaaaaaaaaaaaaaaa0002', 'aaaaaaaaaaaaaaaaaaaa0003',
        ]])->assertOk();
        $this->assertSame(['unmet', 'ok', 'ok'], array_column($preview->json('records'), 'status'));
        $this->assertSame(['invalid', 'new'], array_column($preview->json('items'), 'status'));
        $this->assertStringContainsString('没有填', $preview->json('items.0.problems.0'));
        $preview->assertJsonPath('new_count', 1);
    }
}
