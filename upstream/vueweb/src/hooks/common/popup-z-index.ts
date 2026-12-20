import { computed, unref } from 'vue';
import { defaultInitialZIndex, useGlobalConfig, useZIndex } from 'element-plus';

/**
 * 自定义浮层与 ElMessage、ElMessageBox、输入框共用 Element Plus 的递增层级。
 * 必须在组件 setup 里调用；每次打开浮层再取号，后出现的提示会盖住当前浮层。
 */
export function usePopupZIndex() {
  const config = useGlobalConfig();
  const { nextZIndex } = useZIndex(
    computed(() => {
      const configured = unref(config)?.zIndex;
      return typeof configured === 'number' ? configured : defaultInitialZIndex;
    }),
  );

  function allocatePopupZIndex(): number {
    return nextZIndex();
  }

  return { allocatePopupZIndex };
}
