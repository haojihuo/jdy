<?php

namespace App\Docgen\Rules;

use App\Market\RulePortability;
use App\Models\DgRule;
use App\Support\Billing\BillingClient;
use App\Support\Billing\BillingDenied;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * 「还能不能加规则」的唯一判断入口：设置页（GET /docgen/meta/rule-quota）、应用商店自检
 * （GET /api/v1/internal/market/docgen/rules/quota）、新建规则、商店导入都问这里，口径不会对不上。
 *
 *  - 商店应用自带的规则：任何版本都能装、能运行、能编辑，只受总条数限制；
 *  - 自己新建规则（含「表单提交后」的新类型）：看套餐的 f_docgen_custom；套餐里还没有这一项时，
 *    config docgen.own_rules_blocked_editions 里的版本（免费版）不行；
 *  - 总条数上限：套餐里有 max_docgen_rules 并且开了拦截就用它（-1 = 不限），否则只有每家企业的硬上限。
 * 计费关着、问不到、企业不受限时不按套餐拦（和其它计费检查一致），硬上限照旧。
 */
final class RuleQuota
{
    public const METER = 'max_docgen_rules';

    public const FEATURE = 'f_docgen_custom';

    public function __construct(private readonly BillingClient $billing) {}

    /** @return array{can_create: bool, reason: string|null, message: string, used: int, own_used: int, store_used: int, limit: int, remaining: int, edition: string|null} */
    public function state(int $companyId): array
    {
        $configs = DgRule::query()->pluck('config');
        $used = $configs->count();
        $store = $configs->filter(static fn ($c): bool => isset((is_array($c) ? $c : (array) json_decode((string) $c, true))[RulePortability::MARKER]))->count();

        $snap = $this->billing->entitlements($companyId);
        if (self::blocked($snap) || $used >= self::cap($snap)) {
            $snap = $this->billing->entitlements($companyId, true) ?? $snap;   // 快照缓存一分钟：刚升级的不用等
        }
        $limit = self::cap($snap);
        $blocked = self::blocked($snap);
        $edition = is_string($snap['edition'] ?? null) ? $snap['edition'] : null;
        [$reason, $message] = match (true) {
            $blocked => ['PLAN', '免费版可以使用和修改应用自带的规则；自己新建规则需要基础版或更高版本'],
            $used >= $limit => ['LIMIT', "规则最多 {$limit} 条，已经有 {$used} 条；请先删除不用的规则，或升级套餐"],
            default => [null, ''],
        };

        return [
            'can_create' => $reason === null, 'reason' => $reason, 'message' => $message,
            'used' => $used, 'own_used' => $used - $store, 'store_used' => $store,
            'limit' => $limit, 'remaining' => max(0, $limit - $used), 'edition' => $edition,
        ];
    }

    /** 这家企业一共能有多少条规则 */
    public function limit(int $companyId): int
    {
        return self::cap($this->billing->entitlements($companyId));
    }

    /** @param  array<string, mixed>|null  $snap */
    private static function cap(?array $snap): int
    {
        $hard = (int) config('docgen.max_rules_per_company');
        $m = $snap === null || BillingClient::unrestricted($snap) ? null : BillingClient::meter($snap, self::METER);
        $plan = $m !== null && ($m['enforce'] ?? true) !== false && is_numeric($m['limit'] ?? null) ? (int) $m['limit'] : -1;

        return $plan < 0 ? $hard : min($hard, $plan);
    }

    /** @param  array<string, mixed>|null  $snap */
    public static function blocked(?array $snap): bool
    {
        if ($snap === null || BillingClient::unrestricted($snap)) {
            return false;
        }
        $on = $snap['features'][self::FEATURE] ?? null;

        return $on !== null ? (int) $on !== 1 : in_array($snap['edition'] ?? null, (array) config('docgen.own_rules_blocked_editions', []), true);
    }

    /**
     * 自己新建规则的唯一一道门（POST /rules，手工、复制、AI 生成、「表单提交后」都走这里）。
     * 和商店导入同一把锁：同时建、边装边建都不会一起挤过上限。
     *
     * @param  Closure(): JsonResponse  $create
     */
    public function create(int $companyId, Closure $create): JsonResponse
    {
        try {
            return Cache::lock('docgen:market:import:'.$companyId, 60)->block(10, fn (): JsonResponse => $this->denyCreate($companyId) ?? $create());
        } catch (LockTimeoutException) {
            return response()->json(['code' => 'INSTALL_IN_PROGRESS', 'message' => '正在给你们企业安装应用或保存规则，请稍后再试'], 409);
        }
    }

    /** 再加 $n 条，套餐的条数放不放得下：放不下返回 402（商店导入用；每家企业的硬上限由导入自己查） */
    public function denyPlanLimit(int $companyId, int $n): ?JsonResponse
    {
        $limit = $this->limit($companyId);
        $used = DgRule::query()->count();
        if ($used + $n <= $limit || $limit >= (int) config('docgen.max_rules_per_company')) {
            return null;
        }
        $this->billing->forget($companyId);   // 刚升级的不用等缓存
        $limit = $this->limit($companyId);

        return $used + $n <= $limit || $limit >= (int) config('docgen.max_rules_per_company') ? null : $this->overPlan($companyId, $limit, $used, $n);
    }

    private function denyCreate(int $companyId): ?JsonResponse
    {
        $s = $this->state($companyId);
        if ($s['reason'] === 'PLAN') {
            return response()->json(['code' => 'FEATURE_NOT_IN_PLAN', 'message' => $s['message'], 'data' => [
                'feature' => self::FEATURE, 'name' => '自建生成规则', 'upgrade_to' => null,
            ]], 403);
        }
        if ($s['reason'] === null) {
            return null;
        }

        return $s['limit'] < (int) config('docgen.max_rules_per_company')
            ? $this->overPlan($companyId, $s['limit'], $s['used'], 1)
            : response()->json(['code' => 'DOCGEN_RULE_LIMIT', 'message' => $s['message'], 'data' => ['limit' => $s['limit'], 'used' => $s['used']]], 422);
    }

    /** 和其它额度不足同一个码，前端弹同一个「升级」提示 */
    private function overPlan(int $companyId, int $limit, int $used, int $need): JsonResponse
    {
        $meter = BillingClient::meter($this->billing->entitlements($companyId), self::METER) ?? [];

        return response()->json(['message' => "套餐里自动生成规则最多 {$limit} 条，已经有 {$used} 条，放不下了；请先删除不用的规则，或升级套餐"]
            + BillingDenied::quotaExceeded(self::METER, ['limit' => $limit, 'used' => $used, 'name' => '自动生成规则'] + $meter, $need)->body, 402);
    }
}
