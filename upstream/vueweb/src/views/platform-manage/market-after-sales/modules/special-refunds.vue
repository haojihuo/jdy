<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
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
  ElMessage,
  ElOption,
  ElPagination,
  ElRadio,
  ElRadioGroup,
  ElSelect,
  ElTable,
  ElTableColumn,
} from 'element-plus';
import { Plus, Refresh } from '@element-plus/icons-vue';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import { MoneyInput, SellerStatusTag, handleSellerError, toastDualPending } from '@/components/market-seller';
import type { StatusMeta } from '@/components/market-seller';
import { fetchAdminOrder } from '@/service/api/market-admin';
import { createSpecialRefund, fetchSpecialRefund, fetchSpecialRefundSummary, fetchSpecialRefunds } from '@/service/api/market-refund';
import type { SpecialMode, SpecialRefund, SpecialRefundSummary } from '@/service/api/market-refund';

/**
 * 平台特批退款（契约 69 §5）：按规则不能退、但确实该退的。一人发起、另一人在「待我处理」批准；批准后不用财务再审。
 * 收回授权的先卸载干净再退钱；只退钱的不动授权（多扣、重复扣）。
 */
defineOptions({ name: 'MarketSpecialRefunds' });

const emit = defineEmits<{ requested: [] }>();

const STATUS: Record<string, StatusMeta> = {
  PENDING_REVIEW: { label: '待另一人批准', type: 'warning', desc: '在「待我处理」里批准或驳回' },
  PAYING: { label: '办理中', type: 'primary', desc: '正在卸载应用、退钱' },
  DONE: { label: '已退款', type: 'success', desc: '' },
  FAILED: { label: '没退成', type: 'danger', desc: '授权已恢复；还要退的重新发起' },
  REJECTED: { label: '已驳回', type: 'info', desc: '' },
};
const MODES: Record<SpecialMode, string> = { REVOKE: '退钱并收回应用', MONEY_ONLY: '只退钱，应用留给客户' };
/** 原因码和要附的凭证，和服务端 SpecialRefunds::REASONS 一致 */
const REASONS: { value: string; label: string; proof: string; mode: SpecialMode }[] = [
  { value: 'NOT_DELIVERED', label: '没交付、没安装', proof: '系统记录，比如安装任务号', mode: 'REVOKE' },
  { value: 'DUPLICATE_CHARGE', label: '重复扣款、多扣', proof: '两笔付款记录的单号', mode: 'MONEY_ONLY' },
  { value: 'UNFIXABLE', label: '修不好', proof: '报修单号', mode: 'REVOKE' },
  { value: 'MALWARE', label: '恶意代码', proof: '检测记录编号', mode: 'REVOKE' },
  { value: 'FORCED_OFFLINE', label: '平台下架后不能用', proof: '下架记录', mode: 'REVOKE' },
  { value: 'RENEWAL_NO_NOTICE', label: '没提醒就续费', proof: '通知记录', mode: 'REVOKE' },
  { value: 'LEGAL', label: '法院、监管要求', proof: '文书编号', mode: 'REVOKE' },
  { value: 'CHARGEBACK', label: '支付渠道拒付', proof: '渠道通知编号', mode: 'REVOKE' },
  { value: 'OTHER', label: '其他', proof: '有凭证的写上', mode: 'REVOKE' },
];

const loading = ref(false);
const rows = ref<SpecialRefund[]>([]);
const total = ref(0);
const q = reactive({ status: '', reason_code: '', order_no: '', page: 1 });

async function load() {
  loading.value = true;
  try {
    const d = await fetchSpecialRefunds({
      status: q.status || undefined,
      reason_code: q.reason_code || undefined,
      order_no: q.order_no.trim() || undefined,
      page: q.page,
      per_page: 20,
    });
    rows.value = d.items;
    total.value = d.total;
  } catch (e) {
    handleSellerError(e, '特批退款加载失败');
  } finally {
    loading.value = false;
  }
}

function search() {
  q.page = 1;
  load();
}

// ---------- 月度汇总 ----------
const now = new Date();
const month = ref(`${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`);
const summary = ref<SpecialRefundSummary | null>(null);

async function loadSummary() {
  summary.value = null;
  if (!month.value) return;
  const m = month.value;
  try {
    const d = await fetchSpecialRefundSummary(m);
    if (m === month.value) summary.value = d;
  } catch (e) {
    handleSellerError(e, '月度汇总加载失败');
  }
}

const summaryText = computed(() => {
  const s = summary.value;
  if (!s) return '';
  if (!s.count) return '这个月没有退成的特批';
  return `共 ${s.count} 笔，${formatCents(s.amount_cents)}：${s.by_reason.map((x) => `${x.name} ${x.count} 笔 ${formatCents(x.amount_cents)}`).join('；')}`;
});

// ---------- 详情 ----------
const detail = ref<SpecialRefund | null>(null);
const detailOpen = ref(false);

async function open(id: number) {
  detail.value = null;
  detailOpen.value = true;
  try {
    detail.value = await fetchSpecialRefund(id);
  } catch (e) {
    detailOpen.value = false;
    handleSellerError(e, '特批详情加载失败');
  }
}

// ---------- 发起 ----------
interface Line {
  line_no: number;
  title: string;
  max: number;
  amount_cents: number | null;
}
const dlg = ref(false);
const saving = ref(false);
const f = reactive({
  order_no: '',
  loaded: '',
  company_id: 0,
  lines: [] as Line[],
  mode: 'REVOKE' as SpecialMode,
  reason_code: '',
  reason: '',
  evidence_note: '',
  internal_note: '',
  responsible: 'PLATFORM' as 'PARTNER' | 'PLATFORM',
});
const reason = computed(() => REASONS.find((r) => r.value === f.reason_code));
const sum = computed(() => f.lines.reduce((n, l) => n + (l.amount_cents ?? 0), 0));

function openCreate(orderNo = '', mode: SpecialMode = 'REVOKE') {
  Object.assign(f, {
    order_no: orderNo,
    loaded: '',
    company_id: 0,
    lines: [],
    mode,
    reason_code: '',
    reason: '',
    evidence_note: '',
    internal_note: '',
    responsible: 'PLATFORM',
  });
  dlg.value = true;
  if (orderNo) loadOrder();
}

async function loadOrder() {
  const no = f.order_no.trim();
  f.lines = [];
  f.loaded = '';
  if (!no) return;
  try {
    const o = (await fetchAdminOrder(no)) as unknown as Record<string, any>;
    if (f.order_no.trim() !== no) return;
    f.loaded = no;
    f.company_id = Number(o.company_id ?? 0);
    f.lines = ((o.lines ?? []) as Record<string, any>[]).map((l) => ({
      line_no: Number(l.line_no),
      title: String(l.title ?? ''),
      max: Math.max(0, Number(l.pay_cents ?? 0) - Number(l.refunded_cents ?? 0)),
      amount_cents: null,
    }));
  } catch (e) {
    handleSellerError(e, '找不到这张订单');
  }
}

function onReason() {
  if (reason.value) f.mode = reason.value.mode;
}

async function submit() {
  const lines = f.lines.filter((l) => (l.amount_cents ?? 0) > 0).map((l) => ({ line_no: l.line_no, amount_cents: Number(l.amount_cents) }));
  let miss = '';
  if (!f.loaded || f.loaded !== f.order_no.trim()) miss = '先载入订单';
  else if (!lines.length) miss = '至少给一行填退款金额';
  else if (!f.reason_code) miss = '请选原因';
  else if (!f.reason.trim()) miss = '请写说明';
  else if (f.reason_code === 'OTHER' && f.reason.trim().length < 20) miss = '选「其他」时，说明不能少于 20 个字';
  else if (f.reason_code !== 'OTHER' && !f.evidence_note.trim()) miss = `请写凭证：${reason.value?.proof ?? ''}`;
  if (miss) {
    ElMessage.warning(miss);
    return;
  }
  saving.value = true;
  try {
    await createSpecialRefund({
      order_no: f.loaded,
      lines,
      mode: f.mode,
      reason_code: f.reason_code,
      reason: f.reason.trim(),
      evidence_note: f.evidence_note.trim() || undefined,
      internal_note: f.internal_note.trim() || undefined,
      responsible: f.responsible,
    });
    toastDualPending('特批退款');
    dlg.value = false;
    search();
    emit('requested');
  } catch (e) {
    handleSellerError(e, '发起失败');
  } finally {
    saving.value = false;
  }
}

onMounted(() => {
  load();
  loadSummary();
});
defineExpose({ load, openCreate });
</script>

<template>
  <div>
    <ElAlert
      type="info"
      :closable="false"
      show-icon
      class="mb-12px"
      title="按规则不能退、但确实该退的，在这里发起。必须由另一位平台人员在「待我处理」里批准，批准后直接办理，钱退到企业余额。"
    />
    <div class="ms-toolbar">
      <ElSelect v-model="q.status" clearable placeholder="全部状态" @change="search">
        <ElOption v-for="(m, k) in STATUS" :key="k" :value="k" :label="m.label" />
      </ElSelect>
      <ElSelect v-model="q.reason_code" clearable placeholder="全部原因" @change="search">
        <ElOption v-for="r in REASONS" :key="r.value" :value="r.value" :label="r.label" />
      </ElSelect>
      <ElInput v-model="q.order_no" clearable placeholder="市场单号" @keyup.enter="search" @clear="search" />
      <span class="ms-toolbar__grow" />
      <ElButton type="primary" :icon="Plus" @click="openCreate()">发起特批退款</ElButton>
      <ElButton :icon="Refresh" :loading="loading" @click="load" />
    </div>
    <div class="sr-sum">
      <ElDatePicker v-model="month" type="month" value-format="YYYY-MM" :clearable="false" size="small" class="sr-sum__month" @change="loadSummary" />
      <span class="ms-sub">{{ summaryText }}</span>
    </div>
    <ElTable v-loading="loading" :data="rows" size="small" border>
      <template #empty><ElEmpty description="没有特批退款" :image-size="60" /></template>
      <ElTableColumn label="特批单号" min-width="150">
        <template #default="{ row }"><ElButton link type="primary" @click="open(row.id)">{{ row.special_no }}</ElButton></template>
      </ElTableColumn>
      <ElTableColumn label="订单" prop="order_no" min-width="160" />
      <ElTableColumn label="企业" prop="company_id" width="80" />
      <ElTableColumn label="金额" width="110" align="right">
        <template #default="{ row }">{{ formatCents(row.amount_cents) }}</template>
      </ElTableColumn>
      <ElTableColumn label="方式" width="170">
        <template #default="{ row }">{{ MODES[row.mode as SpecialMode] ?? row.mode }}</template>
      </ElTableColumn>
      <ElTableColumn label="原因" min-width="150">
        <template #default="{ row }">{{ row.reason_name }}</template>
      </ElTableColumn>
      <ElTableColumn label="状态" width="120">
        <template #default="{ row }"><SellerStatusTag :map="STATUS" :value="row.status" /></template>
      </ElTableColumn>
      <ElTableColumn label="发起" width="150">
        <template #default="{ row }">
          {{ row.requested_by }}
          <div class="ms-sub">{{ formatDateTime(row.created_at) }}</div>
        </template>
      </ElTableColumn>
    </ElTable>
    <div class="ms-pager">
      <ElPagination v-model:current-page="q.page" :total="total" :page-size="20" layout="total, prev, pager, next" @current-change="load" />
    </div>

    <ElDrawer v-model="detailOpen" :title="`特批 ${detail?.special_no ?? ''}`" size="620px">
      <ElDescriptions v-if="detail" :column="1" size="small" border>
        <ElDescriptionsItem label="状态"><SellerStatusTag :map="STATUS" :value="detail.status" /></ElDescriptionsItem>
        <ElDescriptionsItem label="订单">{{ detail.order_no }}（企业 {{ detail.company_id }}）</ElDescriptionsItem>
        <ElDescriptionsItem label="退款">
          {{ detail.lines.map((l) => `第 ${l.line_no} 项 ${formatCents(l.amount_cents)}`).join('，') }}，合计 {{ formatCents(detail.amount_cents) }}
        </ElDescriptionsItem>
        <ElDescriptionsItem label="方式">{{ MODES[detail.mode] ?? detail.mode }}</ElDescriptionsItem>
        <ElDescriptionsItem label="原因">{{ detail.reason_name }}：{{ detail.reason }}</ElDescriptionsItem>
        <ElDescriptionsItem label="凭证">
          {{ detail.evidence?.note || '—' }}
          <div v-for="(x, i) in detail.evidence?.files ?? []" :key="i">
            <a :href="x.url" target="_blank" rel="noopener noreferrer">{{ x.name || `附件 ${i + 1}` }}</a>
          </div>
        </ElDescriptionsItem>
        <ElDescriptionsItem label="内部备注">{{ detail.internal_note || '—' }}</ElDescriptionsItem>
        <ElDescriptionsItem label="谁承担">{{ detail.responsible === 'PARTNER' ? '服务商' : '平台' }}</ElDescriptionsItem>
        <ElDescriptionsItem label="发起 / 批准">{{ detail.requested_by }} / {{ detail.approved_by ?? '—' }}</ElDescriptionsItem>
        <ElDescriptionsItem label="时间">
          {{ formatDateTime(detail.created_at) }} 发起{{ detail.finished_at ? `，${formatDateTime(detail.finished_at)} 结束` : '' }}
        </ElDescriptionsItem>
        <ElDescriptionsItem v-if="detail.refund?.stuck" label="卡在哪">
          {{ detail.refund.stuck.at }}
          <ol class="sr-can">
            <li v-for="(c, i) in detail.refund.stuck.can.filter((x) => x.do !== 'REJECT' && x.do !== 'MONEY_ONLY')" :key="i">{{ c.text }}</li>
          </ol>
        </ElDescriptionsItem>
      </ElDescriptions>
    </ElDrawer>

    <ElDialog v-model="dlg" title="发起特批退款" width="680px" :close-on-click-modal="false">
      <ElForm label-width="90px">
        <ElFormItem label="市场单号" required>
          <ElInput v-model="f.order_no" placeholder="MO…" class="sr-no" @change="loadOrder" />
          <ElButton class="ml-8px" @click="loadOrder">载入订单</ElButton>
          <span v-if="f.loaded" class="ms-sub ml-8px">企业 {{ f.company_id }}</span>
        </ElFormItem>
        <ElFormItem v-if="f.lines.length" label="退多少" required>
          <ElTable :data="f.lines" size="small" border>
            <ElTableColumn label="项" prop="line_no" width="50" />
            <ElTableColumn label="商品" prop="title" min-width="150" />
            <ElTableColumn label="最多" width="110" align="right">
              <template #default="{ row }">{{ formatCents(row.max) }}</template>
            </ElTableColumn>
            <ElTableColumn label="退款金额" width="210">
              <template #default="{ row }"><MoneyInput v-model="row.amount_cents" :max="row.max" :disabled="!row.max" size="small" /></template>
            </ElTableColumn>
          </ElTable>
          <div class="ms-sub">合计 {{ formatCents(sum) }}</div>
        </ElFormItem>
        <ElFormItem label="原因" required>
          <ElSelect v-model="f.reason_code" placeholder="选一个" class="sr-no" @change="onReason">
            <ElOption v-for="r in REASONS" :key="r.value" :value="r.value" :label="r.label" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="方式" required>
          <ElRadioGroup v-model="f.mode">
            <ElRadio v-for="(name, k) in MODES" :key="k" :value="k">{{ name }}</ElRadio>
          </ElRadioGroup>
          <div class="ms-sub w-full">
            {{ f.mode === 'REVOKE' ? '批准后先停用授权、卸载应用，卸干净才退钱。客户应用里有数据的，先请客户导出。' : '授权和应用都不动，只把钱退到企业余额。' }}
          </div>
        </ElFormItem>
        <ElFormItem label="说明" required>
          <ElInput v-model="f.reason" type="textarea" :rows="3" maxlength="500" show-word-limit placeholder="为什么要退，给批准的人看" />
          <div class="ms-sub w-full">不要写客户姓名和手机号</div>
        </ElFormItem>
        <ElFormItem label="凭证" :required="f.reason_code !== 'OTHER'">
          <ElInput v-model="f.evidence_note" type="textarea" :rows="2" maxlength="1000" :placeholder="reason?.proof ?? '先选原因'" />
          <div class="ms-sub w-full">不要写客户姓名和手机号</div>
        </ElFormItem>
        <ElFormItem label="谁承担">
          <ElRadioGroup v-model="f.responsible">
            <ElRadio value="PLATFORM">平台</ElRadio>
            <ElRadio value="PARTNER">服务商（从货款里扣回）</ElRadio>
          </ElRadioGroup>
        </ElFormItem>
        <ElFormItem label="内部备注">
          <ElInput v-model="f.internal_note" type="textarea" :rows="2" maxlength="2000" placeholder="选填，客户看不到" />
          <div class="ms-sub w-full">不要写客户姓名和手机号</div>
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="dlg = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="submit">提交，等另一人批准</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;

.sr-sum {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-bottom: 10px;

  &__month {
    width: 130px;
    flex: none;
  }
}

.sr-no {
  width: 260px;
}

.sr-can {
  margin: 4px 0 0;
  padding-left: 18px;
}
</style>
