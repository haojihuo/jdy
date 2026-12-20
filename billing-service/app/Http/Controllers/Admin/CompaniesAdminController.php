<?php

namespace App\Http\Controllers\Admin;

use App\Billing\AuditLogger;
use App\Billing\Catalog;
use App\Billing\CompanyRegistry;
use App\Billing\EntitlementService;
use App\Billing\SubscriptionService;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use App\Billing\Upstream\UpstreamClient;
use App\Billing\Upstream\UpstreamSync;
use App\Billing\WalletService;
use App\Http\Controllers\Controller;
use App\Http\Controllers\EnterpriseController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/** 平台端：企业的订阅、余额、用量；指派版本；赠送额度；企业标记（§5.4） */
class CompaniesAdminController extends Controller
{
    public function __construct(
        private readonly Catalog $catalog,
        private readonly CompanyRegistry $companies,
        private readonly EntitlementService $entitlements,
        private readonly SubscriptionService $subscriptions,
        private readonly WalletService $wallets,
        private readonly UpstreamSync $sync,
        private readonly UpstreamClient $upstream,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * 企业列表：billing 只知道企业号，名称问 company-service（问不到就只回编号）。
     * keyword：纯数字按企业号；否则按版本 code，或交给 company-service 按名称匹配。
     */
    public function index(Request $request): JsonResponse
    {
        $in = $request->validate([
            'keyword' => 'sometimes|nullable|string|max:64',
            'edition' => 'sometimes|nullable|string|max:32',
            'page' => 'sometimes|integer|min:1',
            'limit' => 'sometimes|integer|min:1|max:100',
        ]);
        $keyword = trim((string) ($in['keyword'] ?? ''));
        $q = DB::table('subscriptions as s')->leftJoin('wallets as w', 'w.company_id', '=', 's.company_id')
            ->select('s.*', 'w.cash_cents', 'w.gift_cents', 'w.frozen_cents', 'w.overage_pending_micros');
        if (! empty($in['edition'])) {
            $q->where('s.edition_code', strtoupper($in['edition']));
        } elseif (strtoupper($keyword) !== 'SANDBOX') {
            // 沙箱企业不进平台客户列表（product/13 H8）；明确按 SANDBOX 筛时才列
            $q->where('s.edition_code', '<>', 'SANDBOX');
        }
        $nameFilter = null;
        if ($keyword !== '') {
            if (ctype_digit($keyword)) {
                $q->where('s.company_id', (int) $keyword);
            } elseif ($this->catalog->edition(strtoupper($keyword))) {
                $q->where('s.edition_code', strtoupper($keyword));
            } else {
                $nameFilter = $keyword;
            }
        }
        $limit = (int) ($in['limit'] ?? 20);
        $page = (int) ($in['page'] ?? 1);

        if ($nameFilter !== null) {
            // 按名称：先拿全部企业号去问名称（一次最多 500 个），本地筛
            $all = (clone $q)->orderByDesc('s.id')->limit(500)->get();
            $names = $this->names($all->pluck('company_id')->map(fn ($v) => (int) $v)->all());
            $rows = $all->filter(fn ($r) => str_contains((string) ($names[(int) $r->company_id] ?? ''), $nameFilter))->values();
            $total = $rows->count();
            $rows = $rows->forPage($page, $limit)->values();
        } else {
            $total = (clone $q)->count();
            $rows = $q->orderByDesc('s.id')->forPage($page, $limit)->get();
            $names = $this->names($rows->pluck('company_id')->map(fn ($v) => (int) $v)->all());
        }

        $items = $rows->map(fn ($r) => [
            'company_id' => (int) $r->company_id,
            'company_name' => $names[(int) $r->company_id] ?? null,
            'edition' => $r->edition_code,
            'edition_code' => $r->edition_code,
            'edition_name' => $this->catalog->edition((string) $r->edition_code)?->name,
            'exempt' => $r->edition_code === 'INTERNAL' || $this->companies->isBridge((int) $r->company_id),
            'exempt_reason' => $r->edition_code === 'INTERNAL' ? 'INTERNAL' : ($this->companies->isBridge((int) $r->company_id) ? 'BRIDGE' : null),
            'status' => $r->is_trial ? 'TRIAL' : $r->status,
            'is_trial' => (bool) $r->is_trial,
            'expires_at' => $r->expires_at ? Carbon::parse($r->expires_at)->toIso8601String() : null,
            'pending_edition' => $r->pending_edition_code,
            'cash_cents' => (int) ($r->cash_cents ?? 0),
            'gift_cents' => (int) ($r->gift_cents ?? 0),
            'frozen_cents' => (int) ($r->frozen_cents ?? 0),
            'upstream_sync_status' => $r->upstream_sync_status,
        ])->all();

        return Api::ok(['items' => $items, 'total' => $total, 'page' => $page, 'limit' => $limit]);
    }

    /** @param list<int> $ids @return array<int, string> */
    private function names(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        try {
            $r = $this->upstream->resolveNames(array_slice($ids, 0, 500));
            $out = [];
            foreach ((array) ($r['items'] ?? []) as $it) {
                $out[(int) ($it['company_id'] ?? 0)] = (string) ($it['company_name'] ?? '');
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /** 企业详情：形状按平台端页面的 CompanyDetail；旧字段（entitlements、settings、usage、orders、subscription_logs）一并给 */
    public function show(int $id): JsonResponse
    {
        $snap = $this->entitlements->snapshot($id);
        $sub = $this->subscriptions->find($id);
        $settings = $this->companies->settings($id);
        $wallet = $this->wallets->get($id);
        $isPlatform = $snap['exempt_reason'] === 'PLATFORM';
        $isBridge = $snap['exempt_reason'] === 'BRIDGE';
        $iso = static fn ($v) => $v ? Carbon::parse($v)->toIso8601String() : null;
        $instances = DB::table('pack_instances')->where('company_id', $id)->orderByDesc('id')->limit(100)->get();
        $meterTypes = array_map(fn ($m) => $m->type, $this->catalog->meters());

        return Api::ok([
            'company_id' => $id,
            'company_name' => $this->names([$id])[$id] ?? null,
            'company' => ['id' => $id, 'name' => $this->names([$id])[$id] ?? ('企业 #'.$id), 'is_platform' => $isPlatform, 'is_bridge' => $isBridge],
            'subscription' => $sub === null ? null : [
                'edition_code' => $sub->edition_code,
                'edition_name' => $this->catalog->edition((string) $sub->edition_code)?->name,
                'template_version' => (int) $sub->edition_version,
                'status' => $sub->is_trial ? 'TRIAL' : $sub->status,
                'cycle' => $sub->cycle,
                'started_at' => $iso($sub->started_at),
                'expires_at' => $iso($sub->expires_at),
                'grace_until' => $iso($sub->grace_ends_at),
                'pending_edition_code' => $sub->pending_edition_code,
                'source' => $sub->source,
                'upstream_plan_id' => $sub->upstream_plan_id,
                'upstream_sync_status' => $sub->upstream_sync_status,
                'upstream_sync_error' => $sub->upstream_sync_error,
            ],
            'wallet' => EnterpriseController::presentWallet($wallet) + [
                'pending_micros' => (int) $wallet->overage_pending_micros,
                'auto_debit_frozen' => (bool) $settings->auto_deduct_frozen,
            ],
            'overage_enabled' => $snap['overage_enabled'],
            'exempt' => $snap['exempt'],
            'exempt_reason' => $snap['exempt_reason'],
            'meters' => $snap['meters'],
            'features' => $snap['features'],
            'grants' => $instances->where('source', 'GRANT')->values()->map(fn ($p) => [
                'id' => (int) $p->id, 'meter' => $p->meter_key, 'qty' => (int) $p->total,
                'remaining' => ($meterTypes[$p->meter_key] ?? '') === 'FLOW' ? (int) $p->total - (int) $p->used : null,
                'expires_at' => $iso($p->expires_at), 'reason' => $p->remark, 'operator_id' => (int) $p->created_by, 'operator_name' => null,
                'created_at' => $iso($p->created_at),
            ])->all(),
            'packs' => $instances->where('source', 'ORDER')->values()->map(fn ($p) => [
                'code' => $p->pack_code, 'name' => DB::table('packs')->where('code', $p->pack_code)->value('name'), 'meter' => $p->meter_key,
                'qty' => (int) $p->total, 'remaining' => ($meterTypes[$p->meter_key] ?? '') === 'FLOW' ? (int) $p->total - (int) $p->used : null,
                'expires_at' => $iso($p->expires_at), 'order_no' => $p->order_no,
            ])->all(),
            'entitlements' => $snap,
            'settings' => [
                'is_platform' => $isPlatform,
                'is_bridge' => $isBridge,
                'overage_mode' => $settings->overage_mode,
                'overage_suspended' => (bool) $settings->overage_suspended,
                'auto_deduct_frozen' => (bool) $settings->auto_deduct_frozen,
                'frozen_reason' => $settings->frozen_reason,
                'trial_used_at' => $settings->trial_used_at,
                'finance_admin_ids' => $this->companies->financeAdmins($settings),
            ],
            'usage' => DB::table('usage_monthly')->where('company_id', $id)->orderByDesc('month')->limit(100)->get(),
            'orders' => DB::table('orders')->where('company_id', $id)->orderByDesc('id')->limit(20)->get(),
            'subscription_logs' => DB::table('subscription_logs')->where('company_id', $id)->orderByDesc('id')->limit(20)->get(),
        ]);
    }

    /** 'YYYY-MM-DD' 这种只有日期的，按当天 23:59:59 算 */
    private function dateEnd(?string $v): ?Carbon
    {
        if ($v === null || $v === '') {
            return null;
        }

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? Carbon::parse($v)->endOfDay() : Carbon::parse($v);
    }

    public function assign(Request $request, int $id): JsonResponse
    {
        $in = $request->validate([
            'edition_code' => 'required|string|max:32',
            'expires_at' => 'sometimes|nullable|date',
            'cycle' => 'sometimes|nullable|in:MONTH,YEAR',
            'remark' => 'required_without:reason|nullable|string|max:255',
            'reason' => 'required_without:remark|nullable|string|max:255',
        ]);
        $remark = $in['remark'] ?? $in['reason'];
        $before = $this->subscriptions->find($id);
        $expires = $this->dateEnd($in['expires_at'] ?? null);
        $sub = $this->subscriptions->assign($id, strtoupper($in['edition_code']), $expires, $in['cycle'] ?? null, (int) $request->attributes->get('user_id'), $remark);
        $warnings = $sub->warnings ?? [];
        unset($sub->warnings);
        $this->audit->log($request, 'admin.subscription.assign', 'company', $id, $before, ['subscription' => $sub, 'warnings' => $warnings]);
        $this->sync->syncCompany($id);

        // warnings：比如保留了已付款的到期降级（复核 P2-3），页面应该提示出来
        return Api::ok((array) DB::table('subscriptions')->where('company_id', $id)->first() + ['warnings' => $warnings]);
    }

    public function grant(Request $request, int $id): JsonResponse
    {
        $in = $request->validate([
            'meter' => 'required|string|max:48',
            'qty' => 'required|integer|min:1|max:'.\App\Billing\Support\Limits::MAX_QTY,
            'expires_at' => 'sometimes|nullable|date',
            'days' => 'sometimes|nullable|integer|min:1|max:3650',
            'remark' => 'required_without:reason|nullable|string|max:255',
            'reason' => 'required_without:remark|nullable|string|max:255',
        ]);
        $in['remark'] = $in['remark'] ?? $in['reason'];
        $m = $this->catalog->meterOrFail($in['meter']);
        if (! in_array($m->type, ['FLOW', 'STOCK'], true)) {
            throw BillingException::invalid('GRANT_METER_INVALID', '只能赠送月度用量或存量类计量项');
        }
        $expires = $this->dateEnd($in['expires_at'] ?? null) ?? now()->addDays((int) ($in['days'] ?? 365));
        if ($expires->lte(now())) {
            throw BillingException::invalid('INVALID_EXPIRES_AT', '有效期必须晚于现在');
        }
        \App\Billing\Support\Limits::date($expires);
        $pid = DB::table('pack_instances')->insertGetId([
            'company_id' => $id, 'pack_code' => null, 'meter_key' => $m->key, 'total' => (int) $in['qty'], 'used' => 0,
            'source' => 'GRANT', 'starts_at' => now(), 'expires_at' => $expires, 'remark' => $in['remark'],
            'created_by' => (int) $request->attributes->get('user_id'), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $row = DB::table('pack_instances')->where('id', $pid)->first();
        $this->audit->log($request, 'admin.grant', 'company', $id, null, $row);

        return Api::ok($row);
    }

    /**
     * 企业标记：解冻自动扣费、恢复续用（核查后人工操作）。
     * 复核 P2-7：平台企业 / 身份桥企业标记会让这家企业全面免计费，单个平台管理员不能再从接口改（页面也没用到）；
     * 只能在部署配置里改（BILLING_PLATFORM_COMPANY_IDS / PLATFORM_COMPANY_ID、BILLING_BRIDGE_COMPANY_IDS），
     * 或由 company-service 的平台认定自动带过来。传了 is_platform / is_bridge 一律 422 FLAG_NOT_EDITABLE（并记审计）。
     */
    public function flags(Request $request, int $id): JsonResponse
    {
        if ($request->has('is_platform') || $request->has('is_bridge')) {
            $this->audit->log($request, 'admin.company.flags.denied', 'company', $id, null, ['payload' => $request->only(['is_platform', 'is_bridge', 'remark'])]);
            throw BillingException::invalid('FLAG_NOT_EDITABLE', '平台企业 / 身份桥企业标记不能在页面改，请改部署配置（BILLING_PLATFORM_COMPANY_IDS、BILLING_BRIDGE_COMPANY_IDS）');
        }
        $in = $request->validate([
            'auto_deduct_frozen' => 'sometimes|boolean',
            'overage_suspended' => 'sometimes|boolean',
            'remark' => 'required|string|max:255',
        ]);
        $before = $this->companies->settings($id);
        $row = array_intersect_key($in, array_flip(['auto_deduct_frozen', 'overage_suspended']));
        if (($in['auto_deduct_frozen'] ?? null) === false) {
            $row['frozen_reason'] = null;
            // 核查完解冻 = 该企业的对账告警都算已处理
            DB::table('alerts')->where('company_id', $id)->where('type', 'RECONCILE_MISMATCH')->whereNull('resolved_at')->update(['resolved_at' => now(), 'updated_at' => now()]);
        }
        DB::table('company_settings')->where('company_id', $id)->update($row + ['updated_at' => now()]);
        $after = $this->companies->settings($id);
        $this->audit->log($request, 'admin.company.flags', 'company', $id, $before, ['settings' => $after, 'remark' => $in['remark']]);

        return Api::ok($after);
    }
}
