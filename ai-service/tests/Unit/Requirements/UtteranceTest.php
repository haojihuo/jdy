<?php

namespace Tests\Unit\Requirements;

use App\Domain\Requirements\RequirementParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 用户真实会怎么说 → 抽出来的硬要求（契约 30 · 第 3 节第 6 条：≥30 条）。
 *
 * 每条给出「原话 → 期望的要求」。期望里没写的键不核对；空数组表示不能抽出任何要求（误报比漏报更伤人）。
 */
class UtteranceTest extends TestCase
{
    private const FORMS = ['员工档案', '设备台账', '采购申请', '供应商档案'];

    private const KNOWN = ['部门名称', '岗位', '设备类型', '状态', '入职日期', '负责人', '客户等级', '所属部门'];

    private const FILES = ['部门.xlsx', '设备台账2026.xlsx'];

    /** @return array<string, array{0: string, 1: list<array<string, mixed>>}> */
    public static function utterances(): array
    {
        $file = static fn (?string $column = null, ?string $name = null): array => ['source' => ['column' => $column, 'file' => $name]];
        $cases = [
            // 下拉 + 附件
            ['部门做个下拉，选项用附件里的', [['field' => '部门', 'control' => 'select'] + $file()]],
            ['做个下拉，选项用附件里的部门名称', [['field' => '部门名称', 'control' => 'select'] + $file('部门名称')]],
            ['所属部门做成下拉选项，把附件里部门名称这一列的数据读取后放进去', [['field' => '所属部门', 'control' => 'select'] + $file('部门名称')]],
            ['员工档案里的岗位要用下拉框，选项从附件『部门.xlsx』的『岗位』列取', [['form' => '员工档案', 'field' => '岗位', 'control' => 'select'] + $file('岗位', '部门')]],
            ['帮我做一个员工管理系统，部门用下拉选择，下拉的内容就用我上传的 excel 里的数据', [['field' => '部门', 'control' => 'select'] + $file()]],
            ['所在城市做成下拉列表，城市数据在附件里', [['field' => '所在城市', 'control' => 'select'] + $file('城市')]],
            ['仓库用下拉，数据从附件 Sheet「仓库信息」表的「仓库名」取', [['field' => '仓库', 'control' => 'select'] + $file('仓库名')]],
            ['选项从附件来，放到部门的下拉里', [['field' => '部门', 'control' => 'select'] + $file()]],
            ['设备台账加一个设备类型下拉，用附件里的设备类型', [['form' => '设备台账', 'field' => '设备类型', 'control' => 'select'] + $file('设备类型')]],
            ['物料名称选项太多，从附件的物料清单里取', [['field' => '物料名称', 'control' => null] + $file()]],
            // 单选 / 多选 / 直接列选项
            ['把状态改成单选', [['field' => '状态', 'control' => 'radio']]],
            ['客户等级用单选：A级、B级、C级', [['field' => '客户等级', 'control' => 'radio', 'options' => ['A级', 'B级', 'C级']]]],
            ['状态下拉，选项有在用、停用、报废', [['field' => '状态', 'control' => 'select', 'options' => ['在用', '停用', '报废']]]],
            ['状态分为在职、离职、试用期，用下拉框选', [['field' => '状态', 'control' => 'select', 'options' => ['在职', '离职', '试用期']]]],
            ['把客户来源做成下拉，有线上、线下、转介绍三种', [['field' => '客户来源', 'control' => 'select', 'options' => ['线上', '线下', '转介绍']]]],
            ['性别单选男/女', [['field' => '性别', 'control' => 'radio', 'options' => ['男', '女']]]],
            ['请假类型：下拉（事假、病假、年假）', [['field' => '请假类型', 'control' => 'select', 'options' => ['事假', '病假', '年假']]]],
            ['加一个下拉框「结算方式」，选项：月结、现结、预付', [['field' => '结算方式', 'control' => 'select', 'options' => ['月结', '现结', '预付']]]],
            ['设备类型是下拉多选', [['field' => '设备类型', 'control' => 'multi_select']]],
            ['兴趣爱好做成下拉，可以多选', [['field' => '兴趣爱好', 'control' => 'multi_select']]],
            ['部门、岗位、班组都用下拉', [['field' => '部门', 'control' => 'select'], ['field' => '岗位', 'control' => 'select'], ['field' => '班组', 'control' => 'select']]],
            ['紧急程度做成 5 个选项的单选', [['field' => '紧急程度', 'control' => 'radio', 'count' => 5]]],
            ['状态下拉里再加上维修中、待报废', [['field' => '状态', 'control' => 'select', 'options' => ['维修中', '待报废'], 'append' => true]]],
            // 日期 / 金额 / 数字
            ['入职日期改成日期控件', [['field' => '入职日期', 'control' => 'date']]],
            ['到货时间精确到分钟', [['field' => '到货时间', 'control' => 'datetime']]],
            ['费用改成金额', [['field' => '费用', 'control' => 'money']]],
            ['折扣率用百分比', [['field' => '折扣率', 'control' => 'percent']]],
            ['数量只能填数字', [['field' => '数量', 'control' => 'number']]],
            // 附件 / 图片 / 人员 / 部门
            ['合同扫描件改成附件上传', [['field' => '合同扫描件', 'control' => 'attachment', 'source' => null]]],
            ['现场照片要能拍照上传', [['field' => '现场照片', 'control' => 'image']]],
            ['负责人要从通讯录里选', [['field' => '负责人', 'control' => 'member']]],
            ['申请人改成人员', [['field' => '申请人', 'control' => 'member']]],
            ['参会人员多选', [['field' => '参会人员', 'control' => 'member_multi']]],
            ['所属部门改成部门选择，不要文本框', [['field' => '所属部门', 'control' => 'department']]],
            // 关联表
            ['供应商从供应商档案里选', [['form' => null, 'field' => '供应商', 'control' => 'relation', 'target' => '供应商档案']]],
            ['采购申请的供应商关联供应商档案', [['form' => '采购申请', 'field' => '供应商', 'control' => 'relation', 'target' => '供应商档案']]],
            // 必填 / 默认值
            ['姓名、工号和部门都是必填', [['field' => '姓名', 'required' => true], ['field' => '工号', 'required' => true], ['field' => '部门', 'required' => true]]],
            ['备注不用必填', [['field' => '备注', 'required' => false]]],
            ['状态默认在用', [['field' => '状态', 'default' => '在用']]],
            ['申请日期默认今天', [['field' => '申请日期', 'default' => '@now']]],
            ['申请人默认当前登录人', [['field' => '申请人', 'default' => '@me']]],
            ['申请部门默认本部门', [['field' => '申请部门', 'default' => '@dept']]],
            ['增加一个紧急程度的单选，分为高、中、低，默认中，必填', [['field' => '紧急程度', 'control' => 'radio', 'options' => ['高', '中', '低'], 'default' => '中', 'required' => true]]],
            ['我要做客户管理，客户等级要下拉，必填，默认普通', [['field' => '客户等级', 'control' => 'select', 'required' => true, 'default' => '普通']]],
            // 清单式写法、说反话、前后改口
            ['字段：姓名（文本，必填）、部门（下拉，选项用附件）、入职日期（日期）、合同（附件）、主管（人员）', [
                ['field' => '姓名', 'control' => 'text', 'required' => true], ['field' => '部门', 'control' => 'select'] + $file(),
                ['field' => '入职日期', 'control' => 'date'], ['field' => '合同', 'control' => 'attachment'], ['field' => '主管', 'control' => 'member'],
            ]],
            ['不要做成文本框，部门要下拉', [['field' => '部门', 'control' => 'select']]],
            ['部门用单选。不对，部门还是用下拉', [['field' => '部门', 'control' => 'select']]],
            // 不该抽出要求的
            ['做一个设备巡检系统，要能上传附件，领导审批', []],
            ['把状态下拉删掉', []],
            ['下拉是什么意思？', []],
            ['加个日期', []],
            ['谢谢，挺好的', []],
        ];

        return array_combine(array_column($cases, 0), $cases);
    }

    #[DataProvider('utterances')]
    public function test_utterance(string $text, array $expected): void
    {
        $items = (new RequirementParser(self::FORMS, self::KNOWN, self::FILES))->parse($text)['items'];
        $seen = json_encode($items, JSON_UNESCAPED_UNICODE);

        $this->assertCount(count($expected), $items, $seen);

        foreach ($expected as $i => $want) {
            foreach ($want as $key => $value) {
                if ($key === 'source' && $value !== null) {
                    $this->assertNotNull($items[$i]['source'], $seen);
                    $value['file'] === null || $this->assertSame($value['file'], $items[$i]['source']['file'], $seen);
                    $this->assertSame($value['column'], $items[$i]['source']['column'], $seen);

                    continue;
                }
                $this->assertSame($value, $items[$i][$key], $key.' '.$seen);
            }
        }
    }

    public function test_the_sentence_that_started_all_this_is_remembered_even_without_a_field_name(): void
    {
        $r = (new RequirementParser)->parse('我明明要做一个下拉选项，并且要求 AI 把我附件的一些数据读取后放到下拉选项里，结果 AI 做了个文本输入');

        $this->assertSame([], $r['items']);
        $this->assertCount(1, $r['unbound']);
        $this->assertSame('select', $r['unbound'][0]['control']);
        $this->assertNotNull($r['unbound'][0]['source']);
    }

    public function test_pronouns_point_at_the_selected_field(): void
    {
        $item = (new RequirementParser)->parse('这个改成下拉', ['客户来源'])['items'][0];
        $this->assertSame(['客户来源', 'select'], [$item['field'], $item['control']]);

        $this->assertSame([], (new RequirementParser)->parse('这个改成下拉')['items']);
    }

    public function test_building_from_a_table_is_recognised(): void
    {
        foreach (['参考表格建表', '参考附件里的表格建一张设备台账', '按照我上传的 excel 生成系统'] as $text) {
            $this->assertTrue((new RequirementParser)->parse($text)['by_table'], $text);
        }
        $this->assertFalse((new RequirementParser)->parse('做一张设备台账')['by_table']);
    }

    public function test_hostile_input_does_not_break_the_parser(): void
    {
        foreach (["\xff\xfe下拉", str_repeat('部门下拉，', 2000), str_repeat('(', 5000), str_repeat('「', 3000).'下拉', '部门'.str_repeat('的', 4000).'下拉'] as $text) {
            $started = microtime(true);
            $this->assertIsArray((new RequirementParser(self::FORMS, self::KNOWN, self::FILES))->parse($text)['items']);
            $this->assertLessThan(5, microtime(true) - $started);
        }
    }
}
