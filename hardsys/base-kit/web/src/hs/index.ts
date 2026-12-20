/**
 * base-kit 前端 SDK 出口（ai-locked）。业务页面只从这里 import。
 */
import type { App, Directive } from 'vue';
import HsPage from './components/HsPage.vue';
import HsTable from './components/HsTable.vue';
import UserPicker from './components/UserPicker.vue';
import DeptPicker from './components/DeptPicker.vue';
import { useHsStore } from './store';

export { api, platform, http, newIdempotencyKey } from './api';
export type { HsError, Page, Me, PlatformUser, DeptNode, RequestOpts } from './api';
export { bridge, applyTheme } from './bridge';
export { useHsStore } from './store';
export { HsPage, HsTable, UserPicker, DeptPicker };

/** v-can="'hazard.review'"：没权限就移除元素；支持 'a|b' 任一 */
export const vCan: Directive<HTMLElement, string> = {
  mounted(el, binding) {
    const store = useHsStore();
    const ok = String(binding.value ?? '')
      .split('|')
      .filter(Boolean)
      .some((p) => store.can(p));
    if (!ok) el.parentNode?.removeChild(el);
  },
};

export function installHs(app: App): void {
  app.component('HsPage', HsPage);
  app.component('HsTable', HsTable);
  app.component('UserPicker', UserPicker);
  app.component('DeptPicker', DeptPicker);
  app.directive('can', vCan);
}

/** 常用格式化 */
export function fmtDateTime(v?: string | null): string {
  if (!v) return '';
  return v.replace('T', ' ').slice(0, 16);
}
export function fmtDate(v?: string | null): string {
  if (!v) return '';
  return v.slice(0, 10);
}
