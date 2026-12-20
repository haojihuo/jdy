<?php

namespace App\Domain\Menus;

class MenuTreeService
{
    /**
     * 侧栏菜单树（`GET /api/v1/users/menu` 响应 `menus` 字段；前端按 routeKey 匹配本地路由后展示）。
     *
     * 字段：routeKey、i18nKey、icon、children（可选）。
     *
     * 平台全量已 seed 至平台主库 newcube.`platform_menu_template`（backend 迁移/seed，与本树 routeKey 一一对应）。
     * 阶段 1 起组装服务将改为读该表；本硬编码在切换完成前仍为运行时源。
     *
     * @return array<int, array<string, mixed>>
     */
    public function getMenuTree(): array
    {
        return [
            [
                'routeKey' => 'home',
                'i18nKey' => 'route.home',
                'icon' => 'mdi:monitor-dashboard',
            ],
            [
                'routeKey' => 'platform-manage',
                'i18nKey' => 'route.platform-manage',
                'icon' => 'mdi:view-dashboard-outline',
                'children' => [
                    [
                        'routeKey' => 'platform-manage_package-config',
                        'i18nKey' => 'route.platform-manage_package-config',
                        'icon' => 'mdi:package-variant',
                    ],
                    [
                        'routeKey' => 'platform-manage_customer-manage',
                        'i18nKey' => 'route.platform-manage_customer-manage',
                        'icon' => 'mdi:account-tie-outline',
                    ],
                    [
                        'routeKey' => 'platform-manage_enterprise-audit',
                        'i18nKey' => 'route.platform-manage_enterprise-audit',
                        'icon' => 'mdi:shield-check-outline',
                    ],
                    [
                        'routeKey' => 'platform-manage_product-listing',
                        'i18nKey' => 'route.platform-manage_product-listing',
                        'icon' => 'mdi:storefront-outline',
                    ],
                    [
                        'routeKey' => 'platform-manage_push-message-manage',
                        'i18nKey' => 'route.platform-manage_push-message-manage',
                        'icon' => 'mdi:bell-outline',
                    ],
                ],
            ],
            [
                'routeKey' => 'org-permission',
                'i18nKey' => 'route.org-permission',
                'icon' => 'mdi:account-group-outline',
                'children' => [
                    [
                        'routeKey' => 'org-permission_internal-org',
                        'i18nKey' => 'route.org-permission_internal-org',
                        'icon' => 'mdi:sitemap-outline',
                    ],
                    [
                        'routeKey' => 'org-permission_system-manage',
                        'i18nKey' => 'route.org-permission_system-manage',
                        'icon' => 'mdi:shield-cog-outline',
                    ],
                    [
                        'routeKey' => 'org-permission_admin-permission',
                        'i18nKey' => 'route.org-permission_admin-permission',
                        'icon' => 'mdi:account-key-outline',
                    ],
                    [
                        'routeKey' => 'org-permission_external-org',
                        'i18nKey' => 'route.org-permission_external-org',
                        'icon' => 'mdi:account-multiple-plus-outline',
                    ],
                    [
                        'routeKey' => 'org-permission_external-permission',
                        'i18nKey' => 'route.org-permission_external-permission',
                        'icon' => 'mdi:shield-account-outline',
                    ],
                ],
            ],
            [
                'routeKey' => 'basic-settings',
                'i18nKey' => 'route.basic-settings',
                'icon' => 'mdi:cog-outline',
                'children' => [
                    [
                        'routeKey' => 'basic-settings_cube-system',
                        'i18nKey' => 'route.basic-settings_cube-system',
                        'icon' => 'mdi:cube-outline',
                    ],
                    [
                        'routeKey' => 'basic-settings_approval-flow',
                        'i18nKey' => 'route.basic-settings_approval-flow',
                        'icon' => 'mdi:chart-timeline-variant',
                    ],
                    [
                        'routeKey' => 'basic-settings_data-factory',
                        'i18nKey' => 'route.basic-settings_data-factory',
                        'icon' => 'mdi:factory',
                    ],
                    [
                        'routeKey' => 'basic-settings_message-push',
                        'i18nKey' => 'route.basic-settings_message-push',
                        'icon' => 'mdi:bell-outline',
                    ],
                    [
                        'routeKey' => 'basic-settings_qr-code',
                        'i18nKey' => 'route.basic-settings_qr-code',
                        'icon' => 'mdi:qrcode',
                    ],
                ],
            ],
            [
                'routeKey' => 'cube',
                'i18nKey' => 'route.cube',
                'icon' => 'mdi:cube-outline',
            ],
        ];
    }
}
