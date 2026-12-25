<?php

namespace App\Billing\Upstream;

use App\Billing\AlertService;
use App\Billing\Catalog;
use App\Billing\CompanyRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 把 billing 的版本 / 订阅写回上游（§6），让 company-service、datafactory 现有的成员、管理员、系统数、数据工厂卡片限制
 * 在 billing 不可用时仍然大致正确。上游代码一行不改，只调现成接口：
 *
 *  1. 版本 → rules-service 套餐（billing:sync-upstream-plans）：
 *     GET /api/v1/plans?limit=200 找同 code 的套餐；没有就 POST /api/v1/plans 新建，有就 PUT /api/v1/plans/{id} 更新配额。
 *     INTERNAL 不另建，对应上游已有的 UNLIMITED（id=100，code 由 BILLING_UPSTREAM_INTERNAL_PLAN_CODE 配置）。
 *     上游配额键只有 PlanQuotaKeys 的 10 个，-1（不限）写成 2,000,000,000（上游没有 -1 的约定）。
 *  2. 订阅 → company-service（每次订阅变化后；失败的由 billing:settle 每分钟重试）：
 *     上游当前套餐和目标不同：POST /api/v1/platform/customers/{id}/change-plan（双写 companies.plan_id）；
 *     相同而到期变了：POST /api/v1/platform/customers/{id}/extend-period。
 *     平台企业（上游拒绝改）、身份桥企业跳过。
 *     上游明确说企业不存在、是沙箱的，也标跳过，不再每 10 分钟重试；订阅以后有变化会重新置 PENDING 再同步一次。
 */
class UpstreamSync
{
    /** billing 计量项 → 上游 PlanQuotaKeys */
    public const QUOTA_MAP = [
        'max_super_admins' => 'max_super_admins',
        'max_admins' => 'max_admins',
        'max_employees' => 'max_employees',
        'max_cube_systems' => 'max_cube_systems',
        'max_records' => 'max_records',
        'attachment_storage_mb' => 'storage_mb',
        'single_file_mb' => 'single_file_mb',
        'data_factory_cards' => 'data_factory_cards',
        'ai_traffic_quota' => 'ai_points',
        // 上游「可安装产品数」billing 不管，跟系统数走
        'max_install_products' => 'max_cube_systems',
    ];

    /** 上游 PlanFeatureKeys：billing 不管的一律开（后端本来也没人读这些开关，见 study/04 §3.4） */
    public const FEATURE_KEYS = ['permissionConfig', 'formDesigner', 'formPublish', 'approvalFlow', 'messagePush', 'qrSettings', 'productCenterAccess', 'operationLog', 'apiAccess', 'dedicatedSupport'];

    public function __construct(
        private readonly UpstreamClient $client,
        private readonly Catalog $catalog,
        private readonly CompanyRegistry $companies,
        private readonly AlertService $alerts,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('billing.upstream_sync');
    }

    /**
     * 版本 → 上游套餐。返回每个版本的结果。上游不可用时不抛，结果里写明。
     *
     * @return array<string, array{status:string, plan_id:?int, message:?string}>
     */
    public function syncPlans(bool $dryRun = false): array
    {
        $out = [];
        try {
            $plans = $this->client->listPlans();
        } catch (Throwable $e) {
            foreach (array_keys($this->catalog->editions()) as $code) {
                $out[$code] = ['status' => 'UNAVAILABLE', 'plan_id' => null, 'message' => $e->getMessage()];
            }

            return $out;
        }
        $byCode = [];
        foreach ($plans as $p) {
            if (isset($p['code'], $p['id']) && empty($p['deleted_at'])) {
                $byCode[(string) $p['code']] ??= (int) $p['id'];
            }
        }

        foreach ($this->catalog->editions() as $code => $edition) {
            if ($code === 'SANDBOX') {
                // 沙箱版只在 billing 里用，不建上游套餐（product/13 H8）
                $out[$code] = ['status' => 'SKIPPED', 'plan_id' => null, 'message' => '沙箱版不写回上游'];

                continue;
            }
            if ((int) $edition->status !== 1 && $edition->upstream_plan_id === null) {
                // 已停用、也从没写过上游的版本（如 2026-12-23 下架的 JDY1～JDY8）：不去上游新建
                $out[$code] = ['status' => 'SKIPPED', 'plan_id' => null, 'message' => '版本已停用，不写回上游'];

                continue;
            }
            $upCode = $code === 'INTERNAL' ? (string) config('billing.upstream_internal_plan_code', 'UNLIMITED') : $code;
            $planId = $byCode[$upCode] ?? null;
            try {
                if ($code === 'INTERNAL') {
                    // 内部无限版：只认上游已有的 UNLIMITED，不改它的配额（存量企业都在上面）
                    $status = $planId ? 'MAPPED' : 'MISSING';
                    $msg = $planId ? null : '上游没有 '.$upCode.' 套餐，内部无限版不写回上游';
                } elseif ($dryRun) {
                    $status = $planId ? 'WOULD_UPDATE' : 'WOULD_CREATE';
                    $msg = null;
                } elseif ($planId) {
                    $this->client->updatePlan($planId, $this->planPayload($edition, false));
                    $status = 'UPDATED';
                    $msg = null;
                } else {
                    $created = $this->client->createPlan($this->planPayload($edition, true));
                    $planId = (int) ($created['id'] ?? 0) ?: null;
                    $status = $planId ? 'CREATED' : 'FAILED';
                    $msg = $planId ? null : '上游新建套餐没有返回 id';
                }
                if ($planId && ! $dryRun) {
                    DB::table('editions')->where('code', $code)->update(['upstream_plan_id' => $planId, 'updated_at' => now()]);
                }
                $out[$code] = ['status' => $status, 'plan_id' => $planId, 'message' => $msg];
            } catch (Throwable $e) {
                $out[$code] = ['status' => 'FAILED', 'plan_id' => $planId, 'message' => $e->getMessage()];
            }
        }
        $this->catalog->flush();

        return $out;
    }

    /** @return array<string, mixed> */
    public function planPayload(object $edition, bool $creating): array
    {
        $quotas = $this->catalog->currentQuotas($edition->code);
        $unlimited = (int) config('billing.upstream_unlimited_value');
        $inUse = [$quotas];
        foreach (DB::table('subscriptions')->where('edition_code', $edition->code)->where('edition_version', '<>', (int) $edition->version)->distinct()->pluck('edition_version') as $ver) {
            $inUse[] = $this->catalog->quotas((string) $edition->code, (int) $ver);
        }
        $q = [];
        foreach (self::QUOTA_MAP as $upKey => $meter) {
            // 上游一档只有一份额度，而老企业还在旧额度版本上：取「当前版本 + 还有企业在用的旧版本」里最大的，免得 billing 不可用时老企业被降额
            $v = max(array_map(static fn (array $x): int => (int) ($x[$meter] ?? 0) === -1 ? $unlimited : max(0, (int) ($x[$meter] ?? 0)), $inUse));
            $q[] = ['quota_key' => $upKey, 'quota_value' => $v];
        }
        $f = [];
        foreach (self::FEATURE_KEYS as $k) {
            $on = match ($k) {
                'messagePush' => (int) ($quotas['f_message_push'] ?? 0) >= 1,
                'apiAccess' => (int) ($quotas['api_calls'] ?? 0) !== 0,
                'dedicatedSupport' => in_array($edition->code, ['FLAGSHIP', 'INTERNAL'], true),
                default => true,
            };
            $f[] = ['feature_key' => $k, 'enabled' => $on ? 1 : 0];
        }
        $yearly = $this->catalog->skuFor($edition->code, 'YEAR');
        $monthly = $this->catalog->skuFor($edition->code, 'MONTH');
        $price = $monthly ?? $yearly;
        $payload = [
            'name' => $edition->name,
            'plan_type' => 'account',
            'charge_mode' => $edition->code === 'FREE' ? 'free' : 'paid',
            'price_type' => $edition->code === 'FREE' ? '免费' : ($monthly ? '按月' : '按年'),
            'price' => $price ? round((int) $price->price_cents / 100, 2) : 0,
            'discount_price' => $price ? round((int) $price->price_cents / 100, 2) : 0,
            // 到期由 billing 每次改套餐时显式传 expires_at；这里的天数只给上游页面展示
            'default_days' => $edition->code === 'FREE' ? 0 : ($monthly ? 30 : 365),
            'grace_days' => $edition->code === 'FREE' ? 0 : (int) config('billing.grace_days'),
            'status' => 1,
            'confirmed' => 1,
            'sort_order' => min(9999, 200 + (int) $edition->rank),
            'description' => '由 billing-service 维护（'.$edition->code.'），请在平台「套餐与价格」里改',
            'extra_json' => ['managed_by' => 'billing-service', 'billing_edition' => $edition->code, 'public_sale' => (bool) $edition->sellable, 'internal_only' => false],
            'quotas' => $q,
            'features' => $f,
        ];
        if ($creating) {
            $payload['code'] = $edition->code;
            $payload['default_plan'] = 0;
        }

        return $payload;
    }

    /**
     * 订阅 → 上游。不抛异常，结果写在 subscriptions.upstream_sync_status / upstream_sync_error。
     */
    public function syncCompany(int $companyId): string
    {
        $sub = DB::table('subscriptions')->where('company_id', $companyId)->first();
        if ($sub === null) {
            return 'NONE';
        }
        $mark = function (string $status, ?string $error = null, ?int $planId = null) use ($sub): string {
            $row = ['upstream_sync_status' => $status, 'upstream_sync_error' => $error !== null ? mb_substr($error, 0, 500) : null, 'updated_at' => now()];
            if ($status === 'OK') {
                $row['upstream_synced_at'] = now();
                $row['upstream_plan_id'] = $planId;
            }
            // 同步期间订阅又变了：不要把新的 PENDING 盖成 OK
            DB::table('subscriptions')->where('id', $sub->id)->where('revision', $sub->revision)->update($row);

            return $status;
        };

        if (! $this->enabled()) {
            return $mark('SKIPPED', '写回上游已关闭（BILLING_UPSTREAM_SYNC=false）');
        }
        if ($this->companies->isPlatform($companyId) || $this->companies->isBridge($companyId)) {
            return $mark('SKIPPED', '平台 / 身份桥企业不写回');
        }
        if ($sub->edition_code === 'SANDBOX') {
            // 沙箱企业不回写上游 plan（product/13 H8）
            return $mark('SKIPPED', '沙箱企业不写回');
        }
        $edition = $this->catalog->edition((string) $sub->edition_code);
        $planId = $edition?->upstream_plan_id ? (int) $edition->upstream_plan_id : null;
        if ($planId === null) {
            return $mark('FAILED', '版本 '.$sub->edition_code.' 还没有对应的上游套餐，先跑 php artisan billing:sync-upstream-plans');
        }

        $expires = $sub->expires_at ? Carbon::parse($sub->expires_at) : null;
        $grace = $sub->grace_ends_at ? Carbon::parse($sub->grace_ends_at) : null;
        $remark = 'billing-service：'.$sub->edition_code.($sub->last_order_no ? ' 订单 '.$sub->last_order_no : '').' r'.$sub->revision;
        try {
            if ((int) $sub->upstream_plan_id === $planId) {
                if ($expires !== null) {
                    $this->client->extendPeriod($companyId, array_filter([
                        'expires_at' => $expires->toDateTimeString(),
                        'grace_ends_at' => $grace?->toDateTimeString(),
                        'remark' => $remark,
                        'adjust_reason' => 'billing',
                        'operator_name' => 'billing-service',
                    ], static fn ($v) => $v !== null));
                }
            } else {
                $guard = $this->unlimitedGuard($sub, $edition);
                if ($guard !== null) {
                    return $guard === 'HEALED' ? 'OK' : $mark('BLOCKED', '上游是无限套餐（UNLIMITED），不自动改成 '.$sub->edition_code.'；要改请平台显式指派');
                }
                $payload = [
                    'plan_id' => $planId,
                    'plan_code' => $edition->code === 'INTERNAL' ? (string) config('billing.upstream_internal_plan_code') : $edition->code,
                    'plan_name' => $edition->name,
                    'default_days' => 0,
                    'grace_days' => $expires ? (int) config('billing.grace_days') : 0,
                    'charge_mode' => in_array($edition->code, ['FREE', 'INTERNAL'], true) ? 'free' : 'paid_billing',
                    'started_at' => $sub->started_at ? Carbon::parse($sub->started_at)->toDateTimeString() : null,
                    'expires_at' => $expires?->toDateTimeString(),
                    'grace_ends_at' => $grace?->toDateTimeString(),
                    'remark' => $remark,
                    'operator_name' => 'billing-service',
                ];
                try {
                    $this->client->changePlan($companyId, array_filter($payload, static fn ($v) => $v !== null));
                } catch (Throwable $e) {
                    // 上游已经是这个套餐（本地不知道，比如第一次同步）：改走改到期
                    if (! str_contains($e->getMessage(), 'already on this plan')) {
                        throw $e;
                    }
                    if ($expires !== null) {
                        $this->client->extendPeriod($companyId, array_filter([
                            'expires_at' => $expires->toDateTimeString(), 'grace_ends_at' => $grace?->toDateTimeString(),
                            'remark' => $remark, 'operator_name' => 'billing-service',
                        ], static fn ($v) => $v !== null));
                    }
                }
            }
        } catch (Throwable $e) {
            Log::warning('billing.upstream_sync.failed', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            $reason = $this->permanentReason($companyId, $e);

            return $reason !== null ? $mark('SKIPPED', $reason) : $mark('FAILED', $e->getMessage());
        }

        return $mark('OK', null, $planId);
    }

    /** 再试也不会成功的原因；临时错误（超时、5xx、限流）和认不准的一律返回 null，照旧重试 */
    private function permanentReason(int $companyId, Throwable $e): ?string
    {
        if (! $e instanceof UpstreamHttpException) {
            return null;
        }
        if ($e->status === 403 && $e->errorCode === 'SANDBOX_ORG_READONLY') {
            return '沙箱企业不写回（上游拒绝）';
        }
        if (in_array($e->status, [404, 422], true)) {
            // 报错文字会随语言变，不靠它判断：直接问上游这家企业还在不在
            try {
                return $this->client->companyMissing($companyId) ? '企业不存在，不写回' : null;
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * 复核 P1-3：上游还在 UNLIMITED(100) 上的企业，只有平台显式指派（source=ADMIN_ASSIGN）才能被改成别的套餐；
     * 自动开的免费版、回落、试用、订单都不行。返回 null = 可以写回；'HEALED' = 本地误开的免费版已改成 INTERNAL；
     * 'BLOCKED' = 拦下（不写回，告警给平台人工处理）。问不到上游时抛异常（记 FAILED，稍后重试）。
     */
    private function unlimitedGuard(object $sub, object $edition): ?string
    {
        if ($edition->code === 'INTERNAL' || $sub->source === 'ADMIN_ASSIGN') {
            return null;
        }
        // 写操作前要新鲜的上游状态，不用缓存
        $snap = $this->client->subscriptionSnapshot((int) $sub->company_id);
        if (! CompanyRegistry::isUnlimitedUpstreamPlan($snap)) {
            return null;
        }
        $cid = (int) $sub->company_id;
        if ($sub->source === 'AUTO_FREE' && $sub->edition_code === 'FREE') {
            // 首次查询时误开的免费版（比如当时上游没问到）：改成 INTERNAL，和存量迁移一样，上游不用动
            $subs = app(\App\Billing\SubscriptionService::class);
            $subs->assign($cid, 'INTERNAL', null, null, 0, '上游是无限套餐，自动开的免费版改为内部无限版', 'MIGRATION');
            DB::table('subscriptions')->where('company_id', $cid)->update([
                'upstream_plan_id' => (int) ($snap['plan_id'] ?? 0) ?: null, 'upstream_sync_status' => 'OK',
                'upstream_synced_at' => now(), 'upstream_sync_error' => null, 'updated_at' => now(),
            ]);

            return 'HEALED';
        }
        $this->alerts->raise(null, 'WARN', 'UPSTREAM_SYNC_BLOCKED', '企业 '.$cid.' 上游是无限套餐，没有自动改成 '.$sub->edition_code,
            '只有平台显式指派才能改无限套餐企业的上游套餐，请核查后在平台端指派。', ['company_id' => $cid, 'edition' => $sub->edition_code, 'source' => $sub->source],
            'upstream-blocked:'.$cid.':'.$sub->revision);

        return 'BLOCKED';
    }

    /** 待同步 / 失败超过 10 分钟的，重试一批 */
    public function syncPending(int $limit = 50): int
    {
        $ids = DB::table('subscriptions')
            ->where(fn ($q) => $q->where('upstream_sync_status', 'PENDING')
                ->orWhere(fn ($q2) => $q2->where('upstream_sync_status', 'FAILED')->where('updated_at', '<', now()->subMinutes(10))))
            ->orderBy('updated_at')->limit($limit)->pluck('company_id');
        foreach ($ids as $cid) {
            $this->syncCompany((int) $cid);
        }

        return count($ids);
    }
}
