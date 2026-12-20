<?php

namespace App\Modules\Discovery\Services;

use App\Modules\Pricing\Services\PricingEngine;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 离线打分（M3 §7，每晚 market:rank）：每个在售商品算各分项（0~1），按权重合成 base_score 存 mks_rank_scores；
 * 在线只加文本相关度与企业匹配。分项口径：
 *   热度   近 30 天安装数，按 14 天半衰期衰减求和，log 归一到全场最大值
 *   质量   安装成功率 × 7 日活跃率（样本 < 5 用先验 0.8 / 0.7，避免新品被 0 拖死）
 *   评价   贝叶斯平均 (C·m + Σ星) / (C + n)，C = 5，m = 全场均值；只算 counted 且已发布的评价
 *   伙伴   自营 = 1；伙伴按评分档位（S/A/B/C/D），拿不到时按总分 / 100，再拿不到给 0.6（不因 partner 不可用惩罚）
 *   新品   上架 90 天内线性衰减（M1 §6.4「新品 14 天加权」包含在内，14 天内为 1）
 *   惩罚   近 90 天退款行占比 × 0.5 + 强制下架史 0.1/次（封顶 0.3），乘惩罚系数
 */
final class Ranker
{
    private const BAND = ['S' => 1.0, 'A' => 0.85, 'B' => 0.7, 'C' => 0.5, 'D' => 0.3];

    public function __construct(private readonly DiscoverySettings $settings, private readonly PricingEngine $pricing) {}

    /** @return array{products:int} */
    public function run(): array
    {
        $w = $this->settings->weights();
        $now = Clock::now();
        $since30 = $now->subDays(30);
        $since90 = $now->subDays(90);
        $products = DB::table('mkt_products')->where('status', 'ON_SALE')->get(['id', 'owner_partner_id', 'first_listed_at', 'created_at']);
        if ($products->isEmpty()) {
            return ['products' => 0];
        }
        $ids = $products->pluck('id')->all();
        // 热度
        $decayed = [];
        foreach (DB::table('lic_installations')->whereIn('product_id', $ids)->where('installed_at', '>=', $since30)->whereIn('state', ['ACTIVE', 'PARTIAL'])->get(['product_id', 'installed_at']) as $i) {
            $age = max(0, $now->diffInDays(Clock::parse((string) $i->installed_at) ?? $now, true));
            $decayed[(int) $i->product_id] = ($decayed[(int) $i->product_id] ?? 0) + 0.5 ** ($age / 14);
        }
        $installs30 = DB::table('lic_installations')->whereIn('product_id', $ids)->where('installed_at', '>=', $since30)->groupBy('product_id')->selectRaw('product_id, count(*) as c')->pluck('c', 'product_id');
        $companies = DB::table('lic_installations')->whereIn('product_id', $ids)->whereIn('state', ['ACTIVE', 'PARTIAL'])->groupBy('product_id')->selectRaw('product_id, count(distinct company_id) as c')->pluck('c', 'product_id');
        $maxHeat = $decayed === [] ? 0 : log(1 + max($decayed));
        // 质量
        $inst = DB::table('lic_installations')->whereIn('product_id', $ids)->where('created_at', '>=', $since90)->groupBy('product_id', 'state')->selectRaw('product_id, state, count(*) as c')->get();
        $ok = [];
        $all = [];
        foreach ($inst as $x) {
            if (in_array($x->state, ['ACTIVE', 'PARTIAL', 'FAILED', 'ROLLED_BACK', 'UNINSTALLED'], true)) {
                $all[(int) $x->product_id] = ($all[(int) $x->product_id] ?? 0) + (int) $x->c;
                in_array($x->state, ['ACTIVE', 'UNINSTALLED'], true) && $ok[(int) $x->product_id] = ($ok[(int) $x->product_id] ?? 0) + (int) $x->c;
            }
        }
        $funnel = DB::table('mkr_funnel_events')->whereIn('product_id', $ids)->whereIn('stage', ['INSTALLED', 'ACTIVE7'])->where('created_at', '>=', $since90)
            ->groupBy('product_id', 'stage')->selectRaw('product_id, stage, count(*) as c')->get();
        $fi = [];
        foreach ($funnel as $x) {
            $fi[(int) $x->product_id][$x->stage] = (int) $x->c;
        }
        // 评价
        $rv = DB::table('mks_reviews')->whereIn('product_id', $ids)->where('status', 'PUBLISHED')->where('counted', true)->groupBy('product_id')
            ->selectRaw('product_id, count(*) as n, sum(stars) as s')->get()->keyBy('product_id');
        $globalN = (int) $rv->sum('n');
        $m = $globalN > 0 ? (float) $rv->sum('s') / $globalN : 4.0;
        // 惩罚
        $lines = DB::table('mkt_order_lines')->whereIn('product_id', $ids)->where('created_at', '>=', $since90)->whereNotIn('status', ['CREATED', 'CLOSED'])
            ->groupBy('product_id')->selectRaw("product_id, count(*) as n, sum(case when status in ('REFUNDED','PART_REFUNDED') then 1 else 0 end) as r")->get()->keyBy('product_id');
        $forced = DB::table('mkt_product_status_log')->whereIn('product_id', $ids)->where('to', 'FORCE_DELISTED')->groupBy('product_id')->selectRaw('product_id, count(*) as c')->pluck('c', 'product_id');

        $bands = [];
        foreach ($products as $p) {
            $pid = (int) $p->id;
            $heat = $maxHeat > 0 ? log(1 + ($decayed[$pid] ?? 0)) / $maxHeat : 0.0;
            $succ = ($all[$pid] ?? 0) >= 5 ? ($ok[$pid] ?? 0) / $all[$pid] : 0.8;
            $act = ($fi[$pid]['INSTALLED'] ?? 0) >= 5 ? min(1, ($fi[$pid]['ACTIVE7'] ?? 0) / $fi[$pid]['INSTALLED']) : 0.7;
            $quality = $succ * $act;
            $n = (int) ($rv[$pid]->n ?? 0);
            $bayes = $n > 0 ? (5 * $m + (float) $rv[$pid]->s) / (5 + $n) : null;
            $rating = (($bayes ?? $m) - 1) / 4;
            $owner = (int) $p->owner_partner_id;
            $partner = $owner === 0 ? 1.0 : ($bands[$owner] ??= $this->partnerScore($owner));
            $listed = Clock::parse((string) ($p->first_listed_at ?? $p->created_at)) ?? $now;
            $age = $now->diffInDays($listed, true);
            $fresh = $age <= DiscoverySettings::NEW_DAYS ? 1.0 : max(0.0, 1 - $age / 90);
            $ln = (int) ($lines[$pid]->n ?? 0);
            $refundRate = $ln >= 5 ? (int) $lines[$pid]->r / $ln : 0.0;
            $penalty = min(0.3, $refundRate * 0.5 + 0.1 * (int) ($forced[$pid] ?? 0)) * $w['penalty'];
            $base = $w['heat'] * $heat + $w['quality'] * $quality + $w['rating'] * $rating + $w['partner'] * $partner + $w['fresh'] * $fresh - $penalty;
            $row = ['heat' => round($heat, 4), 'quality' => round($quality, 4), 'rating' => round($rating, 4), 'partner' => round($partner, 4), 'freshness' => round($fresh, 4),
                'penalty' => round($penalty, 4), 'base_score' => round($base, 4), 'bayes_rating' => $bayes !== null ? round($bayes, 2) : null, 'rating_count' => $n,
                'installs_30d' => (int) ($installs30[$pid] ?? 0), 'install_companies' => (int) ($companies[$pid] ?? 0), 'computed_at' => now()];
            DB::table('mks_rank_scores')->updateOrInsert(['product_id' => $pid], $row);
        }
        DB::table('mks_rank_scores')->whereNotIn('product_id', $ids)->delete();

        return ['products' => count($ids)];
    }

    /** 评价变化后即时刷新该商品的星级（不等夜间任务，否则买家刚评完看不到） */
    public function refreshRating(int $productId): void
    {
        $agg = DB::table('mks_reviews')->where('product_id', $productId)->where('status', 'PUBLISHED')->where('counted', true)->selectRaw('count(*) as n, sum(stars) as s')->first();
        $all = DB::table('mks_reviews')->where('status', 'PUBLISHED')->where('counted', true)->selectRaw('count(*) as n, sum(stars) as s')->first();
        $m = (int) $all->n > 0 ? (float) $all->s / (int) $all->n : 4.0;
        $n = (int) $agg->n;
        $bayes = $n > 0 ? round((5 * $m + (float) $agg->s) / (5 + $n), 2) : null;
        $exists = DB::table('mks_rank_scores')->where('product_id', $productId)->exists();
        $exists ? DB::table('mks_rank_scores')->where('product_id', $productId)->update(['bayes_rating' => $bayes, 'rating_count' => $n])
            : DB::table('mks_rank_scores')->insert(['product_id' => $productId, 'bayes_rating' => $bayes, 'rating_count' => $n]);
    }

    private function partnerScore(int $subjectId): float
    {
        try {
            $d = $this->pricing->partnerDims($subjectId);
        } catch (Throwable) {
            return 0.6;
        }
        $band = strtoupper((string) ($d['score_band'] ?? ''));
        if (isset(self::BAND[$band])) {
            return self::BAND[$band];
        }

        return $d['score'] !== null ? max(0.0, min(1.0, (float) $d['score'] / 100)) : 0.6;
    }
}
