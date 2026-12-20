<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDatePicker,
  ElDescriptions,
  ElDescriptionsItem,
  ElDialog,
  ElDrawer,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElSelect,
  ElTable,
  ElTableColumn,
} from 'element-plus';
import { Delete, Plus, Refresh } from '@element-plus/icons-vue';
import { formatCents, formatDate, formatDateTime } from '@/components/billing/billing-format';
import {
  MoneyInput,
  QUOTE_STATUS,
  SellerFeatureOff,
  SellerStatusTag,
  featureName,
  handleSellerError,
  isFeatureOff,
  optionsOf,
} from '@/components/market-seller';
import {
  declinePartnerQuote,
  fetchPartnerQuote,
  fetchPartnerQuotes,
  offerPartnerQuote,
  withdrawPartnerQuote,
} from '@/service/api/market-partner';

/**
 * 合作伙伴中心 · 询价与报价（契约 §8 partner-center_market-quotes；MS2 Quote：需求单 → 报价 → 专属 SKU；开关 quote，三期）。
 * 买家对我的商品发起需求单 → 报价（整单总价、说明、有效期，可拆里程碑）→ 买家接受后生成只对该买家可见的专属 SKU，一份报价只能下一单。
 * 没被接受之前可以改价、撤回、婉拒。买家企业和联系方式在接受报价之后才显示（服务端控制，不下发）。
 */
defineOptions({ name: 'PartnerCenterMarketQuotes' });

const status = ref('');
const page = ref(1);
const perPage = 20;
const loading = ref(false);
const rows = ref<Api.MarketPartner.Quote[]>([]);
const total = ref(0);
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });

async function load() {
  loading.value = true;
  try {
    const d = await fetchPartnerQuotes({ page: page.value, per_page: perPage, status: status.value || undefined });
    rows.value = d.items;
    total.value = d.total;
    off.value = { off: false };
  } catch (e) {
    off.value = isFeatureOff(e);
    if (!off.value.off) handleSellerError(e, '询价单加载失败');
  } finally {
    loading.value = false;
  }
}

// —— 详情 ——
const drawer = ref(false);
const current = ref<Api.MarketPartner.Quote | null>(null);
const detailLoading = ref(false);

async function open(row: Api.MarketPartner.Quote) {
  drawer.value = true;
  current.value = row;
  detailLoading.value = true;
  try {
    current.value = await fetchPartnerQuote(row.no ?? row.id);
  } catch (e) {
    handleSellerError(e, '询价详情加载失败');
  } finally {
    detailLoading.value = false;
  }
}

const canOffer = computed(() => ['OPEN', 'REQUESTED', 'OFFERED'].includes(current.value?.status ?? ''));

// —— 报价 ——
const offerDialog = ref(false);
interface MsRow {
  name: string;
  pct: number;
}
const form = ref({
  offer_cents: null as number | null,
  offer_note: '',
  valid_until: '' as string,
  milestones: [] as MsRow[],
});
const saving = ref(false);
const msSum = computed(() => form.value.milestones.reduce((s, m) => s + (m.pct || 0), 0));

function openOffer() {
  if (!current.value) return;
  const d = new Date(Date.now() + 14 * 86_400_000);
  form.value = {
    offer_cents: current.value.offer_cents ?? current.value.budget_cents ?? null,
    offer_note: current.value.offer_note ?? '',
    valid_until: current.value.valid_until ? formatDate(current.value.valid_until) : d.toISOString().slice(0, 10),
    milestones: [],
  };
  offerDialog.value = true;
}

function addMs() {
  form.value.milestones.push({ name: `第 ${form.value.milestones.length + 1} 阶段`, pct: 0 });
}

async function submitOffer() {
  if (!current.value) return;
  const f = form.value;
  if (!f.offer_cents || f.offer_cents <= 0) {
    ElMessage.warning('请填写报价金额');
    return;
  }
  if (!f.valid_until) {
    ElMessage.warning('请选择报价有效期');
    return;
  }
  if (f.milestones.length && msSum.value !== 100) {
    ElMessage.warning('里程碑比例合计必须是 100%');
    return;
  }
  saving.value = true;
  try {
    current.value = await offerPartnerQuote(current.value.no ?? current.value.id, {
      offer_cents: f.offer_cents,
      offer_note: f.offer_note.trim(),
      valid_until: f.valid_until,
      milestones: f.milestones.length ? f.milestones.map((m, i) => ({ no: i + 1, name: m.name, pct: m.pct })) : undefined,
    });
    ElMessage.success('报价已发送，买家接受后将生成专属规格');
    offerDialog.value = false;
    load();
  } catch (e) {
    handleSellerError(e, '报价失败');
  } finally {
    saving.value = false;
  }
}

async function withdraw() {
  const c = current.value;
  if (!c?.live_quote_no) return;
  const ok = await ElMessageBox.confirm('撤回后买家不能再接受这份报价；之后可以重新报价。', '撤回报价', { type: 'warning' })
    .then(() => true)
    .catch(() => false);
  if (!ok) return;
  try {
    current.value = await withdrawPartnerQuote(c.no ?? c.id, String(c.live_quote_no));
    ElMessage.success('已撤回');
    load();
  } catch (e) {
    handleSellerError(e, '撤回失败');
    open(c);
  }
}

async function decline() {
  if (!current.value) return;
  let reason = '';
  try {
    const r = await ElMessageBox.prompt('请告诉买家婉拒的原因（如：超出服务范围、档期已满）', '婉拒询价', {
      inputValidator: (v) => (v && v.trim().length >= 2) || '请填写原因',
    });
    reason = r.value.trim();
  } catch {
    return;
  }
  try {
    current.value = await declinePartnerQuote(current.value.no ?? current.value.id, { reason });
    ElMessage.success('已婉拒');
    load();
  } catch (e) {
    handleSellerError(e, '操作失败');
  }
}

const disabledDate = (d: Date) => d.getTime() < Date.now() - 86_400_000;

onMounted(load);
</script>

<template>
  <div class="pp-page">
    <div class="pp-head">
      <div>
        <h2>询价与报价</h2>
        <p>买家的定制需求在这里报价；买家接受后系统生成只对他可见的专属规格，下单、履约、结算与普通商品一致。</p>
      </div>
      <div class="pp-head__actions"><ElButton :icon="Refresh" @click="load">刷新</ElButton></div>
    </div>

    <div class="pp-card">
      <SellerFeatureOff v-if="off.off" :feature="featureName(off.feature || 'quote')" :not-ready="off.notReady" @retry="load" />
      <template v-else>
        <div class="ms-toolbar">
          <ElSelect v-model="status" placeholder="全部状态" clearable @change="(page = 1), load()">
            <ElOption v-for="o in optionsOf(QUOTE_STATUS)" :key="o.value" :value="o.value" :label="o.label" />
          </ElSelect>
        </div>
        <ElTable v-loading="loading" :data="rows" size="small">
          <ElTableColumn label="需求" min-width="220">
            <template #default="{ row }">
              <ElButton link type="primary" @click="open(row)">{{ row.title || `需求单 ${row.quote_no || row.id}` }}</ElButton>
              <div class="ms-sub q-ellipsis">{{ row.requirement }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="买家" min-width="130">
            <template #default="{ row }">{{ row.buyer_label || '—' }}</template>
          </ElTableColumn>
          <ElTableColumn label="预算" width="110" align="right">
            <template #default="{ row }">{{ row.budget_cents ? formatCents(row.budget_cents) : '面议' }}</template>
          </ElTableColumn>
          <ElTableColumn label="我的报价" width="120" align="right">
            <template #default="{ row }">{{ row.offer_cents ? formatCents(row.offer_cents) : '—' }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="110">
            <template #default="{ row }"><SellerStatusTag :map="QUOTE_STATUS" :value="row.status" /></template>
          </ElTableColumn>
          <ElTableColumn label="提交时间" width="140">
            <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
          </ElTableColumn>
          <template #empty><ElEmpty description="暂时没有询价" :image-size="64" /></template>
        </ElTable>
        <div class="ms-pager">
          <ElPagination v-model:current-page="page" :page-size="perPage" :total="total" layout="total, prev, pager, next" @current-change="load" />
        </div>
      </template>
    </div>

    <ElDrawer v-model="drawer" title="询价详情" size="560px">
      <div v-if="current" v-loading="detailLoading" class="q-drawer">
        <ElDescriptions :column="1" border size="small">
          <ElDescriptionsItem label="需求单">{{ current.quote_no || current.id }}</ElDescriptionsItem>
          <ElDescriptionsItem label="状态"><SellerStatusTag :map="QUOTE_STATUS" :value="current.status" /></ElDescriptionsItem>
          <ElDescriptionsItem label="买家">{{ current.buyer_label || '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem v-if="current.contact" label="联系方式">{{ current.contact }}</ElDescriptionsItem>
          <ElDescriptionsItem label="商品">{{ current.title || '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem v-if="current.order_no" label="订单">{{ current.order_no }}</ElDescriptionsItem>
          <ElDescriptionsItem v-if="current.close_reason" label="原因">{{ current.close_reason }}</ElDescriptionsItem>
          <ElDescriptionsItem label="需求说明"><div class="q-pre">{{ current.requirement || '—' }}</div></ElDescriptionsItem>
          <ElDescriptionsItem label="预算">{{ current.budget_cents ? formatCents(current.budget_cents) : '面议' }}</ElDescriptionsItem>
          <ElDescriptionsItem v-if="current.offer_cents" label="我的报价">
            {{ formatCents(current.offer_cents) }}，有效至 {{ formatDate(current.valid_until) }}
            <div v-if="current.offer_note" class="ms-sub q-pre">{{ current.offer_note }}</div>
          </ElDescriptionsItem>
        </ElDescriptions>
        <div v-if="canOffer" class="pp-actions">
          <ElButton type="primary" @click="openOffer">{{ current.offer_cents ? '修改报价' : '报价' }}</ElButton>
          <ElButton v-if="current.live_quote_no" @click="withdraw">撤回报价</ElButton>
          <ElButton @click="decline">婉拒</ElButton>
        </div>
      </div>
    </ElDrawer>

    <ElDialog v-model="offerDialog" title="报价" width="580px">
      <ElAlert type="info" :closable="false" show-icon title="填的是整单总价（不按数量再乘）。买家接受后生成专属规格，只有该买家能买，而且只能下一单；被接受之前可以改价或撤回。" />
      <ElForm label-width="96px" class="q-gap">
        <ElFormItem label="报价金额" required><MoneyInput v-model="form.offer_cents" /></ElFormItem>
        <ElFormItem label="有效期至" required>
          <ElDatePicker v-model="form.valid_until" type="date" value-format="YYYY-MM-DD" :disabled-date="disabledDate" />
        </ElFormItem>
        <ElFormItem label="说明">
          <ElInput v-model="form.offer_note" type="textarea" :rows="4" maxlength="2000" show-word-limit placeholder="交付范围、周期、不包含的内容" />
        </ElFormItem>
        <ElFormItem label="里程碑">
          <div class="q-ms">
            <div v-for="(m, i) in form.milestones" :key="i" class="q-ms__row">
              <ElInput v-model="m.name" placeholder="阶段名称" />
              <ElInputNumber v-model="m.pct" :min="0" :max="100" controls-position="right" />
              <span>%</span>
              <ElButton :icon="Delete" link type="danger" @click="form.milestones.splice(i, 1)" />
            </div>
            <ElButton :icon="Plus" size="small" @click="addMs">添加里程碑</ElButton>
            <span v-if="form.milestones.length" class="ms-sub" :class="{ 'q-bad': msSum !== 100 }">合计 {{ msSum }}%</span>
          </div>
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="offerDialog = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="submitOffer">发送报价</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.q-ellipsis {
  max-width: 360px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.q-pre {
  white-space: pre-wrap;
}

.q-drawer {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.q-gap {
  margin-top: 12px;
}

.q-ms {
  display: flex;
  flex-direction: column;
  gap: 6px;
  width: 100%;

  &__row {
    display: flex;
    align-items: center;
    gap: 6px;
  }
}

.q-bad {
  color: var(--el-color-danger);
}
</style>
