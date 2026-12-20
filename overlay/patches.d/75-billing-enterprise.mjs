/**
 * 75-billing-enterprise.mjs —— 套餐 · 钱包 · 支付 E 包（前端 · 企业端「费用中心」）的锚点补丁。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)，ctx = { newcube, vueweb, path, fs, patch, patchReplaceAll, checkOnly }。
 * 只动 vueweb；失败只通过 patch / patchReplaceAll 记账，这里不 exit。契约见 product/10-套餐钱包研发契约.md（D7、D8、§5.1、§5.3）。
 *
 * 写法约定：marker 一律带 `jdy2-billing: E` 前缀；整段替换用 replaceOnce（replacement 不得原样包含 search，否则第二遍会再打一次）。
 *
 * 清单（都在 vueweb/src 下）：
 *   —— 上游文件 ——
 *   service/request/index.ts          import billing-guard；装默认 axios 实例的拦截器；onError 最前面认 §5.1 的码，
 *                                     命中就弹统一「额度不足」对话框并 return（不再跳 /exception/403、500，不再 toast）
 *   layouts/modules/global-header/components/user-avatar.vue
 *                                     头像下拉加「费用中心」（平台企业不出）
 *   —— 别的包的 overlay 文件（按契约 §7「用补丁方式写进 75，不直接改别人的文件」）——
 *   service/api/ai-quota.ts           fetchAiQuota 先读 /api/v1/billing/overview 的 ai_points，失败回落老接口；
 *                                     handleQuotaError 也认 billing 的码（AI 页面据此不再重复 toast）；按钮文案「去费用中心」
 *   views/home/index.vue              首页「套餐与用量」卡片改读 billing 概览（fetchHomePlanOverview，失败回落老接口）
 *   views/home/modules/plan-mini.vue  入口文案「费用中心」、「本月算力点」
 *   views/ai-studio/modules/quota-badge.vue  角标文案「本月算力点」「点击查看费用中心」
 * 引用的新文件（overlay 直接复制）：components/billing/**、service/api/billing.ts、typings/billing.d.ts、views/plan-center/**
 */

export default function billingEnterprisePatches(ctx) {
  const { vueweb, path, patch, patchReplaceAll } = ctx;
  if (!vueweb) return;

  const src = (rel) => path.join(vueweb, 'src', rel);
  const L = (...lines) => lines.join('\n');

  function replaceOnce({ file, marker, search, replacement }) {
    if (replacement.includes(search)) {
      throw new Error(`75-billing-enterprise.mjs 写错了：${file} 的 replacement 原样包含 search，第二遍会重复打`);
    }
    if (!replacement.includes(marker)) {
      throw new Error(`75-billing-enterprise.mjs 写错了：${file} 的 replacement 不含 marker ${marker}`);
    }
    patchReplaceAll({ file, marker, search, replacement, expect: 1 });
  }

  // ---------- 1. 请求层：统一「额度不足」对话框 ----------
  const requestIndex = src('service/request/index.ts');
  patch({
    file: requestIndex,
    marker: 'jdy2-billing: E request import',
    anchor: "import type { RequestInstanceState } from './type';",
    insert: L(
      '',
      "import { handleBillingError, installBillingAxiosGuard } from '@/components/billing/billing-guard'; // jdy2-billing: E request import",
      '',
      '// 上游 30 多个接口文件直接用裸 axios，它们收到 402 / 403 / 409 / 503 的计费码也要弹同一个对话框（只弹框，错误照常抛给调用方）',
      'installBillingAxiosGuard();',
    ),
  });
  patch({
    file: requestIndex,
    marker: 'jdy2-billing: E request onError',
    anchor: '    onError(error) {\n',
    insert: L(
      '      // jdy2-billing: E request onError —— 计费码（额度不足 / 余额不足 / 功能未开通 / 并发上限 / 计费不可用）弹统一对话框，',
      '      // 不再按 HTTP 状态跳 /exception/403、500，也不再 toast（对话框里已经说清楚了）',
      '      if (handleBillingError(error)) return;',
      '',
    ),
  });

  // ---------- 2. 头像下拉「费用中心」 ----------
  const avatar = src('layouts/modules/global-header/components/user-avatar.vue');
  patch({
    file: avatar,
    marker: 'jdy2-billing: E avatar import',
    anchor: "import { useAuthStore } from '@/store/modules/auth';",
    insert: "\nimport { useSubscriptionStore } from '@/store/modules/subscription'; // jdy2-billing: E avatar import",
  });
  patch({
    file: avatar,
    marker: 'jdy2-billing: E avatar entry',
    anchor: L('  opts.push(', '    {', "      label: $t('common.changePassword'),"),
    before: true,
    insert: L(
      '  // jdy2-billing: E avatar entry —— 契约 D7：右上角头像下拉加「费用中心」；平台企业不计费，不出这一项',
      '  if (!useSubscriptionStore().snapshot.is_platform) {',
      '    opts.push({',
      "      label: '费用中心',",
      "      key: 'plan-center',",
      "      icon: SvgIconVNode({ localIcon: 'menu-package-config', fontSize: 18 }),",
      '    });',
      '  }',
      '',
      '',
    ),
  });

  // ---------- 3. AI 额度（ai-quota.ts，overlay 文件） ----------
  const aiQuota = src('service/api/ai-quota.ts');
  patch({
    file: aiQuota,
    marker: 'jdy2-billing: E ai-quota import',
    anchor: "import { getServiceBaseURL } from '@/utils/service';",
    insert: L(
      '',
      "import { handleBillingError } from '@/components/billing/billing-guard'; // jdy2-billing: E ai-quota import",
      "import { fetchBillingAiQuota } from './billing';",
    ),
  });
  // 老的 fetchAiQuota 改名为 fetchAiQuotaLegacy，新的 fetchAiQuota 先读 billing
  replaceOnce({
    file: aiQuota,
    marker: 'jdy2-billing: E ai-quota legacy',
    search: 'export async function fetchAiQuota(): Promise<AiQuotaSummary> {',
    replacement: 'async function fetchAiQuotaLegacy(): Promise<AiQuotaSummary> { // jdy2-billing: E ai-quota legacy',
  });
  patch({
    file: aiQuota,
    marker: 'jdy2-billing: E ai-quota fetch',
    anchor: 'async function fetchAiQuotaLegacy(): Promise<AiQuotaSummary> { // jdy2-billing: E ai-quota legacy',
    before: true,
    insert: L(
      '/**',
      ' * jdy2-billing: E ai-quota fetch —— 额度改由 billing 统一记账（契约 §3 ai_points，对用户叫「算力点」）：',
      ' * 先读 /api/v1/billing/overview（20 秒缓存，和首页卡片共用一次请求）；billing 没部署 / 不可用时回落 ai-service 的老接口。',
      ' * 写成 const 箭头函数：和上面被改名的原签名不同，第二遍跑补丁时 replaceOnce 才不会把它当成原函数再改一次。',
      ' */',
      'export const fetchAiQuota = async (): Promise<AiQuotaSummary> => {',
      '  try {',
      '    const fromBilling = await fetchBillingAiQuota();',
      '    if (fromBilling) return fromBilling;',
      '  } catch {',
      '    // 回落老接口',
      '  }',
      '  return fetchAiQuotaLegacy();',
      '};',
      '',
      '',
    ),
  });
  patch({
    file: aiQuota,
    marker: 'jdy2-billing: E ai-quota handle',
    anchor: 'export function handleQuotaError(error: unknown): boolean {\n',
    insert: L(
      '  // jdy2-billing: E ai-quota handle —— ai-service 改调 billing 后原样透传 QUOTA_EXCEEDED 等码：',
      '  // 统一对话框（同一个错误对象只弹一次）已经说明，这里返回 true，调用方就不会再 toast 一遍',
      '  if (handleBillingError(error)) {',
      '    notifyQuotaChanged();',
      '    return true;',
      '  }',
      '',
    ),
  });
  replaceOnce({
    file: aiQuota,
    marker: 'jdy2-billing: E rename',
    search: "      confirmButtonText: '去套餐中心',",
    replacement: "      confirmButtonText: '去费用中心', // jdy2-billing: E rename",
  });

  // ---------- 4. 首页卡片、AI 角标（overlay 文件） ----------
  replaceOnce({
    file: src('views/home/index.vue'),
    marker: 'jdy2-billing: E home card',
    search: "import { fetchPlanCenterOverview } from '@/service/api/plan-center';",
    replacement:
      "import { fetchHomePlanOverview as fetchPlanCenterOverview } from '@/service/api/billing'; // jdy2-billing: E home card（先读 billing 概览，失败回落老接口）",
  });
  replaceOnce({
    file: src('views/home/modules/plan-mini.vue'),
    marker: 'jdy2-billing: E plan-mini entry',
    search: '        <span>套餐中心</span>',
    replacement: '        <span>费用中心</span><!-- jdy2-billing: E plan-mini entry -->',
  });
  replaceOnce({
    file: src('views/home/modules/plan-mini.vue'),
    marker: 'jdy2-billing: E plan-mini points',
    search: "    label: '本月 AI 额度',",
    replacement: "    label: '本月算力点', // jdy2-billing: E plan-mini points",
  });
  replaceOnce({
    file: src('views/ai-studio/modules/quota-badge.vue'),
    marker: 'jdy2-billing: E badge label',
    search: '  return props.compact ? body : `本月 AI 额度 ${body}`;',
    replacement: '  return props.compact ? body : `本月算力点 ${body}`; // jdy2-billing: E badge label',
  });
  replaceOnce({
    file: src('views/ai-studio/modules/quota-badge.vue'),
    marker: 'jdy2-billing: E badge tip',
    search: "'点击查看套餐中心。'",
    replacement: "'点击查看费用中心。' /* jdy2-billing: E badge tip */",
  });
}
