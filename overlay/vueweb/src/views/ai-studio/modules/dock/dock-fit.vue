<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElAlert, ElButton, ElMessage } from 'element-plus';
import { type AiFitView, generateCapabilityFit, rulesErrorMessage } from '@/service/api/ai-rules';
import FitTable from '../fit-table.vue';
import DockEmpty from './dock-empty.vue';

/** 能力匹配：每个需求点平台用什么来实现。校验时自动跑一遍，这里能看、能改判、能重跑 */
defineOptions({ name: 'AiStudioDockFit' });

const props = defineProps<{
  sessionId: number;
  fit: AiFitView | null;
  busy?: boolean;
  readonly?: boolean;
  /** 已经有表单了才谈得上匹配 */
  canRun?: boolean;
}>();

const emit = defineEmits<{ (e: 'changed', fit: AiFitView): void }>();

const running = ref(false);
const summary = computed(() => {
  const c = props.fit?.counts;
  if (!c) return '';
  const parts = [`共 ${c.total} 个需求点`, `标准能力 ${c.standard} 个`];
  if (c.custom_page) parts.push(`自定义页面 ${c.custom_page} 个`);
  if (c.unsupported) parts.push(`暂不支持 ${c.unsupported} 个`);
  return parts.join('，');
});

async function run() {
  running.value = true;
  try {
    emit('changed', await generateCapabilityFit(props.sessionId));
    ElMessage.success('能力匹配已更新');
  } catch (e) {
    ElMessage.error(rulesErrorMessage(e, '能力匹配没做成，请稍后再试'));
  } finally {
    running.value = false;
  }
}
</script>

<template>
  <DockEmpty v-if="fit && !fit.enabled" title="能力匹配没有开启" hint="平台暂时没有开放这个功能，不影响生成系统。" />

  <DockEmpty
    v-else-if="!fit?.status"
    title="还没有匹配结果"
    hint="表单生成完以后，AI 会逐条核对你的需求：哪些用表单、流程、报表就能做到，哪些要单独做页面。"
  >
    <ElButton v-if="canRun && !readonly" size="small" :loading="running" :disabled="busy" @click="run">现在核对一遍</ElButton>
  </DockEmpty>

  <div v-else>
    <div class="mb-2 flex items-center gap-2">
      <span class="min-w-0 flex-1 text-13px text-[var(--el-text-color-secondary)]">{{ summary }}</span>
      <ElButton v-if="!readonly" size="small" :loading="running" :disabled="busy" @click="run">重新核对</ElButton>
    </div>
    <ElAlert
      v-if="fit.status === 'failed'"
      class="!mb-2"
      type="error"
      :closable="false"
      :title="`能力匹配没做成：${fit.error || '请重新核对一次'}`"
    />
    <p v-if="!readonly && fit.items.length" class="m-0 mb-1 text-12px text-[var(--el-text-color-secondary)]">
      觉得判断得不对，点右边的标签可以改。
    </p>
    <FitTable :session-id="sessionId" :fit="fit" :readonly="readonly || busy" @changed="(v) => emit('changed', v)" />
  </div>
</template>
