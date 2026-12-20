<?php

namespace App\Domain\Generation\DemoData;

use DateTimeImmutable;

/**
 * 演示数据「让看板好看」的那一步（W2）：模型编的行到手后，确定性地整理报表要用的几列。
 *
 * 模型编的数常见毛病：同一个下拉全填同一个值（饼图就一块）、日期全挤在同一个月（趋势图一个点）、
 * 到期日全在半年后（到期预警一条没有）、状态全是「已闭环」（闭环率 100%，超期率 0）。
 * 这里只动这几类列，其余照模型给的；种子取表单 key，同一张表单每次整理结果一样（测试可复现）。
 *
 * 只作用于演示数据（DemoDataService::rows → 网关写进 ai_demo_instances 账本的那批），不碰客户真实数据。
 */
final class DemoDataShaper
{
    private const DATE_TYPES = ['date_time', 'date', 'datetime'];

    private const DUE = '/到期|有效期|复审|下次|届满|截止|期限|计划完成|要求完成|整改期限/u';

    private const BUSINESS_DATE = '/发现|发生|登记|日期|时间|申请|培训|检查|报修|下单/u';

    private const LATER = '/完成|完工|办结|闭环|验收|关闭|结束|处理/u';

    /** 状态里「办完了」的值 */
    private const DONE = ['已闭环', '已完成', '已关闭', '已办结', '验收通过', '已整改', '已处理', '有效', '合格', '通过'];

    /** 状态里「出问题」的值 */
    private const BAD = ['超期', '逾期', '延期', '过期', '待复审', '不合格', '未通过'];

    /**
     * @param  array<string, mixed>  $form  DemoDataPlan 里的一张表单（带 report_fields）
     * @param  list<array{values: array<string, mixed>, subforms: array}>  $rows
     * @return list<array{values: array<string, mixed>, subforms: array}>
     */
    public static function shape(array $form, array $rows, DateTimeImmutable $today): array
    {
        $n = count($rows);

        if ($n < 3) {
            return $rows;
        }

        $report = array_flip(array_map('strval', (array) ($form['report_fields'] ?? [])));
        $seed = crc32((string) ($form['key'] ?? ''));
        $fields = array_values(array_filter((array) ($form['fields'] ?? []), 'is_array'));

        $mainDate = null;

        foreach ($fields as $f) {
            if (in_array((string) ($f['type'] ?? ''), self::DATE_TYPES, true) && preg_match(self::DUE, (string) ($f['label'] ?? '')) !== 1
                && preg_match(self::LATER, (string) ($f['label'] ?? '')) !== 1 && preg_match(self::BUSINESS_DATE, (string) ($f['label'] ?? '')) === 1) {
                $mainDate = $f;
                break;
            }
        }

        // ---- 业务日期：散到最近 6 个月，越近的月份越多（趋势图往上走）；同一行其它日期跟着平移，前后关系不变 ----
        if ($mainDate !== null) {
            $rows = self::spreadDates($rows, $fields, (string) $mainDate['code'], (string) ($mainDate['format'] ?? 'YYYY-MM-DD'), $today, $seed);
        }

        // ---- 到期日：约 1/5 已过期、1/3 在 30 天内到期，其余在 1~6 个月后 ----
        foreach ($fields as $f) {
            if (in_array((string) ($f['type'] ?? ''), self::DATE_TYPES, true) && preg_match(self::DUE, (string) ($f['label'] ?? '')) === 1
                && (isset($report[(string) $f['code']]) || preg_match('/到期|有效期|复审/u', (string) $f['label']) === 1)) {
                $rows = self::spreadDue($rows, (string) $f['code'], (string) ($f['format'] ?? 'YYYY-MM-DD'), $today, $seed);
            }
        }

        // ---- 下拉：报表按它分组的，至少 3 种值（选项够的话），常见的多、少见的少 ----
        foreach ($fields as $f) {
            $type = (string) ($f['type'] ?? '');
            $options = array_values(array_filter(array_map('strval', (array) ($f['options'] ?? []))));

            if (! in_array($type, ['select', 'radio'], true) || count($options) < 2) {
                continue;
            }

            $isStatus = preg_match('/状态|结果|结论/u', (string) ($f['label'] ?? '')) === 1;

            if (! isset($report[(string) $f['code']]) && ! $isStatus) {
                continue;
            }

            $rows = $isStatus
                ? self::spreadStatus($rows, (string) $f['code'], $options, $seed)
                : self::spreadOptions($rows, (string) $f['code'], $options, $seed);
        }

        return $rows;
    }

    /** 同一列的值只有一两种时重排：第 1 个选项约一半，往后依次减少 */
    private static function spreadOptions(array $rows, string $code, array $options, int $seed): array
    {
        $n = count($rows);
        $present = array_unique(array_filter(array_map(static fn (array $r): string => (string) ($r['values'][$code] ?? ''), $rows)));
        $want = min(count($options), $n >= 6 ? 3 : 2);

        if (count($present) >= $want) {
            return $rows;
        }

        // 权重 5:3:2:1…，按行号确定性分配
        $weights = [];

        foreach (array_slice($options, 0, 5) as $i => $o) {
            $weights[$o] = max(1, 5 - 2 * $i);
        }

        $plan = self::allocate($weights, $n);
        $plan = self::rotate($plan, $seed);

        foreach ($rows as $i => $row) {
            $rows[$i]['values'][$code] = $plan[$i];
        }

        return $rows;
    }

    /** 状态：大约 55% 办完了、30% 在办、15% 出问题（超期 / 过期），有这些选项才分 */
    private static function spreadStatus(array $rows, string $code, array $options, int $seed): array
    {
        $n = count($rows);
        $present = array_count_values(array_filter(array_map(static fn (array $r): string => (string) ($r['values'][$code] ?? ''), $rows)));
        arsort($present);

        // 已经有 3 种以上、且最多的那种不超过七成：模型分得挺好，不动
        if (count($present) >= min(3, count($options)) && (reset($present) ?: 0) <= 0.7 * $n) {
            return $rows;
        }

        $done = array_values(array_filter($options, static fn (string $o): bool => in_array($o, self::DONE, true)));
        $bad = array_values(array_filter($options, static fn (string $o): bool => self::hasAny($o, self::BAD) && preg_match('/^(未|不|非|没)超/u', $o) !== 1));
        $doing = array_values(array_diff($options, $done, $bad));
        $weights = [];

        foreach ([[$done, 11], [$doing, 6], [$bad, 3]] as [$group, $w]) {
            foreach ($group as $i => $o) {
                $weights[$o] = max(1, intdiv($w, $i + 1));
            }
        }

        $plan = self::rotate(self::allocate($weights, $n), $seed);

        foreach ($rows as $i => $row) {
            $rows[$i]['values'][$code] = $plan[$i];
        }

        return $rows;
    }

    /** 业务日期挤在一两个月里时，散到最近 6 个月（近的多），同一行的其它日期同步平移 */
    private static function spreadDates(array $rows, array $fields, string $code, string $format, DateTimeImmutable $today, int $seed): array
    {
        $months = [];

        foreach ($rows as $r) {
            $d = self::parse($r['values'][$code] ?? null);

            if ($d !== null) {
                $months[$d->format('Y-m')] = true;
            }
        }

        if (count($months) >= min(4, count($rows))) {
            return $rows;
        }

        $n = count($rows);
        // 0 = 本月；权重越近越大：5 个月前 1，本月 6
        $weights = [];

        for ($m = 5; $m >= 0; $m--) {
            $weights[(string) $m] = 6 - $m;
        }

        $plan = self::rotate(self::allocate($weights, $n), $seed);
        $dates = array_values(array_filter($fields, static fn (array $f): bool => in_array((string) ($f['type'] ?? ''), self::DATE_TYPES, true)));

        foreach ($rows as $i => $row) {
            $old = self::parse($row['values'][$code] ?? null);
            $back = (int) $plan[$i];
            $day = 1 + (($seed >> 3) + $i * 7) % 27;
            $base = $today->modify('first day of this month')->modify('-'.$back.' month');
            $new = $base->setDate((int) $base->format('Y'), (int) $base->format('m'), min($day, (int) $base->format('t')));

            if ($new > $today) {
                $new = $today->modify('-'.($i % 3).' day');
            }

            $shift = $old === null ? 0 : (int) round(($new->getTimestamp() - $old->getTimestamp()) / 86400);
            $rows[$i]['values'][$code] = self::format($new, $format);

            // 同一行别的日期（到期日除外，下面单独散）跟着平移，前后顺序不乱
            foreach ($dates as $f) {
                $other = (string) $f['code'];

                if ($other === $code || $shift === 0 || preg_match(self::DUE, (string) ($f['label'] ?? '')) === 1) {
                    continue;
                }

                $d = self::parse($row['values'][$other] ?? null);

                if ($d !== null) {
                    $moved = $d->modify(($shift >= 0 ? '+' : '').$shift.' day');
                    $rows[$i]['values'][$other] = self::format($moved > $today ? $today : $moved, (string) ($f['format'] ?? 'YYYY-MM-DD'));
                }
            }
        }

        return $rows;
    }

    /** 到期日：没有已过期、或没有 30 天内到期的，就重排一部分 */
    private static function spreadDue(array $rows, string $code, string $format, DateTimeImmutable $today, int $seed): array
    {
        $expired = 0;
        $soon = 0;

        foreach ($rows as $r) {
            $d = self::parse($r['values'][$code] ?? null);

            if ($d === null) {
                continue;
            }

            $days = (int) floor(($d->getTimestamp() - $today->getTimestamp()) / 86400);
            $expired += $days < 0 ? 1 : 0;
            $soon += $days >= 0 && $days <= 30 ? 1 : 0;
        }

        if ($expired >= 1 && $soon >= 1) {
            return $rows;
        }

        $n = count($rows);
        $plan = self::rotate(self::allocate(['expired' => 1, 'soon' => 2, 'later' => 3], $n), $seed);

        foreach ($rows as $i => $row) {
            $offset = match ($plan[$i]) {
                'expired' => -(3 + ($i * 11 + $seed) % 40),
                'soon' => 2 + ($i * 7 + $seed) % 28,
                default => 35 + ($i * 23 + $seed) % 150,
            };
            $rows[$i]['values'][$code] = self::format($today->modify(($offset >= 0 ? '+' : '').$offset.' day'), $format);
        }

        return $rows;
    }

    /**
     * 按权重把 n 个名额分出去（最大余数法），每个权重 > 0 的至少 1 个（名额够的话）。
     *
     * @param  array<string, int>  $weights
     * @return list<string>
     */
    private static function allocate(array $weights, int $n): array
    {
        $weights = array_filter($weights, static fn (int $w): bool => $w > 0);
        $total = array_sum($weights);

        if ($total <= 0 || $n <= 0) {
            return [];
        }

        $counts = [];
        $rest = [];

        foreach ($weights as $k => $w) {
            $exact = $n * $w / $total;
            $counts[$k] = (int) floor($exact);
            $rest[$k] = $exact - $counts[$k];
        }

        arsort($rest);

        foreach (array_keys($rest) as $k) {
            if (array_sum($counts) >= $n) {
                break;
            }
            $counts[$k]++;
        }

        // 每种至少 1 个：从最多的那种匀
        foreach ($counts as $k => $c) {
            if ($c === 0 && $n >= count($counts)) {
                arsort($counts);
                $top = array_key_first($counts);

                if ($counts[$top] > 1) {
                    $counts[$top]--;
                    $counts[$k] = 1;
                }
            }
        }

        $out = [];

        foreach ($counts as $k => $c) {
            for ($i = 0; $i < $c; $i++) {
                $out[] = (string) $k;
            }
        }

        return $out;
    }

    /** 确定性打散：按种子做一个 Fisher–Yates（线性同余），同一张表单每次一样 */
    private static function rotate(array $plan, int $seed): array
    {
        $state = $seed & 0x7FFFFFFF;

        for ($i = count($plan) - 1; $i > 0; $i--) {
            $state = ($state * 1103515245 + 12345) & 0x7FFFFFFF;
            $j = $state % ($i + 1);
            [$plan[$i], $plan[$j]] = [$plan[$j], $plan[$i]];
        }

        return $plan;
    }

    private static function parse(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return new DateTimeImmutable(substr(trim($value), 0, 19));
        } catch (\Exception) {
            return null;
        }
    }

    private static function format(DateTimeImmutable $d, string $format): string
    {
        return str_contains($format, 'HH') ? $d->format('Y-m-d H:i'.(str_contains($format, 'ss') ? ':s' : '')) : $d->format('Y-m-d');
    }

    private static function hasAny(string $text, array $words): bool
    {
        foreach ($words as $w) {
            if (mb_strpos($text, $w) !== false) {
                return true;
            }
        }

        return false;
    }
}
