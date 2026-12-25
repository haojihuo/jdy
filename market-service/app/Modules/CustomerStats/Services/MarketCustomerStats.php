<?php

namespace App\Modules\CustomerStats\Services;

use App\Modules\Refund\Services\RefundPrep;
use App\Modules\AfterSale\Services\AfterSales;
use App\Modules\Service\Services\WorkOrders;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * W3 客户统计（market 侧）：授权、安装实例（市场登记）、订单与实付、售后、服务工单。
 *
 * 只做 COUNT / SUM / MAX 分组；金额一律「分」。不读正文列（订单 target/invoice/promos、售后 reason/evidence/partner_reply/arbitration、
 * 授权 meta/version_policy、工单交付内容等不出）；不出 user_id。
 * 口径：
 *   licenses_active       state ∈ ACTIVE / GRACE 且未过期（expires_at 为空或晚于现在）
 *   orders_paid_cents     paid_at 不为空的订单 paid_cents 合计（含后来退款的；退款另见 orders_refunded_cents）
 *   installations_active  lic_installations.state ∈ ACTIVE / PARTIAL
 *   orders_paid_12m_cents 近 365 天 paid_at 的实付合计
 *   after_sales_open      状态 ∈ AfterSales::OPEN；work_orders_open = 状态 ∉ WorkOrders::FINAL
 * 表不存在当 0；某段异常时该段的键给 null，data.errors["<cid>"] = MARKET_DB_ERROR（C0 §1 部分失败）。
 */
class MarketCustomerStats
{
    private const LIST_LIMIT = 500;

    private const OPEN_LIMIT = 50;

    private const RECENT_ORDERS = 20;

    private const VALID_LICENSE = ['ACTIVE', 'GRACE'];

    private const ACTIVE_INSTALL = ['ACTIVE', 'PARTIAL'];

    /** @var array<string, bool> */
    private array $tables = [];

    /**
     * C0 §3.10 的键全给（取不到 null）；另多给明细（多给不报错）。
     *
     * @param  list<int>  $ids
     * @return array{companies: array<int, array<string, mixed>>, errors: array<int, string>}
     */
    public function batch(array $ids): array
    {
        $failed = [];
        $lic = $this->section('licenses', $failed, fn () => $this->licenses($ids));
        $ins = $this->section('installations', $failed, fn () => $this->installations($ids));
        $ord = $this->section('orders', $failed, fn () => $this->orders($ids));
        $as = $this->section('after_sales', $failed, fn () => $this->statusCounts('mka_after_sales', $ids, fn (string $s) => in_array($s, AfterSales::OPEN, true)));
        $wo = $this->section('work_orders', $failed, fn () => $this->statusCounts('mkv_work_orders', $ids, fn (string $s) => ! in_array($s, WorkOrders::FINAL, true)));

        $companies = [];
        $errors = [];
        foreach ($ids as $cid) {
            $l = $lic === null ? null : ($lic[$cid] ?? ['total' => 0, 'valid' => 0, 'by_state' => [], 'by_type' => []]);
            $i = $ins === null ? null : ($ins[$cid] ?? ['total' => 0, 'active' => 0]);
            $o = $ord === null ? null : ($ord[$cid] ?? ['total' => 0, 'paid' => 0, 'paid_cents' => 0, 'refunded_cents' => 0, 'paid_cents_12m' => 0, 'last_paid_at' => null]);
            $a = $as === null ? null : ($as[$cid] ?? ['total' => 0, 'open' => 0]);
            $w = $wo === null ? null : ($wo[$cid] ?? ['total' => 0, 'open' => 0]);
            $companies[$cid] = [
                // ---- C0 §3.10 ----
                'licenses' => $l['total'] ?? null,
                'licenses_active' => $l['valid'] ?? null,
                'orders' => $o['total'] ?? null,
                'orders_paid_cents' => $o['paid_cents'] ?? null,
                'after_sales_open' => $a['open'] ?? null,
                // ---- 多给（W3 补充）----
                'licenses_by_state' => $l === null ? null : (object) $l['by_state'],
                'licenses_by_type' => $l === null ? null : (object) $l['by_type'],
                'installations' => $i['total'] ?? null,
                'installations_active' => $i['active'] ?? null,
                'orders_paid' => $o['paid'] ?? null,
                'orders_refunded_cents' => $o['refunded_cents'] ?? null,
                'orders_paid_12m_cents' => $o['paid_cents_12m'] ?? null,
                'last_paid_at' => $o['last_paid_at'] ?? null,
                'after_sales' => $a['total'] ?? null,
                'work_orders' => $w['total'] ?? null,
                'work_orders_open' => $w['open'] ?? null,
            ];
            if ($failed !== []) {
                $errors[$cid] = 'MARKET_DB_ERROR';
            }
        }

        return ['companies' => $companies, 'errors' => $errors];
    }

    /** @return array<string, mixed> C0 §1.2、§3.10 */
    public function inventory(int $cid): array
    {
        $out = ['summary' => $this->batch([$cid])['companies'][$cid], 'truncated' => false];
        $products = $this->has('mkt_products');

        // 授权：上限 500
        $out['licenses'] = $this->listOf('lic_licenses', function () use ($cid, $products) {
            $q = DB::table('lic_licenses as l')->where('l.company_id', $cid)->orderByDesc('l.id')
                ->select('l.id', 'l.license_no', 'l.product_id', 'l.type', 'l.mode', 'l.state', 'l.source', 'l.edition', 'l.seats', 'l.max_instances', 'l.starts_at', 'l.expires_at', 'l.created_at');
            if ($products) {
                $q->leftJoin('mkt_products as p', 'p.id', '=', 'l.product_id')->addSelect('p.code as product_code', 'p.title as product_name', 'p.product_type');
            }

            return $q;
        }, $out, self::LIST_LIMIT, static function (array $r) use (&$phases, $cid) {
            $phases ??= RefundPrep::phases($cid);

            return $r + ['refund_phase' => $phases[(int) $r['id']] ?? null]; // 正在退款：系统不能找回
        });

        // 安装实例（市场登记）：上限 500
        $out['installations'] = $this->listOf('lic_installations', fn () => DB::table('lic_installations')->where('company_id', $cid)->orderByDesc('id')
            ->select('id', 'installation_id', 'license_id', 'product_id', 'target_kind', 'system_ids', 'mode', 'state', 'installed_at', 'updated_at'),
            $out, self::LIST_LIMIT, function (array $r) {
                $ids = json_decode((string) ($r['system_ids'] ?? '[]'), true);
                $r['system_ids'] = is_array($ids) ? array_values(array_map('intval', array_filter($ids, 'is_numeric'))) : [];

                return $r;
            });

        // 订单：最近 20（不算截断）；amount_cents = 应付（pay_cents）
        $out['orders'] = $this->has('mkt_orders') ? $this->rows(DB::table('mkt_orders')->where('company_id', $cid)->orderByDesc('id')->limit(self::RECENT_ORDERS)
            ->select('id', 'order_no', 'kind', 'status', 'title', 'pay_cents as amount_cents', 'paid_cents', 'refunded_cents', 'paid_at', 'created_at')->get()) : [];

        // 未结售后：上限 50；不给理由 / 证据 / 伙伴答复 / 仲裁
        $out['after_sales'] = $this->listOf('mka_after_sales', fn () => DB::table('mka_after_sales')->where('company_id', $cid)->whereIn('status', AfterSales::OPEN)->orderByDesc('id')
            ->select('id', 'as_no', 'order_no', 'kind', 'status', 'request_cents', 'created_at'), $out, self::OPEN_LIMIT);

        // 未结服务工单：上限 50
        $out['work_orders'] = $this->listOf('mkv_work_orders', fn () => DB::table('mkv_work_orders')->where('company_id', $cid)->whereNotIn('status', WorkOrders::FINAL)->orderByDesc('id')
            ->select('id', 'wo_no', 'order_no', 'product_id', 'title', 'status', 'created_at'), $out, self::OPEN_LIMIT);

        return $out;
    }

    // ---------------------------------------------------------------------------------------------

    /** @param list<string> $failed */
    private function section(string $name, array &$failed, callable $fn): ?array
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            Log::warning('market.customer_stats.section_failed', ['section' => $name, 'error' => class_basename($e)]);
            $failed[] = $name;

            return null;
        }
    }

    private function has(string $table): bool
    {
        return $this->tables[$table] ??= Schema::hasTable($table);
    }

    /** @return list<array<string, mixed>> 超过 $limit 条截断并置 $out['truncated'] */
    private function listOf(string $table, callable $query, array &$out, int $limit, ?callable $map = null): array
    {
        if (! $this->has($table)) {
            return [];
        }
        $rows = $query()->limit($limit + 1)->get();
        if ($rows->count() > $limit) {
            $rows = $rows->slice(0, $limit);
            $out['truncated'] = true;
        }
        $res = $this->rows($rows);

        return $map ? array_map($map, $res) : $res;
    }

    /** @return list<array<string, mixed>> */
    private function rows(iterable $rows): array
    {
        $res = [];
        foreach ($rows as $r) {
            $r = (array) $r;
            foreach ($r as $k => $v) {
                if (is_string($v) && str_ends_with($k, '_at')) {
                    $r[$k] = self::iso($v);
                }
            }
            $res[] = $r;
        }

        return $res;
    }

    public static function iso(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return Carbon::parse((string) $v)->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }

    /** @param list<int> $ids */
    private function licenses(array $ids): array
    {
        if (! $this->has('lic_licenses')) {
            return [];
        }
        $out = [];
        $now = Carbon::now()->format('Y-m-d H:i:s');
        foreach (DB::table('lic_licenses')->whereIn('company_id', $ids)->groupBy('company_id', 'state', 'type')
            ->selectRaw('company_id AS cid, state, type, COUNT(*) AS n, SUM(CASE WHEN expires_at IS NULL OR expires_at > ? THEN 1 ELSE 0 END) AS unexpired', [$now])->get() as $r) {
            $cid = (int) $r->cid;
            $n = (int) $r->n;
            $out[$cid] ??= ['total' => 0, 'valid' => 0, 'by_state' => [], 'by_type' => []];
            $out[$cid]['total'] += $n;
            $out[$cid]['by_state'][(string) $r->state] = ($out[$cid]['by_state'][(string) $r->state] ?? 0) + $n;
            $out[$cid]['by_type'][(string) $r->type] = ($out[$cid]['by_type'][(string) $r->type] ?? 0) + $n;
            if (in_array((string) $r->state, self::VALID_LICENSE, true)) {
                $out[$cid]['valid'] += (int) $r->unexpired;
            }
        }

        return $out;
    }

    /** @param list<int> $ids */
    private function installations(array $ids): array
    {
        if (! $this->has('lic_installations')) {
            return [];
        }
        $out = [];
        foreach (DB::table('lic_installations')->whereIn('company_id', $ids)->groupBy('company_id', 'state')
            ->selectRaw('company_id AS cid, state, COUNT(*) AS n')->get() as $r) {
            $cid = (int) $r->cid;
            $out[$cid] ??= ['total' => 0, 'active' => 0];
            $out[$cid]['total'] += (int) $r->n;
            if (in_array((string) $r->state, self::ACTIVE_INSTALL, true)) {
                $out[$cid]['active'] += (int) $r->n;
            }
        }

        return $out;
    }

    /** @param list<int> $ids */
    private function orders(array $ids): array
    {
        if (! $this->has('mkt_orders')) {
            return [];
        }
        $since = Carbon::now()->subDays(365)->format('Y-m-d H:i:s');
        $out = [];
        foreach (DB::table('mkt_orders')->whereIn('company_id', $ids)->groupBy('company_id')
            ->selectRaw('company_id AS cid, COUNT(*) AS total,
                SUM(CASE WHEN paid_at IS NOT NULL THEN 1 ELSE 0 END) AS paid,
                SUM(CASE WHEN paid_at IS NOT NULL THEN paid_cents ELSE 0 END) AS paid_cents,
                SUM(refunded_cents) AS refunded_cents,
                SUM(CASE WHEN paid_at >= ? THEN paid_cents ELSE 0 END) AS paid_12m,
                MAX(paid_at) AS last_paid_at', [$since])->get() as $r) {
            $out[(int) $r->cid] = [
                'total' => (int) $r->total,
                'paid' => (int) $r->paid,
                'paid_cents' => (int) $r->paid_cents,
                'refunded_cents' => (int) $r->refunded_cents,
                'paid_cents_12m' => (int) $r->paid_12m,
                'last_paid_at' => self::iso($r->last_paid_at),
            ];
        }

        return $out;
    }

    /** @param list<int> $ids */
    private function statusCounts(string $table, array $ids, callable $isOpen): array
    {
        if (! $this->has($table)) {
            return [];
        }
        $out = [];
        foreach (DB::table($table)->whereIn('company_id', $ids)->groupBy('company_id', 'status')
            ->selectRaw('company_id AS cid, status, COUNT(*) AS n')->get() as $r) {
            $cid = (int) $r->cid;
            $out[$cid] ??= ['total' => 0, 'open' => 0];
            $out[$cid]['total'] += (int) $r->n;
            if ($isOpen((string) $r->status)) {
                $out[$cid]['open'] += (int) $r->n;
            }
        }

        return $out;
    }
}
