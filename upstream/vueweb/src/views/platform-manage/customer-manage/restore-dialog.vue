<script setup lang="ts">
import { ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import type { PlatformCustomerListItemDto } from '@/service/api/platform-customers';
import {
  extractPlatformCustomerErrorMessage,
  restorePlatformCustomer,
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
  title: '\u6062\u590D\u4F01\u4E1A',
  infoIcon: '\u2139',
  infoText:
    '\u6062\u590D\u540E\uFF0C\u8BE5\u4F01\u4E1A\u7528\u6237\u53EF\u6B63\u5E38\u767B\u5F55\u4F7F\u7528\u7CFB\u7EDF\u3002',
  remarkLabel: '\u6062\u590D\u5907\u6CE8',
  remarkPlaceholder: '\u8BF7\u586B\u5199\u6062\u590D\u5907\u6CE8\uFF08\u9009\u586B\uFF09',
  cancel: '\u53D6\u6D88',
  confirm: '\u786E\u8BA4\u6062\u590D',
  successMsg: '\u4F01\u4E1A\u5DF2\u6062\u590D',
} as const;

const reason = ref('');
const submitting = ref(false);

watch(visible, (val) => {
  if (val) {
    reason.value = '';
  }
});

async function handleSubmit() {
  if (!props.item) return;

  submitting.value = true;
  try {
    await restorePlatformCustomer(props.item.company_id, {
      reason: reason.value.trim() || undefined,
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
  <StandardDialog v-model="visible" width="480px" :show-fullscreen="false" class="restore-dialog">
    <template #title>
      <div class="customer-dialog__title-wrap">
        <div class="customer-dialog__title">{{ UI.title }}</div>
        <div class="customer-dialog__subtitle">{{ item?.company_name || '-' }}</div>
      </div>
    </template>

    <div class="restore-form">
      <div class="restore-info">
        <span class="restore-info__icon">{{ UI.infoIcon }}</span>
        <span>{{ UI.infoText }}</span>
      </div>

      <div class="form-field">
        <label class="form-label">{{ UI.remarkLabel }}</label>
        <ElInput
          v-model="reason"
          type="textarea"
          :rows="3"
          :placeholder="UI.remarkPlaceholder"
          maxlength="500"
          show-word-limit
        />
      </div>
    </div>

    <template #footer>
      <ElButton @click="visible = false">{{ UI.cancel }}</ElButton>
      <ElButton type="primary" :loading="submitting" @click="handleSubmit">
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

.restore-form {
  display: flex;
  flex-direction: column;
  gap: 18px;
}

.restore-info {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  padding: 12px 14px;
  background: #dbeafe;
  border: 1px solid #93c5fd;
  border-radius: 6px;
  font-size: 13px;
  color: #1e40af;
  line-height: 1.5;
}

.restore-info__icon {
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
