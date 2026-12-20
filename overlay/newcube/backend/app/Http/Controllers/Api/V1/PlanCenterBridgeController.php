<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ForwardsServiceAuthorization;
use App\Http\Controllers\Controller;
use App\Services\BridgePlan\BridgePlanClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 企业侧「套餐中心」（jdy2 overlay 新增文件）。
 *
 *  GET /api/v1/plan-center/overview
 *
 * 上游的 GET /api/v1/plans 是平台「套餐配置」用的增删改查，网关只放行企业超管，且返回完整后台字段；
 * 这里给企业所有成员一个只读视图：当前订阅、当前套餐的额度与已用量、功能开关、平台标记为对外售卖的套餐。
 * 只聚合已有接口，不改任何上游类、不建表：
 *   - 订阅快照   company-service  GET /api/v1/companies/me/subscription
 *   - 额度已用量  company-service  GET /api/v1/internal/plan-center/usage（overlay 新增）
 *                datafactory     GET /api/v1/flows/quota
 *   - 套餐目录   rules-service    GET /api/v1/plans、/api/v1/plans/{id}
 *   - 普惠智巡绑定 / 套餐快照  bridge-service GET /internal/tenant-plan（契约 v1.2 §4.5；已绑定的企业不出售卖目录）
 * 某一路取不到时对应字段为空，前端显示「—」，不让整页失败；订阅取不到才报错。
 */
class PlanCenterBridgeController extends Controller
{
    use ForwardsServiceAuthorization;

    /** 与 rules-service PlanQuotaKeys 一致，前端按这个顺序展示 */
    private const QUOTA_KEYS = [
        'max_super_admins',
        'max_admins',
        'max_employees',
        'max_cube_systems',
        'max_records',
        'attachment_storage_mb',
        'single_file_mb',
        'data_factory_cards',
        'max_install_products',
        'ai_traffic_quota',
    ];

    /** 与 rules-service PlanFeatureKeys 一致 */
    private const FEATURE_KEYS = [
        'permissionConfig',
        'formDesigner',
        'formPublish',
        'approvalFlow',
        'messagePush',
        'qrSettings',
        'productCenterAccess',
        'operationLog',
        'apiAccess',
        'dedicatedSupport',
    ];

    public function overview(Request $request): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json(['message' => '套餐中心需要 atomic.mode=remote'], 501);
        }
        $context = $this->authContext($request);
        if ($context['company_id'] <= 0) {
            return response()->json(['message' => '请先进入企业'], 401);
        }

        $subscription = $this->subscription($request);
        if ($subscription === null) {
            return response()->json(['message' => '套餐信息加载失败，请稍后重试'], 503);
        }

        $contact = (string) config('atomic.plan_center_contact', '');

        if (! empty($subscription['is_platform'])) {
            return response()->json([
                'is_platform' => true,
                'subscription' => $subscription,
                'current_plan' => null,
                'catalog' => [],
                'usage' => (object) [],
                'contact' => $contact !== '' ? $contact : null,
            ]);
        }

        $currentId = (int) ($subscription['plan_id'] ?? 0);
        $current = $currentId > 0 ? $this->plan($currentId) : null;

        // 契约 v1.2 §4.5：已绑定普惠智巡的企业，套餐由对方统一售卖 —— 不展示津点云的可选套餐 / 续费入口
        $bridge = BridgePlanClient::lookup($context['company_id']);
        $bound = $bridge !== null && $bridge['bound'];

        $catalog = [];
        if (! $bound) {
            foreach ($this->publicPlans() as $plan) {
                $catalog[(int) $plan['id']] = $this->card($plan, $currentId);
            }
        }
        if ($current !== null) {
            $catalog[$currentId] = $this->card($current, $currentId);
        }
        uasort($catalog, static fn (array $a, array $b): int => [$a['sort_order'], $a['id']] <=> [$b['sort_order'], $b['id']]);

        return response()->json([
            'is_platform' => false,
            'subscription' => $subscription,
            'current_plan' => $current !== null ? $this->card($current, $currentId) : null,
            'catalog' => array_values($catalog),
            'usage' => $this->usage($request),
            'contact' => $contact !== '' ? $contact : null,
            'bridge' => $bound ? $this->bridgeView($bridge) : null,
        ]);
    }

    /**
     * 普惠智巡侧套餐快照（只挑展示字段）。
     *
     * @param  array<string, mixed>  $bridge
     * @return array<string, mixed>
     */
    private function bridgeView(array $bridge): array
    {
        $plan = is_array($bridge['plan'] ?? null) ? $bridge['plan'] : null;
        $tenant = is_array($bridge['tenant'] ?? null) ? $bridge['tenant'] : [];

        return [
            'bound' => true,
            'managed_by' => (string) ($bridge['managed_by'] ?? '普惠智巡'),
            'partner_name' => $tenant['partner_name'] ?? null,
            'partner_no' => $tenant['yh_tenant'] ?? null,
            'locked' => (bool) ($bridge['locked'] ?? false),
            'lock_reason' => $bridge['lock_reason'] ?? null,
            'lock_message' => $bridge['lock_message'] ?? null,
            'plan' => $plan === null ? null : [
                'plan_code' => $plan['plan_code'] ?? null,
                'plan_name' => $plan['plan_name'] ?? null,
                'tier_level' => (int) ($plan['tier_level'] ?? 0),
                'status' => (string) ($plan['status'] ?? 'NONE'),
                'start_at' => $plan['start_at'] ?? null,
                'end_at' => $plan['end_at'] ?? null,
                'seats' => isset($plan['seats']) ? (int) $plan['seats'] : null,
                'lowcode_enabled' => (bool) ($plan['lowcode_enabled'] ?? true),
                'snapshot_at' => $plan['snapshot_at'] ?? null,
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    private function subscription(Request $request): ?array
    {
        $url = rtrim((string) config('atomic.company_url'), '/').'/api/v1/companies/me/subscription';
        try {
            $r = Http::timeout(8)->withHeaders($this->tenantContextHeaders($request))->get($url);
            if ($r->successful() && is_array($r->json())) {
                return $r->json();
            }
            Log::warning('plan_center.subscription_failed', ['status' => $r->status()]);
        } catch (Throwable $e) {
            Log::warning('plan_center.subscription_exception', ['error' => $e->getMessage()]);
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function plan(int $id): ?array
    {
        $base = rtrim((string) config('atomic.rules_url'), '/');
        if ($base === '') {
            return null;
        }
        try {
            $r = Http::timeout(8)->acceptJson()->get($base.'/api/v1/plans/'.$id);
            $body = $r->json();
            if ($r->successful() && is_array($body) && (int) ($body['id'] ?? 0) === $id) {
                return $body;
            }
        } catch (Throwable $e) {
            Log::warning('plan_center.plan_exception', ['plan_id' => $id, 'error' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * 平台在「套餐配置」里启用、已确认、且勾了「对外售卖」的套餐（内部专用的不出现）。
     *
     * @return list<array<string, mixed>>
     */
    private function publicPlans(): array
    {
        $base = rtrim((string) config('atomic.rules_url'), '/');
        if ($base === '') {
            return [];
        }
        try {
            $r = Http::timeout(8)->acceptJson()->get($base.'/api/v1/plans', ['status' => 1, 'confirmed' => 1, 'limit' => 200]);
            $body = $r->json();
        } catch (Throwable $e) {
            Log::warning('plan_center.plans_exception', ['error' => $e->getMessage()]);

            return [];
        }
        if (! $r->successful() || ! is_array($body)) {
            return [];
        }
        $out = [];
        foreach ($body as $plan) {
            if (! is_array($plan)) {
                continue;
            }
            $extra = is_array($plan['extra_json'] ?? null) ? $plan['extra_json'] : [];
            if ((int) ($plan['status'] ?? 0) !== 1 || (int) ($plan['confirmed'] ?? 0) !== 1) {
                continue;
            }
            if (($extra['public_sale'] ?? false) !== true || ! empty($extra['internal_only'])) {
                continue;
            }
            $out[] = $plan;
        }

        return $out;
    }

    /**
     * 只挑企业能看的字段，后台字段（创建人、内部备注等）不外露。
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function card(array $plan, int $currentId): array
    {
        $extra = is_array($plan['extra_json'] ?? null) ? $plan['extra_json'] : [];

        $quotas = array_fill_keys(self::QUOTA_KEYS, 0);
        foreach ((array) ($plan['quotas'] ?? []) as $row) {
            $key = is_array($row) ? (string) ($row['quota_key'] ?? '') : '';
            if (array_key_exists($key, $quotas)) {
                $quotas[$key] = max(0, (int) ($row['quota_value'] ?? 0));
            }
        }

        $features = array_fill_keys(self::FEATURE_KEYS, false);
        foreach ((array) ($plan['features'] ?? []) as $row) {
            $key = is_array($row) ? (string) ($row['feature_key'] ?? '') : '';
            if (array_key_exists($key, $features)) {
                $features[$key] = (int) ($row['enabled'] ?? 0) === 1;
            }
        }

        $id = (int) ($plan['id'] ?? 0);

        return [
            'id' => $id,
            'code' => (string) ($plan['code'] ?? ''),
            'name' => (string) ($plan['name'] ?? ''),
            'description' => $plan['description'] ?? null,
            'charge_mode' => (string) ($plan['charge_mode'] ?? ''),
            'price_type' => (string) ($plan['price_type'] ?? ''),
            'price' => (float) ($plan['price'] ?? 0),
            'discount_price' => (float) ($plan['discount_price'] ?? 0),
            'default_days' => (int) ($plan['default_days'] ?? 0),
            'billing_cycle' => is_string($extra['billing_cycle'] ?? null) ? $extra['billing_cycle'] : null,
            'sort_order' => (int) ($plan['sort_order'] ?? 0),
            'quotas' => $quotas,
            'features' => $features,
            'is_current' => $id > 0 && $id === $currentId,
        ];
    }

    /** @return array<string, int|null> */
    private function usage(Request $request): array
    {
        $usage = array_fill_keys(self::QUOTA_KEYS, null);
        $headers = $this->tenantContextHeaders($request);

        $company = rtrim((string) config('atomic.company_url'), '/');
        try {
            $r = Http::timeout(8)->withHeaders($headers)->get($company.'/api/v1/internal/plan-center/usage');
            foreach ((array) ($r->successful() ? ($r->json('usage') ?? []) : []) as $key => $value) {
                if (array_key_exists($key, $usage) && $value !== null) {
                    $usage[$key] = (int) $value;
                }
            }
        } catch (Throwable $e) {
            Log::warning('plan_center.usage_exception', ['error' => $e->getMessage()]);
        }

        $factory = rtrim((string) config('atomic.data_factory_url'), '/');
        if ($factory !== '') {
            try {
                $r = Http::timeout(5)->withHeaders($headers)->get($factory.'/api/v1/flows/quota');
                $used = $r->successful() ? $r->json('data.used') : null;
                if (is_numeric($used)) {
                    $usage['data_factory_cards'] = (int) $used;
                }
            } catch (Throwable $e) {
                Log::warning('plan_center.factory_usage_exception', ['error' => $e->getMessage()]);
            }
        }

        // AI 额度（点 / 月）：ai-service 账本按自然月汇总，1 点 ≈ 1,000 token（模型加权）。向上取整，避免显示「0 / 100」却已扣了 0.4 点
        $ai = rtrim((string) config('atomic.ai_url'), '/');
        $aiToken = (string) config('atomic.ai_internal_token');
        if ($ai !== '' && $aiToken !== '') {
            try {
                $r = Http::timeout(5)
                    ->withHeaders(['Accept' => 'application/json', 'X-Company-Id' => (string) ($headers['X-Company-Id'] ?? ''), 'X-Ai-Internal-Token' => $aiToken])
                    ->get($ai.'/api/v1/ai/internal/usage');
                $used = $r->successful() ? $r->json('data.used') : null;
                if (is_numeric($used)) {
                    $usage['ai_traffic_quota'] = (int) ceil((float) $used);
                }
            } catch (Throwable $e) {
                Log::warning('plan_center.ai_usage_exception', ['error' => $e->getMessage()]);
            }
        }

        return $usage;
    }
}
