<script setup lang="ts">
import { PartnerStatusTag, handlePartnerError } from '@/components/partner';
import EvidenceList from '@/components/partner/evidence-list.vue';
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElCard,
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
  ElRate,
  ElSelect,
  ElSwitch,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
  ElTimeline,
  ElTimelineItem,
} from 'element-plus';
import type { Appeal, Complaint, ComplaintAction, PenaltyBill, Review, RulingInput } from '@/service/api/partner-score';
import {
  APPEAL_STATUS,
  APPEAL_TARGETS,
  BILL_STATUS,
  COMPLAINT_STATUS,
  COMPLAINT_TYPES,
  PENALTY_ACTION,
  PENALTY_ORDER_STATUS,
  FLAGS,
  REVIEW_STATUS,
  RULINGS,
  SEVERITY,
  complaintAction,
  createAdminComplaint,
  createPenaltyBill,
  decideAppeal,
  fetchAdminComplaint,
  fetchAdminComplaints,
  fetchAdminReviews,
  fetchAppeals,
  fetchPenaltyBills,
  formatCents,
  formatTime,
  hideReview,
  isCode,
  penaltyBillAction,
  restoreReview,
  slaText,
  splitLines,
} from '@/service/api/partner-score';

/**
 * 平台管理 → 投诉与违约（契约 §8 platform-manage_partner-complaints；P4 §5.3、§5.4；12 §7.2 / 契约 Z5）。
 *
 * 四块：投诉工作台（受理 → 申辩 → 调解 → 裁定 → 结案，SLA 倒计时）、申诉复核（复核人 ≠ 原操作人）、
 * 违约账单（发起 → 另一位管理员复核 → billing 冻结 → 申诉期满扣款；撤销也要双人）、评价治理（隐藏 / 恢复）。
 * 伙伴列表详情页会带 ?tab=bills&subject_id=&complaint_no= 跳过来直接打开「新增违约账单」。
 * 双人规则以后端 DUAL_REVIEW_REQUIRED 为准，前端只把它翻译成一句人话。
 */
defineOptions({ name: 'PlatformManagePartnerComplaints' });

type Tab = 'complaints' | 'appeals' | 'bills' | 'reviews';
const route = useRoute();
const activeTab = ref<Tab>('complaints');

function onTab(name: string | number) {
  if (name === 'complaints') void loadComplaints();
  else if (name === 'appeals') void loadAppeals();
  else if (name === 'bills') void loadBills();
  else void loadReviews();
}

function dualAware(e: unknown, fallback: string) {
  if (isCode(e, 'DUAL_REVIEW_REQUIRED')) {
    ElMessageBox.alert('这一步必须由另一位平台管理员完成（发起人 / 原裁定人不能自己复核）。请把单号发给同事处理。', '需要双人复核', {
      type: 'warning',
    });
    return;
  }
  handlePartnerError(e, fallback);
}

// ================= 投诉工作台 =================
const complaints = ref<Complaint[]>([]);
const cTotal = ref(0);
const cPage = ref(1);
const cQuery = reactive({ status: '', escalated: false });
const cLoading = ref(false);
async function loadComplaints() {
  cLoading.value = true;
  try {
    const r = await fetchAdminComplaints({
      status: cQuery.status || undefined,
      escalated: cQuery.escalated ? 1 : undefined,
      page: cPage.value,
      per_page: 20,
    });
    complaints.value = r.items;
    cTotal.value = r.total;
  } catch (e) {
    handlePartnerError(e, '加载投诉失败');
  } finally {
    cLoading.value = false;
  }
}

const detailVisible = ref(false);
const detail = ref<Complaint | null>(null);
async function openComplaint(no: string) {
  detailVisible.value = true;
  detail.value = null;
  try {
    detail.value = await fetchAdminComplaint(no);
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}

const ACTION_LABEL: Record<Exclude<ComplaintAction, 'rule'>, string> = {
  accept: '受理',
  reject: '不予受理',
  'request-defense': '通知伙伴申辩',
  mediate: '发起调解',
  close: '结案',
};
async function doAction(action: Exclude<ComplaintAction, 'rule'>) {
  if (!detail.value) return;
  try {
    let body: Record<string, unknown> = {};
    if (action === 'reject' || action === 'mediate' || action === 'close') {
      const { value } = await ElMessageBox.prompt(
        action === 'reject' ? '不予受理的理由（企业可见）' : action === 'mediate' ? '调解方案（双方可见）' : '结案说明',
        ACTION_LABEL[action],
        { inputType: 'textarea', inputValidator: (v) => action === 'close' || (v && v.trim().length > 1) || '请填写' },
      );
      body = action === 'reject' ? { reason: value } : { note: value };
    } else {
      await ElMessageBox.confirm(`确认${ACTION_LABEL[action]}？`, ACTION_LABEL[action]);
    }
    detail.value = await complaintAction(detail.value.complaint_no, action, body);
    ElMessage.success('已处理');
    await loadComplaints();
  } catch (e) {
    if (e === 'cancel' || e === 'close') return;
    dualAware(e, '操作失败');
  }
}

const ruleDialog = ref(false);
const ruling = reactive<RulingInput & { penalty_yuan: number }>({
  ruling: 'UPHELD',
  severity: 'MINOR',
  note: '',
  event_type_code: null,
  penalty_cents: 0,
  penalty_yuan: 0,
  status_action: 'NONE',
});
function openRule() {
  if (!detail.value) return;
  ruling.ruling = 'UPHELD';
  ruling.severity = detail.value.severity;
  ruling.note = '';
  ruling.event_type_code = null;
  ruling.penalty_yuan = 0;
  ruling.status_action = 'NONE';
  ruleDialog.value = true;
}
const DEFAULT_EVENT: Record<Api.PartnerScore.Severity, string> = {
  MINOR: 'COMPLAINT_MINOR',
  GENERAL: 'COMPLAINT_GENERAL',
  SEVERE: 'COMPLAINT_SEVERE',
};
async function submitRule() {
  if (!detail.value) return;
  if (ruling.note.trim().length < 5) {
    ElMessage.warning('请填写裁定说明');
    return;
  }
  const upheld = ruling.ruling === 'UPHELD' || ruling.ruling === 'PARTIAL';
  const body: RulingInput = {
    ruling: ruling.ruling,
    severity: ruling.severity,
    note: ruling.note.trim(),
    event_type_code: upheld ? ruling.event_type_code || DEFAULT_EVENT[ruling.severity ?? 'MINOR'] : null,
    penalty_cents: upheld ? Math.round(ruling.penalty_yuan * 100) : 0,
    status_action: upheld ? ruling.status_action : 'NONE',
  };
  try {
    detail.value = await complaintAction(detail.value.complaint_no, 'rule', body as unknown as Record<string, unknown>);
    ElMessage.success(body.penalty_cents ? '已裁定；违约账单已生成，等待另一位管理员复核' : '已裁定');
    ruleDialog.value = false;
    await loadComplaints();
  } catch (e) {
    dualAware(e, '裁定失败');
  }
}

const createDialog = ref(false);
const createForm = reactive({
  subject_id: undefined as number | undefined,
  type: 'OTHER' as Api.PartnerScore.ComplaintType,
  relation_type: '' as string,
  relation_ref: '',
  client_company_id: undefined as number | undefined,
  content: '',
  evidence: '',
});
async function submitCreate() {
  if (!createForm.subject_id || createForm.content.trim().length < 5) {
    ElMessage.warning('请填写伙伴主体 ID 和情况说明');
    return;
  }
  try {
    const c = await createAdminComplaint({
      subject_id: createForm.subject_id,
      type: createForm.type,
      content: createForm.content.trim(),
      relation_type: createForm.relation_type || null,
      relation_ref: createForm.relation_ref || null,
      client_company_id: createForm.client_company_id ?? null,
      evidence: splitLines(createForm.evidence),
    });
    ElMessage.success(`已立案 ${c.complaint_no}`);
    createDialog.value = false;
    await loadComplaints();
  } catch (e) {
    handlePartnerError(e, '立案失败');
  }
}

const canAct = computed(() => {
  const s = detail.value?.status;
  return {
    accept: s === 'SUBMITTED',
    reject: s === 'SUBMITTED',
    defense: s === 'ACCEPTED',
    mediate: s === 'ACCEPTED' || s === 'DEFENDING',
    rule: s === 'ACCEPTED' || s === 'DEFENDING' || s === 'MEDIATING',
    close: s === 'RULED',
  };
});

// ================= 申诉复核 =================
const appeals = ref<Appeal[]>([]);
const aStatus = ref('PENDING');
const aTotal = ref(0);
const aPage = ref(1);
async function loadAppeals() {
  try {
    const r = await fetchAppeals({ status: aStatus.value || undefined, page: aPage.value, per_page: 20 });
    appeals.value = r.items;
    aTotal.value = r.total;
  } catch (e) {
    handlePartnerError(e, '加载申诉失败');
  }
}
async function onDecide(a: Appeal, result: 'UPHELD' | 'REJECTED') {
  try {
    const { value } = await ElMessageBox.prompt(
      result === 'UPHELD' ? '申诉成立：撤销对应扣分 / 处罚，解冻资金，当日重算。' : '申诉驳回：维持原处理，资金在申诉期满后正式扣划。',
      result === 'UPHELD' ? '申诉成立' : '驳回申诉',
      { inputType: 'textarea', inputValidator: (v) => (v && v.trim().length > 1) || '请填写复核说明' },
    );
    await decideAppeal(a.appeal_no, result, value.trim());
    ElMessage.success('已复核');
    await loadAppeals();
  } catch (e) {
    if (e === 'cancel' || e === 'close') return;
    dualAware(e, '复核失败');
  }
}

// ================= 违约账单 =================
const bills = ref<PenaltyBill[]>([]);
const bQuery = reactive({ status: '', subject_id: undefined as number | undefined });
const bTotal = ref(0);
const bPage = ref(1);
async function loadBills() {
  try {
    const r = await fetchPenaltyBills({ status: bQuery.status || undefined, subject_id: bQuery.subject_id, page: bPage.value, per_page: 20 });
    bills.value = r.items;
    bTotal.value = r.total;
  } catch (e) {
    handlePartnerError(e, '加载违约账单失败');
  }
}
const billDialog = ref(false);
const billForm = reactive({
  subject_id: undefined as number | undefined,
  membership_id: undefined as number | undefined,
  amount_yuan: 0,
  violation_type: '',
  description: '',
  evidence: '',
  complaint_no: '',
  with_points: false,
  score_points: -5,
  flag: '' as string,
});
function openBill(prefill?: { subject_id?: number; complaint_no?: string }) {
  billForm.subject_id = prefill?.subject_id;
  billForm.membership_id = undefined;
  billForm.amount_yuan = 0;
  billForm.violation_type = '';
  billForm.description = '';
  billForm.evidence = '';
  billForm.complaint_no = prefill?.complaint_no ?? '';
  billForm.with_points = false;
  billForm.score_points = -5;
  billForm.flag = '';
  billDialog.value = true;
}
async function submitBill() {
  if (!billForm.subject_id || billForm.amount_yuan <= 0 || !billForm.violation_type.trim() || billForm.description.trim().length < 5) {
    ElMessage.warning('请填写伙伴、金额、违约类型和说明');
    return;
  }
  try {
    const b = await createPenaltyBill({
      subject_id: billForm.subject_id,
      membership_id: billForm.membership_id ?? null,
      amount_cents: Math.round(billForm.amount_yuan * 100),
      violation_type: billForm.violation_type.trim(),
      description: billForm.description.trim(),
      evidence: splitLines(billForm.evidence),
      complaint_no: billForm.complaint_no || null,
      score_points: billForm.with_points ? -Math.abs(billForm.score_points) : 0,
      flag: billForm.flag || null,
    });
    ElMessage.success(`违约账单 ${b.bill_no} 已提交，需另一位平台管理员复核后生效`);
    billDialog.value = false;
    activeTab.value = 'bills';
    await loadBills();
  } catch (e) {
    handlePartnerError(e, '提交失败');
  }
}
async function onBill(b: PenaltyBill, action: 'approve' | 'reject' | 'cancel' | 'cancel-approve' | 'cancel-reject' | 'reverse') {
  const titles = {
    approve: '复核通过（生效后 billing 冻结金额）',
    reject: '复核驳回',
    cancel: '申请撤销（需另一位管理员复核，复核后解冻）',
    'cancel-approve': '同意撤销',
    'cancel-reject': '驳回撤销',
    reverse: '执行后撤销（原路退回，需另一位审核岗成员在审核单里复核）',
  } as const;
  try {
    const { value } = await ElMessageBox.prompt(`${b.bill_no} · ${formatCents(b.amount_cents)}`, titles[action], {
      inputType: 'textarea',
      inputValidator: (v) => action === 'approve' || (v && v.trim().length > 1) || '请填写说明',
    });
    await penaltyBillAction(b.bill_no, action, action === 'cancel' || action === 'reverse' ? { reason: value } : { note: value });
    ElMessage.success(action === 'reverse' ? '已提交，等待另一位管理员在审核单里复核' : '已处理');
    await loadBills();
  } catch (e) {
    if (e === 'cancel' || e === 'close') return;
    dualAware(e, '操作失败');
  }
}

// ================= 评价治理 =================
const reviews = ref<Review[]>([]);
const rQuery = reactive({ status: '', subject_id: undefined as number | undefined });
const rTotal = ref(0);
const rPage = ref(1);
async function loadReviews() {
  try {
    const r = await fetchAdminReviews({ status: rQuery.status || undefined, subject_id: rQuery.subject_id, page: rPage.value, per_page: 20 });
    reviews.value = r.items;
    rTotal.value = r.total;
  } catch (e) {
    handlePartnerError(e, '加载评价失败');
  }
}
async function onHide(r: Review) {
  try {
    const { value } = await ElMessageBox.prompt('隐藏后不展示、不计分', '隐藏评价', { inputValidator: (v) => (v && v.trim().length > 1) || '请填写理由' });
    await hideReview(r.id, value.trim());
    ElMessage.success('已隐藏');
    await loadReviews();
  } catch (e) {
    if (e === 'cancel' || e === 'close') return;
    handlePartnerError(e, '操作失败');
  }
}
async function onRestore(r: Review) {
  try {
    await restoreReview(r.id);
    ElMessage.success('已恢复');
    await loadReviews();
  } catch (e) {
    handlePartnerError(e, '操作失败');
  }
}

onMounted(() => {
  const q = route.query;
  const tab = typeof q.tab === 'string' ? q.tab : '';
  // J 包伙伴详情「新增违约账单」：?partner=<主体 id>&action=penalty；旧参数 subject_id 仍兼容
  const sid = Number(q.subject_id ?? q.partner);
  const cno = typeof q.complaint_no === 'string' ? q.complaint_no : '';
  if (tab === 'appeals' || tab === 'bills' || tab === 'reviews') activeTab.value = tab;
  if ((Number.isFinite(sid) && sid > 0) || cno || q.action === 'penalty') {
    // 从伙伴详情 / 投诉跳来：直接打开「新增违约账单」
    activeTab.value = 'bills';
    if (Number.isFinite(sid) && sid > 0) bQuery.subject_id = sid;
    openBill({ subject_id: Number.isFinite(sid) && sid > 0 ? sid : undefined, complaint_no: cno || undefined });
  }
  onTab(activeTab.value);
  openFromLink();
});

/** 待办、通知点过来带着 ?no=<投诉单号>：直接打开那张单 */
function openFromLink() {
  const no = typeof route.query.no === 'string' ? route.query.no : '';
  if (!/^CP[A-Z0-9]{2,30}$/.test(no)) return;
  activeTab.value = 'complaints';
  void openComplaint(no);
}
// 已经在本页时再点另一条待办：页面不会重新加载，只是地址参数变了
const ownPath = route.path;
watch(
  () => route.query.no,
  () => {
    if (route.path === ownPath) openFromLink();
  },
);
</script>

<template>
  <div class="pc-page">
    <ElCard shadow="never">
      <ElTabs v-model="activeTab" @tab-change="onTab">
        <!-- 投诉工作台 -->
        <ElTabPane label="投诉工作台" name="complaints">
          <div class="toolbar">
            <ElSelect v-model="cQuery.status" clearable placeholder="全部状态" style="width: 170px" @change="loadComplaints">
              <ElOption v-for="(v, k) in COMPLAINT_STATUS" :key="k" :label="v.label" :value="k" />
            </ElSelect>
            <span class="switch"><ElSwitch v-model="cQuery.escalated" @change="loadComplaints" /> 只看已超时升级</span>
            <span class="flex-1" />
            <ElButton type="primary" @click="createDialog = true">平台代建 / 主动立案</ElButton>
          </div>
          <ElTable v-loading="cLoading" :data="complaints" stripe @row-click="(r: Complaint) => openComplaint(r.complaint_no)">
            <ElTableColumn label="单号" prop="complaint_no" width="180" />
            <ElTableColumn label="伙伴" prop="partner_name" min-width="140" />
            <ElTableColumn label="投诉企业" min-width="130">
              <template #default="{ row }">{{ row.client_name || row.client_company_id || '平台立案' }}</template>
            </ElTableColumn>
            <ElTableColumn label="类型 / 严重度" min-width="190">
              <template #default="{ row }">
                {{ COMPLAINT_TYPES[row.type as Api.PartnerScore.ComplaintType] ?? row.type }}
                <ElTag size="small" :type="SEVERITY[row.severity as Api.PartnerScore.Severity]?.type">{{ SEVERITY[row.severity as Api.PartnerScore.Severity]?.label }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="150">
              <template #default="{ row }">
                <ElTag :type="COMPLAINT_STATUS[row.status as Api.PartnerScore.ComplaintStatus]?.type">
                  {{ COMPLAINT_STATUS[row.status as Api.PartnerScore.ComplaintStatus]?.label ?? row.status }}
                </ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="处理期限" width="160">
              <template #default="{ row }">
                <template v-if="!['CLOSED', 'WITHDRAWN', 'NOT_ACCEPTED'].includes(row.status)">
                  <ElTag :type="slaText(row.sla_due_at).type" size="small">{{ slaText(row.sla_due_at).text }}</ElTag>
                  <ElTag v-if="row.escalated" type="danger" size="small" class="ml-4px">已升级</ElTag>
                </template>
              </template>
            </ElTableColumn>
            <ElTableColumn label="提交时间" width="150">
              <template #default="{ row }">{{ formatTime(row.created_at) }}</template>
            </ElTableColumn>
            <template #empty><ElEmpty description="没有投诉" /></template>
          </ElTable>
          <ElPagination v-model:current-page="cPage" class="pager" layout="total, prev, pager, next" :total="cTotal" :page-size="20" @current-change="loadComplaints" />
        </ElTabPane>

        <!-- 申诉复核 -->
        <ElTabPane label="申诉复核" name="appeals">
          <div class="toolbar">
            <ElSelect v-model="aStatus" clearable placeholder="全部" style="width: 160px" @change="loadAppeals">
              <ElOption v-for="(v, k) in APPEAL_STATUS" :key="k" :label="v.label" :value="k" />
            </ElSelect>
            <span class="muted">复核人不能是原裁定人 / 原操作人；复核为终局。</span>
          </div>
          <ElTable :data="appeals" stripe>
            <ElTableColumn label="申诉单号" prop="appeal_no" width="180" />
            <ElTableColumn label="伙伴" prop="partner_name" min-width="130" />
            <ElTableColumn label="对象" min-width="200">
              <template #default="{ row }">{{ APPEAL_TARGETS[row.target_type as Appeal['target_type']] }} · {{ row.target_summary || row.target_id }}</template>
            </ElTableColumn>
            <ElTableColumn label="理由" prop="reason" min-width="220" show-overflow-tooltip />
            <ElTableColumn label="状态" width="110">
              <template #default="{ row }">
                <ElTag :type="APPEAL_STATUS[row.status as Appeal['status']]?.type">{{ APPEAL_STATUS[row.status as Appeal['status']]?.label }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="复核截止" width="150">
              <template #default="{ row }">
                <ElTag v-if="row.status === 'PENDING'" size="small" :type="slaText(row.due_at).type">{{ slaText(row.due_at).text }}</ElTag>
                <span v-else>{{ formatTime(row.decided_at) }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="操作" width="150" fixed="right">
              <template #default="{ row }">
                <template v-if="row.status === 'PENDING'">
                  <ElButton link type="success" @click="onDecide(row, 'UPHELD')">成立</ElButton>
                  <ElButton link type="danger" @click="onDecide(row, 'REJECTED')">驳回</ElButton>
                </template>
                <span v-else class="muted">{{ row.result_note }}</span>
              </template>
            </ElTableColumn>
            <template #empty><ElEmpty description="没有申诉" /></template>
          </ElTable>
          <ElPagination v-model:current-page="aPage" class="pager" layout="total, prev, pager, next" :total="aTotal" :page-size="20" @current-change="loadAppeals" />
        </ElTabPane>

        <!-- 违约账单 -->
        <ElTabPane label="违约账单" name="bills">
          <div class="toolbar">
            <ElSelect v-model="bQuery.status" clearable placeholder="全部状态" style="width: 170px" @change="loadBills">
              <ElOption v-for="(v, k) in BILL_STATUS" :key="k" :label="v.label" :value="k" />
            </ElSelect>
            <ElInputNumber v-model="bQuery.subject_id" :min="1" :controls="false" placeholder="伙伴主体 ID" style="width: 140px" />
            <ElButton @click="loadBills">查询</ElButton>
            <span class="flex-1" />
            <ElButton type="primary" @click="openBill()">新增违约账单</ElButton>
          </div>
          <ElTable :data="bills" stripe>
            <ElTableColumn label="账单号" prop="bill_no" width="180" />
            <ElTableColumn label="伙伴" min-width="130">
              <template #default="{ row }">{{ row.partner_name || `#${row.subject_id}` }}</template>
            </ElTableColumn>
            <ElTableColumn label="金额" width="110">
              <template #default="{ row }">{{ formatCents(row.amount_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="违约类型 / 说明" min-width="200">
              <template #default="{ row }">
                <div>{{ row.violation_type }}<span v-if="row.complaint_no" class="muted">（投诉 {{ row.complaint_no }}）</span></div>
                <div class="muted">{{ row.description }}</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="冻结 / 已扣 / 待缴" width="230">
              <template #default="{ row }">
                {{ formatCents(row.frozen_cents) }} / {{ formatCents(row.deducted_cents) }} /
                <span :class="row.arrears_cents > 0 ? 'danger' : ''">{{ formatCents(row.arrears_cents) }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="附带" width="140">
              <template #default="{ row }">
                <div v-if="row.score_points">扣 {{ Math.abs(row.score_points) }} 分</div>
                <PartnerStatusTag v-if="row.flag" :flags="[row.flag]" />
              </template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="140">
              <template #default="{ row }">
                <ElTag :type="BILL_STATUS[row.status as PenaltyBill['status']]?.type">{{ BILL_STATUS[row.status as PenaltyBill['status']]?.label ?? row.status }}</ElTag>
                <div v-if="row.appeal_due_at && (row.status === 'FROZEN' || row.status === 'APPEALING')" class="muted">
                  申诉期至 {{ formatTime(row.appeal_due_at) }}
                </div>
                <div v-if="row.held_by_penalty" class="muted">等投诉处罚单终局后执行</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="发起 / 复核" width="110">
              <template #default="{ row }">{{ row.created_by }} / {{ row.reviewed_by ?? '-' }}</template>
            </ElTableColumn>
            <ElTableColumn label="操作" width="170" fixed="right">
              <template #default="{ row }">
                <template v-if="row.status === 'PENDING_REVIEW'">
                  <ElButton link type="primary" @click="onBill(row, 'approve')">复核通过</ElButton>
                  <ElButton link type="danger" @click="onBill(row, 'reject')">驳回</ElButton>
                </template>
                <ElButton v-if="row.status === 'FROZEN' || row.status === 'APPEALING'" link type="warning" @click="onBill(row, 'cancel')">申请撤销</ElButton>
                <ElButton v-if="row.status === 'EXECUTED'" link type="warning" @click="onBill(row, 'reverse')">执行后撤销</ElButton>
                <template v-if="row.status === 'CANCEL_PENDING'">
                  <ElButton link type="primary" @click="onBill(row, 'cancel-approve')">同意撤销</ElButton>
                  <ElButton link @click="onBill(row, 'cancel-reject')">驳回撤销</ElButton>
                </template>
              </template>
            </ElTableColumn>
            <template #empty><ElEmpty description="没有违约账单" /></template>
          </ElTable>
          <ElPagination v-model:current-page="bPage" class="pager" layout="total, prev, pager, next" :total="bTotal" :page-size="20" @current-change="loadBills" />
        </ElTabPane>

        <!-- 评价治理 -->
        <ElTabPane label="评价治理" name="reviews">
          <div class="toolbar">
            <ElSelect v-model="rQuery.status" clearable placeholder="全部状态" style="width: 150px" @change="loadReviews">
              <ElOption v-for="(v, k) in REVIEW_STATUS" :key="k" :label="v.label" :value="k" />
            </ElSelect>
            <ElInputNumber v-model="rQuery.subject_id" :min="1" :controls="false" placeholder="伙伴主体 ID" style="width: 140px" />
            <ElButton @click="loadReviews">查询</ElButton>
          </div>
          <ElTable :data="reviews" stripe>
            <ElTableColumn label="伙伴" prop="partner_name" min-width="130" />
            <ElTableColumn label="企业" prop="client_name" min-width="130" />
            <ElTableColumn label="星级" width="150">
              <template #default="{ row }"><ElRate :model-value="row.stars" disabled /></template>
            </ElTableColumn>
            <ElTableColumn label="内容" prop="content" min-width="220" show-overflow-tooltip />
            <ElTableColumn label="权重" width="80">
              <template #default="{ row }">
                <ElTag v-if="row.weight === 0" type="danger" size="small">0（关联）</ElTag>
                <span v-else>{{ row.weight ?? '-' }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="100">
              <template #default="{ row }">
                <ElTag :type="REVIEW_STATUS[row.status as Review['status']]?.type">{{ REVIEW_STATUS[row.status as Review['status']]?.label }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="时间" width="150">
              <template #default="{ row }">{{ formatTime(row.created_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="操作" width="90" fixed="right">
              <template #default="{ row }">
                <ElButton v-if="row.status !== 'HIDDEN'" link type="danger" @click="onHide(row)">隐藏</ElButton>
                <ElButton v-else link type="primary" @click="onRestore(row)">恢复</ElButton>
              </template>
            </ElTableColumn>
          </ElTable>
          <ElPagination v-model:current-page="rPage" class="pager" layout="total, prev, pager, next" :total="rTotal" :page-size="20" @current-change="loadReviews" />
        </ElTabPane>
      </ElTabs>
    </ElCard>

    <!-- 投诉详情 -->
    <ElDrawer v-model="detailVisible" title="投诉详情" size="680px">
      <template v-if="detail">
        <ElAlert v-if="detail.escalated" type="error" :closable="false" title="处理超时，已升级给运营主管" class="mb-12px" />
        <ElDescriptions :column="2" border size="small">
          <ElDescriptionsItem label="单号">{{ detail.complaint_no }}</ElDescriptionsItem>
          <ElDescriptionsItem label="状态">
            <ElTag :type="COMPLAINT_STATUS[detail.status]?.type">{{ COMPLAINT_STATUS[detail.status]?.label }}</ElTag>
          </ElDescriptionsItem>
          <ElDescriptionsItem label="伙伴">{{ detail.partner_name }}（#{{ detail.subject_id }}）</ElDescriptionsItem>
          <ElDescriptionsItem label="投诉企业">{{ detail.client_name || detail.client_company_id || '平台立案' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="关系">{{ { COOP: '合作', DELEGATION: '委托', PLATFORM: '平台立案' }[detail.relation_type as string] ?? detail.relation_type }} {{ detail.relation_ref ?? '' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="类型">{{ COMPLAINT_TYPES[detail.type] }} · {{ SEVERITY[detail.severity]?.label }}</ElDescriptionsItem>
          <ElDescriptionsItem label="处理期限">
            <span v-if="['CLOSED', 'WITHDRAWN', 'NOT_ACCEPTED'].includes(detail.status)">已处理完</span>
            <ElTag v-else :type="slaText(detail.sla_due_at).type" size="small">{{ slaText(detail.sla_due_at).text }}</ElTag>
          </ElDescriptionsItem>
          <ElDescriptionsItem label="结论">{{ detail.ruling ? RULINGS[detail.ruling]?.label : '-' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="说明" :span="2">{{ detail.content }}</ElDescriptionsItem>
          <ElDescriptionsItem v-if="detail.ruling_note" label="裁定说明" :span="2">{{ detail.ruling_note }}</ElDescriptionsItem>
          <ElDescriptionsItem label="证据" :span="2">
            <EvidenceList v-if="detail.evidence?.length" :items="detail.evidence" />
            <span v-else class="muted">无</span>
          </ElDescriptionsItem>
          <ElDescriptionsItem v-if="detail.penalty" label="处罚单" :span="2">
            {{ detail.penalty.penalty_no }} · {{ PENALTY_ORDER_STATUS[detail.penalty.status] ?? detail.penalty.status }} · 限制措施：{{ PENALTY_ACTION[detail.penalty.status_action] ?? detail.penalty.status_action }}
            <span v-if="detail.penalty.bill_no"> · 违约账单 {{ detail.penalty.bill_no }}</span>
          </ElDescriptionsItem>
        </ElDescriptions>
        <div class="actions">
          <ElButton v-if="canAct.accept" type="primary" @click="doAction('accept')">受理</ElButton>
          <ElButton v-if="canAct.reject" @click="doAction('reject')">不予受理</ElButton>
          <ElButton v-if="canAct.defense" type="primary" @click="doAction('request-defense')">通知伙伴申辩</ElButton>
          <ElButton v-if="canAct.mediate" @click="doAction('mediate')">发起调解</ElButton>
          <ElButton v-if="canAct.rule" type="warning" @click="openRule">裁定</ElButton>
          <ElButton v-if="canAct.close" @click="doAction('close')">结案</ElButton>
          <ElButton
            v-if="detail.ruling === 'UPHELD' || detail.ruling === 'PARTIAL'"
            type="danger"
            plain
            @click="openBill({ subject_id: detail.subject_id, complaint_no: detail.complaint_no })"
          >
            追加违约账单
          </ElButton>
        </div>
        <div class="section-title">时间线</div>
        <ElTimeline>
          <ElTimelineItem v-for="(log, i) in detail.logs ?? []" :key="i" :timestamp="formatTime(log.created_at)" placement="top">
            <b>{{ { COMPANY: '企业', PARTNER: '伙伴', PLATFORM: '平台', SYSTEM: '系统' }[log.actor_type] ?? log.actor_type }}</b> · {{ log.action }}
            <div v-if="log.content" class="muted">{{ log.content }}</div>
            <EvidenceList v-if="log.attachments?.length" :items="log.attachments" />
          </ElTimelineItem>
        </ElTimeline>
      </template>
    </ElDrawer>

    <!-- 裁定 -->
    <ElDialog v-model="ruleDialog" title="裁定" width="560px">
      <ElForm label-width="100px">
        <ElFormItem label="结论" required>
          <ElSelect v-model="ruling.ruling">
            <ElOption v-for="(v, k) in RULINGS" :key="k" :label="v.label" :value="k" />
          </ElSelect>
        </ElFormItem>
        <template v-if="ruling.ruling === 'UPHELD' || ruling.ruling === 'PARTIAL'">
          <ElFormItem label="严重度">
            <ElSelect v-model="ruling.severity">
              <ElOption v-for="(v, k) in SEVERITY" :key="k" :label="v.label" :value="k" />
            </ElSelect>
          </ElFormItem>
          <ElFormItem label="扣分事件">
            <ElInput v-model="ruling.event_type_code" :placeholder="`默认 ${DEFAULT_EVENT[ruling.severity ?? 'MINOR']}（部分成立按一半）`" />
          </ElFormItem>
          <ElFormItem label="违约金（元）">
            <ElInputNumber v-model="ruling.penalty_yuan" :min="0" :precision="2" :step="100" />
            <span class="muted ml-8px">&gt; 0 时生成待复核的违约账单（双人）</span>
          </ElFormItem>
          <ElFormItem label="状态建议">
            <ElSelect v-model="ruling.status_action">
              <ElOption label="无" value="NONE" />
              <ElOption label="限制（停公海、主动联系）" value="RESTRICT" />
              <ElOption label="冻结" value="FREEZE" />
              <ElOption label="进入清退评审" value="EXPEL_REVIEW" />
            </ElSelect>
            <span class="muted ml-8px">按处罚规则的执行方式处理；终局后才执行</span>
          </ElFormItem>
        </template>
        <ElFormItem label="裁定说明" required>
          <ElInput v-model="ruling.note" type="textarea" :rows="4" maxlength="2000" show-word-limit />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="ruleDialog = false">取消</ElButton>
        <ElButton type="primary" @click="submitRule">提交裁定</ElButton>
      </template>
    </ElDialog>

    <!-- 平台立案 -->
    <ElDialog v-model="createDialog" title="平台代建 / 主动立案" width="560px">
      <ElForm label-width="100px">
        <ElFormItem label="伙伴主体 ID" required><ElInputNumber v-model="createForm.subject_id" :min="1" :controls="false" /></ElFormItem>
        <ElFormItem label="投诉类型">
          <ElSelect v-model="createForm.type">
            <ElOption v-for="(v, k) in COMPLAINT_TYPES" :key="k" :label="v" :value="k" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="关系">
          <ElSelect v-model="createForm.relation_type" clearable placeholder="风控主动立案可不填" style="width: 160px">
            <ElOption label="合作" value="COOP" />
            <ElOption label="委托" value="DELEGATION" />
          </ElSelect>
          <ElInput v-model="createForm.relation_ref" placeholder="合作 / 委托 ID" style="width: 160px" class="ml-8px" />
        </ElFormItem>
        <ElFormItem label="代建企业 ID"><ElInputNumber v-model="createForm.client_company_id" :min="1" :controls="false" /></ElFormItem>
        <ElFormItem label="情况说明" required><ElInput v-model="createForm.content" type="textarea" :rows="4" /></ElFormItem>
        <ElFormItem label="证据"><ElInput v-model="createForm.evidence" type="textarea" :rows="2" placeholder="一行一个" /></ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="createDialog = false">取消</ElButton>
        <ElButton type="primary" @click="submitCreate">立案</ElButton>
      </template>
    </ElDialog>

    <!-- 新增违约账单 -->
    <ElDialog v-model="billDialog" title="新增违约账单" width="580px">
      <ElAlert
        type="warning"
        :closable="false"
        show-icon
        class="mb-12px"
        title="提交后需另一位平台管理员复核才生效。生效后 billing 先冻结金额（企业余额 → 保证金），申诉期满或申诉驳回才正式扣，不够的挂待缴并打「欠费」标记。"
      />
      <ElForm label-width="100px">
        <ElFormItem label="伙伴主体 ID" required><ElInputNumber v-model="billForm.subject_id" :min="1" :controls="false" /></ElFormItem>
        <ElFormItem label="身份 ID"><ElInputNumber v-model="billForm.membership_id" :min="1" :controls="false" placeholder="选填" /></ElFormItem>
        <ElFormItem label="金额（元）" required><ElInputNumber v-model="billForm.amount_yuan" :min="0" :precision="2" :step="500" /></ElFormItem>
        <ElFormItem label="违约类型" required><ElInput v-model="billForm.violation_type" placeholder="如：私下导流、违约退出、泄露客户数据" /></ElFormItem>
        <ElFormItem label="说明" required><ElInput v-model="billForm.description" type="textarea" :rows="3" maxlength="1000" show-word-limit /></ElFormItem>
        <ElFormItem label="证据"><ElInput v-model="billForm.evidence" type="textarea" :rows="2" placeholder="文件编号或链接，一行一个" /></ElFormItem>
        <ElFormItem label="关联投诉"><ElInput v-model="billForm.complaint_no" placeholder="投诉单号（选填）" /></ElFormItem>
        <ElFormItem label="附带扣分">
          <ElSwitch v-model="billForm.with_points" />
          <ElInputNumber v-if="billForm.with_points" v-model="billForm.score_points" :min="-100" :max="-0.5" :step="0.5" class="ml-8px" />
        </ElFormItem>
        <ElFormItem label="附带标记">
          <ElSelect v-model="billForm.flag" clearable placeholder="不打标记" style="width: 220px">
            <ElOption v-for="(v, k) in FLAGS" :key="k" :label="v" :value="k" />
          </ElSelect>
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="billDialog = false">取消</ElButton>
        <ElButton type="primary" @click="submitBill">提交复核</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
.toolbar {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 12px;
  .switch {
    font-size: 13px;
  }
}
.flex-1 {
  flex: 1;
}
.pager {
  margin-top: 12px;
  justify-content: flex-end;
}
.muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
.danger {
  color: var(--el-color-danger);
}
.actions {
  margin: 12px 0;
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.section-title {
  margin: 16px 0 8px;
  font-weight: 600;
}
</style>
