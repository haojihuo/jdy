<script setup lang="ts">
import { computed, onMounted } from 'vue';
import { ElDescriptions, ElDescriptionsItem, ElProgress, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { fetchBillingDetail, fetchBillingList, fetchTab } from '@/service/api/customer-center';
import { DASH, SUB_STATUS, formatCents, formatDate, formatNum, formatTime, labelOf } from '../customer-center-utils';
import SectionBlock from './section-block.vue';
import TabState from './tab-state.vue';
import { useResult, useTabEnvelope } from './use-tab-data';

/**
 * 套餐与账单（含 A2 的「用量」）：C0 §4.5 billing 区块（meters / usage_trend / packs）+ 网关已有 billing admin 接口
 * （订阅与钱包 companies/{id}、订单 /orders、流水 /ledger）。只认 billing 一套。只读：指派版本 / 赠送 / 调账不在这里做。
 */
defineOptions({ name: 'CustomerCenterTabBilling' });

const props = defineProps<{ companyId: number }>();

const t = useTabEnvelope(() => fetchTab(props.companyId, 'billing'));
const detail = useResult(() => fetchBillingDetail(props.companyId));
const orders = useResult(() => fetchBillingList<Api.CustomerCenter.BillingOrder>(props.companyId, 'orders'));
const ledger = useResult(() => fetchBillingList<Api.CustomerCenter.BillingLedgerRow>(props.companyId, 'ledger'));

const inv = computed(() => t.section<Api.CustomerCenter.BillingInventory>('billing'));

const meterRows = computed(() =>
  (inv.value?.meters ?? []).map((m) => {
    const limit = m.limit === null || m.limit === undefined ? null : Number(m.limit);
    const used = m.used === null || m.used === undefined ? null : Number(m.used);
    const percent = limit && limit > 0 && used !== null ? Math.min(100, Math.round((used / limit) * 100)) : 0;
    return { ...m, percent, limitText: limit === null || limit < 0 ? '不限' : formatNum(limit) };
  }),
);

const trendKeys = [
  { key: 'ai_points', label: 'AI 点' },
  { key: 'max_records', label: '记录数' },
  { key: 'storage_mb', label: '存储(MB)' },
] as const;

function progressStatus(p: number): '' | 'warning' | 'exception' {
  if (p >= 100) return 'exception';
  if (p >= 80) return 'warning';
  return '';
}

function reload() {
  void t.load();
  void detail.load();
  void orders.load();
  void ledger.load();
}

onMounted(reload);
defineExpose({ reload });
</script>

<template>
  <TabState :loading="t.loading.value" :loaded="t.loaded.value" :reason="t.reason.value" :failed="t.failed.value" @retry="reload">
    <div class="cc-grid-2">
      <SectionBlock title="当前订阅" :result="detail.loaded.value ? { available: !!detail.data.value, data: detail.data.value, reason: detail.reason.value } : null">
        <ElDescriptions v-if="detail.data.value" :column="2" border size="small">
          <ElDescriptionsItem label="版本">{{ detail.data.value.subscription?.edition_name || detail.data.value.subscription?.edition_code || DASH }}</ElDescriptionsItem>
          <ElDescriptionsItem label="状态">
            <ElTag size="small" :type="labelOf(SUB_STATUS, detail.data.value.subscription?.status).type">
              {{ labelOf(SUB_STATUS, detail.data.value.subscription?.status).text }}
            </ElTag>
          </ElDescriptionsItem>
          <ElDescriptionsItem label="开始">{{ formatDate(detail.data.value.subscription?.started_at) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="到期">{{ detail.data.value.subscription?.expires_at ? formatDate(detail.data.value.subscription.expires_at) : '永不过期' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="宽限至">{{ formatDate(detail.data.value.subscription?.grace_until) }}</ElDescriptionsItem>
        </ElDescriptions>
      </SectionBlock>
      <SectionBlock title="钱包" :result="detail.loaded.value ? { available: !!detail.data.value?.wallet, data: detail.data.value?.wallet ?? null, reason: detail.reason.value } : null">
        <div class="cc-cards">
          <div class="cc-card"><div class="cc-stat-label">现金</div><div class="cc-stat-value cc-money">{{ formatCents(detail.data.value?.wallet?.cash_cents) }}</div></div>
          <div class="cc-card"><div class="cc-stat-label">赠送金</div><div class="cc-stat-value cc-money">{{ formatCents(detail.data.value?.wallet?.gift_cents) }}</div></div>
          <div class="cc-card"><div class="cc-stat-label">冻结</div><div class="cc-stat-value cc-money">{{ formatCents(detail.data.value?.wallet?.frozen_cents) }}</div></div>
          <div class="cc-card"><div class="cc-stat-label">待结超额</div><div class="cc-stat-value cc-money">{{ formatCents(inv?.summary?.overage_pending_cents) }}</div></div>
        </div>
      </SectionBlock>
    </div>

    <SectionBlock title="本月用量（已用 / 上限）" :env="t.data.value" section-key="billing">
      <ElTable :data="meterRows" border size="small" empty-text="暂无计量数据">
        <ElTableColumn label="计量项" min-width="140" prop="name" />
        <ElTableColumn label="已用 / 上限" width="200" align="right">
          <template #default="{ row }">{{ formatNum(row.used) }} / {{ row.limitText }}</template>
        </ElTableColumn>
        <ElTableColumn label="超额" width="90" align="right"><template #default="{ row }">{{ formatNum(row.overage) }}</template></ElTableColumn>
        <ElTableColumn label="占比" min-width="160">
          <template #default="{ row }">
            <ElProgress v-if="row.limit && row.limit > 0" :percentage="row.percent" :status="progressStatus(row.percent)" />
            <span v-else class="cc-muted">{{ DASH }}</span>
          </template>
        </ElTableColumn>
      </ElTable>
      <div class="cc-grid-2">
        <div>
          <div class="cc-section-title">近 6 个月趋势</div>
          <ElTable :data="inv?.usage_trend ?? []" border size="small" empty-text="暂无">
            <ElTableColumn label="月份" prop="month" width="90" />
            <ElTableColumn v-for="k in trendKeys" :key="k.key" :label="k.label" align="right">
              <template #default="{ row }">{{ formatNum(row[k.key]) }}</template>
            </ElTableColumn>
          </ElTable>
        </div>
        <div>
          <div class="cc-section-title">资源包</div>
          <ElTable :data="inv?.packs ?? []" border size="small" empty-text="暂无">
            <ElTableColumn label="名称" prop="name" min-width="120" />
            <ElTableColumn label="剩余" width="110" align="right"><template #default="{ row }">{{ formatNum(row.remaining) }}</template></ElTableColumn>
            <ElTableColumn label="到期" width="110"><template #default="{ row }">{{ formatDate(row.expires_at) }}</template></ElTableColumn>
          </ElTable>
        </div>
      </div>
    </SectionBlock>

    <SectionBlock title="订单（最近）" section-key="billing_admin" :result="orders.loaded.value ? { available: !!orders.data.value, data: orders.data.value, reason: orders.reason.value } : null">
      <ElTable :data="orders.data.value?.items ?? []" border size="small" empty-text="暂无订单">
        <ElTableColumn label="订单号" min-width="150"><template #default="{ row }">{{ row.order_no || row.id || DASH }}</template></ElTableColumn>
        <ElTableColumn label="类型" width="110"><template #default="{ row }">{{ row.kind || row.type || DASH }}</template></ElTableColumn>
        <ElTableColumn label="金额" width="120" align="right"><template #default="{ row }">{{ formatCents(row.amount_cents) }}</template></ElTableColumn>
        <ElTableColumn label="状态" width="100"><template #default="{ row }">{{ row.status || DASH }}</template></ElTableColumn>
        <ElTableColumn label="下单" width="170"><template #default="{ row }">{{ formatTime(row.created_at) }}</template></ElTableColumn>
        <ElTableColumn label="支付" width="170"><template #default="{ row }">{{ formatTime(row.paid_at) }}</template></ElTableColumn>
      </ElTable>
    </SectionBlock>

    <SectionBlock title="钱包流水（最近）" section-key="billing_admin" :result="ledger.loaded.value ? { available: !!ledger.data.value, data: ledger.data.value, reason: ledger.reason.value } : null">
      <ElTable :data="ledger.data.value?.items ?? []" border size="small" empty-text="暂无流水">
        <ElTableColumn label="时间" width="170"><template #default="{ row }">{{ formatTime(row.created_at || row.at) }}</template></ElTableColumn>
        <ElTableColumn label="类型" width="120"><template #default="{ row }">{{ row.kind || row.type || DASH }}</template></ElTableColumn>
        <ElTableColumn label="金额" width="120" align="right"><template #default="{ row }">{{ formatCents(row.amount_cents) }}</template></ElTableColumn>
        <ElTableColumn label="余额" width="120" align="right"><template #default="{ row }">{{ formatCents(row.balance_cents) }}</template></ElTableColumn>
        <ElTableColumn label="备注" min-width="120"><template #default="{ row }">{{ row.memo || row.remark || DASH }}</template></ElTableColumn>
      </ElTable>
    </SectionBlock>
  </TabState>
</template>
