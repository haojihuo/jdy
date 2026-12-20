import { ref } from 'vue';
import type { Ref } from 'vue';
import axios from 'axios';
import { http } from '../api/http';
import { useFlowDesignerStore } from '../stores/flowDesigner';

export function useDesignerTitle(opts: {
  savedFlowId: Ref<number | null>;
  resolveAppId: () => number;
}) {
  const store = useFlowDesignerStore();
  const titleEditing = ref(false);
  const titleDraft = ref('');
  const titleBeforeEdit = ref('');
  const titleRemoteHint = ref('');
  let titleFinishLock = false;
  let titleHintTimer: number | null = null;

  function showTitleHint(text: string, clearMs: number): void {
    titleRemoteHint.value = text;
    if (titleHintTimer !== null) window.clearTimeout(titleHintTimer);
    titleHintTimer = window.setTimeout(() => {
      titleRemoteHint.value = '';
      titleHintTimer = null;
    }, clearMs);
  }

  function startEditTitle(): void {
    titleBeforeEdit.value = store.flowName;
    titleDraft.value = store.flowName;
    titleEditing.value = true;
  }

  function cancelTitleEdit(): void {
    titleDraft.value = store.flowName;
    titleEditing.value = false;
  }

  /**
   * 失焦 / Enter：写入 store；若已存在 flow_id 则 PATCH 同步 df_flows.flow_name。
   */
  async function finishTitleEdit(): Promise<void> {
    if (titleFinishLock || !titleEditing.value) return;
    titleFinishLock = true;
    try {
      store.setFlowName(titleDraft.value);
      titleEditing.value = false;

      const fid = opts.savedFlowId.value;
      const appId = opts.resolveAppId();
      if (!fid) {
        showTitleHint('首次点击「保存」画布后，标题会一并写入数据库', 4500);
        return;
      }

      try {
        const { data } = await http.patch('/api/v1/flows/title', {
          app_id: appId,
          flow_id: fid,
          flow_name: store.flowName,
        });
        const serverName = data?.data?.flow_name;
        if (typeof serverName === 'string' && serverName.trim() !== '') {
          store.setFlowName(serverName);
        }
        showTitleHint('标题已同步到数据库', 2200);
      } catch (e: unknown) {
        store.setFlowName(titleBeforeEdit.value);
        let msg = '标题同步失败，已恢复修改前名称';
        if (axios.isAxiosError(e)) {
          const body = e.response?.data as { message?: string } | undefined;
          if (typeof body?.message === 'string' && body.message) msg = body.message;
        }
        showTitleHint(msg, 5000);
      }
    } finally {
      titleFinishLock = false;
    }
  }

  function onTitleBlur(): void {
    if (!titleEditing.value) return;
    void finishTitleEdit();
  }

  function onTitleKeydown(ev: KeyboardEvent): void {
    if (ev.key === 'Enter') {
      ev.preventDefault();
      void finishTitleEdit();
    } else if (ev.key === 'Escape') {
      ev.preventDefault();
      cancelTitleEdit();
    }
  }
  return {
    titleEditing,
    titleDraft,
    titleRemoteHint,
    startEditTitle,
    onTitleBlur,
    onTitleKeydown,
  };
}
