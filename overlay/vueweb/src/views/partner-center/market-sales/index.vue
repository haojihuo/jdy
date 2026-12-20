<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { ElAlert, ElButton, ElSkeleton, ElTabPane, ElTabs } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { formatCents } from '@/components/billing/billing-format';
import { isFeatureOff, sellerErrorText } from '@/components/market-seller';
import { fetchPartnerMarketOverview } from '@/service/api/market-partner';
import { fetchSettlementSummary } from '@/service/api/market-settlement';
import SalesOrders from './modules/sales-orders.vue';
import ServiceOrders from './modules/service-orders.vue';
import AfterSales from './modules/after-sales.vue';
import SettlementItems from './modules/settlement-items.vue';
import Statements from './modules/statements.vue';
import Payments from './modules/payments.vue';
import Debts from './modules/debts.vue';

/**
 * 合作伙伴中心 · 订单与结算（契约 §8 partner-center_market-sales；M2 §5、§7.1；MH 伙伴端 /billing/partner/*）。
 *
 * 用词照 M2 §5.1：只出现「待结算货款」「结算单」「付款记录」「应付平台款」，不出现「收入余额」「可提现」——
 * 经销制下平台是卖方，伙伴拿的是「货款结算」，不是钱包余额，避免伙伴误解。
 * 销售订单对伙伴脱敏（05 §6.4）：只给买家行业 / 规模 / 地区。
 * 结算类操作只给负责人、伙伴管理员、伙伴财务（M2 §1.3）；billing 还会再校验企业财务权限，403 时给文案。
 */
defineOptions({ name: 'PartnerCenterMarketSales' });

const route = useRoute();
const TABS = ['orders', 'services', 'after-sales', 'items', 'statements', 'payments', 'debts'];
const tab = ref('orders');
/** 通知链接 ?tab=after-sales&no=…：直接到对应页签 */
watch(
  () => (route.path === '/partner-center/market-sales' ? String(route.query.tab ?? '') : ''),
  (t) => {
    if (TABS.includes(t)) tab.value = t;
  },
  { immediate: true },
);
const loading = ref(true);
const summary = ref<Api.MarketSettlement.Summary | null>(null);
const summaryError = ref('');
const teamRoles = ref<string[] | null>(null);

/** 结算类可操作：后端没给团队角色时放行，由 billing 判权（不在前端误拦） */
const canSettle = computed(() => {
  if (!teamRoles.value) return true;
  return teamRoles.value.some((r) => ['OWNER', 'SUPER_ADMIN', 'PARTNER_ADMIN', 'FINANCE'].includes(String(r).toUpperCase()));
});
/** 售后、服务履约：负责人 / 管理员 / 作品运营 / 工程师（里程碑） */
const canOperate = computed(() => {
  if (!teamRoles.value) return true;
  return teamRoles.value.some((r) =>
    ['OWNER', 'SUPER_ADMIN', 'PARTNER_ADMIN', 'PRODUCT_OPS', 'ENGINEER'].includes(String(r).toUpperCase()),
  );
});

async function loadSummary() {
  loading.value = true;
  summaryError.value = '';
  try {
    const [s, ov] = await Promise.allSettled([fetchSettlementSummary(), fetchPartnerMarketOverview()]);
    if (s.status === 'fulfilled') summary.value = s.value;
    else summaryError.value = isFeatureOff(s.reason).off ? '' : sellerErrorText(s.reason, '待结算货款汇总加载失败');
    if (ov.status === 'fulfilled' && Array.isArray(ov.value.team_roles)) teamRoles.value = ov.value.team_roles;
  } finally {
    loading.value = false;
  }
}

const cards = computed(() => {
  const s = summary.value;
  if (!s) return [];
  return [
    { label: '待结算货款合计', value: s.unsettled_cents, hint: s.dist_deduct_waiting_cents ? '售后期内 + 待出单 + 已出单未付 − 分销佣金代扣' : '售后期内 + 待出单 + 已出单未付', tone: '' },
    { label: '售后期内', value: s.pending_cents, hint: '履约完成，售后期满后可结算', tone: '' },
    { label: '待出单', value: s.due_cents, hint: '下一期结算单汇总', tone: '' },
    { label: '已出单未付', value: s.in_statement_unpaid_cents, hint: '确认 → 开票 → 验票 → 付款', tone: '' },
    { label: '售后冻结 / 异议', value: s.on_hold_cents + s.disputed_cents, hint: '售后或异议结束后解冻', tone: s.on_hold_cents + s.disputed_cents ? 'is-warn' : '' },
    ...(s.dist_deduct_waiting_cents ? [{ label: '分销佣金代扣（待扣除）', value: s.dist_deduct_waiting_cents, hint: '分销人佣金，冷静期满随结算单扣除；已计入合计', tone: '' }] : []),
    { label: '质保金留存', value: s.retention_cents, hint: '售后期 / 订阅期末释放', tone: '' },
    { label: '应付平台款', value: s.debt_cents, hint: s.has_overdue_debt ? `其中逾期 ${formatCents(s.overdue_debt_cents)}` : '退款冲回形成的欠款', tone: s.has_overdue_debt ? 'is-bad' : s.debt_cents ? 'is-warn' : '' },
  ];
});

onMounted(loadSummary);
</script>

<template>
  <div class="pp-page ms-sales">
    <div class="pp-head">
      <div>
        <h2>订单与结算</h2>
        <p>销售订单、服务履约、售后、待结算货款与结算单。平台为卖方并向买家开票；货款按结算单确认、开采购发票后由平台付款。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" @click="loadSummary">刷新</ElButton>
      </div>
    </div>

    <div class="pp-card">
      <ElSkeleton v-if="loading" :rows="2" animated />
      <ElAlert v-else-if="summaryError" type="warning" :closable="false" show-icon :title="summaryError" />
      <div v-else-if="summary" class="ms-stats">
        <div v-for="c in cards" :key="c.label" class="ms-stat" :class="c.tone">
          <div class="ms-stat__label">{{ c.label }}</div>
          <div class="ms-stat__value">{{ formatCents(c.value) }}</div>
          <div class="ms-stat__hint">{{ c.hint }}</div>
        </div>
      </div>
      <ElAlert
        v-if="summary?.has_overdue_debt"
        class="ms-sales__overdue"
        type="error"
        :closable="false"
        show-icon
        :title="`应付平台款已逾期 ${formatCents(summary.overdue_debt_cents)}：逾期会暂停新上架、组合暂停并下架名录，请尽快在「应付平台款」里处理`"
      />
      <ElAlert
        v-if="!canSettle"
        class="ms-sales__overdue"
        type="info"
        :closable="false"
        show-icon
        title="你可以查看结算信息；确认结算单、上传发票、转预存款需要负责人、伙伴管理员或伙伴财务操作"
      />
    </div>

    <div class="pp-card">
      <ElTabs v-model="tab">
        <ElTabPane label="销售订单" name="orders" lazy><SalesOrders /></ElTabPane>
        <ElTabPane label="服务履约" name="services" lazy><ServiceOrders :can-operate="canOperate" /></ElTabPane>
        <ElTabPane label="售后处理" name="after-sales" lazy><AfterSales :can-operate="canOperate" /></ElTabPane>
        <ElTabPane label="结算明细" name="items" lazy><SettlementItems /></ElTabPane>
        <ElTabPane label="结算单" name="statements" lazy><Statements :can-settle="canSettle" @changed="loadSummary" /></ElTabPane>
        <ElTabPane label="付款记录" name="payments" lazy><Payments /></ElTabPane>
        <ElTabPane label="应付平台款" name="debts" lazy><Debts /></ElTabPane>
      </ElTabs>
    </div>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.ms-sales__overdue {
  margin-top: 12px;
}
</style>
