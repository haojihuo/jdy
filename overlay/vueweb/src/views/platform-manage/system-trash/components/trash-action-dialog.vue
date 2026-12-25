<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDialog, ElForm, ElFormItem, ElInput, ElInputNumber, ElMessage } from 'element-plus';
import { fetchTrashSettings, saveTrashSettings, submitTrashRequest } from '@/service/api/system-trash';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { type TrashRow, monthsError, reasonError, timeText } from '../system-trash-model';

/** 找回 / 延长保留（提交双人审批）和改保留期（二次验证后立即生效）共用的弹窗，都必须写原因 */
export type TrashDialogMode = 'recover' | 'extend' | 'settings';

const props = defineProps<{ mode: TrashDialogMode; row: TrashRow | null; currentMonths: number | null }>();
const emit = defineEmits<{ done: []; stale: [] }>();
const visible = defineModel<boolean>({ required: true });

const months = ref<number | undefined>();
const reason = ref('');
const error = ref('');
const saving = ref(false);
const last = ref('');

const isSettings = computed(() => props.mode === 'settings');
const maxMonths = computed(() => (isSettings.value ? 60 : 24));
const title = computed(() => ({ recover: '找回系统', extend: '延长保留', settings: '改保留期' })[props.mode]);
const tip = computed(
  () =>
    ({
      recover: '提交后要另一位员工复核，通过后才会找回。找回的系统先放在客户的「已关闭」里，客户自己恢复后才能用；找回后会重新占用客户的应用数、记录数和附件空间，放不下就找不回来。',
      extend: '没过期的在现在的到期日上往后加，已过期的从今天往后加。提交后要另一位员工复核，通过后才会延长。',
      settings: '保存后马上生效，只影响以后删除的系统，已经在留底的不变。',
    })[props.mode],
);

watch(visible, async (open) => {
  if (!open) return;
  reason.value = '';
  error.value = '';
  last.value = '';
  months.value = isSettings.value ? (props.currentMonths ?? undefined) : 1;
  if (!isSettings.value) return;
  try {
    const s = await fetchTrashSettings();
    if (!visible.value || !isSettings.value) return;
    if (months.value === undefined && s.months !== null) months.value = s.months;
    if (s.updated_at) last.value = `上次修改：${timeText(s.updated_at)}${s.reason ? `，原因：${s.reason}` : ''}`;
  } catch {
    // 只影响「上次修改」这行小字，不挡修改
  }
});

async function submit() {
  if (saving.value) return;
  const badMonths = props.mode === 'recover' ? null : monthsError(months.value, maxMonths.value);
  error.value = badMonths ? `月数${badMonths}` : (reasonError(reason.value) ?? '');
  if (!error.value && isSettings.value && months.value === props.currentMonths) error.value = '和现在的保留期一样，不用改';
  if (error.value) return;
  const row = props.row;
  const text = reason.value.trim();
  saving.value = true;
  try {
    if (isSettings.value) {
      await saveTrashSettings(months.value as number, text);
      ElMessage.success('保留期已改好');
    } else {
      if (!row || row.trash_id === null || row.company_id === null) throw new Error('这条记录缺少编号，请刷新后再试');
      if (props.mode === 'recover') await submitTrashRequest('recover-system', row.company_id, { trash_id: row.trash_id }, text);
      else await submitTrashRequest('extend-system-trash', row.company_id, { trash_id: row.trash_id, months: months.value as number }, text);
      ElMessage.success('已提交，等另一位员工复核');
    }
    visible.value = false;
    emit('done');
  } catch (e) {
    if ((e as Error)?.message === 'cancelled') return;
    error.value = jdy2ErrorMessage(e, '没有提交成功，请稍后再试');
    // 别人刚发起过、或者状态已经变了：背后的列表也跟着刷新
    if ((e as { response?: { status?: number } })?.response?.status === 409) emit('stale');
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <ElDialog v-model="visible" :title="title" width="min(520px, calc(100vw - 24px))" append-to-body :close-on-click-modal="false" class="system-trash-dialog">
    <ElAlert type="info" :closable="false" :title="tip" class="mb-12px" />
    <ElForm label-position="top" @submit.prevent>
      <ElFormItem v-if="!isSettings && row" label="系统">
        <div class="break-words lh-22px">
          {{ row.name ?? '（没有名称）' }}
          <div class="text-12px text-[var(--el-text-color-secondary)]">{{ row.company_name ?? '（没有企业名称）' }} · 现在的到期日 {{ timeText(row.expires_at) }}</div>
        </div>
      </ElFormItem>
      <ElFormItem v-if="mode !== 'recover'" :label="isSettings ? '删除后留底几个月' : '再保留几个月'" required>
        <ElInputNumber v-model="months" :min="1" :max="maxMonths" :precision="0" />
        <span class="ml-8px text-12px text-[var(--el-text-color-secondary)]">1 到 {{ maxMonths }} 个月</span>
      </ElFormItem>
      <ElFormItem label="原因" required>
        <ElInput v-model="reason" type="textarea" :rows="3" maxlength="500" show-word-limit placeholder="写清楚为什么，至少 4 个字" />
      </ElFormItem>
    </ElForm>
    <div v-if="last" class="break-words text-12px text-[var(--el-text-color-secondary)]">{{ last }}</div>
    <div v-if="error" class="system-trash-dialog__error mt-4px text-13px text-[var(--el-color-danger)]">{{ error }}</div>
    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton type="primary" :loading="saving" @click="submit">{{ isSettings ? '保存' : '提交审批' }}</ElButton>
    </template>
  </ElDialog>
</template>
