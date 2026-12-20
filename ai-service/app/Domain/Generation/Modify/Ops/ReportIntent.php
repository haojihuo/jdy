<?php

namespace App\Domain\Generation\Modify\Ops;

use App\Domain\Generation\Artifacts\ReportDraft;
use App\Domain\Generation\Modify\FieldLocator;

/**
 * 把客户说报表的口语翻成报表要求（ReportSpec 的声明式写法），不调模型（W2）。
 *
 * 认的说法（狠测原话）：
 *  - 「隐患统计按等级和部门都看得到」「培训统计按部门和类型分开看」→ 分组维度：等级 × 部门；
 *  - 「事故统计把等级和损失一起算进去」→ 等级是下拉（分组），损失是数字（合计）；
 *  - 「证书到期预警按作业类别分开看」→ 预警按类别汇总；「60 天改成 30 天」「30 天内到期的」→ 预警窗口；
 *  - 「按月 / 按周 / 按季度 / 按年」→ 时间粒度；「前 10 名」「最多的排前面」→ 看板排序和前 N；
 *  - 「平均整改用了几天」「平均学时」「损失合计」「最高得分」「有几个人」→ 平均 / 合计 / 最大 / 去重计数；
 *  - 「闭环率」「超期率」「合格率」「重大隐患占比」→ 某个值的占比；
 *  - 「只看重大隐患」「不算已注销的」「最近 30 天」→ 筛选。
 * 认不出来的词放进 unresolved，由调用方照实说，不瞎猜一个字段顶上。
 */
final class ReportIntent
{
    private const SPLIT = '/(?:和|与|及|以及|跟|还有|、|，|,|×|\*|\/|加上|外加|再按)/u';

    private const DIM_WORDS = [
        '部门' => ['department_picker', 'department_multi'],
        '科室' => ['department_picker'],
        '车间' => ['department_picker'],
        '班组' => ['department_picker'],
        '人' => ['member_picker'],
        '人员' => ['member_picker'],
    ];

    /** 词 → 字段名里常见的叫法 */
    private const ALIASES = [
        '等级' => ['等级', '级别'],
        '级别' => ['级别', '等级'],
        '类型' => ['类型', '类别', '种类', '分类'],
        '类别' => ['类别', '类型', '种类', '分类'],
        '种类' => ['种类', '类别', '类型'],
        '损失' => ['损失', '经济损失'],
        '金额' => ['金额', '费用', '投入', '成本'],
        '费用' => ['费用', '金额', '投入', '成本'],
        '钱' => ['金额', '费用', '投入', '成本', '损失'],
        '状态' => ['状态'],
        '时间' => ['时间', '日期'],
        '日期' => ['日期', '时间'],
        '学时' => ['学时', '课时'],
        '得分' => ['得分', '分数', '成绩'],
        '分数' => ['分数', '得分', '成绩'],
        '人数' => ['人数'],
        '伤亡' => ['伤亡'],
        '地点' => ['地点', '位置', '区域'],
        '位置' => ['位置', '地点', '区域'],
        '来源' => ['来源'],
    ];

    /**
     * @param  array<int, array<string, mixed>>  $fields  数据源表单的扁平字段
     * @param  list<string>  $prefer  这张报表已经在用的字段 code（同名时优先）
     * @return array{dimensions: list<array{field: string, grain?: string}>, measures: list<array<string, mixed>>, filters: list<array<string, mixed>>,
     *               window: ?int, grain: ?string, view: array<string, mixed>, remove: list<string>, unresolved: list<string>, words: list<string>}
     */
    public static function parse(string $text, array $fields, array $prefer = []): array
    {
        $top = array_values(array_filter($fields, static fn ($f): bool => is_array($f) && ($f['parentId'] ?? null) === null && (string) ($f['code'] ?? '') !== ''));
        $out = ['dimensions' => [], 'measures' => [], 'filters' => [], 'window' => null, 'grain' => null, 'view' => [], 'remove' => [], 'unresolved' => [], 'words' => []];
        $text = trim($text);

        if ($text === '' || $top === []) {
            return $out;
        }

        $out['grain'] = self::grain($text);
        $out['window'] = self::window($text);
        $out['view'] = self::view($text);

        // 「不按月份分了」「去掉部门这一列」
        if (preg_match_all('/(?:不(?:要|用|再)?按|去掉|删掉|别按)(.{1,8}?)(?:分|统计|这|那|一列|维度|了|$)/u', $text, $m) > 0) {
            foreach ($m[1] as $word) {
                $out['remove'][] = self::trimWord($word);
            }
        }

        $taken = [];

        // 「按 X 和 Y（分开 / 都）看」「X 和 Y 一起算」「加上 X」
        foreach (self::phrases($text) as $word) {
            $word = self::trimWord($word);

            if ($word === '' || in_array($word, $out['remove'], true) || self::isNoise($word)) {
                continue;
            }

            $out['words'][] = $word;
            $field = self::match($word, $top, $prefer);

            if ($field === null) {
                $out['unresolved'][] = $word;

                continue;
            }

            $code = (string) $field['code'];

            if (isset($taken[$code])) {
                continue;
            }

            $taken[$code] = true;
            $type = (string) ($field['type'] ?? '');

            if ($type === 'number') {
                $out['measures'][] = ['func' => self::numberFunc($text, $word, (string) ($field['label'] ?? '')), 'field' => $code];
            } elseif (in_array($type, ['date_time', 'date', 'datetime'], true)) {
                $out['dimensions'][] = ['field' => $code, 'grain' => $out['grain'] ?? 'month'];
            } elseif (! in_array($type, ReportDraft::NOT_GROUPABLE, true)) {
                $out['dimensions'][] = ['field' => $code];
            } else {
                $out['unresolved'][] = $word;
            }
        }

        // 「平均学时」「损失合计」「最高得分」：明说了算法的数字项
        foreach (self::explicitMeasures($text, $top, $prefer) as $measure) {
            if (! isset($taken[$measure['field']])) {
                $taken[$measure['field']] = true;
                $out['measures'][] = $measure;
            }
        }

        // 「整改平均用了几天」「从发现到整改完多少天」：两个日期之间的天数
        $between = self::duration($text, $top);
        if ($between !== null) {
            $out['measures'][] = $between;
        }

        // 「闭环率」「超期率」「重大隐患占比」
        foreach (self::rates($text, $top) as $rate) {
            $out['measures'][] = $rate;
        }

        // 「有几个人」「涉及几个部门」
        if (preg_match('/(几|多少)(个|位|名)?(不同的?)?(人|部门|单位|门店|车间)/u', $text, $mm) === 1) {
            $field = self::match($mm[4] === '人' ? '人员' : $mm[4], $top, $prefer);
            if ($field !== null && ! isset($taken[(string) $field['code']])) {
                $out['measures'][] = ['func' => 'count_distinct', 'field' => (string) $field['code']];
            }
        }

        $out['filters'] = self::filters($text, $top);

        // 「最近 30 天」「近三个月」
        if (preg_match('/(?:最近|近)\s*([0-9一二两三四五六七八九十百]+)\s*(天|日|周|个?月)/u', $text, $mm) === 1) {
            $n = self::number($mm[1]) ?? 0;
            $days = match (true) {
                str_contains($mm[2], '周') => $n * 7,
                str_contains($mm[2], '月') => $n * 30,
                default => $n,
            };
            $date = self::mainDate($top, $prefer);

            if ($days > 0 && $date !== null) {
                $out['filters'][] = ['field' => (string) $date['code'], 'op' => 'within_days', 'value' => $days];
            }
        }

        $out['unresolved'] = array_values(array_unique($out['unresolved']));

        return $out;
    }

    /** 话里说的是报表（统计、按 X 看、预警、排名……） */
    public static function aboutReport(string $text): bool
    {
        return preg_match('/统计|报表|汇总|分开看|分别看|都看得到|一起算|算进去|排名|排行|前\s*[0-9一二三四五六七八九十]+\s*名|预警|占比|比例|合计|平均|趋势|按[^，。；]{1,10}(看|分|统计|算)/u', $text) === 1;
    }

    // ---------- 说法拆词 ----------

    /** @return list<string> */
    private static function phrases(string $text): array
    {
        $out = [];
        $patterns = [
            // 按等级和部门都看得到 / 按作业类别分开看 / 按部门、类型统计
            '/按(?:照)?(.{1,24}?)(?:都|也|分开|分别|分组|拆开|来|去|进行)?(?:看|统计|汇总|分|排|算|区分|展示|显示|列|出)/u',
            // 把等级和损失一起算进去 / 把部门也加上
            '/把(.{1,24}?)(?:一起|都|也|一并|同时)?(?:算|统计|加|放|计|列|带)/u',
            // 加上 / 再加 / 带上 损失
            '/(?:加上|再加|加个|加一列|带上|算上|也要|还要看)(.{1,12}?)(?:的|这一列|一列|$|，|。|,)/u',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match_all($pattern, $text, $m) > 0) {
                foreach ($m[1] as $chunk) {
                    foreach (preg_split(self::SPLIT, $chunk) ?: [] as $word) {
                        $out[] = $word;
                    }
                }
            }
        }

        return $out;
    }

    private static function trimWord(string $word): string
    {
        $word = (string) preg_replace('/^(照|着|各个|各|每个|每一个|不同|这个|那个|的)+/u', '', trim($word));
        $word = (string) preg_replace('/(都|也|一起|分开|分别|来|的|情况|这一项|这一列|维度|字段|那一项|一下|进去|进来|统计|看得到|看)+$/u', '', $word);

        return trim((string) preg_replace('/[\s\p{P}]+/u', '', $word));
    }

    private static function isNoise(string $word): bool
    {
        return mb_strlen($word) < 1 || preg_match('/^(月|周|天|日|年|季度?|每月|每周|每天|月份|月度|年度|季|时间段|名|前\d+名|大小|多少|高低|从高到低|从低到高|顺序|它|这个|那个|这些|那些)$/u', $word) === 1;
    }

    /**
     * 词 → 这张表单的哪一项。部门、人员按控件类型认；其余按名字（同义叫法）认，名字越短越像越优先。
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  list<string>  $prefer
     */
    public static function match(string $word, array $fields, array $prefer = []): ?array
    {
        $word = trim($word);

        if ($word === '') {
            return null;
        }

        $best = null;
        $bestScore = 0.0;

        foreach ($fields as $field) {
            $label = ReportDraft::clean((string) ($field['label'] ?? ''));
            $type = (string) ($field['type'] ?? '');

            if ($label === '' || in_array($type, ['image_upload', 'attachment', 'file_upload', 'signature', 'divider', 'subform', 'description'], true)) {
                continue;
            }

            $score = 0.0;

            if ($label === $word) {
                $score = 20;
            } elseif (mb_strpos($label, $word) !== false) {
                $score = 12 - min(6, mb_strlen($label) - mb_strlen($word)) * 0.5;
            } elseif (mb_strlen($label) >= 2 && mb_strpos($word, $label) !== false) {
                $score = 10;
            }

            foreach (self::DIM_WORDS as $w => $types) {
                if (str_contains($word, $w) && in_array($type, $types, true)) {
                    $score = max($score, 9 + (str_contains($label, $w) ? 2 : 0));
                }
            }

            foreach (self::ALIASES as $w => $alts) {
                if (! str_contains($word, $w)) {
                    continue;
                }

                foreach ($alts as $alt) {
                    if (mb_strpos($label, $alt) !== false) {
                        $score = max($score, 7 + ($alt === $w ? 1 : 0) - min(4, mb_strlen($label) - mb_strlen($alt)) * 0.25);
                    }
                }
            }

            if ($score === 0.0 && mb_strlen($word) >= 2) {
                $sim = FieldLocator::similarity($word, $label);
                $score = $sim >= 6 ? $sim * 0.6 : 0.0;
            }

            if ($score > 0 && in_array((string) $field['code'], $prefer, true)) {
                $score += 1.5;
            }

            // 「部门」更像下拉 / 部门控件，不像大段文字
            if ($score > 0 && in_array($type, ['textarea', 'rich_text'], true)) {
                $score -= 4;
            }

            if ($score > $bestScore) {
                [$best, $bestScore] = [$field, $score];
            }
        }

        return $bestScore >= 5 ? $best : null;
    }

    /** 数字项：合计还是平均（合格率、得分、时长默认平均，钱和数量默认合计） */
    private static function numberFunc(string $text, string $word, string $label): string
    {
        if (preg_match('/(平均|人均|均值)[^，。；]{0,6}'.preg_quote($word, '/').'|'.preg_quote($word, '/').'[^，。；]{0,4}(平均|均值)/u', $text) === 1) {
            return 'avg';
        }

        if (preg_match('/(最高|最大|最多)[^，。；]{0,4}'.preg_quote($word, '/').'/u', $text) === 1) {
            return 'max';
        }

        if (preg_match('/(最低|最小|最少)[^，。；]{0,4}'.preg_quote($word, '/').'/u', $text) === 1) {
            return 'min';
        }

        return preg_match('/率|得分|分数|成绩|评分|时长|用时|耗时|天数|单价/u', $label) === 1 ? 'avg' : 'sum';
    }

    /** @return list<array<string, mixed>> */
    private static function explicitMeasures(string $text, array $fields, array $prefer): array
    {
        $out = [];
        $patterns = [
            'avg' => '/(?:平均|人均)(?:的|每(?:次|单|条|个))?([^，。；、和与及]{1,8})/u',
            'max' => '/(?:最高|最大|最长)的?([^，。；、和与及]{1,8})/u',
            'min' => '/(?:最低|最小|最短)的?([^，。；、和与及]{1,8})/u',
            'sum' => '/([^，。；、和与及按把]{1,8}?)(?:合计|总额|总计|总数|加总|一共多少|总共)/u',
        ];

        foreach ($patterns as $func => $pattern) {
            if (preg_match_all($pattern, $text, $m) < 1) {
                continue;
            }

            foreach ($m[1] as $word) {
                $word = self::trimWord($word);
                $numbers = array_values(array_filter($fields, static fn (array $f): bool => (string) ($f['type'] ?? '') === 'number'));
                $field = $word === '' ? null : self::match($word, $numbers, $prefer);

                if ($field !== null) {
                    $out[] = ['func' => $func, 'field' => (string) $field['code']];
                }
            }
        }

        return $out;
    }

    /** 两个日期之间的天数：「整改用了几天」「从发现到整改完成多少天」 */
    private static function duration(string $text, array $fields): ?array
    {
        if (preg_match('/(用了|花了|耗时|用时|多久|几天|多少天|天数|时长|周期)/u', $text) !== 1) {
            return null;
        }

        $dates = array_values(array_filter($fields, static fn (array $f): bool => in_array((string) ($f['type'] ?? ''), ['date_time', 'date', 'datetime'], true)));

        if (count($dates) < 2) {
            return null;
        }

        // 复测 F16（HK16 · G-A2）：「加一列上课时长的合计」说的是数字项「上课时长（小时）」，不是开始 / 结束时间相隔几天
        // （同一节课开始、结束在同一天，天数永远是 0）。话里说的正是单子上记时长的数字项时，不算两个日期之间的天数
        foreach ($fields as $f) {
            if ((string) ($f['type'] ?? '') !== 'number') {
                continue;
            }
            $label = (string) preg_replace('/（[^）]*）|\([^)]*\)/u', '', (string) ($f['label'] ?? ''));
            if (preg_match('/时长|用时|耗时|工时|天数|小时|周期/u', $label) !== 1) {
                continue;
            }
            if (mb_strlen($label) >= 2 && str_contains($text, $label)) {
                return null;
            }
        }

        // 起点：发现 / 发生 / 申请 / 开始 / 报修 / 提交；终点：完成 / 结束 / 闭环 / 验收 / 关闭
        $from = null;
        $to = null;

        foreach ($dates as $d) {
            $label = (string) ($d['label'] ?? '');

            if ($from === null && preg_match('/发现|发生|申请|开始|报修|提交|登记|下单|创建/u', $label) === 1) {
                $from = $d;
            }

            if (preg_match('/完成|结束|闭环|验收|关闭|完工|办结|整改完/u', $label) === 1) {
                $to = $to ?? $d;
            }
        }

        if ($from === null || $to === null || $from['code'] === $to['code']) {
            return null;
        }

        $func = preg_match('/最长|最多|最慢/u', $text) === 1 ? 'max' : 'avg';

        return ['func' => $func, 'between' => [(string) $from['code'], (string) $to['code']]];
    }

    /**
     * 「闭环率」「超期率」「合格率」「重大隐患占比」：在下拉 / 单选的选项里找对应的值。
     *
     * @return list<array<string, mixed>>
     */
    private static function rates(string $text, array $fields): array
    {
        if (preg_match_all('/([\p{Han}A-Za-z0-9]{1,8}?)(?:率|占比|比例|的比例|的占比)/u', $text, $m) < 1) {
            return [];
        }

        $out = [];
        $seen = [];

        foreach ($m[1] as $word) {
            $word = (string) preg_replace('/^(算|看|加|要|把|按|和|的|及)+/u', '', $word);

            if (mb_strlen($word) < 1) {
                continue;
            }

            // 表单里本来就有「考核合格率」这种数字项：平均它
            foreach ($fields as $f) {
                if ((string) ($f['type'] ?? '') === 'number' && mb_strpos((string) ($f['label'] ?? ''), $word.'率') !== false && ! isset($seen[(string) $f['code']])) {
                    $seen[(string) $f['code']] = true;
                    $out[] = ['func' => 'avg', 'field' => (string) $f['code']];

                    continue 2;
                }
            }

            $synonyms = match (true) {
                preg_match('/超期|逾期|延期|过期|超时/u', $word) === 1 => ['超期', '逾期', '延期', '过期', '超时'],
                preg_match('/闭环|完成|整改|关闭|办结/u', $word) === 1 => ['闭环', '完成', '已整改', '关闭', '办结'],
                preg_match('/合格|通过/u', $word) === 1 => ['合格', '通过'],
                default => [$word],
            };

            foreach ($fields as $f) {
                if (! in_array((string) ($f['type'] ?? ''), ['select', 'radio'], true)) {
                    continue;
                }

                $hits = [];

                foreach (self::options($f) as $option) {
                    foreach ($synonyms as $s) {
                        // 「不合格」不算「合格」，「未闭环」不算「闭环」
                        if (mb_strpos($option, $s) !== false && preg_match('/^(不|未|非|没)/u', $option) !== 1) {
                            $hits[] = $option;
                        }
                    }
                }

                $hits = array_values(array_unique($hits));

                if ($hits !== [] && ! isset($seen[(string) $f['code'].'|'.implode(',', $hits)])) {
                    $seen[(string) $f['code'].'|'.implode(',', $hits)] = true;
                    // 名字用他说的（「超期率」），不用选项拼（「已延期占比」）
                    $out[] = ['func' => 'ratio', 'field' => (string) $f['code'], 'values' => $hits] + (mb_strlen($word) <= 6 && preg_match('/^[\p{Han}]+$/u', $word) === 1 ? ['as' => $word.(mb_strpos($text, $word.'率') !== false ? '率' : '占比')] : []);

                    break;
                }
            }
        }

        return $out;
    }

    /**
     * 「只看重大隐患」「不算已注销的」：在选项里找。
     *
     * @return list<array<string, mixed>>
     */
    private static function filters(string $text, array $fields): array
    {
        $out = [];

        foreach (['=' => '/(?:只|仅)(?:看|算|统计|要|列|显示|留)(.{1,16}?)(?:的|，|。|,|$)/u', '!=' => '/(?:不(?:看|算|统计|要|含|包括)|排除|除了|去掉)(.{1,16}?)(?:的|，|。|,|$|以外|之外)/u'] as $op => $pattern) {
            if (preg_match_all($pattern, $text, $m) < 1) {
                continue;
            }

            foreach ($m[1] as $chunk) {
                // 「重大隐患」同时撞上「隐患等级：重大隐患」和「风险等级：重大」：只认撞得最长的那一项
                $found = [];
                $longest = 0;

                foreach ($fields as $f) {
                    if (! in_array((string) ($f['type'] ?? ''), ['select', 'radio', 'checkbox', 'multi_select'], true)) {
                        continue;
                    }

                    $hits = array_values(array_filter(self::options($f), static fn (string $o): bool => mb_strlen($o) >= 2 && mb_strpos($chunk, $o) !== false));

                    if ($hits !== []) {
                        $len = max(array_map('mb_strlen', $hits));
                        $found[] = [$f, $hits, $len];
                        $longest = max($longest, $len);
                    }
                }

                foreach ($found as [$f, $hits, $len]) {
                    if ($len === $longest) {
                        $out[] = ['field' => (string) $f['code'], 'op' => $op, 'value' => count($hits) === 1 ? $hits[0] : $hits];
                        break;
                    }
                }
            }
        }

        return $out;
    }

    /** @return list<string> */
    public static function options(array $field): array
    {
        $raw = $field['specialSettings']['options'] ?? $field['options'] ?? [];

        return array_values(array_filter(array_map(static fn ($o): string => trim((string) (is_array($o) ? ($o['label'] ?? $o['value'] ?? '') : $o)), is_array($raw) ? $raw : [])));
    }

    private static function grain(string $text): ?string
    {
        return match (true) {
            preg_match('/按(天|日)|每天(的|分|统计|看)|每日(的|统计)|日报|逐日/u', $text) === 1 => 'day',
            preg_match('/按周|每周(的|分|统计|看)|周报|逐周/u', $text) === 1 => 'week',
            preg_match('/按季|季度|每季/u', $text) === 1 => 'quarter',
            preg_match('/按年|年度|每年(的|分|统计|看)|逐年/u', $text) === 1 => 'year',
            preg_match('/按月|月度|每月(的|分|统计|看)|每个月(的|分|统计|看)|月报|逐月|趋势/u', $text) === 1 => 'month',
            default => null,
        };
    }

    private static function window(string $text): ?int
    {
        if (preg_match('/(?:改成|改为|提前|)\s*([0-9一二两三四五六七八九十百]+)\s*天\s*(?:内|以内|之内|到期|前)/u', $text, $m) === 1
            || preg_match('/提前\s*([0-9一二两三四五六七八九十百]+)\s*天/u', $text, $m) === 1) {
            return self::number($m[1]);
        }

        if (preg_match('/([0-9一二两三四五六七八九十]+)\s*个月\s*(?:内|以内|之内)/u', $text, $m) === 1) {
            $n = self::number($m[1]);

            return $n === null ? null : $n * 30;
        }

        return null;
    }

    /** @return array{sort?: string, limit?: int} */
    private static function view(string $text): array
    {
        $out = [];

        if (preg_match('/(?:前|top\s*)([0-9一二两三四五六七八九十]+)\s*(?:名|个|位|家|项)?/iu', $text, $m) === 1 && preg_match('/前\s*[0-9一二两三四五六七八九十]+\s*天/u', $text) !== 1) {
            $n = self::number($m[1]);

            if ($n !== null && $n > 0 && $n <= 50) {
                $out['limit'] = $n;
                $out['sort'] = 'desc';
            }
        }

        if (preg_match('/从低到高|从少到多|升序|最少的排前|倒数/u', $text) === 1) {
            $out['sort'] = 'asc';
        } elseif (preg_match('/从高到低|从多到少|降序|最多的排前|排名|排行|排个?序/u', $text) === 1) {
            $out['sort'] = 'desc';
        }

        return $out;
    }

    /** 报表用的主日期：发现 / 发生 / 填报日期优先，没有就第一项日期 */
    public static function mainDate(array $fields, array $prefer = []): ?array
    {
        $dates = array_values(array_filter($fields, static fn (array $f): bool => in_array((string) ($f['type'] ?? ''), ['date_time', 'date', 'datetime'], true)));

        foreach ($dates as $d) {
            if (in_array((string) $d['code'], $prefer, true) && preg_match('/到期|有效期|期限|截止/u', (string) ($d['label'] ?? '')) !== 1) {
                return $d;
            }
        }

        foreach ($dates as $d) {
            if (preg_match('/发现|发生|检查|培训|填报|申请|登记|日期|时间/u', (string) ($d['label'] ?? '')) === 1 && preg_match('/到期|有效期|期限|截止|完成/u', (string) ($d['label'] ?? '')) !== 1) {
                return $d;
            }
        }

        return $dates[0] ?? null;
    }

    /** 阿拉伯数字或一百以内的中文数字 */
    public static function number(string $raw): ?int
    {
        $raw = trim($raw);

        if ($raw === '') {
            return null;
        }

        if (ctype_digit($raw)) {
            return (int) $raw;
        }

        $digits = ['零' => 0, '一' => 1, '二' => 2, '两' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '七' => 7, '八' => 8, '九' => 9];

        if (str_contains($raw, '百')) {
            [$h, $rest] = array_pad(explode('百', $raw, 2), 2, '');

            return ($digits[$h] ?? 1) * 100 + (self::number($rest) ?? 0);
        }

        if (str_contains($raw, '十')) {
            [$t, $u] = array_pad(explode('十', $raw, 2), 2, '');

            return ($t === '' ? 1 : ($digits[$t] ?? 0)) * 10 + ($u === '' ? 0 : ($digits[$u] ?? 0));
        }

        return $digits[$raw] ?? null;
    }
}
