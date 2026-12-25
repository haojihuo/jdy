<?php

namespace App\Billing;

use App\Billing\Partner\GrantService;
use App\Billing\Support\Accounts;
use App\Billing\Support\BillingException;
use App\Billing\Support\ProvisionPendingException;
use Illuminate\Support\Facades\DB;

/**
 * 权益：某企业现在能用多少（套餐配额 + 资源包 + 赠送），以及「够不够」的判断。
 *
 * 豁免（exempt=true，所有检查放行，用量照记）：平台企业（D4）、身份桥企业（D5）、内部无限版 INTERNAL（D4）。
 * 拦不拦：总开关 BILLING_ENFORCE 和计量项自己的 enforce 两个都为 true 才拦（D10）；不拦时照样记账。
 */
class EntitlementService
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly CompanyRegistry $companies,
        private readonly SubscriptionService $subscriptions,
        private readonly GrantService $grants,
    ) {}

    /**
     * quotas 是「有效配额」：版本配额（SANDBOX 再叠沙箱硬上限）合并伙伴加成之后的值；edition_quotas 是合并前的版本配额，
     * grants 是生效中的加成（按计量项分组）。豁免企业不合并（-1 不变，product/13 H5）。
     *
     * @return array{company_id:int, exempt:bool, exempt_reason:?string, sub:?object, edition:?object, quotas:array<string,int>, edition_quotas:array<string,int>, grants:array<string,list<array<string,mixed>>>, settings:object}
     */
    public function context(int $companyId): array
    {
        $settings = $this->companies->settings($companyId);
        $reason = null;
        if ($this->companies->isPlatform($companyId)) {
            $reason = 'PLATFORM';
        } elseif ($this->companies->isBridge($companyId)) {
            $reason = 'BRIDGE';
        }
        $sub = null;
        $edition = null;
        $quotas = [];
        if ($reason === null) {
            try {
                $sub = $this->subscriptions->current($companyId);
            } catch (ProvisionPendingException) {
                // 新企业、上游套餐问不到：这次按豁免放行、不落库，下次再问（复核 P1-3：宁可漏计一次，不把无限企业开成免费版）
                return [
                    'company_id' => $companyId, 'exempt' => true, 'exempt_reason' => 'PROVISION_PENDING',
                    'sub' => null, 'edition' => null, 'quotas' => [], 'edition_quotas' => [], 'grants' => [], 'settings' => $settings,
                ];
            }
            $edition = $this->catalog->edition((string) $sub->edition_code);
            $quotas = $this->catalog->quotas((string) $sub->edition_code, (int) $sub->edition_version);
            if ($sub->edition_code === 'INTERNAL') {
                $reason = 'INTERNAL';
            }
        }
        $editionQuotas = $quotas;
        $grants = [];
        if ($reason === null && $sub !== null) {
            if ($sub->edition_code === 'SANDBOX') {
                // 沙箱版：存量类按配置的硬上限（契约 H8）
                foreach ((array) config('billing.sandbox_quotas', []) as $k => $v) {
                    $quotas[$k] = (int) $v;
                }
                $editionQuotas = $quotas;
            }
            // 伙伴等来源的加成（P1 §3.4 合并算法，见 GrantService::merge）
            $grants = $this->grants->activeFor($companyId);
            foreach ($grants as $key => $list) {
                $meter = $this->catalog->meter((string) $key);
                if ($meter === null) {
                    continue;
                }
                $quotas[$key] = GrantService::merge((int) ($editionQuotas[$key] ?? 0), $list, (bool) $meter->reverse);
            }
        }

        return [
            'company_id' => $companyId,
            'exempt' => $reason !== null,
            'exempt_reason' => $reason,
            'sub' => $sub,
            'edition' => $edition,
            'quotas' => $quotas,
            'edition_quotas' => $editionQuotas,
            'grants' => $grants,
            'settings' => $this->companies->settings($companyId),
        ];
    }

    public function planLimit(array $ctx, string $meterKey): int
    {
        if ($ctx['exempt']) {
            return -1;
        }

        return (int) ($ctx['quotas'][$meterKey] ?? 0);
    }

    public function enforced(array $ctx, object $meter): bool
    {
        return ! $ctx['exempt'] && (bool) config('billing.enforce') && (bool) $meter->enforce;
    }

    public function rank(array $ctx): int
    {
        return $ctx['edition'] !== null ? (int) $ctx['edition']->rank : 0;
    }

    /** 余额续用是否打开：企业选了 BALANCE、版本带 f_overage、没有因余额耗尽被停 */
    public function overageEnabled(array $ctx): bool
    {
        if ($ctx['exempt']) {
            return false;
        }
        $s = $ctx['settings'];

        return $s->overage_mode === 'BALANCE' && ! $s->overage_suspended && (int) ($ctx['quotas']['f_overage'] ?? 0) === 1;
    }

    /** 这个计量项能不能按量续用（FLOW + 有单价 + 续用打开） */
    public function canOverage(array $ctx, object $meter): bool
    {
        return $meter->type === 'FLOW' && (int) $meter->unit_price_micros > 0 && $this->overageEnabled($ctx);
    }

    /** 选了 BALANCE 但因为余额耗尽被停了 */
    public function overageSuspended(array $ctx): bool
    {
        $s = $ctx['settings'];

        return ! $ctx['exempt'] && $s->overage_mode === 'BALANCE' && (bool) $s->overage_suspended && (int) ($ctx['quotas']['f_overage'] ?? 0) === 1;
    }

    /** 有效的资源包 / 赠送（未过期）查询 */
    public function activePacksQuery(int $companyId, string $meterKey)
    {
        $now = now();

        return DB::table('pack_instances')->where('company_id', $companyId)->where('meter_key', $meterKey)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now));
    }

    /** FLOW 资源包剩余总量 */
    public function packRemaining(int $companyId, string $meterKey): int
    {
        return (int) $this->activePacksQuery($companyId, $meterKey)->whereColumn('used', '<', 'total')->sum(DB::raw('total - used'));
    }

    /** STOCK 类：套餐上限 + 资源包 / 赠送（不限时仍为 -1） */
    public function stockLimit(array $ctx, string $meterKey): int
    {
        $plan = $this->planLimit($ctx, $meterKey);
        if ($plan === -1) {
            return -1;
        }

        return $plan + (int) $this->activePacksQuery($ctx['company_id'], $meterKey)->sum('total');
    }

    /**
     * 统一点数：上个月挂着、还没到期的冻结（月底开工、跨月才结算的搭系统等）也占这个月的可用点数（复测 L5）。
     * 只对点数计量项算；冻结数记在冻结当月的 usage_monthly.reserved 上，这里补上跨月那部分。
     */
    public function carriedReserved(int $companyId, string $meterKey): int
    {
        if ($meterKey !== \App\Billing\Points\PointsMode::METER) {
            return 0;
        }

        return (int) DB::table('reservations')->where('company_id', $companyId)->where('meter_key', $meterKey)->where('status', 'ACTIVE')
            ->where('month', '<', self::month())->where('expires_at', '>', now())->sum('qty');
    }

    public static function month(): string
    {
        return now()->format('Ym');
    }

    public function monthly(int $companyId, string $meterKey, ?string $month = null): ?object
    {
        return DB::table('usage_monthly')->where('company_id', $companyId)->where('meter_key', $meterKey)->where('month', $month ?? self::month())->first();
    }

    public function activeSlots(int $companyId, string $meterKey): int
    {
        return DB::table('concurrency_slots')->where('company_id', $companyId)->where('meter_key', $meterKey)->where('expires_at', '>', now())->count();
    }

    /** STOCK 当前值：各上报服务最近一次的值之和（复核 P1-4：oss / page / survey / weboffice 各报各的，不再互相覆盖） */
    public function stockValue(int $companyId, string $meterKey): ?int
    {
        $q = DB::table('stock_report_values')->where('company_id', $companyId)->where('meter_key', $meterKey);
        if (! (clone $q)->exists()) {
            return null;
        }

        return (int) $q->sum('value');
    }

    /**
     * 权益快照（§5.2 GET /entitlements/{companyId}）。各服务缓存 60 秒。
     *
     * meters 里每项：type、limit（套餐上限，STOCK 含资源包；-1 不限）、used（FLOW = 本月计入套餐额度的量；STOCK = 最近一次上报；
     * RATE = 当前占用槽数；CAP = null）、unit。FLOW 另给 pack_remaining、reserved、available（还能用多少，-1 不限）、used_total。
     *
     * @return array<string, mixed>
     */
    public function snapshot(int $companyId, bool $waitUsage = false): array
    {
        app(LiveUsage::class)->touch($companyId, $waitUsage);
        $ctx = $this->context($companyId);
        $meters = [];
        $features = [];
        foreach ($this->catalog->meters() as $key => $m) {
            if ($m->type === 'FEATURE') {
                $features[$key] = $ctx['exempt'] ? 1 : ((int) ($ctx['quotas'][$key] ?? 0) >= 1 ? 1 : 0);

                continue;
            }
            $meters[$key] = $this->meterState($ctx, $m);
        }
        $sub = $ctx['sub'];
        $edition = match ($ctx['exempt_reason']) {
            'PLATFORM' => 'PLATFORM',
            'BRIDGE' => 'BRIDGE',
            default => $sub?->edition_code,
        };
        $payload = [
            'company_id' => $companyId,
            'edition' => $edition,
            'edition_name' => $ctx['edition']->name ?? ($edition === 'PLATFORM' ? '平台企业' : ($edition === 'BRIDGE' ? '身份桥企业' : null)),
            'status' => $sub?->status ?? 'ACTIVE',
            'is_trial' => (bool) ($sub?->is_trial ?? false),
            'expires_at' => $sub?->expires_at !== null && $sub !== null ? \Illuminate\Support\Carbon::parse($sub->expires_at)->toIso8601String() : null,
            'grace_ends_at' => $sub?->grace_ends_at !== null && $sub !== null ? \Illuminate\Support\Carbon::parse($sub->grace_ends_at)->toIso8601String() : null,
            'enforce' => (bool) config('billing.enforce'),
            'exempt' => $ctx['exempt'],
            'exempt_reason' => $ctx['exempt_reason'],
            'overage_enabled' => $this->overageEnabled($ctx),
            'meters' => $meters,
            'features' => $features,
        ];
        // version：内容的指纹，内容一变就变（各服务可以拿它判断缓存是否过期）
        $payload['version'] = substr(sha1(json_encode([$payload['edition'], $sub?->revision, $sub?->edition_version, $payload['status'], $payload['expires_at'], $payload['overage_enabled'], array_map(fn ($x) => $x['limit'], $meters), $features])), 0, 16);

        return $payload;
    }

    /** @return array<string, mixed> */
    public function meterState(array $ctx, object $m): array
    {
        $cid = $ctx['company_id'];
        $key = $m->key;
        $state = ['type' => $m->type, 'name' => $m->name, 'unit' => $m->unit, 'enforce' => (bool) $m->enforce];
        switch ($m->type) {
            case 'FLOW':
                $limit = $this->planLimit($ctx, $key);
                $row = $this->monthly($cid, $key);
                $planUsed = (int) ($row->plan_used ?? 0);
                $reserved = (int) ($row->reserved ?? 0) + $this->carriedReserved($cid, $key);
                $packRemain = $ctx['exempt'] ? 0 : $this->packRemaining($cid, $key);
                $state += [
                    'limit' => $limit,
                    'used' => $planUsed,
                    'used_total' => (int) ($row->used ?? 0),
                    'reserved' => $reserved,
                    'pack_remaining' => $packRemain,
                    'available' => $limit === -1 ? -1 : max(0, max(0, $limit - $planUsed) + $packRemain - $reserved),
                    'can_overage' => $this->canOverage($ctx, $m),
                ];
                break;
            case 'STOCK':
                $state += ['limit' => $this->stockLimit($ctx, $key), 'used' => in_array($key, LiveUsage::KEYS, true) ? app(LiveUsage::class)->used($cid, $key) : $this->stockValue($cid, $key)];
                break;
            case 'RATE':
                $state += ['limit' => $this->planLimit($ctx, $key), 'used' => $this->activeSlots($cid, $key)];
                break;
            default:
                $state += ['limit' => $this->planLimit($ctx, $key), 'used' => null, 'reverse' => (bool) $m->reverse];
        }
        // 上限拆解（product/13 H5）：版本配额 + 各来源加成 + 资源包，费用中心据此展示「套餐 2000 + 伙伴 5000」
        $state['limit_breakdown'] = [
            'edition' => $ctx['exempt'] ? -1 : (int) ($ctx['edition_quotas'][$key] ?? 0),
            'partner' => array_map(static fn ($g) => ['source' => $g['source'], 'source_ref' => $g['source_ref'], 'mode' => $g['mode'], 'value' => $g['value']], $ctx['grants'][$key] ?? []),
            'packs' => $ctx['exempt'] ? 0 : match ($m->type) {
                'FLOW' => (int) ($state['pack_remaining'] ?? 0),
                'STOCK' => (int) $this->activePacksQuery($cid, $key)->sum('total'),
                default => 0,
            },
        ];
        // 额度更高的最低一档可售版本（页面「升级」按钮用，按「有效上限 + 1」找）；不限 / 不计费 / 反向上限不给
        $state['upgrade_to'] = (! $ctx['exempt'] && $state['limit'] !== -1 && empty($state['reverse']))
            ? $this->catalog->upgradeTarget($key, (int) $state['limit'] + 1, (int) ($ctx['edition']->rank ?? 0))
            : null;

        return $state;
    }

    /** 额度不足时 data（§5.1） */
    public function quotaData(array $ctx, object $m, int $limit, ?int $used, int $need): array
    {
        return [
            'meter' => $m->key,
            'name' => $m->name,
            'limit' => $limit,
            'used' => $used,
            'need' => $need,
            'unit' => $m->unit,
            'can_overage' => $m->type === 'FLOW' && (int) $m->unit_price_micros > 0 && (int) ($ctx['quotas']['f_overage'] ?? 0) === 1,
            'upgrade_to' => $this->catalog->upgradeTarget($m->key, $need, $this->rank($ctx)),
        ];
    }

    /**
     * 只问不扣（§5.2 POST /check）。返回 ['allowed'=>bool, 'reason_code'=>?, 'http_status'=>?, ...5.1 的 data]。
     * 不在这里抛异常：调用方（控制器）决定按 200 回还是按错误码回（strict）。
     *
     * @return array<string, mixed>
     */
    public function check(int $companyId, string $meterKey, int $qty, ?int $current): array
    {
        $m = $this->catalog->meterOrFail($meterKey);
        $ctx = $this->context($companyId);
        $enforced = $this->enforced($ctx, $m);
        $ok = ['allowed' => true, 'meter' => $m->key, 'exempt' => $ctx['exempt'], 'enforced' => $enforced];

        switch ($m->type) {
            case 'FEATURE':
                $on = $ctx['exempt'] || (int) ($ctx['quotas'][$m->key] ?? 0) >= 1;
                if ($on || ! $enforced) {
                    return $ok + ['enabled' => $on];
                }

                return $this->deny(BillingException::featureNotInPlan([
                    'feature' => $m->key, 'name' => $m->name,
                    'upgrade_to' => $this->catalog->upgradeTarget($m->key, 1, $this->rank($ctx)),
                ]));

            case 'STOCK':
                $limit = $this->stockLimit($ctx, $m->key);
                $cur = $current ?? $this->stockValue($companyId, $m->key) ?? 0;
                if ($limit === -1 || ! $enforced || $cur + $qty <= $limit) {
                    return $ok + ['limit' => $limit, 'used' => $cur];
                }

                return $this->deny(BillingException::quotaExceeded($this->quotaData($ctx, $m, $limit, $cur, $cur + $qty)));

            case 'CAP':
                $limit = $this->planLimit($ctx, $m->key);
                $pass = $limit === -1 || ($m->reverse ? $qty >= $limit : $qty <= $limit);
                if ($pass || ! $enforced) {
                    return $ok + ['limit' => $limit];
                }

                return $this->deny(BillingException::quotaExceeded($this->quotaData($ctx, $m, $limit, null, $qty)));

            case 'RATE':
                $limit = $this->planLimit($ctx, $m->key);
                $cur = $current ?? $this->activeSlots($companyId, $m->key);
                if ($limit === -1 || ! $enforced || $cur + $qty <= $limit) {
                    return $ok + ['limit' => $limit, 'used' => $cur];
                }

                return $this->deny(BillingException::concurrencyLimit($m->key, $limit));

            default: // FLOW
                $state = $this->meterState($ctx, $m);
                if ($state['limit'] === -1 || ! $enforced || $qty <= $state['available']) {
                    return $ok + ['limit' => $state['limit'], 'used' => $state['used'], 'available' => $state['available']];
                }
                $short = $qty - $state['available'];
                if ($this->canOverage($ctx, $m) || $this->overageSuspended($ctx)) {
                    $need = intdiv($short * (int) $m->unit_price_micros + Accounts::MICROS_PER_CENT - 1, Accounts::MICROS_PER_CENT);
                    $balance = $this->spendableCents($companyId);
                    if ($this->canOverage($ctx, $m) && $balance >= $need) {
                        return $ok + ['limit' => $state['limit'], 'used' => $state['used'], 'available' => $state['available'], 'overage' => true];
                    }

                    return $this->deny(BillingException::insufficientBalance($need, $balance));
                }

                return $this->deny(BillingException::quotaExceeded($this->quotaData($ctx, $m, $state['limit'], $state['used'], $state['used'] + $qty)));
        }
    }

    /** 可用于按量扣费的余额：赠送金（不含已过期未扣回的）+ 现金 − 还没结算的应付 − 预留预占（向上取整到分） */
    public function spendableCents(int $companyId): int
    {
        $w = DB::table('wallets')->where('company_id', $companyId)->first();

        return $w === null ? 0 : self::spendableFromWallet($w);
    }

    /** 同上，用已经锁住的钱包行算（复核 P2-5：判断和扣账要在同一把钱包锁里） */
    public static function spendableFromWallet(object $w): int
    {
        $owed = (int) $w->overage_pending_micros + (int) ($w->overage_held_micros ?? 0);
        $pending = intdiv($owed + Accounts::MICROS_PER_CENT - 1, Accounts::MICROS_PER_CENT);
        $expiredGift = (int) DB::table('gift_lots')->where('company_id', $w->company_id)->whereNull('expired_at')
            ->where('expires_at', '<=', now())->sum('remaining_cents');
        $gift = max(0, (int) $w->gift_cents - $expiredGift);

        return max(0, $gift + (int) $w->cash_cents - $pending);
    }

    /** @return array<string, mixed> */
    private function deny(BillingException $e): array
    {
        return ['allowed' => false, 'reason_code' => $e->errorCode, 'http_status' => $e->status, 'message' => $e->getMessage()] + ($e->data ?? []);
    }
}
