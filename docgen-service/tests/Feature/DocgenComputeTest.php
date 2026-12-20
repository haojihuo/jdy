<?php

namespace Tests\Feature;

use App\Docgen\Auto\TriggerRunner;
use App\Docgen\Auto\TriggerScanner;
use App\Docgen\Generate\JobRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\FakePlatform;
use Tests\TestCase;

/**
 * 2026-12-06 补的五样：实际办理人、两个日期差几天、条件比大小、规则表对不上就不生成、取来的数再乘一个数。
 * 场景：整改单（190）办结 → 检查单（191），带上实际整改人和超期天数；检查单办结 → 按规则表给整改人记一笔扣分。
 */
class DocgenComputeTest extends TestCase
{
    use RefreshDatabase;

    private const R1 = 'abababababababababab0001';

    private const R2 = 'abababababababababab0002';

    private const C1 = 'cdcdcdcdcdcdcdcdcdcd0001';

    private const C2 = 'cdcdcdcdcdcdcdcdcdcd0002';

    private const C3 = 'cdcdcdcdcdcdcdcdcdcd0003';

    private FakePlatform $platform;

    protected function setUp(): void
    {
        parent::setUp();
        $this->platform = new FakePlatform;
        $this->platform->install();
    }

    private function api(string $method, string $uri, array $data = []): TestResponse
    {
        return $this->json($method, '/api/v1/docgen'.$uri, $data, [
            'X-Docgen-Gateway-Token' => FakePlatform::TOKEN, 'X-Company-Id' => '1', 'X-User-Id' => '1',
        ]);
    }

    private function enabledRule(array $input): int
    {
        $id = $this->api('POST', '/rules', $input)->assertCreated()->json('rule.id');
        $this->api('POST', "/rules/{$id}/enable")->assertOk();

        return $id;
    }

    private function tick(): void
    {
        app(TriggerScanner::class)->scan(300);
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
        return ['id' => (string) $orgId, 'name' => '成员'.$orgId];
    }

    private function auto(string $on = 'approved'): array
    {
        return [
            'manual' => ['enabled' => false], 'auto' => ['enabled' => true, 'on' => $on],
            'actor' => ['mode' => 'source_creator'], 'submit_mode' => 'submit', 'max_items' => 50,
        ];
    }

    /** 整改单 → 检查单：整改人取实际办理的那个人，超期天数 = 完成日期 − 整改期限 */
    private function rectifyToCheck(): array
    {
        return [
            'name' => '整改办结生成检查单',
            'source_system_id' => 4, 'source_column_id' => 190, 'target_system_id' => 4, 'target_column_id' => 191,
            'split_mode' => 'record', 'source_subform_id' => null,
            'config' => [
                'mappings' => [
                    ['target' => 'title', 'source' => ['kind' => 'root', 'field' => 'title']],
                    ['target' => 'handler', 'source' => ['kind' => 'finisher', 'among' => 'handlers']],
                    ['target' => 'late_days', 'source' => ['kind' => 'days', 'from' => 'deadline', 'to' => 'done_at']],
                    ['target' => 'handler_dept', 'source' => ['kind' => 'member_dept', 'of' => 'handler']],
                ],
            ] + $this->auto(),
        ];
    }

    /** 检查单 → 整改单上记扣分：超期了才生成；每天扣几分看规则表，规则表里没有启用的规则就不生成 */
    private function checkToPenalty(): array
    {
        return [
            'name' => '超期扣分',
            'source_system_id' => 4, 'source_column_id' => 191, 'target_system_id' => 4, 'target_column_id' => 190,
            'split_mode' => 'record', 'source_subform_id' => null,
            'config' => [
                'mappings' => [['target' => 'title', 'source' => ['kind' => 'root', 'field' => 'title']]],
                'conditions' => [['field' => 'late_days', 'op' => 'gt', 'value' => '0']],
                'lookups' => [[
                    'system_id' => 4, 'column_id' => 195,
                    'where' => [['field' => 'enabled', 'source' => ['kind' => 'const', 'value' => '启用']]],
                    'order' => ['field' => 'priority', 'dir' => 'desc'],
                    'miss' => 'skip',
                    'takes' => [['target' => 'penalty', 'field' => 'limit_days', 'times' => ['kind' => 'root', 'field' => 'late_days']]],
                ]],
            ] + $this->auto(),
        ];
    }

    public function test_finisher_is_picked_from_the_list_and_days_are_counted(): void
    {
        $ruleId = $this->enabledRule($this->rectifyToCheck());
        $saved = $this->api('GET', "/rules/{$ruleId}")->assertOk()->json('rule.config.mappings');
        $this->assertSame(['kind' => 'finisher', 'among' => 'handlers'], $saved[1]['source']);
        $this->assertSame(['kind' => 'days', 'from' => 'deadline', 'to' => 'done_at'], $saved[2]['source']);

        // 名单两个人，最后是平台用户 3（组织成员 103）办的；期限 12-01，完成 12-04 → 超 3 天
        $this->platform->addRecord(1, 190, self::R1, 2, [
            'title' => '配电箱', 'handlers' => [$this->member(102), $this->member(103)],
            'deadline' => '2026-12-01', 'done_at' => '2026-12-04 08:30:00',
        ]);
        $this->platform->finishFlow(1, 4, 190, self::R1, 'approved', null, 3);
        // 名单只有一个人：就是他，不用问是谁办的；没填期限 → 没有超期天数（不是 0）
        $this->platform->addRecord(1, 190, self::R2, 2, [
            'title' => '气瓶', 'handlers' => [$this->member(102)], 'done_at' => '2026-12-04',
        ]);
        $this->platform->finishFlow(1, 4, 190, self::R2);
        $this->tick();

        $byTitle = [];
        foreach ($this->platform->creates as $c) {
            $byTitle[$c['root_values']['title']] = $c['root_values'];
        }
        $this->assertSame($this->member(103), $byTitle['配电箱']['handler']);
        $this->assertSame(3, $byTitle['配电箱']['late_days']);
        $this->assertSame($this->member(102), $byTitle['气瓶']['handler']);
        $this->assertArrayNotHasKey('late_days', $byTitle['气瓶']);
        // 整改人的部门：认出来是成员 103，他的主部门是设备部；成员 102 没有主部门，这一项空着
        $this->assertSame(['kind' => 'member_dept', 'of' => 'handler'], $saved[3]['source']);
        $this->assertSame(['id' => '7', 'name' => '设备部'], $byTitle['配电箱']['handler_dept']);
        $this->assertArrayNotHasKey('handler_dept', $byTitle['气瓶']);
    }

    public function test_finisher_stays_empty_when_nobody_on_the_list_matches(): void
    {
        $this->enabledRule($this->rectifyToCheck());
        // 名单两个人，办的人不在名单上（转交给了别人）：不猜，这一项空着；提前完成 → 负的天数
        $this->platform->addRecord(1, 190, self::R1, 2, [
            'title' => '货架', 'handlers' => [$this->member(102), $this->member(103)],
            'deadline' => '2026-12-10', 'done_at' => '2026-12-08',
        ]);
        $this->platform->finishFlow(1, 4, 190, self::R1, 'approved', null, 1);
        $this->tick();

        $this->assertCount(1, $this->platform->creates);
        $this->assertArrayNotHasKey('handler', $this->platform->creates[0]['root_values']);
        $this->assertSame(-2, $this->platform->creates[0]['root_values']['late_days']);
    }

    public function test_ordered_condition_rule_table_miss_and_multiplied_value(): void
    {
        $ruleId = $this->enabledRule($this->checkToPenalty());
        $this->assertSame('skip', $this->api('GET', "/rules/{$ruleId}")->assertOk()->json('rule.config.lookups.0.miss'));

        // 规则表里还没有启用的规则：超期 2 天的检查单办结 → 不生成，记成「不用生成」而不是「没成」
        $this->platform->addAssignRule(1, 'f0000000000000000000000a', ['rule_name' => '整改超时', 'enabled' => '停用', 'limit_days' => -2]);
        $this->platform->addRecord(1, 191, self::C1, 2, ['title' => '纸箱', 'late_days' => 2]);
        $this->platform->finishFlow(1, 4, 191, self::C1);
        $this->tick();
        $this->assertCount(0, $this->platform->creates);
        $first = $this->api('GET', "/rules/{$ruleId}/triggers")->assertOk()->json('items.0');
        $this->assertSame('skipped', $first['status']);
        $this->assertStringContainsString('规则表里没有对得上', (string) $first['reason']);

        // 启用一条「每天 −2」：超期 3 天 → −6；没超期（0 天）的不满足条件，不生成
        $this->platform->addAssignRule(1, 'f0000000000000000000000b', ['rule_name' => '整改超时', 'limit_days' => -2]);
        $this->platform->addRecord(1, 191, self::C2, 2, ['title' => '配电箱', 'late_days' => 3]);
        $this->platform->addRecord(1, 191, self::C3, 2, ['title' => '气瓶', 'late_days' => 0]);
        $this->platform->finishFlow(1, 4, 191, self::C2);
        $this->platform->finishFlow(1, 4, 191, self::C3);
        $this->tick();

        $this->assertCount(1, $this->platform->creates);
        $this->assertSame('配电箱', $this->platform->creates[0]['root_values']['title']);
        $this->assertSame(-6, $this->platform->creates[0]['root_values']['penalty']);
    }

    public function test_saving_checks_the_new_settings(): void
    {
        $bad = function (array $input, callable $change): string {
            $change($input);
            $resp = $this->api('POST', '/rules', $input)->assertStatus(422);

            return json_encode($resp->json(), JSON_UNESCAPED_UNICODE);
        };

        $this->assertStringContainsString('实际办理人', $bad($this->rectifyToCheck(), function (array &$i): void {
            $i['config']['mappings'][1]['source']['among'] = 'title';
        }));
        $this->assertStringContainsString('两个日期字段', $bad($this->rectifyToCheck(), function (array &$i): void {
            $i['config']['mappings'][2]['source']['to'] = 'title';
        }));
        $this->assertStringContainsString('不是数字字段', $bad($this->rectifyToCheck(), function (array &$i): void {
            $i['config']['mappings'][2]['target'] = 'checker';
        }));
        $this->assertStringContainsString('成员所在的部门', $bad($this->rectifyToCheck(), function (array &$i): void {
            $i['config']['mappings'][3]['source']['of'] = 'title';
        }));
        $this->assertStringContainsString('不是部门字段', $bad($this->rectifyToCheck(), function (array &$i): void {
            $i['config']['mappings'][3]['target'] = 'checker';
        }));
        $this->assertStringContainsString('不能比大小', $bad($this->checkToPenalty(), function (array &$i): void {
            $i['config']['conditions'][0] = ['field' => 'title', 'op' => 'gt', 'value' => '0'];
        }));
        $this->assertStringContainsString('要填数字', $bad($this->checkToPenalty(), function (array &$i): void {
            $i['config']['conditions'][0]['value'] = '很多';
        }));
        $this->assertStringContainsString('要乘的数', $bad($this->checkToPenalty(), function (array &$i): void {
            $i['config']['lookups'][0]['takes'][0]['times'] = ['kind' => 'root', 'field' => 'title'];
        }));
    }
}
