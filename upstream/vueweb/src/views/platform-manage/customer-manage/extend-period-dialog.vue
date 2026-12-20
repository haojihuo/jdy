<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import type { PlatformCustomerListItemDto } from '@/service/api/platform-customers';
import {
  extendPlatformCustomerPeriod,
  extractPlatformCustomerErrorMessage,
} from '@/service/api/platform-customers';
import { useAuthStore } from '@/store/modules/auth';
import StandardDialog from '@/components/common/standard-dialog.vue';

const props = defineProps<{
  item: PlatformCustomerListItemDto | null;
}>();

const emit = defineEmits<{
  success: [];
}>();

const visible = defineModel<boolean>({ required: true });

const authStore = useAuthStore();
const submitting = ref(false);

const ADJUST_MODES = [
  { value: 'extend', label: '延长 N 天' },
  { value: 'shorten', label: '缩短 N 天' },
  { value: 'fixed', label: '设置固定到期日' },
] as const;

const ADJUST_REASONS = [
  '试用延期',
  '企业认证跟进',
  '合同流程中',
  '已付款待开票',
  'VIP特殊支持',
  '手动备注',
] as const;

type AdjustMode = (typeof ADJUST_MODES)[number]['value'];

const adjustMode = ref<AdjustMode>('extend');
const adjustDays = ref(7);
const fixedExpiresAt = ref('');
const adjustReason = ref<(typeof ADJUST_REASONS)[number]>('试用延期');
const remark = ref('');

const operatorName = computed(() => authStore.userInfo.userName || '当前用户');

const currentExpiresLabel = computed(() => {
  const raw = props.item?.expires_at;
  if (!raw) return '-';
  const date = new Date(raw);
  if (Number.isNaN(date.getTime())) return raw;
  const y = date.getFullYear();
  const m = String(date.getMonth() + 1).padStart(2, '0');
  const d = String(date.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
});

const showAdjustDays = computed(
  () => adjustMode.value === 'extend' || adjustMode.value === 'shorten',
);

const showFixedDate = computed(() => adjustMode.value === 'fixed');

function resetForm() {
  adjustMode.value = 'extend';
  adjustDays.value = 7;
  fixedExpiresAt.value = currentExpiresLabel.value !== '-' ? currentExpiresLabel.value : '';
  adjustReason.value = '试用延期';
  remark.value = '';
}

function parseBaseDate(): Date {
  const raw = props.item?.expires_at;
  if (raw) {
    const parsed = new Date(raw);
    if (!Number.isNaN(parsed.getTime())) return parsed;
  }
  return new Date();
}

function formatDateOnly(date: Date) {
  const y = date.getFullYear();
  const m = String(date.getMonth() + 1).padStart(2, '0');
  const d = String(date.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

function computeExpiresAt(): string | null {
  if (adjustMode.value === 'fixed') {
    return fixedExpiresAt.value || null;
  }
  const days = Number(adjustDays.value);
  if (!Number.isFinite(days) || days <= 0) return null;
  const base = parseBaseDate();
  const next = new Date(base);
  const delta = adjustMode.value === 'extend' ? days : -days;
  next.setDate(next.getDate() + delta);
  return formatDateOnly(next);
}

async function handleConfirm() {
  if (!props.item) return;

  const expiresAt = computeExpiresAt();
  if (!expiresAt) {
    ElMessage.warning(adjustMode.value === 'fixed' ? '请选择固定到期日' : '请输入有效的调整天数');
    return;
  }

  submitting.value = true;
  try {
    await extendPlatformCustomerPeriod(props.item.company_id, {
      expires_at: expiresAt,
      adjust_reason: adjustReason.value,
      remark: remark.value.trim() || undefined,
    });
    ElMessage.success('使用时间已更新');
    visible.value = false;
    emit('success');
  } catch (error) {
    ElMessage.error(extractPlatformCustomerErrorMessage(error));
  } finally {
    submitting.value = false;
  }
}

watch(
  () => visible.value,
  (open) => {
    if (open) resetForm();
  },
);
</script>

<template>
  <StandardDialog
    v-model="visible"
    width="720px"
    top="8vh"
    :show-fullscreen="false"
    class="customer-extend-dialog"
  >
    <template #title>
      <div class="customer-dialog__title-wrap">
        <div class="customer-dialog__title">修改使用时间</div>
        <div class="customer-dialog__subtitle">{{ item?.company_name || '-' }}</div>
      </div>
    </template>

    <div class="customer-dialog__body">
      <div class="customer-dialog__grid">
        <div class="customer-dialog__field">
          <label class="customer-dialog__label">当前到期时间</label>
          <ElInput class="customer-dialog__input" :model-value="currentExpiresLabel" readonly />
        </div>

        <div class="customer-dialog__field">
          <label class="customer-dialog__label">调整方式</label>
          <ElSelect v-model="adjustMode" class="customer-dialog__select">
            <ElOption
              v-for="opt in ADJUST_MODES"
              :key="opt.value"
              :label="opt.label"
              :value="opt.value"
            />
          </ElSelect>
        </div>

        <div v-if="showAdjustDays" class="customer-dialog__field">
          <label class="customer-dialog__label">调整天数</label>
          <ElInput
            v-model.number="adjustDays"
            class="customer-dialog__input"
            type="number"
            :min="1"
            placeholder="请输入天数"
          />
        </div>

        <div v-if="showFixedDate" class="customer-dialog__field">
          <label class="customer-dialog__label">固定到期日</label>
          <ElDatePicker
            v-model="fixedExpiresAt"
            class="customer-dialog__input customer-dialog__datepicker"
            type="date"
            value-format="YYYY-MM-DD"
            placeholder="请选择到期日期"
          />
        </div>

        <div
          class="customer-dialog__field"
          :class="{ 'customer-dialog__field--full': showFixedDate }"
        >
          <label class="customer-dialog__label">调整原因</label>
          <ElSelect v-model="adjustReason" class="customer-dialog__select">
            <ElOption
              v-for="reason in ADJUST_REASONS"
              :key="reason"
              :label="reason"
              :value="reason"
            />
          </ElSelect>
        </div>

        <div class="customer-dialog__field customer-dialog__field--full">
          <label class="customer-dialog__label">操作人</label>
          <ElInput class="customer-dialog__input" :model-value="operatorName" readonly />
        </div>

        <div class="customer-dialog__field customer-dialog__field--full">
          <label class="customer-dialog__label">备注</label>
          <ElInput
            v-model="remark"
            class="customer-dialog__textarea"
            type="textarea"
            :rows="4"
            placeholder="请输入本次调整说明"
          />
        </div>
      </div>
    </div>

    <template #footer>
      <div class="customer-dialog__footer">
        <button
          class="customer-dialog__btn customer-dialog__btn--ghost"
          type="button"
          :disabled="submitting"
          @click="visible = false"
        >
          取消
        </button>
        <button
          class="customer-dialog__btn customer-dialog__btn--primary"
          type="button"
          :disabled="submitting"
          @click="handleConfirm"
        >
          确定
        </button>
      </div>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
@use './customer-dialog.scss';
</style>
