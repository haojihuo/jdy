<?php

namespace Tests\Feature;

use App\Docgen\Auto\TriggerRunner;
use App\Docgen\Auto\TriggerScanner;
use App\Docgen\Generate\JobRunner;
use App\Docgen\Writeback\WritebackRunner;
use App\Models\DgRule;
use App\Models\DgWriteback;
use App\Models\DgWritebackMark;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\FakePlatform;
use Tests\TestCase;

/**
 * 回写：目标单据生成出来 / 流程通过 / 被拒绝时，把结果写到上游单据主表的只读字段上。
 * 假平台里：栏目 190 整改单（有只读的 stage 治理状态、closed_at 关闭日期、made / passed 两个数、last_verdict）、
 * 191 检查单、192 复核单，都是流程表单。
 */
class DocgenWritebackTest extends TestCase
{
    use RefreshDatabase;

    private const R1 = 'cccccccccccccccccccc0001';

    private const R2 = 'cccccccccccccccccccc0002';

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

    /** worker 的一圈：问一轮结束的流程 → 处理触发 → 执行生成任务 → 做回写 */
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
        $writebacks = app(WritebackRunner::class);
        while (($w = $writebacks->claim()) !== null) {
            $writebacks->run($w);
        }
    }

    private function member(int $orgId): array
    {
        return ['id' => $orgId, 'name' => '成员'.$orgId];
    }

    private function rectify(string $id, array $root = [], int $company = 1, int $createdBy = 1): void
    {
        $this->platform->addRecord($company, 190, $id, $createdBy, $root + [
            'r_no' => 'ZG'.substr($id, -4), 'title' => '配电箱门未关', 'handler' => $this->member(102), 'checker' => $this->member(103),
            'result' => '已整改', 'stage' => '待整改',
        ]);
    }

    /** 某个栏目里最新的一条记录的编号（规则刚生成出来的那一张） */
    private function latest(int $column, int $company = 1): string
    {
        return (string) array_key_last($this->platform->records[$company][$column]);
    }

    private function root(int $column, string $id, int $company = 1): array
    {
        return $this->platform->records[$company][$column][$id]['root_values'];
    }

    private function writebacks(int $ruleId, int $company = 1, int $user = 1): array
    {
        return $this->api('GET', "/rules/{$ruleId}/writebacks", [], $company, $user)->assertOk()->json('items');
    }

    /** 整改 → 检查 的规则，带回写 */
    private function rectifyRule(array $writebacks, array $override = []): array
    {
        return FakePlatform::rectifyToCheck(['config' => ['writebacks' => $writebacks]] + $override);
    }

    private function stageTo(string $value): array
    {
        return ['field' => 'stage', 'value' => ['kind' => 'const', 'value' => $value]];
    }

    public function test_generated_writes_the_source_record_once(): void
    {
        $ruleId = $this->enabledRule($this->rectifyRule([[
            'on' => 'generated', 'to' => ['kind' => 'source'],
            'sets' => [$this->stageTo('待检查'), ['field' => 'made', 'value' => ['kind' => 'count', 'of' => 'generated']]],
        ]]));
        // 标识是保存时定的；只有「生成出来时」的回写，不用去问审批服务
        $this->api('GET', "/rules/{$ruleId}")->assertOk()
            ->assertJsonPath('rule.config.writebacks.0.key', 'w1')
            ->assertJsonPath('rule.writeback_since', null);
        $this->rectify(self::R1);
        $this->platform->finishFlow(1, 4, 190, self::R1);

        $this->tick();
        $this->assertCount(1, $this->platform->creates);
        $this->assertCount(1, $this->platform->writes);
        $write = $this->platform->writes[0];
        $this->assertSame(1, $write['company_id']);
        $this->assertSame(4, $write['system_id']);
        $this->assertSame(190, $write['column_id']);
        $this->assertSame(220, $write['definition_id']);
        $this->assertSame(self::R1, $write['record_id']);
        $this->assertSame(['stage' => '待检查', 'made' => 1], $write['set']);
        $this->assertSame('待检查', $this->root(190, self::R1)['stage']);
        $this->assertSame(1, $this->root(190, self::R1)['made']);
        // 别的字段没动
        $this->assertSame('配电箱门未关', $this->root(190, self::R1)['title']);

        // 再转几圈：不重做
        $this->tick();
        $this->tick();
        $this->assertCount(1, $this->platform->writes);
        $this->assertSame(1, DgWriteback::acrossCompanies()->count());

        $items = $this->writebacks($ruleId);
        $this->assertCount(1, $items);
        $this->assertSame('done', $items[0]['status']);
        $this->assertSame('generated', $items[0]['event']);
        $this->assertSame($this->latest(191), $items[0]['record_id']);
        $this->assertSame(self::R1, $items[0]['written'][0]['record_id']);
        $this->assertSame(['stage', 'made'], $items[0]['written'][0]['changed']);
        $this->assertSame('治理状态', $items[0]['written'][0]['labels']['stage']);
        $this->assertFalse($items[0]['can_retry']);
        $this->api('GET', '/rules')->assertOk()->assertJsonPath('items.0.writeback_failed', 0);
    }

    public function test_approved_and_rejected_write_back_with_target_fields_and_counts(): void
    {
        $ruleId = $this->enabledRule($this->rectifyRule([
            [
                'key' => 'passed', 'on' => 'approved', 'to' => ['kind' => 'source'],
                'sets' => [
                    $this->stageTo('待复核'),
                    ['field' => 'last_verdict', 'value' => ['kind' => 'target', 'field' => 'verdict']],
                    ['field' => 'passed', 'value' => ['kind' => 'count', 'of' => 'approved']],
                ],
            ],
            ['key' => 'refused', 'on' => 'rejected', 'to' => ['kind' => 'source'], 'sets' => [$this->stageTo('已退回')]],
        ]));
        $this->assertNotNull(DgRule::acrossCompanies()->whereKey($ruleId)->value('writeback_since'));
        $this->api('GET', "/rules/{$ruleId}")->assertJsonPath('rule.config.writebacks.0.key', 'passed')->assertJsonPath('rule.config.writebacks.1.key', 'refused');

        $this->rectify(self::R1);
        $this->rectify(self::R2);
        $this->platform->finishFlow(1, 4, 190, self::R1);
        $this->tick();
        $check1 = $this->latest(191);
        $this->platform->finishFlow(1, 4, 190, self::R2);
        $this->tick();
        $check2 = $this->latest(191);
        // 检查单只是生成出来：还没有回写
        $this->assertCount(0, $this->platform->writes);
        $this->assertSame('待整改', $this->root(190, self::R1)['stage']);

        // 检查单 1 通过：取检查单上的结论、数通过的张数
        $this->platform->records[1][191][$check1]['root_values']['verdict'] = '通过';
        $this->platform->finishFlow(1, 4, 191, $check1, 'approved');
        $this->tick();
        $this->assertSame('待复核', $this->root(190, self::R1)['stage']);
        $this->assertSame('通过', $this->root(190, self::R1)['last_verdict']);
        $this->assertSame(1, $this->root(190, self::R1)['passed']);
        $this->assertSame('待整改', $this->root(190, self::R2)['stage']);

        // 检查单 2 被拒绝
        $this->platform->finishFlow(1, 4, 191, $check2, 'rejected');
        $this->tick();
        $this->assertSame('已退回', $this->root(190, self::R2)['stage']);
        $this->assertArrayNotHasKey('passed', $this->root(190, self::R2));

        // 同一个流程再问到多少次都只记一行
        $this->tick();
        $this->assertSame(2, DgWriteback::acrossCompanies()->count());
        $items = $this->writebacks($ruleId);
        $this->assertSame(['rejected', 'approved'], array_column($items, 'event'));
        $this->assertSame(['refused', 'passed'], array_column($items, 'key'));
        $this->assertSame(['done', 'done'], array_column($items, 'status'));

        // 不是这条规则生成出来的检查单（别人手工建的）流程通过：不回写
        $this->platform->addRecord(1, 191, 'dddddddddddddddddddd0009', 1, ['title' => '手工建的', 'verdict' => '通过']);
        $this->platform->finishFlow(1, 4, 191, 'dddddddddddddddddddd0009', 'approved');
        $this->tick();
        $this->assertSame(2, DgWriteback::acrossCompanies()->count());
    }

    public function test_flows_finished_before_the_writeback_was_switched_on_are_not_backfilled(): void
    {
        // 先只有规则、没有回写：生成一张检查单
        $ruleId = $this->enabledRule(FakePlatform::rectifyToCheck());
        $this->rectify(self::R1);
        $this->platform->finishFlow(1, 4, 190, self::R1);
        $this->tick();
        $check = $this->latest(191);
        // 检查单一小时前就通过了；这时才给规则加上回写
        $this->platform->finishFlow(1, 4, 191, $check, 'approved', time() - 3600);
        $rule = $this->api('GET', "/rules/{$ruleId}")->json('rule');
        $input = FakePlatform::rectifyToCheck(['config' => ['writebacks' => [
            ['on' => 'approved', 'to' => ['kind' => 'source'], 'sets' => [$this->stageTo('待复核')]],
        ]]]);
        $this->api('PUT', "/rules/{$ruleId}", $input + ['version' => $rule['version']])->assertOk();
        $since = DgRule::acrossCompanies()->whereKey($ruleId)->value('writeback_since');
        $this->assertNotNull($since);

        app(TriggerScanner::class)->scan(86400);
        $this->drain();
        $this->assertSame(0, DgWriteback::acrossCompanies()->count());
        $this->assertSame('待整改', $this->root(190, self::R1)['stage']);

        // 再保存一次、回写没变：起算的时间不变
        $rule = $this->api('GET', "/rules/{$ruleId}")->json('rule');
        $this->assertSame('w1', $rule['config']['writebacks'][0]['key']);
        $this->api('PUT', "/rules/{$ruleId}", ['name' => '改个名', 'config' => $rule['config']] + $input + ['version' => $rule['version']])->assertOk();
        $this->assertEquals($since, DgRule::acrossCompanies()->whereKey($ruleId)->value('writeback_since'));
        // 停用：不再起算
        $this->api('POST', "/rules/{$ruleId}/disable")->assertOk();
        $this->assertNull(DgRule::acrossCompanies()->whereKey($ruleId)->value('writeback_since'));
    }

    /**
     * 一条隐患走一遍：整改 → 检查（不通过）→ 重新整改 → 检查（通过）→ 复核（通过）。
     * 三条规则的回写都是「往上找整改单」：检查单生成 → 最近的一张待检查；退回 → 之前的全部已退回；
     * 复核单生成 → 全部待复核；复核通过 → 全部已关闭 + 关闭日期。
     */
    public function test_ancestor_nearest_and_all_along_a_chain_with_a_way_back(): void
    {
        $up = static fn (string $reach): array => ['kind' => 'ancestor', 'system_id' => 4, 'column_id' => 190, 'reach' => $reach];
        $toCheck = $this->enabledRule($this->rectifyRule([
            ['on' => 'generated', 'to' => $up('nearest'), 'sets' => [$this->stageTo('待检查')]],
        ]));
        $back = $this->enabledRule(FakePlatform::checkToRectify(['config' => [
            // 新整改单一生成出来就是「待整改」（规则的字段对应填的），之前的整改单写成「已退回」
            'mappings' => [3 => ['target' => 'stage', 'source' => ['kind' => 'const', 'value' => '待整改']]],
            'writebacks' => [['on' => 'generated', 'to' => $up('all'), 'sets' => [$this->stageTo('已退回')]]],
        ]]));
        $toReview = $this->enabledRule(FakePlatform::checkToReview(['config' => [
            'conditions' => [['field' => 'verdict', 'op' => 'eq', 'value' => '通过']],
            'writebacks' => [
                ['on' => 'generated', 'to' => $up('all'), 'sets' => [$this->stageTo('待复核')]],
                ['on' => 'approved', 'to' => $up('all'), 'sets' => [
                    $this->stageTo('已关闭'),
                    ['field' => 'closed_at', 'value' => ['kind' => 'target', 'field' => 'review_date', 'or' => 'now']],
                ]],
            ],
        ]]));

        $this->rectify(self::R1);
        $this->platform->finishFlow(1, 4, 190, self::R1);
        $this->tick();
        $check1 = $this->latest(191);
        $this->assertSame('待检查', $this->root(190, self::R1)['stage']);

        // 检查不通过 → 生成新的整改单；原来那张写成已退回，新的那张不被写
        $this->platform->records[1][191][$check1]['root_values']['verdict'] = '不通过';
        $this->platform->finishFlow(1, 4, 191, $check1, 'approved');
        $this->tick();
        $redo = $this->latest(190);
        $this->assertNotSame(self::R1, $redo);
        $this->assertSame('已退回', $this->root(190, self::R1)['stage']);
        $this->assertSame('待整改', $this->root(190, $redo)['stage']);
        $this->assertCount(0, $this->writebacks($toReview));

        // 新整改单办结 → 第二张检查单：最近的一张（新整改单）待检查，原来那张不动
        $this->platform->finishFlow(1, 4, 190, $redo);
        $this->tick();
        $check2 = $this->latest(191);
        $this->assertNotSame($check1, $check2);
        $this->assertSame('待检查', $this->root(190, $redo)['stage']);
        $this->assertSame('已退回', $this->root(190, self::R1)['stage']);

        // 检查通过 → 复核单生成：两张整改单都写成待复核
        $this->platform->records[1][191][$check2]['root_values']['verdict'] = '通过';
        $this->platform->finishFlow(1, 4, 191, $check2, 'approved');
        $this->tick();
        $review = $this->latest(192);
        $this->assertSame('待复核', $this->root(190, $redo)['stage']);
        $this->assertSame('待复核', $this->root(190, self::R1)['stage']);

        // 复核通过：两张都已关闭，关闭日期取复核单上的复核日期
        $this->platform->records[1][192][$review]['root_values']['review_date'] = '2026-12-05';
        $this->platform->finishFlow(1, 4, 192, $review, 'approved');
        $this->tick();
        foreach ([self::R1, $redo] as $id) {
            $this->assertSame('已关闭', $this->root(190, $id)['stage']);
            $this->assertSame('2026-12-05', $this->root(190, $id)['closed_at']);
        }
        $closing = $this->writebacks($toReview)[0];
        $this->assertSame('approved', $closing['event']);
        $this->assertEqualsCanonicalizing([self::R1, $redo], array_column($closing['written'], 'record_id'));
        // 每张表的记录都只在自己的栏目里被写：检查单、复核单没被碰
        $this->assertSame([190], array_values(array_unique(array_column($this->platform->writes, 'column_id'))));
        $this->assertSame(['done'], array_values(array_unique(array_column($this->writebacks($toCheck), 'status'))));
        $this->assertSame(['done'], array_values(array_unique(array_column($this->writebacks($back), 'status'))));
    }

    public function test_empty_target_field_is_not_written_unless_it_falls_back_to_the_event_time(): void
    {
        $this->enabledRule(FakePlatform::rectifyToCheck());
        $ruleId = $this->enabledRule(FakePlatform::checkToReview(['config' => ['writebacks' => [[
            'on' => 'generated', 'to' => ['kind' => 'ancestor', 'system_id' => 4, 'column_id' => 190, 'reach' => 'nearest'],
            'sets' => [
                // 复核单刚生成出来，复核日期、复核结论都是空的
                ['field' => 'closed_at', 'value' => ['kind' => 'target', 'field' => 'review_date', 'or' => 'now']],
                ['field' => 'last_verdict', 'value' => ['kind' => 'target', 'field' => 'review_result']],
            ],
        ]]]]));
        $this->rectify(self::R1, ['last_verdict' => '原来的']);
        $this->platform->finishFlow(1, 4, 190, self::R1);
        $this->tick();
        $this->platform->finishFlow(1, 4, 191, $this->latest(191), 'approved');
        $this->tick();

        // 空着的不拿去盖上游已有的内容；配了「空着时用事件发生的时间」的填今天（北京时间）
        $this->assertSame('原来的', $this->root(190, self::R1)['last_verdict']);
        $this->assertSame(CarbonImmutable::now('Asia/Shanghai')->format('Y-m-d'), $this->root(190, self::R1)['closed_at']);
        $this->assertSame(['closed_at'], array_keys($this->platform->writes[0]['set']));
        $this->assertSame('done', $this->writebacks($ruleId)[0]['status']);
    }

    public function test_condition_not_met_skips(): void
    {
        $ruleId = $this->enabledRule($this->rectifyRule([[
            'on' => 'approved', 'to' => ['kind' => 'source'],
            'conditions' => [['field' => 'verdict', 'op' => 'eq', 'value' => '通过']],
            'sets' => [$this->stageTo('待复核')],
        ]]));
        $this->rectify(self::R1);
        $this->platform->finishFlow(1, 4, 190, self::R1);
        $this->tick();
        $check = $this->latest(191);
        $this->platform->records[1][191][$check]['root_values']['verdict'] = '不通过';
        $this->platform->finishFlow(1, 4, 191, $check, 'approved');
        $this->tick();

        $this->assertCount(0, $this->platform->writes);
        $this->assertSame('待整改', $this->root(190, self::R1)['stage']);
        $items = $this->writebacks($ruleId);
        $this->assertSame('skipped', $items[0]['status']);
        $this->assertStringContainsString('不满足回写条件', $items[0]['reason']);
    }

    public function test_a_late_older_event_does_not_overwrite_a_newer_one(): void
    {
        $ruleId = $this->enabledRule($this->rectifyRule([
            ['key' => 'made', 'on' => 'generated', 'to' => ['kind' => 'source'], 'sets' => [$this->stageTo('待检查'), ['field' => 'made', 'value' => ['kind' => 'count']]]],
            ['key' => 'ok', 'on' => 'approved', 'to' => ['kind' => 'source'], 'sets' => [$this->stageTo('待复核')]],
        ]));
        $this->rectify(self::R1);
        $this->platform->finishFlow(1, 4, 190, self::R1);
        $this->tick();
        $this->assertSame('待检查', $this->root(190, self::R1)['stage']);
        $this->platform->finishFlow(1, 4, 191, $this->latest(191), 'approved');
        $this->tick();
        $this->assertSame('待复核', $this->root(190, self::R1)['stage']);

        // 「生成出来时」那一条当时没成、现在才重试（晚到的旧事件）：治理状态已经被更新的事件写过，不盖回去；别的字段照写
        $old = DgWriteback::acrossCompanies()->where('event', 'generated')->firstOrFail();
        DgWriteback::acrossCompanies()->whereKey($old->id)->update(['status' => 'failed', 'reason' => '当时没成']);
        $this->platform->records[1][190][self::R1]['root_values']['made'] = 0;
        $this->api('POST', "/writebacks/{$old->id}/retry")->assertOk();
        $this->drain();
        $this->assertSame('待复核', $this->root(190, self::R1)['stage']);
        $this->assertSame(1, $this->root(190, self::R1)['made']);
        $item = collect($this->writebacks($ruleId))->firstWhere('id', $old->id);
        $this->assertSame('done', $item['status']);
        $this->assertSame(['made'], $item['written'][0]['changed']);
        $this->assertStringContainsString('更新的事件', $item['written'][0]['note']);

        // 同一秒里：单据先生成出来、流程后结束（比如一提交就自动通过的流程），生成出来那一条后做也盖不掉
        $mark = DgWritebackMark::acrossCompanies()->where('field_code', 'stage')->firstOrFail();
        $this->assertSame(1, $mark->event_rank);
        DgWriteback::acrossCompanies()->whereKey($old->id)->update(['status' => 'failed', 'event_at' => CarbonImmutable::createFromTimestamp($mark->event_ts)]);
        $this->api('POST', "/writebacks/{$old->id}/retry")->assertOk();
        $this->drain();
        $this->assertSame('待复核', $this->root(190, self::R1)['stage']);
    }

    public function test_rule_validation_only_lets_readonly_root_fields_be_written(): void
    {
        $try = fn (array $writeback): TestResponse => $this->api('POST', '/rules', $this->rectifyRule([$writeback + ['on' => 'generated', 'to' => ['kind' => 'source']]]));
        $set = static fn (string $field, array $value): array => ['sets' => [['field' => $field, 'value' => $value]]];

        // 不是只读的字段
        $this->assertStringContainsString('不是只读字段', $try($set('title', ['kind' => 'const', 'value' => 'x']))->assertStatus(422)->json('message'));
        // 公式字段
        $this->assertStringContainsString('公式字段', $try($set('calc', ['kind' => 'const', 'value' => 3]))->assertStatus(422)->json('message'));
        // 不在名单里的类型（成员字段）
        $this->assertStringContainsString('不能回写', $try($set('handler', ['kind' => 'const', 'value' => 'x']))->assertStatus(422)->json('message'));
        // 不存在的字段
        $try($set('nope', ['kind' => 'const', 'value' => 'x']))->assertStatus(422);
        // 下拉的固定值不在选项里
        $this->assertStringContainsString('这个选项', $try($set('stage', ['kind' => 'const', 'value' => '随便写']))->assertStatus(422)->json('message'));
        // 数字字段填文字、日期字段填固定值、「事件发生的时间」填进下拉
        $try($set('made', ['kind' => 'const', 'value' => '三']))->assertStatus(422);
        $try($set('closed_at', ['kind' => 'const', 'value' => '2026-12-06']))->assertStatus(422);
        $try($set('stage', ['kind' => 'now']))->assertStatus(422);
        // 取目标单据的字段：类型要对得上（成员字段填不进文字）；字段要在目标表单里
        $try($set('last_verdict', ['kind' => 'target', 'field' => 'handler']))->assertStatus(422);
        $try($set('last_verdict', ['kind' => 'target', 'field' => 'nope']))->assertStatus(422);
        // 个数只能写到来源单据上
        $this->api('POST', '/rules', $this->rectifyRule([[
            'on' => 'generated', 'to' => ['kind' => 'ancestor', 'system_id' => 4, 'column_id' => 190, 'reach' => 'all'],
            'sets' => [['field' => 'made', 'value' => ['kind' => 'count']]],
        ]]))->assertStatus(422);
        // 被写的表单要是配规则的人管得了、已发布的
        $this->assertStringContainsString('设计权限', $this->api('POST', '/rules', $this->rectifyRule([[
            'on' => 'generated', 'to' => ['kind' => 'ancestor', 'system_id' => 4, 'column_id' => 999, 'reach' => 'all'],
            'sets' => [$this->stageTo('待检查')],
        ]]))->assertStatus(422)->json('message'));
        // 时机不对、同一个字段写两次、条件里的字段不在目标表单里、太多
        $this->api('POST', '/rules', $this->rectifyRule([['on' => 'submitted', 'to' => ['kind' => 'source'], 'sets' => [$this->stageTo('待检查')]]]))->assertStatus(422);
        $try(['sets' => [$this->stageTo('待检查'), $this->stageTo('待复核')]])->assertStatus(422);
        $try(['conditions' => [['field' => 'nope', 'op' => 'not_empty']], 'sets' => [$this->stageTo('待检查')]])->assertStatus(422);
        $this->api('POST', '/rules', $this->rectifyRule(array_fill(0, 6, ['on' => 'generated', 'to' => ['kind' => 'source'], 'sets' => [$this->stageTo('待检查')]])))->assertStatus(422);
        // 目标表单不是流程表单：没有「流程通过」这个时机（随手拍 188 → 整改单 190 反过来配一条：目标是普通表单 195）
        $this->assertSame(0, DgRule::acrossCompanies()->count());

        // 只读的标签页里的字段算只读；条件、几种取值都对的能存，标识自动补、重复的标识重新给
        $ok = $this->api('POST', '/rules', $this->rectifyRule([
            ['key' => 'a', 'on' => 'generated', 'to' => ['kind' => 'source'], 'sets' => [['field' => 'tab_note', 'value' => ['kind' => 'const', 'value' => '已出检查单']]]],
            ['key' => 'a', 'on' => 'approved', 'to' => ['kind' => 'source'], 'conditions' => [['field' => 'verdict', 'op' => 'eq', 'value' => '通过']],
                'sets' => [$this->stageTo('待复核'), ['field' => 'closed_at', 'value' => ['kind' => 'now']], ['field' => 'last_verdict', 'value' => ['kind' => 'target', 'field' => 'verdict']]]],
            ['key' => 'Bad Key!', 'on' => 'rejected', 'to' => ['kind' => 'ancestor', 'system_id' => 4, 'column_id' => 190], 'sets' => [$this->stageTo('已退回')]],
        ]))->assertCreated();
        $saved = $ok->json('rule.config.writebacks');
        $this->assertSame(['a', 'w1', 'w2'], array_column($saved, 'key'));
        $this->assertSame('nearest', $saved[2]['to']['reach']);
        $this->assertSame(['kind' => 'target', 'field' => 'verdict'], $saved[1]['sets'][2]['value']);

        // 保存时原样带回（规则编辑页就是这么做的）：一个字都不变
        $rule = $ok->json('rule');
        $again = $this->api('PUT', "/rules/{$rule['id']}", [
            'name' => $rule['name'], 'source_system_id' => 4, 'source_column_id' => 190, 'target_system_id' => 4, 'target_column_id' => 191,
            'split_mode' => 'record', 'source_subform_id' => null, 'config' => $rule['config'], 'version' => $rule['version'],
        ])->assertOk();
        $this->assertSame($saved, $again->json('rule.config.writebacks'));
    }

    public function test_approved_writeback_needs_a_flow_form_target(): void
    {
        // 目标是普通表单（195 分派人员设置）时，没有「流程通过」这个时机
        $this->platform->definitions[1][230]['fields'][] = ['id' => 'memo', 'code' => 'memo', 'label' => '备注', 'type' => 'input_text', 'parentId' => null, 'required' => false, 'readonly' => false, 'specialSettings' => []];
        $input = [
            'name' => '整改单登记到设置表', 'source_system_id' => 4, 'source_column_id' => 190, 'target_system_id' => 4, 'target_column_id' => 195,
            'split_mode' => 'record', 'source_subform_id' => null,
            'config' => [
                'mappings' => [['target' => 'rule_name', 'source' => ['kind' => 'root', 'field' => 'title']]],
                'actor' => ['mode' => 'trigger'],
                'writebacks' => [['on' => 'approved', 'to' => ['kind' => 'source'], 'sets' => [$this->stageTo('待复核')]]],
            ],
        ];
        $this->assertStringContainsString('不是流程表单', $this->api('POST', '/rules', $input)->assertStatus(422)->json('message'));
        $input['config']['writebacks'][0]['on'] = 'generated';
        $this->api('POST', '/rules', $input)->assertCreated();
    }

    public function test_field_that_stopped_being_readonly_fails_and_can_be_retried(): void
    {
        $ruleId = $this->enabledRule($this->rectifyRule([['on' => 'generated', 'to' => ['kind' => 'source'], 'sets' => [$this->stageTo('待检查')]]]));
        // 规则保存以后，整改单表单重新发布，「治理状态」不再只读
        $fields = FakePlatform::rectifyFields();
        foreach ($fields as &$f) {
            if ($f['id'] === 'stage') {
                $f['readonly'] = false;
            }
        }
        unset($f);
        $this->platform->definitions[1][240] = ['column_id' => 190, 'fields' => $fields];
        $this->platform->published[1][190] = 240;

        $this->rectify(self::R1);
        $this->platform->finishFlow(1, 4, 190, self::R1);
        $this->tick();
        // 检查单照样生成了；回写没成，表单服务没被调
        $this->assertCount(1, $this->platform->creates);
        $this->assertCount(0, $this->platform->writes);
        $this->assertSame('待整改', $this->root(190, self::R1)['stage']);
        $items = $this->writebacks($ruleId);
        $this->assertSame('failed', $items[0]['status']);
        $this->assertStringContainsString('不是只读字段', $items[0]['reason']);
        $this->assertTrue($items[0]['can_retry']);
        $this->api('GET', '/rules')->assertOk()->assertJsonPath('items.0.writeback_failed', 1);
        $this->api('GET', "/rules/{$ruleId}/writebacks?status=failed")->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('failed_count', 1);

        // 只有管理员能看、能重试
        $this->api('GET', "/rules/{$ruleId}/writebacks", [], 1, 2)->assertStatus(403);
        $this->api('POST', "/writebacks/{$items[0]['id']}/retry", [], 1, 2)->assertStatus(403);

        // 管理员把字段改回只读、重新发布，点重试：写上了
        $this->platform->definitions[1][241] = ['column_id' => 190, 'fields' => FakePlatform::rectifyFields()];
        $this->platform->published[1][190] = 241;
        $this->api('POST', "/writebacks/{$items[0]['id']}/retry")->assertOk();
        $this->drain();
        $this->assertSame('待检查', $this->root(190, self::R1)['stage']);
        $this->assertSame(241, $this->platform->writes[0]['definition_id']);
        $this->assertSame('done', $this->writebacks($ruleId)[0]['status']);
        // 已经成了的不能再点
        $this->api('POST', "/writebacks/{$items[0]['id']}/retry")->assertStatus(409);
        $this->api('POST', '/writebacks/99999/retry')->assertStatus(404);
    }

    public function test_forms_service_refusal_is_recorded_as_failed(): void
    {
        // 表单服务自己再查一遍只读：docgen 这边看着是只读（缓存着的旧定义），表单服务那边已经不是了
        $ruleId = $this->enabledRule($this->rectifyRule([['on' => 'generated', 'to' => ['kind' => 'source'], 'sets' => [$this->stageTo('待检查')]]]));
        $this->rectify(self::R1);
        // 让 docgen 先把定义读进缓存，再把假平台里的定义改掉
        $this->api('GET', '/meta/fields?system_id=4&column_id=190')->assertOk();
        foreach ($this->platform->definitions[1][220]['fields'] as &$f) {
            if ($f['id'] === 'stage') {
                $f['readonly'] = false;
            }
        }
        unset($f);
        $this->platform->finishFlow(1, 4, 190, self::R1);
        $this->tick();
        $this->assertCount(1, $this->platform->writes);
        $this->assertSame('待整改', $this->root(190, self::R1)['stage']);
        $items = $this->writebacks($ruleId);
        $this->assertSame('failed', $items[0]['status']);
        $this->assertStringContainsString('不是只读字段', $items[0]['reason']);
    }

    public function test_forms_service_down_is_retried_later_then_gives_up(): void
    {
        $ruleId = $this->enabledRule($this->rectifyRule([['on' => 'generated', 'to' => ['kind' => 'source'], 'sets' => [$this->stageTo('待检查')]]]));
        $this->rectify(self::R1);
        $this->platform->finishFlow(1, 4, 190, self::R1);
        $this->platform->writeDown = true;
        $this->tick();
        $this->assertSame('待整改', $this->root(190, self::R1)['stage']);
        $items = $this->writebacks($ruleId);
        $this->assertSame('pending', $items[0]['status']);
        $this->assertSame(1, DgWriteback::acrossCompanies()->value('tries'));
        // 刚试过：要隔一会儿才再试
        $this->assertNull(app(WritebackRunner::class)->claim());

        // 到时间了，表单服务也好了：写上（-1：这一秒里刚试过的也算到时间了）
        config(['docgen.writeback_retry_seconds' => -1]);
        $this->platform->writeDown = false;
        $this->drain();
        $this->assertSame('待检查', $this->root(190, self::R1)['stage']);
        $this->assertSame('done', $this->writebacks($ruleId)[0]['status']);

        // 一直不好：试到上限记成没成，可以点重试
        config(['docgen.writeback_max_tries' => 2]);
        $this->rectify(self::R2);
        $this->platform->finishFlow(1, 4, 190, self::R2);
        $this->platform->writeDown = true;
        $this->tick();
        $this->drain();
        $failed = $this->writebacks($ruleId)[0];
        $this->assertSame('failed', $failed['status']);
        $this->assertStringContainsString('试了 2 次', $failed['reason']);
        $this->platform->writeDown = false;
        $this->api('POST', "/writebacks/{$failed['id']}/retry")->assertOk();
        $this->drain();
        $this->assertSame('待检查', $this->root(190, self::R2)['stage']);

        // 读目标单据时表单服务坏了：也是稍后再试，不是没成
        config(['docgen.writeback_max_tries' => 10]);
        $third = 'cccccccccccccccccccc0003';
        $this->rectify($third);
        $this->platform->finishFlow(1, 4, 190, $third);
        app(TriggerScanner::class)->scan(300);
        $triggers = app(TriggerRunner::class);
        while (($t = $triggers->claim()) !== null) {
            $triggers->run($t);
        }
        $runner = app(JobRunner::class);
        while (($job = $runner->claim()) !== null) {
            $runner->run($job);
        }
        $this->platform->detailDown = true;
        $writebacks = app(WritebackRunner::class);
        $writebacks->run($writebacks->claim());
        $this->assertSame('pending', $this->writebacks($ruleId)[0]['status']);
        $this->platform->detailDown = false;
        $this->drain();
        $this->assertSame('待检查', $this->root(190, $third)['stage']);
    }

    public function test_rule_disabled_or_records_gone(): void
    {
        $ruleId = $this->enabledRule($this->rectifyRule([['on' => 'approved', 'to' => ['kind' => 'source'], 'sets' => [$this->stageTo('待复核')]]]));
        $this->rectify(self::R1);
        $this->rectify(self::R2);
        foreach ([self::R1, self::R2] as $id) {
            $this->platform->finishFlow(1, 4, 190, $id);
            $this->tick();
            $checks[] = $this->latest(191);
        }

        // 上游的整改单被删了：不算没成，记一笔
        $this->platform->records[1][190][self::R1]['status'] = 'deleted';
        $this->platform->finishFlow(1, 4, 191, $checks[0], 'approved');
        $this->tick();
        $item = $this->writebacks($ruleId)[0];
        $this->assertSame('done', $item['status']);
        $this->assertStringContainsString('已经不存在', $item['written'][0]['note']);

        // 登记了、还没做，规则被停用：不写
        $this->platform->finishFlow(1, 4, 191, $checks[1], 'approved');
        app(TriggerScanner::class)->scan(300);
        $this->api('POST', "/rules/{$ruleId}/disable")->assertOk();
        $this->drain();
        $item = $this->writebacks($ruleId)[0];
        $this->assertSame('skipped', $item['status']);
        $this->assertStringContainsString('停用', $item['reason']);
        $this->assertSame('待整改', $this->root(190, self::R2)['stage']);
    }

    public function test_companies_do_not_see_or_write_each_others_records(): void
    {
        $writebacks = [['on' => 'generated', 'to' => ['kind' => 'source'], 'sets' => [$this->stageTo('待检查')]]];
        $rule1 = $this->enabledRule($this->rectifyRule($writebacks));
        $rule2 = $this->enabledRule($this->rectifyRule($writebacks), 2, 9);
        // 两家企业里同样编号的整改单
        $this->rectify(self::R1);
        $this->rectify(self::R1, ['handler' => $this->member(101), 'checker' => $this->member(101)], 2, 9);

        // 只有企业 1 的流程结束
        $this->platform->finishFlow(1, 4, 190, self::R1);
        $this->tick();
        $this->assertSame('待检查', $this->root(190, self::R1, 1)['stage']);
        $this->assertSame('待整改', $this->root(190, self::R1, 2)['stage']);
        $this->assertSame([1], array_column($this->platform->writes, 'company_id'));

        // 企业 2 的管理员看不到企业 1 的规则和回写，也重试不了
        $id = DgWriteback::acrossCompanies()->where('company_id', 1)->value('id');
        $this->api('GET', "/rules/{$rule1}/writebacks", [], 2, 9)->assertStatus(404);
        $this->api('POST', "/writebacks/{$id}/retry", [], 2, 9)->assertStatus(404);
        $this->assertCount(0, $this->writebacks($rule2, 2, 9));

        // 企业 2 自己的流程结束：写的是企业 2 的那一张，记在企业 2 名下
        $this->platform->finishFlow(2, 4, 190, self::R1);
        $this->tick();
        $this->assertSame('待检查', $this->root(190, self::R1, 2)['stage']);
        $this->assertSame([1, 2], array_column($this->platform->writes, 'company_id'));
        $this->assertSame([1, 2], DgWriteback::acrossCompanies()->orderBy('id')->pluck('company_id')->all());
        $this->assertSame([1, 2], DgWritebackMark::acrossCompanies()->orderBy('id')->pluck('company_id')->all());
        $this->assertCount(1, $this->writebacks($rule2, 2, 9));
    }
}
