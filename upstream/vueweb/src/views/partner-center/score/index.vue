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
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElRate,
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
  ElTimeline,
  ElTimelineItem,
} from 'element-plus';
import type {
  Appeal,
  Complaint,
  MembershipOption,
  ModelInfo,
  Penalty,
  PenaltyBill,
  Review,
  ScoreEvent,
  ScoreView,
  Trend,
} from '@/service/api/partner-score';
import {
  APPEAL_STATUS,
  APPEAL_TARGETS,
  BILL_STATUS,
  COMPLAINT_STATUS,
  COMPLAINT_TYPES,
  PENALTY_ACTION,
  PENALTY_ORDER_STATUS,
  PENALTY_SOURCE,
  RULINGS,
  createAppeal,
  fetchMyAppeals,
  fetchMyEvents,
  fetchMyMemberships,
  fetchMyModel,
  fetchMyPenalties,
  fetchMyScore,
  fetchMyTrend,
  fetchReceivedComplaint,
  fetchReceivedComplaints,
  fetchReceivedReviews,
  formatCents,
  formatDate,
  formatTime,
  isCode,
  replyReview,
  splitLines,
  submitDefense,
} from '@/service/api/partner-score';
import ScorePanel from './components/score-panel.vue';

/**
 * 合作伙伴中心 → 我的评分（契约 §8 partner-center_score；P4 §7.1）。
 *
 * 伙伴看得到完整拆解：总分、分档、维度与指标、奖惩明细（可申诉）、改进建议、标签差距、即将生效的模型。
 * 下面几个标签页：收到的评价（回复 1 次）、被投诉（申辩）、处罚单与违约账单（申诉）、我的申诉。
 * 多身份伙伴每个「身份 × 角色」一个分，用顶部下拉切换；不传 membership_id 时后端给默认身份。
 */
defineOptions({ name: 'PartnerCenterScore' });

type Tab = 'score' | 'reviews' | 'complaints' | 'penalties' | 'appeals' | 'model';

const activeTab = ref<Tab>('score');
const memberships = ref<MembershipOption[]>([]);
const membershipId = ref<number | null>(null);
const loading = ref(false);
const notPartner = ref(false);

const score = ref<ScoreView | null>(null);
const trend = ref<Trend | null>(null);
const events = ref<ScoreEvent[]>([]);
const model = ref<ModelInfo | null>(null);

async function loadScore() {
  loading.value = true;
  try {
    const [s, t, ev, m] = await Promise.all([
      fetchMyScore(membershipId.value),
      fetchMyTrend(membershipId.value, 90).catch(() => null),
      fetchMyEvents(membershipId.value).catch(() => [] as ScoreEvent[]),
      fetchMyModel(membershipId.value).catch(() => null),
    ]);
    score.value = s;
    if (!membershipId.value) membershipId.value = s.membership_id;
    trend.value = t;
    events.value = ev;
    model.value = m;
  } catch (e) {
    if (isCode(e, 'PARTNER_NOT_FOUND')) notPartner.value = true;
    else handlePartnerError(e, '加载评分失败');
  } finally {
    loading.value = false;
  }
}

// ---------------- 收到的评价 ----------------
const reviews = ref<Review[]>([]);
const reviewsTotal = ref(0);
const reviewsPage = ref(1);
async function loadReviews() {
  try {
    const r = await fetchReceivedReviews(reviewsPage.value);
    reviews.value = r.items;
    reviewsTotal.value = r.total;
  } catch (e) {
    handlePartnerError(e, '加载评价失败');
  }
}
async function onReply(r: Review) {
  try {
    const { value } = await ElMessageBox.prompt('每条评价只能回复 1 次，7 天内可编辑；请文明回复。', r.reply ? '编辑回复' : '回复评价', {
      inputType: 'textarea',
      inputValue: r.reply ?? '',
      inputValidator: (v) => (v && v.trim().length > 0 && v.length <= 500) || '请填写 1–500 字',
    });
    await replyReview(r.id, value.trim());
    ElMessage.success('已回复');
    await loadReviews();
  } catch (e) {
    if (e === 'cancel' || e === 'close') return;
    handlePartnerError(e, '回复失败');
  }
}

// ---------------- 被投诉 ----------------
const complaints = ref<Complaint[]>([]);
const complaintsTotal = ref(0);
const complaintsPage = ref(1);
const complaintDetail = ref<Complaint | null>(null);
const complaintDrawer = ref(false);
const defense = reactive({ content: '', evidence: '' });
async function loadComplaints() {
  try {
    const r = await fetchReceivedComplaints(complaintsPage.value);
    complaints.value = r.items;
    complaintsTotal.value = r.total;
  } catch (e) {
    handlePartnerError(e, '加载投诉失败');
  }
}
async function openComplaint(no: string) {
  complaintDrawer.value = true;
  complaintDetail.value = null;
  defense.content = '';
  defense.evidence = '';
  try {
    complaintDetail.value = await fetchReceivedComplaint(no);
    if (complaintDetail.value.penalty) await loadAppeals();
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}
async function doDefense() {
  if (!complaintDetail.value) return;
  if (defense.content.trim().length < 5) {
    ElMessage.warning('请填写申辩说明');
    return;
  }
  try {
    complaintDetail.value = await submitDefense(complaintDetail.value.complaint_no, defense.content.trim(), splitLines(defense.evidence));
    defense.content = '';
    defense.evidence = '';
    ElMessage.success('申辩已提交，等平台处理');
    await loadComplaints();
  } catch (e) {
    handlePartnerError(e, '提交失败');
  }
}

// ---------------- 处罚单、违约账单、申诉 ----------------
const penalties = ref<Penalty[]>([]);
const bills = ref<PenaltyBill[]>([]);
const appeals = ref<Appeal[]>([]);
async function loadPenalties() {
  try {
    const r = await fetchMyPenalties();
    penalties.value = r.penalties;
    bills.value = r.bills;
  } catch (e) {
    handlePartnerError(e, '加载处罚失败');
  }
}
async function loadAppeals() {
  try {
    appeals.value = await fetchMyAppeals();
  } catch (e) {
    handlePartnerError(e, '加载申诉失败');
  }
}

const appealDialog = ref(false);
const appealSaving = ref(false);
const appealForm = reactive({
  target_type: 'SCORE_EVENT' as Api.PartnerScore.AppealTarget,
  target_id: '',
  summary: '',
  reason: '',
  evidence: '',
});
function openAppeal(type: Api.PartnerScore.AppealTarget, id: string | number, summary: string) {
  appealForm.target_type = type;
  appealForm.target_id = String(id);
  appealForm.summary = summary;
  appealForm.reason = '';
  appealForm.evidence = '';
  appealDialog.value = true;
}
async function submitAppeal() {
  if (appealForm.reason.trim().length < 10) {
    ElMessage.warning('请把申诉理由写清楚（至少 10 个字）');
    return;
  }
  appealSaving.value = true;
  try {
    await createAppeal({
      membership_id: membershipId.value,
      target_type: appealForm.target_type,
      target_id: appealForm.target_id,
      reason: appealForm.reason.trim(),
      evidence: splitLines(appealForm.evidence),
    });
    ElMessage.success('申诉已提交，复核期间相关扣款只冻结不划走');
    appealDialog.value = false;
    await Promise.all([loadScore(), loadPenalties(), loadAppeals()]);
  } catch (e) {
    handlePartnerError(e, '提交失败');
  } finally {
    appealSaving.value = false;
  }
}

function canAppealUntil(due: string | null | undefined) {
  return !due || new Date(due).getTime() > Date.now();
}

/** 同一张单只能申诉一次，申诉过就不再显示「申诉」按钮 */
const appealed = (type: Api.PartnerScore.AppealTarget, id: string | number) =>
  appeals.value.some(a => a.target_type === type && String(a.target_id) === String(id));
const defended = computed(() => (complaintDetail.value?.logs ?? []).some(l => l.actor_type === 'PARTNER'));

function onTab(name: string | number) {
  if (name === 'reviews') void loadReviews();
  else if (name === 'complaints') void loadComplaints();
  else if (name === 'penalties') void Promise.all([loadPenalties(), loadAppeals()]);
  else if (name === 'appeals') void loadAppeals();
}

const route = useRoute();
const TABS: Tab[] = ['score', 'reviews', 'complaints', 'penalties', 'appeals', 'model'];

onMounted(async () => {
  try {
    memberships.value = await fetchMyMemberships();
  } catch {
    memberships.value = [];
  }
  await loadScore();
  // 入口参数（J 包：钱包页「违约账单申诉」跳 partner-center_score?tab=appeals&penalty=<账单号>）
  const tab = typeof route.query.tab === 'string' ? (route.query.tab as Tab) : null;
  if (tab && TABS.includes(tab)) {
    activeTab.value = tab;
    onTab(tab);
  }
  const penaltyNo = typeof route.query.penalty === 'string' ? route.query.penalty : '';
  if (penaltyNo) {
    activeTab.value = 'appeals';
    onTab('appeals');
    openAppeal('PENALTY_BILL', penaltyNo, `违约账单 ${penaltyNo}`);
  }
  openFromLink();
});

/** 待办、通知点过来带着 ?tab=complaints&no=<投诉单号>：直接打开那张单 */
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
  }
);
</script>

<template>
  <div class="score-page">
    <ElCard shadow="never">
      <div class="head">
        <div>
          <div class="title">评分与投诉</div>
          <div class="sub">分数只给你和平台看；企业端只看到标签、星级和客观指标区间。</div>
        </div>
        <div class="head-right">
          <ElSelect
            v-if="memberships.length > 1"
            v-model="membershipId"
            style="width: 200px"
            placeholder="选择身份"
            @change="loadScore"
          >
            <ElOption v-for="m in memberships" :key="m.membership_id" :label="m.role_name || m.role_code" :value="m.membership_id" />
          </ElSelect>
          <ElButton @click="loadScore">刷新</ElButton>
        </div>
      </div>
    </ElCard>

    <ElEmpty v-if="notPartner" description="当前企业还不是合作伙伴" />

    <ElCard v-else shadow="never" v-loading="loading">
      <ElTabs v-model="activeTab" @tab-change="onTab">
        <ElTabPane label="评分拆解" name="score">
          <ScorePanel
            v-if="score"
            :score="score"
            :trend="trend"
            :events="events"
            @appeal="(ev: ScoreEvent) => openAppeal('SCORE_EVENT', ev.id, `${ev.type_name} ${ev.points}`)"
          />
          <ElEmpty v-else-if="!loading" description="暂无评分数据" />
        </ElTabPane>

        <ElTabPane label="评分规则" name="model">
          <template v-if="model?.active">
            <ElDescriptions :column="3" border size="small">
              <ElDescriptionsItem label="当前版本">v{{ model.active.version }}</ElDescriptionsItem>
              <ElDescriptionsItem label="生效时间">{{ formatTime(model.active.effective_at) }}</ElDescriptionsItem>
              <ElDescriptionsItem label="新入驻初始分">{{ model.active.config.initial }}</ElDescriptionsItem>
              <ElDescriptionsItem label="加分上限">{{ model.active.config.b_max }}</ElDescriptionsItem>
              <ElDescriptionsItem label="保护期">{{ model.active.config.protect_days }} 天</ElDescriptionsItem>
              <ElDescriptionsItem label="分档线">
                S ≥ {{ model.active.config.bands.S }} · A ≥ {{ model.active.config.bands.A }} · B ≥ {{ model.active.config.bands.B }} · C ≥
                {{ model.active.config.bands.C }}
              </ElDescriptionsItem>
            </ElDescriptions>
            <ElTable :data="model.active.config.dims.filter((d) => d.enabled)" size="small" class="mt-12px">
              <ElTableColumn label="维度" prop="name" />
              <ElTableColumn label="权重" prop="weight" width="80" />
              <ElTableColumn label="窗口" width="100">
                <template #default="{ row }">{{ row.window_days }} 天</template>
              </ElTableColumn>
              <ElTableColumn label="指标">
                <template #default="{ row }">{{ row.indicators.filter((i: Api.PartnerScore.IndicatorConfig) => i.enabled).map((i: Api.PartnerScore.IndicatorConfig) => i.name).join('、') }}</template>
              </ElTableColumn>
            </ElTable>
            <ElTable :data="model.active.event_types.filter((e) => e.enabled)" size="small" class="mt-12px">
              <ElTableColumn label="奖惩事件" prop="name" min-width="160" />
              <ElTableColumn label="分值" prop="points" width="80" />
              <ElTableColumn label="全额 / 衰减" width="130">
                <template #default="{ row }">{{ row.full_days }} / {{ row.decay_days }} 天</template>
              </ElTableColumn>
              <ElTableColumn label="30 天上限" width="100">
                <template #default="{ row }">{{ row.cap_30d ?? '不限' }}</template>
              </ElTableColumn>
              <ElTableColumn label="可申诉" width="80">
                <template #default="{ row }">{{ row.appealable ? '是' : '否' }}</template>
              </ElTableColumn>
            </ElTable>
          </template>
          <ElAlert
            v-if="model?.upcoming"
            type="warning"
            show-icon
            :closable="false"
            class="mt-12px"
            :title="`新版评分规则 v${model.upcoming.version} 将于 ${formatTime(model.upcoming.effective_at)} 生效${
              model.upcoming.estimate_total !== null ? `，按新规则你的预估分为 ${model.upcoming.estimate_total.toFixed(1)}` : ''
            }。已产生的奖惩分值不追溯。`"
          />
          <ElEmpty v-if="!model?.active" description="暂无规则信息" />
        </ElTabPane>

        <ElTabPane label="收到的评价" name="reviews">
          <ElTable :data="reviews" stripe>
            <ElTableColumn label="企业" prop="client_name" min-width="140" />
            <ElTableColumn label="星级" width="150">
              <template #default="{ row }"><ElRate :model-value="row.stars" disabled /></template>
            </ElTableColumn>
            <ElTableColumn label="内容" min-width="260">
              <template #default="{ row }">
                <div>
                  <ElTag v-for="t in row.tags" :key="t" size="small" class="mr-4px">{{ t }}</ElTag>
                  <ElTag v-if="row.counted === false" size="small" type="info">不计分</ElTag>
                </div>
                <div>{{ row.content || '（无文字）' }}</div>
                <div v-if="row.append_content" class="muted">追评：{{ row.append_content }}</div>
                <div v-if="row.reply" class="reply">我的回复：{{ row.reply }}</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="时间" width="110">
              <template #default="{ row }">{{ formatDate(row.created_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="操作" width="140" fixed="right">
              <template #default="{ row }">
                <ElButton v-if="row.can_reply" link type="primary" @click="onReply(row)">{{ row.reply ? '编辑回复' : '回复' }}</ElButton>
                <ElButton v-if="row.can_appeal" link type="warning" @click="openAppeal('REVIEW', row.id, `评价 ${row.stars} 星`)">申诉</ElButton>
              </template>
            </ElTableColumn>
            <template #empty><ElEmpty description="还没有评价" /></template>
          </ElTable>
          <ElPagination
            v-if="reviewsTotal > 20"
            v-model:current-page="reviewsPage"
            class="pager"
            layout="total, prev, pager, next"
            :total="reviewsTotal"
            :page-size="20"
            @current-change="loadReviews"
          />
        </ElTabPane>

        <ElTabPane label="被投诉" name="complaints">
          <ElTable :data="complaints" stripe @row-click="(r: Complaint) => openComplaint(r.complaint_no)">
            <ElTableColumn label="单号" prop="complaint_no" width="180" />
            <ElTableColumn label="企业" prop="client_name" min-width="140" />
            <ElTableColumn label="类型" min-width="150">
              <template #default="{ row }">{{ COMPLAINT_TYPES[row.type as Api.PartnerScore.ComplaintType] ?? row.type }}</template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="150">
              <template #default="{ row }">
                <ElTag :type="COMPLAINT_STATUS[row.status as Api.PartnerScore.ComplaintStatus]?.type">
                  {{ COMPLAINT_STATUS[row.status as Api.PartnerScore.ComplaintStatus]?.label ?? row.status }}
                </ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="申辩截止" width="160">
              <template #default="{ row }">{{ formatTime(row.defense_due_at) }}</template>
            </ElTableColumn>
            <template #empty><ElEmpty description="没有投诉" /></template>
          </ElTable>
          <ElPagination
            v-if="complaintsTotal > 20"
            v-model:current-page="complaintsPage"
            class="pager"
            layout="total, prev, pager, next"
            :total="complaintsTotal"
            :page-size="20"
            @current-change="loadComplaints"
          />
        </ElTabPane>

        <ElTabPane label="处罚与违约账单" name="penalties">
          <div class="section-title">处罚单</div>
          <ElTable :data="penalties" size="small">
            <ElTableColumn label="处罚单号" prop="penalty_no" width="180" />
            <ElTableColumn label="来源" width="160">
              <template #default="{ row }">{{ PENALTY_SOURCE[row.source] ?? row.source }} {{ row.source_ref ?? '' }}</template>
            </ElTableColumn>
            <ElTableColumn label="限制措施" width="180">
              <template #default="{ row }">{{ PENALTY_ACTION[row.status_action] ?? row.status_action }}</template>
            </ElTableColumn>
            <ElTableColumn label="申诉截止" width="160">
              <template #default="{ row }">{{ formatTime(row.appeal_due_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="110">
              <template #default="{ row }">
                <ElTag :type="row.status === 'REVOKED' ? 'success' : row.status === 'FINAL' ? 'danger' : 'warning'">
                  {{ row.status === 'PENDING_FINAL' && appealed('PENALTY', row.penalty_no) ? '申诉复核中' : (PENALTY_ORDER_STATUS[row.status] ?? row.status) }}
                </ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="操作" width="90">
              <template #default="{ row }">
                <ElButton
                  v-if="row.status === 'PENDING_FINAL' && canAppealUntil(row.appeal_due_at) && !appealed('PENALTY', row.penalty_no)"
                  link
                  type="primary"
                  @click="openAppeal('PENALTY', row.penalty_no, `处罚单 ${row.penalty_no}`)"
                >
                  申诉
                </ElButton>
              </template>
            </ElTableColumn>
            <template #empty><ElEmpty description="没有处罚单" :image-size="60" /></template>
          </ElTable>

          <div class="section-title">违约账单</div>
          <ElAlert
            type="info"
            :closable="false"
            show-icon
            title="违约账单生效后先冻结对应金额，申诉期满或申诉驳回才正式扣款（先扣企业余额、再扣保证金），不够的部分挂待缴，逾期会打「欠费」限制标记。"
            class="mb-8px"
          />
          <ElTable :data="bills" size="small">
            <ElTableColumn label="账单号" prop="bill_no" width="180" />
            <ElTableColumn label="金额" width="120">
              <template #default="{ row }">{{ formatCents(row.amount_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="违约类型 / 说明" min-width="220">
              <template #default="{ row }">
                <div>{{ row.violation_type }}</div>
                <div class="muted">{{ row.description }}</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="冻结 / 已扣 / 待缴" width="230">
              <template #default="{ row }">
                {{ formatCents(row.frozen_cents) }} / {{ formatCents(row.deducted_cents) }} /
                <span :class="row.arrears_cents > 0 ? 'minus' : ''">{{ formatCents(row.arrears_cents) }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="附带" width="140">
              <template #default="{ row }">
                <span v-if="row.score_points">扣 {{ Math.abs(row.score_points) }} 分</span>
                <PartnerStatusTag v-if="row.flag" :flags="[row.flag]" />
              </template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="140">
              <template #default="{ row }">
                <ElTag :type="BILL_STATUS[row.status as PenaltyBill['status']]?.type">{{ BILL_STATUS[row.status as PenaltyBill['status']]?.label ?? row.status }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="申诉截止" width="160">
              <template #default="{ row }">
                {{ formatTime(row.appeal_due_at) }}
                <div v-if="row.held_by_penalty" class="muted">对应处罚单未终局，暂不扣款</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="操作" width="90" fixed="right">
              <template #default="{ row }">
                <ElButton
                  v-if="row.status === 'FROZEN' && canAppealUntil(row.appeal_due_at) && !appealed('PENALTY_BILL', row.bill_no)"
                  link
                  type="primary"
                  @click="openAppeal('PENALTY_BILL', row.bill_no, `违约账单 ${row.bill_no}（${formatCents(row.amount_cents)}）`)"
                >
                  申诉
                </ElButton>
              </template>
            </ElTableColumn>
            <template #empty><ElEmpty description="没有违约账单" :image-size="60" /></template>
          </ElTable>
        </ElTabPane>

        <ElTabPane label="我的申诉" name="appeals">
          <ElTable :data="appeals" stripe>
            <ElTableColumn label="申诉单号" prop="appeal_no" width="180" />
            <ElTableColumn label="对象" min-width="200">
              <template #default="{ row }">{{ APPEAL_TARGETS[row.target_type as Appeal['target_type']] }} · {{ row.target_summary || row.target_id }}</template>
            </ElTableColumn>
            <ElTableColumn label="理由" prop="reason" min-width="200" show-overflow-tooltip />
            <ElTableColumn label="状态" width="110">
              <template #default="{ row }">
                <ElTag :type="APPEAL_STATUS[row.status as Appeal['status']]?.type">{{ APPEAL_STATUS[row.status as Appeal['status']]?.label }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="复核说明" prop="result_note" min-width="160" show-overflow-tooltip />
            <ElTableColumn label="复核截止" width="160">
              <template #default="{ row }">{{ formatTime(row.due_at) }}</template>
            </ElTableColumn>
            <template #empty><ElEmpty description="没有申诉" /></template>
          </ElTable>
        </ElTabPane>
      </ElTabs>
    </ElCard>

    <ElDialog v-model="appealDialog" title="提交申诉" width="520px" destroy-on-close>
      <ElAlert type="info" :closable="false" show-icon title="同一对象只能申诉一次，复核结果为终局；复核期间扣分照常计入但标「申诉中」，扣款只冻结不划走。" class="mb-12px" />
      <ElForm label-width="80px">
        <ElFormItem label="申诉对象">{{ APPEAL_TARGETS[appealForm.target_type] }} · {{ appealForm.summary }}</ElFormItem>
        <ElFormItem label="理由" required>
          <ElInput v-model="appealForm.reason" type="textarea" :rows="4" maxlength="1000" show-word-limit />
        </ElFormItem>
        <ElFormItem label="证据">
          <ElInput v-model="appealForm.evidence" type="textarea" :rows="2" placeholder="文件编号或链接，一行一个（选填）" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="appealDialog = false">取消</ElButton>
        <ElButton type="primary" :loading="appealSaving" @click="submitAppeal">提交</ElButton>
      </template>
    </ElDialog>

    <ElDrawer v-model="complaintDrawer" title="投诉详情" size="600px">
      <template v-if="complaintDetail">
        <ElDescriptions :column="2" border size="small">
          <ElDescriptionsItem label="单号">{{ complaintDetail.complaint_no }}</ElDescriptionsItem>
          <ElDescriptionsItem label="类型">{{ COMPLAINT_TYPES[complaintDetail.type] ?? complaintDetail.type }}</ElDescriptionsItem>
          <ElDescriptionsItem label="状态">{{ COMPLAINT_STATUS[complaintDetail.status]?.label ?? complaintDetail.status }}</ElDescriptionsItem>
          <ElDescriptionsItem label="结论">{{ complaintDetail.ruling ? RULINGS[complaintDetail.ruling]?.label : '-' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="企业说明" :span="2">{{ complaintDetail.content }}</ElDescriptionsItem>
          <ElDescriptionsItem v-if="complaintDetail.evidence?.length" label="企业附件" :span="2"><EvidenceList :items="complaintDetail.evidence" /></ElDescriptionsItem>
          <ElDescriptionsItem v-if="complaintDetail.ruling_note" label="裁定说明" :span="2">{{ complaintDetail.ruling_note }}</ElDescriptionsItem>
          <ElDescriptionsItem label="申辩截止">{{ formatTime(complaintDetail.defense_due_at) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="申诉截止">{{ formatTime(complaintDetail.appeal_due_at) }}</ElDescriptionsItem>
        </ElDescriptions>
        <div class="section-title">处理记录</div>
        <ElTimeline>
          <ElTimelineItem v-for="(log, i) in complaintDetail.logs ?? []" :key="i" :timestamp="formatTime(log.created_at)" placement="top">
            <b>{{ { COMPANY: '企业', PARTNER: '我方', PLATFORM: '平台', SYSTEM: '系统' }[log.actor_type] ?? log.actor_type }}</b> · {{ log.action }}
            <div v-if="log.content" class="muted">{{ log.content }}</div>
          </ElTimelineItem>
        </ElTimeline>
        <template v-if="complaintDetail.status === 'DEFENDING'">
          <div class="section-title">{{ defended ? `申辩已提交。还有要补充的，可以在 ${formatTime(complaintDetail.defense_due_at)} 前继续提交` : `提交申辩（截止 ${formatTime(complaintDetail.defense_due_at)}，超时视为放弃申辩）` }}</div>
          <ElInput v-model="defense.content" type="textarea" :rows="4" maxlength="2000" show-word-limit placeholder="说明情况" />
          <ElInput v-model="defense.evidence" type="textarea" :rows="2" placeholder="证据文件编号或链接，一行一个" class="mt-8px" />
          <ElButton type="primary" class="mt-8px" @click="doDefense">{{ defended ? '补充申辩' : '提交申辩' }}</ElButton>
        </template>
        <ElButton
          v-if="complaintDetail.penalty && complaintDetail.penalty.status === 'PENDING_FINAL' && canAppealUntil(complaintDetail.penalty.appeal_due_at) && !appealed('PENALTY', complaintDetail.penalty.penalty_no)"
          type="warning"
          class="mt-8px"
          @click="openAppeal('PENALTY', complaintDetail.penalty.penalty_no, `处罚单 ${complaintDetail.penalty.penalty_no}`)"
        >
          对处罚申诉
        </ElButton>
      </template>
    </ElDrawer>
  </div>
</template>

<style scoped lang="scss">
.score-page {
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  .title {
    font-size: 18px;
    font-weight: 600;
  }
  .sub {
    margin-top: 4px;
    color: var(--el-text-color-secondary);
    font-size: 13px;
  }
  .head-right {
    display: flex;
    gap: 8px;
  }
}
.muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
.minus {
  color: var(--el-color-danger);
}
.reply {
  padding: 4px 8px;
  border-radius: 4px;
  background: var(--el-fill-color-light);
  font-size: 12px;
}
.section-title {
  margin: 16px 0 8px;
  font-weight: 600;
}
.pager {
  margin-top: 12px;
  justify-content: flex-end;
}
</style>
