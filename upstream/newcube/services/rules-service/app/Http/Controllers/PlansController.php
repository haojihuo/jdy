<?php

namespace App\Http\Controllers;

use App\Domain\Plans\PlanFeatureKeys;
use App\Domain\Plans\PlanQuotaKeys;
use App\Domain\Plans\PlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * 套餐配置接口（平台主库 newcube）。
 *
 * 路由前缀 /api/v1/plans，提供套餐主数据 + 限额(quotas) + 模块开关(features) 的增删改查。
 */
class PlansController extends Controller
{
    public function __construct(
        private readonly PlanService $plans
    ) {}

    /**
     * GET /api/v1/plans
     *
     * Query:
     * - status: 0|1 (enabled filter)
     * - confirmed: 0|1 (effective filter; customer tabs use status=1&confirmed=1)
     * - compact: 1|true to omit quotas/features payload
     * - limit: 1..200
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json(
            $this->plans->list([
                'status' => $request->query('status'),
                'confirmed' => $request->query('confirmed'),
                'compact' => $request->query('compact'),
                'limit' => $request->query('limit', 100),
            ])->values()
        );
    }

    public function show(int $id): JsonResponse
    {
        $plan = $this->plans->getById($id);

        if ($plan === null) {
            return response()->json(['message' => 'Plan not found'], 404);
        }

        return response()->json($plan);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());

        $plan = $this->plans->create($data);

        return response()->json($plan, 201);
    }

    public function update(int $id, Request $request): JsonResponse
    {
        $plan = $this->plans->getById($id);

        if ($plan === null) {
            return response()->json(['message' => 'Plan not found'], 404);
        }

        $data = $request->validate($this->rules(false));

        $plan = $this->plans->update($plan, $data);

        return response()->json($plan);
    }

    public function destroy(int $id): JsonResponse
    {
        $plan = $this->plans->getById($id);

        if ($plan === null) {
            return response()->json(['message' => 'Plan not found'], 404);
        }

        $result = $this->plans->delete($plan);

        return response()->json(
            ['message' => $result['message']],
            $result['ok'] ? 200 : 422
        );
    }

    /**
     * 校验规则。创建时 code/name 必填，更新时全部可选。
     *
     * @return array<string, mixed>
     */
    private function rules(bool $creating = true): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'code' => "{$required}|string|max:64",
            'name' => "{$required}|string|max:100",
            'plan_type' => 'sometimes|string|max:16',
            'charge_mode' => 'sometimes|string|max:16',
            'price_type' => 'sometimes|string|max:32',
            'price' => 'sometimes|numeric|min:0',
            'discount_price' => 'sometimes|numeric|min:0',
            'default_days' => 'sometimes|integer|min:0',
            'grace_days' => 'sometimes|integer|min:0',
            'status' => 'sometimes|integer|in:0,1',
            'confirmed' => 'sometimes|integer|in:0,1',
            'default_plan' => 'sometimes|integer|in:0,1',
            'sort_order' => 'sometimes|integer|min:0|max:9999',
            'description' => 'sometimes|nullable|string|max:500',
            'extra_json' => 'sometimes|nullable|array',
            'created_by' => 'sometimes|nullable|integer',
            'updated_by' => 'sometimes|nullable|integer',

            'quotas' => 'sometimes|array',
            'quotas.*.quota_key' => ['required_with:quotas', 'string', Rule::in(PlanQuotaKeys::ALL)],
            'quotas.*.quota_value' => 'required_with:quotas|integer|min:0',

            'features' => 'sometimes|array',
            'features.*.feature_key' => ['required_with:features', 'string', Rule::in(PlanFeatureKeys::ALL)],
            'features.*.enabled' => 'sometimes|integer|in:0,1',
            'features.*.config_json' => 'sometimes|nullable|array',
        ];
    }
}
