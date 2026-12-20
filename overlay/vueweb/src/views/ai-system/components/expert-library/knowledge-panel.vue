<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import type { AiExpertKnowledgeItem, AiKnowledgeStatus } from '@/service/api/ai-expert';
import StandardDialog from '@/components/common/standard-dialog.vue';
import { ACCEPTED_EXTENSIONS } from './extract-text';

defineOptions({ name: 'AiWorkflowKnowledgePanel' });

defineProps<{
  items: AiExpertKnowledgeItem[];
  editable: boolean;
  busy?: boolean;
  /** 正在浏览器里解析的文件名 */
  parsing?: string;
}>();

const emit = defineEmits<{
  file: [file: File];
  paste: [title: string, text: string];
  recompile: [knowledgeId: number];
  remove: [knowledgeId: number];
}>();

const picker = ref<HTMLInputElement>();
const pasteVisible = ref(false);
const pasteTitle = ref('');
const pasteText = ref('');

const accept = ACCEPTED_EXTENSIONS.join(',');

const STATUS_META: Record<
  AiKnowledgeStatus,
  { label: string; type: 'info' | 'warning' | 'success' | 'danger' }
> = {
  pending: { label: '待编译', type: 'info' },
  compiling: { label: '编译中', type: 'warning' },
  ready: { label: '已就绪', type: 'success' },
  failed: { label: '失败', type: 'danger' },
};

const pasteValid = computed(
  () => pasteTitle.value.trim().length > 0 && pasteText.value.trim().length >= 20,
);

/**
 * 原生 input 而不是 ElUpload：ElUpload 的心智模型是「交给它上传」，而这里的文件
 * 根本不直接上传 —— 要先在浏览器里解析出正文，再走两个不同的接口。
 */
function onPick(event: Event) {
  const input = event.target as HTMLInputElement;
  Array.from(input.files ?? []).forEach((file) => emit('file', file));
  // 清空 value，否则连续选同一个文件不会再触发 change
  input.value = '';
}

function submitPaste() {
  emit('paste', pasteTitle.value.trim(), pasteText.value.trim());
  pasteVisible.value = false;
  pasteTitle.value = '';
  pasteText.value = '';
}

async function confirmRemove(item: AiExpertKnowledgeItem) {
  try {
    await ElMessageBox.confirm(
      `删除《${item.title}》之后，它带进来的模块与字段会从知识包里一并消失。`,
      '确认删除这篇知识？',
      { type: 'warning', confirmButtonText: '删除', cancelButtonText: '取消' },
    );
  } catch {
    return;
  }
  emit('remove', item.id);
}

function showError(item: AiExpertKnowledgeItem) {
  ElMessage({
    message: item.compile_error ?? '没有更多信息',
    type: 'error',
    duration: 8000,
    showClose: true,
  });
}

function formatLength(chars: number): string {
  return chars >= 10000 ? `${(chars / 10000).toFixed(1)} 万字` : `${chars} 字`;
}
</script>

<template>
  <div class="knowledge">
    <div class="knowledge__toolbar">
      <div class="knowledge__intro">
        投喂行业规范、管理制度或台账模板，AI 会把它们提炼成结构化的知识包。
        <span class="knowledge__formats">支持 {{ accept }}</span>
      </div>
      <div v-if="editable" class="knowledge__actions">
        <ElButton @click="pasteVisible = true">粘贴文字</ElButton>
        <ElButton type="primary" :loading="Boolean(parsing)" @click="picker?.click()">
          {{ parsing ? `正在解析 ${parsing}` : '上传文件' }}
        </ElButton>
        <input
          ref="picker"
          type="file"
          multiple
          :accept="accept"
          class="knowledge__input"
          @change="onPick"
        />
      </div>
    </div>

    <ElEmpty v-if="!items.length" description="还没有投喂任何知识">
      <span class="knowledge__empty-hint">
        内置专家自带一份手写知识包，可以直接用；投喂的资料会在它基础上叠加。
      </span>
    </ElEmpty>

    <div v-else class="knowledge__list">
      <div v-for="item in items" :key="item.id" class="knowledge__item">
        <div class="knowledge__main">
          <div class="knowledge__title">
            <span class="knowledge__name">{{ item.title }}</span>
            <ElTag :type="STATUS_META[item.status].type" size="small" effect="light">
              {{ STATUS_META[item.status].label }}
            </ElTag>
            <ElTag v-if="item.source_type === 'file'" size="small" type="info" effect="plain">
              {{ item.file_name }}
            </ElTag>
          </div>
          <div class="knowledge__meta">
            <span>{{ formatLength(item.text_length) }}</span>
            <template v-if="item.status === 'ready'">
              <span>{{ item.stats.modules }} 模块</span>
              <span>{{ item.stats.forms }} 表单</span>
              <span>{{ item.stats.fields }} 字段</span>
              <span v-if="item.stats.questions">{{ item.stats.questions }} 追问</span>
            </template>
            <span v-if="item.created_at">{{ item.created_at.slice(0, 10) }}</span>
          </div>
          <!-- 部分分段失败时状态仍是 ready，但原因要照实说出来 -->
          <div v-if="item.compile_error" class="knowledge__error" @click="showError(item)">
            {{ item.compile_error }}
          </div>
        </div>

        <div v-if="editable" class="knowledge__ops">
          <ElButton
            link
            type="primary"
            :disabled="busy || item.status === 'compiling'"
            @click="emit('recompile', item.id)"
          >
            重新编译
          </ElButton>
          <ElButton link type="danger" :disabled="busy" @click="confirmRemove(item)">删除</ElButton>
        </div>
      </div>
    </div>

    <StandardDialog v-model="pasteVisible" title="粘贴知识正文" width="760px">
      <ElForm label-width="72px">
        <ElFormItem label="标题">
          <ElInput v-model="pasteTitle" placeholder="如 公司安全生产责任制度" maxlength="255" />
        </ElFormItem>
        <ElFormItem label="正文">
          <ElInput
            v-model="pasteText"
            type="textarea"
            :rows="16"
            placeholder="把规范条文、制度正文或表单字段清单贴进来。段落之间留空行，提炼效果会更好。"
          />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="pasteVisible = false">取消</ElButton>
        <ElButton type="primary" :disabled="!pasteValid" :loading="busy" @click="submitPaste">
          提交并编译
        </ElButton>
      </template>
    </StandardDialog>
  </div>
</template>

<style scoped lang="scss">
.knowledge__toolbar {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
  margin-bottom: 16px;
}

.knowledge__intro {
  font-size: 13px;
  line-height: 1.6;
  color: #64748b;
}

.knowledge__formats {
  display: block;
  font-size: 12px;
  color: #94a3b8;
}

.knowledge__actions {
  display: flex;
  flex-shrink: 0;
  gap: 8px;
}

.knowledge__input {
  display: none;
}

.knowledge__empty-hint {
  font-size: 12px;
  color: #94a3b8;
}

.knowledge__list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.knowledge__item {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
  padding: 12px 14px;
  border: 1px solid #e6eaf0;
  border-radius: 10px;
  background: #fff;
}

.knowledge__main {
  min-width: 0;
  flex: 1;
}

.knowledge__title {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 6px;
}

.knowledge__name {
  overflow: hidden;
  font-size: 14px;
  font-weight: 600;
  color: #1f2937;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.knowledge__meta {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  font-size: 12px;
  color: #94a3b8;
}

.knowledge__error {
  margin-top: 6px;
  overflow: hidden;
  font-size: 12px;
  line-height: 1.5;
  color: #dc2626;
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: pointer;
}

.knowledge__ops {
  display: flex;
  flex-shrink: 0;
  gap: 4px;
}
</style>
