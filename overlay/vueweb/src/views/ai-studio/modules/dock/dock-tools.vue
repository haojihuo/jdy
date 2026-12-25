<script setup lang="ts">
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton } from 'element-plus';
import type { AiTool } from '@/service/api/ai-tools';
import type { AiToolSuggestion } from '../../composables/use-ai-tool-picker';
import DockEmpty from './dock-empty.vue';
import { extName } from '@/utils/ext-name';

/** 企业已发布、自己能用的 AI 小工具；点一下把「挂到哪张表单」这句话填进输入框 */
defineOptions({ name: 'AiStudioDockTools' });

const props = defineProps<{
  tools: AiTool[];
  suggestions: AiToolSuggestion[];
  canCreate: boolean;
  /** 现在能不能改这套系统；不能的话只列出来看 */
  canUse: boolean;
}>();

const emit = defineEmits<{ (e: 'use', payload: { tool: AiTool; formKey: string; formName: string }): void }>();

const router = useRouter();
const canGoCenter = computed(() => props.canCreate && router.hasRoute('ai-tools'));

function openCenter() {
  window.open(router.resolve({ name: 'ai-tools' as never }).href, '_blank', 'noopener');
}
</script>

<template>
  <DockEmpty
    v-if="!tools.length"
    :title="`还没有可用的${extName.item}`"
    :hint="`${extName.item}发布以后会出现在这里，可以挂到表单上，比如拍照后自动填好设备信息。`"
  >
    <ElButton v-if="canGoCenter" size="small" @click="openCenter">去做一个{{ extName.item }}</ElButton>
  </DockEmpty>

  <div v-else class="flex flex-col gap-2">
    <template v-if="canUse && suggestions.length">
      <div class="text-13px font-600">可能用得上</div>
      <div v-for="s in suggestions" :key="s.id" class="dock-suggest flex items-center gap-2 rd-8px p-3 text-13px">
        <span class="min-w-0 flex-1 leading-relaxed">{{ s.text }}</span>
        <ElButton size="small" @click="emit('use', { tool: s.tool, formKey: s.formKey, formName: s.formName })">填入对话</ElButton>
      </div>
      <div class="mt-2 text-13px font-600">全部{{ extName.item }}</div>
    </template>

    <article v-for="t in tools" :key="t.id" class="dock-card flex items-start gap-2 rd-8px p-3">
      <div class="min-w-0 flex-1">
        <div class="text-14px font-500">{{ t.name }}</div>
        <p v-if="t.description" class="mb-0 mt-0.5 text-13px text-[var(--el-text-color-secondary)] leading-relaxed">{{ t.description }}</p>
      </div>
      <ElButton v-if="canUse" size="small" class="shrink-0" @click="emit('use', { tool: t, formKey: '', formName: '' })">
        挂到表单
      </ElButton>
    </article>

    <p v-if="!canUse" class="m-0 text-12px text-[var(--el-text-color-secondary)]">表单生成好以后，就能把{{ extName.item }}挂上去。</p>
    <div v-if="canGoCenter"><ElButton size="small" text type="primary" @click="openCenter">管理{{ extName.item }}</ElButton></div>
  </div>
</template>

<style scoped>
.dock-card {
  border: 1px solid var(--el-border-color-lighter);
  background: var(--el-bg-color);
}
.dock-suggest {
  background: var(--el-color-primary-light-9);
}
</style>
