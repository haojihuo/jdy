<script setup lang="ts">
import { ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import type { PlatformCustomerListItemDto } from '@/service/api/platform-customers';
import {
  extractPlatformCustomerErrorMessage,
  suspendPlatformCustomer,
} from '@/service/api/platform-customers';
import StandardDialog from '@/components/common/standard-dialog.vue';

const props = defineProps<{
  item: PlatformCustomerListItemDto | null;
}>();

const emit = defineEmits<{
  success: [];
}>();

const visible = defineModel<boolean>({ required: true });

const UI = {
  title: '\u5173\u505C\u4F01\u4E1A',
  warningIcon: '\u26A0',
  warningText:
    '\u5173\u505C\u540E\uFF0C\u8BE5\u4F01\u4E1A\u6240\u6709\u7528\u6237\u5C06\u88AB\u5F3A\u5236\u4E0B\u7EBF\u4E14\u65E0\u6CD5\u767B\u5F55\uFF0C\u5FAE\u4FE1\u6D88\u606F\u4E5F\u5C06\u505C\u6B62\u5904\u7406\u3002',
  reasonTypeLabel: '\u5173\u505C\u539F\u56E0\u7C7B\u578B',
  reasonViolation: '\u8FDD\u89C4\u5185\u5BB9',
  reasonOverdue: '\u6B20\u8D39\u903E\u671F',
  reasonOther: '\u5176\u4ED6\u539F\u56E0',
  detailLabel: '\u8BE6\u7EC6\u539F\u56E0',
  detailPlaceholder:
    '\u8BF7\u586B\u5199\u5173\u505C\u539F\u56E0\uFF08\u9009\u586B\uFF0C\u6700\u591A500\u5B57\uFF09',
  notifyCheckbox: '\u901A\u77E5\u4F01\u4E1A\u7BA1\u7406\u5458\uFF08\u77ED\u4FE1\uFF09',
  cancel: '\u53D6\u6D88',
  confirm: '\u786E\u8BA4\u5173\u505C',
  successMsg: '\u4F01\u4E1A\u5DF2\u5173\u505C',
} as const;

const REASON_TYPES = [
  { value: 'violation', label: UI.reasonViolation },
  { value: 'overdue', label: UI.reasonOverdue },
  { value: 'other', label: UI.reasonOther },
] as const;

const reasonType = ref<'violation' | 'overdue' | 'other'>('violation');
const reason = ref('');
const notifyAdmin = ref(true);
const submitting = ref(false);

watch(visible, (val) => {
  if (val) {
    reasonType.value = 'violation';
    reason.value = '';
    notifyAdmin.value = true;
  }
});

async function handleSubmit() {
  if (!props.item) return;

  submitting.value = true;
  try {
    await suspendPlatformCustomer(props.item.company_id, {
      reason_type: reasonType.value,
      reason: reason.value.trim() || undefined,
      notify_admin: notifyAdmin.value,
    });
    ElMessage.success(UI.successMsg);
    visible.value = false;
    emit('success');
  } catch (error) {
    ElMessage.error(extractPlatformCustomerErrorMessage(error));
  } finally {
    submitting.value = false;
  }
}
</script>

<template>
  <StandardDialog v-model="visible" width="520px" :show-fullscreen="false" class="suspend-dialog">
    <template #title>
      <div class="customer-dialog__title-wrap">
        <div class="customer-dialog__title">{{ UI.title }}</div>
        <div class="customer-dialog__subtitle">{{ item?.company_name || '-' }}</div>
      </div>
    </template>

    <div class="suspend-form">
      <div class="suspend-warning">
        <span class="suspend-warning__icon">{{ UI.warningIcon }}</span>
        <span>{{ UI.warningText }}</span>
      </div>

      <div class="form-field">
        <label class="form-label">{{ UI.reasonTypeLabel }}</label>
        <ElRadioGroup v-model="reasonType">
          <ElRadio v-for="rt in REASON_TYPES" :key="rt.value" :value="rt.value">
            {{ rt.label }}
          </ElRadio>
        </ElRadioGroup>
      </div>

      <div class="form-field">
        <label class="form-label">{{ UI.detailLabel }}</label>
        <ElInput
          v-model="reason"
          type="textarea"
          :rows="3"
          :placeholder="UI.detailPlaceholder"
          maxlength="500"
          show-word-limit
        />
      </div>

      <div class="form-field">
        <ElCheckbox v-model="notifyAdmin">
          {{ UI.notifyCheckbox }}
        </ElCheckbox>
      </div>
    </div>

    <template #footer>
      <ElButton @click="visible = false">{{ UI.cancel }}</ElButton>
      <ElButton type="danger" :loading="submitting" @click="handleSubmit">
        {{ UI.confirm }}
      </ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped>
.customer-dialog__title-wrap {
  display: flex;
  align-items: baseline;
  gap: 10px;
}

.customer-dialog__title {
  font-size: 16px;
  font-weight: 600;
  color: #1f2937;
}

.customer-dialog__subtitle {
  font-size: 13px;
  color: #8a92a4;
}

.suspend-form {
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.suspend-warning {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  padding: 12px 14px;
  background: #fef3cd;
  border: 1px solid #fde68a;
  border-radius: 6px;
  font-size: 13px;
  color: #92400e;
  line-height: 1.5;
}

.suspend-warning__icon {
  flex-shrink: 0;
  font-size: 16px;
}

.form-field {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.form-label {
  font-size: 13px;
  font-weight: 600;
  color: #374151;
}
</style>
