<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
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
  ElSelect,
  ElTable,
  ElTableColumn,
} from 'element-plus';
import { formatCents, formatDate, formatDateTime } from '@/components/billing/billing-format';
import {
  MoneyInput,
  SETTLE_ITEM_STATUS,
  SETTLE_ITEM_TYPES,
  STATEMENT_KINDS,
  STATEMENT_STATUS,
  SellerStatusTag,
  handleSellerError,
  labelOf,
  optionsOf,
  sellerErrorText,
} from '@/components/market-seller';
import {
  confirmStatement,
  disputeStatement,
  fetchStatement,
  fetchStatements,
  fetchTypedWallets,
  offsetStatement,
  submitStatementInvoice,
} from '@/service/api/market-settlement';

/**
 * 结算单（MH 伙伴端；M2 §5.1 第 6–9 步、§5.2 状态机，MH 把 CONFIRMED 并进 AWAITING_INVOICE）：
 *   待确认（3 个工作日，逾期视为无异议）→ 确认 / 按行异议（异议行剔出走争议，不卡整单）
 *   → 待开票：按「需开票金额」开采购发票（伙伴 → 平台；抵销部分也照开）并上传 → 平台验票（驳回回到待开票）
 *   → 已验票：可主动「转预存款 / 补保证金」（应付与应收抵销，不可转回现金）→ 平台付款（双人）→ 已付款。
 * 只有负责人、伙伴管理员、伙伴财务能操作（canSettle）；billing 还会校验企业财务权限。
 */
defineOptions({ name: 'MarketStatements' });

const props = defineProps<{ canSettle: boolean }>();
const emit = defineEmits<{ changed: [] }>();

const status = ref('');
const page = ref(1);
const pageSize = 20;
const loading = ref(false);
const rows = ref<Api.MarketSettlement.Statement[]>([]);
const total = ref(0);
const error = ref('');

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const d = await fetchStatements({ page: page.value, page_size: pageSize, status: status.value || undefined });
    rows.value = d.items;
    total.value = d.total;
  } catch (e) {
    error.value = sellerErrorText(e, '结算单加载失败');
    handleSellerError(e, '结算单加载失败', { silent: true });
  } finally {
    loading.value = false;
  }
}

// —— 详情 ——
const drawer = ref(false);
const current = ref<Api.MarketSettlement.Statement | null>(null);
const detailLoading = ref(false);

async function open(row: Api.MarketSettlement.Statement) {
  drawer.value = true;
  current.value = row;
  await refreshCurrent();
}

async function refreshCurrent() {
  if (!current.value) return;
  detailLoading.value = true;
  try {
    current.value = await fetchStatement(current.value.id);
  } catch (e) {
    handleSellerError(e, '结算单详情加载失败');
  } finally {
    detailLoading.value = false;
  }
}

async function afterAction(s: Api.MarketSettlement.Statement, msg: string) {
  ElMessage.success(msg);
  current.value = { ...(current.value ?? {}), ...s } as Api.MarketSettlement.Statement;
  await refreshCurrent();
  load();
  emit('changed');
}

const st = computed(() => current.value?.status ?? '');
const canConfirm = computed(() => props.canSettle && ['GENERATED', 'PARTIAL_DISPUTED'].includes(st.value) && current.value?.direction === 'PAYABLE');
const canInvoice = computed(() => props.canSettle && st.value === 'AWAITING_INVOICE');
const canOffset = computed(() => props.canSettle && st.value === 'INVOICE_VERIFIED' && (current.value?.left_cents ?? 0) > 0);

// —— 确认 ——
async function doConfirm() {
  if (!current.value) return;
  try {
    await ElMessageBox.confirm('确认后进入待开票；如有不认可的明细请先「按行异议」。', '确认结算单', { type: 'info' });
  } catch {
    return;
  }
  try {
    await afterAction(await confirmStatement(current.value.id), '已确认，请按需开票金额开具采购发票');
  } catch (e) {
    handleSellerError(e, '确认失败');
  }
}

// —— 按行异议 ——
const disputeDialog = ref(false);
const disputeIds = ref<number[]>([]);
const disputeReason = ref('');
const disputing = ref(false);
const disputable = computed(() => (current.value?.items ?? []).filter((i) => i.status === 'IN_STATEMENT'));

function openDispute() {
  disputeIds.value = [];
  disputeReason.value = '';
  disputeDialog.value = true;
}

function onSelect(sel: Api.MarketSettlement.Item[]) {
  disputeIds.value = sel.map((i) => i.id);
}

async function doDispute() {
  if (!current.value) return;
  if (!disputeIds.value.length || !disputeReason.value.trim()) {
    ElMessage.warning('请勾选有异议的明细并填写理由');
    return;
  }
  disputing.value = true;
  try {
    const s = await disputeStatement(current.value.id, { item_ids: disputeIds.value, reason: disputeReason.value.trim() });
    disputeDialog.value = false;
    await afterAction(s, '已提交异议，异议明细剔出本单由平台裁定');
  } catch (e) {
    handleSellerError(e, '提交异议失败');
  } finally {
    disputing.value = false;
  }
}

// —— 上传采购发票 ——
const invoiceDialog = ref(false);
const invoiceForm = ref({ invoice_no: '', amount_cents: 0 as number | null, tax_code: '', tax_rate_pct: 6 as number | null, url: '' });
const invoicing = ref(false);

function openInvoice() {
  if (!current.value) return;
  const old = current.value.invoice;
  invoiceForm.value = {
    invoice_no: old?.invoice_no ?? '',
    amount_cents: current.value.invoice_required_cents,
    tax_code: old?.tax_code ?? '',
    tax_rate_pct: old?.tax_rate_bp !== undefined && old?.tax_rate_bp !== null ? old.tax_rate_bp / 100 : 6,
    url: old?.url ?? '',
  };
  invoiceDialog.value = true;
}

async function doInvoice() {
  if (!current.value) return;
  const f = invoiceForm.value;
  if (!f.invoice_no.trim()) {
    ElMessage.warning('请填写发票号');
    return;
  }
  if (f.amount_cents !== current.value.invoice_required_cents) {
    ElMessage.warning(`发票金额必须等于需开票金额 ${formatCents(current.value.invoice_required_cents)}`);
    return;
  }
  invoicing.value = true;
  try {
    const s = await submitStatementInvoice(current.value.id, {
      invoice_no: f.invoice_no.trim(),
      amount_cents: f.amount_cents ?? 0,
      tax_code: f.tax_code.trim() || null,
      tax_rate_bp: f.tax_rate_pct === null ? null : Math.round(f.tax_rate_pct * 100),
      url: f.url.trim() || null,
    });
    invoiceDialog.value = false;
    await afterAction(s, '发票已提交，等待平台验票');
  } catch (e) {
    handleSellerError(e, '提交发票失败');
  } finally {
    invoicing.value = false;
  }
}

// —— 转预存款 / 补保证金 ——
const offsetDialog = ref(false);
const wallets = ref<{ code: string; name?: string; [k: string]: any }[]>([]);
const offsetForm = ref({ wallet_code: '', amount_cents: 0 as number | null });
const offsetting = ref(false);

async function openOffset() {
  if (!current.value) return;
  offsetForm.value = { wallet_code: '', amount_cents: current.value.left_cents };
  offsetDialog.value = true;
  try {
    // 只有预存款、保证金能接收结算抵销（MH7）
    wallets.value = (await fetchTypedWallets()).filter((w) => ['PREPAID', 'DEPOSIT'].includes(String(w.code).toUpperCase()));
    if (wallets.value.length) offsetForm.value.wallet_code = wallets.value[0].code;
  } catch (e) {
    handleSellerError(e, '钱包加载失败');
  }
}

function walletName(w: { code: string; name?: string }) {
  return w.name || (w.code === 'PREPAID' ? '预存款' : w.code === 'DEPOSIT' ? '保证金' : w.code);
}

async function doOffset() {
  if (!current.value) return;
  const amt = offsetForm.value.amount_cents ?? 0;
  if (!offsetForm.value.wallet_code || amt <= 0 || amt > current.value.left_cents) {
    ElMessage.warning(`请选择钱包，金额在 0 ~ ${formatCents(current.value.left_cents)} 之间`);
    return;
  }
  try {
    await ElMessageBox.confirm(
      `把 ${formatCents(amt)} 转入「${walletName(wallets.value.find((w) => w.code === offsetForm.value.wallet_code) ?? { code: offsetForm.value.wallet_code })}」？转入后不可转回现金，发票仍按全额开具。`,
      '确认抵销',
      { type: 'warning' },
    );
  } catch {
    return;
  }
  offsetting.value = true;
  try {
    const s = await offsetStatement(current.value.id, { amount_cents: amt, wallet_code: offsetForm.value.wallet_code });
    offsetDialog.value = false;
    await afterAction(s, '已转入');
  } catch (e) {
    handleSellerError(e, '抵销失败');
  } finally {
    offsetting.value = false;
  }
}

function isReceivable(row: Api.MarketSettlement.Statement) {
  return row.direction === 'RECEIVABLE';
}

onMounted(load);
</script>

<template>
  <div>
    <div class="ms-toolbar">
      <ElSelect v-model="status" placeholder="全部状态" clearable @change="(page = 1), load()">
        <ElOption v-for="o in optionsOf(STATEMENT_STATUS)" :key="o.value" :value="o.value" :label="o.label" />
      </ElSelect>
      <span class="ms-sub">结算单按月出（每月 5 日），本期不足起付额滚入下期；确认期 3 个工作日。</span>
    </div>
    <ElTable v-loading="loading" :data="rows" size="small">
      <ElTableColumn label="结算单" min-width="160">
        <template #default="{ row }">
          <ElButton link type="primary" @click="open(row)">{{ row.statement_no }}</ElButton>
          <div class="ms-sub">{{ row.cycle_code }} · {{ labelOf(STATEMENT_KINDS, row.statement_kind) }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="明细合计" width="120" align="right">
        <template #default="{ row }">{{ formatCents(row.items_cents) }}</template>
      </ElTableColumn>
      <ElTableColumn label="抵扣欠款" width="110" align="right">
        <template #default="{ row }">{{ row.debt_offset_cents ? formatCents(-row.debt_offset_cents) : '—' }}</template>
      </ElTableColumn>
      <ElTableColumn label="应付货款" width="120" align="right">
        <template #default="{ row }">
          <b class="pp-money" :class="{ 'stm-neg': isReceivable(row) }">{{ formatCents(row.payable_cents) }}</b>
        </template>
      </ElTableColumn>
      <ElTableColumn label="未付" width="110" align="right">
        <template #default="{ row }">{{ formatCents(row.left_cents) }}</template>
      </ElTableColumn>
      <ElTableColumn label="状态" width="130">
        <template #default="{ row }"><SellerStatusTag :map="STATEMENT_STATUS" :value="row.status" /></template>
      </ElTableColumn>
      <ElTableColumn label="确认截止" width="110">
        <template #default="{ row }">{{ row.status === 'GENERATED' ? formatDate(row.confirm_due_at) : '—' }}</template>
      </ElTableColumn>
      <ElTableColumn label="" width="80" fixed="right">
        <template #default="{ row }"><ElButton link type="primary" @click="open(row)">查看</ElButton></template>
      </ElTableColumn>
      <template #empty><ElEmpty :description="error || '还没有结算单'" :image-size="64" /></template>
    </ElTable>
    <div class="ms-pager">
      <ElPagination v-model:current-page="page" :page-size="pageSize" :total="total" layout="total, prev, pager, next" @current-change="load" />
    </div>

    <ElDrawer v-model="drawer" :title="`结算单 ${current?.statement_no ?? ''}`" size="760px">
      <div v-if="current" v-loading="detailLoading" class="stm-drawer">
        <ElDescriptions :column="3" border size="small">
          <ElDescriptionsItem label="周期">{{ current.cycle_code }}</ElDescriptionsItem>
          <ElDescriptionsItem label="类型">{{ labelOf(STATEMENT_KINDS, current.statement_kind) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="状态"><SellerStatusTag :map="STATEMENT_STATUS" :value="current.status" /></ElDescriptionsItem>
          <ElDescriptionsItem label="明细合计">{{ formatCents(current.items_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="平台佣金">{{ formatCents(current.commission_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="抵扣应付平台款">{{ formatCents(current.debt_offset_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="应付货款"><b>{{ formatCents(current.payable_cents) }}</b></ElDescriptionsItem>
          <ElDescriptionsItem label="需开票金额"><b>{{ formatCents(current.invoice_required_cents) }}</b></ElDescriptionsItem>
          <ElDescriptionsItem label="已抵销">{{ formatCents(current.wallet_offset_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="已付款">{{ formatCents(current.paid_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="未付">{{ formatCents(current.left_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="滚入金额">{{ current.min_payout_carried_cents ? formatCents(current.min_payout_carried_cents) : '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="确认">
            {{ current.confirmed_at ? formatDateTime(current.confirmed_at) : `截止 ${formatDate(current.confirm_due_at)}` }}
            <span v-if="current.auto_confirmed" class="ms-sub">（逾期自动确认）</span>
          </ElDescriptionsItem>
          <ElDescriptionsItem label="发票">
            {{ current.invoice?.invoice_no || '—' }}
            <span v-if="current.invoice_verified_at" class="ms-sub">已验票</span>
          </ElDescriptionsItem>
          <ElDescriptionsItem label="付款">
            {{ current.paid_at ? `${formatDateTime(current.paid_at)} · ${current.bank_serial_no ?? ''}` : '—' }}
          </ElDescriptionsItem>
        </ElDescriptions>

        <ElAlert v-if="current.invoice_reject_note && current.status === 'AWAITING_INVOICE'" type="error" :closable="false" show-icon :title="`发票被退回：${current.invoice_reject_note}`" />
        <ElAlert
          v-if="current.status === 'INVOICE_VERIFIED'"
          type="info"
          :closable="false"
          show-icon
          title="发票已验，平台将安排付款；也可以把部分或全部未付金额转为预存款 / 补缴保证金（不可转回现金）。"
        />
        <ElAlert
          v-if="current.direction === 'RECEIVABLE'"
          type="warning"
          :closable="false"
          show-icon
          title="这是「应付平台款」单：本期合计为负，请到「应付平台款」查看追偿进度。"
        />

        <div v-if="canConfirm || canInvoice || canOffset" class="pp-actions">
          <ElButton v-if="canConfirm" type="primary" @click="doConfirm">确认结算单</ElButton>
          <ElButton v-if="canConfirm && disputable.length" type="danger" plain @click="openDispute">按行异议</ElButton>
          <ElButton v-if="canInvoice" type="primary" @click="openInvoice">上传采购发票</ElButton>
          <ElButton v-if="canOffset" @click="openOffset">转预存款 / 补保证金</ElButton>
        </div>

        <div class="ms-section-title">结算明细（{{ (current.items || []).length }}）</div>
        <ElTable :data="current.items || []" size="small" border max-height="420">
          <ElTableColumn label="明细" min-width="140">
            <template #default="{ row }">
              <span class="ms-mono">{{ row.item_no }}</span>
              <div class="ms-sub">{{ labelOf(SETTLE_ITEM_TYPES, row.item_type) }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="订单行" min-width="140">
            <template #default="{ row }"><span class="ms-mono">{{ row.market_order_no || row.order_no }}</span> #{{ row.line_no }}</template>
          </ElTableColumn>
          <ElTableColumn label="基数" width="100" align="right">
            <template #default="{ row }">{{ formatCents(row.basis_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="佣金" width="100" align="right">
            <template #default="{ row }">{{ formatCents(row.commission_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="到手" width="100" align="right">
            <template #default="{ row }"><b>{{ formatCents(row.amount_cents) }}</b></template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="110">
            <template #default="{ row }">
              <SellerStatusTag :map="SETTLE_ITEM_STATUS" :value="row.status" />
              <div v-if="row.dispute_reason" class="ms-sub">{{ row.dispute_reason }}</div>
            </template>
          </ElTableColumn>
        </ElTable>
      </div>
    </ElDrawer>

    <ElDialog v-model="disputeDialog" title="按行异议" width="680px">
      <ElAlert type="info" :closable="false" show-icon title="异议的明细会从本单剔出，由平台裁定后以调账进下一期；其余明细照常结算。" />
      <ElTable :data="disputable" size="small" border max-height="300" class="stm-gap" @selection-change="onSelect">
        <ElTableColumn type="selection" width="44" />
        <ElTableColumn label="明细" prop="item_no" min-width="140" />
        <ElTableColumn label="订单行" min-width="140">
          <template #default="{ row }">{{ row.market_order_no || row.order_no }} #{{ row.line_no }}</template>
        </ElTableColumn>
        <ElTableColumn label="到手" width="110" align="right">
          <template #default="{ row }">{{ formatCents(row.amount_cents) }}</template>
        </ElTableColumn>
      </ElTable>
      <ElInput v-model="disputeReason" class="stm-gap" type="textarea" :rows="3" maxlength="255" show-word-limit placeholder="异议理由（如：佣金率与协议不符、订单已全额退款）" />
      <template #footer>
        <ElButton @click="disputeDialog = false">取消</ElButton>
        <ElButton type="danger" :loading="disputing" @click="doDispute">提交异议（{{ disputeIds.length }} 条）</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="invoiceDialog" title="上传采购发票" width="520px">
      <ElAlert
        type="info"
        :closable="false"
        show-icon
        :title="`请向平台开具货款发票（税目与商品一致），金额 = 需开票金额 ${formatCents(current?.invoice_required_cents)}；转预存款的部分也照开。`"
      />
      <ElForm label-width="90px" class="stm-gap">
        <ElFormItem label="发票号" required><ElInput v-model="invoiceForm.invoice_no" maxlength="64" /></ElFormItem>
        <ElFormItem label="金额" required><MoneyInput v-model="invoiceForm.amount_cents" /></ElFormItem>
        <ElFormItem label="税目编码"><ElInput v-model="invoiceForm.tax_code" maxlength="32" placeholder="如 信息技术服务 / 软件" /></ElFormItem>
        <ElFormItem label="税率（%）"><ElInputNumber v-model="invoiceForm.tax_rate_pct" :min="0" :max="100" :precision="2" /></ElFormItem>
        <ElFormItem label="发票文件"><ElInput v-model="invoiceForm.url" maxlength="500" placeholder="电子发票下载链接" /></ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="invoiceDialog = false">取消</ElButton>
        <ElButton type="primary" :loading="invoicing" @click="doInvoice">提交</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="offsetDialog" title="转预存款 / 补保证金" width="480px">
      <ElAlert type="warning" :closable="false" show-icon title="属于应付与应收抵销：转入后不可转回现金；发票仍按全额开具。" />
      <ElForm label-width="80px" class="stm-gap">
        <ElFormItem label="转入">
          <ElSelect v-model="offsetForm.wallet_code" placeholder="选择钱包">
            <ElOption v-for="w in wallets" :key="w.code" :value="w.code" :label="walletName(w)" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="金额">
          <MoneyInput v-model="offsetForm.amount_cents" :max="current?.left_cents" />
          <span class="ms-sub">　最多 {{ formatCents(current?.left_cents) }}</span>
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="offsetDialog = false">取消</ElButton>
        <ElButton type="primary" :loading="offsetting" :disabled="!wallets.length" @click="doOffset">确认转入</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.stm-drawer {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.stm-gap {
  margin-top: 12px;
}

.stm-neg {
  color: var(--el-color-danger);
}
</style>
