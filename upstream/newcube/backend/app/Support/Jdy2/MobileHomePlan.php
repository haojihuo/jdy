<?php

namespace App\Support\Jdy2;

/**
 * jdy2 overlay 新增文件：手机端产品首页怎么排（契约 product/79 第 3 节）。只算不查，给什么算什么。
 *
 * 规则对所有产品都一样，不认任何具体产品的表名、系统名。
 */
final class MobileHomePlan
{
    public const MAX_ACTIONS = 4;

    /** 当资料用的表排到最后（人员设置、物料档案这类），免得占了首页最显眼的位置 */
    private const REFERENCE = '/(设置|配置|档案|字典|基础|资料|类型|分类|模板|参数)/u';

    /** 名字本身就是要做的事，直接当按钮名 */
    private const ACTION = '/(上报|申报|填报|申请|报销|登记|录入|报修|报名|预约|签到|打卡|请假|加班|出差|外出|反馈|投诉|建议|领用|归还|借用|盘点|巡检|点检|交接|验收|入库|出库|下单|提交|跟进|回访|拜访|评价|发起|新增|填写|自查)$/u';

    /** 名字以做事的词开头，也直接用（「提交日报」「上报隐患」） */
    private const ACTION_HEAD = '/^(上报|申报|填报|申请|登记|录入|预约|提交|发起|新增|填写)/u';

    /** 后台只给大类，手机端按大类画图标 */
    private const ICONS = [
        'camera' => '/(随手拍|拍照|隐患|上报|巡查|巡检|点检|检查|自查|安全)/u',
        'wallet' => '/(报销|费用|付款|收款|借款|发票|退款|报价|合同|结算|工资)/u',
        'calendar' => '/(请假|加班|出差|外出|预约|排班|会议|计划|日报|周报|月报)/u',
        'users' => '/(客户|跟进|拜访|回访|会员|人员|员工|家访|访客)/u',
        'box' => '/(采购|入库|出库|领用|盘点|物料|库存|订单|下单|发货|收货|配送)/u',
        'wrench' => '/(维修|报修|保养|设备|施工|整改)/u',
        'message' => '/(反馈|投诉|建议|客诉|评价|问卷)/u',
    ];

    /**
     * @param  list<array<string, mixed>>  $columns  company-service 给的栏目（按菜单顺序）
     * @param  array<int, int>  $usage  栏目 => 本人 90 天填了几次
     * @param  list<array<string, mixed>>  $targets  单据生成服务给的「由规则生成的栏目」
     * @param  list<int>  $feeds  能带出后续单子的栏目
     * @return array{actions: list<array<string, mixed>>, columns: list<array<string, mixed>>}
     */
    public static function build(array $columns, array $usage, array $targets, array $feeds): array
    {
        $made = [];
        foreach ($targets as $t) {
            $made[(int) ($t['column_id'] ?? 0)] = $t;
        }
        $feeds = array_flip($feeds);

        $out = [];
        $candidates = [];
        foreach ($columns as $i => $c) {
            $id = (int) $c['id'];
            $type = (string) $c['node_type'];
            $form = in_array($type, ['form', 'flow_form'], true);
            $canCreate = ! empty($c['can_create']);
            $kind = match (true) {
                ! $form && ! in_array($type, ['dashboard', 'aggregate'], true) => 'pc',
                $form && ! empty($c['locked']) => 'auto',
                $canCreate => 'fill',
                default => 'view',
            };
            $out[] = [
                'id' => $id, 'name' => (string) $c['name'], 'group' => (string) ($c['group'] ?? ''), 'node_type' => $type, 'kind' => $kind,
                'published' => ! empty($c['published']),
                'sources' => array_values($made[$id]['sources'] ?? []),
                'source_hidden' => ! empty($made[$id]['source_hidden']),
                'made_by_rule' => isset($made[$id]),
            ];
            if ($kind !== 'fill') {
                continue;
            }
            $candidates[] = [
                'id' => $id, 'name' => trim((string) $c['name']),
                'rank' => [
                    // 用得多的表就算叫「设置」也不往后压：他确实常填
                    ($usage[$id] ?? 0) === 0 && preg_match(self::REFERENCE, $c['name'].' '.($c['group'] ?? '')) === 1 ? 1 : 0,
                    -($usage[$id] ?? 0),
                    isset($feeds[$id]) && ! isset($made[$id]) ? 0 : 1,
                    isset($made[$id]) ? 1 : 0, // 也会被程序生成的，让位给起点
                    $type === 'flow_form' ? 0 : 1,
                    $i,
                ],
            ];
        }
        usort($candidates, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);

        return [
            'actions' => array_map(static fn (array $c): array => [
                'column_id' => $c['id'],
                'title' => self::title($c['name']),
                'icon' => self::icon($c['name']),
                'used' => ($usage[$c['id']] ?? 0) > 0,
            ], array_slice($candidates, 0, self::MAX_ACTIONS)),
            'columns' => $out,
        ];
    }

    public static function title(string $name): string
    {
        return $name === '' || preg_match(self::ACTION, $name) === 1 || preg_match(self::ACTION_HEAD, $name) === 1 ? $name : '填写'.$name;
    }

    public static function icon(string $name): string
    {
        foreach (self::ICONS as $icon => $words) {
            if (preg_match($words, $name) === 1) {
                return $icon;
            }
        }

        return 'form';
    }
}
