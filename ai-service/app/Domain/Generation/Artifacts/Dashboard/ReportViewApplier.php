<?php

namespace App\Domain\Generation\Artifacts\Dashboard;

use App\Domain\Generation\Artifacts\ReportSpec;
use App\Domain\Generation\Blueprint\Blueprint;

/**
 * jdy2-g6：报表的「看板上只看前 N 名 / 从高到低排」（data_flows[].params.view）真正落到看板组件上。
 *
 * 数据工厂没有排序、取前 N 的节点，报表本身保留全部；以前 view 只存着、只写进回复，看板上并没有生效。
 * 这里按报表的第一个分组项找看板上同一张表单、同一个分组字段的柱状 / 饼图 / 排行组件，写上 limit、sort，
 * 度量能对上表单字段的（计数、某个数字项的合计 / 平均 / 最大 / 最小）也换成报表的那个度量；
 * 一张对得上的都没有，就在第一块看板末尾补一个排行组件。
 * 建系统展开产物（PageBuilder）和对话里改报表（ReportOps set_report）都走这里。
 */
final class ReportViewApplier
{
    private const CHART_KINDS = ['bar', 'pie', 'ranking'];

    private const FUNCS = ['count', 'sum', 'avg', 'max', 'min'];

    /**
     * @param  list<array<string, mixed>>  $dashboards
     * @param  array<string, mixed>  $flow  蓝图 data_flows 里的一项（已展开 data.nodes）
     * @return array{dashboards: list<array<string, mixed>>, applied: list<string>, added: bool} applied：落上去的组件标题
     */
    public static function apply(Blueprint $blueprint, array $dashboards, array $flow): array
    {
        $view = ReportSpec::viewOf($flow);
        $none = ['dashboards' => $dashboards, 'applied' => [], 'added' => false];

        if (! isset($view['limit']) && ! isset($view['sort'])) {
            return $none;
        }

        $columnKey = (string) ($flow['__columnKey'] ?? $flow['source']['form_key'] ?? '');
        $fields = WidgetSpec::fieldsOf($blueprint, $columnKey);
        [$groupFields, $metrics] = self::aggregateOf($flow);
        $dimension = self::resolveField($fields, $groupFields[0] ?? null);

        if ($columnKey === '' || $dimension === null || $dashboards === []) {
            return $none;
        }

        $metric = self::metricFor($fields, $metrics, (string) ($view['by'] ?? ''), $dimension);
        $applied = [];

        foreach ($dashboards as $b => $board) {
            foreach (is_array($board['widgets'] ?? null) ? $board['widgets'] : [] as $w => $widget) {
                if (! is_array($widget)
                    || ! in_array($widget['kind'] ?? '', self::CHART_KINDS, true)
                    || (string) ($widget['column_key'] ?? '') !== $columnKey
                    || (string) ($widget['dimension']['code'] ?? '') !== $dimension['code']) {
                    continue;
                }

                $dashboards[$b]['widgets'][$w] = self::decorate($widget, $view, $metric);
                $applied[] = (string) ($widget['title'] ?? '');
            }
        }

        if ($applied !== []) {
            return ['dashboards' => $dashboards, 'applied' => $applied, 'added' => false];
        }

        // 看板上没有这个分组的图：在第一块看板末尾补一张排行
        $title = (string) mb_substr((string) ($flow['name'] ?? $flow['params']['title'] ?? ''), 0, 20);
        $title = $title !== '' ? $title : (string) mb_substr((string) ($flow['form_name'] ?? '').'按'.$dimension['label'].'排行', 0, 20);
        $widgets = is_array($dashboards[0]['widgets'] ?? null) ? array_values($dashboards[0]['widgets']) : [];
        $bottom = 0;
        $ids = [];

        foreach ($widgets as $widget) {
            $pos = is_array($widget['position'] ?? null) ? $widget['position'] : [];
            $bottom = max($bottom, (int) ($pos['y'] ?? 0) + (int) ($pos['h'] ?? 0));
            $ids[(string) ($widget['id'] ?? '')] = true;
        }

        $n = count($widgets) + 1;
        while (isset($ids['w'.$n])) {
            $n++;
        }

        $widgets[] = self::decorate([
            'id' => 'w'.$n,
            'kind' => 'ranking',
            'title' => $title,
            'column_key' => $columnKey,
            'dimension' => $dimension,
            'metric' => $metric ?? ['code' => $dimension['code'], 'label' => $dimension['label'], 'aggregation' => 'count', 'alias' => '条数'],
            'position' => ['x' => 0, 'y' => $bottom, 'w' => 60, 'h' => 32],
        ], $view + ['limit' => 10], $metric);
        $dashboards[0]['widgets'] = $widgets;

        return ['dashboards' => $dashboards, 'applied' => [$title], 'added' => true];
    }

    /**
     * 回复里的一句话：照实说落到了哪张图上。
     *
     * @param  array{applied: list<string>, added: bool}  $result
     */
    public static function describe(string $title, array $view, array $result): string
    {
        $order = ($view['sort'] ?? 'desc') === 'asc' ? '从低到高' : '从高到低';
        $top = isset($view['limit']) ? '，只显示前 '.(int) $view['limit'].' 名' : '';

        if ($result['applied'] === []) {
            return '「'.$title.'」的排序'.($top !== '' ? '和前 N 名' : '').'没能落到看板上（看板上没有按它的分组项画的图），报表本身照常列全部。';
        }

        $where = $result['added']
            ? '看板上新加了一张「'.$result['applied'][0].'」排行'
            : '看板上的「'.implode('」「', array_slice(array_unique($result['applied']), 0, 3)).'」';

        return '「'.$title.'」：'.$where.$order.'排'.$top.'（报表本身保留全部，数据工厂没有取前 N 名的节点）。';
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private static function aggregateOf(array $flow): array
    {
        foreach (is_array($flow['data']['nodes'] ?? null) ? $flow['data']['nodes'] : [] as $node) {
            if (($node['type'] ?? '') === 'aggregate' && is_array($node['config'] ?? null)) {
                return [
                    array_values(array_filter((array) ($node['config']['groupFields'] ?? []), 'is_array')),
                    array_values(array_filter((array) ($node['config']['metrics'] ?? []), 'is_array')),
                ];
            }
        }

        return [[], []];
    }

    /**
     * 输出列名（业务名）认回表单字段。
     *
     * @param  list<array{code: string, label: string, type: string}>  $fields
     * @return array{code: string, label: string}|null
     */
    private static function resolveField(array $fields, ?array $ref): ?array
    {
        if ($ref === null) {
            return null;
        }

        $names = array_filter([(string) ($ref['fieldName'] ?? ''), (string) ($ref['fieldCode'] ?? '')], static fn (string $s): bool => $s !== '');

        foreach ($names as $name) {
            foreach ($fields as $field) {
                if ($field['label'] === $name || $field['code'] === $name) {
                    return ['code' => $field['code'], 'label' => $field['label']];
                }
            }
        }

        return null;
    }

    /**
     * 排序依据的度量换成看板组件的指标；对不上表单字段（公式算出来的标记、比率）时返回 null，组件按条数排。
     *
     * @param  list<array<string, mixed>>  $metrics
     * @return array<string, string>|null
     */
    private static function metricFor(array $fields, array $metrics, string $by, array $dimension): ?array
    {
        $pick = null;

        foreach ($metrics as $m) {
            if ($by !== '' && (string) ($m['aliasName'] ?? '') === $by) {
                $pick = $m;
                break;
            }
        }

        $pick ??= $metrics[0] ?? null;

        if ($pick === null) {
            return null;
        }

        $func = strtolower((string) ($pick['aggregateFunc'] ?? ''));
        $alias = (string) ($pick['aliasName'] ?? '');

        if (! in_array($func, self::FUNCS, true)) {
            return null;
        }

        if ($func === 'count') {
            return ['code' => $dimension['code'], 'label' => $dimension['label'], 'aggregation' => 'count', 'alias' => $alias !== '' ? $alias : '条数'];
        }

        $field = self::resolveField($fields, $pick);

        if ($field === null) {
            return null;
        }

        foreach ($fields as $candidate) {
            if ($candidate['code'] === $field['code'] && ! WidgetSpec::isNumber($candidate['type'])) {
                return null;
            }
        }

        return $field + ['aggregation' => $func, 'alias' => $alias !== '' ? $alias : $field['label']];
    }

    private static function decorate(array $widget, array $view, ?array $metric): array
    {
        if ($metric !== null) {
            $widget['metric'] = $metric;
        }

        if (isset($view['limit']) && (int) $view['limit'] > 0) {
            $widget['limit'] = min(50, (int) $view['limit']);
        }

        $widget['sort'] = ($view['sort'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        return $widget;
    }
}
