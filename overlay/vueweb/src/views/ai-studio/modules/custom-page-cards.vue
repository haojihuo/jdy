<script setup lang="ts">
import { ref } from 'vue';
import { ElAlert, ElButton, ElDialog, ElInput, ElMessage, ElTag } from 'element-plus';
import {
  AI_CUSTOM_PAGE_STATUS,
  type AiCustomPage,
  type AiCustomPagesView,
  publishCustomPage,
  regenerateCustomPageSpec,
  rulesErrorMessage,
  updateCustomPageSpec,
} from '@/service/api/ai-rules';

/**
 * 自定义页面卡片（契约 17 · A9，AG2）：每个「标准能力做不到」的需求点一张卡——需求书、生成状态、重试。
 *  - 发布系统时建「自定义页面」栏目并交给页面 AI 生成；生成失败不影响发布，卡片显示「待生成」，可以重试。
 *  - 企业没开通页面 AI：只出需求书，提示联系平台开通。
 */
defineOptions({ name: 'AiStudioCustomPageCards' });

const props = defineProps<{
  sessionId: number;
  view: AiCustomPagesView;
  readonly?: boolean;
}>();

const emit = defineEmits<{ (e: 'changed'): void }>();

const editing = ref<AiCustomPage | null>(null);
const draftText = ref('');
const draftName = ref('');
const working = ref(0);

function edit(page: AiCustomPage) {
  editing.value = page;
  draftText.value = page.spec_text ?? '';
  draftName.value = page.name;
}

async function run(page: AiCustomPage, fn: () => Promise<unknown>, ok: string) {
  working.value = page.id;
  try {
    await fn();
    ElMessage.success(ok);
    emit('changed');
  } catch (e) {
    ElMessage.error(rulesErrorMessage(e));
    emit('changed');
  } finally {
    working.value = 0;
  }
}

async function saveSpec() {
  const page = editing.value;
  if (!page) return;
  await run(page, () => updateCustomPageSpec(props.sessionId, page.id, { spec_text: draftText.value, name: draftName.value }), '需求书已保存');
  editing.value = null;
}

function canRetry(page: AiCustomPage) {
  return props.view.published && ['failed', 'not_enabled', 'spec_ready', 'spec_pending', 'ready'].includes(page.status);
}
</script>

<template>
  <div class="flex flex-col gap-2">
    <ElAlert
      v-if="view.page_ai && !view.page_ai.enabled"
      type="info"
      :closable="false"
      show-icon
      :title="view.page_ai.reason || '这家企业还没有开通页面 AI：自定义页面的需求书已保存，请联系平台开通后再生成。'"
    />
    <div v-for="page in view.items" :key="page.id" class="ai-cp-card rd-8px p-2.5 text-12px">
      <div class="flex items-center gap-2">
        <span class="min-w-0 flex-1 truncate text-13px font-600">{{ page.name }}</span>
        <ElTag size="small" :type="AI_CUSTOM_PAGE_STATUS[page.status]?.type ?? 'info'">
          {{ AI_CUSTOM_PAGE_STATUS[page.status]?.label ?? page.status }}
        </ElTag>
      </div>
      <div v-if="page.spec?.goal" class="mt-1 text-[var(--el-text-color-regular)] leading-relaxed">{{ page.spec.goal }}</div>
      <div v-if="page.error" class="mt-1 text-[var(--el-color-danger)] leading-relaxed">{{ page.error }}</div>
      <div v-if="!readonly" class="mt-1.5 flex flex-wrap gap-1">
        <ElButton size="small" text type="primary" :disabled="page.status === 'generating'" @click="edit(page)">
          {{ page.spec_text ? '看 / 改需求书' : '写需求书' }}
        </ElButton>
        <ElButton
          size="small"
          text
          :loading="working === page.id"
          :disabled="page.status === 'generating'"
          @click="run(page, () => regenerateCustomPageSpec(sessionId, page.id), '需求书已重写')"
        >
          让 AI 重写需求书
        </ElButton>
        <ElButton
          v-if="canRetry(page)"
          size="small"
          text
          type="warning"
          :loading="working === page.id"
          @click="run(page, () => publishCustomPage(sessionId, page.id), '已交给页面 AI 生成')"
        >
          {{ page.status === 'ready' ? '按需求书重做' : '生成页面' }}
        </ElButton>
      </div>
    </div>

    <ElDialog :model-value="editing !== null" title="自定义页面需求书" width="640px" @close="editing = null">
      <div class="flex flex-col gap-2">
        <ElInput v-model="draftName" maxlength="100" placeholder="页面名称" :disabled="Boolean(editing?.column_id)" />
        <ElInput v-model="draftText" type="textarea" :rows="16" maxlength="3800" show-word-limit />
        <div class="text-12px text-[var(--el-text-color-secondary)]">
          页面 AI 按这份需求书做页面：只能读本系统表单 / 数据流里的数据（只读，按看的人的权限取数），在沙箱里编译。
        </div>
      </div>
      <template #footer>
        <ElButton @click="editing = null">取消</ElButton>
        <ElButton type="primary" :loading="working === editing?.id" @click="saveSpec">保存</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped>
.ai-cp-card {
  border: 1px solid var(--el-border-color-lighter);
  background: var(--el-fill-color-blank);
}
</style>
