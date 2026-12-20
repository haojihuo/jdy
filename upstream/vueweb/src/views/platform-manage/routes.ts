import type { RouteMetaPatch } from '@/router/routes/patch';

/**
 * 平台管理模块 meta 补丁
 *
 * 路由骨架由 elegant 根据 src/views/platform-manage 自动生成。
 */
export const platformManageRoutePatches: RouteMetaPatch[] = [
  {
    name: 'platform-manage',
    meta: {
      localIcon: 'menu-platform-manage',
    },
  },
  {
    name: 'platform-manage_package-config',
    meta: {
      localIcon: 'menu-package-config',
      requiresServerMenu: true,
    },
  },
  {
    name: 'platform-manage_customer-manage',
    meta: {
      localIcon: 'menu-customer-manage',
      requiresServerMenu: true,
    },
  },
  {
    name: 'platform-manage_contract-list',
    meta: {
      hideInMenu: true,
      activeMenu: 'platform-manage_customer-manage',
      requiresServerMenu: true,
    },
  },
  {
    name: 'platform-manage_enterprise-audit',
    meta: {
      localIcon: 'menu-enterprise-audit',
      requiresServerMenu: true,
    },
  },
  {
    name: 'platform-manage_product-listing',
    meta: {
      localIcon: 'menu-product-listing',
      requiresServerMenu: true,
    },
  },
  {
    name: 'platform-manage_push-message-manage',
    meta: {
      localIcon: 'menu-message-push',
      requiresServerMenu: true,
    },
  },
  // jdy2-billing: F route meta —— 平台端费用页面（套餐钱包契约 §7 F），菜单由网关只对平台管理员下发
  {
    name: 'platform-manage_billing-plans',
    meta: { localIcon: 'menu-package-config', requiresServerMenu: true },
  },
  {
    name: 'platform-manage_billing-meters',
    meta: { localIcon: 'menu-system-manage', requiresServerMenu: true },
  },
  {
    name: 'platform-manage_billing-companies',
    meta: { localIcon: 'menu-customer-manage', requiresServerMenu: true },
  },
  {
    name: 'platform-manage_billing-finance',
    meta: { localIcon: 'menu-enterprise-audit', requiresServerMenu: true },
  },
  {
    name: 'platform-manage_billing-reports',
    meta: { localIcon: 'menu-data-factory', requiresServerMenu: true },
  },
  // jdy2-ai: AG1 route meta —— 平台端 AI 模型主备（契约 17 · A1），菜单由网关只对平台企业超管下发
  {
    name: 'platform-manage_ai-models',
    meta: { localIcon: 'menu-system-manage', requiresServerMenu: true },
  },
  // jdy2-ai: AG2 route meta —— 平台端 AI 生成规则（契约 17 · A7），菜单由网关只对平台企业超管下发
  {
    name: 'platform-manage_ai-rules',
    meta: { localIcon: 'menu-system-manage', requiresServerMenu: true },
  },
];

export default platformManageRoutePatches;
