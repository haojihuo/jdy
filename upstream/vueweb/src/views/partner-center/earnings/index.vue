<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRoute } from 'vue-router'; // jdy2-site: Q5 分销中心带 ?revenue_type= 跳来
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDescriptions,
  ElDescriptionsItem,
  ElDialog,
  ElDrawer,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInputNumber,
  ElMessage,
  ElOption,
  ElPagination,
  ElSelect,
  ElSkeleton,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { handlePartnerError } from '@/components/partner';
import type { CommissionItem, CommissionOverview, CommissionStatement } from '@/service/api/partner-commission';
import {
  ITEM_STATUS,
  REVENUE_TYPE_LABELS, // jdy2-site: Q5
  STATEMENT_STATUS,
  bpText,
  fetchCommissionItems,
  fetchCommissionOverview,
  fetchCommissionStatement,
  fetchCommissionStatements,
  fmtTime,
  withdrawCommission,
  yuan,
} from '@/service/api/partner-commission';

/**
 * 合作伙伴中心 · 推广收益（服务商体系 V2 · N2；契约 product/20 V1–V3、V6）。
 *
 * - 概览：本月预估、待结算（冷静期中 + 待出账 + 账单审核中）、已结算（已入「推广收益」钱包）、追偿欠款、钱包余额；
 * - 佣金明细：每笔推荐客户付款计提一条（收入类型、当时等级、比例快照、基数 = 实付现金），退款冲销 / 追偿也在这里；
 * - 月度账单：每月 1 号出上月账单（只含冷静期满的明细），平台两人审核后入钱包；
 * - 提现：推广收益 → 企业现金余额，进平台双人复核（现有提现流程），到账后可在费用中心申请退到银行。
 * 能提现的人：企业超管、伙伴事务管理员、伙伴财务。
 */
defineOptions({ name: 'PartnerCenterEarnings' });

const tab = ref('items');
const loading = ref(true);
const overview = ref<CommissionOverview | null>(null);

async function loadOverview() {
  loading.value = true;
  try {
    overview.value = await fetchCommissionOverview();
  } catch (e) {
    handlePartnerError(e, '推广收益加载失败');
  } finally {
    loading.value = false;
  }
}

const cards = computed(() => {
  const o = overview.value;
  if (!o) return [];
  return [
    { label: `本月预估（${o.month}）`, value: o.month_estimate_cents, hint: '本月推荐客户付款计提的佣金（已扣冲销）' },
    { label: '待结算', value: o.pending_settlement_cents, hint: `含冷静期中 ${yuan(o.cooling_cents)}（冷静期 ${o.cooling_days} 天）` },
    { label: '已结算', value: o.settled_cents, hint: '已入推广收益钱包的累计' },
    { label: '推广收益余额', value: o.wallet?.available_cents ?? 0, hint: o.wallet?.frozen_cents ? `冻结 ${yuan(o.wallet.frozen_cents)}` : '可申请提现' },
  ];
});

// ------------------------------------------------------------------ 明细
const iq = reactive({ status: '', revenue_type: '', page: 1, page_size: 20 });
const qType = String(useRoute().query.revenue_type ?? ''); // jdy2-site: Q5
if (qType in REVENUE_TYPE_LABELS) iq.revenue_type = qType;
const items = ref<CommissionItem[]>([]);
const itotal = ref(0);
const iloading = ref(false);

async function loadItems() {
  iloading.value = true;
  try {
    const d = await fetchCommissionItems({ ...iq });
    items.value = d.items;
    itotal.value = d.total;
  } catch (e) {
    handlePartnerError(e, '明细加载失败');
  } finally {
    iloading.value = false;
  }
}

// ------------------------------------------------------------------ 账单
const sq = reactive({ page: 1, page_size: 20 });
const statements = ref<CommissionStatement[]>([]);
const stotal = ref(0);
const sloading = ref(false);

async function loadStatements() {
  sloading.value = true;
  try {
    const d = await fetchCommissionStatements({ ...sq });
    statements.value = d.items;
    stotal.value = d.total;
  } catch (e) {
    handlePartnerError(e, '账单加载失败');
  } finally {
    sloading.value = false;
  }
}

const detailOpen = ref(false);
const detail = ref<CommissionStatement | null>(null);
async function openStatement(id: number) {
  detailOpen.value = true;
  detail.value = null;
  try {
    detail.value = await fetchCommissionStatement(id);
  } catch (e) {
    handlePartnerError(e, '账单加载失败');
    detailOpen.value = false;
  }
}

// ------------------------------------------------------------------ 提现
const wOpen = ref(false);
const wYuan = ref(0);
const wSubmitting = ref(false);
const wKey = ref('');
const available = computed(() => overview.value?.wallet?.available_cents ?? 0);

function openWithdraw() {
  wYuan.value = available.value / 100;
  wKey.value = `${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
  wOpen.value = true;
}

async function submitWithdraw() {
  const cents = Math.round(wYuan.value * 100);
  if (cents <= 0 || cents > available.value) {
    ElMessage.warning('提现金额要大于 0 且不超过余额');
    return;
  }
  wSubmitting.value = true;
  try {
    const r = await withdrawCommission(cents, wKey.value);
    wOpen.value = false;
    if (r.status === 'REVIEW') ElMessage.success('已提交，平台两位管理员复核后转入企业余额');
    else if (r.status === 'DONE') ElMessage.success('已转入企业余额');
    else ElMessage.info('已受理，稍后处理');
    loadOverview();
  } catch (e) {
    handlePartnerError(e, '提现失败');
  } finally {
    wSubmitting.value = false;
  }
}

function refreshAll() {
  loadOverview();
  loadItems();
  loadStatements();
}

onMounted(refreshAll);
</script>

<template>
  <div class="earnings-page">
    <div class="head">
      <div>
        <h2>推广佣金与提现</h2>
        <p class="sub">推荐来的企业在平台付款后按合作等级计提佣金；冷静期满进月度账单，平台审核后入「推广收益」钱包。</p>
      </div>
      <div class="actions">
        <ElButton :icon="Refresh" @click="refreshAll">刷新</ElButton>
        <ElButton type="primary" :disabled="!overview?.can_withdraw || available <= 0" @click="openWithdraw">申请提现</ElButton>
      </div>
    </div>

    <ElSkeleton v-if="loading && !overview" :rows="3" animated />
    <template v-else-if="overview">
      <ElAlert
        v-if="overview.debt_cents > 0"
        type="warning"
        :closable="false"
        show-icon
        class="mb"
        :title="`有 ${yuan(overview.debt_cents)} 追偿欠款（客户退款后追回的佣金），将从下期账单中先行抵扣`"
      />
      <div class="cards">
        <ElCard v-for="c in cards" :key="c.label" shadow="never" class="card">
          <div class="label">{{ c.label }}</div>
          <div class="value">{{ yuan(c.value) }}</div>
          <div class="hint">{{ c.hint }}</div>
        </ElCard>
      </div>
    </template>

    <ElTabs v-model="tab" class="mt">
      <ElTabPane label="佣金明细" name="items">
        <div class="filters">
          <ElSelect v-model="iq.status" placeholder="全部状态" clearable style="width: 140px" @change="(iq.page = 1), loadItems()">
            <ElOption v-for="(v, k) in ITEM_STATUS" :key="k" :label="v.label" :value="k" />
          </ElSelect>
          <ElSelect v-model="iq.revenue_type" placeholder="全部收入类型" clearable style="width: 160px" @change="(iq.page = 1), loadItems()">
            <ElOption v-for="(v, k) in REVENUE_TYPE_LABELS" :key="k" :label="v" :value="k" />
          </ElSelect>
        </div>
        <ElTable v-loading="iloading" :data="items" border size="small">
          <ElTableColumn label="付款时间" width="140">
            <template #default="{ row }">{{ fmtTime(row.paid_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="类型" width="150">
            <template #default="{ row }">
              <ElTag v-if="row.item_type === 'CLAWBACK'" type="danger" size="small">退款追偿</ElTag>
              <span v-else>{{ row.revenue_type_name }}</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="客户企业" prop="company_id" width="100" />
          <ElTableColumn label="订单" prop="order_no" min-width="180" />
          <ElTableColumn label="等级 / 比例" width="150">
            <template #default="{ row }">{{ row.tier_name }} · {{ bpText(row.rate_bp) }}</template>
          </ElTableColumn>
          <ElTableColumn label="计提基数" width="120" align="right">
            <template #default="{ row }">{{ row.item_type === 'CLAWBACK' ? '—' : yuan(row.base_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="佣金" width="120" align="right">
            <template #default="{ row }">
              <span :class="{ neg: row.amount_cents < 0 }">{{ yuan(row.amount_cents) }}</span>
              <div v-if="row.reversed_cents > 0 && row.item_type === 'ACCRUAL'" class="muted">已冲 {{ yuan(row.reversed_cents) }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="110">
            <template #default="{ row }">
              <ElTag :type="ITEM_STATUS[row.status]?.type" size="small">{{ ITEM_STATUS[row.status]?.label ?? row.status }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="冷静期至" width="110">
            <template #default="{ row }">{{ fmtTime(row.cooling_ends_at).slice(0, 10) }}</template>
          </ElTableColumn>
          <template #empty><ElEmpty description="还没有佣金明细：分享邀请码，推荐来的企业付款后会出现在这里" /></template>
        </ElTable>
        <ElPagination
          v-model:current-page="iq.page"
          class="pager"
          layout="total, prev, pager, next"
          :page-size="iq.page_size"
          :total="itotal"
          @current-change="loadItems"
        />
      </ElTabPane>

      <ElTabPane label="月度账单" name="statements">
        <ElTable v-loading="sloading" :data="statements" border size="small">
          <ElTableColumn label="账期" prop="period" width="100" />
          <ElTableColumn label="账单号" prop="statement_no" min-width="180" />
          <ElTableColumn label="明细数" prop="item_count" width="80" />
          <ElTableColumn label="计提" width="120" align="right">
            <template #default="{ row }">{{ yuan(row.accrual_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="追偿" width="110" align="right">
            <template #default="{ row }">{{ row.clawback_cents ? `-${yuan(row.clawback_cents)}` : '—' }}</template>
          </ElTableColumn>
          <ElTableColumn label="抵欠款" width="110" align="right">
            <template #default="{ row }">{{ row.debt_offset_cents ? `-${yuan(row.debt_offset_cents)}` : '—' }}</template>
          </ElTableColumn>
          <ElTableColumn label="入账金额" width="120" align="right">
            <template #default="{ row }"><b>{{ yuan(row.payable_cents) }}</b></template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="100">
            <template #default="{ row }">
              <ElTag :type="STATEMENT_STATUS[row.status]?.type" size="small">{{ STATEMENT_STATUS[row.status]?.label ?? row.status }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="入账时间" width="140">
            <template #default="{ row }">{{ fmtTime(row.credited_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="" width="80">
            <template #default="{ row }"><ElButton link type="primary" @click="openStatement(row.id)">详情</ElButton></template>
          </ElTableColumn>
          <template #empty><ElEmpty description="还没有账单（每月 1 号出上月账单）" /></template>
        </ElTable>
        <ElPagination
          v-model:current-page="sq.page"
          class="pager"
          layout="total, prev, pager, next"
          :page-size="sq.page_size"
          :total="stotal"
          @current-change="loadStatements"
        />
      </ElTabPane>
    </ElTabs>

    <ElDrawer v-model="detailOpen" title="账单详情" size="760px">
      <ElSkeleton v-if="!detail" :rows="6" animated />
      <template v-else>
        <ElDescriptions :column="2" border size="small">
          <ElDescriptionsItem label="账期">{{ detail.period }}</ElDescriptionsItem>
          <ElDescriptionsItem label="状态">{{ STATEMENT_STATUS[detail.status]?.label ?? detail.status }}</ElDescriptionsItem>
          <ElDescriptionsItem label="计提">{{ yuan(detail.accrual_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="追偿">{{ yuan(detail.clawback_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="抵欠款">{{ yuan(detail.debt_offset_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="入账金额">{{ yuan(detail.payable_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem v-if="detail.new_debt_cents" label="新增欠款">{{ yuan(detail.new_debt_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="入账时间">{{ fmtTime(detail.credited_at) }}</ElDescriptionsItem>
        </ElDescriptions>
        <ElTable :data="detail.items ?? []" border size="small" class="mt">
          <ElTableColumn label="付款时间" width="140">
            <template #default="{ row }">{{ fmtTime(row.paid_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="类型" width="130">
            <template #default="{ row }">{{ row.item_type === 'CLAWBACK' ? '退款追偿' : row.revenue_type_name }}</template>
          </ElTableColumn>
          <ElTableColumn label="订单" prop="order_no" min-width="170" />
          <ElTableColumn label="比例" width="80">
            <template #default="{ row }">{{ bpText(row.rate_bp) }}</template>
          </ElTableColumn>
          <ElTableColumn label="佣金" width="110" align="right">
            <template #default="{ row }">{{ yuan(row.amount_cents) }}</template>
          </ElTableColumn>
        </ElTable>
      </template>
    </ElDrawer>

    <ElDialog v-model="wOpen" title="推广收益提现" width="440px">
      <ElForm label-width="96px">
        <ElFormItem label="可提现">{{ yuan(available) }}</ElFormItem>
        <ElFormItem label="提现金额（元）">
          <ElInputNumber v-model="wYuan" :min="0.01" :max="available / 100" :precision="2" :step="100" style="width: 220px" />
        </ElFormItem>
      </ElForm>
      <ElAlert
        type="info"
        :closable="false"
        title="提现先转入本企业的现金余额，需平台两位管理员复核；到账后可在「费用中心」申请退回银行账户。"
      />
      <template #footer>
        <ElButton @click="wOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="wSubmitting" @click="submitWithdraw">提交</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped>
.earnings-page {
  padding: 16px;
}
.head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 12px;
}
.head h2 {
  margin: 0;
  font-size: 18px;
}
.sub {
  margin: 4px 0 12px;
  color: var(--el-text-color-secondary);
  font-size: 13px;
}
.cards {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
  gap: 12px;
}
.card .label {
  color: var(--el-text-color-secondary);
  font-size: 13px;
}
.card .value {
  font-size: 22px;
  font-weight: 600;
  margin: 6px 0;
}
.card .hint,
.muted {
  color: var(--el-text-color-placeholder);
  font-size: 12px;
}
.filters {
  display: flex;
  gap: 8px;
  margin-bottom: 8px;
}
.pager {
  margin-top: 12px;
  justify-content: flex-end;
}
.mt {
  margin-top: 16px;
}
.mb {
  margin-bottom: 12px;
}
.neg {
  color: var(--el-color-danger);
}
</style>
