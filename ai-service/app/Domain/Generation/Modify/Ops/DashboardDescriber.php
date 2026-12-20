<?php

namespace App\Domain\Generation\Modify\Ops;

use App\Domain\Generation\Artifacts\Dashboard\DashboardThemes;
use App\Domain\Generation\Artifacts\Dashboard\WidgetSpec;
use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 看板写给模型看的样子：有哪几块、每块什么主题、上面有哪些组件（带编号）、取数单据有哪些字段（带 code）。
 * 修改（ModifyPrompt）和出方案（ProposalPrompt）共用；选中看板时给完整明细，没选时给一份目录。
 */
final class DashboardDescriber
{
    /** 话里在说看板外观 / 图表：没选看板时也给完整组件清单 */
    private const ABOUT_BOARDS = '/看板|驾驶舱|仪表盘|大屏|图表|图|指标卡|饼|柱|折线|趋势|排行|排名|配色|颜色|主题|深色|浅色|布局|位置|摆|放大|缩小|筛选/u';

    /** 每块看板列几个组件 */
    private const WIDGETS_PER_BOARD = 16;

    /**
     * 没有选中看板时的【看板】一段。
     */
    /** 这句话说的是不是看板 / 图表（复测 F6 · G1：只有这时才在提示词后段带明细） */
    public static function isAboutBoards(string $instruction): bool
    {
        return preg_match(self::ABOUT_BOARDS, $instruction) === 1;
    }

    public static function overview(Blueprint $blueprint, string $instruction = ''): string
    {
        $boards = $blueprint->dashboards();

        if ($boards === []) {
            return '';
        }

        $detailed = preg_match(self::ABOUT_BOARDS, $instruction) === 1;
        $lines = [];

        foreach ($boards as $board) {
            $line = '- '.($board['__columnKey'] ?? '').'「'.($board['name'] ?? '').'」主题：'.self::themeText($board);

            if ($detailed) {
                $line .= "\n  组件：".self::widgetsLine($board);
            } else {
                $line .= '，'.count(is_array($board['widgets'] ?? null) ? $board['widgets'] : []).' 个组件';
            }

            $lines[] = $line;
        }

        $text = "【看板】（dashboardKey / widgetId 照抄这里）\n".implode("\n", $lines);

        if ($detailed) {
            $text .= "\n看板取数的单据和字段（code 照抄）：\n".self::formsText($blueprint, self::formsOf($blueprint, $boards));
        }

        return $text;
    }

    /**
     * 选中一块看板时的完整明细：组件、取数单据的字段（带 code）、同组还能取数的单据。
     *
     * @param  list<string>  $extraForms  选区里还算进来的单据（同组的其它单据）
     */
    public static function selectionDetail(Blueprint $blueprint, string $key, array $extraForms = []): string
    {
        foreach ($blueprint->dashboards() as $board) {
            if ((string) ($board['__columnKey'] ?? '') !== $key) {
                continue;
            }

            $forms = array_values(array_unique([...self::formsOf($blueprint, [$board]), ...$extraForms]));

            return '看板「'.($board['name'] ?? $key).'」（dashboardKey='.$key.'），主题：'.self::themeText($board)."\n"
                .'组件（按从左到右、从上到下的顺序）：'."\n".self::widgetsBlock($board)."\n"
                .'能取数的单据和字段（code 照抄）：'."\n".self::formsText($blueprint, $forms)."\n"
                .'看板本身能直接改：加图（add_widget）、删图（remove_widget）、换图表类型 / 维度 / 指标 / 时间范围 / 标题（update_widget）、'
                .'调先后和大小（move_widget）、换整页主题（set_dashboard_theme）、加筛选（add_widget kind=filter）、加分区标题（add_widget kind=text）。'
                .'看板上要看到的东西单据里根本没有时，才去改单据或报表。';
        }

        return '';
    }

    /** 一行写完一块看板的组件 */
    public static function widgetsLine(array $board): string
    {
        $items = [];

        foreach (DashboardOps::withIds(is_array($board['widgets'] ?? null) ? array_values($board['widgets']) : []) as $w) {
            $items[] = $w['id'].' '.DashboardThemes::kindLabel((string) ($w['kind'] ?? ''), $w['variant'] ?? null).'「'.mb_substr((string) ($w['title'] ?? $w['content'] ?? ''), 0, 20).'」';
        }

        return implode('、', array_slice($items, 0, self::WIDGETS_PER_BOARD)).(count($items) > self::WIDGETS_PER_BOARD ? ' 等 '.count($items).' 个' : '');
    }

    /** 每个组件一行：编号、类型、标题、取数口径、宽度 */
    private static function widgetsBlock(array $board): string
    {
        $lines = [];

        foreach (DashboardOps::withIds(is_array($board['widgets'] ?? null) ? array_values($board['widgets']) : []) as $w) {
            $lines[] = '  - '.$w['id'].' '.DashboardThemes::kindLabel((string) ($w['kind'] ?? ''), $w['variant'] ?? null)
                .'「'.($w['title'] ?? $w['content'] ?? '').'」'.self::binding($w)
                .(isset($w['position']['w']) ? ' 宽'.round(((int) $w['position']['w']) / 60, 2).'行' : '');
        }

        return implode("\n", $lines);
    }

    /** 组件取数口径的人话 */
    public static function binding(array $w): string
    {
        $kind = (string) ($w['kind'] ?? '');

        if ($kind === 'text') {
            return '';
        }

        $parts = [];
        $form = (string) ($w['column_key'] ?? '');

        if ($form !== '') {
            $parts[] = 'form='.$form;
        }

        if (is_array($w['dimension'] ?? null)) {
            $parts[] = ($kind === 'filter' ? '筛选项=' : '按').$w['dimension']['code']
                .(isset($w['dimension']['granularity']) ? '('.(DashboardThemes::GRANULARITIES[$w['dimension']['granularity']] ?? $w['dimension']['granularity']).')' : '');
        }

        if (is_array($w['metric'] ?? null)) {
            $agg = (string) ($w['metric']['aggregation'] ?? 'count');
            $parts[] = $agg === 'count' ? '数条数' : (DashboardThemes::AGGREGATIONS[$agg] ?? $agg).' '.$w['metric']['code'];
        }

        if (is_array($w['target'] ?? null)) {
            $parts[] = '目标 '.$w['target']['code'];
        }

        if (is_array($w['fields'] ?? null)) {
            $parts[] = '列 '.implode('/', array_column($w['fields'], 'code'));
        }

        if (is_array($w['time_range'] ?? null)) {
            $preset = (string) $w['time_range']['preset'];
            $parts[] = '时间 '.($preset === 'recent_days' ? '近'.($w['time_range']['days'] ?? 30).'天' : (DashboardThemes::TIME_RANGES[$preset] ?? $preset));
        }

        foreach (is_array($w['filters'] ?? null) ? $w['filters'] : [] as $f) {
            $parts[] = '条件 '.$f['code'].' '.$f['operator'].' '.(is_array($f['value'] ?? null) ? implode('/', $f['value']) : (string) ($f['value'] ?? ''));
        }

        if (isset($w['color_scheme'])) {
            $parts[] = '配色 '.$w['color_scheme'];
        }

        return $parts === [] ? '' : '（'.implode('，', $parts).'）';
    }

    /**
     * 狠测 M3：给客户看的取数口径 —— 单据名、字段名、「是 / 不是」这些人话，没有 form=、store_name、eq；
     * 空的不写（以前「（form=，按，数条数，条件 eq 不合格）」）。$blueprint 为空时只写说得出的部分。
     */
    public static function plain(?Blueprint $blueprint, array $w): string
    {
        $kind = (string) ($w['kind'] ?? '');

        if ($kind === 'text') {
            return '';
        }

        $formKey = (string) ($w['column_key'] ?? $w['form'] ?? '');
        $formName = $formKey !== '' && $blueprint !== null && $blueprint->findColumn($formKey) !== null ? (string) ($blueprint->findColumn($formKey)['name'] ?? '') : '';
        $label = static function (array $ref) use ($blueprint, $formKey): string {
            $code = (string) ($ref['code'] ?? $ref['field'] ?? '');
            $named = (string) ($ref['label'] ?? '');
            if ($named !== '') {
                return $named;
            }
            if ($code === '' || $blueprint === null || $formKey === '') {
                return '';
            }
            foreach ($blueprint->fields($formKey) as $f) {
                if ((string) ($f['code'] ?? '') === $code || (string) ($f['id'] ?? '') === $code) {
                    return (string) ($f['label'] ?? '');
                }
            }

            return '';
        };
        $parts = [];

        if ($formName !== '') {
            $parts[] = '取「'.$formName.'」';
        }

        if (is_array($w['dimension'] ?? null) && ($dim = $label($w['dimension'])) !== '') {
            $gran = (string) ($w['dimension']['granularity'] ?? '');
            $parts[] = ($kind === 'filter' ? '按「'.$dim.'」筛选' : '按「'.$dim.'」'.($gran !== '' ? (DashboardThemes::GRANULARITIES[$gran] ?? '') : '').'分');
        }

        if (is_array($w['metric'] ?? null)) {
            $agg = (string) ($w['metric']['aggregation'] ?? 'count');
            $metric = $label($w['metric']);
            if ($agg === 'count') {
                $parts[] = '数条数';
            } elseif ($metric !== '') {
                $parts[] = (DashboardThemes::AGGREGATIONS[$agg] ?? '算').'「'.$metric.'」';
            }
        }

        foreach (is_array($w['filters'] ?? null) ? $w['filters'] : [] as $f) {
            $field = is_array($f) ? $label($f) : '';
            $value = is_array($f['value'] ?? null) ? implode('、', $f['value']) : (string) ($f['value'] ?? '');
            if ($field === '' || $value === '') {
                continue;
            }
            $op = (string) ($f['operator'] ?? 'eq');
            $parts[] = '只算「'.$field.'」'.match ($op) {
                'ne', '!=' => '不是',
                'gt', '>' => '大于',
                'gte', '>=' => '不少于',
                'lt', '<' => '小于',
                'lte', '<=' => '不超过',
                'in' => '是其中之一：',
                'contains' => '包含',
                default => '是',
            }.'「'.$value.'」的';
        }

        if (isset($w['limit']) && (int) $w['limit'] > 0) {
            $parts[] = '只显示前 '.(int) $w['limit'].' 个';
        }

        if (is_array($w['time_range'] ?? null)) {
            $preset = (string) ($w['time_range']['preset'] ?? '');
            $range = $preset === 'recent_days' ? '近'.($w['time_range']['days'] ?? 30).'天' : (DashboardThemes::TIME_RANGES[$preset] ?? '');
            if ($range !== '') {
                $parts[] = '时间：'.$range;
            }
        }

        return $parts === [] ? '' : '（'.implode('，', $parts).'）';
    }

    private static function themeText(array $board): string
    {
        $theme = (string) ($board['theme'] ?? '');

        if ($theme === '') {
            return '清爽白（默认）';
        }

        return DashboardThemes::label($theme).'（'.$theme.'）'
            .(DashboardThemes::allowsWidgetScheme($theme) ? '，单张图可另配色' : '，图表配色跟主题走');
    }

    /** @return list<string> */
    private static function formsOf(Blueprint $blueprint, array $boards): array
    {
        $forms = [];

        foreach ($boards as $board) {
            foreach (is_array($board['widgets'] ?? null) ? $board['widgets'] : [] as $w) {
                $key = is_array($w) ? (string) ($w['column_key'] ?? '') : '';

                if ($key !== '' && $blueprint->isFormColumn($key)) {
                    $forms[$key] = true;
                }
            }
        }

        return array_keys($forms);
    }

    private static function formsText(Blueprint $blueprint, array $forms): string
    {
        $lines = [];

        foreach (array_slice($forms, 0, 14) as $key) {
            $fields = WidgetSpec::fieldsOf($blueprint, $key);

            if ($fields === []) {
                continue;
            }

            $lines[] = '  - '.$key.'「'.($blueprint->findColumn($key)['name'] ?? $key).'」：'.WidgetSpec::fieldList($fields, 24);
        }

        return implode("\n", $lines);
    }

    /** 看板操作的用法，写进修改 / 方案提示词 */
    public static function rules(): string
    {
        $menu = DashboardThemes::promptMenu();

        return <<<TEXT
【看板 / 驾驶舱】能在对话里直接改，用下面这几个操作（不要再说「看板改不了」）：
- 「加一张 XX 图」「看板上要能看到 XX」→ add_widget；「这张不要了」→ remove_widget；
- 「换成饼图 / 环形图 / 折线 / 条形 / 排行榜」「按月看」「只看本月 / 今年 / 近 30 天」「改成算金额合计」「改个标题」→ update_widget；
- 「放到最上面」「挪到某张图后面」「放大一点 / 占一整行」→ move_widget（position=first / beforeWidgetId / afterWidgetId，width / height）；
- 「颜色丰富一点」「做成大屏 / 深色 / 科技感」「换个配色」→ set_dashboard_theme 换整页主题；主题是 clean 时还能给单张图 colorScheme；
- 「加个按部门筛选」→ add_widget kind=filter；「分个区、加个标题」→ add_widget kind=text；
- 「再建一块 XX 看板」→ add_dashboard（widgets 一起给）；「这块看板不要了」→ remove_dashboard。
组件取数只能用单据主表上真实的字段（code 照抄清单）：数字项才能 sum / avg / max / min；分组维度不能是数字；饼图不能按日期分组；
日期维度要给 granularity。要看的东西单据里根本没有，才去 add_field 或 regenerate_data_flow，并在 reply 里说清楚。
平台做不到、要照实说的：地图、甘特图、日历、雷达图、漏斗图、仪表盘指针图这类平台没有的图（可以用最接近的：占比用饼图 / 环形图，完成率用进度图）；
内置主题下单张图另配色（图表配色跟主题走，要单独配色先换成 clean）；看板按「谁登录就只看自己 / 本部门」过滤（平台看板不按表单数据权限过滤，
能看这块看板的人看到的都是全部数据；可以给某个部门单独建一块看板、加固定条件 filters，再在「表单权限」里只发给这个部门的人）。
{$menu}
TEXT;
    }
}
