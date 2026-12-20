<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDialog,
  ElDivider,
  ElDrawer,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElSwitch,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import {
  INVOICE_STATUS_TONE,
  type InvoiceApplication,
  type InvoiceCheck,
  type InvoiceRecord,
  type InvoiceSettingsValues,
  type InvoiceSettingsView,
  approveInvoice,
  downloadAdminInvoiceFile,
  fetchAdminInvoiceApplication,
  fetchAdminInvoiceApplications,
  fetchInvoiceCounts,
  fetchInvoiceSettings,
  invoiceErrorText,
  issueInvoice,
  rateText,
  redInvoice,
  rejectInvoice,
  saveInvoiceSettings,
  timeText,
  yuan,
} from '@/service/api/billing-invoice';

/**
 * 平台管理 → 财务审核 → 开票（H5 2026-12-20）。
 *   审核台：待审核 → 通过 / 驳回（理由）→ 待开票：财务在电子税务局开好后上传 PDF + XML，系统解析 XML 核对发票号、金额、购方税号、销方税号，不一致拦住；
 *           已开票：下载、手工红冲（全额，登记红票号码 / 红字确认单编号 / 原因，可附红票 XML），额度自动回滚；
 *           「待红冲」：开票后又退了款的申请（这部分额度已冻结）。
 *   开票配置：所有开票规则（开关、方式、开票主体、发票类型、税目税率、口径、最低金额、时限、审核、审核人），只有平台超级管理员能改，改动留审计。
 * 权限以后端为准：平台超管或配置里的开票审核人才能进来；改配置只有平台超管。
 */
defineOptions({ name: 'PlatformInvoiceAdmin' });

const emit = defineEmits<{ counts: [n: number] }>();

const sub = ref<'desk' | 'config'>('desk');
const status = ref('SUBMITTED');
const page = ref(1);
const loading = ref(false);
const denied = ref('');
const rows = ref<InvoiceApplication[]>([]);
const total = ref(0);
const counts = reactive({ submitted: 0, approved: 0, needs_red: 0 });

async function load() {
  loading.value = true;
  try {
    const [r, c] = await Promise.all([fetchAdminInvoiceApplications({ status: status.value || undefined, page: page.value, per_page: 20 }), fetchInvoiceCounts()]);
    rows.value = r.items;
    total.value = r.total;
    Object.assign(counts, c);
    emit('counts', c.submitted + c.approved + c.needs_red);
    denied.value = '';
  } catch (e) {
    denied.value = invoiceErrorText(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

watch([status, page], () => load());

// ---------------- 详情与动作 ----------------
const detailVisible = ref(false);
const detail = ref<InvoiceApplication | null>(null);
const busy = ref(false);
const pdfFile = ref<File | null>(null);
const xmlFile = ref<File | null>(null);
const mismatch = ref<InvoiceCheck[] | null>(null);

async function openDetail(row: InvoiceApplication) {
  detail.value = row;
  pdfFile.value = null;
  xmlFile.value = null;
  mismatch.value = null;
  detailVisible.value = true;
  try {
    detail.value = await fetchAdminInvoiceApplication(row.id);
  } catch (e) {
    ElMessage.error(invoiceErrorText(e, '详情加载失败'));
  }
}

async function refreshDetail() {
  if (detail.value) detail.value = await fetchAdminInvoiceApplication(detail.value.id);
  await load();
}

async function onApprove() {
  if (!detail.value) return;
  busy.value = true;
  try {
    await approveInvoice(detail.value.id);
    ElMessage.success('已审核通过，请开票后上传');
    await refreshDetail();
  } catch (e) {
    ElMessage.error(invoiceErrorText(e, '操作失败'));
  } finally {
    busy.value = false;
  }
}

async function onReject() {
  if (!detail.value) return;
  let reason = '';
  try {
    const { value } = await ElMessageBox.prompt('驳回理由会通知企业，并记入审计日志', '驳回开票申请', {
      confirmButtonText: '驳回',
      inputType: 'textarea',
      inputValidator: (v: string) => (v && v.trim().length > 0) || '请填写驳回理由',
    });
    reason = String(value).trim();
  } catch {
    return;
  }
  busy.value = true;
  try {
    await rejectInvoice(detail.value.id, reason);
    ElMessage.success('已驳回，额度已退回企业');
    await refreshDetail();
  } catch (e) {
    ElMessage.error(invoiceErrorText(e, '操作失败'));
  } finally {
    busy.value = false;
  }
}

function pick(e: Event, kind: 'pdf' | 'xml') {
  const f = (e.target as HTMLInputElement).files?.[0] ?? null;
  if (kind === 'pdf') pdfFile.value = f;
  else xmlFile.value = f;
  mismatch.value = null;
}

async function onIssue() {
  if (!detail.value || !pdfFile.value || !xmlFile.value) {
    ElMessage.warning('请同时选择发票 PDF 和 XML');
    return;
  }
  busy.value = true;
  mismatch.value = null;
  try {
    await issueInvoice(detail.value.id, pdfFile.value, xmlFile.value);
    ElMessage.success('发票已登记，已通知企业下载');
    await refreshDetail();
  } catch (e) {
    const checks = (e as { data?: { checks?: InvoiceCheck[] } }).data?.checks;
    if (checks) mismatch.value = checks;
    ElMessage.error(invoiceErrorText(e, '上传失败'));
  } finally {
    busy.value = false;
  }
}

async function onDownload(inv: InvoiceRecord, kind: 'pdf' | 'xml') {
  try {
    await downloadAdminInvoiceFile(inv, kind);
  } catch (e) {
    ElMessage.error(invoiceErrorText(e, '下载失败'));
  }
}

// 红冲
const redVisible = ref(false);
const redTarget = ref<InvoiceRecord | null>(null);
const redForm = reactive({ red_invoice_no: '', red_confirm_no: '', reason: '' });
const redXml = ref<File | null>(null);

function openRed(inv: InvoiceRecord) {
  redTarget.value = inv;
  redForm.red_invoice_no = '';
  redForm.red_confirm_no = '';
  redForm.reason = detail.value && detail.value.red_needed_cents > 0 ? '订单退款，全额红冲' : '';
  redXml.value = null;
  redVisible.value = true;
}

async function submitRed() {
  if (!redTarget.value) return;
  busy.value = true;
  try {
    await redInvoice(redTarget.value.id, { ...redForm }, redXml.value);
    redVisible.value = false;
    ElMessage.success('已红冲，额度已回滚给企业');
    await refreshDetail();
  } catch (e) {
    ElMessage.error(invoiceErrorText(e, '红冲失败'));
  } finally {
    busy.value = false;
  }
}

// ---------------- 配置 ----------------
const cfg = ref<InvoiceSettingsView | null>(null);
const form = ref<InvoiceSettingsValues | null>(null);
const reviewerText = ref('');
const saving = ref(false);
const cfgError = ref('');

async function loadConfig() {
  try {
    cfg.value = await fetchInvoiceSettings();
    form.value = JSON.parse(JSON.stringify(cfg.value.values));
    reviewerText.value = (cfg.value.values.reviewer_user_ids ?? []).join(', ');
    cfgError.value = '';
  } catch (e) {
    cfgError.value = invoiceErrorText(e, '配置加载失败');
  }
}

const minYuan = computed({
  get: () => (form.value ? form.value.min_amount_cents / 100 : 0),
  set: (v: number) => {
    if (form.value) form.value.min_amount_cents = Math.round(Number(v || 0) * 100);
  },
});

function ratePct(cat: string) {
  return form.value ? form.value.tax_map[cat].rate_bp / 100 : 0;
}

function setRatePct(cat: string, v: number | undefined) {
  if (form.value) form.value.tax_map[cat].rate_bp = Math.round(Number(v ?? 0) * 100);
}

async function saveConfig() {
  if (!cfg.value || !form.value) return;
  const ids = reviewerText.value
    .split(/[,，\s]+/)
    .map((s) => s.trim())
    .filter(Boolean)
    .map(Number);
  if (ids.some((n) => !Number.isInteger(n) || n <= 0)) {
    ElMessage.warning('开票审核人请填用户编号，多个用逗号隔开');
    return;
  }
  form.value.reviewer_user_ids = ids;
  saving.value = true;
  try {
    cfg.value = await saveInvoiceSettings(cfg.value.version, form.value);
    form.value = JSON.parse(JSON.stringify(cfg.value.values));
    ElMessage.success('开票配置已保存（已记入审计日志）');
  } catch (e) {
    ElMessage.error(invoiceErrorText(e, '保存失败'));
  } finally {
    saving.value = false;
  }
}

watch(sub, (v) => {
  if (v === 'config' && !cfg.value) loadConfig();
});

onMounted(load);
</script>

<template>
  <div class="ia">
    <ElTabs v-model="sub">
      <ElTabPane label="审核台" name="desk">
        <ElAlert v-if="denied" type="warning" :title="denied" :closable="false" show-icon class="ia-gap" />
        <template v-else>
          <div class="ia-bar">
            <ElRadioGroup v-model="status" @change="page = 1">
              <ElRadioButton value="SUBMITTED">待审核（{{ counts.submitted }}）</ElRadioButton>
              <ElRadioButton value="APPROVED">待开票（{{ counts.approved }}）</ElRadioButton>
              <ElRadioButton value="NEEDS_RED">待红冲（{{ counts.needs_red }}）</ElRadioButton>
              <ElRadioButton value="ISSUED">已开票</ElRadioButton>
              <ElRadioButton value="REJECTED">已驳回</ElRadioButton>
              <ElRadioButton value="RED">已红冲</ElRadioButton>
              <ElRadioButton value="">全部</ElRadioButton>
            </ElRadioGroup>
            <ElButton :loading="loading" @click="load">刷新</ElButton>
          </div>
          <ElTable v-loading="loading" :data="rows" border stripe size="small" empty-text="暂无申请">
            <ElTableColumn label="申请号" min-width="170"><template #default="{ row }"><span class="mono">{{ row.application_no }}</span></template></ElTableColumn>
            <ElTableColumn label="企业" width="80" prop="company_id" />
            <ElTableColumn label="抬头 / 税号" min-width="180">
              <template #default="{ row }">{{ row.buyer_name }}<div class="muted">{{ row.buyer_tax_no || '无税号' }}</div></template>
            </ElTableColumn>
            <ElTableColumn label="类型" width="90" prop="invoice_type_label" />
            <ElTableColumn label="价税合计" width="110" align="right"><template #default="{ row }">{{ yuan(row.amount_cents) }}</template></ElTableColumn>
            <ElTableColumn label="状态" width="150">
              <template #default="{ row }">
                <ElTag size="small" :type="INVOICE_STATUS_TONE[row.status] ?? 'info'">{{ row.status_label }}</ElTag>
                <div v-if="row.red_needed_cents > 0" class="bad">退款待红冲 {{ yuan(row.red_needed_cents) }}</div>
                <div v-if="row.issue_note" class="warn">{{ row.issue_note }}</div>
                <div v-if="row.cert_status === 'unknown' && row.invoice_type === 'digital_special'" class="warn">认证状态未核实</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="来源" width="80"><template #default="{ row }">{{ row.source === 'MARKET' ? '应用市场' : '费用中心' }}</template></ElTableColumn>
            <ElTableColumn label="提交时间" width="140"><template #default="{ row }">{{ timeText(row.created_at) }}</template></ElTableColumn>
            <ElTableColumn label="操作" width="80" fixed="right"><template #default="{ row }"><ElButton link type="primary" @click="openDetail(row)">处理</ElButton></template></ElTableColumn>
          </ElTable>
          <ElPagination v-if="total > 20" v-model:current-page="page" class="ia-page" layout="total, prev, pager, next" :page-size="20" :total="total" />
        </template>
      </ElTabPane>

      <ElTabPane label="开票配置" name="config">
        <ElAlert v-if="cfgError" type="warning" :title="cfgError" :closable="false" show-icon />
        <ElForm v-else-if="form && cfg" label-width="150px" class="ia-form">
          <ElAlert type="info" :closable="false" show-icon class="ia-gap">
            <template #title>
              所有开票规则都在这里改，保存后立刻生效、留审计；只有平台超级管理员能保存。
              <span v-if="cfg.updated_at">上次保存：{{ timeText(cfg.updated_at) }}{{ cfg.updated_by_name ? ' · ' + cfg.updated_by_name : '' }}</span>
              <span v-else>当前全部是默认值，还没保存过。</span>
            </template>
          </ElAlert>

          <ElDivider content-position="left">开关与方式</ElDivider>
          <ElFormItem label="开票功能"><ElSwitch v-model="form.enabled" active-text="开" inactive-text="关" /></ElFormItem>
          <ElFormItem label="开票方式">
            <ElRadioGroup v-model="form.issue_mode"><ElRadioButton value="manual">人工开票</ElRadioButton><ElRadioButton value="auto">自动开票</ElRadioButton></ElRadioGroup>
          </ElFormItem>
          <ElFormItem v-if="form.issue_mode === 'auto'" label="自动开票服务商">
            <ElSelect v-model="form.auto_provider" placeholder="未选" clearable style="width: 220px">
              <ElOption v-for="p in cfg.providers" :key="p.code" :label="`${p.label}${p.ready ? '' : '（未接入）'}`" :value="p.code" />
            </ElSelect>
            <div class="muted">服务商还没接入时，申请会自动转人工开票，并在审核台提示。</div>
          </ElFormItem>

          <ElDivider content-position="left">开票主体（平台公司，销售方）</ElDivider>
          <ElFormItem label="名称" required><ElInput v-model="form.seller.name" maxlength="128" placeholder="没填时企业端显示「平台开票信息未配置」，不能提交" /></ElFormItem>
          <ElFormItem label="纳税人识别号" required><ElInput v-model="form.seller.tax_no" maxlength="20" /></ElFormItem>
          <ElFormItem label="纳税人类型">
            <ElSelect v-model="form.seller.taxpayer_type" placeholder="未选" clearable style="width: 220px">
              <ElOption label="一般纳税人" value="general" /><ElOption label="小规模纳税人" value="small" />
            </ElSelect>
          </ElFormItem>
          <ElFormItem label="地址、电话"><ElInput v-model="form.seller.address_phone" maxlength="200" /></ElFormItem>
          <ElFormItem label="开户行及账号"><ElInput v-model="form.seller.bank_account" maxlength="200" /></ElFormItem>

          <ElDivider content-position="left">发票类型</ElDivider>
          <ElFormItem label="数电普票"><ElSwitch v-model="form.types.digital_normal" /></ElFormItem>
          <ElFormItem label="数电专票"><ElSwitch v-model="form.types.digital_special" /></ElFormItem>
          <ElFormItem label="专票要求企业已认证"><ElSwitch v-model="form.special_requires_cert" /></ElFormItem>
          <ElFormItem label="未认证企业可开普票"><ElSwitch v-model="form.uncertified_normal_allowed" /></ElFormItem>

          <ElDivider content-position="left">税目与税率（按商品类型）</ElDivider>
          <ElFormItem v-for="(label, cat) in cfg.categories" :key="cat" :label="label">
            <div class="ia-tax">
              <ElInput v-model="form.tax_map[cat].item_name" maxlength="100" />
              <ElInputNumber :model-value="ratePct(String(cat))" :min="0" :max="17" :step="1" :precision="2" controls-position="right" @update:model-value="(v: number | undefined) => setRatePct(String(cat), v)" />
              <span>%</span>
            </div>
          </ElFormItem>

          <ElDivider content-position="left">可开票口径</ElDivider>
          <ElFormItem label="充值时可开票">
            <ElSwitch v-model="form.allow_recharge" />
            <div class="muted">关 = 按实际消费开（默认）；开 = 改为按充值开，消费不再开。两种口径互斥：已按一种开过票的企业，要先红冲才能按另一种开。按充值开只能开普票。</div>
          </ElFormItem>
          <ElFormItem label="赠送金可开票">
            <ElSwitch v-model="form.allow_gift" />
            <div class="muted">只在按消费开时有效。赠送金没有收钱，按规定一般不开票，默认关。</div>
          </ElFormItem>

          <ElDivider content-position="left">其他规则</ElDivider>
          <ElFormItem label="单张最低金额（元）">
            <ElInputNumber v-model="minYuan" :min="0" :precision="2" :step="10" controls-position="right" />
            <span class="muted">　0 = 不限</span>
          </ElFormItem>
          <ElFormItem label="开票申请时限（天）">
            <ElInputNumber v-model="form.apply_within_days" :min="1" :max="3650" controls-position="right" />
            <span class="muted">　订单支付 / 充值入账后多少天内可申请</span>
          </ElFormItem>
          <ElFormItem label="申请需要审核"><ElSwitch v-model="form.need_review" /><span class="muted">　关 = 提交后直接进入「待开票」</span></ElFormItem>
          <ElFormItem label="开票审核人">
            <ElInput v-model="reviewerText" placeholder="平台账号的用户编号，多个用逗号隔开；平台超级管理员不用填" />
            <div class="muted">这些人能审核、上传、红冲；有新申请时会收到站内信。</div>
          </ElFormItem>
          <ElFormItem>
            <ElButton type="primary" :loading="saving" @click="saveConfig">保存配置</ElButton>
            <ElButton @click="loadConfig">放弃修改</ElButton>
          </ElFormItem>
        </ElForm>
      </ElTabPane>
    </ElTabs>

    <ElDrawer v-model="detailVisible" title="开票申请" size="640px" append-to-body>
      <template v-if="detail">
        <dl class="ia-dl">
          <div><dt>申请号</dt><dd class="mono">{{ detail.application_no }}</dd></div>
          <div><dt>状态</dt><dd><ElTag size="small" :type="INVOICE_STATUS_TONE[detail.status] ?? 'info'">{{ detail.status_label }}</ElTag></dd></div>
          <div><dt>企业</dt><dd>{{ detail.company_id }}（{{ detail.source === 'MARKET' ? '应用市场代申请' : '费用中心' }}）</dd></div>
          <div><dt>口径</dt><dd>{{ detail.basis === 'RECHARGE' ? '按充值' : '按消费' }}</dd></div>
          <div><dt>购方</dt><dd>{{ detail.buyer_name }}<span class="muted">（{{ detail.buyer_tax_no || '无税号' }}）</span></dd></div>
          <div v-if="detail.title_snapshot"><dt>购方信息</dt><dd class="muted">{{ detail.title_snapshot.address || '' }} {{ detail.title_snapshot.phone || '' }} {{ detail.title_snapshot.bank_name || '' }} {{ detail.title_snapshot.bank_account || '' }}</dd></div>
          <div><dt>类型</dt><dd>{{ detail.invoice_type_label }}<span v-if="detail.cert_status" class="muted">（企业认证：{{ { certified: '已认证', uncertified: '未认证', unknown: '未核实' }[detail.cert_status] ?? detail.cert_status }}）</span></dd></div>
          <div><dt>价税合计</dt><dd><b>{{ yuan(detail.amount_cents) }}</b>（税额 {{ yuan(detail.tax_cents) }}）</dd></div>
          <div v-if="detail.email"><dt>收票邮箱</dt><dd>{{ detail.email }}</dd></div>
          <div v-if="detail.remark"><dt>备注</dt><dd>{{ detail.remark }}</dd></div>
          <div v-if="detail.issue_note"><dt>开票方式</dt><dd class="warn">{{ detail.issue_note }}</dd></div>
          <div v-if="detail.reject_reason"><dt>驳回理由</dt><dd class="bad">{{ detail.reject_reason }}</dd></div>
          <div v-if="detail.delivery_note"><dt>交付</dt><dd>{{ detail.delivery_note }}</dd></div>
        </dl>
        <ElAlert v-if="detail.red_needed_cents > 0" type="error" :closable="false" show-icon class="ia-gap" :title="`这张票开出后订单发生了退款 ${yuan(detail.red_needed_cents)}，需要红冲（这部分额度已冻结）。红冲后企业可按退款后的金额重新申请。`" />

        <h4 class="ia-h">开票明细</h4>
        <ElTable :data="detail.items ?? []" size="small" border>
          <ElTableColumn label="单号" min-width="160"><template #default="{ row }"><span class="mono">{{ row.source_no }}</span></template></ElTableColumn>
          <ElTableColumn label="类别" width="110" prop="category_label" />
          <ElTableColumn label="税目" min-width="160" prop="item_name" />
          <ElTableColumn label="税率" width="70"><template #default="{ row }">{{ rateText(row.tax_rate_bp) }}</template></ElTableColumn>
          <ElTableColumn label="金额" width="100" align="right"><template #default="{ row }">{{ yuan(row.amount_cents) }}</template></ElTableColumn>
        </ElTable>

        <div v-if="detail.status === 'SUBMITTED'" class="ia-ops">
          <ElButton type="primary" :loading="busy" @click="onApprove">审核通过</ElButton>
          <ElButton type="danger" plain :disabled="busy" @click="onReject">驳回</ElButton>
        </div>

        <template v-if="detail.status === 'APPROVED'">
          <h4 class="ia-h">上传发票（在电子税务局开好后）</h4>
          <div class="ia-upload">
            <label>发票 PDF <input type="file" accept="application/pdf,.pdf" @change="pick($event, 'pdf')" /></label>
            <label>发票 XML <input type="file" accept=".xml,text/xml,application/xml" @change="pick($event, 'xml')" /></label>
          </div>
          <p class="muted">系统会解析 XML，核对发票号码（20 位）、价税合计、购方税号和销方税号，任何一项对不上都不会保存。</p>
          <ElTable v-if="mismatch" :data="mismatch" size="small" border class="ia-gap">
            <ElTableColumn label="核对项" prop="label" width="160" />
            <ElTableColumn label="申请里" prop="expected" />
            <ElTableColumn label="XML 里" prop="actual" />
            <ElTableColumn label="结果" width="80"><template #default="{ row }"><ElTag size="small" :type="row.ok ? 'success' : 'danger'">{{ row.ok ? '一致' : '不一致' }}</ElTag></template></ElTableColumn>
          </ElTable>
          <div class="ia-ops">
            <ElButton type="primary" :loading="busy" @click="onIssue">核对并登记</ElButton>
            <ElButton type="danger" plain :disabled="busy" @click="onReject">驳回</ElButton>
          </div>
        </template>

        <template v-if="(detail.invoices ?? []).length">
          <h4 class="ia-h">发票</h4>
          <div v-for="inv in detail.invoices" :key="inv.id" class="ia-inv">
            <div>
              <ElTag size="small" :type="inv.direction === 'RED' ? 'danger' : 'success'">{{ inv.direction === 'RED' ? '红字' : '蓝字' }}</ElTag>
              <span class="mono">{{ inv.invoice_no }}</span> · {{ inv.issue_date || '' }} · {{ yuan(inv.total_cents) }}
              <span v-if="inv.status === 'RED_FULL'" class="muted">（已全额红冲：{{ inv.red_reason }}）</span>
              <span v-if="inv.red_confirm_no" class="muted">（确认单 {{ inv.red_confirm_no }}）</span>
              <ElTag v-if="inv.verify?.test_marker" size="small" type="warning">XML 里标了「测试」</ElTag>
            </div>
            <div>
              <ElButton v-if="inv.has_pdf" size="small" @click="onDownload(inv, 'pdf')">PDF</ElButton>
              <ElButton v-if="inv.has_xml" size="small" @click="onDownload(inv, 'xml')">XML</ElButton>
              <ElButton v-if="inv.direction === 'BLUE' && inv.status === 'ISSUED'" size="small" type="danger" plain @click="openRed(inv)">红冲</ElButton>
            </div>
          </div>
        </template>
      </template>
    </ElDrawer>

    <ElDialog v-model="redVisible" title="全额红冲" width="520px" append-to-body>
      <ElAlert type="warning" :closable="false" show-icon class="ia-gap" title="先在电子税务局开好红字发票，再在这里登记。登记后原票标「已全额红冲」，企业的开票额度回滚。" />
      <ElForm label-width="110px">
        <ElFormItem label="原发票">{{ redTarget?.invoice_no }} · {{ yuan(redTarget?.total_cents) }}</ElFormItem>
        <ElFormItem label="红票号码" required><ElInput v-model="redForm.red_invoice_no" maxlength="20" placeholder="20 位；附了红票 XML 可以不填" /></ElFormItem>
        <ElFormItem label="红字确认单编号"><ElInput v-model="redForm.red_confirm_no" maxlength="64" placeholder="选填" /></ElFormItem>
        <ElFormItem label="红冲原因" required><ElInput v-model="redForm.reason" maxlength="255" type="textarea" /></ElFormItem>
        <ElFormItem label="红票 XML"><input type="file" accept=".xml,text/xml,application/xml" @change="redXml = ($event.target as HTMLInputElement).files?.[0] ?? null" /></ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="redVisible = false">取消</ElButton>
        <ElButton type="danger" :loading="busy" @click="submitRed">确认红冲</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
.ia-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  margin-bottom: 12px;
}

.ia-gap {
  margin-bottom: 12px;
}

.ia-page {
  margin-top: 12px;
  justify-content: flex-end;
}

.ia-form {
  max-width: 860px;
}

.ia-tax {
  display: flex;
  align-items: center;
  gap: 8px;
  width: 100%;

  .el-input {
    flex: 1;
  }
}

.ia-dl {
  margin: 0 0 12px;

  div {
    display: flex;
    gap: 12px;
    padding: 6px 0;
    border-bottom: 1px dashed var(--el-border-color-lighter);
  }

  dt {
    width: 76px;
    flex: none;
    color: var(--el-text-color-secondary);
  }

  dd {
    margin: 0;
  }
}

.ia-h {
  margin: 18px 0 8px;
  font-size: 14px;
}

.ia-ops {
  display: flex;
  gap: 10px;
  margin-top: 14px;
}

.ia-upload {
  display: flex;
  flex-direction: column;
  gap: 8px;
  font-size: 13px;
}

.ia-inv {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 8px 0;
  border-bottom: 1px dashed var(--el-border-color-lighter);
  font-size: 13px;
}

.mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 12px;
}

.muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.warn {
  color: var(--el-color-warning);
  font-size: 12px;
}

.bad {
  color: var(--el-color-danger);
  font-size: 12px;
}
</style>
