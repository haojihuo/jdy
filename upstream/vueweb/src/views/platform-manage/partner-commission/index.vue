<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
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
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElSkeleton,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { handlePartnerError } from '@/components/partner';
import type {
  CommissionDebt,
  CommissionItem,
  CommissionRule,
  CommissionRuleChange,
  CommissionRuleSet,
  CommissionSource,
  CommissionStatement,
  RevenueType,
} from '@/service/api/partner-commission';
import {
  ITEM_STATUS,
  REVENUE_TYPES,
  SKIP_REASONS,
  SOURCE_STATUS,
  STATEMENT_STATUS,
  TIERS,
  approveAdminCommissionRuleChange,
  approveAdminCommissionStatement,
  bpText,
  fetchAdminCommissionDebts,
  fetchAdminCommissionItems,
  fetchAdminCommissionRuleVersion,
  fetchAdminCommissionRules,
  fetchAdminCommissionSources,
  fetchAdminCommissionStatement,
  fetchAdminCommissionStatements,
  fetchAdminCommissionSummary,
  fmtTime,
  generateAdminCommissionStatements,
  rejectAdminCommissionRuleChange,
  rejectAdminCommissionStatement,
  retryAdminCommissionSource,
  saveAdminCommissionRules,
  yuan,
} from '@/service/api/partner-commission';

/**
 * 平台：推广佣金（服务商体系 V2 · N2；契约 product/20 V1–V3、V6）。
 *   月度账单：每月 1 号自动出上月账单（只含冷静期满的明细）；初审 → 另一位管理员复核，复核通过即入伙伴「推广收益」钱包；可驳回（明细退回下期）
 *   佣金明细：每笔推荐企业付款的计提快照（等级、比例、规则版本、基数 = 实付现金），退款冲销 / 追偿
 *   计提来源：每笔付款的处理结果（不计提的原因、查归属失败可重试）
 *   分成规则：收入类型 × 合作等级的比例；修改要双审：提交 → 另一位平台管理员复核通过才生成新版本（待审期间旧版本照常生效），
 *            只影响之后的付款，已计提的不变；每条比例有上限，同一类型等级越高比例不得更低
 *   欠款：已结算后退款追回、账单不够抵的部分，下期先抵
 */
defineOptions({ name: 'PlatformManagePartnerCommission' });

const tab = ref('statements');

const summary = ref<Awaited<ReturnType<typeof fetchAdminCommissionSummary>> | null>(null);
async function loadSummary() {
  try {
    summary.value = await fetchAdminCommissionSummary();
  } catch (e) {
    handlePartnerError(e, '汇总加载失败', { silent: true });
  }
}

// ------------------------------------------------------------------ 月度账单
const sq = reactive({ status: '', period: '', subject_id: '', page: 1, page_size: 20 });
const statements = ref<CommissionStatement[]>([]);
const stotal = ref(0);
const sloading = ref(false);

async function loadStatements() {
  sloading.value = true;
  try {
    const d = await fetchAdminCommissionStatements({ ...sq });
    statements.value = d.items;
    stotal.value = d.total;
  } catch (e) {
    handlePartnerError(e, '账单加载失败');
  } finally {
    sloading.value = false;
  }
}

const genOpen = ref(false);
const genPeriod = ref('');
const genBusy = ref(false);
function lastPeriod(): string {
  const d = new Date();
  d.setDate(1);
  d.setMonth(d.getMonth() - 1);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
}
function openGenerate() {
  genPeriod.value = lastPeriod();
  genOpen.value = true;
}
async function doGenerate(dry: boolean) {
  genBusy.value = true;
  try {
    const r = await generateAdminCommissionStatements({ period: genPeriod.value, dry_run: dry });
    if (dry) {
      const net = r.statements.reduce((s, x) => s + Number((x as unknown as { net_cents: number }).net_cents ?? 0), 0);
      ElMessage.info(`预览：${r.statements.length} 个伙伴可出账，净额合计 ${yuan(net)}；已出过的 ${r.skipped} 个`);
    } else {
      ElMessage.success(`已出 ${r.generated} 张账单（已存在跳过 ${r.skipped} 张）`);
      genOpen.value = false;
      loadStatements();
      loadSummary();
    }
  } catch (e) {
    handlePartnerError(e, '出账失败');
  } finally {
    genBusy.value = false;
  }
}

const detailOpen = ref(false);
const detail = ref<CommissionStatement | null>(null);
async function openStatement(id: number) {
  detailOpen.value = true;
  detail.value = null;
  try {
    detail.value = await fetchAdminCommissionStatement(id);
  } catch (e) {
    handlePartnerError(e, '账单加载失败');
    detailOpen.value = false;
  }
}

async function approve(row: CommissionStatement) {
  const second = row.status === 'FIRST_APPROVED';
  try {
    const { value } = await ElMessageBox.prompt(
      second
        ? `复核通过后，${yuan(row.payable_cents)} 将入伙伴（主体 ${row.subject_id}）的「推广收益」钱包${row.debt_offset_cents ? `（先抵欠款 ${yuan(row.debt_offset_cents)}）` : ''}。复核人不能是初审人。`
        : `初审 ${row.period} 账单（伙伴主体 ${row.subject_id}，净额 ${yuan(row.net_cents)}）。初审后需另一位管理员复核才入账。`,
      second ? '复核入账' : '初审',
      { inputPlaceholder: '备注（可选）', confirmButtonText: second ? '复核并入账' : '初审通过', cancelButtonText: '取消' },
    );
    const r = await approveAdminCommissionStatement(row.id, value || undefined);
    ElMessage.success(r.status === 'CREDITED' ? '已入账' : '初审通过，等待另一位管理员复核');
    loadStatements();
    loadSummary();
    if (detailOpen.value && detail.value?.id === row.id) openStatement(row.id);
  } catch (e) {
    if (e === 'cancel' || e === 'close') return;
    handlePartnerError(e, '审核失败');
  }
}

async function reject(row: CommissionStatement) {
  try {
    const { value } = await ElMessageBox.prompt('驳回后账单作废，明细退回「待出账」，下次出账再进。请写明原因：', '驳回账单', {
      inputValidator: (v: string) => (v && v.trim() ? true : '请填写原因'),
      confirmButtonText: '驳回',
      cancelButtonText: '取消',
    });
    await rejectAdminCommissionStatement(row.id, value);
    ElMessage.success('已驳回');
    loadStatements();
    loadSummary();
  } catch (e) {
    if (e === 'cancel' || e === 'close') return;
    handlePartnerError(e, '驳回失败');
  }
}

// ------------------------------------------------------------------ 佣金明细
const iq = reactive({ subject_id: '', company_id: '', status: '', revenue_type: '', order_no: '', page: 1, page_size: 20 });
const items = ref<CommissionItem[]>([]);
const itotal = ref(0);
const isum = ref(0);
const iloading = ref(false);
async function loadItems() {
  iloading.value = true;
  try {
    const d = await fetchAdminCommissionItems({ ...iq });
    items.value = d.items;
    itotal.value = d.total;
    isum.value = d.sum_cents ?? 0;
  } catch (e) {
    handlePartnerError(e, '明细加载失败');
  } finally {
    iloading.value = false;
  }
}

// ------------------------------------------------------------------ 计提来源
const cq = reactive({ status: '', company_id: '', order_no: '', page: 1, page_size: 20 });
const sources = ref<CommissionSource[]>([]);
const ctotal = ref(0);
const cloading = ref(false);
async function loadSources() {
  cloading.value = true;
  try {
    const d = await fetchAdminCommissionSources({ ...cq });
    sources.value = d.items;
    ctotal.value = d.total;
  } catch (e) {
    handlePartnerError(e, '来源加载失败');
  } finally {
    cloading.value = false;
  }
}
async function retry(row: CommissionSource) {
  try {
    const r = await retryAdminCommissionSource(row.id);
    ElMessage.success(`重试结果：${r.result}`);
    loadSources();
  } catch (e) {
    handlePartnerError(e, '重试失败');
  }
}

// ------------------------------------------------------------------ 分成规则
const TIER_CODES = ['BASIC', 'GROWTH', 'CORE', 'STRATEGIC'];
const TIER_NAMES: Record<string, string> = { BASIC: '基础', GROWTH: '成长', CORE: '核心', STRATEGIC: '战略' };
interface RuleRow {
  type: RevenueType;
  mode: 'tier' | 'all';
  all: number;
  tiers: Record<string, number>;
  extra: CommissionRule[];
}
const ruleSet = ref<CommissionRuleSet | null>(null);
const ruleRows = ref<RuleRow[]>([]);
const ruleNote = ref('');
const ruleSaving = ref(false);
const viewingVersion = ref<number | null>(null);

function toRows(set: CommissionRuleSet): RuleRow[] {
  return (Object.keys(REVENUE_TYPES) as RevenueType[]).map((type) => {
    const rs = set.rules.filter((r) => r.revenue_type === type);
    const star = rs.find((r) => r.tier_code === '*');
    const tiers: Record<string, number> = {};
    TIER_CODES.forEach((c) => {
      const hit = rs.find((r) => r.tier_code === c);
      tiers[c] = (hit?.rate_bp ?? star?.rate_bp ?? 0) / 100;
    });
    const hasTier = rs.some((r) => TIER_CODES.includes(r.tier_code));
    return {
      type,
      mode: star && !hasTier ? 'all' : 'tier',
      all: (star?.rate_bp ?? 0) / 100,
      tiers,
      extra: rs.filter((r) => r.tier_code !== '*' && !TIER_CODES.includes(r.tier_code)),
    };
  });
}

async function loadRules() {
  try {
    const s = await fetchAdminCommissionRules();
    ruleSet.value = s;
    ruleRows.value = toRows(s);
    viewingVersion.value = null;
  } catch (e) {
    handlePartnerError(e, '规则加载失败');
  }
}

async function viewVersion(v: number) {
  try {
    const s = await fetchAdminCommissionRuleVersion(v);
    ruleRows.value = toRows(s);
    viewingVersion.value = v;
  } catch (e) {
    handlePartnerError(e, '版本加载失败');
  }
}

const readonlyRules = computed(() => viewingVersion.value !== null && viewingVersion.value !== ruleSet.value?.version);

const maxRatePct = computed(() => (ruleSet.value?.max_rate_bp ?? 5000) / 100);
const pendingChange = computed<CommissionRuleChange | null>(() => ruleSet.value?.pending_change ?? null);
const ruleReviewing = ref(false);

function tierLabel(code: string): string {
  return code === '*' ? '所有等级' : TIERS[code] || code;
}
function bpOrDash(bp: number | null): string {
  return bp === null ? '（删除）' : bpText(bp);
}

/** 前端先做一遍上限和「等级越高比例不得更低」的检查（后端会再校验） */
function checkRules(rules: CommissionRule[]): string | null {
  const max = ruleSet.value?.max_rate_bp ?? 5000;
  const over = rules.find((r) => r.rate_bp > max);
  if (over) return `${REVENUE_TYPES[over.revenue_type]}·${tierLabel(over.tier_code)} 超过上限 ${bpText(max)}`;
  for (const type of Object.keys(REVENUE_TYPES) as RevenueType[]) {
    const rs = rules.filter((r) => r.revenue_type === type);
    const star = rs.find((r) => r.tier_code === '*');
    let prev: { code: string; bp: number } | null = null;
    for (const code of TIER_CODES) {
      const bp = rs.find((r) => r.tier_code === code)?.rate_bp ?? star?.rate_bp;
      if (bp === undefined) continue;
      if (prev && bp < prev.bp) return `${REVENUE_TYPES[type]}：${TIER_NAMES[code]}的比例不能低于${TIER_NAMES[prev.code]}`;
      prev = { code, bp };
    }
  }
  return null;
}

async function saveRules() {
  if (!ruleSet.value) return;
  const rules: CommissionRule[] = [];
  ruleRows.value.forEach((r) => {
    if (r.mode === 'all') rules.push({ revenue_type: r.type, tier_code: '*', rate_bp: Math.round(r.all * 100) });
    else TIER_CODES.forEach((c) => rules.push({ revenue_type: r.type, tier_code: c, rate_bp: Math.round((r.tiers[c] ?? 0) * 100) }));
    r.extra.forEach((x) => rules.push(x));
  });
  const bad = checkRules(rules);
  if (bad) {
    ElMessage.warning(bad);
    return;
  }
  try {
    await ElMessageBox.confirm(
      '提交后需另一位平台管理员复核，复核通过才生成新版本；在此之前当前版本照常生效。新版本只影响之后的付款，已计提的佣金按当时的比例不变。确定提交？',
      '提交分成规则修改',
      { confirmButtonText: '提交复核', cancelButtonText: '取消' },
    );
  } catch {
    return;
  }
  ruleSaving.value = true;
  try {
    const c = await saveAdminCommissionRules(rules, ruleNote.value, ruleSet.value.version);
    ElMessage.success(c.diff.length ? `已提交（${c.diff.length} 处改动），等待另一位管理员复核` : '已提交（与当前版本相同），等待另一位管理员复核');
    ruleNote.value = '';
    loadRules();
  } catch (e) {
    handlePartnerError(e, '提交失败');
  } finally {
    ruleSaving.value = false;
  }
}

async function approveRuleChange(c: CommissionRuleChange) {
  try {
    const { value } = await ElMessageBox.prompt(
      `复核通过后立即生成新版本 v${c.base_version + 1}，之后的付款按新比例计提。`,
      '复核分成规则修改',
      { inputPlaceholder: '备注（可选）', confirmButtonText: '复核通过', cancelButtonText: '取消' },
    );
    ruleReviewing.value = true;
    const r = await approveAdminCommissionRuleChange(c.id, value || undefined);
    ElMessage.success(`已生效：v${r.result_version}`);
    loadRules();
  } catch (e) {
    if (e === 'cancel' || e === 'close') return;
    handlePartnerError(e, '复核失败');
  } finally {
    ruleReviewing.value = false;
  }
}

async function rejectRuleChange(c: CommissionRuleChange) {
  try {
    const { value } = await ElMessageBox.prompt(
      c.requested_by_me ? '撤回自己提交的修改，请写明原因：' : '拒绝后这份修改作废，当前版本不变。请写明原因：',
      c.requested_by_me ? '撤回规则修改' : '拒绝规则修改',
      {
        inputValidator: (v: string) => (v && v.trim() ? true : '请填写原因'),
        confirmButtonText: c.requested_by_me ? '撤回' : '拒绝',
        cancelButtonText: '取消',
      },
    );
    ruleReviewing.value = true;
    await rejectAdminCommissionRuleChange(c.id, value);
    ElMessage.success(c.requested_by_me ? '已撤回' : '已拒绝');
    loadRules();
  } catch (e) {
    if (e === 'cancel' || e === 'close') return;
    handlePartnerError(e, '操作失败');
  } finally {
    ruleReviewing.value = false;
  }
}

// ------------------------------------------------------------------ 欠款
const debts = ref<CommissionDebt[]>([]);
async function loadDebts() {
  try {
    debts.value = (await fetchAdminCommissionDebts({ status: 'OPEN' })).items;
  } catch (e) {
    handlePartnerError(e, '欠款加载失败');
  }
}

function onTab(name: string | number) {
  if (name === 'items' && !items.value.length) loadItems();
  if (name === 'sources' && !sources.value.length) loadSources();
  if (name === 'rules' && !ruleSet.value) loadRules();
  if (name === 'debts') loadDebts();
}

onMounted(() => {
  loadSummary();
  loadStatements();
});
</script>

<template>
  <div class="commission-page">
    <div class="head">
      <div>
        <h2>推广佣金</h2>
        <p class="sub">推荐来的企业付款后按伙伴当时的合作等级计提佣金（基数 = 实付现金），冷静期满进月度账单，两位管理员审核后入伙伴「推广收益」钱包。</p>
      </div>
    </div>
    <ElAlert v-if="summary && !summary.enabled" type="warning" :closable="false" show-icon class="mb" title="计提开关已关闭（BILLING_REFERRAL_COMMISSION_ENABLED=false）：新的付款不计提佣金" />
    <div v-if="summary" class="stats">
      <div class="stat"><span>待审核账单</span><b>{{ summary.statements_pending }}</b></div>
      <div class="stat"><span>累计入账</span><b>{{ yuan(summary.credited_cents) }}</b></div>
      <div class="stat"><span>冷静期中</span><b>{{ yuan(summary.by_status.PENDING?.amount_cents ?? 0) }}</b></div>
      <div class="stat"><span>待出账</span><b>{{ yuan(summary.by_status.DUE?.amount_cents ?? 0) }}</b></div>
      <div class="stat"><span>追偿欠款</span><b>{{ yuan(summary.debt_cents) }}</b></div>
      <div class="stat"><span>计提失败</span><b :class="{ danger: (summary.sources.ERROR ?? 0) > 0 }">{{ summary.sources.ERROR ?? 0 }}</b></div>
    </div>

    <ElTabs v-model="tab" class="mt" @tab-change="onTab">
      <!-- 月度账单 -->
      <ElTabPane label="月度账单审核" name="statements">
        <div class="filters">
          <ElSelect v-model="sq.status" placeholder="全部状态" clearable style="width: 130px" @change="(sq.page = 1), loadStatements()">
            <ElOption v-for="(v, k) in STATEMENT_STATUS" :key="k" :label="v.label" :value="k" />
          </ElSelect>
          <ElInput v-model="sq.period" placeholder="账期 YYYY-MM" clearable style="width: 140px" @change="(sq.page = 1), loadStatements()" />
          <ElInput v-model="sq.subject_id" placeholder="伙伴主体 ID" clearable style="width: 130px" @change="(sq.page = 1), loadStatements()" />
          <span class="grow" />
          <ElButton type="primary" @click="openGenerate">手工出账</ElButton>
        </div>
        <ElTable v-loading="sloading" :data="statements" border size="small">
          <ElTableColumn label="账期" prop="period" width="90" />
          <ElTableColumn label="账单号" prop="statement_no" min-width="170" />
          <ElTableColumn label="伙伴主体" prop="subject_id" width="90" />
          <ElTableColumn label="明细" prop="item_count" width="60" />
          <ElTableColumn label="计提" width="110" align="right">
            <template #default="{ row }">{{ yuan(row.accrual_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="追偿" width="100" align="right">
            <template #default="{ row }">{{ row.clawback_cents ? `-${yuan(row.clawback_cents)}` : '—' }}</template>
          </ElTableColumn>
          <ElTableColumn label="抵欠款" width="100" align="right">
            <template #default="{ row }">{{ row.debt_offset_cents ? `-${yuan(row.debt_offset_cents)}` : '—' }}</template>
          </ElTableColumn>
          <ElTableColumn label="入账" width="110" align="right">
            <template #default="{ row }"><b>{{ yuan(row.payable_cents) }}</b></template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="90">
            <template #default="{ row }">
              <ElTag :type="STATEMENT_STATUS[row.status]?.type" size="small">{{ STATEMENT_STATUS[row.status]?.label ?? row.status }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="审核人" width="120">
            <template #default="{ row }">
              <span>{{ row.first_reviewer_id ?? '—' }}</span>
              <span v-if="row.second_reviewer_id"> / {{ row.second_reviewer_id }}</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="190" fixed="right">
            <template #default="{ row }">
              <ElButton link type="primary" @click="openStatement(row.id)">详情</ElButton>
              <template v-if="row.next_step">
                <ElButton link type="success" @click="approve(row)">{{ row.next_step === 'first_review' ? '初审' : '复核入账' }}</ElButton>
                <ElButton link type="danger" @click="reject(row)">驳回</ElButton>
              </template>
            </template>
          </ElTableColumn>
          <template #empty><ElEmpty description="没有账单" /></template>
        </ElTable>
        <ElPagination
          v-model:current-page="sq.page"
          class="pager"
          layout="total, prev, pager, next"
          :page-size="sq.page_size"
          :total="stotal"
          @current-change="loadStatements"
        />
      </ElTabPane>

      <!-- 佣金明细 -->
      <ElTabPane label="佣金明细" name="items">
        <div class="filters">
          <ElInput v-model="iq.subject_id" placeholder="伙伴主体 ID" clearable style="width: 120px" @change="(iq.page = 1), loadItems()" />
          <ElInput v-model="iq.company_id" placeholder="付款企业 ID" clearable style="width: 120px" @change="(iq.page = 1), loadItems()" />
          <ElInput v-model="iq.order_no" placeholder="订单号" clearable style="width: 180px" @change="(iq.page = 1), loadItems()" />
          <ElSelect v-model="iq.status" placeholder="全部状态" clearable style="width: 120px" @change="(iq.page = 1), loadItems()">
            <ElOption v-for="(v, k) in ITEM_STATUS" :key="k" :label="v.label" :value="k" />
          </ElSelect>
          <ElSelect v-model="iq.revenue_type" placeholder="全部收入类型" clearable style="width: 140px" @change="(iq.page = 1), loadItems()">
            <ElOption v-for="(v, k) in REVENUE_TYPES" :key="k" :label="v" :value="k" />
          </ElSelect>
          <span class="grow" />
          <span class="muted">合计 {{ yuan(isum) }}</span>
        </div>
        <ElTable v-loading="iloading" :data="items" border size="small">
          <ElTableColumn label="付款时间" width="135">
            <template #default="{ row }">{{ fmtTime(row.paid_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="伙伴" prop="subject_id" width="70" />
          <ElTableColumn label="付款企业" prop="company_id" width="80" />
          <ElTableColumn label="订单" min-width="170">
            <template #default="{ row }">{{ row.order_no }}<span v-if="row.line_no"> #{{ row.line_no }}</span></template>
          </ElTableColumn>
          <ElTableColumn label="类型" width="130">
            <template #default="{ row }">
              <ElTag v-if="row.item_type === 'CLAWBACK'" type="danger" size="small">退款追偿</ElTag>
              <span v-else>{{ row.revenue_type_name }}</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="等级 / 比例 / 版本" width="170">
            <template #default="{ row }">
              {{ row.tier_name }} · {{ bpText(row.rate_bp) }} · v{{ row.rule_version }}
              <ElTag v-if="row.tier_source === 'fallback'" size="small" type="info">默认等级</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="基数" width="110" align="right">
            <template #default="{ row }">{{ row.item_type === 'CLAWBACK' ? '—' : yuan(row.base_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="佣金" width="120" align="right">
            <template #default="{ row }">
              {{ yuan(row.amount_cents) }}
              <div v-if="row.reversed_cents > 0 && row.item_type === 'ACCRUAL'" class="muted">已冲 {{ yuan(row.reversed_cents) }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="100">
            <template #default="{ row }">
              <ElTag :type="ITEM_STATUS[row.status]?.type" size="small">{{ ITEM_STATUS[row.status]?.label ?? row.status }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="冷静期至" width="100">
            <template #default="{ row }">{{ fmtTime(row.cooling_ends_at).slice(0, 10) }}</template>
          </ElTableColumn>
        </ElTable>
        <ElPagination
          v-model:current-page="iq.page"
          class="pager"
          layout="total, prev, pager, next"
          :page-size="iq.page_size"
          :total="itotal"
          @current-change="loadItems"
        />
      </ElTabPane>

      <!-- 计提来源 -->
      <ElTabPane label="计提来源" name="sources">
        <div class="filters">
          <ElSelect v-model="cq.status" placeholder="全部状态" clearable style="width: 120px" @change="(cq.page = 1), loadSources()">
            <ElOption v-for="(v, k) in SOURCE_STATUS" :key="k" :label="v.label" :value="k" />
          </ElSelect>
          <ElInput v-model="cq.company_id" placeholder="付款企业 ID" clearable style="width: 120px" @change="(cq.page = 1), loadSources()" />
          <ElInput v-model="cq.order_no" placeholder="订单号" clearable style="width: 180px" @change="(cq.page = 1), loadSources()" />
        </div>
        <ElTable v-loading="cloading" :data="sources" border size="small">
          <ElTableColumn label="付款时间" width="135">
            <template #default="{ row }">{{ fmtTime(row.paid_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="付款企业" prop="company_id" width="80" />
          <ElTableColumn label="订单" min-width="170">
            <template #default="{ row }">{{ row.order_no }}<span v-if="row.line_no"> #{{ row.line_no }}</span></template>
          </ElTableColumn>
          <ElTableColumn label="收入类型" width="120">
            <template #default="{ row }">{{ REVENUE_TYPES[row.revenue_type as RevenueType] ?? row.revenue_type }}</template>
          </ElTableColumn>
          <ElTableColumn label="实付现金" width="110" align="right">
            <template #default="{ row }">{{ yuan(row.paid_cash_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="基数" width="110" align="right">
            <template #default="{ row }">{{ yuan(row.base_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="90">
            <template #default="{ row }">
              <ElTag :type="SOURCE_STATUS[row.status]?.type" size="small">{{ SOURCE_STATUS[row.status]?.label ?? row.status }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="原因 / 错误" min-width="150">
            <template #default="{ row }">{{ row.skip_reason ? (SKIP_REASONS[row.skip_reason] ?? row.skip_reason) : (row.last_error ?? '') }}</template>
          </ElTableColumn>
          <ElTableColumn label="" width="70">
            <template #default="{ row }">
              <ElButton v-if="row.status === 'ERROR' || row.status === 'PENDING'" link type="primary" @click="retry(row)">重试</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
        <ElPagination
          v-model:current-page="cq.page"
          class="pager"
          layout="total, prev, pager, next"
          :page-size="cq.page_size"
          :total="ctotal"
          @current-change="loadSources"
        />
      </ElTabPane>

      <!-- 分成规则 -->
      <ElTabPane label="分成规则" name="rules">
        <ElSkeleton v-if="!ruleSet" :rows="6" animated />
        <template v-else>
          <div class="filters">
            <span>当前版本 <b>v{{ ruleSet.version }}</b>（冷静期 {{ ruleSet.cooling_days }} 天）</span>
            <span class="grow" />
            <span class="muted">查看历史版本</span>
            <ElSelect :model-value="viewingVersion ?? ruleSet.version" style="width: 220px" @change="(v: number) => (v === ruleSet?.version ? loadRules() : viewVersion(v))">
              <ElOption v-for="v in ruleSet.versions ?? []" :key="v.version" :label="`v${v.version} · ${fmtTime(v.effective_from)}${v.note ? ' · ' + v.note : ''}`" :value="v.version" />
            </ElSelect>
          </div>
          <ElAlert v-if="readonlyRules" type="info" :closable="false" class="mb" :title="`正在查看历史版本 v${viewingVersion}（只读）`" />
          <div v-if="pendingChange" class="pending-change mb">
            <div class="filters">
              <ElTag type="warning">待复核</ElTag>
              <span>
                基于 v{{ pendingChange.base_version }} 的修改 · 提交人 {{ pendingChange.requested_by_me ? '我' : pendingChange.requested_by }} ·
                {{ fmtTime(pendingChange.created_at) }}{{ pendingChange.note ? ' · ' + pendingChange.note : '' }}
              </span>
              <span class="grow" />
              <ElButton
                type="primary"
                size="small"
                :loading="ruleReviewing"
                :disabled="pendingChange.requested_by_me"
                :title="pendingChange.requested_by_me ? '不能复核自己提交的修改，请另一位平台管理员复核' : ''"
                @click="approveRuleChange(pendingChange)"
              >
                复核通过
              </ElButton>
              <ElButton size="small" type="danger" plain :loading="ruleReviewing" @click="rejectRuleChange(pendingChange)">
                {{ pendingChange.requested_by_me ? '撤回' : '拒绝' }}
              </ElButton>
            </div>
            <p v-if="pendingChange.requested_by_me" class="muted">这是你提交的修改，需要另一位平台管理员复核；复核前当前版本 v{{ ruleSet.version }} 照常生效。</p>
            <ElTable :data="pendingChange.diff" border size="small" empty-text="与基准版本相同，没有改动">
              <ElTableColumn label="收入类型" width="180">
                <template #default="{ row }">{{ REVENUE_TYPES[row.revenue_type as RevenueType] ?? row.revenue_type }}</template>
              </ElTableColumn>
              <ElTableColumn label="等级" width="160">
                <template #default="{ row }">{{ tierLabel(row.tier_code) }}</template>
              </ElTableColumn>
              <ElTableColumn label="原比例" width="120">
                <template #default="{ row }">{{ row.from_bp === null ? '（新增）' : bpText(row.from_bp) }}</template>
              </ElTableColumn>
              <ElTableColumn label="新比例" min-width="120">
                <template #default="{ row }">{{ bpOrDash(row.to_bp) }}</template>
              </ElTableColumn>
            </ElTable>
          </div>
          <ElTable :data="ruleRows" border size="small">
            <ElTableColumn label="收入类型" width="150">
              <template #default="{ row }">{{ REVENUE_TYPES[row.type as RevenueType] }}</template>
            </ElTableColumn>
            <ElTableColumn label="方式" width="150">
              <template #default="{ row }">
                <ElRadioGroup v-model="row.mode" size="small" :disabled="readonlyRules">
                  <ElRadioButton value="tier">按等级</ElRadioButton>
                  <ElRadioButton value="all">统一</ElRadioButton>
                </ElRadioGroup>
              </template>
            </ElTableColumn>
            <ElTableColumn v-for="c in TIER_CODES" :key="c" :label="`${TIER_NAMES[c]}（%）`" min-width="130">
              <template #default="{ row }">
                <ElInputNumber
                  v-if="row.mode === 'tier'"
                  v-model="row.tiers[c]"
                  :min="0"
                  :max="maxRatePct"
                  :precision="2"
                  :step="1"
                  size="small"
                  controls-position="right"
                  :disabled="readonlyRules"
                  style="width: 110px"
                />
                <span v-else class="muted">—</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="统一（%）" min-width="130">
              <template #default="{ row }">
                <ElInputNumber
                  v-if="row.mode === 'all'"
                  v-model="row.all"
                  :min="0"
                  :max="maxRatePct"
                  :precision="2"
                  :step="1"
                  size="small"
                  controls-position="right"
                  :disabled="readonlyRules"
                  style="width: 110px"
                />
                <span v-else class="muted">—</span>
              </template>
            </ElTableColumn>
          </ElTable>
          <p class="muted">
            第三方应用按平台实际取得的佣金计提；升级只按新增支付计提；委托搭建、服务单不分佣。金额以企业实付现金为准，赠送金、套餐券、钱包赠送部分不计入。
          </p>
          <p class="muted">每条比例上限 {{ maxRatePct }}%；同一收入类型下等级越高比例不得更低。修改需两位平台管理员：一人提交，另一人复核通过后才生效。</p>
          <div v-if="!readonlyRules" class="filters">
            <ElInput v-model="ruleNote" placeholder="修改说明（会记在版本上）" maxlength="255" style="width: 360px" />
            <ElButton type="primary" :loading="ruleSaving" :disabled="!!pendingChange" @click="saveRules">提交复核</ElButton>
            <span v-if="pendingChange" class="muted">已有一份修改待复核，处理后才能再提交</span>
          </div>
        </template>
      </ElTabPane>

      <!-- 欠款 -->
      <ElTabPane label="追偿欠款" name="debts">
        <ElTable :data="debts" border size="small">
          <ElTableColumn label="伙伴主体" prop="subject_id" width="100" />
          <ElTableColumn label="欠款" width="120" align="right">
            <template #default="{ row }">{{ yuan(row.amount_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="未抵" width="120" align="right">
            <template #default="{ row }">{{ yuan(row.remaining_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="来自账单" prop="origin_statement_id" width="100" />
          <ElTableColumn label="记账时间" min-width="140">
            <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
          </ElTableColumn>
          <template #empty><ElEmpty description="没有未抵完的欠款" /></template>
        </ElTable>
      </ElTabPane>
    </ElTabs>

    <ElDialog v-model="genOpen" title="手工出账" width="420px">
      <ElForm label-width="80px">
        <ElFormItem label="账期">
          <ElInput v-model="genPeriod" placeholder="YYYY-MM" style="width: 160px" />
        </ElFormItem>
      </ElForm>
      <ElAlert type="info" :closable="false" title="每月 1 号会自动出上月账单；这里用于补出。同一伙伴同一账期只有一张有效账单，重复出账会跳过。" />
      <template #footer>
        <ElButton :loading="genBusy" @click="doGenerate(true)">预览</ElButton>
        <ElButton type="primary" :loading="genBusy" @click="doGenerate(false)">出账</ElButton>
      </template>
    </ElDialog>

    <ElDrawer v-model="detailOpen" title="账单详情" size="820px">
      <ElSkeleton v-if="!detail" :rows="6" animated />
      <template v-else>
        <ElDescriptions :column="3" border size="small">
          <ElDescriptionsItem label="账期">{{ detail.period }}</ElDescriptionsItem>
          <ElDescriptionsItem label="伙伴主体">{{ detail.subject_id }}</ElDescriptionsItem>
          <ElDescriptionsItem label="入账企业">{{ detail.partner_company_id ?? '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="计提">{{ yuan(detail.accrual_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="追偿">{{ yuan(detail.clawback_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="净额">{{ yuan(detail.net_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="抵欠款">{{ yuan(detail.debt_offset_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="入账金额">{{ yuan(detail.payable_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="新增欠款">{{ yuan(detail.new_debt_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="状态">{{ STATEMENT_STATUS[detail.status]?.label ?? detail.status }}</ElDescriptionsItem>
          <ElDescriptionsItem label="初审">{{ detail.first_reviewer_id ?? '—' }} {{ fmtTime(detail.first_reviewed_at) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="复核">{{ detail.second_reviewer_id ?? '—' }} {{ fmtTime(detail.second_reviewed_at) }}</ElDescriptionsItem>
          <ElDescriptionsItem v-if="detail.reject_reason" label="驳回原因" :span="3">{{ detail.reject_reason }}</ElDescriptionsItem>
          <ElDescriptionsItem v-if="detail.txn_no" label="入账流水" :span="3">{{ detail.txn_no }}</ElDescriptionsItem>
        </ElDescriptions>
        <ElTable :data="detail.items ?? []" border size="small" class="mt">
          <ElTableColumn label="付款时间" width="135">
            <template #default="{ row }">{{ fmtTime(row.paid_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="付款企业" prop="company_id" width="80" />
          <ElTableColumn label="订单" prop="order_no" min-width="160" />
          <ElTableColumn label="类型" width="120">
            <template #default="{ row }">{{ row.item_type === 'CLAWBACK' ? '退款追偿' : row.revenue_type_name }}</template>
          </ElTableColumn>
          <ElTableColumn label="等级 / 比例" width="130">
            <template #default="{ row }">{{ row.tier_name }} · {{ bpText(row.rate_bp) }}</template>
          </ElTableColumn>
          <ElTableColumn label="佣金" width="110" align="right">
            <template #default="{ row }">{{ yuan(row.amount_cents) }}</template>
          </ElTableColumn>
        </ElTable>
        <div v-if="detail.next_step" class="drawer-actions">
          <ElButton type="success" @click="approve(detail)">{{ detail.next_step === 'first_review' ? '初审通过' : '复核并入账' }}</ElButton>
          <ElButton type="danger" plain @click="reject(detail)">驳回</ElButton>
        </div>
      </template>
    </ElDrawer>
  </div>
</template>

<style scoped>
.commission-page {
  padding: 16px;
}
.head h2 {
  margin: 0;
  font-size: 18px;
}
.sub {
  margin: 4px 0 12px;
  color: var(--el-text-color-secondary);
  font-size: 13px;
}
.stats {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
  gap: 10px;
}
.stat {
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  padding: 10px 12px;
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.stat span,
.muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
.stat b {
  font-size: 18px;
}
.danger {
  color: var(--el-color-danger);
}
.filters {
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 8px 0;
  flex-wrap: wrap;
}
.grow {
  flex: 1;
}
.pager {
  margin-top: 12px;
  justify-content: flex-end;
}
.mt {
  margin-top: 16px;
}
.mb {
  margin-bottom: 12px;
}
.drawer-actions {
  margin-top: 16px;
  display: flex;
  gap: 8px;
}
.pending-change {
  padding: 12px;
  border: 1px solid var(--el-color-warning-light-5);
  border-radius: 6px;
  background: var(--el-color-warning-light-9);
}
</style>
