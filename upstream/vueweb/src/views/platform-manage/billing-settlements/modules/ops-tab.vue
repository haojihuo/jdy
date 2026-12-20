<script setup lang="ts">
import { onMounted, reactive, ref, watch } from 'vue';
import {
  ElButton,
  ElDialog,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElTable,
  ElTableColumn,
} from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import { OP_KINDS, OP_STATUS, SellerStatusTag, handleSellerError, labelOf } from '@/components/market-seller';
import { approveSettlementOp, fetchSettlementOps, rejectSettlementOp } from '@/service/api/market-settlement';

/**
 * 结算操作单（MH settlement_ops）：付款、扣保证金、调账 / 异议改判、确认收到应付平台款都在这里由「另一位」平台管理员审批。
 * 发起人 = 审批人时 billing 回 409 DUAL_REVIEW_REQUIRED（以后端为准）。付款审批必须录银行流水号（线下对公转账后录入）。
 */
defineOptions({ name: 'SettlementOpsTab' });

const emit = defineEmits<{ changed: [] }>();

const loading = ref(false);
const rows = ref<Api.MarketSettlement.Op[]>([]);
const q = reactive({ status: 'PENDING', kind: '' });

async function load() {
  loading.value = true;
  try {
    rows.value = await fetchSettlementOps({ status: q.status || undefined, kind: q.kind || undefined });
  } catch (e) {
    handleSellerError(e, '加载操作单失败');
  } finally {
    loading.value = false;
  }
}

const approveOpen = ref(false);
const current = ref<Api.MarketSettlement.Op | null>(null);
const form = reactive({ bank_serial_no: '', note: '' });
const saving = ref(false);

function openApprove(op: Api.MarketSettlement.Op) {
  current.value = op;
  form.bank_serial_no = '';
  form.note = '';
  approveOpen.value = true;
}

async function submitApprove() {
  if (!current.value) return;
  if (current.value.kind === 'PAY' && !form.bank_serial_no.trim()) {
    ElMessage.warning('付款审批必须录入银行流水号');
    return;
  }
  saving.value = true;
  try {
    await approveSettlementOp(current.value.op_no, { bank_serial_no: form.bank_serial_no.trim() || undefined, note: form.note || undefined });
    ElMessage.success('已审批并执行');
    approveOpen.value = false;
    load();
    emit('changed');
  } catch (e) {
    handleSellerError(e, '审批失败');
  } finally {
    saving.value = false;
  }
}

async function reject(op: Api.MarketSettlement.Op) {
  try {
    const { value } = await ElMessageBox.prompt('驳回原因', `驳回 ${op.op_no}`, { inputValidator: (v) => (v && v.trim() ? true : '必须写原因') });
    await rejectSettlementOp(op.op_no, value.trim());
    ElMessage.success('已驳回');
    load();
    emit('changed');
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '驳回失败');
  }
}

function payloadText(op: Api.MarketSettlement.Op): string {
  const p = op.payload ?? {};
  const parts: string[] = [];
  if (p.statement_no) parts.push(`结算单 ${p.statement_no}`);
  if (p.partner_subject_id) parts.push(`伙伴 ${p.partner_subject_id}`);
  if (p.item_id) parts.push(`明细 ${p.item_id}`);
  if (p.outcome) parts.push(`裁定 ${p.outcome}`);
  if (p.reason) parts.push(String(p.reason));
  return parts.join(' · ') || `${op.target_type} #${op.target_id}`;
}

watch(() => [q.status, q.kind], load);
onMounted(load);
defineExpose({ load });
</script>

<template>
  <div>
    <div class="ms-toolbar">
      <ElRadioGroup v-model="q.status" size="small">
        <ElRadioButton value="PENDING">待审批</ElRadioButton>
        <ElRadioButton value="APPROVED">已执行</ElRadioButton>
        <ElRadioButton value="REJECTED">已驳回</ElRadioButton>
      </ElRadioGroup>
      <ElSelect v-model="q.kind" clearable placeholder="全部类型" size="small">
        <ElOption v-for="(n, k) in OP_KINDS" :key="k" :value="k" :label="n" />
      </ElSelect>
      <span class="ms-toolbar__grow" />
      <ElButton :icon="Refresh" size="small" :loading="loading" @click="load" />
    </div>
    <ElTable v-loading="loading" :data="rows" size="small" border>
      <template #empty><ElEmpty description="没有操作单" :image-size="60" /></template>
      <ElTableColumn label="操作单号" prop="op_no" min-width="150" />
      <ElTableColumn label="类型" width="130">
        <template #default="{ row }">{{ labelOf(OP_KINDS, row.kind) }}</template>
      </ElTableColumn>
      <ElTableColumn label="对象" min-width="200" show-overflow-tooltip>
        <template #default="{ row }">{{ payloadText(row) }}</template>
      </ElTableColumn>
      <ElTableColumn label="金额" width="120" align="right">
        <template #default="{ row }">{{ formatCents(row.amount_cents) }}</template>
      </ElTableColumn>
      <ElTableColumn label="发起人 / 时间" width="160">
        <template #default="{ row }">
          {{ row.initiator_id }}
          <div class="ms-sub">{{ formatDateTime(row.created_at) }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="备注" prop="note" min-width="120" show-overflow-tooltip />
      <ElTableColumn label="状态" width="100">
        <template #default="{ row }"><SellerStatusTag :map="OP_STATUS" :value="row.status" /></template>
      </ElTableColumn>
      <ElTableColumn label="审批" width="160" fixed="right">
        <template #default="{ row }">
          <template v-if="row.status === 'PENDING'">
            <ElButton link type="primary" @click="openApprove(row)">审批执行</ElButton>
            <ElButton link type="danger" @click="reject(row)">驳回</ElButton>
          </template>
          <span v-else class="ms-sub">
            {{ row.approver_id ?? '—' }}{{ row.txn_no ? ` · 流水 ${row.txn_no}` : '' }}
          </span>
        </template>
      </ElTableColumn>
    </ElTable>

    <ElDialog v-model="approveOpen" :title="`审批 ${current?.op_no ?? ''}`" width="480px">
      <p v-if="current" class="ms-sub">
        {{ labelOf(OP_KINDS, current.kind) }} · {{ formatCents(current.amount_cents) }} · 发起人 {{ current.initiator_id }}（审批人不能是发起人）
      </p>
      <ElForm label-width="96px">
        <ElFormItem v-if="current?.kind === 'PAY'" label="银行流水号" required>
          <ElInput v-model="form.bank_serial_no" maxlength="64" placeholder="线下对公转账后录入" />
        </ElFormItem>
        <ElFormItem label="审批意见"><ElInput v-model="form.note" maxlength="255" /></ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="approveOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="submitApprove">批准并执行</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;
</style>
