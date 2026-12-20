import { onBeforeUnmount, onMounted } from 'vue';
import { onBeforeRouteLeave, onBeforeRouteUpdate } from 'vue-router';
import type { RouteLocationNormalized } from 'vue-router';
import { ElMessageBox } from 'element-plus';

/**
 * 未保存改动的离开拦截（审计 Z-110 / UI-02）。
 *
 * 写法照仪表盘编辑器现有的 confirmLeaveIfDirty：ElMessageBox.confirm +
 * onBeforeRouteLeave + beforeunload。抽成公共函数，给聚合页、数据工厂设计器、
 * 组织权限两个页面共用，避免每处各写一份。
 */

const DEFAULT_MESSAGE = '当前有未保存的修改，离开后将丢失，是否继续？';

/** 有改动时弹确认框；用户确认放弃返回 true，取消返回 false */
export async function jdy2ConfirmDiscard(
  isDirty: boolean,
  message = DEFAULT_MESSAGE,
): Promise<boolean> {
  if (!isDirty) return true;
  try {
    await ElMessageBox.confirm(message, '提示', {
      type: 'warning',
      confirmButtonText: '放弃修改',
      cancelButtonText: '取消',
    });
    return true;
  } catch {
    return false;
  }
}

export interface Jdy2UnsavedGuardOptions {
  message?: string;
  /**
   * 同一路由只改 query（例如切换栏目）时页面会重新加载数据。
   * 返回 true 表示这次更新会丢弃当前编辑内容，需要先确认。
   */
  confirmOnUpdate?: (to: RouteLocationNormalized, from: RouteLocationNormalized) => boolean;
}

/**
 * 在组件 setup 里调用：离开路由时确认；关闭 / 刷新浏览器页签时用浏览器自带提示。
 *
 * @param isDirty 返回当前是否有未保存改动
 */
export function useJdy2UnsavedGuard(isDirty: () => boolean, options: Jdy2UnsavedGuardOptions = {}): void {
  const message = options.message ?? DEFAULT_MESSAGE;

  function onBeforeUnload(event: BeforeUnloadEvent): void {
    if (!isDirty()) return;
    event.preventDefault();
    // 旧浏览器需要设置 returnValue 才会弹提示；文案由浏览器决定
    event.returnValue = '';
  }

  onMounted(() => window.addEventListener('beforeunload', onBeforeUnload));
  onBeforeUnmount(() => window.removeEventListener('beforeunload', onBeforeUnload));
  onBeforeRouteLeave(() => jdy2ConfirmDiscard(isDirty(), message));

  const { confirmOnUpdate } = options;
  if (confirmOnUpdate) {
    onBeforeRouteUpdate((to, from) => (confirmOnUpdate(to, from) ? jdy2ConfirmDiscard(isDirty(), message) : true));
  }
}
