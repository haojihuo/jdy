<script setup lang="ts">
import { ref } from 'vue';
import { useRoute } from 'vue-router';
import { ElAlert, ElButton, ElCard, ElEmpty, ElTabPane, ElTable, ElTableColumn, ElTabs, ElTag } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { handleSellerError } from '@/components/market-seller';
import { fetchSettlementReconcile } from '@/service/api/market-settlement';
import StatementsTab from './modules/statements-tab.vue';
import OpsTab from './modules/ops-tab.vue';
import ItemsTab from './modules/items-tab.vue';
import DebtsTab from './modules/debts-tab.vue';
import RefundsTab from './modules/refunds-tab.vue';

/**
 * 平台 · 市场结算（MH billing settlement + MH3 market_refunds）。
 * 钱只在 billing：这里每个改钱的动作（付款、扣保证金、调账 / 改判、确认收到应付平台款、退款）都要「一人发起、另一人审批」，
 * 发起方产生「操作单 / 待审退款」，审批方在「操作单」「退款审批」两个 tab 处理。对账 tab 只读跑一次结算恒等式。
 */
defineOptions({ name: 'PlatformManageBillingSettlements' });

const TABS = ['statements', 'ops', 'items', 'debts', 'refunds', 'reconcile'];
const route = useRoute();
const tab = ref(TABS.includes(String(route.query.tab)) ? String(route.query.tab) : 'statements');

const statementsRef = ref<InstanceType<typeof StatementsTab> | null>(null);
const opsRef = ref<InstanceType<typeof OpsTab> | null>(null);

// 发起类动作产生新操作单后刷新操作单列表（若已加载过）
function onOpCreated() {
  opsRef.value?.load();
}

// 欠款「查看反向单」：切到结算单 tab 再打开详情
async function openStatement(id: number) {
  tab.value = 'statements';
  statementsRef.value?.openDetail(id);
}

// ---------- 对账 ----------
const CHECK_NAMES: Record<string, string> = {
  market_orders_vs_entries: '市场订单 vs 入账',
  market_refunds: '市场退款 vs 入账',
  market_lines: '订单行合计 vs 订单',
  settle_item_amount: '结算明细金额恒等式',
  settle_line_identity: '订单行结算恒等式',
};
const recLoading = ref(false);
const rec = ref<{ ok: boolean; issues: any[] } | null>(null);

async function runReconcile() {
  recLoading.value = true;
  try {
    rec.value = await fetchSettlementReconcile();
  } catch (e) {
    handleSellerError(e, '对账失败');
  } finally {
    recLoading.value = false;
  }
}

function issueDetail(i: Record<string, any>): string {
  const { check: _c, ...rest } = i;
  return Object.entries(rest)
    .map(([k, v]) => `${k}=${Array.isArray(v) ? v.slice(0, 10).join(',') + (v.length > 10 ? '…' : '') : String(v)}`)
    .join('  ');
}

function onTab(name: string | number) {
  if (name === 'reconcile' && !rec.value) runReconcile();
}
if (tab.value === 'reconcile') runReconcile();
</script>

<template>
  <div class="pp-page">
    <ElAlert
      type="info"
      :closable="false"
      show-icon
      class="mb-12px"
      title="双人复核：付款、扣保证金、调账 / 异议改判、确认收到应付平台款、退款都要另一位平台管理员审批；发起人不能审批自己的单。"
    />
    <ElCard shadow="never">
      <ElTabs v-model="tab" @tab-change="onTab">
        <ElTabPane label="结算单" name="statements" lazy>
          <StatementsTab ref="statementsRef" @op-created="onOpCreated" />
        </ElTabPane>
        <ElTabPane label="操作单审批" name="ops" lazy>
          <OpsTab ref="opsRef" @changed="statementsRef?.load()" />
        </ElTabPane>
        <ElTabPane label="结算明细 / 调账" name="items" lazy>
          <ItemsTab @op-created="onOpCreated" />
        </ElTabPane>
        <ElTabPane label="欠款追偿" name="debts" lazy>
          <DebtsTab @op-created="onOpCreated" @open-statement="openStatement" />
        </ElTabPane>
        <ElTabPane label="退款审批" name="refunds" lazy>
          <RefundsTab />
        </ElTabPane>
        <ElTabPane label="对账" name="reconcile" lazy>
          <div class="ms-toolbar">
            <span class="ms-sub">按 M2 §5.7 恒等式核对市场订单、退款、结算明细与 billing 入账；只读，不冻结企业。</span>
            <span class="ms-toolbar__grow" />
            <ElButton type="primary" :icon="Refresh" :loading="recLoading" @click="runReconcile">重新对账</ElButton>
          </div>
          <template v-if="rec">
            <ElAlert v-if="rec.ok" type="success" :closable="false" show-icon title="对账通过：没有发现差异" />
            <ElTable v-else :data="rec.issues" size="small" border>
              <ElTableColumn label="检查项" width="200">
                <template #default="{ row }">
                  <ElTag type="danger" size="small">{{ CHECK_NAMES[row.check] ?? row.check }}</ElTag>
                </template>
              </ElTableColumn>
              <ElTableColumn label="差异明细" min-width="400">
                <template #default="{ row }"><code class="ms-sub">{{ issueDetail(row) }}</code></template>
              </ElTableColumn>
            </ElTable>
          </template>
          <ElEmpty v-else-if="!recLoading" description="尚未对账" :image-size="60" />
        </ElTabPane>
      </ElTabs>
    </ElCard>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;
</style>
