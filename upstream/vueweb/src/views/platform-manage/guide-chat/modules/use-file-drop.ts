import { ref } from 'vue';

const hasFiles = (e: DragEvent) => Array.from(e.dataTransfer?.types ?? []).includes('Files');

/** 整个对话区都能拖文件进来（做法同 AI 工作台的对话区） */
export function useFileDrop(onFiles: (files: File[]) => void) {
  const dragging = ref(false);
  /** 在子元素之间移动时 enter / leave 成对乱跳，数着来才不闪 */
  let depth = 0;

  const dropEvents = {
    dragenter(e: DragEvent) {
      if (!hasFiles(e)) return;
      e.preventDefault();
      depth += 1;
      dragging.value = true;
    },
    dragover(e: DragEvent) {
      if (hasFiles(e)) e.preventDefault();
    },
    dragleave(e: DragEvent) {
      if (!hasFiles(e)) return;
      depth = Math.max(0, depth - 1);
      if (depth === 0) dragging.value = false;
    },
    drop(e: DragEvent) {
      if (!hasFiles(e)) return;
      e.preventDefault();
      depth = 0;
      dragging.value = false;
      onFiles(Array.from(e.dataTransfer?.files ?? []));
    },
  };

  return { dragging, dropEvents };
}
