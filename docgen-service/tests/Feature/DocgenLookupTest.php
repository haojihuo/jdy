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
 * 按规则表匹配（处理人照「人员设置」自动定）和子表整表带过去。
 * 假平台里：栏目 195 分派人员设置（规则表）、196 隐患上报、197 分派单；组织成员号 101 / 102 / 103 对应平台用户 1 / 2 / 3。
 */
class DocgenLookupTest extends TestCase
{
    use RefreshDatabase;

    private const S1 = 'eeeeeeeeeeeeeeeeeeee0001';

    private const S2 = 'eeeeeeeeeeeeeeeeeeee0002';

    private const S3 = 'eeeeeeeeeeeeeeeeeeee0003';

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

    private function triggers(int $ruleId): array
    {
        return $this->api('GET', "/rules/{$ruleId}/triggers")->assertOk()->json('items');
    }

    private function member(int $orgId): array
    {
        return ['id' => (string) $orgId, 'name' => '成员'.$orgId];
    }

    private function row(string $text, string $level): array
    {
        return ['h_description' => $text, 'h_risk_level' => $level, 'h_photos' => [['id' => 7, 'name' => 'a.jpg']]];
    }

    /** 四条分派规则：日常（不限）、重大专用、停用的、仓储部专用 */
    private function seedAssignRules(int $company = 1): void
    {
        $p = $this->platform;
        $p->addAssignRule($company, 'f0000000000000000000000a', ['rule_name' => '日常隐患分派', 'assignees' => [$this->member(102)], 'limit_days' => 3, 'priority' => 0]);
        $p->addAssignRule($company, 'f0000000000000000000000b', ['rule_name' => '重大隐患分派', 'levels' => ['重大'], 'assignees' => [$this->member(103), $this->member(102)], 'limit_days' => 1, 'priority' => 100]);
        $p->addAssignRule($company, 'f0000000000000000000000c', ['rule_name' => '节假日值班分派', 'enabled' => '停用', 'assignees' => [$this->member(101)], 'priority' => 999]);
        $p->addAssignRule($company, 'f0000000000000000000000d', ['rule_name' => '仓储部分派', 'depts' => [['id' => '7', 'name' => '仓储部']], 'assignees' => [$this->member(101)], 'priority' => 50]);
    }

    public function test_one_report_makes_one_dispatch_with_all_rows_and_matched_people(): void
    {
        $this->seedAssignRules();
        $ruleId = $this->enabledRule(FakePlatform::reportToDispatch());

        // 一次上报两条隐患，其中一条重大 → 对上「重大隐患分派」（权重 100），不是停用的那条（权重 999）
        $this->platform->addReport(1, self::S1, 2, [$this->row('配电箱门敞开', '一般'), $this->row('疏散通道堵死', '重大'), []]);
        $this->platform->finishFlow(1, 4, 196, self::S1);
        $this->tick();

        $this->assertCount(1, $this->platform->creates);
        $create = $this->platform->creates[0];
        $this->assertSame(232, $create['definition_id']);
        $this->assertSame(2, $create['created_by']);
        $this->assertSame('SB0001', $create['root_values']['source_no']);
        $this->assertSame([$this->member(103), $this->member(102)], $create['root_values']['dispatchers']);
        $this->assertSame(1, $create['root_values']['limit_days']);
        $this->assertSame('重大隐患分派', $create['root_values']['matched_rule']);
        // 子表整表带过去：两行（空行不带），列按目标子表的列名存，顺序不变
        $this->assertSame([
            ['i_description' => '配电箱门敞开', 'i_level' => '一般', 'i_photos' => [['id' => 7, 'name' => 'a.jpg']]],
            ['i_description' => '疏散通道堵死', 'i_level' => '重大', 'i_photos' => [['id' => 7, 'name' => 'a.jpg']]],
        ], $create['subform_values']['items']);
        $this->assertSame('done', $this->triggers($ruleId)[0]['status']);

        // 只有一般隐患 → 对上「日常隐患分派」
        $this->platform->addReport(1, self::S2, 2, [$this->row('灭火器压力不足', '一般')]);
        $this->platform->finishFlow(1, 4, 196, self::S2);
        // 仓储部上报的一般隐患 → 「仓储部分派」（权重 50）排在「日常」（权重 0）前面
        $this->platform->addReport(1, self::S3, 2, [$this->row('货架超高', '一般')], ['dept' => ['id' => '7', 'name' => '仓储部']]);
        $this->platform->finishFlow(1, 4, 196, self::S3);
        $this->tick();

        $this->assertCount(3, $this->platform->creates);
        $byNo = [];
        foreach ($this->platform->creates as $c) {
            $byNo[$c['root_values']['source_no']] = $c['root_values'];
        }
        $this->assertSame('日常隐患分派', $byNo['SB0002']['matched_rule']);
        $this->assertSame([$this->member(102)], $byNo['SB0002']['dispatchers']);
        $this->assertSame(3, $byNo['SB0002']['limit_days']);
        $this->assertSame('仓储部分派', $byNo['SB0003']['matched_rule']);
        $this->assertSame([$this->member(101)], $byNo['SB0003']['dispatchers']);
    }

    public function test_no_matching_rule_uses_the_fallback_people_or_fails_without_one(): void
    {
        // 规则表里只有一条停用的：谁都对不上
        $this->platform->addAssignRule(1, 'f0000000000000000000000c', ['rule_name' => '停用的', 'enabled' => '停用', 'assignees' => [$this->member(103)]]);
        $withFallback = $this->enabledRule(FakePlatform::reportToDispatch());
        $this->platform->addReport(1, self::S1, 2, [$this->row('配电箱门敞开', '一般')]);
        $this->platform->finishFlow(1, 4, 196, self::S1);
        $this->tick();

        $this->assertCount(1, $this->platform->creates);
        $root = $this->platform->creates[0]['root_values'];
        // 兜底成员 101：存成成员字段的样子（组织成员号 + 姓名）
        $this->assertSame([$this->member(101)], $root['dispatchers']);
        $this->assertArrayNotHasKey('matched_rule', $root);
        $this->assertArrayNotHasKey('limit_days', $root);

        // 同样的规则去掉兜底：分派人是必填，对不上就不生成、记成没成
        $this->api('POST', "/rules/{$withFallback}/disable")->assertOk();
        $input = FakePlatform::reportToDispatch(['name' => '没有兜底']);
        unset($input['config']['lookups'][0]['takes'][0]['fallback']);
        $noFallback = $this->enabledRule($input);
        $this->platform->addReport(1, self::S2, 2, [$this->row('灭火器压力不足', '一般')]);
        $this->platform->finishFlow(1, 4, 196, self::S2);
        $this->tick();

        $this->assertCount(1, $this->platform->creates);
        $failed = $this->triggers($noFallback)[0];
        $this->assertSame('failed', $failed['status']);
        $this->assertStringContainsString('没有一条对得上', $failed['reason']);
    }

    public function test_matched_rule_with_empty_people_falls_back(): void
    {
        $this->platform->addAssignRule(1, 'f0000000000000000000000a', ['rule_name' => '忘了选人', 'assignees' => [], 'limit_days' => 2]);
        $this->enabledRule(FakePlatform::reportToDispatch());
        $this->platform->addReport(1, self::S1, 2, [$this->row('配电箱门敞开', '一般')]);
        $this->platform->finishFlow(1, 4, 196, self::S1);
        $this->tick();

        $root = $this->platform->creates[0]['root_values'];
        $this->assertSame([$this->member(101)], $root['dispatchers']);
        // 对上的那条规则别的字段照取
        $this->assertSame('忘了选人', $root['matched_rule']);
        $this->assertSame(2, $root['limit_days']);
    }

    public function test_rule_table_is_read_inside_the_company_only(): void
    {
        // 企业 2 的规则表里有一条权重很高的：企业 1 的生成不能用到它
        $this->platform->addAssignRule(2, 'f0000000000000000000000e', ['rule_name' => '别人家的规则', 'assignees' => [$this->member(101)], 'priority' => 9999]);
        $this->platform->addAssignRule(1, 'f0000000000000000000000a', ['rule_name' => '日常隐患分派', 'assignees' => [$this->member(102)]]);
        $this->enabledRule(FakePlatform::reportToDispatch());
        $this->platform->addReport(1, self::S1, 2, [$this->row('配电箱门敞开', '一般')]);
        $this->platform->finishFlow(1, 4, 196, self::S1);
        $this->tick();

        $this->assertSame('日常隐患分派', $this->platform->creates[0]['root_values']['matched_rule']);
        foreach ($this->platform->listCalls as $call) {
            $this->assertSame(1, $call['company']);
        }
    }

    public function test_by_row_generation_matches_each_row_on_its_own(): void
    {
        // 上报的每一行生成一张整改单，整改人按这一行的级别去对
        $this->platform->addAssignRule(1, 'f0000000000000000000000a', ['rule_name' => '一般整改', 'owner' => $this->member(102), 'priority' => 0]);
        $this->platform->addAssignRule(1, 'f0000000000000000000000b', ['rule_name' => '重大整改', 'levels' => ['重大'], 'owner' => $this->member(103), 'priority' => 10]);
        $this->enabledRule([
            'name' => '按隐患拆成整改单',
            'source_system_id' => 4, 'source_column_id' => 196, 'target_system_id' => 4, 'target_column_id' => 190,
            'split_mode' => 'row', 'source_subform_id' => 'hazards',
            'config' => [
                'mappings' => [['target' => 'title', 'source' => ['kind' => 'row', 'field' => 'h_description']]],
                'lookups' => [[
                    'system_id' => 4, 'column_id' => 195,
                    'where' => [['field' => 'levels', 'source' => ['kind' => 'row', 'field' => 'h_risk_level'], 'blank' => 'any']],
                    'order' => ['field' => 'priority', 'dir' => 'desc'],
                    'takes' => [['target' => 'handler', 'field' => 'owner']],
                ]],
                'manual' => ['enabled' => false], 'auto' => ['enabled' => true, 'on' => 'approved'],
                'actor' => ['mode' => 'source_creator'], 'submit_mode' => 'submit', 'max_items' => 50,
            ],
        ]);
        $this->platform->addReport(1, self::S1, 2, [$this->row('配电箱门敞开', '一般'), $this->row('疏散通道堵死', '重大')]);
        $this->platform->finishFlow(1, 4, 196, self::S1);
        $this->tick();

        $this->assertCount(2, $this->platform->creates);
        $byTitle = [];
        foreach ($this->platform->creates as $c) {
            $byTitle[$c['root_values']['title']] = $c['root_values']['handler'];
        }
        $this->assertSame($this->member(102), $byTitle['配电箱门敞开']);
        $this->assertSame($this->member(103), $byTitle['疏散通道堵死']);
    }

    public function test_value_filled_on_the_source_wins_over_the_rule_table(): void
    {
        // 上一环节在这一行指定了责任人就用指定的；没指定才按规则表匹配
        $this->platform->addAssignRule(1, 'f0000000000000000000000a', ['rule_name' => '一般整改', 'owner' => $this->member(102), 'priority' => 0]);
        $input = [
            'name' => '按隐患拆成整改单（指定的优先）',
            'source_system_id' => 4, 'source_column_id' => 196, 'target_system_id' => 4, 'target_column_id' => 190,
            'split_mode' => 'row', 'source_subform_id' => 'hazards',
            'config' => [
                'mappings' => [['target' => 'title', 'source' => ['kind' => 'row', 'field' => 'h_description']]],
                'lookups' => [[
                    'system_id' => 4, 'column_id' => 195,
                    'where' => [['field' => 'levels', 'source' => ['kind' => 'row', 'field' => 'h_risk_level'], 'blank' => 'any']],
                    'order' => ['field' => 'priority', 'dir' => 'desc'],
                    'takes' => [['target' => 'handler', 'field' => 'owner', 'prefer' => ['kind' => 'row', 'field' => 'h_owner']]],
                ]],
                'manual' => ['enabled' => false], 'auto' => ['enabled' => true, 'on' => 'approved'],
                'actor' => ['mode' => 'source_creator'], 'submit_mode' => 'submit', 'max_items' => 50,
            ],
        ];
        $ruleId = $this->enabledRule($input);
        $this->assertSame(
            ['kind' => 'row', 'field' => 'h_owner'],
            $this->api('GET', "/rules/{$ruleId}")->assertOk()->json('rule.config.lookups.0.takes.0.prefer'),
        );

        $this->platform->addReport(1, self::S1, 2, [
            $this->row('配电箱门敞开', '一般') + ['h_owner' => $this->member(103)],
            $this->row('纸箱堆在箱前', '一般'),
        ]);
        $this->platform->finishFlow(1, 4, 196, self::S1);
        $this->tick();

        $this->assertCount(2, $this->platform->creates);
        $byTitle = [];
        foreach ($this->platform->creates as $c) {
            $byTitle[$c['root_values']['title']] = $c['root_values']['handler'];
        }
        $this->assertSame($this->member(103), $byTitle['配电箱门敞开']);
        $this->assertSame($this->member(102), $byTitle['纸箱堆在箱前']);

        // 优先取的字段不在这张子表里、或者不是一类字段：存不上
        $bad = $input;
        $bad['name'] = '优先取的字段不对';
        $bad['config']['lookups'][0]['takes'][0]['prefer'] = ['kind' => 'row', 'field' => 'h_description'];
        $this->api('POST', '/rules', $bad)->assertStatus(422);
        $bad['config']['lookups'][0]['takes'][0]['prefer'] = ['kind' => 'root', 'field' => 'h_owner'];
        $this->api('POST', '/rules', $bad)->assertStatus(422);
    }

    public function test_a_single_member_fits_into_a_multi_member_field(): void
    {
        // 分派人（成员多选）优先取上报单上的上报人（成员单选）：变成只有一个人的名单
        $this->seedAssignRules();
        $input = FakePlatform::reportToDispatch();
        $input['config']['lookups'][0]['takes'][0]['prefer'] = ['kind' => 'root', 'field' => 'reporter'];
        $this->enabledRule($input);
        $this->platform->addReport(1, self::S1, 2, [$this->row('配电箱门敞开', '一般')]);
        $this->platform->addReport(1, self::S2, 2, [$this->row('灭火器压力不足', '一般')], ['reporter' => null]);
        $this->platform->finishFlow(1, 4, 196, self::S1);
        $this->platform->finishFlow(1, 4, 196, self::S2);
        $this->tick();

        $byNo = [];
        foreach ($this->platform->creates as $c) {
            $byNo[$c['root_values']['source_no']] = $c['root_values'];
        }
        $this->assertSame([$this->member(101)], $byNo['SB0001']['dispatchers']);
        // 规则表别的项照取
        $this->assertSame('日常隐患分派', $byNo['SB0001']['matched_rule']);
        // 上报人空着的那张：照规则表
        $this->assertSame([$this->member(102)], $byNo['SB0002']['dispatchers']);
    }

    public function test_saving_checks_the_lookup_and_subform_settings(): void
    {
        $save = fn (array $input): TestResponse => $this->api('POST', '/rules', $input);
        $bad = function (callable $change) use ($save): string {
            $input = FakePlatform::reportToDispatch();
            $change($input);

            return implode('|', $save($input)->assertStatus(422)->assertJsonPath('code', 'DOCGEN_RULE_INVALID')->json('errors'));
        };

        // 规则表没发布（或者没有设计权限）
        $this->assertStringContainsString('没有发布', $bad(function (array &$i): void {
            $i['config']['lookups'][0]['column_id'] = 999;
        }));
        // 成员字段和文字比
        $this->assertStringContainsString('不是一类字段', $bad(function (array &$i): void {
            $i['config']['lookups'][0]['where'][1] = ['field' => 'assignees', 'source' => ['kind' => 'rows', 'subform' => 'hazards', 'field' => 'h_risk_level']];
        }));
        // 整条记录生成一张时，不能拿「这一行的列」来比
        $this->assertStringContainsString('该在的位置', $bad(function (array &$i): void {
            $i['config']['lookups'][0]['where'][1]['source'] = ['kind' => 'row', 'field' => 'h_risk_level'];
        }));
        // 同一个目标字段又配来源、又按规则表匹配
        $this->assertStringContainsString('不能再配来源', $bad(function (array &$i): void {
            $i['config']['mappings'][] = ['target' => 'matched_rule', 'source' => ['kind' => 'root', 'field' => 'location']];
        }));
        // 取的字段和目标字段不是一类
        $this->assertStringContainsString('同一类的字段', $bad(function (array &$i): void {
            $i['config']['lookups'][0]['takes'][0]['field'] = 'rule_name';
        }));
        // 兜底成员不是本企业的
        $this->assertStringContainsString('不是本企业的成员', $bad(function (array &$i): void {
            $i['config']['lookups'][0]['takes'][0]['fallback'] = ['members' => [555]];
        }));
        // 子表：必填列没配
        $this->assertStringContainsString('必填列还没有配来源', $bad(function (array &$i): void {
            unset($i['config']['subforms'][0]['columns'][0]);
        }));
        // 子表：流水号列不能由程序填
        $this->assertStringContainsString('不能由程序填写', $bad(function (array &$i): void {
            $i['config']['subforms'][0]['columns'][] = ['target' => 'i_no', 'source' => 'h_description'];
        }));
        // 子表：列的类型对不上
        $this->assertStringContainsString('类型对不上', $bad(function (array &$i): void {
            $i['config']['subforms'][0]['columns'][2] = ['target' => 'i_photos', 'source' => 'h_description'];
        }));
        // 去掉匹配以后，必填的「分派人」没有来源
        $this->assertStringContainsString('必填字段还没有配来源', $bad(function (array &$i): void {
            $i['config']['lookups'] = [];
        }));

        // 原样的能存，存下来的设置读得回来
        $rule = $save(FakePlatform::reportToDispatch())->assertCreated()->json('rule');
        $this->assertSame('items', $rule['config']['subforms'][0]['target']);
        $this->assertSame(['members' => [101]], $rule['config']['lookups'][0]['takes'][0]['fallback']);
        $this->assertSame('none', $rule['config']['lookups'][0]['where'][0]['blank']);
    }

    public function test_rule_table_changed_or_unreadable_does_not_guess(): void
    {
        $this->seedAssignRules();
        $ruleId = $this->enabledRule(FakePlatform::reportToDispatch());

        // 表单服务列记录的接口坏了：不生成、过一会儿再试（不是记成没成）
        $this->platform->listDown = true;
        $this->platform->addReport(1, self::S1, 2, [$this->row('配电箱门敞开', '一般')]);
        $this->platform->finishFlow(1, 4, 196, self::S1);
        $this->tick();
        $this->assertCount(0, $this->platform->creates);
        $this->assertNotSame('failed', $this->triggers($ruleId)[0]['status']);

        $this->assertSame('pending', $this->triggers($ruleId)[0]['status']);

        // 规则表大到按条件找也不行：不硬读，也不猜
        $this->platform->listDown = false;
        config(['docgen.lookup_max_records' => 2, 'docgen.lookup_scan_max' => 2]);
        $this->travel(40)->seconds();
        $this->tick();
        $this->assertCount(0, $this->platform->creates);
        $this->assertStringContainsString('超过 2 条', $this->triggers($ruleId)[0]['reason']);
    }

    public function test_rule_table_republished_without_a_used_field_stops_generation(): void
    {
        $this->seedAssignRules();
        $ruleId = $this->enabledRule(FakePlatform::reportToDispatch());
        // 规则表重新发布，去掉了「匹配优先级权重」
        $fields = array_values(array_filter(FakePlatform::assignRuleFields(), static fn (array $f): bool => $f['id'] !== 'priority'));
        $this->platform->definitions[1][240] = ['column_id' => 195, 'fields' => $fields];
        $this->platform->published[1][195] = 240;

        $this->platform->addReport(1, self::S1, 2, [$this->row('配电箱门敞开', '一般')]);
        $this->platform->finishFlow(1, 4, 196, self::S1);
        $this->tick();

        $this->assertCount(0, $this->platform->creates);
        $failed = $this->triggers($ruleId)[0];
        $this->assertSame('failed', $failed['status']);
        $this->assertStringContainsString('重新保存', $failed['reason']);
    }

    public function test_manual_preview_shows_which_rule_matched(): void
    {
        $this->seedAssignRules();
        $input = FakePlatform::reportToDispatch();
        $input['config']['manual'] = ['enabled' => true];
        $input['config']['auto'] = ['enabled' => false, 'on' => 'approved'];
        $ruleId = $this->enabledRule($input);
        $this->platform->addReport(1, self::S1, 1, [$this->row('疏散通道堵死', '重大')]);

        $preview = $this->api('POST', '/preview', ['rule_id' => $ruleId, 'record_ids' => [self::S1]])->assertOk()->json();
        $this->assertSame('new', $preview['items'][0]['status']);
        $this->assertContains(['label' => '分派人员设置', 'text' => '重大隐患分派'], $preview['items'][0]['summary']);
        // 要写进目标单据的值不给浏览器
        $this->assertArrayNotHasKey('values', $preview['items'][0]);
        $this->assertArrayNotHasKey('subform_values', $preview['items'][0]);
    }

    // ---------- 规则表太大（超过 lookup_max_records）：不整张读，按条件到表单服务里找 ----------

    /** 表里 $rules 条规则，一次最多带 2 条；来一张「一般」隐患的上报，跑一趟。返回规则编号 */
    private function reportAgainstBigTable(array $rules): int
    {
        config(['docgen.lookup_max_records' => 2]);
        foreach (array_values($rules) as $i => $rule) {
            $this->platform->addAssignRule(1, 'f'.str_pad((string) $i, 23, '0', STR_PAD_LEFT), $rule + ['rule_name' => '规则'.$i, 'assignees' => [$this->member(103)]]);
        }
        $ruleId = $this->enabledRule(FakePlatform::reportToDispatch());
        $this->platform->addReport(1, self::S1, 2, [$this->row('配电箱门敞开', '一般')]);
        $this->platform->finishFlow(1, 4, 196, self::S1);
        $this->tick();

        return $ruleId;
    }

    public function test_big_table_nothing_matches_uses_the_fallback(): void
    {
        $this->reportAgainstBigTable([['levels' => ['重大']], ['levels' => ['较大']], ['enabled' => '停用'], ['depts' => [['id' => '7', 'name' => '仓储部']]]]);

        $this->assertCount(1, $this->platform->lookupCalls);
        $this->assertCount(1, $this->platform->creates);
        $root = $this->platform->creates[0]['root_values'];
        // 一条都对不上：处理人用规则里设的兜底，别的项空着
        $this->assertSame([$this->member(101)], $root['dispatchers']);
        $this->assertArrayNotHasKey('matched_rule', $root);
        $this->assertArrayNotHasKey('limit_days', $root);
    }

    public function test_big_table_one_match_is_used(): void
    {
        $this->reportAgainstBigTable([['levels' => ['重大'], 'priority' => 9], ['levels' => ['较大'], 'priority' => 8], ['rule_name' => '一般隐患分派', 'levels' => ['一般'], 'assignees' => [$this->member(102)], 'limit_days' => 5], ['enabled' => '停用', 'priority' => 99]]);

        $this->assertCount(1, $this->platform->creates);
        $root = $this->platform->creates[0]['root_values'];
        $this->assertSame(['一般隐患分派', [$this->member(102)], 5], [$root['matched_rule'], $root['dispatchers'], $root['limit_days']]);
        // 问的是本企业、这张规则表、这张单据的值
        $call = $this->platform->lookupCalls[0];
        $this->assertSame([1, 4, 2], [$call['company_id'], $call['system_id'], $call['max']]);
        $this->assertSame([['启用'], ['一般'], ['5']], array_column($call['queries'][0], 'given'));
    }

    public function test_big_table_two_matches_use_the_heavier_one(): void
    {
        $this->reportAgainstBigTable([['rule_name' => '重的', 'levels' => ['一般'], 'priority' => 50], ['rule_name' => '轻的', 'priority' => 10], ['levels' => ['重大'], 'priority' => 99]]);

        $this->assertCount(1, $this->platform->creates);
        $this->assertSame('重的', $this->platform->creates[0]['root_values']['matched_rule']);
    }

    public function test_big_table_too_many_matches_generates_nothing_and_says_why(): void
    {
        $ruleId = $this->reportAgainstBigTable([[], ['levels' => ['一般']], ['priority' => 5], ['levels' => ['重大']]]);

        $this->assertCount(0, $this->platform->creates);
        $t = $this->triggers($ruleId)[0];
        $this->assertSame('failed', $t['status']);
        $this->assertStringContainsString('符合这些条件的记录超过 2 条', $t['reason']);
    }

    public function test_big_table_lookup_error_waits_and_then_generates(): void
    {
        $this->platform->lookupStatus = 503;
        $ruleId = $this->reportAgainstBigTable([['rule_name' => '一般隐患分派', 'levels' => ['一般']], ['levels' => ['重大']], ['levels' => ['较大']]]);
        $this->assertCount(0, $this->platform->creates);
        $this->assertSame('pending', $this->triggers($ruleId)[0]['status']);
        $this->assertStringContainsString('暂时连不上平台服务', $this->triggers($ruleId)[0]['reason']);

        // 接口好了：自己再试，只生成一张
        $this->platform->lookupStatus = null;
        $this->travel(40)->seconds();
        $this->tick();
        $this->tick();
        $this->assertCount(1, $this->platform->creates);
        $this->assertSame('一般隐患分派', $this->platform->creates[0]['root_values']['matched_rule']);
    }

    public function test_big_table_lookup_refused_generates_nothing(): void
    {
        $this->platform->lookupStatus = 403;
        $ruleId = $this->reportAgainstBigTable([['levels' => ['一般']], ['levels' => ['重大']], ['levels' => ['较大']]]);

        // 没权限再试也没用：停下、说清不能匹配，不拿兜底的人顶上
        $this->assertCount(0, $this->platform->creates);
        $t = $this->triggers($ruleId)[0];
        $this->assertSame('failed', $t['status']);
        $this->assertStringContainsString('不能用来匹配', $t['reason']);
    }
}
