<?php

namespace App\Domain\Menus;

/**
 * 当无法从 backend 拉取 platform_menu_template 时的本地回退清单。
 * 须与 backend PlatformMenuTemplateSeeder 的 route_key / audience 保持同步。
 */
final class PlatformMenuTemplateFallback
{
    /**
     * @return list<array{route_key: string, audience: string, status: int}>
     */
    public static function activeItems(): array
    {
        $rows = [
            ['route_key' => 'home', 'audience' => 'all', 'status' => 1],
            ['route_key' => 'platform-manage', 'audience' => 'platform_operator', 'status' => 1],
            ['route_key' => 'platform-manage_package-config', 'audience' => 'platform_operator', 'status' => 1],
            ['route_key' => 'platform-manage_customer-manage', 'audience' => 'platform_operator', 'status' => 1],
            ['route_key' => 'platform-manage_enterprise-audit', 'audience' => 'platform_operator', 'status' => 1],
            ['route_key' => 'platform-manage_product-listing', 'audience' => 'platform_operator', 'status' => 1],
            ['route_key' => 'platform-manage_push-message-manage', 'audience' => 'platform_operator', 'status' => 1],
            ['route_key' => 'org-permission', 'audience' => 'all', 'status' => 1],
            ['route_key' => 'org-permission_internal-org', 'audience' => 'all', 'status' => 1],
            ['route_key' => 'org-permission_system-manage', 'audience' => 'all', 'status' => 1],
            ['route_key' => 'org-permission_admin-permission', 'audience' => 'all', 'status' => 1],
            // 产品规划暂未上线：与 PlatformMenuTemplateSeeder status=0 对齐
            ['route_key' => 'org-permission_member-menu', 'audience' => 'all', 'status' => 0],
            ['route_key' => 'org-permission_external-org', 'audience' => 'all', 'status' => 1],
            ['route_key' => 'org-permission_external-permission', 'audience' => 'all', 'status' => 1],
            ['route_key' => 'basic-settings', 'audience' => 'all', 'status' => 1],
            ['route_key' => 'basic-settings_cube-system', 'audience' => 'all', 'status' => 1],
            ['route_key' => 'basic-settings_approval-flow', 'audience' => 'all', 'status' => 1],
            ['route_key' => 'basic-settings_data-factory', 'audience' => 'all', 'status' => 1],
            ['route_key' => 'basic-settings_message-push', 'audience' => 'all', 'status' => 1],
            ['route_key' => 'basic-settings_qr-code', 'audience' => 'all', 'status' => 1],
            ['route_key' => 'cube', 'audience' => 'all', 'status' => 1],
            ['route_key' => 'enterprise-cert', 'audience' => 'all', 'status' => 1],
            ['route_key' => 'wechat-service', 'audience' => 'all', 'status' => 1],
        ];

        return array_values(array_map(
            static fn (array $row) => [
                'route_key' => $row['route_key'],
                'audience' => $row['audience'],
                'status' => (int) $row['status'],
            ],
            // activeItems 仅返回启用模板，供 sync / 装配回退使用
            array_filter($rows, static fn (array $row) => (int) $row['status'] === 1)
        ));
    }

    /**
     * 与 PlatformMenuTemplateSeeder 中 assignable_to_employee=1 保持同步。
     *
     * @return list<array{route_key: string, title: string, perm_key: ?string, domain: ?string}>
     */
    public static function assignableToEmployeeItems(): array
    {
        return [
            [
                'route_key' => 'org-permission_internal-org',
                'title' => '内部组织',
                'perm_key' => 'internalOrg',
                'domain' => 'cloud',
            ],
            [
                'route_key' => 'basic-settings_approval-flow',
                'title' => '审批流',
                'perm_key' => 'approvalFlow',
                'domain' => 'basic',
            ],
            [
                'route_key' => 'basic-settings_data-factory',
                'title' => '数据工厂',
                'perm_key' => 'dataFactory',
                'domain' => 'basic',
            ],
            [
                'route_key' => 'basic-settings_message-push',
                'title' => '消息推送',
                'perm_key' => 'messagePush',
                'domain' => 'basic',
            ],
        ];
    }
}
