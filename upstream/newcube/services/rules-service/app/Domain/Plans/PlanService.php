<?php

namespace App\Domain\Plans;

use App\Models\Plan;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * 套餐配置领域服务（newcube_rules）。
 *
 * 职责：套餐主数据及其限额（quotas）、模块开关（features）的读取与写入。
 */
class PlanService
{
    /**
     * Plan list (optional quotas/features).
     *
     * Filters:
     * - status: 0|1
     * - confirmed: 0|1 (customer-manage tabs: confirmed=1 with status=1)
     * - compact: truthy skips loading quotas/features (lighter for tab labels)
     * - limit: 1..200
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, Plan>
     */
    public function list(array $filters = []): Collection
    {
        $limit = (int) ($filters['limit'] ?? 100);
        $limit = max(1, min(200, $limit));

        $compact = filter_var($filters['compact'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $query = Plan::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->limit($limit);

        if (! $compact) {
            $query->with(['quotas', 'features']);
        }

        if (isset($filters['status']) && $filters['status'] !== '' && $filters['status'] !== null) {
            $query->where('status', (int) $filters['status']);
        }

        if (isset($filters['confirmed']) && $filters['confirmed'] !== '' && $filters['confirmed'] !== null) {
            $query->where('confirmed', (int) $filters['confirmed']);
        }

        return $query->get();
    }

    public function getById(int $id): ?Plan
    {
        return Plan::query()->with(['quotas', 'features'])->find($id);
    }

    /**
     * 创建套餐及其限额、开关。
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): Plan
    {
        return DB::transaction(function () use ($data) {
            /** @var Plan $plan */
            $plan = Plan::query()->create($this->planAttributes($data));

            $this->syncQuotas($plan, $data['quotas'] ?? []);
            $this->syncFeatures($plan, $data['features'] ?? []);

            return $plan->load(['quotas', 'features']);
        });
    }

    /**
     * 更新套餐；若传入 quotas / features 则按 key 合并更新（不删除未提供的项）。
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Plan $plan, array $data): Plan
    {
        return DB::transaction(function () use ($plan, $data) {
            $plan->fill($this->planAttributes($data));
            $plan->save();

            if (array_key_exists('quotas', $data)) {
                $this->syncQuotas($plan, $data['quotas'] ?? []);
            }

            if (array_key_exists('features', $data)) {
                $this->syncFeatures($plan, $data['features'] ?? []);
            }

            return $plan->load(['quotas', 'features']);
        });
    }

    /**
     * 删除套餐（软删除）。仅待生效套餐可删；已确认生效或系统内置套餐不允许删除。
     *
     * @return array{ok: bool, message: string}
     */
    public function delete(Plan $plan): array
    {
        if ((int) $plan->default_plan === 1) {
            return ['ok' => false, 'message' => '系统内置套餐不可删除'];
        }

        if ((int) $plan->confirmed === 1) {
            return ['ok' => false, 'message' => '已确认生效的套餐不可删除，请使用停用'];
        }

        return DB::transaction(function () use ($plan) {
            $plan->quotas()->delete();
            $plan->features()->delete();
            $plan->delete();

            return ['ok' => true, 'message' => 'Deleted'];
        });
    }

    /**
     * 仅取套餐主表可写字段，剔除 quotas / features 等嵌套结构。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function planAttributes(array $data): array
    {
        return Arr::except($data, ['quotas', 'features']);
    }

    /**
     * 按 quota_key 合并写入限额项。
     *
     * @param  list<array<string, mixed>>  $quotas
     */
    private function syncQuotas(Plan $plan, array $quotas): void
    {
        foreach ($quotas as $quota) {
            if (! isset($quota['quota_key']) || ! PlanQuotaKeys::isValid($quota['quota_key'])) {
                continue;
            }

            $plan->quotas()->updateOrCreate(
                ['quota_key' => $quota['quota_key']],
                ['quota_value' => max(0, (int) ($quota['quota_value'] ?? 0))]
            );
        }
    }

    /**
     * 按 feature_key 合并写入模块开关项。
     *
     * @param  list<array<string, mixed>>  $features
     */
    private function syncFeatures(Plan $plan, array $features): void
    {
        foreach ($features as $feature) {
            if (! isset($feature['feature_key']) || ! PlanFeatureKeys::isValid($feature['feature_key'])) {
                continue;
            }

            $plan->features()->updateOrCreate(
                ['feature_key' => $feature['feature_key']],
                [
                    'enabled' => (int) ($feature['enabled'] ?? 0),
                    'config_json' => $feature['config_json'] ?? null,
                ]
            );
        }
    }
}
