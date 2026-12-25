<script setup lang="ts">
import { computed, nextTick, onMounted, reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import {
  ElAlert,
  ElButton,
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
  ElRadio,
  ElRadioGroup,
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
  ElTimeline,
  ElTimelineItem,
} from 'element-plus';
import { Plus, Refresh, Search } from '@element-plus/icons-vue';
import { formatCents, formatDateTime, remainingDays } from '@/components/billing/billing-format';
import { MoneyInput, SellerStatusTag, handleSellerError, labelOf, toastDualPending } from '@/components/market-seller';
import type { StatusMeta } from '@/components/market-seller';
import {
  actAdminAfterSale,
  createCompensation,
  fetchAdminAfterSale,
  fetchAdminAfterSales,
  fetchAdminOrder,
  fetchCompensations,
} from '@/service/api/market-admin';
import RefundSwitches from './modules/refund-switches.vue';
import SpecialRefunds from './modules/special-refunds.vue';
import { TradeRefundEntry, refreshTodoSummary } from '@/components/market-govern';

/**
 * 平台管理 · 市场售后与仲裁、先行赔付（契约 §8 platform-manage_market-after-sales；后端 MA AfterSale，状态机 M1 §5.6）。
 *
 * - 售后状态照 MA AfterSales::TRANSITIONS：PARTNER_HANDLING → REPAIRING / PARTNER_REJECTED / REFUND_REVIEW；
 *   伙伴拒绝后买家可升级到 PLATFORM_ARBITRATION，平台在这里裁定（BUYER 胜 → 按行退款进 REFUND_REVIEW；PARTNER 胜 → 关闭）。
 * - 自营商品（self_run）没有伙伴，平台运营直接做「同意退款 / 修复 / 拒绝」；伙伴商品平台只能在仲裁阶段介入（后端会拦）。
 * - 总控已定：售后单人退款、安装失败 48h 自动退款仍要平台财务在「伙伴结算 → 退款审批」（billing market-refunds）审一次，
 *   所以 REFUND_REVIEW 标成「待平台审核退款」，并给出跳转。
 * - 特批退款、退款开关（契约 69）：都是一人发起、另一位平台人员在「待我处理」批准；?sub=special&order=单号&mode=MONEY_ONLY 直接打开发起框。
 * - 先行赔付（K5）：限软件质量与服务未交付，单笔上限 = 订单实付；按行填金额；由另一位平台人员在「待我处理」批准后才调 billing 退款。
 */
defineOptions({ name: 'PlatformManageMarketAfterSales' });

const route = useRoute();
const tab = ref(String(route.query.sub ?? 'list'));

const AS_STATUS: Record<string, StatusMeta> = {
  PARTNER_HANDLING: { label: '待服务商处理', type: 'warning', desc: '服务商在期限内处理，超时转平台处理' },
  REPAIRING: { label: '修复中', type: 'primary', desc: '' },
  PARTNER_REJECTED: { label: '服务商拒绝', type: 'danger', desc: '买家可申请平台介入' },
  PLATFORM_ARBITRATION: { label: '待平台仲裁', type: 'danger', desc: '' },
  REFUND_REVIEW: { label: '待平台审核退款', type: 'warning', desc: '要在「伙伴结算 → 退款审批」审核一次才真正退款' },
  REFUND_FAILED: { label: '退款失败', type: 'danger', desc: '可重试' },
  DONE: { label: '已完成', type: 'success', desc: '' },
  CLOSED: { label: '已关闭', type: 'info', desc: '' },
  CANCELLED: { label: '已撤销', type: 'info', desc: '' },
};
const AS_KINDS: Record<string, string> = {
  INSTALL_FAILED: '安装失败',
  UNAVAILABLE: '商品装不了',
  REPAIR: '报修',
  UNUSED_REFUND: '未安装退款',
  BUNDLE_PARTIAL: '组合部分退（K3）',
  MANAGED_NO_REASON: '平台持续更新的无理由退',
  QUALITY: '质量问题',
  SUB_CANCEL: '订阅退订',
};
/** kind 是给旧页面看的写法，真正的类型在 kind_code */
const kindOf = (r: Record<string, any> | null) => String(r?.kind_code ?? r?.kind ?? '');
const COMP_STATUS: Record<string, StatusMeta> = {
  PENDING_REVIEW: { label: '待审批', type: 'warning', desc: '' },
  APPROVED: { label: '已批准', type: 'primary', desc: '' },
  REFUNDING: { label: '退款中', type: 'primary', desc: '' },
  DONE: { label: '已赔付', type: 'success', desc: '' },
  REJECTED: { label: '已驳回', type: 'info', desc: '' },
  FAILED: { label: '失败', type: 'danger', desc: '' },
};

// ---------- 售后列表 ----------
const loading = ref(false);
const rows = ref<Record<string, any>[]>([]);
const total = ref(0);
const q = reactive({ status: '', kind: '', order_no: '', company_id: undefined as number | undefined, page: 1 });

async function load() {
  loading.value = true;
  try {
    const res = await fetchAdminAfterSales({
      status: q.status || undefined,
      kind: q.kind || undefined,
      order_no: q.order_no.trim() || undefined,
      company_id: q.company_id || undefined,
      page: q.page,
      per_page: 20,
    });
    rows.value = res.items as Record<string, any>[];
    total.value = res.total;
  } catch (e) {
    handleSellerError(e, '加载售后单失败');
  } finally {
    loading.value = false;
  }
}

/** 超时：伙伴 / 买家处理期限已过还没动 */
function overdue(r: Record<string, any>): string {
  const now = Date.now();
  const p = r.partner_deadline_at ? Date.parse(String(r.partner_deadline_at).replace(' ', 'T')) : NaN;
  const b = r.buyer_deadline_at ? Date.parse(String(r.buyer_deadline_at).replace(' ', 'T')) : NaN;
  if (r.status === 'PARTNER_HANDLING' && Number.isFinite(p) && p < now) return '服务商已超时';
  if (Number.isFinite(b) && b < now && ['REPAIRING'].includes(r.status)) return '买家确认已超时';
  return '';
}

// ---------- 详情 ----------
const detail = ref<Record<string, any> | null>(null);
const order = ref<Record<string, any> | null>(null);
const detailOpen = ref(false);
const detailLoading = ref(false);

async function openDetail(id: number) {
  detailOpen.value = true;
  detailLoading.value = true;
  detail.value = null;
  order.value = null;
  try {
    detail.value = await fetchAdminAfterSale(id);
    order.value = await fetchAdminOrder(String(detail.value.order_no)).catch(() => null);
  } catch (e) {
    handleSellerError(e, '加载售后详情失败');
  } finally {
    detailLoading.value = false;
  }
}

const orderLines = computed<Record<string, any>[]>(() => {
  const nos: number[] = Array.isArray(detail.value?.line_nos) ? detail.value!.line_nos.map(Number) : [];
  const lines = (order.value?.lines ?? []) as Record<string, any>[];
  return nos.length ? lines.filter((l) => nos.includes(Number(l.line_no))) : lines;
});

/** 报修单没有退款这一步：买家胜 = 要服务商继续修 */
const isRepair = computed(() => kindOf(detail.value) === 'REPAIR');

// ---------- 仲裁 ----------
const arbOpen = ref(false);
const arbSaving = ref(false);
const arb = reactive({ winner: 'BUYER' as 'BUYER' | 'PARTNER', responsible: 'PARTNER', note: '', lines: [] as { line_no: number; title: string; max: number; amount_cents: number | null }[] });

function openArb() {
  const requested = (Array.isArray(detail.value?.refund_lines) ? detail.value!.refund_lines : []) as Record<string, any>[];
  arb.winner = 'BUYER';
  arb.responsible = String(detail.value?.responsible ?? 'PARTNER');
  arb.note = '';
  arb.lines = (isRepair.value ? [] : orderLines.value).map((l) => {
    const req = requested.find((x) => Number(x.line_no) === Number(l.line_no));
    const max = Number(l.pay_cents ?? 0) - Number(l.refunded_cents ?? 0);
    return { line_no: Number(l.line_no), title: String(l.title ?? ''), max, amount_cents: req ? Number(req.amount_cents) : max };
  });
  arbOpen.value = true;
}

async function submitArb() {
  if (!detail.value || !arb.note.trim()) {
    ElMessage.warning('请写裁定说明');
    return;
  }
  arbSaving.value = true;
  try {
    const body: Record<string, any> = { winner: arb.winner, note: arb.note.trim() };
    if (arb.winner === 'BUYER' && !isRepair.value) {
      body.responsible = arb.responsible;
      body.lines = arb.lines.filter((l) => (l.amount_cents ?? 0) > 0).map((l) => ({ line_no: l.line_no, amount_cents: l.amount_cents }));
    }
    await actAdminAfterSale(Number(detail.value.id), 'arbitrate', body);
    const won = isRepair.value ? '已要求服务商继续修' : '已裁定买家胜，退款进入平台审核';
    ElMessage.success(arb.winner === 'BUYER' ? won : '已裁定服务商胜，售后关闭');
    arbOpen.value = false;
    openDetail(Number(detail.value.id));
    load();
  } catch (e) {
    handleSellerError(e, '仲裁失败');
  } finally {
    arbSaving.value = false;
  }
}

const SELF_ACTS: Record<string, string> = { agree: '同意退款', repair: '承诺修复', reject: '拒绝' };

async function simpleAct(act: 'retry' | 'agree' | 'repair' | 'reject') {
  if (!detail.value) return;
  try {
    let note: string | undefined;
    let evidence: string[] | undefined;
    if (act !== 'retry') {
      const { value } = await ElMessageBox.prompt(`${SELF_ACTS[act]}（自营商品由平台代服务商处理）`, '处理售后', {
        inputValidator: (v) => (act === 'reject' && !(v && v.trim()) ? '拒绝必须写原因' : true),
        inputPlaceholder: '说明（会给买家看）',
      });
      note = value?.trim() || undefined;
    }
    if (act === 'reject') {
      // 服务端要求拒绝时附凭证
      const r = await ElMessageBox.prompt('写上凭证：截图链接、检测记录或单号，买家能看到', '拒绝的凭证', {
        inputValidator: (v) => (v && v.trim() ? true : '拒绝必须附凭证'),
      });
      evidence = [r.value.trim()];
    }
    await actAdminAfterSale(Number(detail.value.id), act, note ? { note, evidence } : undefined);
    ElMessage.success('已处理');
    openDetail(Number(detail.value.id));
    load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '处理失败');
  }
}

// ---------- 先行赔付 ----------
const compLoading = ref(false);
const comps = ref<Record<string, any>[]>([]);
const compTotal = ref(0);
const compQ = reactive({ status: '', page: 1 });

async function loadComps() {
  compLoading.value = true;
  try {
    const res = await fetchCompensations({ status: compQ.status || undefined, page: compQ.page, per_page: 20 });
    comps.value = res.items as Record<string, any>[];
    compTotal.value = res.total;
  } catch (e) {
    handleSellerError(e, '加载先行赔付失败');
  } finally {
    compLoading.value = false;
  }
}

const compOpen = ref(false);
const compSaving = ref(false);
const comp = reactive({
  order_no: '',
  after_sale_id: undefined as number | undefined,
  reason: '',
  order: null as Record<string, any> | null,
  lines: [] as { line_no: number; title: string; max: number; amount_cents: number | null }[],
});
const compSum = computed(() => comp.lines.reduce((s, l) => s + (l.amount_cents ?? 0), 0));
const compCap = computed(() => Number(comp.order?.paid_cents ?? 0) - Number(comp.order?.refunded_cents ?? 0));

function openComp(fromAs?: Record<string, any>) {
  comp.order_no = String(fromAs?.order_no ?? '');
  comp.after_sale_id = fromAs?.id ? Number(fromAs.id) : undefined;
  comp.reason = '';
  comp.order = null;
  comp.lines = [];
  compOpen.value = true;
  if (comp.order_no) loadCompOrder();
}

async function loadCompOrder() {
  if (!comp.order_no.trim()) return;
  try {
    comp.order = await fetchAdminOrder(comp.order_no.trim());
    comp.lines = ((comp.order?.lines ?? []) as Record<string, any>[]).map((l) => ({
      line_no: Number(l.line_no),
      title: String(l.title ?? ''),
      max: Number(l.pay_cents ?? 0) - Number(l.refunded_cents ?? 0),
      amount_cents: null,
    }));
  } catch (e) {
    handleSellerError(e, '找不到订单');
  }
}

async function submitComp() {
  const lines = comp.lines.filter((l) => (l.amount_cents ?? 0) > 0).map((l) => ({ line_no: l.line_no, amount_cents: Number(l.amount_cents) }));
  if (!lines.length || !comp.reason.trim()) {
    ElMessage.warning('请至少给一行填赔付金额，并写原因');
    return;
  }
  // K5：单笔上限 = 订单实付（扣掉已退），前端先拦一次，后端仍会校验
  if (comp.order && compSum.value > compCap.value) {
    ElMessage.warning(`赔付合计 ${formatCents(compSum.value)} 超过订单可赔上限 ${formatCents(compCap.value)}`);
    return;
  }
  compSaving.value = true;
  try {
    await createCompensation({ order_no: comp.order_no.trim(), after_sale_id: comp.after_sale_id, lines, reason: comp.reason.trim() });
    toastDualPending('先行赔付');
    compOpen.value = false;
    refreshTodoSummary();
    loadComps();
  } catch (e) {
    handleSellerError(e, '发起先行赔付失败');
  } finally {
    compSaving.value = false;
  }
}

// ---------- 特批、开关 ----------
const specialRef = ref<InstanceType<typeof SpecialRefunds> | null>(null);

onMounted(() => {
  if (tab.value === 'special' && route.query.order) {
    nextTick(() => specialRef.value?.openCreate(String(route.query.order), route.query.mode === 'MONEY_ONLY' ? 'MONEY_ONLY' : 'REVOKE'));
  }
  load();
  loadComps();
  if (route.query.id) openDetail(Number(route.query.id));
});
</script>

<template>
  <div class="pp-page">
    <div class="pp-head">
      <div>
        <h2>市场售后与赔付</h2>
        <p>售后单、平台仲裁、特批退款、退款开关、先行赔付。服务商拒绝后买家可以申请平台介入；自营商品由平台直接处理。</p>
      </div>
    </div>

    <TradeRefundEntry kind="notice" />

    <div class="pp-card">
      <ElTabs v-model="tab">
        <ElTabPane label="售后单" name="list">
          <div class="ms-toolbar">
            <ElSelect v-model="q.status" clearable placeholder="全部状态">
              <ElOption v-for="(m, k) in AS_STATUS" :key="k" :value="k" :label="m.label" />
            </ElSelect>
            <ElSelect v-model="q.kind" clearable placeholder="全部类型">
              <ElOption v-for="(n, k) in AS_KINDS" :key="k" :value="k" :label="n" />
            </ElSelect>
            <ElInput v-model="q.order_no" placeholder="市场单号" clearable @keyup.enter="(q.page = 1), load()" />
            <ElInputNumber v-model="q.company_id" :min="1" :controls="false" placeholder="买家企业 id" />
            <ElButton type="primary" :icon="Search" @click="(q.page = 1), load()">查询</ElButton>
            <span class="ms-toolbar__grow" />
            <ElButton :icon="Refresh" :loading="loading" @click="load" />
          </div>
          <ElTable v-loading="loading" :data="rows" size="small" border>
            <template #empty><ElEmpty description="没有售后单" :image-size="60" /></template>
            <ElTableColumn label="售后单号" min-width="150">
              <template #default="{ row }">
                <ElButton link type="primary" @click="openDetail(row.id)">{{ row.as_no }}</ElButton>
              </template>
            </ElTableColumn>
            <ElTableColumn label="订单" prop="order_no" min-width="160" />
            <ElTableColumn label="类型" width="130">
              <template #default="{ row }">{{ row.kind_name ?? labelOf(AS_KINDS, row.kind) }}</template>
            </ElTableColumn>
            <ElTableColumn label="卖家" width="70">
              <template #default="{ row }">{{ row.self_run ? '自营' : '伙伴' }}</template>
            </ElTableColumn>
            <ElTableColumn label="申请 / 退款" width="140" align="right">
              <template #default="{ row }">
                {{ formatCents(row.request_cents) }}
                <div class="ms-sub">{{ row.refund_cents ? `已定 ${formatCents(row.refund_cents)}` : '' }}</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="150">
              <template #default="{ row }">
                <SellerStatusTag :map="AS_STATUS" :value="row.status" />
                <ElTag v-if="overdue(row)" type="danger" size="small" effect="plain">{{ overdue(row) }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="服务商期限" width="150">
              <template #default="{ row }">{{ formatDateTime(row.partner_deadline_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="申请时间" width="150">
              <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
            </ElTableColumn>
          </ElTable>
          <div class="ms-pager">
            <ElPagination v-model:current-page="q.page" :total="total" :page-size="20" layout="total, prev, pager, next" @current-change="load" />
          </div>
        </ElTabPane>

        <ElTabPane label="特批退款" name="special">
          <SpecialRefunds ref="specialRef" @requested="refreshTodoSummary()" />
        </ElTabPane>

        <ElTabPane label="退款开关" name="switches" lazy>
          <RefundSwitches @requested="refreshTodoSummary()" />
        </ElTabPane>

        <ElTabPane label="先行赔付" name="comp">
          <div class="ms-toolbar">
            <ElSelect v-model="compQ.status" clearable placeholder="全部状态" @change="(compQ.page = 1), loadComps()">
              <ElOption v-for="(m, k) in COMP_STATUS" :key="k" :value="k" :label="m.label" />
            </ElSelect>
            <span class="ms-toolbar__grow" />
            <TradeRefundEntry><ElButton type="primary" :icon="Plus" @click="openComp()">发起先行赔付</ElButton></TradeRefundEntry>
            <ElButton :icon="Refresh" :loading="compLoading" @click="loadComps" />
          </div>
          <ElTable v-loading="compLoading" :data="comps" size="small" border>
            <template #empty><ElEmpty description="没有赔付记录" :image-size="60" /></template>
            <ElTableColumn label="赔付单号" prop="comp_no" min-width="150" />
            <ElTableColumn label="订单" prop="order_no" min-width="160" />
            <ElTableColumn label="企业" prop="company_id" width="80" />
            <ElTableColumn label="追偿伙伴" width="90">
              <template #default="{ row }">{{ row.owner_partner_id ? row.owner_partner_id : '自营' }}</template>
            </ElTableColumn>
            <ElTableColumn label="金额" width="110" align="right">
              <template #default="{ row }">{{ formatCents(row.amount_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="原因" prop="reason" min-width="180" show-overflow-tooltip />
            <ElTableColumn label="状态" width="110">
              <template #default="{ row }"><SellerStatusTag :map="COMP_STATUS" :value="row.status" /></template>
            </ElTableColumn>
            <ElTableColumn label="发起" width="150">
              <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
            </ElTableColumn>
          </ElTable>
          <div class="ms-pager">
            <ElPagination v-model:current-page="compQ.page" :total="compTotal" :page-size="20" layout="total, prev, pager, next" @current-change="loadComps" />
          </div>
        </ElTabPane>

      </ElTabs>
    </div>

    <!-- 售后详情 -->
    <ElDrawer v-model="detailOpen" :title="`售后 ${detail?.as_no ?? ''}`" size="720px">
      <div v-loading="detailLoading" style="min-height: 200px">
        <template v-if="detail">
          <ElDescriptions :column="2" size="small" border>
            <ElDescriptionsItem label="状态"><SellerStatusTag :map="AS_STATUS" :value="detail.status" /></ElDescriptionsItem>
            <ElDescriptionsItem label="类型">{{ detail.kind_name ?? labelOf(AS_KINDS, detail.kind) }}</ElDescriptionsItem>
            <ElDescriptionsItem label="订单">{{ detail.order_no }}</ElDescriptionsItem>
            <ElDescriptionsItem label="买家企业">{{ detail.company_id }}</ElDescriptionsItem>
            <ElDescriptionsItem label="申请金额">{{ formatCents(detail.request_cents) }}</ElDescriptionsItem>
            <ElDescriptionsItem label="退款金额">{{ formatCents(detail.refund_cents) }}</ElDescriptionsItem>
            <ElDescriptionsItem label="责任方">{{ detail.responsible ?? '—' }}</ElDescriptionsItem>
            <ElDescriptionsItem label="服务商期限">
              {{ formatDateTime(detail.partner_deadline_at) }}
              <span v-if="detail.partner_deadline_at" class="ms-sub">（剩 {{ remainingDays(detail.partner_deadline_at) }} 天）</span>
            </ElDescriptionsItem>
            <ElDescriptionsItem label="买家理由" :span="2">{{ detail.reason || '—' }}</ElDescriptionsItem>
            <ElDescriptionsItem v-if="detail.partner_reply" label="服务商答复" :span="2">
              {{ detail.partner_reply?.note ?? detail.partner_reply?.action ?? JSON.stringify(detail.partner_reply) }}
            </ElDescriptionsItem>
            <ElDescriptionsItem v-if="detail.arbitration" label="仲裁结果" :span="2">
              {{ detail.arbitration?.winner === 'BUYER' ? '买家胜' : '服务商胜' }} · {{ detail.arbitration?.note }}
            </ElDescriptionsItem>
          </ElDescriptions>

          <div v-if="detail.evidence?.length" class="ms-section-title">证据</div>
          <ul v-if="detail.evidence?.length" class="as-evidence">
            <li v-for="(ev, i) in detail.evidence" :key="i">
              <a v-if="typeof ev === 'string' && /^https?:/.test(ev)" :href="ev" target="_blank" rel="noopener noreferrer">附件 {{ i + 1 }}</a>
              <span v-else>{{ typeof ev === 'string' ? ev : JSON.stringify(ev) }}</span>
            </li>
          </ul>

          <div class="ms-section-title">涉及订单行</div>
          <ElTable :data="orderLines" size="small" border>
            <ElTableColumn label="行" prop="line_no" width="50" />
            <ElTableColumn label="商品" prop="title" min-width="160" />
            <ElTableColumn label="实付" width="110">
              <template #default="{ row }">{{ formatCents(row.pay_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="已退" width="110">
              <template #default="{ row }">{{ formatCents(row.refunded_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="状态" prop="status" width="100" />
          </ElTable>

          <div class="ms-section-title">处理记录</div>
          <ElEmpty v-if="!detail.logs?.length" description="没有记录" :image-size="50" />
          <ElTimeline v-else>
            <ElTimelineItem v-for="(lg, i) in detail.logs" :key="i" :timestamp="formatDateTime(lg.created_at)" placement="top">
              <b>{{ lg.actor }}</b>
              {{ AS_STATUS[lg.from]?.label ?? lg.from ?? '提交' }} → {{ AS_STATUS[lg.to]?.label ?? lg.to }}
              <div v-if="lg.note" class="ms-sub">{{ lg.note }}</div>
            </ElTimelineItem>
          </ElTimeline>

          <div class="pp-actions">
            <ElButton v-if="detail.status === 'PLATFORM_ARBITRATION'" type="primary" @click="openArb">平台仲裁</ElButton>
            <TradeRefundEntry v-if="detail.status === 'REFUND_FAILED'"><ElButton type="warning" @click="simpleAct('retry')">重试退款</ElButton></TradeRefundEntry>
            <template v-if="detail.self_run && ['PARTNER_HANDLING', 'REPAIRING'].includes(detail.status)">
              <TradeRefundEntry v-if="!isRepair"><ElButton type="primary" plain @click="simpleAct('agree')">同意退款</ElButton></TradeRefundEntry>
              <ElButton plain @click="simpleAct('repair')">承诺修复</ElButton>
              <ElButton type="danger" plain @click="simpleAct('reject')">拒绝</ElButton>
            </template>
            <TradeRefundEntry v-if="['QUALITY', 'INSTALL_FAILED', 'REPAIR'].includes(kindOf(detail))"><ElButton plain @click="openComp(detail)">先行赔付</ElButton></TradeRefundEntry>
            <TradeRefundEntry v-if="detail.status === 'REFUND_REVIEW'" kind="link" />
          </div>
        </template>
      </div>
    </ElDrawer>

    <!-- 仲裁 -->
    <ElDialog v-model="arbOpen" title="平台仲裁" width="620px">
      <ElForm label-width="90px">
        <ElFormItem label="裁定">
          <ElRadioGroup v-model="arb.winner">
            <ElRadio value="BUYER">{{ isRepair ? '买家胜（要服务商继续修）' : '买家胜（按行退款）' }}</ElRadio>
            <ElRadio value="PARTNER">服务商胜（关闭售后）</ElRadio>
          </ElRadioGroup>
        </ElFormItem>
        <template v-if="arb.winner === 'BUYER' && !isRepair">
          <ElFormItem label="责任方">
            <ElRadioGroup v-model="arb.responsible">
              <ElRadio value="PARTNER">服务商（冲回其结算）</ElRadio>
              <ElRadio value="PLATFORM">平台 / 安装器（不冲回伙伴）</ElRadio>
              <ElRadio value="NONE">无责</ElRadio>
            </ElRadioGroup>
          </ElFormItem>
          <ElFormItem label="退款行">
            <ElTable :data="arb.lines" size="small" border>
              <ElTableColumn label="行" prop="line_no" width="50" />
              <ElTableColumn label="商品" prop="title" min-width="140" />
              <ElTableColumn label="可退" width="100">
                <template #default="{ row }">{{ formatCents(row.max) }}</template>
              </ElTableColumn>
              <ElTableColumn label="退款金额" width="200">
                <template #default="{ row }"><MoneyInput v-model="row.amount_cents" :max="row.max" size="small" /></template>
              </ElTableColumn>
            </ElTable>
          </ElFormItem>
        </template>
        <ElFormItem label="裁定说明" required>
          <ElInput v-model="arb.note" type="textarea" :rows="3" maxlength="2000" placeholder="双方都会看到" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="arbOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="arbSaving" @click="submitArb">提交裁定</ElButton>
      </template>
    </ElDialog>

    <!-- 先行赔付 -->
    <ElDialog v-model="compOpen" title="发起先行赔付" width="640px">
      <ElAlert
        type="info"
        :closable="false"
        show-icon
        title="限软件质量问题与服务未交付；单笔上限 = 订单实付；赔付后向服务商追偿（待结算款 → 保证金 → 应付平台款 → 违约账单）。发起后需另一位平台管理员批准。"
      />
      <ElForm label-width="90px" class="mt-12px">
        <ElFormItem label="市场单号" required>
          <ElInput v-model="comp.order_no" placeholder="MO…" style="width: 260px" @change="loadCompOrder" />
          <ElButton style="margin-left: 8px" @click="loadCompOrder">载入订单</ElButton>
        </ElFormItem>
        <ElFormItem v-if="comp.after_sale_id" label="关联售后">#{{ comp.after_sale_id }}</ElFormItem>
        <ElFormItem v-if="comp.order" label="赔付行">
          <ElTable :data="comp.lines" size="small" border>
            <ElTableColumn label="行" prop="line_no" width="50" />
            <ElTableColumn label="商品" prop="title" min-width="140" />
            <ElTableColumn label="可赔" width="100">
              <template #default="{ row }">{{ formatCents(row.max) }}</template>
            </ElTableColumn>
            <ElTableColumn label="金额" width="200">
              <template #default="{ row }"><MoneyInput v-model="row.amount_cents" :max="row.max" size="small" /></template>
            </ElTableColumn>
          </ElTable>
          <div class="ms-sub">合计 {{ formatCents(compSum) }} / 上限 {{ formatCents(compCap) }}</div>
        </ElFormItem>
        <ElFormItem label="原因" required>
          <ElInput v-model="comp.reason" type="textarea" :rows="3" maxlength="500" show-word-limit />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="compOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="compSaving" :disabled="!comp.order" @click="submitComp">发起赔付</ElButton>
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

.as-link {
  color: var(--el-color-primary);
}

.as-evidence {
  margin: 0;
  padding-left: 18px;
  font-size: 13px;
}
</style>
