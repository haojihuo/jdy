<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDialog,
  ElDrawer,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElRadio,
  ElRadioGroup,
  ElSelect,
  ElSkeleton,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import {
  INVOICE_STATUS_TONE,
  type InvoiceApplication,
  type InvoiceSource,
  type InvoiceSummary,
  type InvoiceTitle,
  applyInvoice,
  createInvoiceTitle,
  deleteInvoiceTitle,
  downloadInvoiceFile,
  fetchInvoiceApplication,
  fetchInvoiceApplications,
  fetchInvoiceSources,
  fetchInvoiceSummary,
  fetchInvoiceTitles,
  invoiceErrorText,
  rateText,
  setDefaultInvoiceTitle,
  timeText,
  updateInvoiceTitle,
  withdrawInvoice,
  yuan,
} from '@/service/api/billing-invoice';
import { usePlanCenter } from './context';

/**
 * 费用中心 → 发票（H5 2026-12-20）：可开票订单（勾选申请）、开票记录（状态 / 下载 PDF·XML / 撤回）、抬头管理。
 * 开票规则（按消费还是按充值、赠送金开不开、税目税率、最低金额、申请时限、要不要审核）全部来自平台开票配置，
 * 这里只展示；平台没配开票主体时显示「平台开票信息未配置」，不能提交。
 */
defineOptions({ name: 'PlanCenterInvoiceTab' });

const { revision } = usePlanCenter();

const sub = ref<'sources' | 'records' | 'titles'>('sources');
const loading = ref(false);
const error = ref('');
const summary = ref<InvoiceSummary | null>(null);
const sources = ref<InvoiceSource[]>([]);
const titles = ref<InvoiceTitle[]>([]);
const selected = ref<InvoiceSource[]>([]);

const records = ref<InvoiceApplication[]>([]);
const recordTotal = ref(0);
const recordPage = ref(1);
const recordStatus = ref('');

const blocked = computed(() => summary.value?.blocked_reason ?? null);
const selectedTotal = computed(() => selected.value.reduce((s, r) => s + r.remaining_cents, 0));

async function loadAll() {
  loading.value = true;
  error.value = '';
  try {
    const [s, src, t] = await Promise.all([fetchInvoiceSummary(), fetchInvoiceSources(), fetchInvoiceTitles()]);
    summary.value = s;
    sources.value = src;
    titles.value = t;
    selected.value = [];
    await loadRecords();
  } catch (e) {
    error.value = invoiceErrorText(e, '发票信息加载失败，请稍后重试');
  } finally {
    loading.value = false;
  }
}

async function loadRecords() {
  const r = await fetchInvoiceApplications({ status: recordStatus.value || undefined, page: recordPage.value, per_page: 10 });
  records.value = r.items;
  recordTotal.value = r.total;
}

function onSelect(v: InvoiceSource[]) {
  selected.value = v;
}

function selectable(row: InvoiceSource) {
  return !blocked.value && row.remaining_cents > 0 && row.red_needed_cents === 0;
}

function sourceState(row: InvoiceSource): { text: string; tone: 'success' | 'warning' | 'info' | 'danger' } {
  if (row.red_needed_cents > 0) return { text: `开票后有退款，需平台红冲 ${yuan(row.red_needed_cents)}`, tone: 'danger' };
  if (row.remaining_cents > 0) return { text: '可开票', tone: 'success' };
  if (row.in_progress_cents > 0) return { text: '开票中', tone: 'warning' };
  if (row.issued_cents > 0) return { text: '已开票', tone: 'info' };
  return { text: '没有可开金额', tone: 'info' };
}

// ---------------- 申请 ----------------
const applyVisible = ref(false);
const applying = ref(false);
const applyForm = reactive({ title_id: 0, invoice_type: 'digital_normal', email: '', remark: '' });

function openApply() {
  if (selected.value.length === 0) {
    ElMessage.warning('请先勾选要开票的订单');
    return;
  }
  if (titles.value.length === 0) {
    ElMessage.warning('请先在「抬头管理」里添加发票抬头');
    sub.value = 'titles';
    return;
  }
  const def = titles.value.find((t) => t.is_default) ?? titles.value[0];
  applyForm.title_id = def.id;
  applyForm.invoice_type = summary.value?.types[0]?.code ?? 'digital_normal';
  applyForm.email = def.email ?? '';
  applyForm.remark = '';
  applyVisible.value = true;
}

watch(
  () => applyForm.title_id,
  (id) => {
    const t = titles.value.find((x) => x.id === id);
    if (t?.email) applyForm.email = t.email;
  },
);

async function submitApply() {
  applying.value = true;
  try {
    const r = await applyInvoice({
      title_id: applyForm.title_id,
      invoice_type: applyForm.invoice_type,
      source_nos: selected.value.map((s) => s.source_no),
      email: applyForm.email || undefined,
      remark: applyForm.remark || undefined,
    });
    applyVisible.value = false;
    ElMessage.success(r.status === 'SUBMITTED' ? '已提交，等待平台审核' : '已提交，平台开票后会通知你');
    sub.value = 'records';
    await loadAll();
  } catch (e) {
    ElMessage.error(invoiceErrorText(e, '提交失败'));
  } finally {
    applying.value = false;
  }
}

// ---------------- 记录详情 ----------------
const detailVisible = ref(false);
const detail = ref<InvoiceApplication | null>(null);

async function openDetail(row: InvoiceApplication) {
  detailVisible.value = true;
  detail.value = row;
  try {
    detail.value = await fetchInvoiceApplication(row.id);
  } catch (e) {
    ElMessage.error(invoiceErrorText(e, '详情加载失败'));
  }
}

async function onWithdraw(row: InvoiceApplication) {
  try {
    await ElMessageBox.confirm(`撤回开票申请 ${row.application_no}？撤回后额度退回，可以重新申请。`, '撤回申请', { type: 'warning' });
  } catch {
    return;
  }
  try {
    await withdrawInvoice(row.id);
    ElMessage.success('已撤回');
    detailVisible.value = false;
    await loadAll();
  } catch (e) {
    ElMessage.error(invoiceErrorText(e, '撤回失败'));
  }
}

async function onDownload(inv: NonNullable<InvoiceApplication['invoices']>[number], kind: 'pdf' | 'xml') {
  try {
    await downloadInvoiceFile(inv, kind);
  } catch (e) {
    ElMessage.error(invoiceErrorText(e, '下载失败'));
  }
}

// ---------------- 抬头 ----------------
const titleVisible = ref(false);
const titleSaving = ref(false);
const titleForm = reactive<Partial<InvoiceTitle> & { id?: number }>({});

function openTitle(t?: InvoiceTitle) {
  Object.keys(titleForm).forEach((k) => delete (titleForm as Record<string, unknown>)[k]);
  Object.assign(titleForm, t ? { ...t } : { title_type: 'enterprise', name: '', tax_no: '', address: '', phone: '', bank_name: '', bank_account: '', email: '', is_default: titles.value.length === 0 });
  titleVisible.value = true;
}

async function saveTitle() {
  titleSaving.value = true;
  try {
    const body = { ...titleForm };
    delete body.id;
    if (titleForm.id) await updateInvoiceTitle(titleForm.id, body);
    else await createInvoiceTitle(body);
    titleVisible.value = false;
    ElMessage.success('已保存');
    titles.value = await fetchInvoiceTitles();
  } catch (e) {
    ElMessage.error(invoiceErrorText(e, '保存失败'));
  } finally {
    titleSaving.value = false;
  }
}

async function removeTitle(t: InvoiceTitle) {
  try {
    await ElMessageBox.confirm(`删除抬头「${t.name}」？已提交的申请不受影响。`, '删除抬头', { type: 'warning' });
  } catch {
    return;
  }
  try {
    await deleteInvoiceTitle(t.id);
    titles.value = await fetchInvoiceTitles();
  } catch (e) {
    ElMessage.error(invoiceErrorText(e, '删除失败'));
  }
}

async function makeDefault(t: InvoiceTitle) {
  try {
    await setDefaultInvoiceTitle(t.id);
    titles.value = await fetchInvoiceTitles();
  } catch (e) {
    ElMessage.error(invoiceErrorText(e, '设置失败'));
  }
}

watch(revision, () => loadAll());
watch([recordStatus, recordPage], () => loadRecords().catch(() => undefined));
onMounted(loadAll);
</script>

<template>
  <div class="iv">
    <div v-if="loading && !summary" class="iv-card iv-pad"><ElSkeleton :rows="6" animated /></div>
    <ElAlert v-else-if="error && !summary" type="error" :title="error" :closable="false" show-icon />

    <template v-else-if="summary">
      <ElAlert v-if="blocked" class="iv-alert" type="warning" :title="blocked" :closable="false" show-icon />

      <section class="iv-stats">
        <div class="iv-stat"><span>可开票金额</span><b>{{ yuan(summary.totals.available_cents) }}</b></div>
        <div class="iv-stat"><span>开票中</span><b>{{ yuan(summary.totals.in_progress_cents) }}</b></div>
        <div class="iv-stat"><span>已开票</span><b>{{ yuan(summary.totals.issued_cents) }}</b></div>
        <div class="iv-stat" :class="{ 'is-bad': summary.totals.red_needed_cents > 0 }"><span>待红冲（已冻结）</span><b>{{ yuan(summary.totals.red_needed_cents) }}</b></div>
      </section>

      <p class="iv-rule">
        平台规则：{{ summary.basis_label }}<template v-if="summary.basis === 'CONSUME'">（{{ summary.allow_gift ? '含赠送金部分' : '赠送金部分不开票' }}，充值本身不开票）</template>；
        订单支付后 {{ summary.apply_within_days }} 天内可申请<template v-if="summary.min_amount_cents > 0">；单张最低 {{ yuan(summary.min_amount_cents) }}</template>；
        {{ summary.need_review ? '提交后由平台审核' : '提交后直接进入开票' }}。
        <template v-if="summary.seller">开票方：{{ summary.seller.name }}。</template>
        电子发票开好后发站内信，在「开票记录」里下载；{{ summary.email_note }}。
      </p>

      <ElTabs v-model="sub" class="iv-sub">
        <ElTabPane label="可开票订单" name="sources">
          <div class="iv-bar">
            <span>已选 {{ selected.length }} 张，合计 <b>{{ yuan(selectedTotal) }}</b></span>
            <ElButton type="primary" :disabled="!!blocked || selected.length === 0" @click="openApply">申请开票</ElButton>
          </div>
          <ElTable :data="sources" size="small" row-key="source_no" empty-text="最近没有可开票的订单" @selection-change="onSelect">
            <ElTableColumn type="selection" width="40" :selectable="selectable" />
            <ElTableColumn label="单号" min-width="170"><template #default="{ row }"><span class="mono">{{ row.source_no }}</span></template></ElTableColumn>
            <ElTableColumn label="内容" min-width="140"><template #default="{ row }">{{ row.title }}<div class="muted">{{ row.category_label }}</div></template></ElTableColumn>
            <ElTableColumn label="支付时间" width="140"><template #default="{ row }">{{ timeText(row.paid_at) }}</template></ElTableColumn>
            <ElTableColumn label="可开票净额" width="120" align="right">
              <template #default="{ row }">
                {{ yuan(row.net_cents) }}
                <div v-if="row.refunded_cents > 0" class="muted">已扣退款 {{ yuan(row.refunded_cents) }}</div>
                <div v-if="row.partner_cents > 0" class="muted">服务商开票 {{ yuan(row.partner_cents) }}</div>
                <div v-if="row.gift_cents > 0" class="muted">赠送金 {{ yuan(row.gift_cents) }} 不开</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="本次可开" width="110" align="right"><template #default="{ row }"><b>{{ yuan(row.remaining_cents) }}</b></template></ElTableColumn>
            <ElTableColumn label="税目 / 税率" min-width="170"><template #default="{ row }">{{ row.item_name }} · {{ rateText(row.tax_rate_bp) }}</template></ElTableColumn>
            <ElTableColumn label="状态" min-width="130"><template #default="{ row }"><ElTag size="small" :type="sourceState(row).tone">{{ sourceState(row).text }}</ElTag></template></ElTableColumn>
          </ElTable>
        </ElTabPane>

        <ElTabPane label="开票记录" name="records">
          <div class="iv-bar">
            <ElSelect v-model="recordStatus" placeholder="全部状态" clearable style="width: 160px">
              <ElOption label="待审核" value="SUBMITTED" />
              <ElOption label="待开票" value="APPROVED" />
              <ElOption label="已开票" value="ISSUED" />
              <ElOption label="已驳回" value="REJECTED" />
              <ElOption label="已撤回" value="WITHDRAWN" />
              <ElOption label="已红冲" value="RED" />
            </ElSelect>
          </div>
          <ElTable :data="records" size="small" empty-text="还没有开票申请">
            <ElTableColumn label="申请号" min-width="170"><template #default="{ row }"><span class="mono">{{ row.application_no }}</span></template></ElTableColumn>
            <ElTableColumn label="抬头" min-width="140" prop="buyer_name" />
            <ElTableColumn label="类型" width="90" prop="invoice_type_label" />
            <ElTableColumn label="金额" width="110" align="right"><template #default="{ row }">{{ yuan(row.amount_cents) }}</template></ElTableColumn>
            <ElTableColumn label="状态" width="150">
              <template #default="{ row }">
                <ElTag size="small" :type="INVOICE_STATUS_TONE[row.status] ?? 'info'">{{ row.status_label }}</ElTag>
                <div v-if="row.red_needed_cents > 0" class="bad">有退款，待平台红冲</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="提交时间" width="140"><template #default="{ row }">{{ timeText(row.created_at) }}</template></ElTableColumn>
            <ElTableColumn label="操作" width="130" fixed="right">
              <template #default="{ row }">
                <ElButton link type="primary" @click="openDetail(row)">详情</ElButton>
                <ElButton v-if="row.status === 'SUBMITTED' || row.status === 'APPROVED'" link type="danger" @click="onWithdraw(row)">撤回</ElButton>
              </template>
            </ElTableColumn>
          </ElTable>
          <ElPagination v-if="recordTotal > 10" v-model:current-page="recordPage" class="iv-page" layout="prev, pager, next" :page-size="10" :total="recordTotal" />
        </ElTabPane>

        <ElTabPane label="抬头管理" name="titles">
          <div class="iv-bar"><span class="muted">可以添加多个抬头；专票只能开给有税号的企业抬头。</span><ElButton type="primary" @click="openTitle()">添加抬头</ElButton></div>
          <ElEmpty v-if="titles.length === 0" description="还没有发票抬头" />
          <div class="iv-titles">
            <div v-for="t in titles" :key="t.id" class="iv-title" :class="{ 'is-default': t.is_default }">
              <div class="iv-title__head">
                <b>{{ t.name }}</b>
                <ElTag v-if="t.is_default" size="small" type="success">默认</ElTag>
                <ElTag size="small" type="info">{{ t.title_type === 'enterprise' ? '企业' : '个人 / 非企业' }}</ElTag>
              </div>
              <div class="muted">税号：{{ t.tax_no || '—' }}</div>
              <div class="muted">收票邮箱：{{ t.email || '—' }}</div>
              <div class="iv-title__ops">
                <ElButton link type="primary" @click="openTitle(t)">编辑</ElButton>
                <ElButton v-if="!t.is_default" link @click="makeDefault(t)">设为默认</ElButton>
                <ElButton link type="danger" @click="removeTitle(t)">删除</ElButton>
              </div>
            </div>
          </div>
        </ElTabPane>
      </ElTabs>
    </template>

    <ElDialog v-model="applyVisible" title="申请开票" width="520px" append-to-body>
      <ElForm label-width="88px">
        <ElFormItem label="开票金额"><b>{{ yuan(selectedTotal) }}</b><span class="muted">（{{ selected.length }} 张订单合并开一张）</span></ElFormItem>
        <ElFormItem label="发票抬头">
          <ElSelect v-model="applyForm.title_id" style="width: 100%">
            <ElOption v-for="t in titles" :key="t.id" :label="`${t.name}${t.tax_no ? '（' + t.tax_no + '）' : ''}`" :value="t.id" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="发票类型">
          <ElRadioGroup v-model="applyForm.invoice_type">
            <ElRadio v-for="t in summary?.types ?? []" :key="t.code" :value="t.code">{{ t.label }}</ElRadio>
          </ElRadioGroup>
          <div v-if="applyForm.invoice_type === 'digital_special' && summary?.special_requires_cert" class="muted">专票要求企业已完成企业认证。</div>
        </ElFormItem>
        <ElFormItem label="收票邮箱">
          <ElInput v-model="applyForm.email" placeholder="选填" maxlength="120" />
          <div class="muted">{{ summary?.email_note }}</div>
        </ElFormItem>
        <ElFormItem label="备注"><ElInput v-model="applyForm.remark" placeholder="选填，会给平台财务看" maxlength="200" /></ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="applyVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="applying" @click="submitApply">提交申请</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="titleVisible" :title="titleForm.id ? '编辑抬头' : '添加抬头'" width="520px" append-to-body>
      <ElForm label-width="96px">
        <ElFormItem label="抬头类型">
          <ElRadioGroup v-model="titleForm.title_type"><ElRadio value="enterprise">企业</ElRadio><ElRadio value="personal">个人 / 非企业单位</ElRadio></ElRadioGroup>
        </ElFormItem>
        <ElFormItem label="名称" required><ElInput v-model="titleForm.name" maxlength="128" /></ElFormItem>
        <ElFormItem label="纳税人识别号" :required="titleForm.title_type === 'enterprise'"><ElInput v-model="titleForm.tax_no" maxlength="20" placeholder="统一社会信用代码" /></ElFormItem>
        <ElFormItem label="地址"><ElInput v-model="titleForm.address" maxlength="200" placeholder="选填（专票建议填写）" /></ElFormItem>
        <ElFormItem label="电话"><ElInput v-model="titleForm.phone" maxlength="40" placeholder="选填" /></ElFormItem>
        <ElFormItem label="开户银行"><ElInput v-model="titleForm.bank_name" maxlength="100" placeholder="选填" /></ElFormItem>
        <ElFormItem label="银行账号"><ElInput v-model="titleForm.bank_account" maxlength="40" placeholder="选填" /></ElFormItem>
        <ElFormItem label="收票邮箱"><ElInput v-model="titleForm.email" maxlength="120" placeholder="选填" /></ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="titleVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="titleSaving" @click="saveTitle">保存</ElButton>
      </template>
    </ElDialog>

    <ElDrawer v-model="detailVisible" title="开票申请详情" size="560px" append-to-body>
      <template v-if="detail">
        <dl class="iv-dl">
          <div><dt>申请号</dt><dd class="mono">{{ detail.application_no }}</dd></div>
          <div><dt>状态</dt><dd><ElTag size="small" :type="INVOICE_STATUS_TONE[detail.status] ?? 'info'">{{ detail.status_label }}</ElTag></dd></div>
          <div><dt>抬头</dt><dd>{{ detail.buyer_name }}<span v-if="detail.buyer_tax_no" class="muted">（{{ detail.buyer_tax_no }}）</span></dd></div>
          <div><dt>类型</dt><dd>{{ detail.invoice_type_label }}</dd></div>
          <div><dt>价税合计</dt><dd>{{ yuan(detail.amount_cents) }}（税额 {{ yuan(detail.tax_cents) }}）</dd></div>
          <div v-if="detail.reject_reason"><dt>驳回理由</dt><dd class="bad">{{ detail.reject_reason }}</dd></div>
          <div v-if="detail.delivery_note"><dt>交付</dt><dd>{{ detail.delivery_note }}</dd></div>
          <div v-if="detail.red_needed_cents > 0"><dt>退款</dt><dd class="bad">开票后有退款 {{ yuan(detail.red_needed_cents) }}，平台会红冲后再按退款后的金额重开</dd></div>
        </dl>
        <h4 class="iv-h">明细</h4>
        <ElTable :data="detail.items ?? []" size="small">
          <ElTableColumn label="单号" min-width="150"><template #default="{ row }"><span class="mono">{{ row.source_no }}</span></template></ElTableColumn>
          <ElTableColumn label="税目" min-width="150" prop="item_name" />
          <ElTableColumn label="税率" width="70"><template #default="{ row }">{{ rateText(row.tax_rate_bp) }}</template></ElTableColumn>
          <ElTableColumn label="金额" width="100" align="right"><template #default="{ row }">{{ yuan(row.amount_cents) }}</template></ElTableColumn>
        </ElTable>
        <template v-if="(detail.invoices ?? []).length">
          <h4 class="iv-h">发票</h4>
          <div v-for="inv in detail.invoices" :key="inv.id" class="iv-inv">
            <div>
              <ElTag size="small" :type="inv.direction === 'RED' ? 'danger' : 'success'">{{ inv.direction === 'RED' ? '红字发票' : '蓝字发票' }}</ElTag>
              <span class="mono">{{ inv.invoice_no }}</span> · {{ inv.issue_date || '' }} · {{ yuan(inv.total_cents) }}
              <span v-if="inv.status === 'RED_FULL'" class="muted">（已全额红冲）</span>
            </div>
            <div class="iv-inv__ops">
              <ElButton v-if="inv.has_pdf" size="small" @click="onDownload(inv, 'pdf')">下载 PDF</ElButton>
              <ElButton v-if="inv.has_xml" size="small" @click="onDownload(inv, 'xml')">下载 XML</ElButton>
            </div>
          </div>
        </template>
        <div v-if="detail.status === 'SUBMITTED' || detail.status === 'APPROVED'" class="iv-foot"><ElButton type="danger" plain @click="onWithdraw(detail)">撤回申请</ElButton></div>
      </template>
    </ElDrawer>
  </div>
</template>

<style scoped lang="scss">
@use './pc.scss' as *;

.iv-card {
  @include pc-card;
}

.iv-pad {
  padding: 24px;
}

.iv-alert {
  margin-bottom: 14px;
}

.iv-stats {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 12px;
}

.iv-stat {
  @include pc-card;
  padding: 16px 18px;

  span {
    display: block;
    color: var(--el-text-color-secondary);
    font-size: 12px;
  }

  b {
    display: block;
    margin-top: 6px;
    font-size: 20px;
  }

  &.is-bad b {
    color: var(--el-color-danger);
  }
}

.iv-rule {
  margin: 12px 2px 4px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.7;
}

.iv-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 10px;
}

.iv-page {
  margin-top: 12px;
  justify-content: flex-end;
}

.iv-titles {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
  gap: 12px;
}

.iv-title {
  @include pc-card;
  padding: 14px 16px;
  font-size: 13px;

  &.is-default {
    border-color: var(--el-color-success-light-5);
  }

  &__head {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 6px;
  }

  &__ops {
    margin-top: 8px;
  }
}

.iv-dl {
  margin: 0 0 12px;

  div {
    display: flex;
    gap: 12px;
    padding: 6px 0;
    border-bottom: 1px dashed var(--el-border-color-lighter);
  }

  dt {
    width: 72px;
    flex: none;
    color: var(--el-text-color-secondary);
  }

  dd {
    margin: 0;
  }
}

.iv-h {
  margin: 16px 0 8px;
  font-size: 14px;
}

.iv-inv {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 8px 0;
  border-bottom: 1px dashed var(--el-border-color-lighter);
  font-size: 13px;
}

.iv-foot {
  margin-top: 18px;
}

.mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 12px;
}

.muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.bad {
  color: var(--el-color-danger);
  font-size: 12px;
}

@media (max-width: 768px) {
  .iv-stats {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
