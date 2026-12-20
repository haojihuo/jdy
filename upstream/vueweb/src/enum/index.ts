export enum SetupStoreId {
  App = 'app-store',
  Theme = 'theme-store',
  Auth = 'auth-store',
  Route = 'route-store',
  Tab = 'tab-store',
  /** 系统配置（CUBE）列表，供侧栏 cube 子菜单等共用 */
  SystemConfigList = 'system-config-list-store',
  /** 当前企业订阅只读态（过期/冻结） */
  Subscription = 'subscription-store',
}
