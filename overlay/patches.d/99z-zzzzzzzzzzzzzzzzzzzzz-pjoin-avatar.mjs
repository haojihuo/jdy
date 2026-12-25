/**
 * 分文件补丁（2026-12-25）· 入驻被驳回后，头像菜单提前写明原因和几月几日以后可以再申请
 * 只动 layouts/modules/global-header/components/user-avatar.vue，接在 77-partner-entry、99z-…-partner-sider 之后；重铺时先 undo 再打。
 */
const OPS = [
 [
  "src/layouts/modules/global-header/components/user-avatar.vue",
  "import { useAuthStore } from '@/store/modules/auth';\nimport { openPartnerCenter, openPendingApplication, usePartnerEntry } from '@/components/partner/use-partner-entry'; // jdy2-partner: J avatar import\nimport { useSubscriptionStore } from '@/store/modules/subscription'; // jdy2-billing: E avatar import\n",
  "import { useAuthStore } from '@/store/modules/auth';\nimport { openPartnerCenter, openPendingApplication, openRejectedApplication, usePartnerEntry } from '@/components/partner/use-partner-entry'; // jdy2-partner: J avatar import\nimport { useSubscriptionStore } from '@/store/modules/subscription'; // jdy2-billing: E avatar import\n"
 ],
 [
  "src/layouts/modules/global-header/components/user-avatar.vue",
  "\ntype DropdownKey = RouteKey | 'logout' | 'partner-pending';\n\n",
  "\ntype DropdownKey = RouteKey | 'logout' | 'partner-pending' | 'partner-rejected';\n\n"
 ],
 [
  "src/layouts/modules/global-header/components/user-avatar.vue",
  "  label: string;\n  icon?: () => VNode;\n",
  "  label: string;\n  /** 第二行小字 */\n  hint?: string;\n  icon?: () => VNode;\n"
 ],
 [
  "src/layouts/modules/global-header/components/user-avatar.vue",
  "      key: 'partner-center_overview' as DropdownKey,\n      icon: SvgIconVNode({ localIcon: 'menu-product-listing', fontSize: 18 }),\n",
  "      key: 'partner-center_overview' as DropdownKey,\n      icon: SvgIconVNode({ localIcon: 'menu-product-listing', fontSize: 18 }),\n    });\n  } else if (partnerEntry.rejectionEntry.value?.cooling) {\n    // 被驳回后还不能申请：提前说清日期和原因，不要点进去才报错\n    const r = partnerEntry.rejectionEntry.value;\n    opts.push({\n      label: `入驻未通过，${r.until}以后可再申请`,\n      hint: `原因：${r.reason}`,\n      key: 'partner-rejected',\n      icon: SvgIconVNode({ localIcon: 'menu-product-listing', fontSize: 18 }),\n"
 ],
 [
  "src/layouts/modules/global-header/components/user-avatar.vue",
  "  }\n  if (key === ('partner-center_overview' as DropdownKey)) {\n",
  "  }\n  if (key === 'partner-rejected') {\n    openRejectedApplication(partnerEntry.rejectionEntry.value?.no ?? '');\n    return;\n  }\n  if (key === ('partner-center_overview' as DropdownKey)) {\n"
 ],
 [
  "src/layouts/modules/global-header/components/user-avatar.vue",
  "        <ElDropdownItem\n          v-for=\"{ key, label, icon, divided } in options\"\n          :key=\"key\"\n",
  "        <ElDropdownItem\n          v-for=\"{ key, label, hint, icon, divided } in options\"\n          :key=\"key\"\n"
 ],
 [
  "src/layouts/modules/global-header/components/user-avatar.vue",
  "        >\n          {{ label }}\n        </ElDropdownItem>\n",
  "        >\n          <span v-if=\"hint\" class=\"max-w-260px flex flex-col leading-20px\">\n            <span class=\"whitespace-normal\">{{ label }}</span>\n            <span class=\"truncate text-12px opacity-70\" :title=\"hint\">{{ hint }}</span>\n          </span>\n          <template v-else>{{ label }}</template>\n        </ElDropdownItem>\n"
 ]
];

export default function ({ vueweb, path, patchReplaceAll }) {
  if (!vueweb) return;
  for (const [rel, search, replacement] of OPS) patchReplaceAll({ file: path.join(vueweb, rel), marker: replacement, search, replacement, expect: 1 });
}

export function undo({ vueweb, path, fs, read, write }) {
  if (!vueweb) return;
  for (const [rel, search, replacement] of [...OPS].reverse()) {
    const file = path.join(vueweb, rel);
    if (!fs.existsSync(file)) continue;
    const text = read(file);
    if (text.split(replacement).length === 2) write(file, text.split(replacement).join(search));
  }
}
