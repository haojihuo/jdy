<?php

namespace App\Modules\Reports\Services;

use App\Modules\Core\Services\Outbox;
use App\Support\Clock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * 市场报表（M1 §7，一期基础）。
 *   track(stage, company, product, dedupeKey)  漏斗埋点：EXPOSE（MB 发现页调）/ DETAIL（详情）/ ORDER / PAY / INSTALLED / ACTIVE7；dedupeKey 唯一
 *   aggregate(day)  每天凌晨汇总到 mkr_daily_stats（GMV、订单、客单价、退款、安装成功率、组合占比、凑单抵扣）；
 *                   同时按伙伴投评分事件 market.refund_rate / market.install.failed_rate（M2 评分，经 Outbox）
 *   overview / funnel / ranking  平台报表接口直接读
 */
final class Reports
{
    public const STAGES = ['EXPOSE', 'DETAIL', 'ORDER', 'PAY', 'INSTALLED', 'ACTIVE7'];

    public function __construct(private readonly Outbox $outbox) {}

    public function track(string $stage, int $companyId, int $productId, ?string $dedupeKey = null): void
    {
        if (! in_array($stage, self::STAGES, true)) {
            return;
        }
        try {
            DB::table('mkr_funnel_events')->insert(['stage' => $stage, 'company_id' => $companyId, 'product_id' => $productId, 'day' => Clock::today(),
                'dedupe_key' => $dedupeKey !== null ? mb_substr($stage.':'.$dedupeKey, 0, 128) : null, 'created_at' => now()]);
        } catch (QueryException) {
            // 重复埋点忽略
        }
    }

    public function aggregate(string $day): array
    {
        $from = $day.' 00:00:00';
        $to = $day.' 23:59:59';
        $paid = DB::table('mkt_orders')->whereBetween('paid_at', [$from, $to]);
        $m = [
            'gmv_cents' => (int) (clone $paid)->sum('paid_cents'),
            'orders_paid' => (clone $paid)->count(),
            'orders_created' => DB::table('mkt_orders')->whereBetween('created_at', [$from, $to])->count(),
            'refund_cents' => (int) DB::table('mkt_refunds')->where('status', 'SUCCESS')->whereBetween('updated_at', [$from, $to])->sum('amount_cents'),
            'owned_deduct_cents' => (int) (clone $paid)->sum('owned_deduct_cents'),
            'bundle_cents' => (int) DB::table('mkt_order_lines as l')->join('mkt_orders as o', 'o.id', '=', 'l.order_id')->whereBetween('o.paid_at', [$from, $to])->whereNotNull('l.bundle_group')->sum('l.pay_cents'),
            'install_succeeded' => DB::table('lic_tasks')->whereIn('task_type', ['install', 'bundle_install'])->where('status', 'DONE')->whereBetween('updated_at', [$from, $to])->count(),
            'install_failed' => DB::table('lic_tasks')->whereIn('task_type', ['install', 'bundle_install'])->where('status', 'FAILED')->whereBetween('updated_at', [$from, $to])->count(),
        ];
        $m['avg_order_cents'] = $m['orders_paid'] > 0 ? intdiv($m['gmv_cents'], $m['orders_paid']) : 0;
        foreach (DB::table('mka_after_sales')->whereBetween('created_at', [$from, $to])->selectRaw('kind, count(*) c')->groupBy('kind')->get() as $r) {
            $m['aftersale:'.$r->kind] = (int) $r->c;
        }
        foreach (DB::table('mkr_funnel_events')->where('day', $day)->selectRaw('stage, count(*) c')->groupBy('stage')->get() as $r) {
            $m['funnel:'.$r->stage] = (int) $r->c;
        }
        foreach ($m as $k => $v) {
            [$metric, $dim] = str_contains($k, ':') ? explode(':', $k, 2) : [$k, ''];
            DB::table('mkr_daily_stats')->updateOrInsert(['day' => $day, 'metric' => $metric, 'dim' => $dim], ['value' => $v, 'updated_at' => now(), 'created_at' => now()]);
        }
        // 伙伴维度：按商品主人汇总并投评分事件（近 30 天滚动）
        $since = Clock::parse($from)->subDays(29)->format('Y-m-d H:i:s');
        $sold = DB::table('mkt_order_lines as l')->join('mkt_orders as o', 'o.id', '=', 'l.order_id')->where('l.owner_partner_id', '>', 0)->whereBetween('o.paid_at', [$since, $to])
            ->selectRaw('l.owner_partner_id p, count(*) n, sum(case when l.refunded_cents > 0 then 1 else 0 end) r, sum(l.pay_cents) amt')->groupBy('l.owner_partner_id')->get();
        foreach ($sold as $s) {
            DB::table('mkr_daily_stats')->updateOrInsert(['day' => $day, 'metric' => 'partner_gmv_30d', 'dim' => (string) $s->p], ['value' => (int) $s->amt, 'updated_at' => now(), 'created_at' => now()]);
            $this->partnerEvent('market.refund_rate', $day, (int) $s->p, ['lines' => (int) $s->n, 'refunded_lines' => (int) $s->r, 'rate_bp' => $s->n > 0 ? intdiv((int) $s->r * 10000, (int) $s->n) : 0]);
        }
        $inst = DB::table('lic_tasks as t')->join('lic_licenses as l', 'l.id', '=', 't.license_id')->join('mkt_products as p', 'p.id', '=', 'l.product_id')
            ->where('p.owner_partner_id', '>', 0)->whereIn('t.task_type', ['install', 'bundle_install'])->whereIn('t.status', ['DONE', 'FAILED'])->whereBetween('t.updated_at', [$since, $to])
            ->selectRaw("p.owner_partner_id p, count(*) n, sum(case when t.status = 'FAILED' then 1 else 0 end) f")->groupBy('p.owner_partner_id')->get();
        foreach ($inst as $s) {
            $this->partnerEvent('market.install.failed_rate', $day, (int) $s->p, ['tasks' => (int) $s->n, 'failed' => (int) $s->f, 'rate_bp' => $s->n > 0 ? intdiv((int) $s->f * 10000, (int) $s->n) : 0]);
        }

        return $m;
    }

    public function overview(string $from, string $to): array
    {
        $rows = DB::table('mkr_daily_stats')->whereBetween('day', [$from, $to])->where('dim', '')->selectRaw('metric, sum(value) v')->groupBy('metric')->pluck('v', 'metric');
        $out = [];
        foreach ($rows as $k => $v) {
            $out[$k] = (int) $v;
        }
        $out['avg_order_cents'] = ($out['orders_paid'] ?? 0) > 0 ? intdiv($out['gmv_cents'] ?? 0, $out['orders_paid']) : 0;
        $out['refund_rate_bp'] = ($out['gmv_cents'] ?? 0) > 0 ? intdiv(($out['refund_cents'] ?? 0) * 10000, $out['gmv_cents']) : 0;
        $done = ($out['install_succeeded'] ?? 0) + ($out['install_failed'] ?? 0);
        $out['install_success_bp'] = $done > 0 ? intdiv(($out['install_succeeded'] ?? 0) * 10000, $done) : 0;
        $out['bundle_share_bp'] = ($out['gmv_cents'] ?? 0) > 0 ? intdiv(($out['bundle_cents'] ?? 0) * 10000, $out['gmv_cents']) : 0;

        return ['from' => $from, 'to' => $to, 'metrics' => $out, 'daily' => DB::table('mkr_daily_stats')->whereBetween('day', [$from, $to])->where('dim', '')
            ->whereIn('metric', ['gmv_cents', 'orders_paid', 'refund_cents'])->orderBy('day')->get(['day', 'metric', 'value'])->all()];
    }

    public function funnel(string $from, string $to, ?int $productId = null): array
    {
        $q = DB::table('mkr_funnel_events')->whereBetween('day', [$from, $to]);
        $productId && $q->where('product_id', $productId);
        $c = $q->selectRaw('stage, count(*) c')->groupBy('stage')->pluck('c', 'stage');

        return array_map(fn ($s) => ['stage' => $s, 'count' => (int) ($c[$s] ?? 0)], self::STAGES);
    }

    /** 排行：dim = product | partner | category；metric = gmv | orders | refunds */
    public function ranking(string $from, string $to, string $dim, string $metric, int $limit = 20): array
    {
        $col = ['product' => 'l.product_id', 'partner' => 'l.owner_partner_id', 'category' => 'p.back_category_id'][$dim] ?? 'l.product_id';
        $agg = ['gmv' => 'sum(l.pay_cents)', 'orders' => 'count(distinct l.order_id)', 'refunds' => 'sum(l.refunded_cents)'][$metric] ?? 'sum(l.pay_cents)';
        $q = DB::table('mkt_order_lines as l')->join('mkt_orders as o', 'o.id', '=', 'l.order_id')->join('mkt_products as p', 'p.id', '=', 'l.product_id')
            ->whereBetween('o.paid_at', [$from.' 00:00:00', $to.' 23:59:59'])->selectRaw($col.' k, '.$agg.' v')->groupBy(DB::raw($col))->orderByDesc('v')->limit(max(1, min(100, $limit)));

        $rows = $q->get()->map(fn ($r) => ['key' => (int) $r->k, 'value' => (int) $r->v])->all();
        $labels = $this->rankLabels($dim, array_column($rows, 'key'));

        return array_map(fn ($x) => $x + ['label' => $labels[$x['key']] ?? ('#'.$x['key'])], $rows);
    }

    /**
     * MKI：排行榜显示名（MF2 报表页原来只能显示 id）。商品 = 标题；类目 = 类目名；伙伴 = 搜索索引里冗余的主体名（MB 建索引时从 partner 取），
     * 0 = 平台自营；索引里没有的回落 #id（不为一个报表去同步调 partner-service）。
     *
     * @param  list<int>  $keys
     * @return array<int, string>
     */
    private function rankLabels(string $dim, array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        if ($dim === 'category') {
            return DB::table('mkt_categories')->whereIn('id', $keys)->pluck('name', 'id')->map(fn ($v) => (string) $v)->all();
        }
        if ($dim === 'partner') {
            $out = in_array(0, $keys, true) ? [0 => '平台自营'] : [];
            if (\Illuminate\Support\Facades\Schema::hasTable('mks_search_docs')) {
                foreach (DB::table('mks_search_docs')->whereIn('owner_partner_id', $keys)->whereNotNull('partner_name')->groupBy('owner_partner_id')
                    ->selectRaw('owner_partner_id, max(partner_name) as n')->get() as $r) {
                    $out[(int) $r->owner_partner_id] = (string) $r->n;
                }
            }

            return $out;
        }

        return DB::table('mkt_products')->whereIn('id', $keys)->pluck('title', 'id')->map(fn ($v) => (string) $v)->all();
    }

    private function partnerEvent(string $type, string $day, int $subjectId, array $data): void
    {
        $uid = $type.':'.$subjectId.':'.$day;
        $this->outbox->enqueue('PARTNER_EVENT', ['event_uid' => $uid, 'type' => $type, 'payload' => ['partner_subject_id' => $subjectId, 'day' => $day, 'window_days' => 30] + $data], 'pe:'.$uid);
    }
}
