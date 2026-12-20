import { ref } from 'vue';
import type { TemplateData } from '../types';
import { expandTemplateFromHistory } from '../utils/history-image-stash';
import type { useSheetState } from './use-sheet-state';

const MAX_HISTORY = 80;

export function useSheetHistory(sheet: ReturnType<typeof useSheetState>) {
  const undoStack = ref<string[]>([]);
  const futureStack = ref<string[]>([]);
  const canUndo = ref(false);
  const canRedo = ref(false);

  function syncFlags(): void {
    canUndo.value = undoStack.value.length > 0;
    canRedo.value = futureStack.value.length > 0;
  }

  function snapshotCurrent(): string {
    return JSON.stringify(sheet.cloneDataForHistory());
  }

  function restoreSnapshot(raw: string): boolean {
    try {
      const parsed = JSON.parse(raw) as TemplateData;
      sheet.restoreData(expandTemplateFromHistory(parsed));
      return true;
    } catch {
      return false;
    }
  }

  function pushHistory(): void {
    try {
      undoStack.value.push(snapshotCurrent());
      if (undoStack.value.length > MAX_HISTORY) undoStack.value.shift();
      futureStack.value = [];
      syncFlags();
    } catch {
      // 循环引用或超大对象：跳过本次入栈，避免中断用户操作
      syncFlags();
    }
  }

  /** 仅在操作实际改动模板时记录撤销点，保留无变化操作之前的重做栈。 */
  function runWithHistory(action: () => void): boolean {
    let before: string;
    try {
      before = snapshotCurrent();
    } catch {
      action();
      return true;
    }

    let error: unknown;
    let failed = false;
    try {
      action();
    } catch (caught) {
      error = caught;
      failed = true;
    }

    let changed = true;
    try {
      changed = snapshotCurrent() !== before;
    } catch {
      // 快照失败时仍保留操作前的撤销点。
    }
    if (changed) {
      undoStack.value.push(before);
      if (undoStack.value.length > MAX_HISTORY) undoStack.value.shift();
      futureStack.value = [];
      syncFlags();
    }
    if (failed) throw error;
    return changed;
  }

  function undo(): boolean {
    if (!undoStack.value.length) return false;
    let currentSnap: string;
    try {
      currentSnap = snapshotCurrent();
    } catch {
      return false;
    }
    const snapshot = undoStack.value[undoStack.value.length - 1]!;
    if (!restoreSnapshot(snapshot)) return false;
    undoStack.value.pop();
    futureStack.value.push(currentSnap);
    syncFlags();
    return true;
  }

  function redo(): boolean {
    if (!futureStack.value.length) return false;
    let currentSnap: string;
    try {
      currentSnap = snapshotCurrent();
    } catch {
      return false;
    }
    const snapshot = futureStack.value[futureStack.value.length - 1]!;
    if (!restoreSnapshot(snapshot)) return false;
    futureStack.value.pop();
    undoStack.value.push(currentSnap);
    syncFlags();
    return true;
  }

  function clearHistory(): void {
    undoStack.value = [];
    futureStack.value = [];
    syncFlags();
  }

  return {
    canUndo,
    canRedo,
    pushHistory,
    runWithHistory,
    undo,
    redo,
    clearHistory,
  };
}
