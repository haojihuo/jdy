<?php

namespace App\Modules\Commission;

use Illuminate\Support\ServiceProvider;

/**
 * N2 推广佣金（partner 侧，product/20 §3 N2）。AppServiceProvider 按目录自动注册。
 *   - 内部口（internal.token）：billing 计提时查「付款时刻的推荐归属 + 伙伴等级」；
 *   - 伙伴端（partner.web）：推广收益概览 / 明细 / 账单（数据在 billing，经伙伴专用口令取）、提现（走 Core 现有 WalletRefunds 双审流程）。
 * 只读 Referral 的 pr_bindings / pr_binding_changes，不改 Promo / Referral / Core。
 */
final class CommissionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config.php', 'commission');
    }
}
