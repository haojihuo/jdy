<script setup lang="ts">
import { ref } from 'vue';
import { ElButton, ElIcon, ElTag } from 'element-plus';
import { Document, EditPen, Loading, Picture } from '@element-plus/icons-vue';
import type { AiAttachment } from '@/service/api/ai-context';
import DockEmpty from './dock-empty.vue';
import { formatBytes, shortTime } from './dock-model';

/**
 * 这套系统用过的全部附件，只读的历史列表（2026-12-17 起附件按消息生效）。
 *
 * 附件只给发它的那条消息、以及那条消息开启的那次生成 / 修改用；后面想再用，点「再次引用」把文件名放进输入框，
 * 只对下一条消息生效。删除、重新读取都在输入框和消息气泡上做，这里不再提供。
 */
defineOptions({ name: 'AiStudioDockAttachments' });

defineProps<{
  sessionId: number;
  attachments: AiAttachment[];
  readonly?: boolean;
}>();

const emit = defineEmits<{
  (e: 'changed'): void;
  (e: 'quote', attachment: AiAttachment): void;
}>();

const opened = ref<number | null>(null);

function reading(a: AiAttachment) {
  return a.status === 'pending' || a.status === 'processing';
}

function isPaste(a: AiAttachment) {
  return a.kind === 'paste';
}

function meta(a: AiAttachment) {
  const size = a.size ?? a.size_bytes;
  return [formatBytes(size), shortTime(a.created_at), sentOf(a) ? '' : '在输入框里，还没发送'].filter(Boolean).join(' · ');
}

/** 旧后端没有 message_id，这时不说「还没发送」 */
function sentOf(a: AiAttachment) {
  return a.message_id !== null;
}

function hasDigest(a: AiAttachment) {
  const d = a.digest;
  if (!d) return false;
  return !!d.summary || [d.forms, d.tables, d.flows, d.pages, d.notes].some((list) => (list?.length ?? 0) > 0);
}

function fieldText(f: { name?: string; type?: string } | string) {
  if (typeof f === 'string') return f;
  return f.type ? `${f.name ?? ''}（${f.type}）` : (f.name ?? '');
}
</script>

<template>
  <DockEmpty
    v-if="!attachments.length"
    title="还没有附件"
    hint="在对话输入框里上传表格、文档或截图，AI 只在发它的那条消息（以及由它开始的那次生成或修改）里参考。发过的附件都会留在这里，想再用就点「再次引用」。"
  />

  <div v-else class="flex flex-col gap-2">
    <article v-for="a in attachments" :key="a.id" class="dock-card rd-8px p-3">
      <div class="flex items-start gap-2.5">
        <ElIcon :size="18" class="mt-0.5 shrink-0 text-[var(--el-color-primary)]">
          <Picture v-if="a.kind === 'image'" />
          <EditPen v-else-if="isPaste(a)" />
          <Document v-else />
        </ElIcon>
        <div class="min-w-0 flex-1">
          <div class="break-all text-14px font-500 leading-snug">{{ a.filename }}</div>
          <div class="mt-0.5 text-12px text-[var(--el-text-color-secondary)]">{{ meta(a) }}</div>
        </div>
        <ElTag v-if="reading(a)" size="small" type="info" effect="light">
          <ElIcon class="is-loading mr-0.5" :size="11"><Loading /></ElIcon>
          正在读取
        </ElTag>
        <ElTag v-else-if="a.status === 'failed'" size="small" type="danger" effect="light">没读成</ElTag>
      </div>

      <p v-if="a.status === 'failed'" class="mb-0 mt-2 text-13px text-[var(--el-color-danger)] leading-relaxed">
        {{ a.error || '这份附件没能读出内容' }}
      </p>

      <div v-if="opened === a.id && a.digest" class="dock-digest mt-2 rd-6px p-2.5 text-13px leading-relaxed">
        <div v-if="a.digest.summary" class="mb-1">{{ a.digest.summary }}</div>
        <div v-for="(f, i) in a.digest.forms ?? []" :key="`f${i}`" class="mb-1">
          <b>表单 {{ f.name || '未命名' }}</b>
          <div class="text-[var(--el-text-color-secondary)]">{{ (f.fields ?? []).map(fieldText).join('、') }}</div>
        </div>
        <div v-for="(t, i) in a.digest.tables ?? []" :key="`t${i}`" class="mb-1">
          <b>表格 {{ t.name || '未命名' }}</b>
          <div class="text-[var(--el-text-color-secondary)]">{{ (t.columns ?? []).join('、') }}</div>
        </div>
        <div v-for="(f, i) in a.digest.flows ?? []" :key="`p${i}`" class="mb-1">
          <b>流程 {{ f.name || '未命名' }}</b>
          <div class="text-[var(--el-text-color-secondary)]">{{ (f.steps ?? []).join(' → ') }}</div>
        </div>
        <div v-for="(p, i) in a.digest.pages ?? []" :key="`g${i}`" class="mb-1">
          <b>页面 {{ p.name || '未命名' }}</b>
          <div class="text-[var(--el-text-color-secondary)]">{{ (p.elements ?? []).join('、') }}</div>
        </div>
        <ul v-if="a.digest.notes?.length" class="m-0 pl-4">
          <li v-for="(n, i) in a.digest.notes" :key="i">{{ n }}</li>
        </ul>
      </div>

      <div class="mt-2 flex flex-wrap items-center gap-1">
        <ElButton v-if="!readonly && a.status !== 'failed' && sentOf(a)" size="small" @click="emit('quote', a)">再次引用到输入框</ElButton>
        <ElButton v-if="hasDigest(a)" size="small" text @click="opened = opened === a.id ? null : a.id">
          {{ opened === a.id ? '收起' : 'AI 读到了什么' }}
        </ElButton>
      </div>
    </article>
    <p class="m-0 text-12px text-[var(--el-text-color-secondary)] leading-relaxed">
      附件只在发它的那条消息、以及由它开始的那次生成或修改里交给 AI；之后的消息要再用，请点「再次引用到输入框」，或在话里说出文件名。<br />
      附件会发送给第三方大模型（如 Kimi）分析，内容只作为需求参考。
    </p>
  </div>
</template>

<style scoped>
.dock-card {
  border: 1px solid var(--el-border-color-lighter);
  background: var(--el-bg-color);
}
.dock-digest {
  background: var(--el-fill-color-light);
}
</style>
