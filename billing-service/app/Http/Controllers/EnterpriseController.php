<?php

namespace App\Http\Controllers;

use App\Billing\AuditLogger;
use App\Billing\Catalog;
use App\Billing\CompanyRegistry;
use App\Billing\EntitlementService;
use App\Billing\Payments\ChannelRegistry;
use App\Billing\SubscriptionService;
use App\Billing\Support\Accounts;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use App\Billing\Upstream\UpstreamSync;
use App\Billing\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 企业端（§5.3）：概览、用量、目录、设置、试用、提醒已读。
 * 没有财务权限的人（普通管理员、成员）看不到任何金额字段（D8）。
 */
class EnterpriseController extends Controller
{
    public function __construct(
        private readonly EntitlementService $entitlements,
        private readonly Catalog $catalog,
        private readonly CompanyRegistry $companies,
        private readonly SubscriptionService $subscriptions,
        private readonly WalletService $wallets,
        private readonly ChannelRegistry $channels,
        private readonly AuditLogger $audit,
        private readonly UpstreamSync $sync,
    ) {}

    private function cid(Request $r): int
    {
        return (int) $r->attributes->get('company_id');
    }

    private function finance(Request $r): bool
    {
        return (bool) $r->attributes->get('finance');
    }

    public function overview(Request $request): JsonResponse
    {
        $cid = $this->cid($request);
        $snap = $this->entitlements->snapshot($cid);
        $sub = $this->subscriptions->find($cid);
        $finance = $this->finance($request);

        $meters = [];
        // 统一点数打开后：折成点数 / 只防滥用的老计量项不再下发（复测 L4：上限原值不让客户看到）。
        // G2：老「算力点」ai_points 在点数模式下只记成本、不限额（limit=-1），下发出去概览、首页会显示「不限」，
        // 可一用 AI 又按点数钱包被拦。点数模式下连它一起不下发，各处改读 meters.points / points_mode（非点数模式一字不变）
        $hide = \App\Billing\Points\PointsMode::legacyHidden();
        foreach ($snap['meters'] as $key => $m) {
            if (in_array($key, $hide, true)) {
                continue;
            }
            $limit = $m['limit'];
            $used = $m['used'];
            $row = ['key' => $key] + $m;
            $row['percent'] = ($limit > 0 && $used !== null && $m['type'] !== 'CAP') ? min(999, intdiv((int) $used * 100, $limit)) : null;
            if ($m['type'] === 'FLOW' || $m['type'] === 'STOCK') {
                $row['grant_remaining'] = $snap['exempt'] ? 0 : $this->grantRemaining($cid, $key, $m['type']);
            }
            $meters[$key] = $row;
        }
        $settings = $this->companies->settings($cid);
        $ctx = $this->entitlements->context($cid);
        $packs = $snap['exempt'] ? [] : DB::table('pack_instances')->where('company_id', $cid)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderBy('expires_at')->get()->map(fn ($p) => [
                'id' => (int) $p->id,
                'code' => $p->pack_code ?? 'GRANT',
                'name' => $p->pack_code ? (DB::table('packs')->where('code', $p->pack_code)->value('name') ?? $p->pack_code) : '平台赠送',
                'meter' => $p->meter_key,
                'source' => $p->source,
                'qty' => (int) $p->total,
                'remaining' => ($this->catalog->meter($p->meter_key)?->type === 'FLOW') ? (int) $p->total - (int) $p->used : null,
                'expires_at' => $p->expires_at ? Carbon::parse($p->expires_at)->toIso8601String() : null,
                'created_at' => $p->created_at ? Carbon::parse($p->created_at)->toIso8601String() : null,
            ])->all();
        $alerts = DB::table('alerts')->where('company_id', $cid)->whereNull('read_at')->orderByDesc('id')->limit(20)->get()
            ->map(fn ($a) => $this->presentAlert($a, $finance))->all();

        $data = [
            'company_id' => $cid,
            'edition' => $snap['edition'],
            'edition_name' => $snap['edition_name'],
            // 试用中显示 TRIAL（契约内部状态仍是 ACTIVE + is_trial）
            'status' => $snap['is_trial'] ? 'TRIAL' : $snap['status'],
            'is_trial' => $snap['is_trial'],
            'started_at' => $sub?->started_at ? Carbon::parse($sub->started_at)->toIso8601String() : null,
            'expires_at' => $snap['expires_at'],
            'grace_ends_at' => $snap['grace_ends_at'],
            'cycle' => $sub?->cycle,
            'pending_change' => $sub && $sub->pending_edition_code ? [
                'edition' => $sub->pending_edition_code,
                'edition_name' => $this->catalog->edition((string) $sub->pending_edition_code)?->name,
                'effective_at' => $snap['expires_at'],
            ] : null,
            'exempt' => $snap['exempt'],
            'exempt_reason' => $snap['exempt_reason'] !== null ? strtolower($snap['exempt_reason']) : null,
            'is_platform' => $snap['exempt_reason'] === 'PLATFORM',
            'enforce' => $snap['enforce'],
            'overage_policy' => $settings->overage_mode,
            'overage_enabled' => $snap['overage_enabled'],
            'can_overage' => (int) ($ctx['quotas']['f_overage'] ?? 0) === 1,
            'trial' => [
                'available' => ! $snap['exempt'] && $settings->trial_used_at === null && $sub !== null && $sub->edition_code === 'FREE',
                'used' => $settings->trial_used_at !== null,
                'ends_at' => $snap['is_trial'] ? $snap['expires_at'] : null,
            ],
            'viewer' => ['role' => $request->attributes->get('role'), 'finance' => $finance],
            'meters' => $meters,
            'packs' => $packs,
            'features' => $snap['features'],
            'alerts' => $alerts,
            'unread_alerts' => DB::table('alerts')->where('company_id', $cid)->whereNull('read_at')->count(),
            'permissions' => [
                'finance' => $finance,
                'super_admin' => $request->attributes->get('role') === 'super_admin',
                'role' => $request->attributes->get('role'),
            ],
        ];
        if (\App\Billing\Points\PointsMode::on()) {
            // G2：只在点数模式下多带这个键，老口径的返回形状不变
            $data['points_mode'] = true;
        }
        if ($finance) {
            $w = $this->wallets->get($cid);
            $data['wallet'] = $this->presentWallet($w) + ['low_balance_cents' => $this->companies->lowBalanceCents($settings)];
        }

        return Api::ok($data);
    }

    /** 平台赠送（GRANT）部分的剩余：FLOW = 未用完的量；STOCK = 赠送的总量 */
    private function grantRemaining(int $cid, string $meter, string $type): int
    {
        $q = $this->entitlements->activePacksQuery($cid, $meter)->where('source', 'GRANT');

        return $type === 'FLOW' ? (int) $q->sum(DB::raw('total - used')) : (int) $q->sum('total');
    }

    /** @return array<string, int> */
    public static function presentWallet(object $w): array
    {
        return [
            'cash_cents' => (int) $w->cash_cents,
            'gift_cents' => (int) $w->gift_cents,
            'frozen_cents' => (int) $w->frozen_cents,
            'balance_cents' => (int) $w->cash_cents + (int) $w->gift_cents,
            // 已经记下、还没从钱包扣的按量费用（向上取整到分）
            'pending_overage_cents' => intdiv((int) $w->overage_pending_micros + Accounts::MICROS_PER_CENT - 1, Accounts::MICROS_PER_CENT),
            'pending_cents' => intdiv((int) $w->overage_pending_micros + Accounts::MICROS_PER_CENT - 1, Accounts::MICROS_PER_CENT),
        ];
    }

    /** @return array<string, mixed> */
    private function presentAlert(object $a, bool $finance): array
    {
        $data = $a->data ? json_decode((string) $a->data, true) : null;
        if (! $finance && is_array($data)) {
            $data = array_filter($data, static fn ($k) => ! str_ends_with((string) $k, '_cents') && ! str_ends_with((string) $k, '_micros'), ARRAY_FILTER_USE_KEY);
        }
        $money = in_array($a->type, ['LOW_BALANCE', 'OVERAGE_SUSPENDED'], true);

        return [
            'id' => (int) $a->id,
            'level' => $a->level,
            'type' => $a->type,
            'title' => $a->title,
            'message' => ($money && ! $finance) ? null : $a->message,
            'data' => $data,
            'created_at' => Carbon::parse($a->created_at)->toIso8601String(),
        ];
    }

    public function readAlert(Request $request, int $id): JsonResponse
    {
        DB::table('alerts')->where('id', $id)->where('company_id', $this->cid($request))->whereNull('read_at')->update(['read_at' => now(), 'updated_at' => now()]);

        return Api::ok(['id' => $id]);
    }

    public function usage(Request $request): JsonResponse
    {
        $in = $request->validate([
            'meter' => 'sometimes|nullable|string|max:48',
            'month' => ['sometimes', 'nullable', 'regex:/^\d{4}-?\d{2}$/'],
            'group_by' => 'sometimes|nullable|in:day,user,service',
        ]);
        $cid = $this->cid($request);
        $month = isset($in['month']) && $in['month'] ? str_replace('-', '', $in['month']) : EntitlementService::month();
        $groupBy = $in['group_by'] ?? 'day';
        $meter = $in['meter'] ?? null;
        if ($meter) {
            $this->catalog->meterOrFail($meter);
        }
        $finance = $this->finance($request);

        $expr = match ($groupBy) {
            'user' => 'user_id',
            'service' => 'service',
            default => 'DATE(created_at)',
        };
        $q = DB::table('usage_ledger')->where('company_id', $cid)->where('month', $month);
        if ($meter) {
            $q->where('meter_key', $meter);
        }
        $rows = $q->select([
            DB::raw($expr.' as k'),
            'meter_key',
            DB::raw('SUM(qty) as qty'), DB::raw('SUM(plan_qty + overflow_qty) as plan_qty'), DB::raw('SUM(pack_qty) as pack_qty'),
            DB::raw('SUM(overage_qty) as overage_qty'), DB::raw('SUM(overage_micros) as overage_micros'), DB::raw('COUNT(*) as records'),
        ])->groupBy(DB::raw($expr), 'meter_key')->orderBy('k')->get()->map(function ($r) use ($finance) {
            $row = [
                'key' => (string) $r->k, 'meter' => $r->meter_key, 'qty' => (int) $r->qty, 'plan_qty' => (int) $r->plan_qty,
                'pack_qty' => (int) $r->pack_qty, 'overage_qty' => (int) $r->overage_qty, 'records' => (int) $r->records,
            ];
            if ($finance) {
                $row['overage_cents'] = intdiv((int) $r->overage_micros, Accounts::MICROS_PER_CENT);
            }

            return $row;
        })->all();

        foreach ($rows as &$row) {
            $row['label'] = match ($groupBy) {
                'user' => $row['key'] === '0' ? '系统 / 未记录操作人' : '成员 #'.$row['key'],
                'service' => $row['key'] === '' ? '未知服务' : $row['key'],
                default => $row['key'],
            };
        }
        unset($row);
        $summaryQ = DB::table('usage_monthly')->where('company_id', $cid)->where('month', $month);
        if ($meter) {
            $summaryQ->where('meter_key', $meter);
        }
        $summary = $summaryQ->get()->map(function ($m) use ($finance) {
            $row = [
                'meter' => $m->meter_key, 'name' => $this->catalog->meter($m->meter_key)?->name, 'used' => (int) $m->used,
                'plan_used' => (int) $m->plan_used, 'pack_used' => (int) $m->pack_used, 'overage_qty' => (int) $m->overage_qty, 'reserved' => (int) $m->reserved,
            ];
            if ($finance) {
                $row['overage_cents'] = intdiv((int) $m->overage_micros, Accounts::MICROS_PER_CENT);
            }

            return $row;
        })->all();

        return Api::ok([
            'month' => $month, 'meter' => $meter, 'group_by' => $groupBy,
            'unit' => $meter ? $this->catalog->meter($meter)?->unit : null,
            'total' => array_sum(array_column($rows, 'qty')),
            'rows' => $rows, 'summary' => $summary,
        ]);
    }

    public function catalog(Request $request): JsonResponse
    {
        $cid = $this->cid($request);
        $finance = $this->finance($request);
        $ctx = $this->entitlements->context($cid);
        $settings = $ctx['settings'];
        $current = $ctx['sub'];

        $skus = DB::table('skus')->where('status', 1)->orderBy('id')->get()->groupBy('edition_code');
        // G2：点数模式下每个版本带上「每月送 N 点」（point_monthly，和点数钱包、开工冻结同一个数）；
        // 折成点数的老计量项（算力点、页面助手次数、识别、短信……）不再出现在版本额度里。非点数模式一字不变
        $pointsMode = \App\Billing\Points\PointsMode::on();
        $legacy = \App\Billing\Points\PointsMode::legacyHidden();
        $monthly = $pointsMode ? DB::table('point_monthly')->pluck('points', 'edition_code')->all() : [];
        $editions = [];
        foreach ($this->catalog->editions() as $code => $e) {
            if ((int) $e->status !== 1 || (! $e->sellable && $code !== 'FREE' && $code !== $current?->edition_code)) {
                continue;
            }
            $quotas = $this->catalog->currentQuotas($code);
            if ($pointsMode) {
                $quotas = array_diff_key($quotas, array_flip($legacy));
                $quotas = [\App\Billing\Points\PointsMode::METER => array_key_exists($code, $monthly) ? (int) $monthly[$code] : 0] + $quotas;
            }
            $row = [
                'code' => $code,
                'name' => $e->name,
                'rank' => (int) $e->rank,
                'sellable' => (bool) $e->sellable,
                'trial_allowed' => (bool) $e->trial_allowed,
                'description' => $e->description,
                'quotas' => array_filter($quotas, fn ($k) => ($this->catalog->meter($k)?->type ?? 'FEATURE') !== 'FEATURE', ARRAY_FILTER_USE_KEY),
                'features' => array_filter($quotas, fn ($k) => ($this->catalog->meter($k)?->type ?? '') === 'FEATURE', ARRAY_FILTER_USE_KEY),
                'meters' => array_filter($quotas, fn ($k) => ($this->catalog->meter($k)?->type ?? 'FEATURE') !== 'FEATURE', ARRAY_FILTER_USE_KEY),
                // 周期 → 价格（分）；没有的周期不能买；无财务权限时为 null
                'prices' => ($skus[$code] ?? collect())->mapWithKeys(fn ($s) => [$s->cycle => $finance ? (int) $s->price_cents : null])->all() + ['MONTH' => null, 'YEAR' => null],
                'skus' => ($skus[$code] ?? collect())->map(fn ($s) => [
                    'sku_code' => $s->code, 'cycle' => $s->cycle, 'months' => (int) $s->months,
                    'price_cents' => $finance ? (int) $s->price_cents : null,
                ])->values()->all(),
                'recommended' => $code === 'PRO',
                'trial_days' => $e->trial_allowed ? (int) config('billing.trial_days') : null,
                'is_current' => $current !== null && $current->edition_code === $code,
            ];
            if ($pointsMode) {
                $row['monthly_points'] = $quotas[\App\Billing\Points\PointsMode::METER];
            }
            $editions[] = $row;
        }
        $packs = DB::table('packs')->where('status', 1)->orderBy('sort')->get()->map(fn ($p) => [
            'code' => $p->code, 'name' => $p->name, 'meter' => $p->meter_key, 'amount' => (int) $p->amount, 'qty' => (int) $p->amount,
            'validity' => $p->validity === '12M' ? '12 个月' : '跟随主套餐到期',
            'validity_code' => $p->validity, 'price_cents' => $finance ? (int) $p->price_cents : null,
            'purchasable' => ! $ctx['exempt'] && $this->entitlements->rank($ctx) >= (int) $p->min_edition_rank && ! ($current?->is_trial) && ! in_array($current?->edition_code, ['INTERNAL', 'SANDBOX'], true),
        ])->all();
        $meters = [];
        $features = [];
        foreach ($this->catalog->meters() as $key => $m) {
            if ($key === 'api_calls') {
                continue; // 开放 API 还不存在（预留），不在对比表里展示
            }
            if ($pointsMode && in_array($key, $legacy, true)) {
                continue; // G2：点数模式下折成点数的老计量项不进对比表
            }
            if ($m->type === 'FEATURE') {
                $features[$key] = ['name' => $m->name];

                continue;
            }
            $meters[$key] = ['key' => $key, 'name' => $m->name, 'type' => $m->type, 'unit' => $m->unit, 'reverse' => (bool) $m->reverse];
        }
        $channelNames = ['ADMIN_CREDIT' => '后台入账', 'BANK_TRANSFER' => '对公转账', 'WECHAT_PAY' => '微信支付', 'ALIPAY' => '支付宝', 'HUIFU' => '扫码支付（微信/支付宝/云闪付）'];
        $channels = [];
        foreach ($this->channels->status() as $code => $on) {
            if ($code !== 'ADMIN_CREDIT') {
                $channels[] = ['code' => $code, 'name' => $channelNames[$code] ?? $code, 'enabled' => $on];
            }
        }

        return Api::ok([
            'current' => [
                'edition' => $current?->edition_code ?? ($ctx['exempt_reason']),
                'rank' => $this->entitlements->rank($ctx),
                'cycle' => $current?->cycle,
                'status' => $current?->status,
                'is_trial' => (bool) ($current?->is_trial ?? false),
                'expires_at' => $current?->expires_at ? Carbon::parse($current->expires_at)->toIso8601String() : null,
                'exempt' => $ctx['exempt'],
            ],
            'trial_available' => ! $ctx['exempt'] && $settings->trial_used_at === null && $current !== null && $current->edition_code === 'FREE',
            'editions' => $editions,
            'packs' => $packs,
            'meters' => $meters,
            'features' => $features,
            'channels' => $channels,
            'amounts_hidden' => ! $finance,
        ] + ($pointsMode ? ['points_mode' => true] : []));
    }

    public function settings(Request $request): JsonResponse
    {
        $cid = $this->cid($request);

        return Api::ok($this->presentSettings($cid, $this->finance($request)));
    }

    /** @return array<string, mixed> */
    private function presentSettings(int $cid, bool $finance): array
    {
        $s = $this->companies->settings($cid);
        $ctx = $this->entitlements->context($cid);
        $out = [
            'overage_mode' => $s->overage_mode,
            'overage_policy' => $s->overage_mode,
            'overage_allowed' => (int) ($ctx['quotas']['f_overage'] ?? 0) === 1,
            'can_overage' => (int) ($ctx['quotas']['f_overage'] ?? 0) === 1,
            'overage_suspended' => (bool) $s->overage_suspended,
            'overage_enabled' => $this->entitlements->overageEnabled($ctx),
            'alert_thresholds' => $this->companies->thresholds($s),
        ];
        if ($finance) {
            $out['low_balance_cents'] = $this->companies->lowBalanceCents($s);
            $out['finance_admin_ids'] = $this->companies->financeAdmins($s);
            // billing 不知道成员姓名，name 给 null，页面按 user_id 去对
            $out['finance_admins'] = array_map(static fn (int $id) => ['user_id' => $id, 'name' => null], $out['finance_admin_ids']);
            $out['auto_deduct_frozen'] = (bool) $s->auto_deduct_frozen;
        }

        return $out;
    }

    public function updateSettings(Request $request): JsonResponse
    {
        // 页面字段名：overage_policy、finance_admins:[{user_id}]
        $body = $request->all();
        if (isset($body['overage_policy']) && ! isset($body['overage_mode'])) {
            $body['overage_mode'] = $body['overage_policy'];
        }
        if (isset($body['finance_admins']) && is_array($body['finance_admins']) && ! isset($body['finance_admin_ids'])) {
            $body['finance_admin_ids'] = array_values(array_map(static fn ($x) => is_array($x) ? (int) ($x['user_id'] ?? 0) : (int) $x, $body['finance_admins']));
        }
        if (array_key_exists('low_balance_cents', $body) && $body['low_balance_cents'] === null) {
            $body['low_balance_cents'] = 0;
        }
        $request->replace($body);
        $in = $request->validate([
            'overage_mode' => 'sometimes|in:STOP,BALANCE',
            'alert_thresholds' => 'sometimes|array|max:5',
            'alert_thresholds.*' => 'integer|min:1|max:100',
            'low_balance_cents' => 'sometimes|integer|min:0|max:100000000',
            'finance_admin_ids' => 'sometimes|array|max:20',
            'finance_admin_ids.*' => 'integer|min:1',
        ]);
        $cid = $this->cid($request);
        $ctx = $this->entitlements->context($cid);
        if (($in['overage_mode'] ?? null) === 'BALANCE' && (int) ($ctx['quotas']['f_overage'] ?? 0) !== 1) {
            // D2：免费版、基础版只能停用
            throw BillingException::featureNotInPlan(['feature' => 'f_overage', 'name' => '允许「余额续用」', 'upgrade_to' => $this->catalog->upgradeTarget('f_overage', 1, $this->entitlements->rank($ctx))]);
        }
        $before = $this->presentSettings($cid, true);
        $row = ['updated_at' => now()];
        if (isset($in['overage_mode'])) {
            $row['overage_mode'] = $in['overage_mode'];
        }
        if (isset($in['alert_thresholds'])) {
            $t = array_values(array_unique(array_map('intval', $in['alert_thresholds'])));
            sort($t);
            $row['alert_thresholds'] = json_encode($t);
        }
        if (array_key_exists('low_balance_cents', $in)) {
            $row['low_balance_cents'] = (int) $in['low_balance_cents'];
        }
        if (isset($in['finance_admin_ids'])) {
            $row['finance_admin_ids'] = json_encode(array_values(array_unique(array_map('intval', $in['finance_admin_ids']))));
        }
        DB::table('company_settings')->where('company_id', $cid)->update($row);
        $after = $this->presentSettings($cid, true);
        $this->audit->log($request, 'settings.update', 'company', $cid, $before, $after);

        return Api::ok($after);
    }

    /** 专业版试用 14 天，每家一次（超管） */
    public function trial(Request $request): JsonResponse
    {
        $cid = $this->cid($request);
        $ctx = $this->entitlements->context($cid);
        if ($ctx['exempt']) {
            throw BillingException::conflict('BILLING_EXEMPT', '这家企业不计费，不需要试用');
        }
        $editionCode = (string) config('billing.trial_edition', 'PRO');
        $asked = strtoupper((string) $request->input('edition', $editionCode));
        if ($asked !== $editionCode) {
            throw BillingException::conflict('TRIAL_NOT_ALLOWED', '只有'.$editionCode.'能试用');
        }
        $edition = $this->catalog->editionOrFail($editionCode);
        if (! $edition->trial_allowed) {
            throw BillingException::conflict('TRIAL_NOT_ALLOWED', '这个版本不提供试用');
        }
        DB::transaction(function () use ($cid, $edition, $request): void {
            $settings = $this->companies->lock($cid);
            if ($settings->trial_used_at !== null) {
                throw BillingException::conflict('TRIAL_USED', '每家企业只能试用一次');
            }
            $sub = DB::table('subscriptions')->where('company_id', $cid)->lockForUpdate()->first();
            if ($sub === null || $sub->edition_code !== 'FREE') {
                throw BillingException::conflict('TRIAL_NOT_ALLOWED', '只有免费版能申请试用');
            }
            $expires = now()->addDays((int) config('billing.trial_days'));
            $this->subscriptions->apply($sub, [
                'edition_code' => $edition->code, 'edition_version' => (int) $edition->version, 'cycle' => null,
                'status' => 'ACTIVE', 'is_trial' => true, 'started_at' => now(), 'expires_at' => $expires,
                // 试用到期直接回免费版，不给宽限
                'grace_ends_at' => $expires, 'source' => 'TRIAL',
            ], 'TRIAL', null, (int) $request->attributes->get('user_id'), '专业版试用');
            DB::table('company_settings')->where('company_id', $cid)->update(['trial_used_at' => now(), 'updated_at' => now()]);
        });
        $this->audit->log($request, 'trial.start', 'company', $cid, null, ['edition' => $editionCode]);
        $this->sync->syncCompany($cid);

        return Api::ok($this->entitlements->snapshot($cid));
    }
}
