<?php

namespace App\Modules\Core\Support;

use App\Support\MarketException;

/**
 * 组合价硬线与分摊（14 §0 三条硬线 + M1 §2.3 + 契约 §7.4、K2）。纯计算，MB 的定价引擎也可以直接复用。
 *
 * 输入：$price 组合实收价（分）；$items[i] = {base_cents 子项现价×数量（限时折扣价优先，免费 = 0）, mode BY_LIST_PRICE|FIXED,
 *       fixed_cents?, floor_cents?}；$maxPct 组合折扣上限（默认 40）；$allowSubsidy 底价合计超过组合价时是否由平台补贴（策展 + 开关）
 * 输出：{alloc:[i => 分], subsidy:[i => 分], sum_base, discount_pct}
 * 硬线（违反抛定价阻断码，data = {field, allowed, trace}）：
 *   1. 组合价 < 子项现价合计（合计为 0 的全免费组合除外）                → PRICE_OUT_OF_RANGE
 *   2. (合计 − 组合价) / 合计 ≤ 上限                                    → BUNDLE_DISCOUNT_EXCEEDS_CAP
 *   3. 每个子项分摊 ≥ 底价；底价合计 > 组合价且不允许补贴                 → BUNDLE_BELOW_FLOOR
 * 分摊：FIXED 先占固定额；其余按现价占比向下取整，**尾差归最后一个子项**（契约 §7.4）；跌破底价的抬到底价，剩余重新按占比分（最多 N 轮）。
 */
final class BundleAllocator
{
    public static function allocate(int $price, array $items, int $maxPct = 40, bool $allowSubsidy = false, bool $checkCap = true): array
    {
        $n = count($items);
        if ($n === 0) {
            throw MarketException::validation(['items' => ['组合至少要有一个子项']]);
        }
        $sumBase = array_sum(array_map(fn ($it) => max(0, (int) ($it['base_cents'] ?? 0)), $items));
        $trace = ['sum_base' => $sumBase, 'price' => $price, 'max_pct' => $maxPct];
        if ($checkCap && $sumBase > 0) {
            if ($price >= $sumBase) {
                throw MarketException::pricing('PRICE_OUT_OF_RANGE', '组合价必须低于子项单买合计 ¥'.number_format($sumBase / 100, 2), 'bundle_price_cents', ['lt' => $sumBase], $trace);
            }
            if (($sumBase - $price) * 100 > $maxPct * $sumBase) {
                $min = (int) ceil($sumBase * (100 - $maxPct) / 100);
                throw MarketException::pricing('BUNDLE_DISCOUNT_EXCEEDS_CAP', '组合折扣不能超过 '.$maxPct.'%，组合价至少要 ¥'.number_format($min / 100, 2), 'bundle_price_cents', ['gte' => $min], $trace);
            }
        }
        $floors = array_map(fn ($it) => (int) (($it['mode'] ?? 'BY_LIST_PRICE') === 'FIXED' ? ($it['fixed_cents'] ?? 0) : ($it['floor_cents'] ?? 0)), $items);
        $sumFloor = array_sum($floors);
        $subsidy = array_fill(0, $n, 0);
        if ($sumFloor > $price) {
            if (! $allowSubsidy) {
                throw MarketException::pricing('BUNDLE_BELOW_FLOOR', '组合价低于各子项底价合计，组合价至少要 ¥'.number_format($sumFloor / 100, 2), 'bundle_price_cents', ['gte' => $sumFloor], $trace + ['sum_floor' => $sumFloor]);
            }
            // 策展补贴（M1 §2.3）：各子项按底价分摊，差额按底价占比记平台补贴，尾差归最后一个
            $gap = $sumFloor - $price;
            $left = $gap;
            foreach ($floors as $i => $f) {
                $s = $i === $n - 1 ? $left : intdiv($gap * $f, max(1, $sumFloor));
                $subsidy[$i] = $s;
                $left -= $s;
            }

            return ['alloc' => array_values($floors), 'subsidy' => $subsidy, 'sum_base' => $sumBase, 'discount_pct' => $sumBase > 0 ? round(($sumBase - $price) * 100 / $sumBase, 2) : 0.0];
        }

        $alloc = array_fill(0, $n, 0);
        $fixedIdx = [];
        $free = [];
        foreach ($items as $i => $it) {
            if (($it['mode'] ?? 'BY_LIST_PRICE') === 'FIXED') {
                $alloc[$i] = (int) ($it['fixed_cents'] ?? 0);
                $fixedIdx[] = $i;
            } else {
                $free[] = $i;
            }
        }
        $remain = $price - array_sum($alloc);
        if ($remain < 0) {
            throw MarketException::pricing('BUNDLE_BELOW_FLOOR', '固定分摊额合计超过组合价', 'alloc_fixed_cents', ['lte' => $price], $trace);
        }
        if ($free === []) {
            // 全固定：尾差归最后一个子项
            $alloc[$n - 1] += $remain;

            return ['alloc' => $alloc, 'subsidy' => $subsidy, 'sum_base' => $sumBase, 'discount_pct' => $sumBase > 0 ? round(($sumBase - $price) * 100 / $sumBase, 2) : 0.0];
        }
        $pinned = [];
        for ($round = 0; $round <= $n; $round++) {
            $open = array_values(array_diff($free, $pinned));
            $pool = $remain - array_sum(array_map(fn ($i) => $alloc[$i], $pinned));
            $baseOpen = array_sum(array_map(fn ($i) => max(0, (int) ($items[$i]['base_cents'] ?? 0)), $open));
            $left = $pool;
            $lastOpen = end($open);
            foreach ($open as $i) {
                $share = $baseOpen > 0 ? intdiv($pool * max(0, (int) ($items[$i]['base_cents'] ?? 0)), $baseOpen) : intdiv($pool, max(1, count($open)));
                if ($i === $lastOpen) {
                    $share = $left;
                }
                $alloc[$i] = $share;
                $left -= $share;
            }
            $broke = false;
            foreach ($open as $i) {
                if ($alloc[$i] < $floors[$i]) {
                    $alloc[$i] = $floors[$i];
                    $pinned[] = $i;
                    $broke = true;
                }
            }
            if (! $broke) {
                break;
            }
        }
        // 浮点之外的保险：合计必须等于组合价，差额给最后一个子项
        $alloc[$n - 1] += $price - array_sum($alloc);
        foreach ($alloc as $i => $a) {
            if ($a < $floors[$i] || $a < 0) {
                throw MarketException::pricing('BUNDLE_BELOW_FLOOR', '组合价不足以满足各子项底价', 'bundle_price_cents', ['gte' => $sumFloor], $trace);
            }
        }

        return ['alloc' => $alloc, 'subsidy' => $subsidy, 'sum_base' => $sumBase, 'discount_pct' => $sumBase > 0 ? round(($sumBase - $price) * 100 / $sumBase, 2) : 0.0];
    }
}
