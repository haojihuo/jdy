<?php

namespace App\Docgen\Auto;

use App\Docgen\Billing\DocgenBilling;
use App\Docgen\Rules\RuleQuota;
use App\Market\RulePortability;
use App\Models\DgRule;
use App\Support\Billing\BillingClient;

/**
 * 套餐到期（或降级）以后，「表单提交后」的规则停不停。生成单据的和只发通知的一起停：
 *   - 单据生成功能（f_docgen）关着：都停；
 *   - 现在的版本不含「自己新建规则」：自己新建的停，商店应用自带的照常。
 * 宽限期里照常执行。计费关着、问不到、企业不受限时不停。
 */
final class PlanGate
{
    public function __construct(private readonly BillingClient $billing) {}

    /** 停着的原因；不停返回 null */
    public function stopped(int $companyId, DgRule $rule): ?string
    {
        if (! $this->closed($companyId, isset($rule->config[RulePortability::MARKER]))) {
            return null;
        }
        // 快照缓存一分钟：刚续费的不用等
        $this->billing->forget($companyId);

        return $this->closed($companyId, isset($rule->config[RulePortability::MARKER])) ? '套餐已到期（或已降级），这条规则停在这里没有执行' : null;
    }

    /** 给规则列表：这一条现在停没停（按缓存的快照，不另外去问） */
    public function paused(int $companyId, DgRule $rule): bool
    {
        return $this->closed($companyId, isset($rule->config[RulePortability::MARKER]));
    }

    /** 给设置页：自己新建的规则现在是不是都停着 */
    public function ownStopped(int $companyId): bool
    {
        return $this->closed($companyId, false);
    }

    private function closed(int $companyId, bool $fromStore): bool
    {
        $snap = $this->billing->entitlements($companyId);
        if ($snap === null || BillingClient::unrestricted($snap)) {
            return false;
        }
        $on = $snap['features'][DocgenBilling::FEATURE] ?? null;

        return ($on !== null && (int) $on !== 1) || (! $fromStore && RuleQuota::blocked($snap));
    }
}
