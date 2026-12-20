<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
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
  ElSwitch,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { Refresh, Search } from '@element-plus/icons-vue';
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
  toastDualPending,
} from '@/components/market-seller';
import {
  closeStatement,
  fetchAdminStatement,
  fetchAdminStatements,
  generateStatements,
  requestReceivableReceived,
  requestStatementPay,
  reviewStatement,
  verifyStatementInvoice,
} from '@/service/api/market-settlement';

/**
 * 结算单（MH StatementService）：列表、详情、生成复核、验票、付款发起、确认收到应付平台款、关闭。
 * - 生成复核默认 dry_run 只预览（billing 也默认 true）；看过预览、二次确认后才以 dry_run=false 真正出单，防误点。
 *   每天 billing:settlement 会自动出单，这里主要用于补跑某个伙伴 / 某天。
 * - 付款、确认收款是「发起 → 另一人在操作单审批」：这里发起成功后提示去「操作单」页签。
 */
defineOptions({ name: 'SettlementStatementsTab' });

const emit = defineEmits<{ 'op-created': [] }>();

const loading = ref(false);
const rows = ref<Api.MarketSettlement.Statement[]>([]);
const total = ref(0);
const q = reactive({ status: '', partner_subject_id: undefined as number | undefined, statement_kind: '', cycle_code: '', page: 1 });

async function load() {
  loading.value = true;
  try {
    const res = await fetchAdminStatements({
      status: q.status || undefined,
      partner_subject_id: q.partner_subject_id || undefined,
      statement_kind: q.statement_kind || undefined,
      cycle_code: q.cycle_code.trim() || undefined,
      page: q.page,
      page_size: 20,
    });
    rows.value = res.items;
    total.value = res.total;
  } catch (e) {
    handleSellerError(e, '加载结算单失败');
  } finally {
    loading.value = false;
  }
}

// ---------- 详情 ----------
const detailOpen = ref(false);
const detail = ref<Api.MarketSettlement.Statement | null>(null);
const detailLoading = ref(false);

async function openDetail(id: number) {
  detailOpen.value = true;
  detailLoading.value = true;
  try {
    detail.value = await fetchAdminStatement(id);
  } catch (e) {
    handleSellerError(e, '加载结算单详情失败');
  } finally {
    detailLoading.value = false;
  }
}

async function refreshDetail() {
  load();
  if (detail.value) await openDetail(detail.value.id);
}

async function doReview() {
  if (!detail.value) return;
  try {
    await reviewStatement(detail.value.id);
    ElMessage.success('已复核');
    refreshDetail();
  } catch (e) {
    handleSellerError(e, '复核失败');
  }
}

async function verify(approve: boolean) {
  if (!detail.value) return;
  try {
    let note: string | undefined;
    if (approve) {
      await ElMessageBox.confirm(
        `确认发票真伪、抬头、税号、税目无误，金额 ${formatCents(detail.value.invoice?.amount_cents)} 等于需开票金额 ${formatCents(detail.value.invoice_required_cents)}？`,
        '验票通过',
        { type: 'info' },
      );
    } else {
      const { value } = await ElMessageBox.prompt('驳回原因（伙伴会看到，需重新上传发票）', '驳回发票', {
        inputValidator: (v) => (v && v.trim() ? true : '必须写原因'),
      });
      note = value.trim();
    }
    await verifyStatementInvoice(detail.value.id, { approve, note });
    ElMessage.success(approve ? '验票通过' : '已驳回发票');
    refreshDetail();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '验票失败');
  }
}

async function payRequest() {
  if (!detail.value) return;
  try {
    const { value } = await ElMessageBox.prompt(
      `发起付款 ${formatCents(detail.value.left_cents)}（应付 ${formatCents(detail.value.payable_cents)}，已转预存款 / 保证金 ${formatCents(detail.value.wallet_offset_cents)}）。另一位平台管理员审批时录入银行流水号。`,
      '发起付款',
      { inputPlaceholder: '备注（可选）', confirmButtonText: '发起' },
    );
    await requestStatementPay(detail.value.id, value || undefined);
    toastDualPending('付款');
    emit('op-created');
    refreshDetail();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '发起付款失败');
  }
}

async function doClose() {
  if (!detail.value) return;
  try {
    await ElMessageBox.confirm('关闭后不能再操作这张结算单。', '关闭结算单', { type: 'warning' });
    await closeStatement(detail.value.id);
    ElMessage.success('已关闭');
    refreshDetail();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '关闭失败');
  }
}

// ---------- 确认收到应付平台款 ----------
const rcvOpen = ref(false);
const rcv = reactive({ amount_cents: null as number | null, bank_serial_no: '', note: '' });
function openRcv() {
  rcv.amount_cents = detail.value ? Math.abs(detail.value.left_cents || detail.value.payable_cents) : null;
  rcv.bank_serial_no = '';
  rcv.note = '';
  rcvOpen.value = true;
}
async function submitRcv() {
  if (!detail.value || !rcv.amount_cents || !rcv.bank_serial_no.trim()) {
    ElMessage.warning('请填写金额与银行流水号');
    return;
  }
  try {
    await requestReceivableReceived(detail.value.id, { amount_cents: rcv.amount_cents, bank_serial_no: rcv.bank_serial_no.trim(), note: rcv.note || undefined });
    toastDualPending('确认收款');
    rcvOpen.value = false;
    emit('op-created');
    refreshDetail();
  } catch (e) {
    handleSellerError(e, '发起确认收款失败');
  }
}

// ---------- 生成复核 ----------
const genOpen = ref(false);
const genLoading = ref(false);
const gen = reactive({ date: '' as string | null, partner_subject_id: undefined as number | undefined, force: false });
const preview = ref<Api.MarketSettlement.GenerateResult | null>(null);

async function runPreview() {
  genLoading.value = true;
  try {
    preview.value = await generateStatements({
      date: gen.date || null,
      partner_subject_id: gen.partner_subject_id || null,
      force: gen.force,
      dry_run: true,
    });
  } catch (e) {
    handleSellerError(e, '预览失败');
  } finally {
    genLoading.value = false;
  }
}

async function runGenerate() {
  try {
    await ElMessageBox.confirm(
      `按预览结果真正出单？将为 ${preview.value?.results?.length ?? 0} 个伙伴生成结算单（同伙伴同周期同类型唯一，重复执行不会重复出单）。`,
      '确认出单',
      { type: 'warning', confirmButtonText: '确认出单' },
    );
    genLoading.value = true;
    const r = await generateStatements({ date: gen.date || null, partner_subject_id: gen.partner_subject_id || null, force: gen.force, dry_run: false });
    ElMessage.success(`已出单（${r.results?.length ?? 0} 项）`);
    genOpen.value = false;
    preview.value = null;
    load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '出单失败');
  } finally {
    genLoading.value = false;
  }
}

onMounted(load);
defineExpose({ load, openDetail });
</script>

<template>
  <div>
    <div class="ms-toolbar">
      <ElSelect v-model="q.status" clearable placeholder="全部状态">
        <ElOption v-for="o in optionsOf(STATEMENT_STATUS)" :key="o.value" :value="o.value" :label="o.label" />
      </ElSelect>
      <ElSelect v-model="q.statement_kind" clearable placeholder="全部类型">
        <ElOption v-for="o in optionsOf(STATEMENT_KINDS)" :key="o.value" :value="o.value" :label="o.label" />
      </ElSelect>
      <ElInputNumber v-model="q.partner_subject_id" :min="1" :controls="false" placeholder="伙伴主体 id" />
      <ElInput v-model="q.cycle_code" placeholder="周期，如 2026-12" clearable />
      <ElButton type="primary" :icon="Search" @click="(q.page = 1), load()">查询</ElButton>
      <span class="ms-toolbar__grow" />
      <ElButton @click="(genOpen = true), (preview = null)">生成复核</ElButton>
      <ElButton :icon="Refresh" :loading="loading" @click="load" />
    </div>
    <ElTable v-loading="loading" :data="rows" size="small" border>
      <template #empty><ElEmpty description="没有结算单" :image-size="60" /></template>
      <ElTableColumn label="结算单号" min-width="160">
        <template #default="{ row }">
          <ElButton link type="primary" @click="openDetail(row.id)">{{ row.statement_no }}</ElButton>
        </template>
      </ElTableColumn>
      <ElTableColumn label="周期" prop="cycle_code" width="110" />
      <ElTableColumn label="伙伴主体" prop="partner_subject_id" width="90" />
      <ElTableColumn label="类型" width="120">
        <template #default="{ row }">
          {{ labelOf(STATEMENT_KINDS, row.statement_kind) }}
          <ElTag v-if="row.direction === 'RECEIVABLE'" type="danger" size="small">应收</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="明细 / 佣金" width="150" align="right">
        <template #default="{ row }">
          {{ formatCents(row.items_cents) }}
          <div class="ms-sub">佣金 {{ formatCents(row.commission_cents) }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="应付" width="120" align="right">
        <template #default="{ row }">
          <span class="pp-money">{{ formatCents(row.payable_cents) }}</span>
          <div v-if="row.debt_offset_cents" class="ms-sub">抵欠款 {{ formatCents(row.debt_offset_cents) }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="剩余" width="110" align="right">
        <template #default="{ row }">{{ formatCents(row.left_cents) }}</template>
      </ElTableColumn>
      <ElTableColumn label="状态" width="130">
        <template #default="{ row }"><SellerStatusTag :map="STATEMENT_STATUS" :value="row.status" /></template>
      </ElTableColumn>
      <ElTableColumn label="出单" width="110">
        <template #default="{ row }">{{ formatDate(row.created_at) }}</template>
      </ElTableColumn>
    </ElTable>
    <div class="ms-pager">
      <ElPagination v-model:current-page="q.page" :total="total" :page-size="20" layout="total, prev, pager, next" @current-change="load" />
    </div>

    <ElDrawer v-model="detailOpen" :title="`结算单 ${detail?.statement_no ?? ''}`" size="820px">
      <div v-loading="detailLoading" style="min-height: 200px">
        <template v-if="detail">
          <ElDescriptions :column="3" size="small" border>
            <ElDescriptionsItem label="状态"><SellerStatusTag :map="STATEMENT_STATUS" :value="detail.status" /></ElDescriptionsItem>
            <ElDescriptionsItem label="类型">{{ labelOf(STATEMENT_KINDS, detail.statement_kind) }} · {{ detail.direction }}</ElDescriptionsItem>
            <ElDescriptionsItem label="周期 / 伙伴">{{ detail.cycle_code }} / {{ detail.partner_subject_id }}</ElDescriptionsItem>
            <ElDescriptionsItem label="明细合计">{{ formatCents(detail.items_cents) }}</ElDescriptionsItem>
            <ElDescriptionsItem label="平台佣金">{{ formatCents(detail.commission_cents) }}</ElDescriptionsItem>
            <ElDescriptionsItem label="抵欠款">{{ formatCents(detail.debt_offset_cents) }}</ElDescriptionsItem>
            <ElDescriptionsItem label="应付">{{ formatCents(detail.payable_cents) }}</ElDescriptionsItem>
            <ElDescriptionsItem label="转预存款 / 保证金">{{ formatCents(detail.wallet_offset_cents) }}</ElDescriptionsItem>
            <ElDescriptionsItem label="已付 / 剩余">{{ formatCents(detail.paid_cents) }} / {{ formatCents(detail.left_cents) }}</ElDescriptionsItem>
            <ElDescriptionsItem label="需开票">{{ formatCents(detail.invoice_required_cents) }}</ElDescriptionsItem>
            <ElDescriptionsItem label="滚入下期">{{ formatCents(detail.min_payout_carried_cents) }}</ElDescriptionsItem>
            <ElDescriptionsItem label="确认">
              {{ detail.confirmed_at ? formatDateTime(detail.confirmed_at) : `截止 ${formatDateTime(detail.confirm_due_at)}` }}
              <ElTag v-if="detail.auto_confirmed" size="small" type="info">逾期自动确认</ElTag>
            </ElDescriptionsItem>
            <ElDescriptionsItem label="发票" :span="3">
              <template v-if="detail.invoice">
                {{ detail.invoice.invoice_no }} · {{ formatCents(detail.invoice.amount_cents) }}
                <span v-if="detail.invoice.tax_code"> · 税目 {{ detail.invoice.tax_code }}</span>
                <span v-if="detail.invoice.tax_rate_bp !== undefined && detail.invoice.tax_rate_bp !== null"> · 税率 {{ detail.invoice.tax_rate_bp / 100 }}%</span>
                <a v-if="detail.invoice.url" :href="detail.invoice.url" target="_blank" rel="noopener noreferrer"> · 查看</a>
                <span v-if="detail.invoice_verified_at" class="ms-sub"> · 验票于 {{ formatDateTime(detail.invoice_verified_at) }}</span>
              </template>
              <span v-else class="ms-sub">未上传</span>
              <div v-if="detail.invoice_reject_note" class="ms-sub">上次驳回：{{ detail.invoice_reject_note }}</div>
            </ElDescriptionsItem>
            <ElDescriptionsItem v-if="detail.pay_op_no || detail.bank_serial_no" label="付款" :span="3">
              操作单 {{ detail.pay_op_no ?? '—' }} · 流水 {{ detail.bank_serial_no ?? '—' }} · {{ formatDateTime(detail.paid_at) }}
            </ElDescriptionsItem>
          </ElDescriptions>

          <div class="pp-actions">
            <ElButton v-if="['GENERATED', 'PARTIAL_DISPUTED'].includes(detail.status)" @click="doReview">复核</ElButton>
            <template v-if="detail.status === 'INVOICE_SUBMITTED'">
              <ElButton type="primary" @click="verify(true)">验票通过</ElButton>
              <ElButton type="danger" plain @click="verify(false)">驳回发票</ElButton>
            </template>
            <ElButton v-if="detail.status === 'INVOICE_VERIFIED' && detail.left_cents > 0" type="primary" @click="payRequest">发起付款</ElButton>
            <ElButton v-if="detail.status === 'RECEIVABLE_ISSUED'" type="warning" @click="openRcv">确认收到应付平台款</ElButton>
            <ElButton v-if="detail.status === 'PAID'" plain @click="doClose">关闭</ElButton>
          </div>

          <div class="ms-section-title">明细（{{ detail.items?.length ?? 0 }}）</div>
          <ElTable :data="detail.items ?? []" size="small" border max-height="420">
            <ElTableColumn label="明细号" prop="item_no" min-width="140" />
            <ElTableColumn label="类型" width="100">
              <template #default="{ row }">{{ labelOf(SETTLE_ITEM_TYPES, row.item_type) }}</template>
            </ElTableColumn>
            <ElTableColumn label="订单 / 行" min-width="150">
              <template #default="{ row }">
                {{ row.market_order_no ?? row.order_no }} / {{ row.line_no ?? '—' }}
                <span v-if="row.milestone_no" class="ms-sub">里程碑 {{ row.milestone_no }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="基数" width="100" align="right">
              <template #default="{ row }">{{ formatCents(row.basis_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="佣金" width="110" align="right">
              <template #default="{ row }">
                {{ formatCents(row.commission_cents) }}
                <div class="ms-sub">{{ (row.commission_bp / 100).toFixed(2) }}%</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="到手" width="100" align="right">
              <template #default="{ row }">{{ formatCents(row.amount_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="100">
              <template #default="{ row }"><SellerStatusTag :map="SETTLE_ITEM_STATUS" :value="row.status" /></template>
            </ElTableColumn>
            <ElTableColumn label="异议" prop="dispute_reason" min-width="120" show-overflow-tooltip />
          </ElTable>
        </template>
      </div>
    </ElDrawer>

    <ElDialog v-model="rcvOpen" title="确认收到应付平台款（双人）" width="480px">
      <ElForm label-width="96px">
        <ElFormItem label="到账金额" required><MoneyInput v-model="rcv.amount_cents" :min="1" /></ElFormItem>
        <ElFormItem label="银行流水号" required><ElInput v-model="rcv.bank_serial_no" maxlength="64" /></ElFormItem>
        <ElFormItem label="备注"><ElInput v-model="rcv.note" maxlength="255" /></ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="rcvOpen = false">取消</ElButton>
        <ElButton type="primary" @click="submitRcv">发起</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="genOpen" title="生成复核" width="720px">
      <ElAlert
        type="info"
        :closable="false"
        show-icon
        title="先预览：列出每个伙伴本期会出的单和金额（不到起付额的滚入下期）。确认无误再点「确认出单」。每天的 billing:settlement 会自动出单，这里用于补跑。"
      />
      <ElForm label-width="96px" class="mt-12px" inline>
        <ElFormItem label="出单日期"><ElDatePicker v-model="gen.date" type="date" value-format="YYYY-MM-DD" placeholder="默认今天" /></ElFormItem>
        <ElFormItem label="伙伴主体"><ElInputNumber v-model="gen.partner_subject_id" :min="1" :controls="false" placeholder="全部" /></ElFormItem>
        <ElFormItem label="忽略起付额"><ElSwitch v-model="gen.force" /></ElFormItem>
      </ElForm>
      <ElTable v-if="preview" :data="preview.results" size="small" border max-height="320">
        <template #empty><ElEmpty description="本次没有可出单的明细" :image-size="50" /></template>
        <ElTableColumn label="伙伴主体" prop="partner_subject_id" width="100" />
        <ElTableColumn label="类型" width="130">
          <template #default="{ row }">{{ labelOf(STATEMENT_KINDS, row.statement_kind) }}</template>
        </ElTableColumn>
        <ElTableColumn label="周期" prop="cycle_code" width="110" />
        <ElTableColumn label="明细数" prop="items" width="80" />
        <ElTableColumn label="金额" width="120" align="right">
          <template #default="{ row }">{{ formatCents(row.items_cents) }}</template>
        </ElTableColumn>
        <ElTableColumn label="结果" min-width="120">
          <template #default="{ row }">
            <ElTag v-if="row.would_carry" type="info" size="small">不到起付额，滚入下期</ElTag>
            <span v-else class="ms-sub">{{ row.statement_no ?? row.status ?? '将出单' }}</span>
          </template>
        </ElTableColumn>
      </ElTable>
      <template #footer>
        <ElButton @click="genOpen = false">取消</ElButton>
        <ElButton :loading="genLoading" @click="runPreview">预览</ElButton>
        <ElButton type="primary" :loading="genLoading" :disabled="!preview || !preview.results?.length" @click="runGenerate">确认出单</ElButton>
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
