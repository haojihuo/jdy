<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElButton, ElCheckbox, ElDialog, ElInput, ElMessage } from 'element-plus';
import { type LogExportJob, type LogScope, createLogExport } from '@/service/api/log-center';
import { FIELD_LABEL } from './log-center-dict';

/**
 * 导出确认（A3 §2.5：导出属于 L2 敏感操作，要填原因并确认；写审计）。
 * 提交后网关先用同样条件查 1 行校验，再建异步任务；任务在后台生成 CSV（带导出人 / 导出时间水印列），24 小时后过期。
 */
defineOptions({ name: 'LogExportDialog' });

const props = defineProps<{
  modelValue: boolean;
  scope: LogScope;
  kind: string;
  kindLabel: string;
  filters: Record<string, unknown>;
  total: number | null;
}>();
const emit = defineEmits<{ 'update:modelValue': [v: boolean]; created: [job: LogExportJob] }>();

const reason = ref('');
const confirmed = ref(false);
const submitting = ref(false);

watch(
  () => props.modelValue,
  (v) => {
    if (v) {
      reason.value = '';
      confirmed.value = false;
    }
  },
);

const filterText = computed(() => {
  const parts = Object.entries(props.filters)
    .filter(([k, v]) => v !== '' && v !== null && v !== undefined && k !== 'page' && k !== 'per_page')
    .map(([k, v]) => `${FIELD_LABEL[k] ?? (k === 'from' ? '开始' : k === 'to' ? '结束' : k)}：${String(v)}`);
  return parts.length ? parts.join('；') : '无（默认最近 7 天）';
});

const canSubmit = computed(() => reason.value.trim().length >= 2 && reason.value.trim().length <= 200 && confirmed.value);

async function submit() {
  if (!canSubmit.value) return;
  submitting.value = true;
  try {
    const job = await createLogExport(props.scope, { kind: props.kind, filters: props.filters, reason: reason.value.trim() });
    ElMessage.success('导出任务已创建，生成好后在「我的导出」里下载');
    emit('created', job);
    emit('update:modelValue', false);
  } catch (e) {
    ElMessage.error((e as Error).message || '导出失败');
  } finally {
    submitting.value = false;
  }
}
</script>

<template>
  <ElDialog :model-value="modelValue" title="导出日志（敏感操作）" width="520px" @update:model-value="(v: boolean) => emit('update:modelValue', v)">
    <ElAlert type="warning" :closable="false" class="mb-12px" show-icon>
      <template #title>导出会被记入审计（谁、何时、什么条件、多少行），文件 24 小时后自动删除。</template>
    </ElAlert>
    <div class="log-export-dialog__row">
      <span class="log-export-dialog__k">内容</span><span>{{ kindLabel }}</span>
    </div>
    <div class="log-export-dialog__row">
      <span class="log-export-dialog__k">条件</span><span class="break-all">{{ filterText }}</span>
    </div>
    <div v-if="total !== null" class="log-export-dialog__row">
      <span class="log-export-dialog__k">预计行数</span><span>约 {{ total }} 行（超过上限的部分会截断）</span>
    </div>
    <div class="mt-12px mb-6px font-600">导出原因（必填）</div>
    <ElInput v-model="reason" type="textarea" :rows="3" maxlength="200" show-word-limit placeholder="例如：客户投诉排查、内审抽查" class="log-export-reason" />
    <ElCheckbox v-model="confirmed" class="mt-10px log-export-confirm">我确认导出内容仅用于上述用途，不外传</ElCheckbox>
    <template #footer>
      <ElButton @click="emit('update:modelValue', false)">取消</ElButton>
      <ElButton type="primary" :disabled="!canSubmit" :loading="submitting" class="log-export-submit" @click="submit">确认导出</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped>
.log-export-dialog__row {
  display: flex;
  gap: 8px;
  margin-bottom: 6px;
  font-size: 13px;
}
.log-export-dialog__k {
  flex: none;
  width: 64px;
  color: var(--el-text-color-secondary);
}
</style>
