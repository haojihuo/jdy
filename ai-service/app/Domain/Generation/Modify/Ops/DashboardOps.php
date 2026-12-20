<?php

namespace App\Domain\Generation\Modify\Ops;

use App\Domain\Generation\Artifacts\Dashboard\DashboardLayout;
use App\Domain\Generation\Artifacts\Dashboard\DashboardThemes;
use App\Domain\Generation\Artifacts\Dashboard\WidgetSpec;
use App\Domain\Generation\Artifacts\PageBuilder;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\PatchRejectedException;
use InvalidArgumentException;

/**
 * 对话里改驾驶舱 / 看板（W1）。BlueprintPatcher 只把这几个操作名转过来，实现全在这里。
 *
 * 平台仪表盘本来就能做的事都开放：加图、删图、换图表类型（含条形 / 环形 / 面积这些变体）、改维度 / 度量 / 聚合 /
 * 时间粒度 / 时间范围 / 固定筛选、改标题、调先后和宽高、加筛选组件、加文字分区标题、换整页主题、单张图换配色、
 * 新建 / 删除整块看板。改完的看板标 __designed=chat，之后重新展开不会被规则底稿冲掉（PageBuilder::keepDesigned）。
 *
 * 平台做不到、这里照实驳回的：内置主题下单张图单独配色（平台运行态强制跟主题走）、地图 / 甘特 / 日历这类平台没有的图、
 * 把数字项当分组维度、给非数字项求和、饼图按日期分组。
 */
final class DashboardOps
{
    public const OPS = [
        'add_widget',
        'update_widget',
        'remove_widget',
        'move_widget',
        'set_dashboard_theme',
        'add_dashboard',
        'remove_dashboard',
    ];

    /** 写进修改提示词的输出格式（ModifyOps::outputSpec 拼进去） */
    public const SPEC = <<<'SPEC'
    // ---- 驾驶舱 / 看板（W1）：dashboardKey、widgetId 照抄【看板】一段；字段写 code ----
    // 组件 widget：kind 取 metric 指标卡 / bar 柱状 / line 折线 / pie 饼图 / ranking 排行 / table 明细表 / progress 进度 / filter 筛选 / text 文字标题
    //   variant：bar → column / horizontal / stack；line → smooth / area；pie → pie / donut；ranking → podium / bars / list；progress → bar_progress / ring
    //   form 取数单据 key；dimension {field, granularity}（日期维度给 year / year_quarter / year_month / year_week / year_month_day）；
    //   metric {field, aggregation: count / sum / avg / max / min / distinct_count}（只数条数写 {"aggregation":"count"}）；
    //   time_range：this_month / this_year / today / this_week / this_quarter / recent_days（再给 days）或 {field, preset, days}；
    //   filters 固定条件 [{field, operator, value}]，operator 只能取 eq / neq / in / not_in / contains / not_contains / gt / gte / lt / lte / between / is_empty / is_not_empty
    //     （不要写「=」「>=」「within_days」；近 N 天用 time_range recent_days；快到期的用单据上的「…剩余天数」lte N）；limit 只显示前 N；table 给 fields 列清单；progress 给 target 目标值字段；
    //   filter 给 field（筛选项）、targets（联动哪些组件编号，省了联动同一张单据上的）；text 给 content；
    //   width 取 1/4 / 1/3 / 1/2 / 2/3 / 3/4 / full，height 取 s / m / l / xl；colorScheme 只在 clean 主题下能用
    { "op": "add_widget", "dashboardKey": "frm_cockpit", "afterWidgetId": "w3",
      "widget": { "kind": "line", "variant": "area", "title": "隐患月度趋势", "form": "frm_x",
                  "dimension": { "field": "found_date", "granularity": "year_month" }, "metric": { "aggregation": "count" }, "width": "2/3", "height": "l" } },
    // update_widget 的 set 只写要改的项（kind / variant / title / form / dimension / metric / aggregation / granularity / time_range / filters / limit / colorScheme / width / height / content / fields）
    { "op": "update_widget", "dashboardKey": "frm_cockpit", "widgetId": "w5", "set": { "kind": "pie", "variant": "donut", "time_range": "this_month" } },
    { "op": "remove_widget", "dashboardKey": "frm_cockpit", "widgetId": "w2" },
    // 「XX率」（完成率 / 合格率 / 准时率）不能用 count 或 sum 冒充：先 add_field 在那张单据上加一个数字公式项「是否已完成」= IF([整改状态]="已完成",1,0)，
    //   组件 metric 对它 avg（平均值就是比例）；方案卡里答应了按比例算，就一定要这样落实，做不到就直说，别起名叫「率」
    // 新加的组件要放最前面：直接在 add_widget 里写 "position": "first"，不要再跟一个 move_widget（新组件的编号你不知道，猜的编号会挪错别的图）；
    // move_widget 只挪已有的组件（widgetId 照抄【看板】，或写组件标题）
    // 调先后：position=first / last，或 beforeWidgetId / afterWidgetId；调大小：width / height（可以和调先后一起写）
    { "op": "move_widget", "dashboardKey": "frm_cockpit", "widgetId": "w6", "position": "first", "width": "full" },
    // 整页主题：clean 清爽白 / deep-ocean 商务蓝调 / dark-tech 深色科技 / graphite-pro 石墨专业 / mist-office 雾白办公 / teal-ops 青绿运营 /
    //   warm-sand 暖砂人文 / violet-analysis 紫灰分析 / high-contrast 高对比清晰；clean 时可再给 colorScheme 统一换图表配色
    { "op": "set_dashboard_theme", "dashboardKey": "frm_cockpit", "theme": "dark-tech" },
    { "op": "add_dashboard", "name": "设备运行看板", "theme": "teal-ops", "widgets": [ { "kind": "metric", "title": "在用设备", "form": "frm_x" } ] },
    { "op": "remove_dashboard", "dashboardKey": "frm_cockpit_c1" },
SPEC;

    /** 对话里新建的看板 key 前缀（和 PageBuilder 的分域看板同一前缀，ModifyScope / 同步都按看板认） */
    private const NEW_KEY_PREFIX = 'frm_cockpit_c';

    /** 一块看板最多几个组件 */
    public const MAX_WIDGETS = 24;

    public static function handles(string $name): bool
    {
        return in_array($name, self::OPS, true);
    }

    /**
     * @throws PatchRejectedException
     */
    public static function apply(Blueprint $blueprint, string $name, array $op): Blueprint
    {
        try {
            return match ($name) {
                'add_dashboard' => self::addDashboard($blueprint, $op),
                'remove_dashboard' => self::removeDashboard($blueprint, $op),
                default => self::onBoard($blueprint, $name, $op),
            };
        } catch (InvalidArgumentException $e) {
            throw PatchRejectedException::of($e->getMessage(), self::hint($blueprint, $op));
        }
    }

    /** 这条操作落在哪块看板上（ModifyScope 判选区用），新建看板返回 '' */
    public static function targetKey(Blueprint $blueprint, array $op): string
    {
        $ref = \App\Support\Text::trim((string) ($op['dashboardKey'] ?? $op['key'] ?? ''), " 「」\"'");

        if ($ref === '') {
            return '';
        }

        try {
            return self::boardIndex($blueprint, $ref)[1];
        } catch (InvalidArgumentException) {
            return $ref;
        }
    }

    // ---------- 一块看板上的操作 ----------

    private static function onBoard(Blueprint $blueprint, string $name, array $op): Blueprint
    {
        [$index, $key] = self::boardIndex($blueprint, (string) ($op['dashboardKey'] ?? $op['key'] ?? ''));
        $dashboards = $blueprint->dashboards();
        $board = $dashboards[$index];
        $widgets = self::withIds(is_array($board['widgets'] ?? null) ? array_values($board['widgets']) : []);
        $theme = (string) ($board['theme'] ?? '');

        switch ($name) {
            case 'add_widget':
                if (count($widgets) >= self::MAX_WIDGETS) {
                    throw new InvalidArgumentException('「'.$board['name'].'」已经有 '.count($widgets).' 个组件了，一块看板最多 '.self::MAX_WIDGETS.' 个；先删几个，或者新建一块看板。');
                }

                $raw = is_array($op['widget'] ?? null) ? $op['widget'] : [];
                $widget = WidgetSpec::normalize($blueprint, $raw, self::nextId($widgets));
                self::assertScheme($widget, $theme, (string) $board['name']);
                $widgets = self::insert($widgets, $widget, $op);
                break;

            case 'update_widget':
                $at = self::widgetIndex($widgets, (string) ($op['widgetId'] ?? ''), (string) $board['name']);
                $set = is_array($op['set'] ?? null) ? $op['set'] : [];

                if ($set === []) {
                    throw new InvalidArgumentException('update_widget 要在 set 里写改什么（kind / variant / title / dimension / metric / time_range / filters / colorScheme / width / height …）。');
                }

                $widget = WidgetSpec::normalize($blueprint, self::merged(self::toRaw($widgets[$at]), $set), (string) $widgets[$at]['id']);
                self::assertScheme($widget, $theme, (string) $board['name']);
                $widgets[$at] = $widget;
                break;

            case 'remove_widget':
                $at = self::widgetIndex($widgets, (string) ($op['widgetId'] ?? ''), (string) $board['name']);
                $removedId = (string) $widgets[$at]['id'];
                array_splice($widgets, $at, 1);

                if (array_filter($widgets, static fn (array $w): bool => ($w['kind'] ?? '') !== 'text') === []) {
                    throw new InvalidArgumentException('删掉这一个「'.$board['name'].'」就空了；不要这块看板用 remove_dashboard。');
                }

                // 筛选组件不再联动删掉的那张图
                foreach ($widgets as $i => $w) {
                    if (is_array($w['targets'] ?? null)) {
                        $widgets[$i]['targets'] = array_values(array_diff($w['targets'], [$removedId]));
                    }
                }
                break;

            case 'move_widget':
                $at = self::widgetIndex($widgets, (string) ($op['widgetId'] ?? ''), (string) $board['name']);
                $widget = $widgets[$at];

                if (isset($op['width']) || isset($op['height'])) {
                    $current = is_array($widget['size'] ?? null) ? $widget['size'] : DashboardLayout::size((string) $widget['kind']);
                    $widget['size'] = DashboardLayout::size((string) $widget['kind'], $op['width'] ?? $current['w'], $op['height'] ?? $current['h']);
                }

                $hasAnchor = isset($op['position']) || isset($op['beforeWidgetId']) || isset($op['afterWidgetId']);

                if ($hasAnchor) {
                    array_splice($widgets, $at, 1);
                    $widgets = self::insert($widgets, $widget, $op);
                } else {
                    $widgets[$at] = $widget;
                }
                break;

            case 'set_dashboard_theme':
                $themeRef = trim((string) ($op['theme'] ?? ''));
                $resolved = $themeRef === '' ? $theme : DashboardThemes::resolveTheme($themeRef);

                if ($resolved === null || $resolved === '') {
                    throw new InvalidArgumentException('主题「'.$themeRef.'」没有，只能用：'.implode('、', array_map(
                        static fn (string $k): string => $k.'='.DashboardThemes::label($k),
                        array_keys(DashboardThemes::THEMES),
                    )).'。');
                }

                $board['theme'] = $resolved;
                $scheme = trim((string) ($op['colorScheme'] ?? ''));

                if ($scheme !== '') {
                    if (! DashboardThemes::allowsWidgetScheme($resolved)) {
                        throw new InvalidArgumentException('「'.DashboardThemes::label($resolved).'」主题的图表配色是平台定好的，不能另配；要自己挑图表配色就用 clean（清爽白）主题。');
                    }

                    $board['color_scheme'] = DashboardThemes::resolveScheme($scheme)
                        ?? throw new InvalidArgumentException('配色「'.$scheme.'」没有，只能用：'.implode('、', array_keys(DashboardThemes::SCHEMES)).'。');
                } elseif (! DashboardThemes::allowsWidgetScheme($resolved)) {
                    unset($board['color_scheme']);
                }

                // 换成内置主题时，单张图自己的配色不再生效：清掉，免得以后换回清爽白时冒出来一张怪色的图
                if (! DashboardThemes::allowsWidgetScheme($resolved)) {
                    foreach ($widgets as $i => $w) {
                        unset($widgets[$i]['color_scheme']);
                    }
                }
                break;
        }

        $board['widgets'] = DashboardLayout::pack($widgets);
        $board['__designed'] = 'chat';
        $dashboards[$index] = $board;

        return $blueprint->with('dashboards', array_values($dashboards));
    }

    // ---------- 整块看板 ----------

    private static function addDashboard(Blueprint $blueprint, array $op): Blueprint
    {
        $name = mb_substr(trim((string) ($op['name'] ?? '')), 0, 20);

        if ($name === '') {
            throw new InvalidArgumentException('add_dashboard 要写 name（看板名，20 字以内）。');
        }

        $columns = $blueprint->columns();
        $existing = array_column($columns, 'key');

        foreach ($blueprint->dashboards() as $board) {
            if ((string) ($board['name'] ?? '') === $name) {
                throw new InvalidArgumentException('已经有一块叫「'.$name.'」的看板了（'.$board['__columnKey'].'），往它上面加图用 add_widget。');
            }
        }

        $key = trim((string) ($op['key'] ?? ''));

        if ($key === '' || ! str_starts_with($key, PageBuilder::DASHBOARD_KEY_PREFIX) || in_array($key, $existing, true)
            || preg_match('/^[a-z][a-z0-9_]{2,60}$/', $key) !== 1) {
            $n = 1;

            while (in_array(self::NEW_KEY_PREFIX.$n, $existing, true)) {
                $n++;
            }

            $key = self::NEW_KEY_PREFIX.$n;
        }

        $widgets = [];

        foreach (is_array($op['widgets'] ?? null) ? $op['widgets'] : [] as $raw) {
            if (is_array($raw)) {
                $widgets[] = WidgetSpec::normalize($blueprint, $raw, self::nextId($widgets));
            }
        }

        if (array_filter($widgets, static fn (array $w): bool => ! in_array($w['kind'], ['text', 'filter'], true)) === []) {
            throw new InvalidArgumentException('新看板「'.$name.'」至少要有一个取数的组件（widgets 里写图表或指标卡），空看板不建。');
        }

        $theme = DashboardThemes::resolveTheme((string) ($op['theme'] ?? '')) ?? DashboardThemes::CLEAN;

        foreach ($widgets as $widget) {
            self::assertScheme($widget, $theme, $name);
        }

        // 挂在「经营驾驶舱」分组下；分组没有（这套系统还没有看板）就建一个
        $group = PageBuilder::COCKPIT_GROUP_KEY;

        if (! in_array($group, $existing, true)) {
            array_unshift($columns, [
                'key' => $group, 'name' => '经营驾驶舱', 'node_type' => 'group', 'parent_key' => null,
                'module' => null, 'purpose' => '老板最关心的经营指标总览', 'needs_print' => false, 'depth' => 0,
            ]);
        }

        // 紧跟在分组里最后一块看板后面：导入按数组顺序建栏目，父先于子
        $column = [
            'key' => $key, 'name' => $name, 'node_type' => 'dashboard', 'parent_key' => $group,
            'module' => null, 'purpose' => mb_substr(trim((string) ($op['purpose'] ?? '')), 0, 100) ?: '对话里加的看板',
            'needs_print' => false, 'depth' => 1,
        ];
        $at = 0;

        foreach ($columns as $i => $c) {
            if (($c['key'] ?? '') === $group || ($c['parent_key'] ?? '') === $group) {
                $at = $i + 1;
            }
        }

        array_splice($columns, $at, 0, [$column]);

        $board = [
            '__columnKey' => $key,
            'name' => $name,
            'theme' => $theme,
            'widgets' => DashboardLayout::pack($widgets),
            '__designed' => 'chat',
        ];

        $removed = array_values(array_diff((array) $blueprint->get('dashboards_removed', []), [$key]));

        return $blueprint
            ->with('columns', $columns)
            ->with('dashboards', [...$blueprint->dashboards(), $board])
            ->with('dashboards_removed', $removed);
    }

    private static function removeDashboard(Blueprint $blueprint, array $op): Blueprint
    {
        [$index, $key] = self::boardIndex($blueprint, (string) ($op['dashboardKey'] ?? $op['key'] ?? ''));
        $dashboards = $blueprint->dashboards();
        array_splice($dashboards, $index, 1);

        $columns = array_values(array_filter($blueprint->columns(), static fn (array $c): bool => (string) ($c['key'] ?? '') !== $key));
        $removed = (array) $blueprint->get('dashboards_removed', []);
        $removed[] = $key;

        return $blueprint
            ->with('columns', $columns)
            ->with('dashboards', array_values($dashboards))
            ->with('dashboards_removed', array_values(array_unique(array_map('strval', $removed))));
    }

    // ---------- 内部 ----------

    /**
     * 按 key 或看板名找看板。
     *
     * @return array{0: int, 1: string}
     */
    private static function boardIndex(Blueprint $blueprint, string $ref): array
    {
        $ref = \App\Support\Text::trim($ref, " 「」\"'");

        foreach ($blueprint->dashboards() as $i => $board) {
            if ((string) ($board['__columnKey'] ?? '') === $ref) {
                return [$i, $ref];
            }
        }

        foreach ($blueprint->dashboards() as $i => $board) {
            if ($ref !== '' && (string) ($board['name'] ?? '') === $ref) {
                return [$i, (string) $board['__columnKey']];
            }
        }

        $names = array_map(static fn (array $b): string => ($b['__columnKey'] ?? '').'「'.($b['name'] ?? '').'」', $blueprint->dashboards());

        throw new InvalidArgumentException('没有「'.$ref.'」这块看板。dashboardKey 只能填：'.($names === [] ? '（这套系统还没有看板，用 add_dashboard 新建）' : implode('、', $names)).'。');
    }

    private static function widgetIndex(array $widgets, string $ref, string $boardName): int
    {
        $ref = \App\Support\Text::trim($ref, " 「」\"'");

        foreach ($widgets as $i => $w) {
            if ((string) ($w['id'] ?? '') === $ref) {
                return $i;
            }
        }

        $hits = array_keys(array_filter($widgets, static fn (array $w): bool => $ref !== '' && (string) ($w['title'] ?? '') === $ref));

        if (count($hits) === 1) {
            return $hits[0];
        }

        throw new InvalidArgumentException('「'.$boardName.'」上没有「'.$ref.'」这个组件。widgetId 只能填：'.implode('、', array_map(
            static fn (array $w): string => $w['id'].'「'.($w['title'] ?? $w['content'] ?? '').'」',
            $widgets,
        )).'。');
    }

    /**
     * 老看板（W1 之前生成的）组件没有编号：按顺序补 w1、w2……（和 PageBuilder 新生成的一致）
     *
     * @param  list<array<string, mixed>>  $widgets
     * @return list<array<string, mixed>>
     */
    public static function withIds(array $widgets): array
    {
        $used = [];

        foreach ($widgets as $w) {
            if (is_array($w) && (string) ($w['id'] ?? '') !== '') {
                $used[(string) $w['id']] = true;
            }
        }

        $n = 0;

        foreach ($widgets as $i => $w) {
            if (! is_array($w) || (string) ($w['id'] ?? '') !== '') {
                continue;
            }

            do {
                $id = 'w'.(++$n);
            } while (isset($used[$id]));

            $used[$id] = true;
            $widgets[$i] = ['id' => $id] + $w;
        }

        return array_values(array_filter($widgets, 'is_array'));
    }

    private static function nextId(array $widgets): string
    {
        $max = 0;

        foreach ($widgets as $w) {
            if (preg_match('/^w(\d+)$/', (string) ($w['id'] ?? ''), $m) === 1) {
                $max = max($max, (int) $m[1]);
            }
        }

        return 'w'.($max + 1);
    }

    /** 插到 position / beforeWidgetId / afterWidgetId 指的地方，不写就放最后 */
    private static function insert(array $widgets, array $widget, array $op): array
    {
        $at = count($widgets);
        $position = (string) ($op['position'] ?? '');
        $before = (string) ($op['beforeWidgetId'] ?? '');
        $after = (string) ($op['afterWidgetId'] ?? '');

        if ($position === 'first' || $position === 'top') {
            $at = 0;
        } elseif ($before !== '' || $after !== '') {
            foreach ($widgets as $i => $w) {
                if ((string) ($w['id'] ?? '') === ($before !== '' ? $before : $after)
                    || (string) ($w['title'] ?? '') === ($before !== '' ? $before : $after)) {
                    $at = $before !== '' ? $i : $i + 1;
                    break;
                }
            }
        }

        array_splice($widgets, $at, 0, [$widget]);

        return array_values($widgets);
    }

    /** 内置主题下单张图不能另配色（平台运行态强制跟主题走） */
    private static function assertScheme(array $widget, string $theme, string $boardName): void
    {
        if (isset($widget['color_scheme']) && $theme !== '' && ! DashboardThemes::allowsWidgetScheme($theme)) {
            throw new InvalidArgumentException('「'.$boardName.'」用的是「'.DashboardThemes::label($theme).'」主题，平台会让图表配色跟着主题走，单张图配不了别的颜色。'
                .'要么换整页主题（set_dashboard_theme），要么先换成 clean（清爽白）再给这张图配色。');
        }
    }

    /**
     * 存着的组件 → WidgetSpec 认的说法（改一两项时在它上面覆盖）。
     *
     * @return array<string, mixed>
     */
    private static function toRaw(array $widget): array
    {
        $raw = ['kind' => $widget['kind'] ?? '', 'title' => $widget['title'] ?? ''];

        foreach (['variant', 'content', 'limit', 'targets'] as $key) {
            if (isset($widget[$key])) {
                $raw[$key] = $widget[$key];
            }
        }

        if (isset($widget['column_key'])) {
            $raw['form'] = $widget['column_key'];
        }

        if (is_array($widget['dimension'] ?? null)) {
            $raw['dimension'] = ['field' => $widget['dimension']['code']] + (isset($widget['dimension']['granularity']) ? ['granularity' => $widget['dimension']['granularity']] : []);

            if (($widget['kind'] ?? '') === 'filter') {
                $raw['field'] = $widget['dimension']['code'];
            }
        }

        if (is_array($widget['metric'] ?? null)) {
            $alias = (string) ($widget['metric']['alias'] ?? '');
            $raw['metric'] = ['field' => $widget['metric']['code'], 'aggregation' => $widget['metric']['aggregation'] ?? 'count'];

            // 只留用户自己起的显示名；「条数」和字段名是自动起的，换了聚合要跟着变
            if ($alias !== '' && $alias !== '条数' && $alias !== (string) ($widget['metric']['label'] ?? '')) {
                $raw['metric']['alias'] = $alias;
            }
        }

        if (is_array($widget['target'] ?? null)) {
            $raw['target'] = ['field' => $widget['target']['code']];
        }

        if (is_array($widget['fields'] ?? null)) {
            $raw['fields'] = array_column($widget['fields'], 'code');
        }

        if (is_array($widget['filters'] ?? null)) {
            $raw['filters'] = array_map(static fn (array $f): array => ['field' => $f['code'], 'operator' => $f['operator'], 'value' => $f['value'] ?? null], $widget['filters']);
        }

        if (is_array($widget['time_range'] ?? null)) {
            $raw['time_range'] = ['field' => $widget['time_range']['code'], 'preset' => $widget['time_range']['preset']] + (isset($widget['time_range']['days']) ? ['days' => $widget['time_range']['days']] : []);
        }

        if (isset($widget['color_scheme'])) {
            $raw['colorScheme'] = $widget['color_scheme'];
        }

        if (is_array($widget['size'] ?? null)) {
            $raw['width'] = $widget['size']['w'];
            $raw['height'] = $widget['size']['h'];
        }

        return $raw;
    }

    /**
     * 在原组件上覆盖要改的几项。换了图表类型就丢掉旧变体；换成数条数时不留旧字段；
     * 换成饼图而原维度是日期、换成明细表而原来没有列这类不合理的组合交给 WidgetSpec 驳回。
     */
    private static function merged(array $raw, array $set): array
    {
        // 字段换成了别的单据：旧的维度 / 指标 / 列 / 筛选都对不上了，没在 set 里重给的一律去掉
        if (isset($set['form']) || isset($set['formKey'])) {
            $set['form'] = $set['form'] ?? $set['formKey'];
            unset($set['formKey']);

            if ((string) $set['form'] !== (string) ($raw['form'] ?? '')) {
                foreach (['dimension', 'metric', 'target', 'fields', 'filters', 'time_range', 'field'] as $k) {
                    if (! isset($set[$k]) && ! isset($set[$k === 'time_range' ? 'timeRange' : $k]) && $k !== 'metric') {
                        unset($raw[$k]);
                    }
                }

                if (! isset($set['metric'])) {
                    $raw['metric'] = ['aggregation' => 'count'];
                }
            }
        }

        if (isset($set['kind']) && ! isset($set['variant'])) {
            unset($raw['variant']);
        }

        if (isset($set['metric']) && is_array($set['metric']) && ! isset($set['metric']['field']) && ! isset($set['metric']['code'])
            && in_array(strtolower((string) ($set['metric']['aggregation'] ?? $set['metric']['agg'] ?? '')), ['', 'count'], true)) {
            $raw['metric'] = ['aggregation' => 'count'];
            unset($set['metric']);
        }

        foreach (['aggregation', 'agg'] as $aggKey) {
            if (isset($set[$aggKey]) && is_array($raw['metric'] ?? null)) {
                $raw['metric']['aggregation'] = $set[$aggKey];
                unset($set[$aggKey], $raw['metric']['alias']);
            }
        }

        if (isset($set['granularity']) && is_array($raw['dimension'] ?? null)) {
            $raw['dimension']['granularity'] = $set['granularity'];
            unset($set['granularity']);
        }

        // 时间范围、配色设成 all / none / null 就是去掉
        foreach (['time_range' => ['time_range', 'timeRange'], 'colorScheme' => ['colorScheme', 'color_scheme']] as $target => $keys) {
            foreach ($keys as $k) {
                if (array_key_exists($k, $set)) {
                    $v = $set[$k];
                    unset($set[$k]);

                    if ($v === null || (is_string($v) && in_array(strtolower(trim($v)), ['', 'all', 'none', '全部', '不限'], true))) {
                        unset($raw[$target]);
                    } else {
                        $raw[$target] = $v;
                    }
                }
            }
        }

        return array_replace($raw, $set);
    }

    /** 驳回时附上看板和组件清单，模型下一轮照抄 */
    private static function hint(Blueprint $blueprint, array $op): string
    {
        $key = self::targetKey($blueprint, $op);

        foreach ($blueprint->dashboards() as $board) {
            if ((string) ($board['__columnKey'] ?? '') === $key) {
                return '这块看板现在的组件：'.DashboardDescriber::widgetsLine($board).'。改组件用这里的 widgetId；字段 code 照抄【看板】一段里单据的字段清单。';
            }
        }

        return '看板 key 和组件编号照抄【看板】一段；字段 code 照抄单据的字段清单，不要自己编。';
    }
}
