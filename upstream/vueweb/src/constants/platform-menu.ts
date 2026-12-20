/**
 * 全量菜单目录，仅作对照。
 * 不得写入会话菜单，也不得作为授权依据；侧栏和路由只认当前账号的 /users/menu。
 */
export function getDefaultPlatformMenuItems(): App.Menu.Item[] {
  return [
    {
      routeKey: 'home',
      i18nKey: 'route.home',
      localIcon: 'menu-home',
    },
    {
      routeKey: 'platform-manage',
      i18nKey: 'route.platform-manage',
      localIcon: 'menu-platform-manage',
      children: [
        {
          routeKey: 'platform-manage_package-config',
          i18nKey: 'route.platform-manage_package-config',
          localIcon: 'menu-package-config',
        },
        {
          routeKey: 'platform-manage_customer-manage',
          i18nKey: 'route.platform-manage_customer-manage',
          localIcon: 'menu-customer-manage',
        },
        {
          routeKey: 'platform-manage_enterprise-audit',
          i18nKey: 'route.platform-manage_enterprise-audit',
          localIcon: 'menu-enterprise-audit',
        },
        {
          routeKey: 'platform-manage_product-listing',
          i18nKey: 'route.platform-manage_product-listing',
          localIcon: 'menu-product-listing',
        },
        {
          routeKey: 'platform-manage_push-message-manage',
          i18nKey: 'route.platform-manage_push-message-manage',
          localIcon: 'menu-message-push',
        },
      ],
    },
    {
      routeKey: 'org-permission',
      i18nKey: 'route.org-permission',
      localIcon: 'menu-org-permission',
      children: [
        {
          routeKey: 'org-permission_internal-org',
          i18nKey: 'route.org-permission_internal-org',
          localIcon: 'menu-internal-org',
        },
        {
          routeKey: 'org-permission_system-manage',
          i18nKey: 'route.org-permission_system-manage',
          localIcon: 'menu-system-manage',
        },
        {
          routeKey: 'org-permission_admin-permission',
          i18nKey: 'route.org-permission_admin-permission',
          localIcon: 'menu-admin-permission',
        },
        {
          routeKey: 'org-permission_external-org',
          i18nKey: 'route.org-permission_external-org',
          localIcon: 'menu-external-org',
        },
        {
          routeKey: 'org-permission_external-permission',
          i18nKey: 'route.org-permission_external-permission',
          localIcon: 'menu-external-permission',
        },
      ],
    },
    {
      routeKey: 'basic-settings',
      i18nKey: 'route.basic-settings',
      localIcon: 'menu-basic-settings',
      children: [
        {
          routeKey: 'basic-settings_cube-system',
          i18nKey: 'route.basic-settings_cube-system',
          localIcon: 'menu-cube-system',
        },
        {
          routeKey: 'basic-settings_approval-flow',
          i18nKey: 'route.basic-settings_approval-flow',
          localIcon: 'menu-approval-flow',
        },
        {
          routeKey: 'basic-settings_data-factory',
          i18nKey: 'route.basic-settings_data-factory',
          localIcon: 'menu-data-factory',
        },
        {
          routeKey: 'basic-settings_message-push',
          i18nKey: 'route.basic-settings_message-push',
          localIcon: 'menu-message-push',
        },
        {
          routeKey: 'basic-settings_qr-code',
          i18nKey: 'route.basic-settings_qr-code',
          localIcon: 'menu-qr-code',
        },
      ],
    },
    {
      routeKey: 'cube',
      i18nKey: 'route.cube',
      localIcon: 'menu-cube',
    },
  ];
}
