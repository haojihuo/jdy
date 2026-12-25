<script setup lang="ts">
import { watch } from 'vue';
import { ElDialog } from 'element-plus';
import type { ExtOrigin, ExtTarget } from '@/service/api/ext-build';
import { extName } from '@/utils/ext-name';
import Workbench from './workbench.vue';
import { useBuildSession } from './use-build-session';

/**
 * 说话生成扩展（对话框），给 AI 搭系统用：试过、发布后把编号交回去，由工作台挂上（契约第 6 节）。
 * 关掉再打开还是同一个对话；发布过就从新的开始。
 */
defineOptions({ name: 'ExtBuildDialog' });

const props = defineProps<{
  visible: boolean;
  origin: ExtOrigin;
  studioSessionId?: number | null;
  templateKey?: string | null;
  initialText?: string;
  target?: ExtTarget | null;
}>();
const emit = defineEmits<{
  (e: 'update:visible', v: boolean): void;
  (e: 'published', v: { toolId: number; sessionId: number }): void;
}>();

const flow = useBuildSession({ slot: `-${props.origin}-${props.studioSessionId ?? 0}-${props.templateKey ?? ''}` });

watch(
  () => props.visible,
  (v) => {
    if (!v) return;
    const s = flow.session.value;
    if (!s || s.status !== 'active') flow.reset();
    else flow.refresh();
  },
  { immediate: true },
);

function onPublished(v: { toolId: number; sessionId: number }) {
  emit('published', v);
  emit('update:visible', false);
}
</script>

<template>
  <ElDialog :model-value="visible" :title="extName.talk" width="min(1120px, 96vw)" top="4vh" append-to-body destroy-on-close :close-on-click-modal="false" class="ext-dialog" @update:model-value="(v: boolean) => emit('update:visible', v)">
    <Workbench
      :flow="flow"
      :origin="origin"
      :studio-session-id="studioSessionId"
      :template-key="templateKey"
      :initial-text="initialText"
      :target="target"
      @back="emit('update:visible', false)"
      @published="onPublished"
    />
  </ElDialog>
</template>
