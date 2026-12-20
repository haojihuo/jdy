<?php

namespace App\Billing\CustomerStats;

use App\Billing\Catalog;
use App\Billing\Partner\GrantService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * W3 客户统计（product/22 §1 W3、C0 §3.8）：billing 的只读汇总。
 *
 * **只读**：不走 SubscriptionService::current / CompanyRegistry::settings / EntitlementService::context —— 它们在
 * 「没订阅 / 没设置行」时会建行、会问上游（首次开通逻辑）。这里只 SELECT，查不到就按「没有」给值。
 * 有效配额的算法与 EntitlementService::context 一致（版本配额 → SANDBOX 硬上限 → 伙伴加成合并；豁免企业不限）。
 */
class BillingCustomerStats
{
    public const TZ = 'Asia/Shanghai';

    /** 参与「配额使用率」的存量计量（成员、系统、记录、存储，C0 §3.8 quota_max_ratio） */
    public const RATIO_METERS = ['max_employees', 'max_admins', 'max_super_admins', 'max_cube_systems', 'max_records', 'storage_mb'];

    public function __construct(private readonly Catalog $catalog) {}

    public static function iso(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }

        return Carbon::parse((string) $v, (string) config('app.timezone'))->setTimezone(self::TZ)->toIso8601String();
    }

    /** 本月（北京时间自然月）YYYYMM，与 usage_monthly.month 同格式 */
    public static function month(?Carbon $at = null): string
    {
        return ($at ?? Carbon::now())->copy()->setTimezone(self::TZ)->format('Ym');
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    public function batch(array $ids): array
    {
        $subs = DB::table('subscriptions')->whereIn('company_id', $ids)->get()->keyBy('company_id');
        $settings = DB::table('company_settings')->whereIn('company_id', $ids)->get()->keyBy('company_id');
        $wallets = DB::table('wallets')->whereIn('company_id', $ids)->get()->keyBy('company_id');
        $month = self::month();
        $ai = DB::table('usage_monthly')->whereIn('company_id', $ids)->where('meter_key', 'ai_points')->where('month', $month)
            ->get(['company_id', 'used', 'plan_used', 'pack_used'])->keyBy('company_id');
        $since = Carbon::now()->subMonths(12);
        $paid = DB::table('payments')->whereIn('company_id', $ids)->where('status', 'PAID')->where('paid_at', '>=', $since)
            ->groupBy('company_id')->selectRaw('company_id, SUM(amount_cents) AS s')->pluck('s', 'company_id');
        $refunded = DB::table('refunds')->whereIn('company_id', $ids)->where('kind', '<>', 'ORDER')->where('status', 'APPROVED')
            ->where(fn ($q) => $q->where('reviewed_at', '>=', $since)->orWhere(fn ($w) => $w->whereNull('reviewed_at')->where('updated_at', '>=', $since)))
            ->groupBy('company_id')->selectRaw('company_id, SUM(amount_cents) AS s')->pluck('s', 'company_id');
        $stock = DB::table('stock_report_values')->whereIn('company_id', $ids)->whereIn('meter_key', self::RATIO_METERS)
            ->groupBy('company_id', 'meter_key')->selectRaw('company_id, meter_key, SUM(value) AS v')->get();
        $stockBy = [];
        foreach ($stock as $r) {
            $stockBy[(int) $r->company_id][(string) $r->meter_key] = (int) $r->v;
        }

        $out = [];
        foreach ($ids as $cid) {
            $sub = $subs->get($cid);
            $set = $settings->get($cid);
            $w = $wallets->get($cid);
            $ctx = $this->context($cid, $sub, $set);
            $edition = $sub !== null ? $this->catalog->edition((string) $sub->edition_code) : null;
            $aiRow = $ai->get($cid);

            $aiLimit = null;
            if (! $ctx['exempt'] && $sub !== null) {
                $plan = (int) ($ctx['quotas']['ai_points'] ?? 0);
                if ($plan !== -1) {
                    // 本月上限（含资源包）= 套餐额度 + 资源包剩余 + 本月已用掉的资源包部分
                    $aiLimit = $plan + $this->packRemaining($cid, 'ai_points') + (int) ($aiRow->pack_used ?? 0);
                }
            }

            $ratio = null;
            if (! $ctx['exempt'] && $sub !== null) {
                foreach (self::RATIO_METERS as $key) {
                    $limit = $this->stockLimit($ctx, $key);
                    $used = $stockBy[$cid][$key] ?? null;
                    if ($limit > 0 && $used !== null) {
                        $ratio = max($ratio ?? 0.0, $used / $limit);
                    }
                }
            }

            $out[$cid] = [
                'edition_code' => $sub?->edition_code,
                'edition_name' => $edition?->name,
                'cycle' => $sub?->cycle,
                'sub_status' => $this->subStatus($sub, $set),
                'is_trial' => (bool) ($sub->is_trial ?? false),
                'is_paid' => $sub !== null && ! $sub->is_trial && (bool) ($edition->sellable ?? false),
                'expires_at' => self::iso($sub?->expires_at),
                'grace_ends_at' => self::iso($sub?->grace_ends_at),
                'wallet_cash_cents' => (int) ($w->cash_cents ?? 0),
                'wallet_gift_cents' => (int) ($w->gift_cents ?? 0),
                'wallet_frozen_cents' => (int) ($w->frozen_cents ?? 0),
                'overage_pending_cents' => (int) ceil(max(0, (int) ($w->overage_pending_micros ?? 0)) / 10000),
                'ai_points_month' => (int) ($aiRow->used ?? 0),
                'ai_points_limit' => $aiLimit,
                'paid_12m_cents' => max(0, (int) ($paid[$cid] ?? 0) - (int) ($refunded[$cid] ?? 0)),
                'quota_max_ratio' => $ratio === null ? null : round($ratio, 4),
                'is_platform' => $ctx['exempt_reason'] === 'PLATFORM',
                'is_bridge' => $ctx['exempt_reason'] === 'BRIDGE',
                'is_sandbox' => ($sub?->edition_code) === 'SANDBOX',
                // C0 之外的补充键
                'exempt' => $ctx['exempt'],
                'exempt_reason' => $ctx['exempt_reason'],
                'pending_edition_code' => $sub?->pending_edition_code,
                'auto_deduct_frozen' => (bool) ($set->auto_deduct_frozen ?? false),
            ];
        }

        return $out;
    }

    /**
     * 只读版 EntitlementService::context（不建行、不问上游）。
     *
     * @return array{company_id:int, exempt:bool, exempt_reason:?string, quotas:array<string,int>}
     */
    public function context(int $cid, ?object $sub, ?object $settings): array
    {
        $reason = null;
        if (in_array($cid, (array) config('billing.platform_company_ids'), true) || (bool) ($settings->is_platform ?? false)) {
            $reason = 'PLATFORM';
        } elseif (in_array($cid, (array) config('billing.bridge_company_ids'), true) || (bool) ($settings->is_bridge ?? false)) {
            $reason = 'BRIDGE';
        } elseif ($sub !== null && $sub->edition_code === 'INTERNAL') {
            $reason = 'INTERNAL';
        }
        $quotas = [];
        if ($reason === null && $sub !== null) {
            $quotas = $this->catalog->quotas((string) $sub->edition_code, (int) $sub->edition_version);
            if ($sub->edition_code === 'SANDBOX') {
                foreach ((array) config('billing.sandbox_quotas', []) as $k => $v) {
                    $quotas[$k] = (int) $v;
                }
            }
            $editionQuotas = $quotas;
            foreach (app(GrantService::class)->activeFor($cid) as $key => $list) {
                $meter = $this->catalog->meter((string) $key);
                if ($meter !== null) {
                    $quotas[$key] = GrantService::merge((int) ($editionQuotas[$key] ?? 0), $list, (bool) $meter->reverse);
                }
            }
        }

        return ['company_id' => $cid, 'exempt' => $reason !== null, 'exempt_reason' => $reason, 'quotas' => $quotas];
    }

    /** trial / active / grace / expired / frozen / none（C0 §3.8 归一化） */
    public function subStatus(?object $sub, ?object $settings): string
    {
        if ($sub === null) {
            return 'none';
        }
        if ((bool) ($settings->overage_suspended ?? false)) {
            return 'frozen';
        }
        $now = Carbon::now();
        $expires = $sub->expires_at ? Carbon::parse((string) $sub->expires_at) : null;
        $grace = $sub->grace_ends_at ? Carbon::parse((string) $sub->grace_ends_at) : null;
        if ($expires !== null && $expires->lte($now)) {
            return ($grace !== null && $grace->gt($now)) ? 'grace' : 'expired';
        }
        if ((string) $sub->status === 'GRACE') {
            return 'grace';
        }
        if ((string) $sub->status === 'EXPIRED') {
            return 'expired';
        }

        return $sub->is_trial ? 'trial' : 'active';
    }

    private function activePacks(int $cid, string $meterKey)
    {
        $now = Carbon::now();

        return DB::table('pack_instances')->where('company_id', $cid)->where('meter_key', $meterKey)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now));
    }

    public function packRemaining(int $cid, string $meterKey): int
    {
        return (int) $this->activePacks($cid, $meterKey)->whereColumn('used', '<', 'total')->sum(DB::raw('total - used'));
    }

    /** STOCK 上限：套餐（含加成）+ 有效资源包；-1 不限 */
    public function stockLimit(array $ctx, string $meterKey): int
    {
        if ($ctx['exempt']) {
            return -1;
        }
        $plan = (int) ($ctx['quotas'][$meterKey] ?? 0);
        if ($plan === -1) {
            return -1;
        }

        return $plan + (int) $this->activePacks($ctx['company_id'], $meterKey)->sum('total');
    }

    /**
     * 单企业清单：本月各计量（有用量或有上限的）、近 6 个月趋势、有效资源包 / 赠送。
     *
     * @return array<string, mixed>
     */
    public function inventory(int $cid): array
    {
        $sub = DB::table('subscriptions')->where('company_id', $cid)->first();
        $set = DB::table('company_settings')->where('company_id', $cid)->first();
        $ctx = $this->context($cid, $sub, $set);
        $month = self::month();
        $monthly = DB::table('usage_monthly')->where('company_id', $cid)->where('month', $month)->get()->keyBy('meter_key');
        $stock = DB::table('stock_report_values')->where('company_id', $cid)->groupBy('meter_key')->selectRaw('meter_key, SUM(value) AS v')->pluck('v', 'meter_key');

        $meters = [];
        foreach ($this->catalog->meters() as $key => $m) {
            if (! in_array($m->type, ['FLOW', 'STOCK'], true)) {
                continue;
            }
            if ($m->type === 'FLOW') {
                $row = $monthly->get($key);
                $used = (int) ($row->used ?? 0);
                $limit = null;
                if (! $ctx['exempt'] && $sub !== null) {
                    $plan = (int) ($ctx['quotas'][$key] ?? 0);
                    $limit = $plan === -1 ? null : $plan + $this->packRemaining($cid, $key) + (int) ($row->pack_used ?? 0);
                }
                $overage = (int) ($row->overage_qty ?? 0);
            } else {
                $used = isset($stock[$key]) ? (int) $stock[$key] : null;
                $l = ($sub !== null || $ctx['exempt']) ? $this->stockLimit($ctx, $key) : 0;
                $limit = $l === -1 ? null : ($sub === null ? null : $l);
                $overage = 0;
            }
            if (($used ?? 0) === 0 && ($limit ?? 0) <= 0) {
                continue; // 「有值或有上限的」才列
            }
            $meters[] = ['meter_key' => (string) $key, 'name' => (string) $m->name, 'type' => (string) $m->type, 'unit' => $m->unit,
                'used' => $used, 'limit' => $limit, 'overage' => $overage];
        }

        // 近 6 个月：流量类按月汇总；存量类只有「最近一次上报」的当前值，历史月份给 null
        $trend = [];
        $now = Carbon::now(self::TZ)->startOfMonth();
        $months = [];
        for ($i = 5; $i >= 0; $i--) {
            $months[] = $now->copy()->subMonths($i)->format('Ym');
        }
        $ai = DB::table('usage_monthly')->where('company_id', $cid)->where('meter_key', 'ai_points')->whereIn('month', $months)->pluck('used', 'month');
        foreach ($months as $m) {
            $current = $m === $month;
            $trend[] = [
                'month' => substr($m, 0, 4).'-'.substr($m, 4, 2),
                'ai_points' => (int) ($ai[$m] ?? 0),
                'max_records' => $current && isset($stock['max_records']) ? (int) $stock['max_records'] : null,
                'storage_mb' => $current && isset($stock['storage_mb']) ? round((float) $stock['storage_mb'], 2) : null,
            ];
        }

        $packNames = DB::table('packs')->pluck('name', 'code');
        $nowTs = Carbon::now();
        $packs = [];
        foreach (DB::table('pack_instances')->where('company_id', $cid)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $nowTs))
            ->orderByDesc('id')->limit(100)->get() as $p) {
            $meter = $this->catalog->meter((string) $p->meter_key);
            $flow = ($meter->type ?? '') === 'FLOW';
            $packs[] = [
                'id' => (int) $p->id,
                'name' => (string) ($p->pack_code !== null ? ($packNames[$p->pack_code] ?? $p->pack_code) : (($meter->name ?? $p->meter_key).($p->source === 'GRANT' ? '（赠送）' : ''))),
                'meter_key' => (string) $p->meter_key,
                'source' => (string) $p->source,
                'total' => (int) $p->total,
                'remaining' => $flow ? max(0, (int) $p->total - (int) $p->used) : (int) $p->total,
                'starts_at' => self::iso($p->starts_at),
                'expires_at' => self::iso($p->expires_at),
            ];
        }

        return ['meters' => $meters, 'usage_trend' => $trend, 'packs' => $packs];
    }
}
