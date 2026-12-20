<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDialog,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElOption,
  ElPagination,
  ElRadio,
  ElRadioGroup,
  ElSelect,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { Plus, Refresh, Search } from '@element-plus/icons-vue';
import { formatCents, formatDate } from '@/components/billing/billing-format';
import {
  MoneyInput,
  SETTLE_ITEM_STATUS,
  SETTLE_ITEM_TYPES,
  SellerStatusTag,
  handleSellerError,
  labelOf,
  optionsOf,
  toastDualPending,
} from '@/components/market-seller';
import { fetchAdminSettlementItems, requestAdjustment, resolveItemDispute } from '@/service/api/market-settlement';

/**
 * 结算明细与调账（MH SettlementService）。
 * - 每条明细可追溯到订单行与里程碑；伙伴异议的行（DISPUTED）在这里裁定：
 *   KEEP 维持原值（单人即生效）；VOID 作废 / ADJUST 改金额 → 发起双人操作单（billing settlement_ops）。
 * - 调账：对某个伙伴主体加 / 减一笔（负数为扣），双人。
 */
defineOptions({ name: 'SettlementItemsTab' });

const emit = defineEmits<{ 'op-created': [] }>();

const loading = ref(false);
const rows = ref<Api.MarketSettlement.Item[]>([]);
const total = ref(0);
const q = reactive({ status: '', partner_subject_id: undefined as number | undefined, order_no: '', page: 1 });

async function load() {
  loading.value = true;
  try {
    const res = await fetchAdminSettlementItems({
      status: q.status || undefined,
      partner_subject_id: q.partner_subject_id || undefined,
      order_no: q.order_no.trim() || undefined,
      page: q.page,
      page_size: 20,
    });
    rows.value = res.items;
    total.value = res.total;
  } catch (e) {
    handleSellerError(e, '加载结算明细失败');
  } finally {
    loading.value = false;
  }
}

// ---------- 异议裁定 ----------
const resolveOpen = ref(false);
const target = ref<Api.MarketSettlement.Item | null>(null);
const res = reactive({ outcome: 'KEEP' as 'KEEP' | 'VOID' | 'ADJUST', amount_cents: null as number | null, reason: '' });
const saving = ref(false);

function openResolve(it: Api.MarketSettlement.Item) {
  target.value = it;
  res.outcome = 'KEEP';
  res.amount_cents = it.amount_cents;
  res.reason = '';
  resolveOpen.value = true;
}

async function submitResolve() {
  if (!target.value || !res.reason.trim()) {
    ElMessage.warning('请写裁定理由');
    return;
  }
  saving.value = true;
  try {
    await resolveItemDispute(target.value.id, {
      outcome: res.outcome,
      amount_cents: res.outcome === 'ADJUST' ? Number(res.amount_cents ?? 0) : undefined,
      reason: res.reason.trim(),
    });
    if (res.outcome === 'KEEP') ElMessage.success('已维持原值');
    else {
      toastDualPending('异议改判');
      emit('op-created');
    }
    resolveOpen.value = false;
    load();
  } catch (e) {
    handleSellerError(e, '裁定失败');
  } finally {
    saving.value = false;
  }
}

// ---------- 调账 ----------
const adjOpen = ref(false);
const adj = reactive({ partner_subject_id: undefined as number | undefined, amount_cents: null as number | null, reason: '' });

async function submitAdj() {
  if (!adj.partner_subject_id || !adj.amount_cents || !adj.reason.trim()) {
    ElMessage.warning('请填写伙伴主体、金额（不能为 0）和原因');
    return;
  }
  saving.value = true;
  try {
    await requestAdjustment({ partner_subject_id: adj.partner_subject_id, amount_cents: adj.amount_cents, reason: adj.reason.trim() });
    toastDualPending('调账');
    adjOpen.value = false;
    emit('op-created');
  } catch (e) {
    handleSellerError(e, '发起调账失败');
  } finally {
    saving.value = false;
  }
}

onMounted(load);
defineExpose({ load });
</script>

<template>
  <div>
    <div class="ms-toolbar">
      <ElSelect v-model="q.status" clearable placeholder="全部状态">
        <ElOption v-for="o in optionsOf(SETTLE_ITEM_STATUS)" :key="o.value" :value="o.value" :label="o.label" />
      </ElSelect>
      <ElInputNumber v-model="q.partner_subject_id" :min="1" :controls="false" placeholder="伙伴主体 id" />
      <ElInput v-model="q.order_no" placeholder="订单号" clearable @keyup.enter="(q.page = 1), load()" />
      <ElButton type="primary" :icon="Search" @click="(q.page = 1), load()">查询</ElButton>
      <ElButton @click="(q.status = 'DISPUTED'), (q.page = 1), load()">只看异议</ElButton>
      <span class="ms-toolbar__grow" />
      <ElButton :icon="Plus" @click="adjOpen = true">调账</ElButton>
      <ElButton :icon="Refresh" :loading="loading" @click="load" />
    </div>
    <ElTable v-loading="loading" :data="rows" size="small" border>
      <template #empty><ElEmpty description="没有明细" :image-size="60" /></template>
      <ElTableColumn label="明细号" prop="item_no" min-width="140" />
      <ElTableColumn label="伙伴" prop="partner_subject_id" width="70" />
      <ElTableColumn label="类型" width="100">
        <template #default="{ row }">
          {{ labelOf(SETTLE_ITEM_TYPES, row.item_type) }}
          <ElTag v-if="row.retention_flag" size="small" type="info">留存</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="订单 / 行" min-width="160">
        <template #default="{ row }">
          {{ row.market_order_no ?? row.order_no ?? '—' }} / {{ row.line_no ?? '—' }}
          <div v-if="row.milestone_no || row.bundle_id" class="ms-sub">
            {{ row.milestone_no ? `里程碑 ${row.milestone_no}` : '' }} {{ row.bundle_id ? `组合 ${row.bundle_id}` : '' }}
          </div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="基数 / 佣金" width="140" align="right">
        <template #default="{ row }">
          {{ formatCents(row.basis_cents) }}
          <div class="ms-sub">−{{ formatCents(row.commission_cents) }}（{{ (row.commission_bp / 100).toFixed(2) }}%）</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="到手" width="110" align="right">
        <template #default="{ row }"><span class="pp-money">{{ formatCents(row.amount_cents) }}</span></template>
      </ElTableColumn>
      <ElTableColumn label="可结算日" width="100">
        <template #default="{ row }">{{ formatDate(row.settle_due_at) }}</template>
      </ElTableColumn>
      <ElTableColumn label="状态" width="100">
        <template #default="{ row }"><SellerStatusTag :map="SETTLE_ITEM_STATUS" :value="row.status" /></template>
      </ElTableColumn>
      <ElTableColumn label="异议原因" prop="dispute_reason" min-width="130" show-overflow-tooltip />
      <ElTableColumn label="操作" width="80" fixed="right">
        <template #default="{ row }">
          <ElButton v-if="row.status === 'DISPUTED'" link type="primary" @click="openResolve(row)">裁定</ElButton>
        </template>
      </ElTableColumn>
    </ElTable>
    <div class="ms-pager">
      <ElPagination v-model:current-page="q.page" :total="total" :page-size="20" layout="total, prev, pager, next" @current-change="load" />
    </div>

    <ElDialog v-model="resolveOpen" title="异议裁定" width="520px">
      <p v-if="target" class="ms-sub">
        {{ target.item_no }} · 到手 {{ formatCents(target.amount_cents) }} · 伙伴异议：{{ target.dispute_reason || '—' }}
      </p>
      <ElForm label-width="80px">
        <ElFormItem label="裁定">
          <ElRadioGroup v-model="res.outcome">
            <ElRadio value="KEEP">维持原值</ElRadio>
            <ElRadio value="ADJUST">改金额（双人）</ElRadio>
            <ElRadio value="VOID">作废（双人）</ElRadio>
          </ElRadioGroup>
        </ElFormItem>
        <ElFormItem v-if="res.outcome === 'ADJUST'" label="新金额"><MoneyInput v-model="res.amount_cents" :min="-99999999" /></ElFormItem>
        <ElFormItem label="理由" required><ElInput v-model="res.reason" type="textarea" :rows="3" maxlength="255" /></ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="resolveOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="submitResolve">提交</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="adjOpen" title="调账（双人）" width="480px">
      <ElAlert type="info" :closable="false" show-icon title="正数 = 补给伙伴，负数 = 从伙伴扣回；进入下一期结算单。发起后需另一位平台管理员在「操作单」审批。" />
      <ElForm label-width="96px" class="mt-12px">
        <ElFormItem label="伙伴主体" required><ElInputNumber v-model="adj.partner_subject_id" :min="1" :controls="false" /></ElFormItem>
        <ElFormItem label="金额" required><MoneyInput v-model="adj.amount_cents" :min="-99999999" /></ElFormItem>
        <ElFormItem label="原因" required><ElInput v-model="adj.reason" type="textarea" :rows="3" maxlength="255" /></ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="adjOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="submitAdj">发起调账</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.ms-toolbar .el-input-number {
  width: 130px;
}
</style>
