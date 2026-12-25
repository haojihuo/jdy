<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElEmpty,
  ElMessage,
  ElMessageBox,
  ElSkeleton,
  ElStep,
  ElSteps,
  ElTag,
  ElTimeline,
  ElTimelineItem,
} from 'element-plus';
import { ArrowLeft, Refresh } from '@element-plus/icons-vue';
import {
  ACTOR_LABEL,
  PURPOSES,
  fetchApplication,
  fetchNodePage,
  formatTime,
  isEndedStatus,
  partnerErrorText,
  showPartnerError,
  withdrawApplication,
} from '@/service/api/partner-flow';
import { syncPartnerEntry } from '@/components/partner/use-partner-entry';
import FlowStatusTag from './flow-status-tag.vue';
import { leaveDraft } from './use-draft-autosave';
import NodeForm from './nodes/node-form.vue';
import NodeUpload from './nodes/node-upload.vue';
import NodeSelfCheck from './nodes/node-self-check.vue';
import NodePayment from './nodes/node-payment.vue';
import NodeExam from './nodes/node-exam.vue';
import NodeWaiting from './nodes/node-waiting.vue';
import NodeResult from './nodes/node-result.vue';

/**
 * 申请详情（进度页，P2 §8.1）：步骤条（编译图主路径）+ 当前节点固定页面 + 退回意见 + 事件时间线 + 撤回。
 * 当前节点由企业办理时直接在本页办理；平台 / 系统处理时显示等待页，并每 20 秒静默刷新一次看有没有推进。
 */
defineOptions({ name: 'PartnerApplicationDetail' });

const props = defineProps<{ no: string }>();
const emit = defineEmits<{ back: []; changed: [] }>();

const detail = ref<Api.PartnerFlow.ApplicationDetail | null>(null);
const page = ref<Api.PartnerFlow.NodePage | null>(null);
const loading = ref(false);
const error = ref('');
/** 节点组件按 run_id + rev 重建，退回 / 再考一次时清掉组件里的旧状态 */
const pageKey = ref('');
let poll: ReturnType<typeof setInterval> | null = null;

const ended = computed(() => isEndedStatus(detail.value?.status));
const current = computed(() => detail.value?.current ?? null);
const enterpriseTurn = computed(() => current.value?.actor === 'E' && ['active', 'waiting'].includes(current.value.status));
const ENTERPRISE_NODES = ['form', 'upload', 'self_check', 'payment', 'exam'];
/** 新申请是 draft（Engine::start by=user），第一步提交后才 running；两种状态下企业都要能办理当前节点 */
const ENTERPRISE_ACTIVE_STATUSES: string[] = ['draft', 'running'];

const stepActive = computed(() => {
  const steps = detail.value?.steps ?? [];
  const idx = steps.findIndex((s) => s.state === 'current');
  if (idx >= 0) return idx;
  return ended.value ? steps.length : steps.filter((s) => s.state === 'done').length;
});

function stepStatus(s: Api.PartnerFlow.Step): 'wait' | 'process' | 'finish' | 'error' | 'success' {
  if (s.state === 'done') return 'finish';
  if (s.state === 'current') return detail.value?.status === 'suspended' ? 'error' : 'process';
  if (s.state === 'skipped') return 'wait';
  if (ended.value && detail.value?.status !== 'approved' && s.type === 'end_reject') return 'error';
  return 'wait';
}

async function load(silent = false) {
  if (!silent) loading.value = true;
  try {
    const d = await fetchApplication(props.no);
    const prevRun = detail.value?.current?.run_id;
    // 审核通过 / 驳回 / 撤回 / 超时：身份变了，入口和菜单跟着更新（等审核时本页每 20 秒刷新一次，会走到这里）
    if (detail.value && detail.value.status !== d.status && isEndedStatus(d.status)) void syncPartnerEntry();
    detail.value = d;
    error.value = '';
    // 当前节点变了（或首次）才重新取节点页，静默轮询时不打断企业正在填的表单
    const runId = d.current?.run_id;
    if (runId !== undefined && runId !== null && (!silent || runId !== prevRun)) {
      page.value = await fetchNodePage(props.no, runId).catch(() => null);
      pageKey.value = `${runId}-${page.value?.rev ?? 0}-${Date.now()}`;
    } else if (runId === undefined || runId === null) {
      page.value = null;
    }
  } catch (e) {
    if (!silent) error.value = partnerErrorText(e, '读取申请失败');
  } finally {
    loading.value = false;
  }
  setupPoll();
}

function setupPoll() {
  if (poll) clearInterval(poll);
  poll = null;
  const needPoll = detail.value && !ended.value && !(enterpriseTurn.value && ENTERPRISE_NODES.includes(String(current.value?.node_type)));
  if (needPoll) poll = setInterval(() => load(true), 20_000);
}

onBeforeUnmount(() => {
  if (poll) clearInterval(poll);
});

watch(
  () => props.no,
  () => {
    detail.value = null;
    page.value = null;
    load();
  },
  { immediate: true },
);

/** 刷新会重建正在填的表单：先存好再刷 */
async function refresh() {
  if (await leaveDraft()) load();
}

function onNodeDone() {
  emit('changed');
  load();
}

async function withdraw() {
  let reason = '';
  try {
    const r = await ElMessageBox.prompt(detail.value?.withdraw_hint || '撤回后本次申请结束，已缴费用按流程的退款规则处理。撤回不触发冷却期。', '撤回申请', {
      inputPlaceholder: '撤回原因（必填）',
      inputValidator: (v: string) => (v && v.trim() ? true : '请填写撤回原因'),
      confirmButtonText: '确定撤回',
      type: 'warning',
    });
    reason = String((r as { value?: string }).value ?? '').trim();
  } catch {
    return;
  }
  try {
    await withdrawApplication(props.no, reason);
    ElMessage.success('已撤回');
    emit('changed');
    load();
  } catch (e) {
    showPartnerError(e, '撤回失败');
  }
}

/** 办理记录里企业能看到的事件；后端只给代号，这里换成中文 */
const EVENT_TEXT: Record<string, string> = {
  started: '发起申请',
  submitted: '提交申请',
  node_completed: '完成一步',
  returned: '退回修改',
  payment_paid: '付款成功',
  payment_timeout: '付款超时',
  suspended: '申请已暂停',
  resumed: '申请已恢复',
  ended: '申请结束',
  refund_requested: '发起退款',
  reminded: '催办提醒',
};
const eventText = (ev: { title?: string | null; event_type?: string | null }) =>
  EVENT_TEXT[ev.title || ''] ?? EVENT_TEXT[ev.event_type || ''] ?? (ev.title || '有新进展');
const events = computed(() => [...(detail.value?.events ?? [])].sort((a, b) => String(b.created_at).localeCompare(String(a.created_at))));
const returned = computed(() => page.value?.returned ?? detail.value?.returned ?? null);
const nodeType = computed(() => page.value?.type ?? current.value?.node_type);
</script>

<template>
  <div class="pad">
    <div class="pad-head">
      <ElButton :icon="ArrowLeft" link @click="emit('back')">返回</ElButton>
      <template v-if="detail">
        <h2 class="pad-title">
          {{ PURPOSES[detail.purpose]?.label ?? '申请' }} · {{ detail.role_name }}
          <span v-if="detail.tier_name">
            <template v-if="detail.from_tier_name">{{ detail.from_tier_name }} → </template>{{ detail.tier_name }}
          </span>
        </h2>
        <FlowStatusTag :status="detail.status" />
        <span class="pad-muted">申请号 {{ detail.instance_no }}</span>
      </template>
      <div class="pad-head__ops">
        <ElButton v-if="detail?.can_withdraw && !ended" type="danger" plain size="small" @click="withdraw">撤回申请</ElButton>
        <ElButton :icon="Refresh" size="small" :loading="loading" @click="refresh">刷新</ElButton>
      </div>
    </div>

    <ElSkeleton v-if="loading && !detail" :rows="8" animated />
    <ElAlert v-else-if="error" type="error" :title="error" show-icon :closable="false" />

    <template v-else-if="detail">
      <ElCard shadow="never" class="pad-card">
        <ElSteps v-if="detail.steps.length" :active="stepActive" finish-status="success" align-center class="pad-steps">
          <ElStep v-for="s in detail.steps" :key="s.node_id" :title="s.name" :status="stepStatus(s)" :description="s.actor ? ACTOR_LABEL[s.actor] : ''" />
        </ElSteps>
      </ElCard>

      <ElAlert
        v-if="returned && !ended && enterpriseTurn"
        type="warning"
        show-icon
        :closable="false"
        class="pad-card"
        :title="`被退回${returned.from_node_name ? `（来自「${returned.from_node_name}」）` : ''}：${returned.reason || '请按意见修改后重新提交'}`"
        :description="[returned.by_name, formatTime(returned.at)].filter((x) => x && x !== '-').join(' · ')"
      />

      <ElCard shadow="never" class="pad-card">
        <template #header>
          <div class="pad-node-head">
            <span class="pad-node-title">{{ ended ? '办理结果' : page?.name || current?.name || '当前步骤' }}</span>
            <ElTag v-if="!ended && current?.actor" size="small" effect="plain">{{ ACTOR_LABEL[current.actor] }}办理</ElTag>
            <span v-if="!ended && (page?.due_at || current?.due_at)" class="pad-muted">请在 {{ formatTime(page?.due_at || current?.due_at) }} 前完成</span>
          </div>
        </template>

        <NodeResult v-if="ended" :detail="detail" :page="page" @reapply="emit('back')" />
        <template v-else-if="enterpriseTurn && page && ENTERPRISE_ACTIVE_STATUSES.includes(detail.status)">
          <NodeForm v-if="nodeType === 'form'" :key="pageKey" :no="no" :page="page" @done="onNodeDone" />
          <NodeUpload v-else-if="nodeType === 'upload'" :key="pageKey" :no="no" :page="page" @done="onNodeDone" />
          <NodeSelfCheck v-else-if="nodeType === 'self_check'" :key="pageKey" :no="no" :page="page" @done="onNodeDone" />
          <NodePayment v-else-if="nodeType === 'payment'" :key="pageKey" :no="no" :page="page" @done="onNodeDone" />
          <NodeExam v-else-if="nodeType === 'exam'" :key="pageKey" :no="no" :page="page" @done="onNodeDone" />
          <NodeWaiting v-else :page="page" :brief="current" :status="detail.status" />
        </template>
        <NodeWaiting v-else-if="current" :page="page" :brief="current" :status="detail.status" />
        <ElEmpty v-else description="流程正在初始化，请稍后刷新" />
      </ElCard>

      <ElCard shadow="never" class="pad-card">
        <template #header>办理记录</template>
        <ElTimeline v-if="events.length">
          <ElTimelineItem v-for="(ev, i) in events" :key="ev.id ?? i" :timestamp="formatTime(ev.created_at)" placement="top">
            <div class="pad-ev">
              <b>{{ eventText(ev) }}</b>
              <span v-if="ev.node_name" class="pad-muted">· {{ ev.node_name }}</span>
              <span v-if="ev.actor_name" class="pad-muted">· {{ ev.actor_name }}</span>
            </div>
            <div v-if="ev.comment || ev.reason" class="pad-ev__comment">{{ ev.comment || ev.reason }}</div>
          </ElTimelineItem>
        </ElTimeline>
        <ElEmpty v-else :image-size="60" description="暂无记录" />
      </ElCard>

      <p class="pad-muted pad-foot">
        流程 {{ detail.flow_code }} v{{ detail.flow_version }} · 发起于 {{ formatTime(detail.started_at) }}
        <template v-if="detail.ended_at">· 结束于 {{ formatTime(detail.ended_at) }}</template>
      </p>
    </template>
  </div>
</template>

<style scoped>
.pad-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  margin-bottom: 12px;
}

.pad-head__ops {
  display: flex;
  gap: 8px;
  margin-left: auto;
}

.pad-title {
  margin: 0;
  font-size: 17px;
  font-weight: 700;
}

.pad-muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.pad-card {
  margin-bottom: 12px;
}

.pad-steps {
  padding: 6px 0;
}

.pad-node-head {
  display: flex;
  align-items: center;
  gap: 8px;
}

.pad-node-title {
  font-weight: 600;
}

.pad-ev {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
  align-items: baseline;
}

.pad-ev__comment {
  margin-top: 4px;
  padding: 6px 10px;
  font-size: 13px;
  white-space: pre-wrap;
  border-radius: 4px;
  background: var(--el-fill-color-light);
}

.pad-foot {
  text-align: right;
}
</style>
