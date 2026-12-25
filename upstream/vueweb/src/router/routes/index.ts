import type { ElegantConstRoute, ElegantRoute } from '@elegant-router/types';
import { approvalAppRoutePatches } from '@/views/approval-app/routes';
import { basicSettingsRoutePatches } from '@/views/basic-settings/routes';
import { cubeRoutePatches } from '@/views/cube/routes';
import { formDesignerRoutePatches } from '@/views/form-designer/routes';
import { aggregatePageRoutePatches } from '@/views/aggregate-page/routes';
import { dashboardPageRoutePatches } from '@/views/dashboard-page/routes';
import { formPrintRoutePatches } from '@/views/form-print/routes';
import { homeRoutePatches } from '@/views/home/routes';
import { loginRoutePatches } from '@/views/login/routes';
import { messageServiceRoutePatches } from '@/views/message-service/routes';
import { orgPermissionRoutePatches } from '@/views/org-permission/routes';
import { platformManageRoutePatches } from '@/views/platform-manage/routes';
import { userCenterRoutePatches } from '@/views/user-center/routes';
import { aiSystemRoutePatches } from '@/views/ai-system/routes';
import { hardsysRoutePatches } from '@/views/hardsys/routes';
import { surveyRoutePatches } from '@/views/survey/routes';
import { planCenterRoutePatches } from '@/views/plan-center/routes';
import { aiToolsRoutePatches } from '@/views/ai-tools/routes';
import { customPageRoutePatches } from '@/views/custom-page/routes';
import { partnerRoutePatches } from '@/components/partner/partner-routes'; // jdy2-partner: J route import
import { delegationRoutePatches } from '@/components/delegation/delegation-routes'; // jdy2-partner-F: route import
import { marketRoutePatches } from '@/components/market/market-routes'; // jdy2-market: MF1 route import
import { applyMarketRedirects } from '@/components/market-govern/market-redirects'; // jdy2-mktadm: 旧市场网址跳转
import { platformGroupRoutePatches } from '@/components/admin-menu/platform-group-routes'; // jdy2-admin: M1 route import
import { customerCenterRoutePatches } from '@/views/platform-manage/customer-center/routes'; // jdy2-admin: W5 route import
import { opsConfigRoutePatches } from '@/views/platform-manage/sys-overview/sys-routes'; // jdy2-admin: W4 route import
import { logCenterRoutePatches } from '@/views/platform-manage/log-center/log-routes'; // jdy2-admin: X2 route import
import { aiContentRoutePatches } from '@/views/platform-manage/sys-ai-prompts/ai-content-routes'; // jdy2-admin: X4 route import
import { pageAdminRoutePatches } from '@/views/platform-manage/sys-custom-page/sys-page-routes'; // jdy2-admin: X5 route import
import { opsStaffRoutePatches } from '@/views/platform-manage/sys-staff/sys-staff-routes'; // jdy2-admin: Y1 route import
import { supportViewRoutePatches } from '@/components/support-view/support-routes'; // jdy2-admin: Y3 route import
import { configChangesRoutePatches } from '@/views/platform-manage/sys-changes/sys-changes-routes'; // jdy2-admin: Y5 route import
import { aiQuotaToolsRoutePatches } from '@/views/platform-manage/sys-ai-quota/ai-quota-tools-routes'; // jdy2-admin: Y4 route import
import { websiteRoutePatches } from '@/views/website/routes'; // jdy2-site: S3 route import
import { websiteAdminRoutePatches } from '@/views/platform-manage/sys-website/website-admin-routes'; // jdy2-site: S5 route import
import { themeMarketRoutePatches } from '@/views/website/theme-market/theme-market-routes'; // jdy2-site: Q5 route import market
import { distributionRoutePatches } from '@/views/partner-center/distribution/distribution-routes'; // jdy2-site: Q5 route import distribution
import { siteDelegateRoutePatches } from '@/views/website/delegate/routes'; // jdy2-site: Q5 route import delegate
import { guideRoutePatches } from '@/views/platform-manage/sys-guide/guide-routes'; // jdy2-guide: route import
import { bizFlowRoutePatches } from '@/views/platform-manage/biz-flow/biz-flow-routes'; // jdy2-biz-flow: route import
import { launchRoutePatches } from '@/views/platform-manage/sys-launch/sys-launch-routes'; // jdy2-launch: C1 route import
import { costAccountingRoutePatches } from '@/views/platform-manage/cost-accounting/cost-routes'; // jdy2-cost: route import
import { withPartnerCenterTitles } from '@/components/partner/partner-center-menu'; // jdy2-partner-sider: import
import { siteDomainRoutePatches } from '@/views/website/domain/routes'; // jdy2-site: D3 route import
import { systemTrashRoutePatches } from '@/views/platform-manage/system-trash/trash-routes'; // jdy2-sysclose: trash route import
import { dataReleaseRoutePatches } from '@/views/platform-manage/data-release/data-release-routes'; // jdy2-release: route import
import { generatedRoutes } from '../elegant/routes';
import { layouts, views } from '../elegant/imports';
import { transformElegantRoutesToVueRoutes } from '../elegant/transform';
import {
  applyDataFactoryDesignerBlankRoute,
  applyFrameworkBlankLayout,
  applyLoginWechatCallbackBlankRoute,
  applyRouteMetaPatches,
  applyShareFormStandaloneRoute,
} from './patch';
import { exceptionRoutes } from './exception';
import { loginWechatCallbackRoute } from './login-wechat-callback';
import { shareFormRoute } from './share-form';
import {
  wechatBindCallbackRoute,
  wechatMemberBindCallbackRoute,
  weixinOaBindCallbackRoute,
} from './wechat-bind';

/**
 * 框架级 custom 路由（elegant 不会自动生成的特殊路由，需要写完整结构）
 */
const frameworkCustomRoutes: ElegantRoute[] = [
  ...exceptionRoutes,
  loginWechatCallbackRoute,
  shareFormRoute,
  wechatBindCallbackRoute,
  wechatMemberBindCallbackRoute,
  weixinOaBindCallbackRoute,
];

/**
 * 业务模块 meta 补丁（只含 name + meta，按 name 递归合并进路由骨架）
 *
 * path/component/children 一律以 src/router/elegant/routes.ts 自动生成的骨架为准。
 */
/** 业务模块 meta 补丁（按模块目录聚合，顺序与 src/views 业务模块一致） */
const moduleRoutePatches = [
  ...dataReleaseRoutePatches, // jdy2-release: route patches
  ...systemTrashRoutePatches, // jdy2-sysclose: trash route patches
  ...siteDomainRoutePatches, // jdy2-site: D3 route patches
  ...costAccountingRoutePatches, // jdy2-cost: route patches
  ...launchRoutePatches, // jdy2-launch: C1 route patches
  ...bizFlowRoutePatches, // jdy2-biz-flow: route patches
  ...guideRoutePatches, // jdy2-guide: route patches
  ...themeMarketRoutePatches, ...distributionRoutePatches, // jdy2-site: Q5 route patches
  ...siteDelegateRoutePatches, // jdy2-site: Q5 Q3 delegate route patches
  ...websiteAdminRoutePatches, // jdy2-site: S5 route patches
  ...websiteRoutePatches, // jdy2-site: S3 route patches
  ...aiQuotaToolsRoutePatches, // jdy2-admin: Y4 route patches
  ...configChangesRoutePatches, // jdy2-admin: Y5 route patches
  ...opsStaffRoutePatches, // jdy2-admin: Y1 route patches
  ...pageAdminRoutePatches, // jdy2-admin: X5 route patches
  ...aiContentRoutePatches, // jdy2-admin: X4 route patches
  ...logCenterRoutePatches, // jdy2-admin: X2 route patches
  ...opsConfigRoutePatches, // jdy2-admin: W4 route patches
  ...customerCenterRoutePatches, // jdy2-admin: W5 route patches
  ...platformGroupRoutePatches, // jdy2-admin: M1 route patches
  ...partnerRoutePatches, // jdy2-partner: J route patches
  ...customPageRoutePatches,
  ...aiToolsRoutePatches,
  ...planCenterRoutePatches,
  ...surveyRoutePatches,
  ...hardsysRoutePatches,
  ...aiSystemRoutePatches,
  ...loginRoutePatches,
  ...homeRoutePatches,
  ...messageServiceRoutePatches,
  ...approvalAppRoutePatches,
  ...basicSettingsRoutePatches,
  ...cubeRoutePatches,
  ...formDesignerRoutePatches,
  ...formPrintRoutePatches,
  ...aggregatePageRoutePatches,
  ...dashboardPageRoutePatches,
  ...platformManageRoutePatches,
  ...orgPermissionRoutePatches,
  ...userCenterRoutePatches,
  ...marketRoutePatches, // jdy2-market: MF1 route patches
  ...delegationRoutePatches, // jdy2-partner-F: route patches
  ...supportViewRoutePatches, // jdy2-admin: Y3 route patches
];

/** create routes when the auth route mode is static */
export function createStaticRoutes() {
  const constantRoutes: ElegantRoute[] = [];
  const authRoutes: ElegantRoute[] = [];

  const allRoutes = applyMarketRedirects(applyRouteMetaPatches(
    applyFrameworkBlankLayout(
      applyLoginWechatCallbackBlankRoute(
        applyShareFormStandaloneRoute(
          applyDataFactoryDesignerBlankRoute([...generatedRoutes, ...frameworkCustomRoutes]),
        ),
      ),
    ),
    withPartnerCenterTitles(moduleRoutePatches), // jdy2-partner-sider: 伙伴中心页签标题跟菜单改名
  ));

  allRoutes.forEach((item) => {
    if (item.meta?.constant) {
      constantRoutes.push(item);
    } else {
      authRoutes.push(item);
    }
  });

  return {
    constantRoutes,
    authRoutes,
  };
}

/**
 * Get auth vue routes
 *
 * @param routes Elegant routes
 */
export function getAuthVueRoutes(routes: ElegantConstRoute[]) {
  return transformElegantRoutesToVueRoutes(routes, layouts, views);
}
