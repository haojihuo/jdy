import { computed, onBeforeUnmount } from 'vue';
import { useAuthStore } from '@/store/modules/auth';
import { cubeAi, mayUse, registerTree } from './controller';

export { reportCubePage, reportTree, entersNewSystem, noteCreated } from './controller';

/** 栏目树挂上来：让悬浮窗能替人选中某张表单 */
export function useCubeAiTree(select: (columnId: number) => void) {
  onBeforeUnmount(registerTree(select));
}

/** 页面里要不要显示「让 AI 搭」，以及要不要藏掉设计器里旧的「AI 助手」页签 */
export function useCubeAiEntry() {
  const auth = useAuthStore();
  const on = computed(
    () => mayUse(cubeAi.state) && auth.formDesignerMaintainAccess === 'edit',
  );
  return { on, empty: computed(() => on.value && !cubeAi.state.activeRun && cubeAi.state.columns === 0 && cubeAi.state.formsTotal === 0) };
}
