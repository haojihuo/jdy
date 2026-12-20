<?php

namespace App\Modules\Core\Services;

use Throwable;

/**
 * GET /internal/market/menu-context?company_id&user_id（契约 §6.1 第 2 条）：
 *   {enabled, features:{}, license_enforce, app_market:{visible, items:[routeKey]}, partner_center:[routeKey], platform:[routeKey]}
 * 市场关闭时 app_market / partner_center 为空，平台企业仍下发平台页（运营先备货，见 MA 交接单）。
 * 伙伴身份查不到（partner-service 暂不可用）时不下发伙伴页，不报错。
 */
final class MenuContext
{
    /** routeKey => 需要的开关（null = 只要市场开） */
    private const APP = [
        'app-market_home' => null, 'app-market_search' => null, 'app-market_detail' => null, 'app-market_topic' => null, 'app-market_checkout' => null,
        'app-market_install' => null, 'app-market_upgrade' => null, 'app-market_my-apps' => null, 'app-market_orders' => null, 'app-market_after-sales' => null,
        'app-market_services' => 'service_products', 'app-market_purchase-requests' => null, 'app-market_cart' => 'cart', 'app-market_quotes' => 'quote',
        'app-market_favorites' => null, 'app-market_work-consent' => null,
    ];

    private const PARTNER = [
        'partner-center_market-works' => 'partner_listing', 'partner-center_market-work-editor' => 'partner_listing', 'partner-center_market-products' => 'partner_listing',
        'partner-center_market-pricing' => 'partner_listing', 'partner-center_market-sales' => 'partner_listing', 'partner-center_market-quotes' => 'quote',
        'partner-center_market-promotion' => 'paid_promotion', 'partner-center_market-apply' => 'self_apply',
    ];

    private const PLATFORM = [
        'platform-manage_market-products' => null, 'platform-manage_market-reviews' => null, 'platform-manage_market-categories' => null, 'platform-manage_market-slots' => null,
        'platform-manage_market-bundles' => null, 'platform-manage_market-price-rules' => null, 'platform-manage_market-orders' => null, 'platform-manage_market-after-sales' => null,
        'platform-manage_market-feedback' => null, 'platform-manage_market-search' => null, 'platform-manage_market-promo' => null, 'platform-manage_market-installs' => null,
        'platform-manage_market-supervision' => null, 'platform-manage_market-applications' => 'self_apply', 'platform-manage_market-quotes' => 'quote',
        'platform-manage_market-marketplace' => null, 'platform-manage_market-reports' => null, 'platform-manage_billing-settlements' => null,
    ];

    public function __construct(private readonly Features $features, private readonly SellerContext $sellers) {}

    public function build(int $companyId, int $userId, bool $platformAdmin = false): array
    {
        $f = $this->features->all();
        $enabled = (bool) ($f['market'] ?? false);
        $pick = fn (array $map) => array_keys(array_filter($map, fn ($k) => $k === null || ! empty($f[$k])));
        $isPlatform = $platformAdmin || in_array($companyId, array_map('intval', (array) config('market.platform_company_ids', [])), true);
        $partner = [];
        if ($enabled && ! $isPlatform && $companyId > 0) {
            try {
                $s = $this->sellers->forCompany($companyId, $userId > 0 ? $userId : null);
                if (is_array($s) && (int) ($s['subject_id'] ?? 0) > 0) {
                    $partner = $pick(self::PARTNER);
                    if ($partner === []) {
                        $partner = ['partner-center_market-sales']; // 已有售出订单的伙伴总能看销售与售后
                    }
                }
            } catch (Throwable) {
                $partner = [];
            }
        }

        return [
            'enabled' => $enabled, 'features' => $f, 'license_enforce' => (string) config('market.license_enforce', 'off'),
            'app_market' => ['visible' => $enabled, 'items' => $enabled ? $pick(self::APP) : []],
            'partner_center' => $partner,
            'platform' => $isPlatform ? $pick(self::PLATFORM) : [],
        ];
    }
}
