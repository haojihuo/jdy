<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElButton, ElIcon, ElMessage, ElUpload } from 'element-plus';
import type { UploadRequestOptions } from 'element-plus';
import { CircleCheckFilled, CopyDocument, Upload } from '@element-plus/icons-vue';
import { uploadOssFile } from '@/service/api/oss';
import { submitBillingRechargeReceipt } from '@/service/api/billing';
import { billingErrorText, formatCents, statusOf, RECHARGE_STATUS } from './billing-format';

/**
 * 对公转账：展示收款账户（billing 从配置读出来随充值单返回）+ 上传转账回单。
 * 回单先走现有的 OSS 上传（/api/v1/oss/files，biz_domain=billing-receipt，私有），
 * 再把文件 id / 地址交给 POST /billing/recharges/{no}/receipt；平台审核通过后入账（契约 D9）。
 */
defineOptions({ name: 'BillingBankTransfer' });

const props = defineProps<{ recharge: Api.Billing.Recharge }>();
const emit = defineEmits<{ uploaded: [recharge: Api.Billing.Recharge] }>();

const uploading = ref(false);
const receiptName = ref('');
const current = ref<Api.Billing.Recharge>(props.recharge);

const payee = computed(() => current.value.payee ?? props.recharge.payee ?? {});
const status = computed(() => statusOf(RECHARGE_STATUS, current.value.status));
const hasReceipt = computed(() => Boolean(current.value.receipt_url || current.value.receipt_file_id || receiptName.value));
const canUpload = computed(() => ['PENDING', 'REVIEWING', 'REJECTED'].includes(String(current.value.status).toUpperCase()));

const rows = computed(() =>
  [
    { label: '收款户名', value: payee.value.account_name },
    { label: '开户银行', value: payee.value.bank_name },
    { label: '银行账号', value: payee.value.account_no },
    { label: '转账金额', value: formatCents(current.value.amount_cents), plain: true },
    { label: '转账附言（付款单号）', value: payee.value.memo || current.value.recharge_no },
  ].filter((r) => r.value),
);

async function copy(text: string | undefined) {
  if (!text) return;
  try {
    await navigator.clipboard.writeText(text);
    ElMessage.success('已复制');
  } catch {
    ElMessage.info(text);
  }
}

function beforeUpload(file: File) {
  const okType = /^image\//.test(file.type) || file.type === 'application/pdf';
  if (!okType) {
    ElMessage.warning('请上传图片或 PDF 格式的回单');
    return false;
  }
  if (file.size > 10 * 1024 * 1024) {
    ElMessage.warning('回单文件不能超过 10 MB');
    return false;
  }
  return true;
}

async function doUpload(options: UploadRequestOptions) {
  uploading.value = true;
  try {
    const rec = await uploadOssFile(options.file, 'billing-receipt', { visibility: 'private', bizId: current.value.recharge_no });
    const next = await submitBillingRechargeReceipt(current.value.recharge_no, {
      file_id: rec.id,
      url: rec.access_url ?? null,
      name: options.file.name,
    });
    receiptName.value = options.file.name;
    current.value = { ...current.value, ...(next ?? {}), receipt_file_id: rec.id };
    ElMessage.success('回单已提交，平台审核通过后自动入账');
    emit('uploaded', current.value);
  } catch (e) {
    ElMessage.error(billingErrorText(e, '回单上传失败，请重试'));
  } finally {
    uploading.value = false;
  }
}
</script>

<template>
  <div class="bt">
    <div class="bt__steps">
      <span class="is-done">① 生成转账单</span>
      <i />
      <span :class="{ 'is-done': hasReceipt }">② 转账并上传回单</span>
      <i />
      <span :class="{ 'is-done': String(current.status).toUpperCase() === 'SUCCESS' }">③ 平台审核入账</span>
    </div>

    <dl class="bt__payee">
      <div v-for="row in rows" :key="row.label" class="bt__row">
        <dt>{{ row.label }}</dt>
        <dd>
          <strong :class="{ 'is-amount': row.label === '转账金额' }">{{ row.value }}</strong>
          <ElButton v-if="!row.plain" link type="primary" :icon="CopyDocument" @click="copy(row.value)">复制</ElButton>
        </dd>
      </div>
      <div v-if="!payee.account_no" class="bt__row is-empty">
        <dt>收款账户</dt>
        <dd>暂时没有可显示的收款账户，请先不要转账，联系平台客服确认。</dd>
      </div>
    </dl>
    <p class="bt__tip">
      <!-- 附言里填的是 PY 开头的付款单号；以前存下的提示写的是「充值单号」，统一叫法（RT3） -->
      {{ (payee.notice || '请使用企业对公账户转账，并在附言里填写上面的付款单号，便于平台核对。转账后上传银行回单，通常 1 个工作日内审核入账。').replace('充值单号', '付款单号') }}
    </p>

    <div class="bt__upload">
      <div class="bt__upload-state">
        <span class="bt__status" :class="`is-${status.tone}`">{{ status.label }}</span>
        <span v-if="hasReceipt" class="bt__receipt">
          <ElIcon><CircleCheckFilled /></ElIcon>
          已上传回单{{ receiptName ? `：${receiptName}` : '' }}
        </span>
        <span v-if="current.reject_reason" class="bt__reject">驳回原因：{{ current.reject_reason }}</span>
      </div>
      <ElUpload
        v-if="canUpload"
        :show-file-list="false"
        accept="image/*,application/pdf"
        :before-upload="beforeUpload"
        :http-request="doUpload"
      >
        <ElButton type="primary" plain :icon="Upload" :loading="uploading">{{ hasReceipt ? '重新上传回单' : '上传转账回单' }}</ElButton>
      </ElUpload>
    </div>
  </div>
</template>

<style scoped lang="scss">
.bt {
  &__steps {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 14px;
    font-size: 12px;
    color: var(--el-text-color-secondary);

    i {
      flex: 1;
      height: 1px;
      background: var(--el-border-color-lighter);
    }

    .is-done {
      color: var(--el-color-primary);
      font-weight: 600;
    }
  }

  &__payee {
    margin: 0;
    padding: 6px 16px;
    border-radius: 10px;
    background: var(--el-fill-color-lighter);
  }

  &__row {
    display: flex;
    align-items: center;
    min-height: 38px;
    border-bottom: 1px dashed var(--el-border-color-lighter);

    &:last-child {
      border-bottom: 0;
    }

    dt {
      width: 80px;
      flex-shrink: 0;
      color: var(--el-text-color-secondary);
      font-size: 13px;
    }

    dd {
      display: flex;
      align-items: center;
      gap: 8px;
      margin: 0;
      flex: 1;
      min-width: 0;
      word-break: break-all;
    }

    strong {
      font-weight: 600;
      color: var(--el-text-color-primary);
      font-variant-numeric: tabular-nums;
    }

    .is-amount {
      color: var(--el-color-danger);
      font-size: 16px;
    }

    &.is-empty dd {
      color: var(--el-color-warning);
      font-size: 13px;
    }
  }

  &__tip {
    margin: 10px 0 0;
    font-size: 12px;
    line-height: 1.6;
    color: var(--el-text-color-secondary);
  }

  &__upload {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-top: 14px;
    flex-wrap: wrap;
  }

  &__upload-state {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    font-size: 13px;
  }

  &__status {
    padding: 2px 8px;
    border-radius: 6px;
    font-size: 12px;

    &.is-warning {
      background: var(--el-color-warning-light-9);
      color: var(--el-color-warning);
    }

    &.is-primary {
      background: var(--el-color-primary-light-9);
      color: var(--el-color-primary);
    }

    &.is-success {
      background: var(--el-color-success-light-9);
      color: var(--el-color-success);
    }

    &.is-danger {
      background: var(--el-color-danger-light-9);
      color: var(--el-color-danger);
    }

    &.is-info {
      background: var(--el-fill-color);
      color: var(--el-text-color-secondary);
    }
  }

  &__receipt {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    color: var(--el-color-success);
  }

  &__reject {
    color: var(--el-color-danger);
  }
}
</style>
