<?php

namespace App\Modules\Core\Contracts;

/**
 * 定价解析（契约 §4.2）。MA 交付默认实现 ListPricePricingResolver（标价 + 限时折扣价 + 14 §0 三条组合硬线），
 * MB 在 Pricing 模块的 ServiceProvider 里 bind 覆盖成规则引擎。**价格只信服务端**：Checkout 只把这里的结果写进订单。
 *
 * quote($lines, $buyerCtx)
 *   $lines：Checkout 展开后的行（组合已展开成子行），每行至少有
 *     line_no, product_id, sku_id, qty, bundle_group(?string), bundle(?array{product_id, sku_id, kind, price_cents}),
 *     item(?array 组合子项的 required/is_core/alloc_mode/alloc_fixed_cents/alloc_floor_cents/addon_price_cents),
 *     owned_license_id(?int 凑单抵扣：企业已有有效买断 / 免费 / 赠送授权)
 *   $buyerCtx：{company_id, user_id, region?, industry?, edition?}
 *   返回 {lines:[...每行补齐 list_price_cents, promo_price_cents, alloc_cents, owned_deduct_cents, discount_cents, discount_bearer,
 *         subsidy_cents, commission_bp, partner_net_cents, pricing_snapshot_id, tax_code, campaign_id], totals:{list_cents, discount_cents,
 *         owned_deduct_cents, subsidy_cents, pay_cents}, warnings:[]}
 *   价格不合规抛 MarketException::pricing(<M2 §4.4 阻断码>, ...)。
 *
 * validate($input)  M2 §4.4 形状：{ok, errors:[{code, field, allowed, message, trace}], alloc?:[...]}
 * resolve($ctx)     ResolvedPolicy + trace：{policy:{...字段...}, trace:[...]}
 */
interface PricingResolver
{
    public function quote(array $lines, array $buyerCtx): array;

    public function validate(array $input): array;

    public function resolve(array $ctx): array;
}
