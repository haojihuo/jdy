<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { ElAlert, ElButton, ElEmpty, ElInputNumber, ElMessage, ElMessageBox, ElOption, ElSelect, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { formatCents, formatDate } from '@/components/billing/billing-format';
import { DEBT_STAGE, SellerStatusTag, handleSellerError, optionsOf, resolveSellerError, toastDualPending } from '@/components/market-seller';
import { fetchAdminDebts, issueReceivable, requestDepositDeduct } from '@/service/api/market-settlement';

/**
 * 伙伴欠款与反向结算单（MH DebtService，M2 §5.5 四级追偿）：
 *   NETTING 抵后续结算（自动，抵满 2 期且满 30 天才升级）→ DEPOSIT_DUE 扣保证金（双人）→ RECEIVABLE_ISSUED 出「应付平台款」反向单
 *   → OVERDUE 逾期（billing 通知 partner 打 ARREARS 标记，可转违约账单）。
 * 出反向单前必须先扣过保证金（或保证金为 0），否则 billing 回 DEPOSIT_FIRST —— 这里给出明确提示。
 * 欠款是「货款返还」不是罚款；只有逾期不还或恶意才转违约账单（在合作伙伴「违约账单」页处理，不在本页）。
 */
defineOptions({ name: 'SettlementDebtsTab' });

const emit = defineEmits<{ 'op-created': []; 'open-statement': [id: number] }>();

const loading = ref(false);
const rows = ref<Api.MarketSettlement.Debt[]>([]);
const q = reactive({ stage: '', partner_subject_id: undefined as number | undefined });

async function load() {
  loading.value = true;
  try {
    rows.value = await fetchAdminDebts({ stage: q.stage || undefined, partner_subject_id: q.partner_subject_id || undefined });
  } catch (e) {
    handleSellerError(e, '加载欠款失败');
  } finally {
    loading.value = false;
  }
}

async function deduct(d: Api.MarketSettlement.Debt) {
  try {
    const { value } = await ElMessageBox.prompt(
      `从伙伴 ${d.partner_subject_id} 的保证金扣回欠款 ${formatCents(d.remaining_cents)}（不足按实际扣）。需另一位平台管理员审批。`,
      '发起扣保证金',
      { inputPlaceholder: '备注（可选）', confirmButtonText: '发起', type: 'warning' },
    );
    await requestDepositDeduct(d.id, value || undefined);
    toastDualPending('扣保证金');
    emit('op-created');
    load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '发起扣保证金失败');
  }
}

async function receivable(d: Api.MarketSettlement.Debt) {
  try {
    await ElMessageBox.confirm(
      `为欠款 ${d.debt_no} 出「应付平台款」反向结算单（${formatCents(d.remaining_cents)}），伙伴需在 15 天内对公付款。`,
      '出应付平台款',
      { type: 'warning' },
    );
    const st = await issueReceivable(d.id);
    ElMessage.success(`已出单 ${st.statement_no}`);
    load();
  } catch (e) {
    if (e === 'cancel' || e === 'close') return;
    if (resolveSellerError(e)?.code === 'DEPOSIT_FIRST') {
      ElMessageBox.alert('该伙伴还有保证金可扣：请先「发起扣保证金」并审批执行，保证金不足的部分再出应付平台款。', '请先扣保证金', {
        type: 'warning',
      }).catch(() => {});
      return;
    }
    handleSellerError(e, '出单失败');
  }
}

onMounted(load);
defineExpose({ load });
</script>

<template>
  <div>
    <ElAlert
      type="info"
      :closable="false"
      show-icon
      title="追偿顺序：抵后续结算（自动）→ 扣保证金（双人）→ 出应付平台款（宽限 15 天）→ 逾期打欠费标记、可转违约账单。"
      class="mb-12px"
    />
    <div class="ms-toolbar">
      <ElSelect v-model="q.stage" clearable placeholder="全部阶段" @change="load">
        <ElOption v-for="o in optionsOf(DEBT_STAGE)" :key="o.value" :value="o.value" :label="o.label" />
      </ElSelect>
      <ElInputNumber v-model="q.partner_subject_id" :min="1" :controls="false" placeholder="伙伴主体 id" @change="load" />
      <span class="ms-toolbar__grow" />
      <ElButton :icon="Refresh" :loading="loading" @click="load" />
    </div>
    <ElTable v-loading="loading" :data="rows" size="small" border>
      <template #empty><ElEmpty description="没有欠款" :image-size="60" /></template>
      <ElTableColumn label="欠款号" prop="debt_no" min-width="140" />
      <ElTableColumn label="伙伴" prop="partner_subject_id" width="70" />
      <ElTableColumn label="来源" prop="source" width="90" />
      <ElTableColumn label="金额 / 已收回" width="150" align="right">
        <template #default="{ row }">
          {{ formatCents(row.amount_cents) }}
          <div class="ms-sub">已收回 {{ formatCents(row.recovered_cents) }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="剩余" width="110" align="right">
        <template #default="{ row }"><b class="pp-money">{{ formatCents(row.remaining_cents) }}</b></template>
      </ElTableColumn>
      <ElTableColumn label="阶段" width="130">
        <template #default="{ row }">
          <SellerStatusTag :map="DEBT_STAGE" :value="row.stage" />
          <div class="ms-sub">已抵 {{ row.netting_cycles }} 期</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="保证金" width="120">
        <template #default="{ row }">
          <ElTag v-if="row.deposit_attempted" size="small" type="info">已扣 {{ formatCents(row.deposit_deducted_cents) }}</ElTag>
          <span v-else class="ms-sub">未扣</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="到期 / 逾期" width="120">
        <template #default="{ row }">
          {{ formatDate(row.due_at) }}
          <div v-if="row.overdue_at" class="ms-sub" style="color: var(--el-color-danger)">逾期 {{ formatDate(row.overdue_at) }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="操作" width="200" fixed="right">
        <template #default="{ row }">
          <template v-if="row.stage !== 'CLEARED'">
            <ElButton v-if="!row.deposit_attempted" link type="warning" @click="deduct(row)">扣保证金</ElButton>
            <ElButton v-if="!row.receivable_statement_id" link type="danger" @click="receivable(row)">出应付平台款</ElButton>
          </template>
          <ElButton v-if="row.receivable_statement_id" link type="primary" @click="emit('open-statement', row.receivable_statement_id)">
            查看反向单
          </ElButton>
        </template>
      </ElTableColumn>
    </ElTable>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.ms-toolbar .el-input-number {
  width: 130px;
}
</style>
