import { ref } from 'vue';

export function useDesignerInspectorChrome() {
  const inspectorHeight = ref(320);

  function startResizeInspector(event: MouseEvent): void {
    event.preventDefault();
    const startY = event.clientY;
    const startHeight = inspectorHeight.value;
    /** 底部配置区最大高度：与样式 max-height 一致，避免拖拽超出视口 */
    const maxHeight = Math.floor(window.innerHeight * 0.6);
    /** 最小可拖拽高度，保证预览区基本可用 */
    const minHeight = 260;
    const onMove = (moveEvent: MouseEvent) => {
      const next = startHeight + (startY - moveEvent.clientY);
      inspectorHeight.value = Math.max(minHeight, Math.min(maxHeight, next));
    };
    const onUp = () => {
      window.removeEventListener('mousemove', onMove);
      window.removeEventListener('mouseup', onUp);
    };
    window.addEventListener('mousemove', onMove);
    window.addEventListener('mouseup', onUp);
  }

  return { inspectorHeight, startResizeInspector };
}
