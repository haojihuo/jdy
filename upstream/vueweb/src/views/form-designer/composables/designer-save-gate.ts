/**
 * 名称失焦和点击保存共用同一次栏目改名。
 * 保存按钮只在定义提交期间进入加载态，避免改名把点击吃掉。
 */
export function designerHeaderSaving(state: { saving: boolean; renamingTitle: boolean }): boolean {
  return state.saving;
}

export interface ColumnRenameGate {
  persist(title: string): Promise<boolean>;
  /** 父组件同步了已保存名称时调用。进行中的改名不被覆盖。 */
  noteSavedName(name: string): void;
  /** 连续调用共用同一次执行，避免重复提交定义。 */
  run(task: () => Promise<void>): Promise<void>;
}

export function createColumnRenameGate(options: {
  savedName: () => string;
  rename: (name: string) => Promise<void>;
  setRenaming: (active: boolean) => void;
}): ColumnRenameGate {
  let accepted = '';
  let pending: { name: string; task: Promise<boolean> } | null = null;
  let activeSave: Promise<void> | null = null;

  function currentName(): string {
    return (accepted || options.savedName()).trim();
  }

  function noteSavedName(name: string): void {
    if (pending) return;
    accepted = name.trim();
  }

  async function persist(title: string): Promise<boolean> {
    const trimmed = title.trim();
    if (!trimmed || trimmed === currentName()) return true;

    const existing = pending;
    if (existing) {
      const ok = await existing.task;
      if (!ok) return false;
      if (existing.name === trimmed || trimmed === currentName()) return true;
    }

    const request: { name: string; task: Promise<boolean> } = {
      name: trimmed,
      task: Promise.resolve(false),
    };
    const task = (async () => {
      options.setRenaming(true);
      try {
        await options.rename(trimmed);
        accepted = trimmed;
        return true;
      } catch {
        return false;
      } finally {
        options.setRenaming(false);
      }
    })();
    request.task = task;
    pending = request;
    try {
      return await task;
    } finally {
      if (pending === request) pending = null;
    }
  }

  function run(task: () => Promise<void>): Promise<void> {
    if (activeSave) return activeSave;
    const current = task().finally(() => {
      if (activeSave === current) activeSave = null;
    });
    activeSave = current;
    return current;
  }

  return { persist, noteSavedName, run };
}
