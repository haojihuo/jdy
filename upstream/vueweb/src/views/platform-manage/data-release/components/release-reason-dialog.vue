<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElButton, ElCheckbox, ElCheckboxGroup, ElDialog, ElForm, ElFormItem, ElInput, ElInputNumber, ElMessage, ElRadio, ElRadioGroup } from 'element-plus';
import { pauseAll, registerPhone, submitBatch, submitCaseAction, submitResume } from '@/service/api/data-release';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { type BatchRow, CASE_ACTIONS, type CaseAction, type CaseRow, actionTip, batchKindText, forceHolds, holdText, reasonError } from '../data-release-model';
import BatchDetail from './batch-detail.vue';

/** 所有要写原因的操作共用：单家动作、提交批次、暂停全部、申请恢复 */
export type ReasonTarget = { type: 'case'; action: CaseAction; row: CaseRow } | { type: 'batch'; batch: BatchRow } | { type: 'pause' } | { type: 'resume' };

const props = defineProps<{ target: ReasonTarget | null }>();
const emit = defineEmits<{ done: []; stale: [] }>();
const visible = defineModel<boolean>({ required: true });

const days = ref<number | undefined>(30);
const result = ref<'REACHED' | 'FAILED' | ''>('');
const codes = ref<string[]>([]);
const reason = ref('');
const error = ref('');
const saving = ref(false);

const action = computed(() => (props.target?.type === 'case' ? props.target.action : null));
const instant = computed(() => props.target?.type === 'pause' || action.value === 'phone');
const forceable = computed(() => (props.target?.type === 'case' ? forceHolds(props.target.row) : []));
const danger = computed(() => props.target?.type === 'batch' || action.value === 'force');
const title = computed(() => {
  const t = props.target;
  if (t?.type === 'case') return CASE_ACTIONS.find((a) => a.key === t.action)?.label ?? '';
  if (t?.type === 'batch') return `提交${batchKindText(t.batch.kind)}名单：${t.batch.batch_no}`;
  return t?.type === 'pause' ? '暂停全部' : '申请恢复运行';
});
const tip = computed(() => {
  const t = props.target;
  if (t?.type === 'case') return actionTip(t.action, t.row);
  if (t?.type === 'batch') {
    return t.batch.kind === 'PURGE'
      ? `另一位员工批准后，下面 ${t.batch.items.length} 家企业的数据会按时彻底清除，无法恢复。提交前请逐家核对。`
      : `另一位员工批准后，下面 ${t.batch.items.length} 家企业会停用，数据保留。提交前请逐家核对。`;
  }
  return t?.type === 'pause' ? '提交后马上停下所有自动停用和清除，对所有企业生效。恢复要两个人。' : '另一位员工批准后，自动停用和清除会按各自的开关继续运行。';
});

watch(visible, (open) => {
  if (!open) return;
  days.value = 30;
  result.value = '';
  codes.value = [];
  reason.value = '';
  error.value = '';
});

async function send(t: ReasonTarget, text: string) {
  if (t.type === 'pause') return pauseAll(text);
  if (t.type === 'resume') return submitResume(text);
  if (t.type === 'batch') return submitBatch(t.batch.id, text);
  if (t.action === 'phone') return registerPhone(t.row.id, result.value as 'REACHED' | 'FAILED', text);
  if (t.row.company_id === null) throw new Error('这条记录缺少企业编号，请刷新后再试');
  return submitCaseAction(t.action, t.row.company_id, text, t.action === 'extend' ? { days: days.value } : t.action === 'force' ? { codes: codes.value } : {});
}

async function submit() {
  const t = props.target;
  if (saving.value || !t) return;
  if (action.value === 'extend' && !(Number.isInteger(days.value) && days.value! >= 1 && days.value! <= 365)) error.value = '延长天数要填 1 到 365';
  else if (action.value === 'phone' && !result.value) error.value = '请选择电话打通了没有';
  else if (action.value === 'force' && !codes.value.length) error.value = '请选择要放行哪一种原因';
  else error.value = reasonError(reason.value) ?? '';
  if (error.value) return;
  saving.value = true;
  try {
    await send(t, reason.value.trim());
    ElMessage.success(instant.value ? (t.type === 'pause' ? '已全部暂停' : '已登记') : '已提交，等另一位员工批准');
    visible.value = false;
    emit('done');
  } catch (e) {
    if ((e as Error)?.message === 'cancelled') return;
    error.value = jdy2ErrorMessage(e, '没有提交成功，请稍后再试');
    if ((e as { response?: { status?: number } })?.response?.status === 409) emit('stale');
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <ElDialog v-model="visible" :title="title" width="min(560px, calc(100vw - 24px))" append-to-body :close-on-click-modal="false" class="release-dialog">
    <ElAlert :type="danger ? 'error' : 'info'" :closable="false" :title="tip" class="mb-12px" />
    <BatchDetail v-if="target?.type === 'batch'" class="mb-12px" :items="target.batch.items" />
    <ElForm label-position="top" @submit.prevent>
      <ElFormItem v-if="action === 'extend'" label="延长几天" required>
        <ElInputNumber v-model="days" :min="1" :max="365" :precision="0" />
      </ElFormItem>
      <ElFormItem v-if="action === 'force'" label="放行哪种原因" required>
        <ElCheckboxGroup v-if="forceable.length" v-model="codes">
          <ElCheckbox v-for="h in forceable" :key="h.code" :value="h.code">{{ holdText(h) }}</ElCheckbox>
        </ElCheckboxGroup>
        <span v-else>现在挡住的原因都不能人工放行。</span>
      </ElFormItem>
      <ElFormItem v-if="action === 'phone'" label="电话结果" required>
        <ElRadioGroup v-model="result">
          <ElRadio value="REACHED">打通了，已告知</ElRadio>
          <ElRadio value="FAILED">没打通</ElRadio>
        </ElRadioGroup>
      </ElFormItem>
      <ElFormItem :label="action === 'phone' ? '通话情况（不要写电话号码）' : '原因'" required>
        <ElInput v-model="reason" type="textarea" :rows="3" maxlength="500" show-word-limit placeholder="至少 4 个字" />
      </ElFormItem>
    </ElForm>
    <div v-if="error" class="release-dialog__error text-13px text-[var(--el-color-danger)]">{{ error }}</div>
    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton :type="danger ? 'danger' : 'primary'" :loading="saving" @click="submit">{{ instant ? '确定' : '提交，等另一人批准' }}</ElButton>
    </template>
  </ElDialog>
</template>
