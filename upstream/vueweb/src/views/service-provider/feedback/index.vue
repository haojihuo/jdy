<script setup lang="ts">
import { handlePartnerError } from '@/components/partner';
import EvidenceList from '@/components/partner/evidence-list.vue';
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElCheckTag,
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
  ElStep,
  ElSteps,
  ElSwitch,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
  ElTimeline,
  ElTimelineItem,
} from 'element-plus';
import type { Complaint, Review, ReviewTask, TargetResolve } from '@/service/api/partner-score';
import {
  DIM_STAR_LABELS,
  REVIEW_STATUS,
  REVIEW_TAGS_NEGATIVE,
  REVIEW_TAGS_POSITIVE,
  TRIGGER_TYPES,
  acceptMediation,
  appendReview,
  createReview,
  errorText,
  fetchMyComplaint,
  fetchMyComplaints,
  fetchMyReviews,
  fetchReviewTasks,
  formatDate,
  formatTime,
  resolveTarget,
  supplementComplaint,
  updateReview,
  withdrawComplaint,
} from '@/service/api/partner-score';
import ComplaintDialog from './modules/complaint-dialog.vue';
import type { UploadedFile } from './modules/complaint-text';
import { RULING_TEXT, STATUS_TEXT, TYPE_TEXT, isOpen, logText, progressText, stepOf } from './modules/complaint-text';
import EvidenceUpload from './modules/evidence-upload.vue';

/**
 * 服务商 → 我的评价与投诉（契约 §8 service-provider_feedback；P4 §5、§7.2）。
 *
 * 三个标签：待评价（合作结束 / 委托验收 / 周期评价触发，30 天内可评，不评不默认好评）、我的评价（30 天内改 1 次、90 天内追评 1 次）、
 * 我的投诉（受理 → 申辩 → 裁定 → 申诉复核 → 结案，进度条 + 时间线；给客户看的文字在 modules/complaint-text.ts）。
 *
 * 「发起投诉」按钮打开 modules/complaint-dialog.vue，从合作过的服务商里选；站内通知带 ?tab=complaints&no=<单号> 直接打开那张单。
 * D、F 的页面会带 ?target=coop:<id>|delegation:<id>[&action=review|complaint] 跳过来：
 * 先调 /score/targets/resolve 问后端「这个合作 / 委托能不能评、能不能投诉」，能评就直接打开评价表单，
 * 指定了 complaint 或不能评但能投诉就打开投诉表单，都不行就把后端给的原因挂在页面顶部。
 * 能否评价 / 投诉一律以后端为准（真实服务记录、关系校验都在后端），前端只做展示。
 */
defineOptions({ name: 'ServiceProviderFeedback' });

type Tab = 'tasks' | 'reviews' | 'complaints';

const route = useRoute();
const activeTab = ref<Tab>('tasks');
const targetNotice = ref<{ type: 'warning' | 'info'; text: string } | null>(null);

// ---------------- 待评价 ----------------
const tasks = ref<ReviewTask[]>([]);
const tasksLoading = ref(false);
async function loadTasks() {
  tasksLoading.value = true;
  try {
    tasks.value = await fetchReviewTasks();
  } catch (e) {
    handlePartnerError(e, '加载待评价失败');
  } finally {
    tasksLoading.value = false;
  }
}

// ---------------- 我的评价 ----------------
const reviews = ref<Review[]>([]);
const reviewsTotal = ref(0);
const reviewsPage = ref(1);
const reviewsLoading = ref(false);
async function loadReviews() {
  reviewsLoading.value = true;
  try {
    const res = await fetchMyReviews(reviewsPage.value);
    reviews.value = res.items;
    reviewsTotal.value = res.total;
  } catch (e) {
    handlePartnerError(e, '加载评价失败');
  } finally {
    reviewsLoading.value = false;
  }
}

// ---------------- 我的投诉 ----------------
const complaints = ref<Complaint[]>([]);
const complaintsTotal = ref(0);
const complaintsPage = ref(1);
const complaintStatus = ref('');
const complaintsLoading = ref(false);
async function loadComplaints() {
  complaintsLoading.value = true;
  try {
    const res = await fetchMyComplaints({ page: complaintsPage.value, status: complaintStatus.value || undefined });
    complaints.value = res.items;
    complaintsTotal.value = res.total;
  } catch (e) {
    handlePartnerError(e, '加载投诉失败');
  } finally {
    complaintsLoading.value = false;
  }
}

function reload(tab: Tab = activeTab.value) {
  if (tab === 'tasks') return loadTasks();
  if (tab === 'reviews') return loadReviews();
  return loadComplaints();
}

// ---------------- 评价表单（新评 / 修改） ----------------
const reviewDialog = ref(false);
const reviewSaving = ref(false);
const reviewMode = ref<'create' | 'edit'>('create');
const reviewTitle = ref('');
const editingReviewId = ref<number | null>(null);
const reviewForm = reactive({
  task_id: null as number | null,
  target: '' as string,
  stars: 5,
  dim: { professional: 5, response: 5, quality: 5, communication: 5 } as Record<keyof typeof DIM_STAR_LABELS, number>,
  tags: [] as string[],
  content: '',
  anonymous: false,
  recommend: false,
});
const dimKeys = Object.keys(DIM_STAR_LABELS) as (keyof typeof DIM_STAR_LABELS)[];

function resetReviewForm() {
  reviewForm.task_id = null;
  reviewForm.target = '';
  reviewForm.stars = 5;
  dimKeys.forEach((k) => {
    reviewForm.dim[k] = 5;
  });
  reviewForm.tags = [];
  reviewForm.content = '';
  reviewForm.anonymous = false;
  reviewForm.recommend = false;
}

function openReviewForTask(task: ReviewTask) {
  if (!task.eligible) {
    ElMessage.warning(task.ineligible_reason || '暂不满足评价条件');
    return;
  }
  resetReviewForm();
  reviewMode.value = 'create';
  reviewForm.task_id = task.id;
  reviewTitle.value = `评价「${task.partner_name}」（${TRIGGER_TYPES[task.trigger_type] ?? task.trigger_type}）`;
  reviewDialog.value = true;
}

function openReviewForTarget(r: TargetResolve) {
  resetReviewForm();
  reviewMode.value = 'create';
  reviewForm.task_id = r.review.task_id ?? null;
  reviewForm.target = r.target;
  reviewTitle.value = `评价「${r.partner_name}」`;
  reviewDialog.value = true;
}

function openEditReview(r: Review) {
  resetReviewForm();
  reviewMode.value = 'edit';
  editingReviewId.value = r.id;
  reviewForm.stars = r.stars;
  dimKeys.forEach((k) => {
    reviewForm.dim[k] = r.dim_stars?.[k] ?? r.stars;
  });
  reviewForm.tags = [...(r.tags ?? [])];
  reviewForm.content = r.content ?? '';
  reviewForm.anonymous = r.anonymous;
  reviewTitle.value = `修改评价（发布后 30 天内只能改 1 次）`;
  reviewDialog.value = true;
}

function toggleTag(t: string) {
  const i = reviewForm.tags.indexOf(t);
  if (i >= 0) reviewForm.tags.splice(i, 1);
  else reviewForm.tags.push(t);
}

async function submitReview() {
  if (!reviewForm.stars) {
    ElMessage.warning('请先打总体星级');
    return;
  }
  reviewSaving.value = true;
  try {
    const payload = {
      stars: reviewForm.stars,
      dim_stars: { ...reviewForm.dim },
      tags: reviewForm.tags,
      content: reviewForm.content.trim(),
      anonymous: reviewForm.anonymous,
      recommend: reviewForm.stars === 5 && reviewForm.recommend,
    };
    if (reviewMode.value === 'edit' && editingReviewId.value) {
      await updateReview(editingReviewId.value, payload);
      ElMessage.success('已修改');
    } else {
      await createReview({ ...payload, task_id: reviewForm.task_id ?? undefined, target: reviewForm.target || undefined });
      ElMessage.success('评价已发布，感谢反馈');
    }
    reviewDialog.value = false;
    await Promise.all([loadTasks(), loadReviews()]);
  } catch (e) {
    handlePartnerError(e, '提交失败');
  } finally {
    reviewSaving.value = false;
  }
}

async function onAppend(r: Review) {
  try {
    const { value } = await ElMessageBox.prompt('追评内容（发布后 90 天内可追评 1 次）', '追加评价', {
      inputType: 'textarea',
      inputValidator: (v) => (v && v.trim().length > 0 && v.length <= 500) || '请填写 1–500 字',
    });
    await appendReview(r.id, value.trim());
    ElMessage.success('已追评');
    await loadReviews();
  } catch (e) {
    if (e === 'cancel' || e === 'close') return;
    handlePartnerError(e, '追评失败');
  }
}

// ---------------- 发起投诉 ----------------
const complaintDialog = ref(false);
const complaintPreset = ref('');

function openComplaintDialog(target = '') {
  complaintPreset.value = target;
  complaintDialog.value = true;
}

/** 提交成功：切到「我的投诉」并打开这张单，马上能看到进度 */
async function onComplaintSubmitted(c: Complaint) {
  showComplaint(c.complaint_no);
  complaintStatus.value = '';
  complaintsPage.value = 1;
  await loadComplaints();
}

function showComplaint(no: string) {
  activeTab.value = 'complaints';
  void openComplaint(no);
}

// ---------------- 投诉详情 ----------------
const detailVisible = ref(false);
const detail = ref<Complaint | null>(null);
const detailLoading = ref(false);
const supplementText = ref('');
const supplementFiles = ref<UploadedFile[]>([]);
const supplementUploading = ref(false);
const supplementSaving = ref(false);

async function openComplaint(no: string) {
  detail.value = null;
  supplementText.value = '';
  supplementFiles.value = [];
  detailVisible.value = true;
  detailLoading.value = true;
  try {
    detail.value = await fetchMyComplaint(no);
  } catch (e) {
    detailVisible.value = false;
    handlePartnerError(e, '加载失败');
  } finally {
    detailLoading.value = false;
  }
}

const stepError = computed(() => detail.value?.status === 'NOT_ACCEPTED' || detail.value?.status === 'WITHDRAWN');
// 撤诉 / 接受调解 / 补充只给发起人本人或企业超管、管理员（后端 can_act，缺省按可操作兼容旧接口；最终以后端 403 为准）
const canActOnDetail = computed(() => detail.value?.can_act !== false);
const canSupplement = computed(() => canActOnDetail.value && Boolean(detail.value && isOpen(detail.value)));

async function doSupplement() {
  if (!detail.value || supplementSaving.value) return;
  if (!supplementText.value.trim() && !supplementFiles.value.length) {
    ElMessage.warning('请写补充说明，或上传附件');
    return;
  }
  supplementSaving.value = true;
  try {
    detail.value = await supplementComplaint(
      detail.value.complaint_no,
      supplementText.value.trim(),
      supplementFiles.value.map((f) => f.id)
    );
    supplementText.value = '';
    supplementFiles.value = [];
    ElMessage.success('已补充，平台和服务商都能看到');
  } catch (e) {
    handlePartnerError(e, '补充失败');
  } finally {
    supplementSaving.value = false;
  }
}

async function doWithdraw() {
  if (!detail.value) return;
  try {
    const { value } = await ElMessageBox.prompt('撤回后平台不再处理，也不能恢复。问题没解决的话，可以重新投诉。', '撤回投诉', {
      inputPlaceholder: '撤回原因（选填）',
      confirmButtonText: '确认撤回',
      cancelButtonText: '先不撤回',
    });
    detail.value = await withdrawComplaint(detail.value.complaint_no, value ?? '');
    ElMessage.success('已撤回');
    await loadComplaints();
  } catch (e) {
    if (e === 'cancel' || e === 'close') return;
    handlePartnerError(e, '撤回失败');
  }
}

async function doMediation() {
  if (!detail.value) return;
  try {
    await ElMessageBox.confirm('接受调解表示你同意平台的方案，投诉会以「双方和解」结束，不再处理。', '接受调解', { type: 'warning' });
    detail.value = await acceptMediation(detail.value.complaint_no);
    ElMessage.success('已接受调解');
    await loadComplaints();
  } catch (e) {
    if (e === 'cancel' || e === 'close') return;
    handlePartnerError(e, '操作失败');
  }
}

// ---------------- ?target= 直达 ----------------
async function handleTargetQuery() {
  const q = (k: string) => (typeof route.query[k] === 'string' ? (route.query[k] as string) : '');
  // 站内通知、待办点过来：?tab=complaints&no=<投诉单号>
  if (q('tab') === 'complaints') activeTab.value = 'complaints';
  if (/^[A-Z0-9]{4,32}$/.test(q('no'))) {
    showComplaint(q('no'));
    return;
  }
  const target = q('target');
  const action = q('action');
  if (!/^(coop|delegation):.+/.test(target)) {
    if (action === 'complaint') openComplaintDialog();
    return;
  }
  try {
    const r = await resolveTarget(target);
    if (action !== 'complaint' && r.review.allowed) {
      if (r.review.existing_review_id) {
        activeTab.value = 'reviews';
        targetNotice.value = { type: 'info', text: `你已评价过「${r.partner_name}」，可在「我的评价」里修改或追评。` };
        return;
      }
      openReviewForTarget(r);
      return;
    }
    if (r.complaint.allowed && (action === 'complaint' || !r.review.allowed)) {
      openComplaintDialog(r.target);
      if (action !== 'complaint' && r.review.reason) {
        targetNotice.value = { type: 'info', text: `暂不能评价：${r.review.reason}` };
      }
      return;
    }
    if (r.complaint.open_complaint_no) {
      showComplaint(r.complaint.open_complaint_no);
      return;
    }
    const reason = action === 'complaint' ? r.complaint.reason : r.review.reason || r.complaint.reason;
    targetNotice.value = { type: 'warning', text: `「${r.partner_name}」：${reason || '暂不能评价或投诉'}` };
  } catch (e) {
    targetNotice.value = { type: 'warning', text: errorText(e, '无法打开这条合作 / 委托') };
  }
}

onMounted(async () => {
  await Promise.all([loadTasks(), loadReviews(), loadComplaints()]);
  await handleTargetQuery();
});

// 已经在本页时再点另一条通知：只是地址参数变了，页面不会重新加载
const ownPath = route.path;
watch(
  () => [route.path, route.query.target, route.query.no, route.query.action].join('|'),
  () => {
    if (route.path === ownPath) void handleTargetQuery();
  }
);
</script>

<template>
  <div class="feedback-page">
    <ElCard shadow="never" class="head-card">
      <div class="head">
        <div>
          <div class="title">我的评价与投诉</div>
          <div class="sub">合作结束后 30 天内可以评价。对合作过的服务商不满意，可以发起投诉，平台会在 2 个工作日内答复。</div>
        </div>
        <div class="head-actions">
          <ElButton @click="reload()">刷新</ElButton>
          <ElButton type="primary" @click="openComplaintDialog()">发起投诉</ElButton>
        </div>
      </div>
      <ElAlert v-if="targetNotice" :title="targetNotice.text" :type="targetNotice.type" show-icon class="mt-12px" @close="targetNotice = null" />
    </ElCard>

    <ElCard shadow="never">
      <ElTabs v-model="activeTab">
        <ElTabPane :label="`待评价${tasks.filter((t) => t.status === 'OPEN').length ? `（${tasks.filter((t) => t.status === 'OPEN').length}）` : ''}`" name="tasks">
          <ElTable v-loading="tasksLoading" :data="tasks" stripe>
            <ElTableColumn label="服务商" prop="partner_name" min-width="160" />
            <ElTableColumn label="来源" width="120">
              <template #default="{ row }">{{ TRIGGER_TYPES[row.trigger_type as ReviewTask['trigger_type']] ?? row.trigger_type }}</template>
            </ElTableColumn>
            <ElTableColumn label="评价截止" width="170">
              <template #default="{ row }">{{ formatTime(row.due_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="200">
              <template #default="{ row }">
                <ElTag v-if="row.status === 'DONE'" type="success">已评价</ElTag>
                <ElTag v-else-if="row.status === 'EXPIRED'" type="info">已过期</ElTag>
                <ElTag v-else-if="!row.eligible" type="warning">{{ row.ineligible_reason || '暂不满足评价条件' }}</ElTag>
                <ElTag v-else type="primary">待评价</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="操作" width="120" fixed="right">
              <template #default="{ row }">
                <ElButton v-if="row.status === 'OPEN'" link type="primary" :disabled="!row.eligible" @click="openReviewForTask(row)">去评价</ElButton>
              </template>
            </ElTableColumn>
            <template #empty><ElEmpty description="暂无待评价" /></template>
          </ElTable>
        </ElTabPane>

        <ElTabPane label="我的评价" name="reviews">
          <ElTable v-loading="reviewsLoading" :data="reviews" stripe>
            <ElTableColumn label="服务商" prop="partner_name" min-width="140" />
            <ElTableColumn label="星级" width="160">
              <template #default="{ row }"><ElRate :model-value="row.stars" disabled /></template>
            </ElTableColumn>
            <ElTableColumn label="内容" min-width="260">
              <template #default="{ row }">
                <div class="review-content">
                  <div>
                    <ElTag v-for="t in row.tags" :key="t" size="small" class="mr-4px">{{ t }}</ElTag>
                    <ElTag v-if="row.anonymous" size="small" type="info">匿名</ElTag>
                  </div>
                  <div>{{ row.content || '（无文字）' }}</div>
                  <div v-if="row.append_content" class="muted">追评（{{ formatDate(row.append_at) }}）：{{ row.append_content }}</div>
                  <div v-if="row.reply" class="reply">服务商回复：{{ row.reply }}</div>
                </div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="100">
              <template #default="{ row }">
                <ElTag :type="REVIEW_STATUS[row.status as Review['status']]?.type ?? 'info'">{{ REVIEW_STATUS[row.status as Review['status']]?.label ?? row.status }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="时间" width="120">
              <template #default="{ row }">{{ formatDate(row.created_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="操作" width="140" fixed="right">
              <template #default="{ row }">
                <ElButton v-if="row.can_edit" link type="primary" @click="openEditReview(row)">修改</ElButton>
                <ElButton v-if="row.can_append" link type="primary" @click="onAppend(row)">追评</ElButton>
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

        <ElTabPane label="我的投诉" name="complaints">
          <div class="toolbar">
            <ElSelect v-model="complaintStatus" clearable placeholder="全部状态" style="width: 180px" @change="loadComplaints">
              <ElOption v-for="(v, k) in STATUS_TEXT" :key="k" :label="v.label" :value="k" />
            </ElSelect>
          </div>
          <ElTable v-loading="complaintsLoading" :data="complaints" stripe @row-click="(r: Complaint) => openComplaint(r.complaint_no)">
            <ElTableColumn label="投诉单号" prop="complaint_no" width="180" />
            <ElTableColumn label="服务商" prop="partner_name" min-width="140" />
            <ElTableColumn label="类型" min-width="150">
              <template #default="{ row }">{{ TYPE_TEXT[row.type as Api.PartnerScore.ComplaintType] ?? row.type }}</template>
            </ElTableColumn>
            <ElTableColumn label="进度" width="170">
              <template #default="{ row }">
                <ElTag :type="STATUS_TEXT[row.status as Api.PartnerScore.ComplaintStatus]?.type ?? 'info'">
                  {{ STATUS_TEXT[row.status as Api.PartnerScore.ComplaintStatus]?.label ?? row.status }}
                </ElTag>
                <ElTag v-if="row.escalated" type="danger" size="small" class="ml-4px">主管跟进中</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="结论" width="120">
              <template #default="{ row }">
                <ElTag v-if="row.ruling" :type="RULING_TEXT[row.ruling as Api.PartnerScore.Ruling]?.type">{{ RULING_TEXT[row.ruling as Api.PartnerScore.Ruling]?.label }}</ElTag>
                <span v-else class="muted">-</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="提交时间" width="160">
              <template #default="{ row }">{{ formatTime(row.created_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="操作" width="110" fixed="right">
              <template #default="{ row }">
                <ElButton link type="primary" @click.stop="openComplaint(row.complaint_no)">查看进度</ElButton>
              </template>
            </ElTableColumn>
            <template #empty>
              <ElEmpty :description="complaintStatus ? '没有这个状态的投诉' : '没有投诉记录'">
                <ElButton v-if="!complaintStatus" type="primary" plain @click="openComplaintDialog()">发起投诉</ElButton>
              </ElEmpty>
            </template>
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
      </ElTabs>
    </ElCard>

    <!-- 评价表单 -->
    <ElDialog v-model="reviewDialog" :title="reviewTitle" width="560px" destroy-on-close>
      <ElForm label-width="90px">
        <ElFormItem label="总体评价" required>
          <ElRate v-model="reviewForm.stars" show-text :texts="['很差', '较差', '一般', '满意', '非常满意']" />
        </ElFormItem>
        <ElFormItem v-for="k in dimKeys" :key="k" :label="DIM_STAR_LABELS[k]">
          <ElRate v-model="reviewForm.dim[k]" />
        </ElFormItem>
        <ElFormItem label="印象标签">
          <div class="tag-pick">
            <ElCheckTag v-for="t in REVIEW_TAGS_POSITIVE" :key="t" :checked="reviewForm.tags.includes(t)" type="success" @change="toggleTag(t)">
              {{ t }}
            </ElCheckTag>
            <ElCheckTag v-for="t in REVIEW_TAGS_NEGATIVE" :key="t" :checked="reviewForm.tags.includes(t)" type="danger" @change="toggleTag(t)">
              {{ t }}
            </ElCheckTag>
          </div>
        </ElFormItem>
        <ElFormItem label="文字评价">
          <ElInput v-model="reviewForm.content" type="textarea" :rows="4" maxlength="500" show-word-limit placeholder="说说服务过程和结果（选填）" />
        </ElFormItem>
        <ElFormItem label="匿名">
          <ElSwitch v-model="reviewForm.anonymous" />
          <span class="muted ml-8px">匿名后只显示行业与规模，如「某制造业 100–499 人企业」</span>
        </ElFormItem>
        <ElFormItem v-if="reviewForm.stars === 5 && reviewMode === 'create'" label="推荐">
          <ElSwitch v-model="reviewForm.recommend" />
          <span class="muted ml-8px">愿意把这家服务商推荐给其他企业</span>
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="reviewDialog = false">取消</ElButton>
        <ElButton type="primary" :loading="reviewSaving" @click="submitReview">{{ reviewMode === 'edit' ? '保存修改' : '发布评价' }}</ElButton>
      </template>
    </ElDialog>

    <ComplaintDialog v-model="complaintDialog" :preset="complaintPreset" @submitted="onComplaintSubmitted" @view="showComplaint" />

    <!-- 投诉详情 -->
    <ElDrawer v-model="detailVisible" title="投诉详情" size="min(620px, 100vw)">
      <div v-loading="detailLoading">
        <template v-if="detail">
          <ElSteps :active="stepOf(detail)" finish-status="success" :process-status="stepError ? 'error' : 'process'" align-center class="mb-16px">
            <ElStep title="提交" />
            <ElStep :title="detail.status === 'NOT_ACCEPTED' ? '没有受理' : '平台受理'" />
            <ElStep title="服务商说明" />
            <ElStep title="平台给结论" />
            <ElStep :title="detail.status === 'WITHDRAWN' ? '已撤回' : '结束'" />
          </ElSteps>
          <ElAlert :type="detail.escalated && isOpen(detail) ? 'warning' : 'info'" :closable="false" show-icon :title="progressText(detail)" class="mb-12px" />
          <ElDescriptions :column="2" border size="small">
            <ElDescriptionsItem label="单号">{{ detail.complaint_no }}</ElDescriptionsItem>
            <ElDescriptionsItem label="服务商">{{ detail.partner_name }}</ElDescriptionsItem>
            <ElDescriptionsItem label="问题">{{ TYPE_TEXT[detail.type] ?? detail.type }}</ElDescriptionsItem>
            <ElDescriptionsItem label="状态">
              <ElTag :type="STATUS_TEXT[detail.status]?.type">{{ STATUS_TEXT[detail.status]?.label ?? detail.status }}</ElTag>
            </ElDescriptionsItem>
            <ElDescriptionsItem label="事情经过" :span="2"><span class="pre">{{ detail.content }}</span></ElDescriptionsItem>
            <ElDescriptionsItem label="附件" :span="2">
              <EvidenceList v-if="detail.evidence?.length" :items="detail.evidence" />
              <span v-else class="muted">没有</span>
            </ElDescriptionsItem>
            <ElDescriptionsItem v-if="detail.ruling" label="平台结论" :span="2">
              <ElTag :type="RULING_TEXT[detail.ruling]?.type">{{ RULING_TEXT[detail.ruling]?.label }}</ElTag>
              <div v-if="detail.ruling_note" class="pre mt-4px">{{ detail.ruling_note }}</div>
            </ElDescriptionsItem>
          </ElDescriptions>

          <div class="section-title">处理记录</div>
          <ElTimeline>
            <ElTimelineItem v-for="(log, i) in detail.logs ?? []" :key="i" :timestamp="formatTime(log.created_at)" placement="top">
              <div>
                <b>{{ { COMPANY: '我们', PARTNER: '服务商', PLATFORM: '平台', SYSTEM: '系统' }[log.actor_type] ?? log.actor_type }}</b>
                · {{ logText(log.action) }}
              </div>
              <div v-if="log.content" class="muted">{{ log.content }}</div>
              <EvidenceList v-if="log.attachments?.length" :items="log.attachments" />
            </ElTimelineItem>
          </ElTimeline>

          <ElAlert
            v-if="!canActOnDetail && isOpen(detail)"
            type="info"
            :closable="false"
            title="只有提交投诉的人，或企业超管、管理员，才能补充说明、接受调解或撤回"
            class="mt-12px"
          />
          <template v-if="canSupplement">
            <div class="section-title">还有要补充的？</div>
            <ElInput v-model="supplementText" type="textarea" :rows="3" maxlength="1000" show-word-limit placeholder="新的情况，或对服务商说明的回应" />
            <EvidenceUpload v-model="supplementFiles" :max="Math.max(0, 10 - (detail.evidence?.length ?? 0))" class="mt-8px" @busy="supplementUploading = $event" />
            <div class="actions">
              <ElButton type="primary" :loading="supplementSaving" :disabled="supplementUploading" @click="doSupplement">提交补充</ElButton>
              <ElButton v-if="detail.status === 'MEDIATING'" type="success" @click="doMediation">接受调解</ElButton>
              <ElButton type="danger" plain @click="doWithdraw">撤回投诉</ElButton>
            </div>
          </template>
        </template>
      </div>
    </ElDrawer>
  </div>
</template>

<style scoped lang="scss">
.feedback-page {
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
}
.toolbar {
  margin-bottom: 12px;
}
.pager {
  margin-top: 12px;
  justify-content: flex-end;
}
.muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
.review-content {
  display: flex;
  flex-direction: column;
  gap: 4px;
  .reply {
    padding: 4px 8px;
    border-radius: 4px;
    background: var(--el-fill-color-light);
    font-size: 12px;
  }
}
.tag-pick {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.section-title {
  margin: 16px 0 8px;
  font-weight: 600;
}
.head-actions {
  display: flex;
  flex-shrink: 0;
}
.pre {
  white-space: pre-wrap;
  word-break: break-word;
}
.actions {
  margin-top: 12px;
  display: flex;
  gap: 8px;
}
</style>
