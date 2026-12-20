<script setup lang="ts">
import { ref, watch } from 'vue';
import { ElButton, ElMessageBox, ElTag } from 'element-plus';
import { resolveAiError } from '@/service/api/ai-generator';
import { type AiStudioVersion, fetchStudioVersions } from '@/service/api/ai-studio';
import DockEmpty from './dock-empty.vue';
import { shortTime, versionStep } from './dock-model';

/** 每走一步存一版，可以退回去 */
defineOptions({ name: 'AiStudioDockVersions' });

const props = defineProps<{
  sessionId: number;
  busy: boolean;
  readonly?: boolean;
  /** 已经发布出去的那一版 */
  publishedBlueprintId: number | null;
}>();

const emit = defineEmits<{ (e: 'revert', blueprintId: number): void }>();

const versions = ref<AiStudioVersion[]>([]);
const loading = ref(false);
const error = ref('');

async function load() {
  loading.value = true;
  error.value = '';
  try {
    // 最近的排最前：要回头的时候，目标几乎总是刚刚那几步。不靠接口的顺序，自己按版本号排
    versions.value = (await fetchStudioVersions(props.sessionId)).slice().sort((a, b) => b.version - a.version);
  } catch (e) {
    error.value = resolveAiError(e, '版本记录没读出来');
  } finally {
    loading.value = false;
  }
}

watch(
  () => [props.sessionId, props.busy] as const,
  ([, busy]) => {
    if (!busy) load();
  },
  { immediate: true },
);

async function revert(v: AiStudioVersion) {
  try {
    await ElMessageBox.confirm(
      `系统会回到第 ${v.version} 版的样子。现在这一版也会留在记录里，随时能再切回来。`,
      '恢复到这一版',
      { confirmButtonText: '恢复', cancelButtonText: '取消', type: 'warning' },
    );
  } catch {
    return;
  }
  emit('revert', v.id);
}
</script>

<template>
  <div v-loading="loading && !versions.length" class="min-h-80px">
    <DockEmpty v-if="error" title="版本记录没读出来" :hint="error">
      <ElButton size="small" @click="load">再试一次</ElButton>
    </DockEmpty>
    <DockEmpty
      v-else-if="!versions.length && !loading"
      title="还没有版本"
      hint="从规划目录开始，每做完一步或改一次都会存一版，改坏了可以退回去。"
    />

    <div v-else class="flex flex-col gap-2">
      <article v-for="(v, i) in versions" :key="v.id" class="dock-card flex items-center gap-2 rd-8px p-3">
        <div class="min-w-0 flex-1">
          <div class="flex flex-wrap items-center gap-1.5">
            <span class="text-14px font-600">第 {{ v.version }} 版</span>
            <span class="text-13px text-[var(--el-text-color-regular)]">{{ versionStep(v.stage, v.stage_label) }}</span>
            <ElTag v-if="v.source === 'human'" size="small" effect="plain" type="warning">人工修改</ElTag>
            <ElTag v-if="v.id === publishedBlueprintId" size="small" type="success" effect="plain">已发布</ElTag>
          </div>
          <div class="mt-0.5 text-12px text-[var(--el-text-color-secondary)]">{{ shortTime(v.created_at) }}</div>
        </div>
        <span v-if="i === 0" class="shrink-0 text-12px text-[var(--el-text-color-secondary)]">当前版本</span>
        <ElButton v-else-if="!readonly" size="small" :disabled="busy" @click="revert(v)">恢复到这一版</ElButton>
      </article>
    </div>
  </div>
</template>

<style scoped>
.dock-card {
  border: 1px solid var(--el-border-color-lighter);
  background: var(--el-bg-color);
}
</style>
