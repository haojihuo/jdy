<?php

namespace App\Insight\Tools;

/**
 * 把「今天 / 本周 / 上个月 / 最近 7 天 / 10 月 / 第三季度 / 2026-10-01 到 2026-10-15」翻成绝对日期区间。
 *
 * 模型自己算日期经常错（尤其周一到周日、季度边界），所以给它一个确定性工具；
 * 同时顺手返回「上一期」区间，环比不用再算一遍。时区固定 Asia/Shanghai，与平台一致。
 */
final class TimeResolver
{
    private const TZ = 'Asia/Shanghai';

    /**
     * @return array{
     *   phrase: string, start: string, end: string, granularity: string, label: string,
     *   previous: array{start: string, end: string, label: string},
     *   same_period_last_year: array{start: string, end: string, label: string},
     *   today: string, now: string
     * }
     */
    public function resolve(string $phrase, ?\DateTimeImmutable $now = null): array
    {
        $tz = new \DateTimeZone(self::TZ);
        $now = ($now ?? new \DateTimeImmutable('now', $tz))->setTimezone($tz);
        $today = $now->setTime(0, 0);
        $p = $this->normalize($phrase);

        [$start, $end, $granularity, $label] = $this->match($p, $today);

        $days = (int) $start->diff($end)->days + 1;
        $prevStart = match ($granularity) {
            'month' => $start->modify('-1 month'),
            'quarter' => $start->modify('-3 months'),
            'year' => $start->modify('-1 year'),
            default => $start->modify('-'.$days.' days'),
        };
        $prevEnd = match ($granularity) {
            'month' => $prevStart->modify('last day of this month'),
            'quarter' => $prevStart->modify('+3 months')->modify('-1 day'),
            'year' => $prevStart->modify('+1 year')->modify('-1 day'),
            default => $start->modify('-1 day'),
        };

        return [
            'phrase' => $phrase,
            'start' => $start->format('Y-m-d'),
            'end' => $end->format('Y-m-d'),
            'granularity' => $granularity,
            'label' => $label,
            'previous' => [
                'start' => $prevStart->format('Y-m-d'),
                'end' => $prevEnd->format('Y-m-d'),
                'label' => '上一期（'.$prevStart->format('Y-m-d').' ~ '.$prevEnd->format('Y-m-d').'）',
            ],
            'same_period_last_year' => [
                'start' => $start->modify('-1 year')->format('Y-m-d'),
                'end' => $end->modify('-1 year')->format('Y-m-d'),
                'label' => '去年同期',
            ],
            'today' => $today->format('Y-m-d'),
            'now' => $now->format('Y-m-d H:i'),
        ];
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: string, 3: string} */
    private function match(string $p, \DateTimeImmutable $today): array
    {
        // 绝对区间 2026-10-01 ~ 2026-10-15 / 2026/10/1 到 2026/10/15
        if (preg_match('/(\d{4})[-\/.年](\d{1,2})[-\/.月](\d{1,2})日?\s*(?:~|-|到|至|—|–)\s*(\d{4})[-\/.年](\d{1,2})[-\/.月](\d{1,2})/u', $p, $m)) {
            $s = $this->date((int) $m[1], (int) $m[2], (int) $m[3]);
            $e = $this->date((int) $m[4], (int) $m[5], (int) $m[6]);
            if ($e < $s) {
                [$s, $e] = [$e, $s];
            }

            return [$s, $e, 'day', $s->format('Y-m-d').' ~ '.$e->format('Y-m-d')];
        }

        // 单个日期
        if (preg_match('/^(\d{4})[-\/.年](\d{1,2})[-\/.月](\d{1,2})日?$/u', $p, $m)) {
            $d = $this->date((int) $m[1], (int) $m[2], (int) $m[3]);

            return [$d, $d, 'day', $d->format('Y-m-d')];
        }

        // 月份：2026-10 / 2026年10月 / 10月
        if (preg_match('/^(?:(\d{4})[-\/.年])?(\d{1,2})月?$/u', $p, $m) && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
            $year = $m[1] !== '' ? (int) $m[1] : (int) $today->format('Y');
            $month = (int) $m[2];
            // 没写年份且月份在未来 → 取去年
            if ($m[1] === '' && $month > (int) $today->format('n')) {
                $year--;
            }
            $s = $this->date($year, $month, 1);

            return [$s, $s->modify('last day of this month'), 'month', $s->format('Y年n月')];
        }

        // 季度
        if (preg_match('/^(?:(\d{4})年?)?(?:第?([一二三四1234])季度?|q([1-4]))$/u', $p, $m)) {
            $year = ($m[1] ?? '') !== '' ? (int) $m[1] : (int) $today->format('Y');
            $q = $this->cn((string) (($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? '1')));
            $s = $this->date($year, ($q - 1) * 3 + 1, 1);

            return [$s, $s->modify('+3 months')->modify('-1 day'), 'quarter', $year.'年Q'.$q];
        }

        // 年份
        if (preg_match('/^(\d{4})年?$/u', $p, $m)) {
            $s = $this->date((int) $m[1], 1, 1);

            return [$s, $this->date((int) $m[1], 12, 31), 'year', $m[1].'年'];
        }

        // 最近 N 天 / 近 N 周 / 近 N 个月
        if (preg_match('/^(?:最近|近|过去|前)\s*([一二三四五六七八九十两\d]+)\s*(天|日|周|星期|个?月|年)(?:内|以来)?$/u', $p, $m)) {
            $n = $this->cn($m[1]);
            $unit = $m[2];
            $end = $today;
            $start = match (true) {
                in_array($unit, ['天', '日'], true) => $today->modify('-'.($n - 1).' days'),
                in_array($unit, ['周', '星期'], true) => $today->modify('-'.($n * 7 - 1).' days'),
                str_contains($unit, '月') => $today->modify('-'.$n.' months')->modify('+1 day'),
                default => $today->modify('-'.$n.' years')->modify('+1 day'),
            };

            return [$start, $end, 'day', '最近'.$n.$unit.'（'.$start->format('Y-m-d').' ~ '.$end->format('Y-m-d').'）'];
        }

        $monday = $today->modify('monday this week');

        return match (true) {
            $p === '' || in_array($p, ['今天', '今日', 'today', '当天', '今'], true) => [$today, $today, 'day', '今天 '.$today->format('Y-m-d')],
            in_array($p, ['昨天', '昨日', 'yesterday'], true) => [$today->modify('-1 day'), $today->modify('-1 day'), 'day', '昨天 '.$today->modify('-1 day')->format('Y-m-d')],
            in_array($p, ['前天'], true) => [$today->modify('-2 day'), $today->modify('-2 day'), 'day', '前天 '.$today->modify('-2 day')->format('Y-m-d')],
            in_array($p, ['本周', '这周', '这个星期', '这星期', '本星期', 'this week', '当周'], true) => [$monday, $monday->modify('+6 days'), 'week', '本周（'.$monday->format('m-d').' ~ '.$monday->modify('+6 days')->format('m-d').'）'],
            in_array($p, ['上周', '上个星期', '上星期', 'last week'], true) => [$monday->modify('-7 days'), $monday->modify('-1 day'), 'week', '上周（'.$monday->modify('-7 days')->format('m-d').' ~ '.$monday->modify('-1 day')->format('m-d').'）'],
            in_array($p, ['本月', '这个月', '当月', 'this month', '月初至今', '本月至今'], true) => [$today->modify('first day of this month'), $today->modify('last day of this month'), 'month', '本月 '.$today->format('Y年n月')],
            in_array($p, ['上月', '上个月', 'last month'], true) => [$today->modify('first day of last month'), $today->modify('last day of last month'), 'month', '上月 '.$today->modify('first day of last month')->format('Y年n月')],
            in_array($p, ['本季度', '这个季度', '本季', 'this quarter'], true) => $this->quarter($today, 0),
            in_array($p, ['上季度', '上个季度', '上季', 'last quarter'], true) => $this->quarter($today, -1),
            in_array($p, ['今年', '本年', '本年度', 'this year', '年初至今'], true) => [$today->modify('first day of january this year'), $today->modify('last day of december this year'), 'year', '今年 '.$today->format('Y').'年'],
            in_array($p, ['去年', '上年', 'last year'], true) => [$today->modify('first day of january last year'), $today->modify('last day of december last year'), 'year', '去年 '.$today->modify('-1 year')->format('Y').'年'],
            in_array($p, ['明天', 'tomorrow'], true) => [$today->modify('+1 day'), $today->modify('+1 day'), 'day', '明天 '.$today->modify('+1 day')->format('Y-m-d')],
            in_array($p, ['全部', '所有', '累计', '至今', '历史', 'all'], true) => [$this->date(2000, 1, 1), $today, 'all', '全部历史'],
            default => [$today, $today, 'day', '今天 '.$today->format('Y-m-d').'（未识别「'.$p.'」，按今天处理）'],
        };
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: string, 3: string} */
    private function quarter(\DateTimeImmutable $today, int $offset): array
    {
        $q = intdiv((int) $today->format('n') + 2, 3) + $offset;
        $year = (int) $today->format('Y');
        if ($q <= 0) {
            $q += 4;
            $year--;
        }
        $s = $this->date($year, ($q - 1) * 3 + 1, 1);

        return [$s, $s->modify('+3 months')->modify('-1 day'), 'quarter', $year.'年Q'.$q];
    }

    private function date(int $y, int $m, int $d): \DateTimeImmutable
    {
        $m = max(1, min(12, $m));
        $base = new \DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m), new \DateTimeZone(self::TZ));
        $d = max(1, min((int) $base->format('t'), $d));

        return $base->setDate($y, $m, $d);
    }

    private function normalize(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
        $s = str_replace(['的', '份', '里', '内数据', '数据'], '', $s);

        return trim($s);
    }

    private function cn(string $s): int
    {
        if (ctype_digit($s)) {
            return (int) $s;
        }
        $map = ['一' => 1, '两' => 2, '二' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '七' => 7, '八' => 8, '九' => 9, '十' => 10];
        if (isset($map[$s])) {
            return $map[$s];
        }
        // 十五 / 二十 / 三十
        if (preg_match('/^([一二三四五六七八九])?十([一二三四五六七八九])?$/u', $s, $m)) {
            return ($m[1] !== '' ? $map[$m[1]] : 1) * 10 + (($m[2] ?? '') !== '' ? $map[$m[2]] : 0);
        }

        return 1;
    }
}
