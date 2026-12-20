<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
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
  ElRadio,
  ElRadioGroup,
  ElSwitch,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import {
  customerDelegationAction,
  fetchCustomerDelegation,
  fetchDelegationSessions,
  fetchDelegationStaff,
  fetchDelegationSubmissions,
  fetchPublishPrecheck,
  previewEnterDelegation,
  publishDelegation,
  reviewDelegationSubmission,
  updateDelegationAiPayer,
} from '@/service/api/partner-delegation';
import { fetchPrecheck as fetchSandboxPrecheck, publishSubmission } from '@/service/api/partner-sandbox';
import { usePartnerError } from '@/components/partner/use-partner-error';
import {
  AI_PAYER_LABEL,
  STAFF_ROLE_LABEL,
  TARGET_LABEL,
  can,
  countdown,
  fmtTime,
  kindsText,
  TERMINATED_BY_LABEL,
} from '@/components/delegation/delegation-dict';
import { enterInNewTab } from '@/components/delegation/use-delegate-enter';
import DelegationStatusTag from '@/components/delegation/delegation-status-tag.vue';
import DelegationScopeView from '@/components/delegation/delegation-scope-view.vue';
import DelegationTimeline from '@/components/delegation/delegation-timeline.vue';
import DelegationAuditTable from '@/components/delegation/delegation-audit-table.vue';
import DataChanges from './data-changes.vue';

/**
 * 企业侧委托详情：概览（范围、期限、AI 点数、里程碑）、成员与会话、时间线、操作日志、数据变更与回滚、提交 / 审核 / 发布 / 验收。
 * 搭建类：差异审核页属于 G 包（service-provider_delegation-review?id=&submission=），这里只跳转。
 * 数据维护类（没有沙箱差异）：在「提交与审核」页签直接看本轮数据变更统计 + 变更明细，填意见后通过 / 驳回（R3 P0-1）。
 * 发布：走 G 的沙箱预检 / 发布接口（按最近一次通过的提交），能逐条选冲突处理方式，看到额度 / 阻断问题（R3 P1-14）。
 */
defineOptions({ name: 'DelegationDetailDrawer' });

const props = defineProps<{ id: number | null }>();
const emit = defineEmits<{ close: []; changed: [] }>();

const router = useRouter();
const { handlePartnerError } = usePartnerError();

const d = ref<Api.PartnerDelegation.Delegation | null>(null);
const loading = ref(false);
const tab = ref('overview');
const staff = ref<Api.PartnerDelegation.Staff[]>([]);
const sessions = ref<Api.PartnerDelegation.Session[]>([]);
const submissions = ref<Api.PartnerDelegation.Submission[]>([]);
const busy = ref('');

const visible = computed(() => props.id !== null);
const hasData = computed(() => d.value?.types.includes('data') ?? false);
const hasBuild = computed(() => (d.value?.types ?? []).some((k) => k === 'build_new' || k === 'modify'));
/** 平台 / 系统（冻结、合作结束）暂停的，企业不能自己恢复 */
const pausedByPlatform = computed(() => d.value?.status === 'PAUSED' && Boolean(d.value.paused_by) && d.value.paused_by !== 'CUSTOMER');
const PAUSED_BY_TEXT: Record<string, string> = {
  PLATFORM: '平台暂停了这张委托',
  FREEZE: '服务商被平台冻结，委托已自动暂停',
  COOP: '与服务商的合作已结束 / 暂停，委托已自动暂停',
};

async function load() {
  if (props.id === null) return;
  loading.value = true;
  try {
    d.value = await fetchCustomerDelegation(props.id);
  } catch (e) {
    handlePartnerError(e, '委托详情加载失败');
  } finally {
    loading.value = false;
  }
}

async function loadTab(name: string) {
  if (!d.value) return;
  try {
    if (name === 'people') {
      [staff.value, sessions.value] = await Promise.all([fetchDelegationStaff(d.value.id), fetchDelegationSessions(d.value.id)]);
    } else if (name === 'review') {
      submissions.value = await fetchDelegationSubmissions(d.value.id);
    }
  } catch (e) {
    handlePartnerError(e, '加载失败');
  }
}

watch(
  () => props.id,
  (id) => {
    tab.value = 'overview';
    d.value = null;
    if (id !== null) load();
  },
  { immediate: true },
);
watch(tab, loadTab);

function allowed(action: string, fallback: string[]) {
  return d.value ? can(d.value, action, fallback) : false;
}

async function act(action: Parameters<typeof customerDelegationAction>[1], confirmText: string | null, body?: Record<string, unknown>) {
  if (!d.value) return;
  if (confirmText) {
    try {
      await ElMessageBox.confirm(confirmText, '请确认', { type: 'warning' });
    } catch {
      return;
    }
  }
  busy.value = action;
  try {
    const r = await customerDelegationAction(d.value.id, action, body);
    ElMessage.success('已处理');
    emit('changed');
    if (action === 'accept') {
      const url = (r as Record<string, any> | null)?.feedback_url as string | undefined;
      // 验收后跳 E 包的评价页（契约：service-provider_feedback?target=delegation:<id>）
      router.push({ path: '/service-provider/feedback', query: { target: `delegation:${d.value.id}` } }).catch(() => undefined);
      void url;
      return;
    }
    await load();
  } catch (e) {
    handlePartnerError(e, '操作失败');
  } finally {
    busy.value = '';
  }
}

async function terminate() {
  if (!d.value) return;
  try {
    const { value } = await ElMessageBox.prompt('终止后立即收回服务商的全部委托身份（约 15 秒内全站失效）。请填写原因：', '终止委托', {
      type: 'warning',
      inputValidator: (v: string) => (v && v.trim().length >= 2) || '请填写原因',
    });
    await act('terminate', null, { reason: value.trim() });
  } catch {
    // 取消
  }
}

// ---- 延期 ----
const extendOpen = ref(false);
const extendForm = ref({ deliver_by: '' as string | null, access_expires_at: '' as string | null, reason_side: 'CUSTOMER' as 'CUSTOMER' | 'PARTNER' });
function openExtend() {
  if (!d.value) return;
  extendForm.value = { deliver_by: d.value.deliver_by, access_expires_at: d.value.access_expires_at, reason_side: 'CUSTOMER' };
  extendOpen.value = true;
}
async function submitExtend() {
  if (!extendForm.value.deliver_by) {
    ElMessage.warning('请选择新的交付期限');
    return;
  }
  extendOpen.value = false;
  await act('extend', null, { ...extendForm.value });
}

// ---- AI 付款方 ----
const aiOpen = ref(false);
const aiForm = ref({ ai_payer: 'PARTNER' as Api.PartnerDelegation.AiPayer, ai_cap_points: 2000 as number | null });
function openAi() {
  if (!d.value) return;
  aiForm.value = { ai_payer: d.value.ai_payer, ai_cap_points: d.value.ai_cap_points ?? 2000 };
  aiOpen.value = true;
}
async function submitAi() {
  if (!d.value) return;
  busy.value = 'ai';
  try {
    await updateDelegationAiPayer(d.value.id, aiForm.value.ai_payer, aiForm.value.ai_payer === 'CUSTOMER' ? aiForm.value.ai_cap_points : null);
    ElMessage.success('AI 点数付款方已更新（约 30 秒内生效）');
    aiOpen.value = false;
    await load();
  } catch (e) {
    handlePartnerError(e, '修改失败');
  } finally {
    busy.value = '';
  }
}

// ---- 数据维护委托：直接审核（没有沙箱差异，看数据变更）----
const reviewOpen = ref(false);
const reviewVerdict = ref<'approve' | 'reject'>('approve');
const reviewTarget = ref<Api.PartnerDelegation.Submission | null>(null);
const reviewComment = ref('');
function openDataReview(s: Api.PartnerDelegation.Submission, verdict: 'approve' | 'reject') {
  reviewTarget.value = s;
  reviewVerdict.value = verdict;
  reviewComment.value = '';
  reviewOpen.value = true;
}
async function submitDataReview() {
  if (!d.value || !reviewTarget.value) return;
  const comment = reviewComment.value.trim();
  if (reviewVerdict.value === 'reject' && !comment) {
    ElMessage.warning('驳回请写明原因，服务商会看到');
    return;
  }
  busy.value = 'review';
  try {
    await reviewDelegationSubmission(d.value.id, reviewTarget.value.id, reviewVerdict.value, { comment: comment || undefined });
    ElMessage.success(reviewVerdict.value === 'approve' ? '已通过，进入验收期：确认无误后点「验收」' : '已驳回，服务商可以继续修改后再提交');
    reviewOpen.value = false;
    emit('changed');
    await load();
    submissions.value = await fetchDelegationSubmissions(d.value.id);
  } catch (e) {
    handlePartnerError(e, '审核失败');
  } finally {
    busy.value = '';
  }
}
function summaryText(s: Api.PartnerDelegation.Submission): string {
  const x = s.data_summary;
  if (!x) return '—';
  if (!x.total) return '本轮没有数据变更';
  return [`新增 ${x.create}`, `修改 ${x.update}`, `删除 ${x.delete}`].join(' · ') + (x.rolled_back ? `（已回滚 ${x.rolled_back}）` : '');
}
function goReviewTab() {
  tab.value = 'review';
}

// ---- 发布 ----
const publishOpen = ref(false);
const precheck = ref<Api.PartnerDelegation.Precheck | null>(null);
const grayRelease = ref(true);
/** 按哪一轮提交发布（最近一次通过的）；拿不到时退回 F 的旧接口（不支持逐条冲突处理） */
const publishSid = ref<number | null>(null);
const resolutions = ref<Record<string, 'overwrite' | 'skip'>>({});
const unresolved = computed(() => (precheck.value?.conflicts ?? []).filter((c) => !c.key || !resolutions.value[c.key]).length);
const canPublish = computed(() => {
  const p = precheck.value;
  if (!p) return false;
  if (publishSid.value === null) return p.ok;
  return !p.quota_issues.length && !(p.blocking_lint ?? []).length && unresolved.value === 0;
});
function quotaText(q: Api.PartnerDelegation.Precheck['quota_issues'][number]): string {
  if (q.msg) return q.msg;
  const parts = [q.need !== undefined ? `本次需要 ${q.need}` : '', q.used !== undefined && q.used !== null ? `已用 ${q.used}` : '', q.limit !== undefined && q.limit !== null ? `上限 ${q.limit}` : ''];
  return parts.filter(Boolean).join('，') || (q.code ? `额度检查未通过（${q.code}）` : '额度不足');
}
async function openPublish() {
  if (!d.value) return;
  busy.value = 'precheck';
  try {
    const subs = await fetchDelegationSubmissions(d.value.id);
    const approved = subs.find((x) => x.status === 'approved');
    publishSid.value = approved ? approved.id : null;
    if (approved) {
      const r = await fetchSandboxPrecheck(d.value.id, approved.id);
      precheck.value = {
        ok: Boolean(r.ok),
        quota_issues: r.quota_issues ?? [],
        conflicts: (r.conflicts ?? []) as Api.PartnerDelegation.Precheck['conflicts'],
        blocking_lint: r.blocking_lint ?? [],
      };
    } else {
      precheck.value = await fetchPublishPrecheck(d.value.id);
    }
    const init: Record<string, 'overwrite' | 'skip'> = {};
    for (const c of precheck.value.conflicts) {
      if (c.key && (c.resolution === 'overwrite' || c.resolution === 'skip')) init[c.key] = c.resolution;
    }
    resolutions.value = init;
    publishOpen.value = true;
  } catch (e) {
    handlePartnerError(e, '发布预检失败');
  } finally {
    busy.value = '';
  }
}
async function doPublish() {
  if (!d.value) return;
  busy.value = 'publish';
  try {
    if (publishSid.value !== null) {
      await publishSubmission(d.value.id, publishSid.value, {
        hidden_fields_mode: 'hide',
        gray_release: grayRelease.value,
        conflict_resolutions: { ...resolutions.value },
      });
    } else {
      await publishDelegation(d.value.id, { gray_release: grayRelease.value, hidden_fields_mode: 'hide' });
    }
    ElMessage.success('已开始发布，进度可在本页查看');
    publishOpen.value = false;
    emit('changed');
    await load();
  } catch (e) {
    handlePartnerError(e, '发布失败');
  } finally {
    busy.value = '';
  }
}

function openReview(s: Api.PartnerDelegation.Submission) {
  if (!d.value) return;
  router.push({ path: '/service-provider/delegation-review', query: { id: String(d.value.id), submission: String(s.id) } }).catch(() => undefined);
}

async function previewEnter() {
  if (!d.value) return;
  const id = d.value.id;
  try {
    await enterInNewTab(() => previewEnterDelegation(id), { via: 'preview', delegation_id: id, target: 'sandbox' });
  } catch (e) {
    handlePartnerError(e, '进入沙箱失败');
  }
}

const deliverCountdown = computed(() => countdown(d.value?.deliver_by));
const doneMilestones = computed(() => (d.value?.milestones ?? []).filter((m) => m.done).length);
</script>

<template>
  <ElDrawer :model-value="visible" size="min(1080px, 92vw)" :with-header="false" @update:model-value="(v: boolean) => { if (!v) emit('close'); }">
    <div v-loading="loading" class="dlg-detail">
      <template v-if="d">
        <div class="dlg-detail__head">
          <div>
            <div class="flex items-center gap-8px">
              <span class="text-18px font-semibold">委托单 {{ d.no }}</span>
              <DelegationStatusTag :status="d.status" :flags="d.flags" />
            </div>
            <div class="mt-4px text-13px text-#606266">
              {{ d.partner_name || '服务商' }} · {{ kindsText(d.types) }}
              <template v-if="d.deliver_by"> · 交付期限 {{ fmtTime(d.deliver_by) }}
                <span v-if="deliverCountdown" :class="deliverCountdown.overdue ? 'text-#f56c6c' : 'text-#909399'">（{{ deliverCountdown.overdue ? '已逾期' : `剩 ${deliverCountdown.text}` }}）</span>
              </template>
            </div>
          </div>
          <div class="dlg-detail__actions">
            <ElButton v-if="allowed('send', ['DRAFT'])" type="primary" :loading="busy === 'send'" @click="act('send', '发送后服务商会收到委托，在接受时限内处理。')">发送</ElButton>
            <ElButton v-if="allowed('cancel', ['DRAFT', 'PENDING_ACCEPT'])" :loading="busy === 'cancel'" @click="act('cancel', '确定撤回这张委托？')">撤回</ElButton>
            <ElButton v-if="allowed('pause', ['IN_PROGRESS', 'READY'])" type="warning" plain :loading="busy === 'pause'" @click="act('pause', '暂停后服务商的委托身份立即全部吊销（约 15 秒内全站失效），恢复后需要重新进入。')">暂停</ElButton>
            <ElButton v-if="allowed('retry-prepare', ['PREPARE_FAILED'])" type="primary" plain :loading="busy === 'retry-prepare'" @click="act('retry-prepare', '重新准备沙箱（重新克隆系统）？')">重试准备</ElButton>
            <ElButton v-if="d.status === 'SUBMITTED' && allowed('approve', ['SUBMITTED'])" type="primary" @click="goReviewTab">审核</ElButton>
            <ElButton v-if="!pausedByPlatform && allowed('resume', ['PAUSED'])" type="primary" plain :loading="busy === 'resume'" @click="act('resume', null)">恢复</ElButton>
            <ElButton v-if="allowed('extend', ['READY', 'IN_PROGRESS', 'PAUSED', 'SUBMITTED', 'REJECTED', 'ACCEPTANCE'])" @click="openExtend">延期</ElButton>
            <ElButton v-if="allowed('publish', ['APPROVED', 'PUBLISH_FAILED'])" type="primary" :loading="busy === 'precheck'" @click="openPublish">发布</ElButton>
            <ElButton v-if="allowed('go-live', ['PUBLISHED'])" type="success" :loading="busy === 'go-live'" @click="act('go-live', '全员上线后，新系统 / 新栏目对企业成员可见（请先在系统里配置好发布范围）。')">全员上线</ElButton>
            <ElButton v-if="allowed('rollback', ['PUBLISHED', 'ACCEPTANCE'])" type="danger" plain :loading="busy === 'rollback'" @click="act('rollback', '回滚本次发布：结构恢复到发布前，验收期内录入的数据保留。确定？')">回滚发布</ElButton>
            <ElButton v-if="allowed('accept', ['ACCEPTANCE'])" type="success" :loading="busy === 'accept'" @click="act('accept', '验收通过后委托完成，回滚入口关闭，然后可以给服务商评价。')">验收</ElButton>
            <ElButton v-if="allowed('terminate', ['READY', 'IN_PROGRESS', 'PAUSED', 'REJECTED', 'SUBMITTED'])" type="danger" :loading="busy === 'terminate'" @click="terminate">终止</ElButton>
          </div>
        </div>

        <ElAlert
          v-if="pausedByPlatform"
          type="warning"
          :closable="false"
          show-icon
          class="mb-8px"
          :title="`${PAUSED_BY_TEXT[d.paused_by || ''] || '这张委托被平台暂停'}，只能由平台恢复；如有疑问请联系平台客服。`"
        />
        <!-- W4：服务商申请终止 / 发布中 / 发布后待终止 / 授权同步失败，企业要知道 -->
        <ElAlert
          v-if="d.terminate_requested_at && allowed('terminate', ['READY', 'IN_PROGRESS', 'PAUSED', 'REJECTED', 'SUBMITTED'])"
          type="warning"
          :closable="false"
          show-icon
          class="mb-8px"
          :title="`服务商于 ${fmtTime(d.terminate_requested_at)} 申请终止：${d.terminate_request_reason || '未填写原因'}。同意请点右上角「终止」。`"
        />
        <ElAlert
          v-if="d.status === 'PUBLISHING'"
          type="info"
          :closable="false"
          show-icon
          class="mb-8px"
          title="正在发布到生产，期间不能暂停或终止；发布结束后会通知你。长时间没有结果时，平台会介入处理。"
        />
        <ElAlert
          v-if="d.terminate_deferred"
          type="warning"
          :closable="false"
          show-icon
          class="mb-8px"
          title="服务商身份或合作已结束：这次发布一结束（成功或失败），委托会自动终止。已发布的内容仍保留在你的企业里。"
        />
        <ElAlert
          v-if="d.access_sync_error && !['TERMINATED', 'COMPLETED', 'CLOSED', 'CANCELLED', 'DECLINED', 'EXPIRED'].includes(d.status)"
          type="info"
          :closable="false"
          show-icon
          class="mb-8px"
          title="服务商的进入权限正在同步（系统每分钟自动重试）。暂停 / 终止等收回操作最迟 30 秒内生效，不受影响。"
        />

        <ElTabs v-model="tab">
          <ElTabPane label="概览" name="overview">
            <ElDescriptions :column="2" border size="small">
              <ElDescriptionsItem label="服务商">{{ d.partner_name || '—' }}</ElDescriptionsItem>
              <ElDescriptionsItem label="类型">{{ kindsText(d.types) }}</ElDescriptionsItem>
              <ElDescriptionsItem label="接受时限">{{ fmtTime(d.accept_by) }}</ElDescriptionsItem>
              <ElDescriptionsItem label="首次进入时限">{{ fmtTime(d.first_enter_by) }}</ElDescriptionsItem>
              <ElDescriptionsItem label="交付期限">{{ fmtTime(d.deliver_by) }}</ElDescriptionsItem>
              <ElDescriptionsItem label="访问有效期">{{ fmtTime(d.access_expires_at) }}</ElDescriptionsItem>
              <ElDescriptionsItem label="AI 点数">
                {{ AI_PAYER_LABEL[d.ai_payer] }}<template v-if="d.ai_payer === 'CUSTOMER' && d.ai_cap_points !== null">（上限 {{ d.ai_cap_points }} 点）</template>
                <ElButton v-if="allowed('ai-payer', ['DRAFT', 'PENDING_ACCEPT', 'PREPARING', 'READY', 'IN_PROGRESS', 'PAUSED', 'SUBMITTED', 'REJECTED'])" link type="primary" size="small" class="ml-6px" @click="openAi">修改</ElButton>
              </ElDescriptionsItem>
              <ElDescriptionsItem label="最多进入人数">{{ d.max_staff ?? '—' }}</ElDescriptionsItem>
              <ElDescriptionsItem label="沙箱">{{ d.sandbox_company_id ? `#${d.sandbox_company_id}（${d.sandbox_state || '—'}）` : '—' }}</ElDescriptionsItem>
              <ElDescriptionsItem label="当前轮次">{{ d.round || '—' }}</ElDescriptionsItem>
            </ElDescriptions>
            <div class="section-title">委托范围</div>
            <DelegationScopeView :scope="d.scope" />
            <div class="section-title">进度里程碑（服务商填写 {{ doneMilestones }}/{{ d.milestones.length }}）</div>
            <ElEmpty v-if="!d.milestones.length" description="服务商还没有填写进度" :image-size="48" />
            <ul v-else class="milestones">
              <li v-for="(m, i) in d.milestones" :key="i" :class="{ done: m.done }">
                <span class="dot" />{{ m.title }}<span v-if="m.note" class="ml-6px text-12px text-#909399">{{ m.note }}</span>
              </li>
            </ul>
            <div class="section-title">需求说明</div>
            <pre class="requirement">{{ d.requirement_md || '—' }}</pre>
            <ElAlert
              v-if="d.terminated_reason"
              type="info"
              :closable="false"
              :title="`${d.terminated_at ? `${fmtTime(d.terminated_at)} ` : ''}由${TERMINATED_BY_LABEL[d.terminated_by || ''] || '—'}终止：${d.terminated_reason}`"
              class="mt-8px"
            />
          </ElTabPane>

          <ElTabPane label="成员与会话" name="people">
            <div class="section-title mt-0">进入人员</div>
            <ElTable :data="staff" size="small" border>
              <ElTableColumn label="姓名" min-width="120">
                <template #default="{ row }">{{ row.name || `#${row.user_id}` }}<span v-if="row.mobile_tail" class="ml-4px text-12px text-#909399">尾号 {{ row.mobile_tail }}</span></template>
              </ElTableColumn>
              <ElTableColumn label="一方" width="80">
                <template #default="{ row }">{{ row.side === 'partner' ? '服务商' : '本企业' }}</template>
              </ElTableColumn>
              <ElTableColumn label="角色" width="140">
                <template #default="{ row }">{{ STAFF_ROLE_LABEL[row.role] || row.role }}</template>
              </ElTableColumn>
              <ElTableColumn label="首次进入" width="150">
                <template #default="{ row }">{{ fmtTime(row.first_entered_at) }}</template>
              </ElTableColumn>
            </ElTable>
            <div class="section-title">进入记录（会话）</div>
            <ElTable :data="sessions" size="small" border>
              <ElTableColumn label="人员" min-width="120">
                <template #default="{ row }">{{ row.user_name || `#${row.user_id}` }}</template>
              </ElTableColumn>
              <ElTableColumn label="环境" width="120">
                <template #default="{ row }">{{ TARGET_LABEL[row.target_kind] || row.target_kind }}</template>
              </ElTableColumn>
              <ElTableColumn label="进入时间" width="150">
                <template #default="{ row }">{{ fmtTime(row.issued_at) }}</template>
              </ElTableColumn>
              <ElTableColumn label="结束" width="200">
                <template #default="{ row }">{{ row.revoked_at ? `${fmtTime(row.revoked_at)} ${row.revoke_reason || ''}` : '—' }}</template>
              </ElTableColumn>
              <ElTableColumn label="IP" prop="ip" width="130" />
            </ElTable>
          </ElTabPane>

          <ElTabPane label="时间线" name="timeline">
            <DelegationTimeline v-if="tab === 'timeline'" :id="d.id" side="customer" />
          </ElTabPane>

          <ElTabPane label="操作日志" name="audit">
            <DelegationAuditTable v-if="tab === 'audit'" :id="d.id" side="customer" />
          </ElTabPane>

          <ElTabPane v-if="hasData" label="数据变更" name="data">
            <DataChanges v-if="tab === 'data'" :id="d.id" :can-rollback="allowed('data-rollback', ['IN_PROGRESS', 'PAUSED', 'SUBMITTED', 'ACCEPTANCE', 'TERMINATED'])" />
          </ElTabPane>

          <ElTabPane v-if="hasBuild || hasData" label="提交与审核" name="review">
            <div v-if="hasBuild" class="mb-10px flex items-center gap-8px">
              <ElButton v-if="d.sandbox_company_id && allowed('preview-enter', ['SUBMITTED', 'APPROVED', 'IN_PROGRESS', 'REJECTED'])" size="small" @click="previewEnter">进沙箱试填 / 预览</ElButton>
              <span class="text-12px text-#909399">审核时可以进沙箱试填，沙箱里的数据永远不会进生产</span>
            </div>
            <div v-else class="mb-10px text-12px text-#909399">
              数据维护委托直接改的是生产数据：审核前请在「数据变更」页签核对每条前后对比，有问题的可以先回滚再驳回。通过后进入验收期。
              <ElButton link type="primary" size="small" @click="tab = 'data'">去看数据变更</ElButton>
            </div>
            <ElEmpty v-if="!submissions.length" description="服务商还没有提交" :image-size="56" />
            <ElTable v-else :data="submissions" size="small" border>
              <ElTableColumn label="轮次" prop="round" width="60" />
              <ElTableColumn label="状态" width="90">
                <template #default="{ row }">
                  <ElTag size="small" :type="row.status === 'approved' ? 'success' : row.status === 'rejected' ? 'danger' : row.status === 'pending' ? 'warning' : 'info'">
                    {{ ({ pending: '待审核', approved: '已通过', rejected: '已驳回', withdrawn: '已撤回' } as Record<string, string>)[row.status] || row.status }}
                  </ElTag>
                </template>
              </ElTableColumn>
              <ElTableColumn label="服务商说明" prop="partner_note" min-width="160" show-overflow-tooltip />
              <ElTableColumn v-if="!hasBuild" label="本轮数据变更" min-width="170">
                <template #default="{ row }">{{ summaryText(row) }}</template>
              </ElTableColumn>
              <ElTableColumn label="审核意见" min-width="160" show-overflow-tooltip>
                <template #default="{ row }">
                  <span v-if="row.comment">{{ row.comment }}</span>
                  <span v-if="Object.keys(row.comment_items || {}).length" class="ml-4px text-12px text-#909399">（逐项意见 {{ Object.keys(row.comment_items || {}).length }} 条）</span>
                  <span v-if="!row.comment && !Object.keys(row.comment_items || {}).length" class="text-#c0c4cc">—</span>
                </template>
              </ElTableColumn>
              <ElTableColumn label="提交时间" width="140">
                <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
              </ElTableColumn>
              <ElTableColumn label="" width="120">
                <template #default="{ row }">
                  <ElButton v-if="hasBuild" link type="primary" size="small" @click="openReview(row)">{{ row.status === 'pending' ? '审核差异' : '查看差异' }}</ElButton>
                  <template v-else-if="row.status === 'pending' && d.status === 'SUBMITTED' && allowed('approve', ['SUBMITTED'])">
                    <ElButton link type="success" size="small" @click="openDataReview(row, 'approve')">通过</ElButton>
                    <ElButton link type="danger" size="small" @click="openDataReview(row, 'reject')">驳回</ElButton>
                  </template>
                </template>
              </ElTableColumn>
            </ElTable>
          </ElTabPane>
        </ElTabs>
      </template>
    </div>

    <ElDialog v-model="extendOpen" title="延期" width="480px" append-to-body>
      <ElForm label-width="110px">
        <ElFormItem label="新交付期限" required>
          <ElDatePicker v-model="extendForm.deliver_by" type="datetime" value-format="YYYY-MM-DDTHH:mm:ssZ" />
        </ElFormItem>
        <ElFormItem label="访问有效期至">
          <ElDatePicker v-model="extendForm.access_expires_at" type="datetime" value-format="YYYY-MM-DDTHH:mm:ssZ" clearable />
        </ElFormItem>
        <ElFormItem label="延期原因">
          <ElRadioGroup v-model="extendForm.reason_side">
            <ElRadio value="CUSTOMER">我方原因</ElRadio>
            <ElRadio value="PARTNER">服务商原因</ElRadio>
          </ElRadioGroup>
        </ElFormItem>
        <div class="pl-110px text-12px text-#909399">延期原因会影响服务商的评分（服务商原因计入逾期）</div>
      </ElForm>
      <template #footer>
        <ElButton @click="extendOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="busy === 'extend'" @click="submitExtend">确定</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="aiOpen" title="AI 点数付款方" width="480px" append-to-body>
      <ElForm label-width="110px">
        <ElFormItem label="谁出">
          <ElRadioGroup v-model="aiForm.ai_payer">
            <ElRadio value="PARTNER">服务商承担</ElRadio>
            <ElRadio value="CUSTOMER">本企业承担</ElRadio>
          </ElRadioGroup>
        </ElFormItem>
        <ElFormItem v-if="aiForm.ai_payer === 'CUSTOMER'" label="上限（点）">
          <ElInputNumber v-model="aiForm.ai_cap_points" :min="0" :step="500" controls-position="right" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="aiOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="busy === 'ai'" @click="submitAi">保存</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="reviewOpen" :title="reviewVerdict === 'approve' ? '通过这一轮提交' : '驳回这一轮提交'" width="520px" append-to-body>
      <div v-if="reviewTarget" class="mb-8px text-13px text-#606266">
        第 {{ reviewTarget.round }} 轮 · 本轮数据变更：{{ summaryText(reviewTarget) }}
      </div>
      <ElInput
        v-model="reviewComment"
        type="textarea"
        :rows="4"
        maxlength="2000"
        show-word-limit
        :placeholder="reviewVerdict === 'approve' ? '备注（选填）' : '驳回原因（必填，服务商会看到）'"
      />
      <div class="mt-6px text-12px text-#909399">
        <template v-if="reviewVerdict === 'approve'">通过后进入验收期，确认无误点「验收」完成委托；验收期内仍可回滚数据变更。</template>
        <template v-else>驳回后服务商恢复访问，按意见修改后可以再次提交。</template>
      </div>
      <template #footer>
        <ElButton @click="reviewOpen = false">取消</ElButton>
        <ElButton :type="reviewVerdict === 'approve' ? 'primary' : 'danger'" :loading="busy === 'review'" @click="submitDataReview">
          {{ reviewVerdict === 'approve' ? '通过' : '驳回' }}
        </ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="publishOpen" title="发布预检" width="620px" append-to-body>
      <template v-if="precheck">
        <ElAlert v-if="canPublish" type="success" :closable="false" show-icon title="预检通过，可以发布" />
        <ElAlert v-else type="warning" :closable="false" show-icon title="预检发现问题，处理后才能发布" />
        <template v-if="precheck.quota_issues.length">
          <div class="section-title">额度不足（需要先升级套餐或删减内容）</div>
          <ul class="issue-list">
            <li v-for="(q, i) in precheck.quota_issues" :key="i">{{ q.name || q.key }}：{{ quotaText(q) }}</li>
          </ul>
        </template>
        <template v-if="(precheck.blocking_lint || []).length">
          <div class="section-title">阻断问题（需服务商在沙箱里修改后重新提交）</div>
          <ul class="issue-list">
            <li v-for="(l, i) in precheck.blocking_lint" :key="i">
              {{ l.msg }}<span v-if="l.code" class="ml-4px text-12px text-#909399">[{{ l.code }}]</span>
            </li>
          </ul>
        </template>
        <template v-if="precheck.conflicts.length">
          <div class="section-title">冲突（生产在委托开始后又被改过，逐条选择处理方式）</div>
          <div v-for="(c, i) in precheck.conflicts" :key="c.key || i" class="conflict-row">
            <div class="min-w-0 flex-1">
              <div class="text-13px">{{ c.name || c.key || c.ref }}<span v-if="c.type" class="ml-4px text-12px text-#909399">{{ c.type }}</span></div>
              <div class="text-12px text-#909399">{{ c.reason || c.msg || '生产中已被修改' }}</div>
            </div>
            <ElRadioGroup v-if="c.key && publishSid !== null" v-model="resolutions[c.key]" size="small">
              <ElRadio value="overwrite">用委托版本覆盖</ElRadio>
              <ElRadio value="skip">保留生产，跳过</ElRadio>
            </ElRadioGroup>
          </div>
          <div v-if="unresolved && publishSid !== null" class="mt-4px text-12px text-#e6a23c">还有 {{ unresolved }} 条冲突没有选择处理方式</div>
        </template>
        <div class="mt-10px flex items-center gap-8px text-13px">
          <ElSwitch v-model="grayRelease" size="small" />灰度：装好后先只对审核人可见，确认后再「全员上线」
        </div>
      </template>
      <template #footer>
        <ElButton @click="publishOpen = false">取消</ElButton>
        <ElButton type="primary" :disabled="!canPublish" :loading="busy === 'publish'" @click="doPublish">发布</ElButton>
      </template>
    </ElDialog>
  </ElDrawer>
</template>

<style scoped>
.dlg-detail {
  min-height: 300px;
  padding: 4px 8px;
}
.dlg-detail__head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  padding-bottom: 12px;
  margin-bottom: 4px;
  border-bottom: 1px solid var(--el-border-color-lighter);
}
.dlg-detail__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.dlg-detail__actions :deep(.el-button + .el-button) {
  margin-left: 0;
}
.section-title {
  margin: 16px 0 8px;
  font-size: 14px;
  font-weight: 600;
}
.mt-0 {
  margin-top: 0;
}
.requirement {
  padding: 10px 12px;
  margin: 0;
  border-radius: 6px;
  background: var(--el-fill-color-lighter);
  font-family: inherit;
  font-size: 13px;
  white-space: pre-wrap;
  word-break: break-word;
}
.milestones {
  padding: 0;
  margin: 0;
  list-style: none;
}
.milestones li {
  display: flex;
  align-items: center;
  padding: 3px 0;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}
.milestones li.done {
  color: var(--el-color-success);
}
.milestones .dot {
  width: 8px;
  height: 8px;
  margin-right: 8px;
  border-radius: 50%;
  background: currentcolor;
}
.conflict-row {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 6px 0;
  border-bottom: 1px dashed var(--el-border-color-lighter);
}
.issue-list {
  padding-left: 18px;
  margin: 4px 0;
  font-size: 13px;
}
</style>
