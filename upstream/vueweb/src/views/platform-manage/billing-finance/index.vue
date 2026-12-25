<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import {
  ElAlert,
  ElBadge,
  ElButton,
  ElCard,
  ElDatePicker,
  ElDialog,
  ElForm,
  ElFormItem,
  ElImageViewer,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { Plus, Refresh } from '@element-plus/icons-vue';
import type {
  BillingAdminCredit,
  BillingPaged,
  BillingRefund,
  BillingReviewable,
  BillingTransfer,
  BillingWalletAdjustment,
  ReviewQuery,
} from '@/service/api/billing-admin';
import {
  REVIEW_STATUS,
  approveAdminCredit,
  approveRefund,
  approveTransfer,
  approveWalletAdjustment,
  centsToYuan,
  createAdminCredit,
  createRefund,
  createWalletAdjustment,
  fetchAdminCredits,
  fetchOrderRefundPreview,
  fetchRefunds,
  fetchTransfers,
  fetchWalletAdjustments,
  formatCents,
  formatTime,
  rejectAdminCredit,
  rejectRefund,
  rejectTransfer,
  rejectWalletAdjustment,
  statusMeta,
  yuanToCents,
} from '@/service/api/billing-admin';
import { fetchOssContractObjectUrl } from '@/service/api/oss';
import { useAuthStore } from '@/store/modules/auth';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { jdy2IsSafeUrl } from '@/utils/jdy2-safe-url';
import CompanyPicker from './components/company-picker.vue';
import ReviewTable from './components/review-table.vue';
import { CHANNEL_NAMES, billingErrorCode } from '@/components/billing/billing-format';
import { refundConfirmText, refundDoneText } from './refund-text';
import InvoiceAdmin from './components/invoice-admin.vue'; // H5 开票
import { fetchInvoiceCounts } from '@/service/api/billing-invoice';

/**
 * 平台管理 → 财务审核（契约 §5.4、D6、D9）。
 *
 * 四类单据：
 *   调账（加 / 减现金或赠送金）、后台入账（ADMIN_CREDIT）、退款（只退现金、原路）：双人审核 —— 一人发起、另一人通过；
 *   对公转账（BANK_TRANSFER）：企业充值时上传回单，平台核对银行流水后通过（按实际到账金额入账）或驳回。
 * 双人规则前端只做提示（自己发起的单「通过」置灰），以 billing-service 的判断为准。
 */
defineOptions({ name: 'PlatformManageBillingFinance' });

type Tab = 'adjustments' | 'credits' | 'transfers' | 'refunds' | 'invoices';

const authStore = useAuthStore();
const currentUserId = computed(() => String(authStore.userInfo.userId || ''));

// H5：通知链接带 ?tab=invoices 时直接打开「开票」
const activeTab = ref<Tab>(new URLSearchParams(window.location.search).get('tab') === 'invoices' ? 'invoices' : 'adjustments');
const statusFilter = ref<string>('PENDING');
const page = ref(1);
const pageSize = ref(20);
const loading = ref(false);
const busyId = ref<number | null>(null);
const busyNo = ref<string | null>(null);

const adjustments = ref<BillingWalletAdjustment[]>([]);
const credits = ref<BillingAdminCredit[]>([]);
const transfers = ref<BillingTransfer[]>([]);
const refunds = ref<BillingRefund[]>([]);
/** 平台开关：套餐 / 资源包的订单退款退到企业余额并收回权益。跟着退款列表接口一起回，没回就是没开 */
const refundToBalance = ref(false);
const total = ref(0);
/** 各标签的待审核数，挂在标签上做角标 */
const pendingCount = reactive<Record<Tab, number>>({ adjustments: 0, credits: 0, transfers: 0, refunds: 0, invoices: 0 });

/** 对公转账的状态和其它三类不同：待审核 = 企业已上传回单 */
const transferPendingStatus = 'PENDING_REVIEW';

function query(): ReviewQuery {
  const status = activeTab.value === 'transfers' && statusFilter.value === 'PENDING' ? transferPendingStatus : statusFilter.value;
  return { status: (status || undefined) as ReviewQuery['status'], page: page.value, per_page: pageSize.value };
}

async function load() {
  if (activeTab.value === 'invoices') return; // H5：开票标签自己加载（InvoiceAdmin）
  loading.value = true;
  try {
    let res: BillingPaged<unknown>;
    switch (activeTab.value) {
      case 'adjustments':
        res = await fetchWalletAdjustments(query());
        adjustments.value = res.items as BillingWalletAdjustment[];
        break;
      case 'credits':
        res = await fetchAdminCredits(query());
        credits.value = res.items as BillingAdminCredit[];
        break;
      case 'transfers':
        res = await fetchTransfers(query());
        transfers.value = res.items as BillingTransfer[];
        break;
      default: {
        const list = await fetchRefunds(query());
        refundToBalance.value = list.toBalance;
        res = list;
        refunds.value = list.items;
      }
    }
    total.value = res.total;
    if (statusFilter.value === 'PENDING') pendingCount[activeTab.value] = res.total;
  } catch (err) {
    ElMessage.error(jdy2ErrorMessage(err, '加载失败'));
  } finally {
    loading.value = false;
  }
}

/** 角标：四类各取一次待审核总数（每类只要 total，取 1 条） */
async function loadPendingCounts() {
  const one = { status: 'PENDING' as const, page: 1, per_page: 1 };
  const results = await Promise.allSettled([
    fetchWalletAdjustments(one),
    fetchAdminCredits(one),
    fetchTransfers({ status: transferPendingStatus, page: 1, per_page: 1 }),
    fetchRefunds(one),
  ]);
  (['adjustments', 'credits', 'transfers', 'refunds'] as Tab[]).forEach((tab, i) => {
    const r = results[i];
    if (r.status === 'fulfilled') pendingCount[tab] = r.value.total;
  });
  if (results[3].status === 'fulfilled') refundToBalance.value = results[3].value.toBalance;
  // H5 开票：待审核 + 待开票 + 待红冲（不是开票审核人时接口 403，角标不显示）
  fetchInvoiceCounts()
    .then((c) => {
      pendingCount.invoices = c.submitted + c.approved + c.needs_red;
    })
    .catch(() => undefined);
}

function refreshAll() {
  void load();
  void loadPendingCounts();
}

watch(activeTab, () => {
  page.value = 1;
  void load();
});

function onStatusChange() {
  page.value = 1;
  void load();
}

// ---------------- 审核动作 ----------------

async function askRejectReason(title: string): Promise<string | null> {
  try {
    const { value } = await ElMessageBox.prompt('请填写驳回原因（会通知发起人 / 企业，并记入审计日志）', title, {
      confirmButtonText: '驳回',
      cancelButtonText: '取消',
      inputType: 'textarea',
      inputValidator: (v: string) => (v && v.trim().length > 0) || '请填写原因',
    });
    return String(value).trim();
  } catch {
    return null;
  }
}

async function confirmApprove(text: string): Promise<boolean> {
  try {
    await ElMessageBox.confirm(text, '确认通过', { type: 'warning', confirmButtonText: '通过', cancelButtonText: '取消' });
    return true;
  } catch {
    return false;
  }
}

async function runReview(row: BillingReviewable, fn: () => Promise<unknown>, okText: string) {
  busyId.value = row.id;
  try {
    await fn();
    ElMessage.success(okText);
    refreshAll();
  } catch (err) {
    ElMessage.error(jdy2ErrorMessage(err, '操作失败'));
  } finally {
    busyId.value = null;
  }
}

function amountText(cents: number) {
  return cents < 0 ? `-${formatCents(Math.abs(cents))}` : formatCents(cents);
}

async function onApprove(row: BillingReviewable & { amount_cents: number }) {
  const company = row.company_name || `企业 ${row.company_id}`;
  if (activeTab.value === 'adjustments') {
    const r = row as BillingWalletAdjustment;
    const acct = r.account === 'GIFT' ? '赠送金' : '现金';
    if (!(await confirmApprove(`通过后立即对「${company}」的${acct}调整 ${amountText(r.amount_cents)}。`))) return;
    await runReview(row, () => approveWalletAdjustment(row.id), '已通过，调账已入账');
  } else if (activeTab.value === 'credits') {
    if (!(await confirmApprove(`通过后立即给「${company}」现金入账 ${formatCents(row.amount_cents)}。`))) return;
    await runReview(row, () => approveAdminCredit(row.id), '已通过，已入账');
  } else if (activeTab.value === 'refunds') {
    const r = row as BillingRefund;
    const money = formatCents(r.amount_cents);
    // 平台没开「订单退款退到余额」时，普通退款照原来的说法
    const isNew = refundToBalance.value || r.kind === 'ORDER';
    if (!(await confirmApprove(isNew ? refundConfirmText(r, company, money) : `通过后从「${company}」现金余额退款 ${money}（原路返回）。`))) return;
    await runReview(row, () => approveRefund(row.id), isNew ? refundDoneText(r, money) : '已通过，退款已发起');
  }
}

async function onReject(row: BillingReviewable) {
  const reason = await askRejectReason('驳回申请');
  if (!reason) return;
  const fn =
    activeTab.value === 'adjustments'
      ? () => rejectWalletAdjustment(row.id, reason)
      : activeTab.value === 'credits'
        ? () => rejectAdminCredit(row.id, reason)
        : () => rejectRefund(row.id, reason);
  await runReview(row, fn, '已驳回');
}

// ---------------- 发起申请 ----------------

type CreateKind = 'adjustment' | 'credit' | 'refund';

const createDialog = reactive({
  visible: false,
  saving: false,
  kind: 'adjustment' as CreateKind,
  form: {
    company_id: null as number | null,
    account: 'CASH' as Api.BillingAdmin.WalletAccount,
    direction: 'INCREASE' as 'INCREASE' | 'DECREASE',
    amount_yuan: 0,
    reason: '',
    gift_expires_at: '' as string,
    voucher: '',
    order_no: '',
    reason_code: '',
    evidence_note: '',
  },
});

/** 手工退款的原因，和服务端 FinanceService::REFUND_REASONS 一致；市场订单的退款走「市场售后与赔付 → 特批退款」 */
const REFUND_REASONS: { value: string; label: string; proof: string }[] = [
  { value: 'BALANCE_WITHDRAW', label: '客户要取出余额', proof: '客户申请记录' },
  { value: 'DUPLICATE_CHARGE', label: '重复扣款', proof: '两笔付款记录的单号' },
  { value: 'WRONG_CHARGE', label: '扣错、多扣', proof: '扣款单号' },
  { value: 'RENEWAL_NO_NOTICE', label: '没提醒就续费', proof: '通知记录' },
  { value: 'LEGAL', label: '法院、监管要求', proof: '文书编号' },
  { value: 'CHARGEBACK', label: '支付渠道拒付', proof: '渠道通知编号' },
  { value: 'OTHER', label: '其他', proof: '有凭证的写上' },
];

const createTitle = computed(
  () => ({ adjustment: '发起调账', credit: '发起后台入账', refund: '发起退款' })[createDialog.kind],
);

function openCreate(kind: CreateKind) {
  const f = createDialog.form;
  createDialog.kind = kind;
  f.company_id = null;
  f.account = 'CASH';
  f.direction = 'INCREASE';
  f.amount_yuan = 0;
  f.reason = '';
  f.gift_expires_at = '';
  f.voucher = '';
  f.order_no = '';
  f.reason_code = '';
  f.evidence_note = '';
  createDialog.visible = true;
}

// 订单退款试算：只给建议，不自动填金额
const refundPreview = ref<Api.BillingAdmin.OrderRefundPreview | null>(null);
let previewSeq = 0;
watch(
  () => [createDialog.visible, createDialog.form.company_id, createDialog.form.order_no],
  () => {
    previewSeq += 1; // 换了企业或单号，还在路上的旧结果作废
    refundPreview.value = null;
  },
);

async function previewRefund() {
  const f = createDialog.form;
  if (!f.company_id) return;
  previewSeq += 1;
  const seq = previewSeq;
  try {
    const p = await fetchOrderRefundPreview(f.company_id, f.order_no.trim());
    if (seq === previewSeq) refundPreview.value = p;
  } catch (err) {
    if (seq === previewSeq) ElMessage.error(jdy2ErrorMessage(err, '试算失败'));
  }
}

async function submitCreate() {
  const f = createDialog.form;
  const cents = yuanToCents(f.amount_yuan);
  if (!f.company_id) {
    ElMessage.warning('请选择企业');
    return;
  }
  if (cents <= 0) {
    ElMessage.warning('金额必须大于 0');
    return;
  }
  if (!f.reason.trim()) {
    ElMessage.warning('请填写原因');
    return;
  }
  if (createDialog.kind === 'refund') {
    let miss = '';
    if (!f.reason_code) miss = '请选退款原因';
    else if (f.reason_code === 'OTHER' && f.reason.trim().length < 20) miss = '选「其他」时，原因说明不能少于 20 个字';
    else if (f.reason_code !== 'OTHER' && !f.evidence_note.trim()) miss = '请写明凭证';
    if (miss) {
      ElMessage.warning(miss);
      return;
    }
  }
  createDialog.saving = true;
  try {
    if (createDialog.kind === 'adjustment') {
      await createWalletAdjustment({
        company_id: f.company_id,
        account: f.account,
        amount_cents: f.direction === 'DECREASE' ? -cents : cents,
        reason: f.reason.trim(),
        gift_expires_at: f.account === 'GIFT' && f.direction === 'INCREASE' && f.gift_expires_at ? f.gift_expires_at : null,
      });
    } else if (createDialog.kind === 'credit') {
      await createAdminCredit({ company_id: f.company_id, amount_cents: cents, reason: f.reason.trim(), voucher: f.voucher.trim() || null });
    } else {
      const input = { company_id: f.company_id, amount_cents: cents, reason: f.reason.trim(), order_no: f.order_no.trim() || null, reason_code: f.reason_code, evidence_note: f.evidence_note.trim() || null };
      try {
        await createRefund(input);
      } catch (err) {
        // 套餐不能自动收回的订单，财务确认已人工处理才能提交
        if (billingErrorCode(err) !== 'REFUND_ENTITLEMENT_MANUAL') throw err;
        const ok = await ElMessageBox.confirm(jdy2ErrorMessage(err, '这张订单的套餐不能自动收回'), '需要人工处理套餐', {
          confirmButtonText: '套餐已人工处理，提交',
          cancelButtonText: '先去处理',
          type: 'warning',
        }).then(
          () => true,
          () => false,
        );
        if (!ok) return;
        await createRefund({ ...input, entitlement_handled: true });
      }
    }
    ElMessage.success('已提交，请另一位平台管理员审核');
    createDialog.visible = false;
    statusFilter.value = 'PENDING';
    refreshAll();
  } catch (err) {
    ElMessage.error(jdy2ErrorMessage(err, '提交失败'));
  } finally {
    createDialog.saving = false;
  }
}

// ---------------- 对公转账 ----------------

const transferDialog = reactive({
  visible: false,
  saving: false,
  row: null as BillingTransfer | null,
  amount_yuan: 0,
  remark: '',
});

function openTransferApprove(row: BillingTransfer) {
  transferDialog.row = row;
  transferDialog.amount_yuan = centsToYuan(row.amount_cents);
  transferDialog.remark = '';
  transferDialog.visible = true;
}

async function submitTransferApprove() {
  const row = transferDialog.row;
  if (!row) return;
  transferDialog.saving = true;
  busyNo.value = row.no;
  try {
    // 到账金额固定为申请金额：billing 只按充值单自身金额入账；金额不符请驳回，让企业重新提交
    await approveTransfer(row.no, { amount_cents: row.amount_cents, remark: transferDialog.remark.trim() || undefined });
    ElMessage.success('已入账');
    transferDialog.visible = false;
    refreshAll();
  } catch (err) {
    ElMessage.error(jdy2ErrorMessage(err, '入账失败'));
  } finally {
    transferDialog.saving = false;
    busyNo.value = null;
  }
}

async function onTransferReject(row: BillingTransfer) {
  const reason = await askRejectReason(`驳回转账 ${row.no}`);
  if (!reason) return;
  busyNo.value = row.no;
  try {
    await rejectTransfer(row.no, reason);
    ElMessage.success('已驳回');
    refreshAll();
  } catch (err) {
    ElMessage.error(jdy2ErrorMessage(err, '操作失败'));
  } finally {
    busyNo.value = null;
  }
}

const isTransferPending = (s: string) => s === transferPendingStatus || s === 'PENDING';

// 回单查看：图片用大图预览，其它（PDF）新窗口打开；地址一律过白名单
const viewer = reactive({ visible: false, urls: [] as string[] });
const objectUrls: string[] = [];
const IMAGE_RE = /\.(png|jpe?g|gif|webp|bmp)(?:[?#]|$)/i;

async function viewReceipt(row: BillingTransfer) {
  try {
    let url = row.receipt_url?.trim() || '';
    if (!url && row.receipt_file_id) {
      url = await fetchOssContractObjectUrl(row.receipt_file_id);
      objectUrls.push(url.split('#')[0]);
    }
    if (!url || !jdy2IsSafeUrl(url)) {
      ElMessage.warning('回单地址不可用');
      return;
    }
    if (IMAGE_RE.test(url) || IMAGE_RE.test(decodeURIComponent(url.split('#')[1] ?? ''))) {
      viewer.urls = [url];
      viewer.visible = true;
    } else {
      window.open(url, '_blank', 'noopener,noreferrer');
    }
  } catch (err) {
    ElMessage.error(jdy2ErrorMessage(err, '回单读取失败'));
  }
}

onBeforeUnmount(() => objectUrls.forEach((u) => URL.revokeObjectURL(u)));

onMounted(refreshAll);
</script>

<template>
  <div class="billing-admin-page">
    <ElCard class="card-wrapper" shadow="never">
      <div class="page-head">
        <div>
          <h1 class="page-title">财务审核</h1>
          <p class="page-subtitle">调账、后台入账、对公转账、退款、开票。金额单位为元。</p>
        </div>
        <ElButton :icon="Refresh" :loading="loading" @click="refreshAll">刷新</ElButton>
      </div>

      <ElAlert v-if="activeTab !== 'invoices'" type="warning" show-icon :closable="false" class="mb-12px">
        <template #title>
          双人审核：调账、后台入账、退款由一位平台管理员发起，必须由另一位平台管理员通过；自己发起的申请不能自己通过。退款只退现金，赠送金不退。
        </template>
      </ElAlert>

      <ElTabs v-model="activeTab">
        <ElTabPane name="adjustments">
          <template #label>
            <ElBadge :value="pendingCount.adjustments" :hidden="!pendingCount.adjustments" :max="99" class="tab-badge">调账</ElBadge>
          </template>
        </ElTabPane>
        <ElTabPane name="credits">
          <template #label>
            <ElBadge :value="pendingCount.credits" :hidden="!pendingCount.credits" :max="99" class="tab-badge">后台入账</ElBadge>
          </template>
        </ElTabPane>
        <ElTabPane name="transfers">
          <template #label>
            <ElBadge :value="pendingCount.transfers" :hidden="!pendingCount.transfers" :max="99" class="tab-badge">对公转账</ElBadge>
          </template>
        </ElTabPane>
        <ElTabPane name="refunds">
          <template #label>
            <ElBadge :value="pendingCount.refunds" :hidden="!pendingCount.refunds" :max="99" class="tab-badge">退款</ElBadge>
          </template>
        </ElTabPane>
        <ElTabPane name="invoices">
          <template #label>
            <ElBadge :value="pendingCount.invoices" :hidden="!pendingCount.invoices" :max="99" class="tab-badge">开票</ElBadge>
          </template>
        </ElTabPane>
      </ElTabs>

      <InvoiceAdmin v-if="activeTab === 'invoices'" @counts="(n: number) => (pendingCount.invoices = n)" />
      <template v-else>
      <div class="toolbar">
        <ElRadioGroup v-model="statusFilter" @change="onStatusChange">
          <ElRadioButton value="PENDING">待审核</ElRadioButton>
          <ElRadioButton value="APPROVED">已通过</ElRadioButton>
          <ElRadioButton value="REJECTED">已驳回</ElRadioButton>
          <ElRadioButton value="">全部</ElRadioButton>
        </ElRadioGroup>
        <ElButton v-if="activeTab === 'adjustments'" type="primary" :icon="Plus" @click="openCreate('adjustment')">发起调账</ElButton>
        <ElButton v-else-if="activeTab === 'credits'" type="primary" :icon="Plus" @click="openCreate('credit')">发起入账</ElButton>
        <ElButton v-else-if="activeTab === 'refunds'" type="primary" :icon="Plus" @click="openCreate('refund')">发起退款</ElButton>
      </div>

      <ReviewTable
        v-if="activeTab === 'adjustments'"
        :rows="adjustments"
        :loading="loading"
        :current-user-id="currentUserId"
        :busy-id="busyId"
        @approve="onApprove"
        @reject="onReject"
      >
        <template #extra="{ row }">
          {{ row.account === 'GIFT' ? '赠送金' : '现金' }}{{ row.amount_cents < 0 ? '减少' : '增加' }}
          <span v-if="row.gift_expires_at" class="muted">（{{ String(row.gift_expires_at).slice(0, 10) }} 到期）</span>
        </template>
      </ReviewTable>

      <ReviewTable
        v-else-if="activeTab === 'credits'"
        :rows="credits"
        :loading="loading"
        :current-user-id="currentUserId"
        :busy-id="busyId"
        @approve="onApprove"
        @reject="onReject"
      >
        <template #extra="{ row }">现金入账<span v-if="row.voucher" class="muted"> · {{ row.voucher }}</span></template>
      </ReviewTable>

      <ReviewTable
        v-else-if="activeTab === 'refunds'"
        :rows="refunds"
        :loading="loading"
        :current-user-id="currentUserId"
        :busy-id="busyId"
        @approve="onApprove"
        @reject="onReject"
      >
        <template #extra="{ row }">
          {{ row.kind === 'ORDER' ? '订单退款（退到余额）' : '现金退款' }}<span v-if="row.order_no" class="muted"> · {{ row.order_no }}</span>
          <span v-if="row.kind === 'ORDER' && row.entitlement_note" class="muted"> · {{ row.entitlement_note }}</span>
          <span v-if="row.kind !== 'ORDER' && row.channel" class="muted"> · {{ refundToBalance ? (CHANNEL_NAMES[row.channel] ?? row.channel) : row.channel }}</span>
          <span v-if="row.status === 'PROCESSING'" class="muted"> · 已通过，正在原路退回{{ row.channel_error ? `：${row.channel_error}` : '' }}</span>
          <span v-else-if="row.channel_error" class="muted"> · {{ row.channel_error }}</span>
        </template>
      </ReviewTable>

      <ElTable v-else v-loading="loading" :data="transfers" border stripe empty-text="暂无记录">
        <ElTableColumn label="充值单号" min-width="170">
          <template #default="{ row }"><span class="mono">{{ row.no }}</span></template>
        </ElTableColumn>
        <ElTableColumn label="企业" min-width="160">
          <template #default="{ row }">
            <div>{{ row.company_name || '-' }}</div>
            <div class="muted">ID {{ row.company_id }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="申请金额" width="130" align="right">
          <template #default="{ row }"><span class="money">{{ formatCents(row.amount_cents) }}</span></template>
        </ElTableColumn>
        <ElTableColumn label="付款户名" min-width="130" show-overflow-tooltip>
          <template #default="{ row }">{{ row.payer_name || '-' }}</template>
        </ElTableColumn>
        <ElTableColumn label="回单" width="90" align="center">
          <template #default="{ row }">
            <ElButton v-if="row.receipt_url || row.receipt_file_id" link type="primary" @click="viewReceipt(row)">查看</ElButton>
            <span v-else class="muted">未上传</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="提交时间" width="160">
          <template #default="{ row }">{{ formatTime(row.receipt_at || row.created_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="90" align="center">
          <template #default="{ row }">
            <ElTag size="small" :type="statusMeta(REVIEW_STATUS, row.status).type">{{ statusMeta(REVIEW_STATUS, row.status).text }}</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="审核" min-width="150">
          <template #default="{ row }">
            <template v-if="!isTransferPending(row.status)">
              <div>{{ row.reviewer_name || '-' }}</div>
              <div class="muted">{{ formatTime(row.reviewed_at) }}</div>
              <div v-if="row.reject_reason" class="muted reject">驳回：{{ row.reject_reason }}</div>
            </template>
            <span v-else class="muted">-</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="操作" width="130" fixed="right">
          <template #default="{ row }">
            <template v-if="isTransferPending(row.status)">
              <ElButton link type="primary" :loading="busyNo === row.no" @click="openTransferApprove(row)">入账</ElButton>
              <ElButton link type="danger" :disabled="busyNo === row.no" @click="onTransferReject(row)">驳回</ElButton>
            </template>
            <span v-else class="muted">-</span>
          </template>
        </ElTableColumn>
      </ElTable>

      <div class="pager">
        <ElPagination
          v-model:current-page="page"
          v-model:page-size="pageSize"
          :total="total"
          :page-sizes="[20, 50, 100]"
          layout="total, sizes, prev, pager, next"
          background
          @current-change="load"
          @size-change="onStatusChange"
        />
      </div>
      </template>
    </ElCard>

    <ElDialog v-model="createDialog.visible" :title="createTitle" width="520px" :close-on-click-modal="false">
      <ElAlert type="info" show-icon :closable="false" class="mb-12px">
        <template #title>提交后进入「待审核」，需另一位平台管理员通过才生效。</template>
      </ElAlert>
      <ElForm label-width="96px">
        <ElFormItem label="企业" required>
          <CompanyPicker v-model="createDialog.form.company_id" />
        </ElFormItem>
        <template v-if="createDialog.kind === 'adjustment'">
          <ElFormItem label="账户" required>
            <ElRadioGroup v-model="createDialog.form.account">
              <ElRadioButton value="CASH">现金</ElRadioButton>
              <ElRadioButton value="GIFT">赠送金</ElRadioButton>
            </ElRadioGroup>
          </ElFormItem>
          <ElFormItem label="方向" required>
            <ElRadioGroup v-model="createDialog.form.direction">
              <ElRadioButton value="INCREASE">增加</ElRadioButton>
              <ElRadioButton value="DECREASE">减少</ElRadioButton>
            </ElRadioGroup>
          </ElFormItem>
        </template>
        <ElFormItem label="金额（元）" required>
          <ElInputNumber v-model="createDialog.form.amount_yuan" :min="0" :precision="2" :step="100" controls-position="right" class="w-200px" />
        </ElFormItem>
        <ElFormItem
          v-if="createDialog.kind === 'adjustment' && createDialog.form.account === 'GIFT' && createDialog.form.direction === 'INCREASE'"
          label="赠送金到期"
        >
          <ElDatePicker v-model="createDialog.form.gift_expires_at" type="date" value-format="YYYY-MM-DD" placeholder="不填则不过期" class="w-full" />
        </ElFormItem>
        <ElFormItem v-if="createDialog.kind === 'credit'" label="收款凭证">
          <ElInput v-model="createDialog.form.voucher" maxlength="100" placeholder="如：银行流水号 / 合同号" />
        </ElFormItem>
        <ElFormItem v-if="createDialog.kind === 'refund'" label="关联单号">
          <template v-if="refundToBalance">
            <ElInput v-model="createDialog.form.order_no" maxlength="64" placeholder="充值单号，或套餐 / 资源包订单号（选填）" />
            <div class="muted">
              填订单号：钱退到企业余额，同时收回套餐或资源包。填充值单号或不填：从余额扣掉，退回客户原来的付款方式；对公转账的由财务线下打款。
            </div>
            <ElButton v-if="createDialog.form.company_id && createDialog.form.order_no.trim()" link type="primary" @click="previewRefund">按订单试算</ElButton>
            <div v-if="refundPreview" class="muted">
              建议退 {{ formatCents(refundPreview.suggested_cents) }}（没用掉的部分），最多可退 {{ formatCents(refundPreview.refundable_cents) }}。{{
                refundPreview.entitlement_note
              }}
            </div>
          </template>
          <ElInput v-else v-model="createDialog.form.order_no" maxlength="64" placeholder="原充值单号（选填，用于原路退回）" />
        </ElFormItem>
        <template v-if="createDialog.kind === 'refund'">
          <ElFormItem label="退款原因" required>
            <ElSelect v-model="createDialog.form.reason_code" placeholder="选一个" class="w-full">
              <ElOption v-for="r in REFUND_REASONS" :key="r.value" :value="r.value" :label="r.label" />
            </ElSelect>
          </ElFormItem>
          <ElFormItem label="凭证" :required="createDialog.form.reason_code !== 'OTHER'">
            <ElInput
              v-model="createDialog.form.evidence_note"
              type="textarea"
              :rows="2"
              maxlength="1000"
              :placeholder="REFUND_REASONS.find((r) => r.value === createDialog.form.reason_code)?.proof ?? '先选原因'"
            />
          </ElFormItem>
        </template>
        <ElFormItem :label="createDialog.kind === 'refund' ? '说明' : '原因'" required>
          <ElInput v-model="createDialog.form.reason" type="textarea" :rows="3" maxlength="200" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="createDialog.visible = false">取消</ElButton>
        <ElButton type="primary" :loading="createDialog.saving" @click="submitCreate">提交审核</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="transferDialog.visible" title="对公转账入账" width="460px" :close-on-click-modal="false">
      <template v-if="transferDialog.row">
        <p class="dialog-line">充值单号：<span class="mono">{{ transferDialog.row.no }}</span></p>
        <p class="dialog-line">企业：{{ transferDialog.row.company_name || transferDialog.row.company_id }}</p>
        <p class="dialog-line">申请金额：{{ formatCents(transferDialog.row.amount_cents) }}</p>
        <ElForm label-width="110px" class="mt-12px">
          <ElFormItem label="实际到账（元）" required>
            <ElInputNumber v-model="transferDialog.amount_yuan" :min="0" :precision="2" controls-position="right" class="w-200px" disabled />
          </ElFormItem>
          <ElFormItem label="备注">
            <ElInput v-model="transferDialog.remark" maxlength="100" placeholder="如：银行流水号" />
          </ElFormItem>
        </ElForm>
        <ElAlert type="warning" show-icon :closable="false">
          <template #title>请先核对银行流水；按「实际到账」金额给企业现金入账。</template>
        </ElAlert>
      </template>
      <template #footer>
        <ElButton @click="transferDialog.visible = false">取消</ElButton>
        <ElButton type="primary" :loading="transferDialog.saving" @click="submitTransferApprove">确认入账</ElButton>
      </template>
    </ElDialog>

    <ElImageViewer v-if="viewer.visible" :url-list="viewer.urls" @close="viewer.visible = false" />
  </div>
</template>

<style scoped>
.page-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 14px;
}

.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: var(--el-text-color-primary);
}

.page-subtitle {
  margin: 4px 0 0;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

.toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 10px;
}

.tab-badge :deep(.el-badge__content) {
  top: 8px;
}

.tab-badge {
  padding-right: 8px;
}

.pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 12px;
}

.muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
}

.money {
  font-variant-numeric: tabular-nums;
  font-weight: 600;
}

.reject {
  color: var(--el-color-danger);
}

.dialog-line {
  margin: 4px 0;
  color: var(--el-text-color-regular);
}
</style>
