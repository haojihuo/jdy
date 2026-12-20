<?php

namespace App\Domain\Generation\Artifacts;

/**
 * 「按某一项排名」的通用报表版式（狠测 P2：B3「每个小区的排名，哪个小区报修最多 修得最慢」、R3「每个店的排名」）。
 *
 * 行业版式（知识包）只覆盖蓝本里定好的那几张表，客户临时说「按门店 / 按小区 / 按师傅排个名」时，
 * 菜单里没有合适的，模型就自己编一个 flowCode（repair_rank_by_community），被驳回三轮。
 * 这两条版式不绑定任何行业，分组那一项和数值那一项都由 params.slotFieldKeys 指到这套系统真实的字段：
 *  - rank_count：按某一项分组数条数（哪个小区报修最多）；
 *  - rank_amount：再加一个数值项的合计与平均（哪个小区修得最慢 = 维修时长平均，哪家店花钱最多 = 金额合计）。
 *
 * 同一套系统可以有好几张排名报表：补丁器给 code 加后缀（rank_count__3f9a1c），按「表单 + 分组项 + 数值项」区分，
 * get() 认带后缀的 code，所以产物阶段重新展开时照样找得到。
 *
 * 只在 get() 里出现、不进 DataFlowCatalog::menu()：建系统阶段照旧只用行业版式和通用模式的推导，
 * 对话修改的提示词单独列这一段（ModifyPrompt）。
 */
final class RankingDataFlows
{
    public const COUNT = 'rank_count';

    public const AMOUNT = 'rank_amount';

    /** 不能拿来分组的字段类型 */
    public const NOT_GROUPABLE = ['subform', 'image_upload', 'attachment', 'file_upload', 'signature', 'divider', 'rich_text', 'textarea', 'description'];

    public static function isRanking(string $code): bool
    {
        return self::base($code) !== null;
    }

    /** rank_count__3f9a1c → rank_count；不是排名版式返回 null */
    public static function base(string $code): ?string
    {
        return preg_match('/^(rank_count|rank_amount)(__[a-z0-9]{1,16})?$/', $code, $m) === 1 ? $m[1] : null;
    }

    public static function get(string $code): ?array
    {
        $base = self::base($code);

        if ($base === null) {
            return null;
        }

        $definition = self::definitions()[$base];
        $definition['code'] = $code;

        return $definition;
    }

    /** @return array<string, array<string, mixed>> */
    public static function definitions(): array
    {
        return [
            self::COUNT => [
                'code' => self::COUNT,
                'name' => '按某一项排名（数条数）',
                'kind' => 'report',
                'priority' => 600,
                'schedule' => 'daily_1',
                'description' => '按表单里的某一项（门店、小区、师傅、类型……）分组数单子条数，看谁最多。',
                'source' => ['form_key' => '', 'form_name' => '', 'slots' => [
                    'category' => ['label' => '排名依据', 'type' => 'string'],
                ]],
                'steps' => [
                    ['type' => 'clean', 'name' => '列设置', 'keep' => [['slot' => 'category', 'as' => '{{label:category}}']], 'formulas' => []],
                    ['type' => 'aggregate', 'name' => '分组', 'group' => [['column' => '{{label:category}}', 'type' => 'string']],
                        'metrics' => [['func' => 'count', 'column' => '{{label:category}}', 'type' => 'string', 'as' => '单数']]],
                ],
                'output' => ['name' => '输出'],
            ],
            self::AMOUNT => [
                'code' => self::AMOUNT,
                'name' => '按某一项排名（数条数 + 数值合计 / 平均）',
                'kind' => 'report',
                'priority' => 600,
                'schedule' => 'daily_1',
                'description' => '按某一项分组，数条数，并对一个数值项（金额、时长、数量）求合计和平均，看谁最多、最贵、最慢。',
                'source' => ['form_key' => '', 'form_name' => '', 'slots' => [
                    'category' => ['label' => '排名依据', 'type' => 'string'],
                    'amount' => ['label' => '数值', 'type' => 'number'],
                ]],
                'steps' => [
                    ['type' => 'clean', 'name' => '列设置', 'keep' => [
                        ['slot' => 'category', 'as' => '{{label:category}}'],
                        ['slot' => 'amount', 'as' => '{{label:amount}}', 'type' => 'number'],
                    ], 'formulas' => []],
                    ['type' => 'aggregate', 'name' => '分组', 'group' => [['column' => '{{label:category}}', 'type' => 'string']],
                        'metrics' => [
                            ['func' => 'count', 'column' => '{{label:category}}', 'type' => 'string', 'as' => '单数'],
                            ['func' => 'sum', 'column' => '{{label:amount}}', 'type' => 'number', 'as' => '{{label:amount}}合计'],
                            ['func' => 'avg', 'column' => '{{label:amount}}', 'type' => 'number', 'as' => '{{label:amount}}平均'],
                        ]],
                ],
                'output' => ['name' => '输出'],
            ],
        ];
    }

    /** 写进对话修改提示词的那一段 */
    public static function menu(): string
    {
        return implode("\n", [
            '- rank_count：按某一项排名（数条数）｜任何表单都能用｜formKey 给数据源表单｜params.slotFieldKeys.category 给分组那一项的字段 code（门店名称、小区、维修师傅、问题类型……）',
            '- rank_amount：按某一项排名并对一个数值求合计 / 平均｜同上，另给 params.slotFieldKeys.amount = 数值项的字段 code（金额、维修时长、数量）',
        ]);
    }
}
