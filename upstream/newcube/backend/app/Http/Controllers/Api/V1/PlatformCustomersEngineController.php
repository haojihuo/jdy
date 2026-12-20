<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnforceCompanySubscriptionWriteGuard;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response as HttpResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Platform customer-manage gateway.
 *
 * - summary: aggregate rules plans (tab labels) + company plan-counts
 * - index: proxy customer list to company-service
 * - changePlan: load plan snapshot from rules, then call company-service
 */
class PlatformCustomersEngineController extends Controller
{
    /**
     * GET /api/v1/platform/customers/summary
     *
     * Returns tabs: all customers + one tab per enabled/confirmed plan with counts.
     */
    public function summary(): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Platform customers API requires atomic.mode=remote.',
            ], 501);
        }

        $rulesBase = rtrim((string) config('atomic.rules_url'), '/');
        $companyBase = rtrim((string) config('atomic.company_url'), '/');

        try {
            $responses = Http::pool(function (Pool $pool) use ($rulesBase, $companyBase) {
                return [
                    $pool->as('plans')->timeout(20)->get($rulesBase.'/api/v1/plans', [
                        'status' => 1,
                        'confirmed' => 1,
                        'compact' => 1,
                        'limit' => 200,
                    ]),
                    $pool->as('counts')->timeout(20)->get($companyBase.'/api/v1/platform/customers/plan-counts'),
                ];
            });
        } catch (Throwable $e) {
            report($e);

            return $this->summaryUpstreamFailure('rules.plans', null, $e->getMessage());
        }

        $plansFailure = $this->summaryResponseFailure('rules.plans', $responses['plans'] ?? null);
        if ($plansFailure !== null) {
            return $plansFailure;
        }
        $countsFailure = $this->summaryResponseFailure('company.plan-counts', $responses['counts'] ?? null);
        if ($countsFailure !== null) {
            return $countsFailure;
        }

        /** @var HttpResponse $plansResponse */
        $plansResponse = $responses['plans'];
        /** @var HttpResponse $countsResponse */
        $countsResponse = $responses['counts'];

        $plans = $plansResponse->json();
        if (! is_array($plans)) {
            $plans = [];
        }

        $countsBody = $countsResponse->json();
        if (! is_array($countsBody)) {
            $countsBody = [];
        }

        /** @var array<string|int, int> $planCounts */
        $planCounts = [];
        $rawPlanCounts = $countsBody['plan_counts'] ?? [];
        if (is_array($rawPlanCounts)) {
            foreach ($rawPlanCounts as $planId => $cnt) {
                $planCounts[(string) $planId] = (int) $cnt;
            }
        }

        $totalCompanies = (int) ($countsBody['total_companies'] ?? 0);
        $portraitFilledCount = (int) ($countsBody['portrait_filled_count'] ?? 0);
        $subscriptionStatusCounts = is_array($countsBody['subscription_status_counts'] ?? null)
            ? $countsBody['subscription_status_counts']
            : [
                'active' => 0,
                'grace' => 0,
                'expired' => 0,
                'frozen' => 0,
                'other' => 0,
            ];

        $tabs = [
            [
                'key' => 'all',
                'label' => "\u{5168}\u{90e8}\u{5ba2}\u{6237}",
                'plan_id' => null,
                'count' => $totalCompanies,
            ],
        ];

        foreach ($plans as $plan) {
            if (! is_array($plan)) {
                continue;
            }
            $planId = (int) ($plan['id'] ?? 0);
            if ($planId <= 0) {
                continue;
            }
            $name = trim((string) ($plan['name'] ?? ''));
            $tabs[] = [
                'key' => 'plan_'.$planId,
                'label' => $name !== '' ? $name : ('Plan '.$planId),
                'plan_id' => $planId,
                'plan_code' => isset($plan['code']) ? (string) $plan['code'] : null,
                'count' => (int) ($planCounts[(string) $planId] ?? 0),
            ];
        }

        return response()->json([
            'tabs' => $tabs,
            'total_companies' => $totalCompanies,
            'subscription_status_counts' => $subscriptionStatusCounts,
            'portrait_filled_count' => $portraitFilledCount,
        ]);
    }

    /**
     * GET /api/v1/platform/customers
     */
    public function index(Request $request): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Platform customers API requires atomic.mode=remote.',
            ], 501);
        }

        $query = array_filter([
            'plan_id' => $request->query('plan_id'),
            'keyword' => $request->query('keyword'),
            'subscription_status' => $request->query('subscription_status'),
            'status' => $request->query('status'),
            'page' => $request->query('page'),
            'limit' => $request->query('limit'),
        ], static fn ($v) => $v !== null && $v !== '');

        $r = Http::timeout(20)->get(
            rtrim((string) config('atomic.company_url'), '/').'/api/v1/platform/customers',
            $query
        );

        return $this->proxyJson($r);
    }

    /**
     * POST /api/v1/platform/customers/resolve-names
     * Lightweight company-name lookup for message-task search.
     */
    public function resolveNames(Request $request): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Platform customers API requires atomic.mode=remote.',
            ], 501);
        }

        $data = $request->validate([
            'company_ids' => 'sometimes|array|max:500',
            'company_ids.*' => 'required|integer|min:1|distinct',
            'keyword' => 'sometimes|nullable|string|max:128',
        ]);

        $r = Http::timeout(10)->post(
            rtrim((string) config('atomic.company_url'), '/').'/api/v1/platform/customers/resolve-names',
            [
                'company_ids' => $data['company_ids'] ?? [],
                'keyword' => $data['keyword'] ?? null,
            ],
        );

        return $this->proxyJson($r);
    }

    /**
     * POST /api/v1/platform/customers/{companyId}/change-plan
     *
     * Body: plan_id (required), remark?, expires_at?, grace_ends_at?, started_at?
     * Snapshot fields come from rules-service plan detail.
     */
    public function changePlan(Request $request, int $companyId): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Platform customers API requires atomic.mode=remote.',
            ], 501);
        }

        if ($companyId <= 0) {
            return response()->json(['message' => 'company_id is required'], 422);
        }

        $data = $request->validate([
            'plan_id' => 'required|integer|min:1',
            'remark' => 'sometimes|nullable|string|max:512',
            'payment_status' => [
                'sometimes',
                'nullable',
                'string',
                Rule::in(['unpaid', 'partial', 'paid']),
            ],
            'started_at' => 'sometimes|nullable|date',
            'expires_at' => 'sometimes|nullable|date',
            'grace_ends_at' => 'sometimes|nullable|date',
        ]);

        $planId = (int) $data['plan_id'];
        $planResponse = Http::timeout(20)->get(
            rtrim((string) config('atomic.rules_url'), '/').'/api/v1/plans/'.$planId
        );
        if ($planResponse->status() === 404) {
            return response()->json(['message' => 'plan not found'], 404);
        }
        if (! $planResponse->successful()) {
            return $this->proxyJson($planResponse);
        }

        $plan = $planResponse->json();
        if (! is_array($plan) || (int) ($plan['id'] ?? 0) !== $planId) {
            return response()->json(['message' => 'plan not found'], 404);
        }

        $payload = [
            'plan_id' => $planId,
            'plan_code' => isset($plan['code']) ? (string) $plan['code'] : null,
            'plan_name' => isset($plan['name']) ? (string) $plan['name'] : null,
            'default_days' => (int) ($plan['default_days'] ?? 0),
            'grace_days' => (int) ($plan['grace_days'] ?? 0),
            'charge_mode' => isset($plan['charge_mode']) ? (string) $plan['charge_mode'] : null,
            'remark' => $data['remark'] ?? null,
            'operator_user_id' => (int) $request->attributes->get('user_id', 0) ?: null,
            'operator_name' => $this->operatorNameFromRequest($request),
        ];
        $extra = $plan['extra_json'] ?? null;
        if (is_array($extra) && isset($extra['certification_scope'])) {
            $scope = trim((string) $extra['certification_scope']);
            if ($scope !== '') {
                $payload['certification_scope'] = $scope;
            }
        }
        if (array_key_exists('payment_status', $data) && $data['payment_status'] !== null && $data['payment_status'] !== '') {
            $payload['payment_status'] = $data['payment_status'];
        }
        foreach (['started_at', 'expires_at', 'grace_ends_at'] as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '') {
                $payload[$key] = $data[$key];
            }
        }

        $r = Http::timeout(20)->post(
            rtrim((string) config('atomic.company_url'), '/').'/api/v1/platform/customers/'.$companyId.'/change-plan',
            $payload
        );

        if ($r->successful()) {
            EnforceCompanySubscriptionWriteGuard::forgetCache($companyId);
            $this->refreshPackageExpirySchedules($request);
        }

        return $this->proxyJson($r);
    }

    /**
     * POST /api/v1/platform/customers/{companyId}/extend-period
     */
    public function extendPeriod(Request $request, int $companyId): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Platform customers API requires atomic.mode=remote.',
            ], 501);
        }

        if ($companyId <= 0) {
            return response()->json(['message' => 'company_id is required'], 422);
        }

        $data = $request->validate([
            'expires_at' => 'required|date',
            'grace_ends_at' => 'sometimes|nullable|date',
            'remark' => 'sometimes|nullable|string|max:512',
            'adjust_reason' => 'sometimes|nullable|string|max:64',
        ]);

        $payload = array_merge($data, [
            'operator_user_id' => (int) $request->attributes->get('user_id', 0) ?: null,
            'operator_name' => $this->operatorNameFromRequest($request),
        ]);

        $r = Http::timeout(20)->post(
            rtrim((string) config('atomic.company_url'), '/').'/api/v1/platform/customers/'.$companyId.'/extend-period',
            $payload
        );

        if ($r->successful()) {
            EnforceCompanySubscriptionWriteGuard::forgetCache($companyId);
            $this->refreshPackageExpirySchedules($request);
        }

        return $this->proxyJson($r);
    }

    /**
     * GET /api/v1/platform/customers/{companyId}/change-logs
     */
    public function changeLogs(Request $request, int $companyId): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Platform customers API requires atomic.mode=remote.',
            ], 501);
        }

        if ($companyId <= 0) {
            return response()->json(['message' => 'company_id is required'], 422);
        }

        $query = array_filter([
            'action' => $request->query('action'),
            'page' => $request->query('page'),
            'limit' => $request->query('limit'),
        ], static fn ($v) => $v !== null && $v !== '');

        $r = Http::timeout(20)->get(
            rtrim((string) config('atomic.company_url'), '/').'/api/v1/platform/customers/'.$companyId.'/change-logs',
            $query
        );

        return $this->proxyJson($r);
    }

    /**
     * GET /api/v1/platform/customers/{companyId}/accounts
     */
    public function accounts(int $companyId): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Platform customers API requires atomic.mode=remote.',
            ], 501);
        }

        if ($companyId <= 0) {
            return response()->json(['message' => 'company_id is required'], 422);
        }

        $r = Http::timeout(20)->get(
            rtrim((string) config('atomic.company_url'), '/').'/api/v1/platform/customers/'.$companyId.'/accounts'
        );

        return $this->proxyJson($r);
    }

    /**
     * GET /api/v1/platform/customers/{companyId}/info
     */
    public function info(int $companyId): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Platform customers API requires atomic.mode=remote.',
            ], 501);
        }

        if ($companyId <= 0) {
            return response()->json(['message' => 'company_id is required'], 422);
        }

        $r = Http::timeout(20)->get(
            rtrim((string) config('atomic.company_url'), '/').'/api/v1/platform/customers/'.$companyId.'/info'
        );

        return $this->proxyJson($r);
    }

    /**
     * PUT /api/v1/platform/customers/{companyId}/suspend
     */
    public function suspend(Request $request, int $companyId): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json(['message' => 'Platform customers API requires atomic.mode=remote.'], 501);
        }

        if ($companyId <= 0) {
            return response()->json(['message' => 'company_id is required'], 422);
        }

        $payload = array_merge($request->only(['reason_type', 'reason', 'notify_admin']), [
            'operator_id' => (int) $request->attributes->get('user_id', 0) ?: null,
            'operator_name' => $this->operatorNameFromRequest($request),
        ]);

        $r = Http::timeout(20)->put(
            rtrim((string) config('atomic.company_url'), '/').'/api/v1/platform/customers/'.$companyId.'/suspend',
            $payload
        );

        return $this->proxyJson($r);
    }

    /**
     * PUT /api/v1/platform/customers/{companyId}/restore
     */
    public function restore(Request $request, int $companyId): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json(['message' => 'Platform customers API requires atomic.mode=remote.'], 501);
        }

        if ($companyId <= 0) {
            return response()->json(['message' => 'company_id is required'], 422);
        }

        $payload = array_merge($request->only(['reason']), [
            'operator_id' => (int) $request->attributes->get('user_id', 0) ?: null,
            'operator_name' => $this->operatorNameFromRequest($request),
        ]);

        $r = Http::timeout(20)->put(
            rtrim((string) config('atomic.company_url'), '/').'/api/v1/platform/customers/'.$companyId.'/restore',
            $payload
        );

        return $this->proxyJson($r);
    }

    /**
     * GET /api/v1/platform/customers/{companyId}/status-logs
     */
    public function statusLogs(int $companyId): JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json(['message' => 'Platform customers API requires atomic.mode=remote.'], 501);
        }

        if ($companyId <= 0) {
            return response()->json(['message' => 'company_id is required'], 422);
        }

        $r = Http::timeout(20)->get(
            rtrim((string) config('atomic.company_url'), '/').'/api/v1/platform/customers/'.$companyId.'/status-logs'
        );

        return $this->proxyJson($r);
    }

    private function proxyJson(HttpResponse $response): JsonResponse
    {
        return response()->json($response->json(), $response->status());
    }

    private function operatorNameFromRequest(Request $request): ?string
    {
        $username = trim((string) $request->attributes->get('username', ''));

        return $username !== '' ? $username : null;
    }

    /**
     * 当前到期时间变更后，按「到期日 − 各触发节点」重建套餐到期提醒。
     * 在响应发出后再调用，失败不影响客户到期时间本身的保存。
     */
    private function refreshPackageExpirySchedules(Request $request): void
    {
        $base = rtrim((string) config('atomic.crontab_url'), '/');
        $authorization = trim((string) $request->header('Authorization', ''));
        if ($base === '' || $authorization === '') {
            return;
        }

        dispatch(function () use ($base, $authorization): void {
            try {
                Http::timeout(8)
                    ->withHeaders([
                        'Authorization' => $authorization,
                        'Accept' => 'application/json',
                    ])
                    ->post($base.'/web/Api.rebuildpackageexpiry', []);
            } catch (Throwable $e) {
                report($e);
            }
        })->afterResponse();
    }

    private function summaryResponseFailure(string $upstream, mixed $response): ?JsonResponse
    {
        if ($response instanceof HttpResponse) {
            if ($response->successful()) {
                return null;
            }

            $body = $response->json();
            $message = is_array($body) && isset($body['message']) ? (string) $body['message'] : '';

            return $this->summaryUpstreamFailure($upstream, $response->status(), $message);
        }

        $message = $response instanceof Throwable ? $response->getMessage() : 'upstream request failed';

        return $this->summaryUpstreamFailure($upstream, null, $message);
    }

    private function summaryUpstreamFailure(string $upstream, ?int $status, string $upstreamMessage): JsonResponse
    {
        return response()->json([
            'message' => '客户统计上游失败',
            'upstream' => $upstream,
            'status' => $status,
            'upstream_message' => $upstreamMessage,
        ], 502);
    }
}
