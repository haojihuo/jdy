<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ElAlert, ElButton, ElDatePicker, ElEmpty, ElInput, ElPagination, ElTabPane, ElTable, ElTableColumn, ElTabs } from 'element-plus';
import { type BillingLedgerPage, fetchBillingLedger, fetchBillingUsageTop } from '@/service/api/log-center';
import { fmtAt, fmtCents } from '../log-center/components/log-center-dict';

/**
 * 平台管理 → 日志与审计 → 计费流水（平台后台 X2；A3 §2.1 F 类「不复制，在原表只读查询」）。
 * 直接调 billing 已有的平台只读接口（网关 /api/v1/billing/admin/*，只放平台管理员）：
 *   钱包流水   GET /billing/admin/companies/{id}/ledger（W3 交付，按企业）
 *   月度用量   GET /billing/admin/reports/usage（按月 Top）
 * 本页不改任何数据；调账、结算走「财务与结算」组。
 */
defineOptions({ name: 'PlatformLogBilling' });

const route = useRoute();
const tab = ref<'ledger' | 'usage'>('ledger');

// 钱包流水
const companyId = ref(typeof route.query.company_id === 'string' ? route.query.company_id : '');
const bizType = ref('');
const range = ref<[string, string] | null>(null);
const page = ref(1);
const ledger = ref<BillingLedgerPage | null>(null);
const ledgerLoading = ref(false);
const ledgerError = ref('');

async function loadLedger() {
  const cid = Number(companyId.value);
  if (!Number.isInteger(cid) || cid <= 0) {
    ledger.value = null;
    ledgerError.value = '';
    return;
  }
  ledgerLoading.value = true;
  ledgerError.value = '';
  try {
    ledger.value = await fetchBillingLedger(cid, {
      page: page.value,
      limit: 20,
      biz_type: bizType.value.trim().toUpperCase(),
      from: range.value?.[0],
      to: range.value?.[1],
    });
  } catch (e) {
    ledger.value = null;
    ledgerError.value = (e as Error).message || '加载失败';
  } finally {
    ledgerLoading.value = false;
  }
}

function searchLedger() {
  page.value = 1;
  void loadLedger();
}

// 月度用量
const month = ref('');
const usage = ref<Array<Record<string, any>>>([]);
const usageMonth = ref('');
const usageLoading = ref(false);
const usageError = ref('');

async function loadUsage() {
  usageLoading.value = true;
  usageError.value = '';
  try {
    const r = await fetchBillingUsageTop({ month: month.value || undefined, limit: 100 });
    usage.value = r.items;
    usageMonth.value = r.month;
  } catch (e) {
    usage.value = [];
    usageError.value = (e as Error).message || '加载失败';
  } finally {
    usageLoading.value = false;
  }
}

onMounted(() => {
  void loadLedger();
  void loadUsage();
});
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <div class="mb-3">
      <div class="text-16px font-600">计费流水</div>
      <div class="text-12px text-[var(--el-text-color-secondary)]">直接查询计费服务（财务数据以计费服务为准，日志中心不另存）。金额单位：元。</div>
    </div>
    <ElTabs v-model="tab">
      <ElTabPane label="钱包流水" name="ledger">
        <div class="mb-3 flex flex-wrap items-center gap-2">
          <ElInput v-model="companyId" placeholder="企业ID（必填）" clearable style="width: 150px" class="log-billing-cid" @keyup.enter="searchLedger" />
          <ElInput v-model="bizType" placeholder="业务类型，如 TOPUP" clearable style="width: 170px" @keyup.enter="searchLedger" />
          <ElDatePicker
            v-model="range"
            type="daterange"
            value-format="YYYY-MM-DD"
            start-placeholder="开始日期"
            end-placeholder="结束日期"
            style="width: 260px"
          />
          <ElButton type="primary" @click="searchLedger">查询</ElButton>
        </div>
        <ElEmpty v-if="!ledger && !ledgerError && !ledgerLoading" description="输入企业ID查看该企业的钱包流水" :image-size="80" />
        <ElAlert v-if="ledgerError" type="error" :title="ledgerError" :closable="false" class="mb-3" />
        <template v-if="ledger">
          <div v-if="ledger.wallet" class="mb-2 text-13px">
            当前余额：现金 {{ fmtCents(ledger.wallet.cash_cents) }}，赠送 {{ fmtCents(ledger.wallet.gift_cents) }}，冻结
            {{ fmtCents(ledger.wallet.frozen_cents) }}
          </div>
          <ElTable v-loading="ledgerLoading" :data="ledger.items" size="small" border stripe empty-text="没有流水">
            <ElTableColumn label="时间" width="160">
              <template #default="{ row }">{{ fmtAt(row.created_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="流水号" prop="txn_no" min-width="170" show-overflow-tooltip />
            <ElTableColumn label="业务类型" prop="biz_type" width="140" />
            <ElTableColumn label="业务单号" prop="biz_no" min-width="160" show-overflow-tooltip />
            <ElTableColumn label="金额" width="100" align="right">
              <template #default="{ row }">{{ fmtCents(row.amount_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="现金变动" width="100" align="right">
              <template #default="{ row }">{{ fmtCents(row.cash_delta_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="赠送变动" width="100" align="right">
              <template #default="{ row }">{{ fmtCents(row.gift_delta_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="冻结变动" width="100" align="right">
              <template #default="{ row }">{{ fmtCents(row.frozen_delta_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="操作人" prop="operator_user_id" width="80" />
            <ElTableColumn label="备注" prop="memo" min-width="140" show-overflow-tooltip />
          </ElTable>
          <ElPagination
            v-model:current-page="page"
            class="mt-10px justify-end"
            :page-size="20"
            :total="ledger.total"
            layout="total, prev, pager, next"
            @current-change="loadLedger"
          />
        </template>
      </ElTabPane>
      <ElTabPane label="月度用量 Top" name="usage">
        <div class="mb-3 flex flex-wrap items-center gap-2">
          <ElDatePicker v-model="month" type="month" value-format="YYYY-MM" placeholder="月份（默认本月）" style="width: 160px" />
          <ElButton type="primary" :loading="usageLoading" @click="loadUsage">查询</ElButton>
          <span v-if="usageMonth" class="text-12px text-[var(--el-text-color-secondary)]">{{ usageMonth }}</span>
        </div>
        <ElAlert v-if="usageError" type="error" :title="usageError" :closable="false" class="mb-3" />
        <ElTable v-loading="usageLoading" :data="usage" size="small" border stripe empty-text="本月没有用量">
          <ElTableColumn label="企业" min-width="160">
            <template #default="{ row }">{{ row.company_name || '—' }}（#{{ row.company_id }}）</template>
          </ElTableColumn>
          <ElTableColumn label="计量项" min-width="140">
            <template #default="{ row }">{{ row.meter_name || row.meter }}</template>
          </ElTableColumn>
          <ElTableColumn label="用量" prop="qty" width="100" align="right" />
          <ElTableColumn label="套餐内" prop="plan_qty" width="100" align="right" />
          <ElTableColumn label="资源包" prop="pack_qty" width="100" align="right" />
          <ElTableColumn label="超额" prop="overage_qty" width="100" align="right" />
          <ElTableColumn label="超额费用" width="110" align="right">
            <template #default="{ row }">{{ fmtCents(row.overage_cents) }}</template>
          </ElTableColumn>
        </ElTable>
      </ElTabPane>
    </ElTabs>
  </div>
</template>
