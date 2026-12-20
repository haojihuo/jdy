<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCollapse,
  ElCollapseItem,
  ElDescriptions,
  ElDescriptionsItem,
  ElDivider,
  ElEmpty,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElSkeleton,
  ElTag,
  ElTimeline,
  ElTimelineItem,
} from 'element-plus';
import {
  INTERVENE_OPS,
  PURPOSES,
  TASK_ACTION_LABEL,
  actTask,
  claimTask,
  fetchInstance,
  fetchReviewers,
  formatTime,
  interveneInstance,
  newIdempotencyKey,
  partnerErrorText,
  showPartnerError,
} from '@/service/api/partner-flow';
import EligibilityItems from '@/views/partner-join/components/eligibility-items.vue';
import FlowStatusTag from '@/views/partner-join/components/flow-status-tag.vue';
import FormFields from '@/views/partner-join/components/form-fields.vue';
import RunData from './run-data.vue';

/**
 * 审核页（P2 §8.2）：左侧申请全貌（企业信息、门槛快照、按节点分组的资料与附件、时间线），右侧审核操作区。
 * 审核：通过 / 驳回 / 退回到节点（可选续走方式）/ 转办 / 加签，意见是否必填按节点配置；审核人填写字段按节点配置渲染。
 * 平台干预（P2 §4.7）：全部要填原因；强制通过、强制终止、跳过缴费 / 考试需要第二人复核——
 * 发起后返回「待复核单」，由另一位平台人员在「双人复核」页签处理（发起人自己复核后端返回 DUAL_REVIEW_REQUIRED）。
 */
defineOptions({ name: 'PartnerReviewDetail' });

const props = defineProps<{ no: string; taskId?: Api.PartnerFlow.Id | null }>();
const emit = defineEmits<{ done: [] }>();

const loading = ref(false);
const error = ref('');
const d = ref<Api.PartnerFlow.InstanceDetail | null>(null);
const reviewers = ref<Api.PartnerFlow.PlatformUser[]>([]);

const task = computed(() => d.value?.task ?? null);
const buttons = computed(() => task.value?.buttons ?? ['approve', 'reject', 'return']);
const canAct = computed(() => Boolean(task.value && (task.value.claimed_by_me || !task.value.claimed_by) && task.value.status !== 'done'));
const needClaim = computed(() => Boolean(task.value && !task.value.claimed_by && task.value.post_name));

const form = reactive({
  comment: '',
  data: {} as Record<string, any>,
  target: '' as string,
  resume: 'restart' as 'restart' | 'current',
  transferTo: null as Api.PartnerFlow.Id | null,
  addsign: [] as Api.PartnerFlow.Id[],
  // B 只支持前 / 后加签（AdminRuntimeController 校验 before|after），并加签选项已去掉（R3 P2）
  addsignMode: 'after' as 'before' | 'after',
  submitting: '' as string,
});
const fieldsRef = ref<InstanceType<typeof FormFields>>();

async function load() {
  loading.value = true;
  error.value = '';
  try {
    d.value = await fetchInstance(props.no);
    form.comment = '';
    form.data = {};
    (d.value.task?.review_fields ?? []).forEach((f) => {
      if (f.type === 'checkbox' || f.type === 'attachment' || f.type === 'image') form.data[f.field] = [];
    });
    form.target = d.value.return_targets?.[0]?.node_id ?? '';
  } catch (e) {
    error.value = partnerErrorText(e, '读取申请失败');
  } finally {
    loading.value = false;
  }
}

watch(() => props.no, load, { immediate: true });

async function ensureReviewers() {
  if (!reviewers.value.length) reviewers.value = await fetchReviewers().catch(() => []);
}

const runs = computed(() => [...(d.value?.runs ?? [])].sort((a, b) => String(a.entered_at).localeCompare(String(b.entered_at))));
const openRuns = ref<string[]>(['threshold']);
watch(runs, (list) => {
  // 默认展开每个节点最后一次有数据的运行
  const seen = new Set<string>();
  openRuns.value = ['threshold', ...[...list]
    .reverse()
    .filter((r) => r.data && Object.keys(r.data).length && !seen.has(r.node_id) && seen.add(r.node_id))
    .map((r) => String(r.run_id))];
});

function commentRequired(action: string) {
  // 引擎规则：驳回 / 退回始终要意见；通过只在节点配了 opinion_required 时要
  if (action === 'reject' || action === 'return') return true;
  return action === 'approve' && Boolean(task.value?.opinion_required ?? task.value?.comment_required);
}

async function act(action: Api.PartnerFlow.TaskAction) {
  if (!task.value) return;
  if (commentRequired(action) && !form.comment.trim()) {
    ElMessage.warning(`请填写${TASK_ACTION_LABEL[action]}意见`);
    return;
  }
  if (action === 'approve' && task.value.review_fields?.length && !(await fieldsRef.value?.validate())) {
    ElMessage.warning('请填完审核字段');
    return;
  }
  if (action === 'return' && !form.target) {
    ElMessage.warning('请选择退回到哪个节点');
    return;
  }
  if (action === 'transfer' && !form.transferTo) {
    ElMessage.warning('请选择转办给谁');
    return;
  }
  if (action === 'addsign' && !form.addsign.length) {
    ElMessage.warning('请选择加签人');
    return;
  }
  if (action === 'reject') {
    try {
      await ElMessageBox.confirm('驳回后申请结束（按配置进入冷却期），确定？', '驳回', { type: 'warning' });
    } catch {
      return;
    }
  }
  form.submitting = action;
  try {
    await actTask(
      task.value.id,
      {
        action,
        comment: form.comment.trim(),
        data: action === 'approve' ? { ...form.data } : undefined,
        target_node_id: action === 'return' ? form.target : undefined,
        resume_mode: action === 'return' ? form.resume : undefined,
        transfer_to: action === 'transfer' ? form.transferTo ?? undefined : undefined,
        addsign_user_ids: action === 'addsign' ? form.addsign : undefined,
        addsign_mode: action === 'addsign' ? form.addsignMode : undefined,
        rev: d.value?.current?.rev,
      },
      newIdempotencyKey(),
    );
    ElMessage.success(`已${TASK_ACTION_LABEL[action]}`);
    emit('done');
  } catch (e) {
    showPartnerError(e, `${TASK_ACTION_LABEL[action]}失败`);
    load();
  } finally {
    form.submitting = '';
  }
}

async function claim() {
  if (!task.value) return;
  try {
    await claimTask(task.value.id);
    ElMessage.success('已认领');
    load();
  } catch (e) {
    showPartnerError(e, '认领失败');
  }
}

// ---- 平台干预 ----
const iv = reactive({ op: '' as Api.PartnerFlow.InterveneOp | '', reason: '', target: '', submitting: false });
const ivNeedsDual = computed(() => {
  if (!iv.op) return false;
  if (INTERVENE_OPS[iv.op].dual) return true;
  return iv.op === 'skip' && ['payment', 'exam'].includes(String(d.value?.current?.node_type));
});
const ivOps = computed(() => {
  const st = d.value?.status;
  return (Object.keys(INTERVENE_OPS) as Api.PartnerFlow.InterveneOp[]).filter((op) => {
    if (st === 'suspended') return ['resume', 'terminate', 'force_pass', 'retry_action'].includes(op);
    if (st !== 'running') return false;
    return op !== 'resume';
  });
});

async function intervene() {
  if (!iv.op) return;
  if (!iv.reason.trim()) {
    ElMessage.warning('平台干预必须填写原因');
    return;
  }
  if (iv.op === 'return_to' && !iv.target) {
    ElMessage.warning('请选择退回目标');
    return;
  }
  const label = INTERVENE_OPS[iv.op].label;
  try {
    await ElMessageBox.confirm(
      ivNeedsDual.value ? `「${label}」需要另一位平台人员复核，提交后生成待复核单，复核通过才执行。` : `确定执行「${label}」？`,
      '平台干预',
      { type: 'warning' },
    );
  } catch {
    return;
  }
  iv.submitting = true;
  try {
    const r = await interveneInstance(
      props.no,
      { op: iv.op, reason: iv.reason.trim(), target_node_id: iv.op === 'return_to' ? iv.target : undefined, run_id: d.value?.current?.run_id },
      newIdempotencyKey(),
    );
    // 需要双人复核的干预，B 返回 {status:'PENDING', dual_review:true}（R3 P2）
    if (r?.pending || r?.status === 'PENDING' || r?.dual_review) ElMessage.success('已提交，等待另一位平台人员复核');
    else ElMessage.success(`已${label}`);
    iv.op = '';
    iv.reason = '';
    load();
    emit('done');
  } catch (e) {
    showPartnerError(e, `${label}失败`);
  } finally {
    iv.submitting = false;
  }
}

const events = computed(() => [...(d.value?.events ?? [])].sort((a, b) => String(b.created_at).localeCompare(String(a.created_at))));
</script>

<template>
  <div class="prv">
    <ElSkeleton v-if="loading && !d" :rows="10" animated />
    <ElAlert v-else-if="error" type="error" :title="error" show-icon :closable="false" />
    <div v-else-if="d" class="prv-grid">
      <!-- 左：申请全貌 -->
      <section class="prv-left">
        <div class="prv-title">
          <b>{{ d.company?.name ?? '-' }}</b>
          <ElTag size="small" effect="plain">{{ PURPOSES[d.purpose]?.label }}</ElTag>
          <span>{{ d.role_name }}<template v-if="d.tier_name"> · <template v-if="d.from_tier_name">{{ d.from_tier_name }} → </template>{{ d.tier_name }}</template></span>
          <FlowStatusTag :status="d.status" />
        </div>
        <ElDescriptions :column="3" border size="small" class="mb-12px">
          <ElDescriptionsItem label="申请号">{{ d.instance_no }}</ElDescriptionsItem>
          <ElDescriptionsItem label="企业 ID">{{ d.company?.id ?? '-' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="主体类型">{{ d.company?.subject_type ?? '-' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="认证状态">{{ d.company?.cert_status ?? '-' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="企业套餐">{{ d.company?.edition ?? '-' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="注册时间">{{ formatTime(d.company?.created_at) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="申请人">{{ d.applicant?.name ?? '-' }} {{ d.applicant?.mobile ?? '' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="联系人">{{ d.company?.contact_name ?? '-' }} {{ d.company?.contact_mobile ?? '' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="流程">{{ d.flow_code }} v{{ d.flow_version }}</ElDescriptionsItem>
        </ElDescriptions>

        <ElCollapse v-model="openRuns" class="prv-collapse">
          <ElCollapseItem name="threshold">
            <template #title>
              <b>门槛快照</b>
              <span class="prv-muted ml-8px">申请时冻结，事后指标变化不影响</span>
            </template>
            <EligibilityItems :result="d.threshold_snapshot" compact />
          </ElCollapseItem>
          <ElCollapseItem v-for="r in runs" :key="r.run_id" :name="String(r.run_id)">
            <template #title>
              <span class="prv-run">
                <b>{{ r.name || r.node_id }}</b>
                <span v-if="(r.attempt ?? 1) > 1" class="prv-muted">第 {{ r.attempt }} 次</span>
                <FlowStatusTag :status="r.status" kind="run" />
                <span class="prv-muted">{{ formatTime(r.finished_at || r.entered_at) }} {{ r.operator_name ?? '' }}</span>
              </span>
            </template>
            <RunData :run="r" />
          </ElCollapseItem>
        </ElCollapse>

        <ElDivider content-position="left">办理记录</ElDivider>
        <ElTimeline v-if="events.length">
          <ElTimelineItem v-for="(ev, i) in events" :key="ev.id ?? i" :timestamp="formatTime(ev.created_at)" placement="top">
            <b>{{ ev.title || ev.event_type }}</b>
            <span v-if="ev.node_name" class="prv-muted"> · {{ ev.node_name }}</span>
            <span v-if="ev.actor_name" class="prv-muted"> · {{ ev.actor_name }}</span>
            <div v-if="ev.comment || ev.reason" class="prv-comment">{{ ev.comment || ev.reason }}</div>
          </ElTimelineItem>
        </ElTimeline>
        <ElEmpty v-else :image-size="50" description="暂无记录" />
      </section>

      <!-- 右：操作 -->
      <aside class="prv-right">
        <template v-if="task">
          <div class="prv-box">
            <div class="prv-box__title">
              审核：{{ task.node_name }}
              <ElTag v-if="task.overdue" type="danger" size="small">已超时</ElTag>
            </div>
            <div class="prv-muted">
              {{ task.post_name ? `岗位：${task.post_name}` : '' }}
              <template v-if="task.due_at">· 截止 {{ formatTime(task.due_at) }}</template>
              <template v-if="task.claimed_by_name">· 认领人 {{ task.claimed_by_name }}</template>
            </div>
            <ElAlert v-if="needClaim" type="warning" :closable="false" show-icon title="岗位任务需先认领再办理（防止两人同时审）" class="mt-8px">
              <ElButton size="small" type="primary" class="mt-4px" @click="claim">认领</ElButton>
            </ElAlert>
            <ElAlert v-else-if="!canAct" type="info" :closable="false" show-icon :title="`已由 ${task.claimed_by_name ?? '他人'} 认领`" class="mt-8px" />

            <template v-if="canAct && !needClaim">
              <FormFields v-if="task.review_fields?.length" ref="fieldsRef" :fields="task.review_fields" :model="form.data" label-width="90px" class="mt-10px" />
              <ElInput v-model="form.comment" type="textarea" :rows="3" placeholder="审核意见（驳回 / 退回必填，企业可见）" class="mt-10px" maxlength="1000" show-word-limit />
              <div class="prv-actions">
                <ElButton v-if="buttons.includes('approve')" type="primary" :loading="form.submitting === 'approve'" @click="act('approve')">通过</ElButton>
                <ElButton v-if="buttons.includes('reject')" type="danger" :loading="form.submitting === 'reject'" @click="act('reject')">驳回</ElButton>
              </div>

              <template v-if="buttons.includes('return') && d.return_targets?.length">
                <ElDivider content-position="left">退回</ElDivider>
                <ElSelect v-model="form.target" placeholder="退回到" class="w-full">
                  <ElOption v-for="t in d.return_targets" :key="t.node_id" :value="t.node_id" :label="t.name" />
                </ElSelect>
                <ElRadioGroup v-if="task.return_scope !== 'no_resume'" v-model="form.resume" size="small" class="mt-6px">
                  <ElRadioButton value="restart">后续节点重走</ElRadioButton>
                  <ElRadioButton value="current">改完直接回到本节点</ElRadioButton>
                </ElRadioGroup>
                <ElButton class="mt-6px w-full" :loading="form.submitting === 'return'" @click="act('return')">退回</ElButton>
              </template>

              <template v-if="buttons.includes('transfer') || buttons.includes('addsign')">
                <ElDivider content-position="left">转办 / 加签</ElDivider>
                <div v-if="buttons.includes('transfer')" class="prv-inline">
                  <ElSelect v-model="form.transferTo" filterable placeholder="转办给" class="flex-1" @visible-change="(v: boolean) => v && ensureReviewers()">
                    <ElOption v-for="u in reviewers" :key="u.id" :value="u.id" :label="u.name" />
                  </ElSelect>
                  <ElButton :loading="form.submitting === 'transfer'" @click="act('transfer')">转办</ElButton>
                </div>
                <div v-if="buttons.includes('addsign')" class="prv-inline mt-6px">
                  <ElSelect v-model="form.addsign" multiple filterable placeholder="加签人" class="flex-1" @visible-change="(v: boolean) => v && ensureReviewers()">
                    <ElOption v-for="u in reviewers" :key="u.id" :value="u.id" :label="u.name" />
                  </ElSelect>
                  <ElSelect v-model="form.addsignMode" class="w-90px">
                    <ElOption value="before" label="前加签" />
                    <ElOption value="after" label="后加签" />
                  </ElSelect>
                  <ElButton :loading="form.submitting === 'addsign'" @click="act('addsign')">加签</ElButton>
                </div>
              </template>
            </template>
          </div>
        </template>
        <ElAlert v-else type="info" :closable="false" show-icon title="当前没有需要你审核的任务" class="mb-12px" />

        <div v-if="ivOps.length" class="prv-box">
          <div class="prv-box__title">平台干预</div>
          <ElSelect v-model="iv.op" placeholder="选择操作" class="w-full">
            <ElOption v-for="op in ivOps" :key="op" :value="op" :label="`${INTERVENE_OPS[op].label}${INTERVENE_OPS[op].dual ? '（双人）' : ''}`">
              <span>{{ INTERVENE_OPS[op].label }}</span>
              <span class="prv-opt-hint">{{ INTERVENE_OPS[op].hint }}</span>
            </ElOption>
          </ElSelect>
          <ElSelect v-if="iv.op === 'return_to'" v-model="iv.target" placeholder="退回到（不受节点退回范围限制）" class="mt-6px w-full">
            <ElOption v-for="r in runs.filter((x) => x.actor === 'E')" :key="r.run_id" :value="r.node_id" :label="r.name || r.node_id" />
          </ElSelect>
          <ElAlert v-if="ivNeedsDual" type="warning" :closable="false" show-icon class="mt-6px" title="需要双人复核：提交后由另一位平台人员在「双人复核」里通过才执行。" />
          <ElInput v-if="iv.op" v-model="iv.reason" type="textarea" :rows="2" placeholder="原因（必填，写入审计）" class="mt-6px" />
          <ElButton v-if="iv.op" type="warning" class="mt-6px w-full" :loading="iv.submitting" @click="intervene">
            {{ ivNeedsDual ? '提交复核' : '执行' }}
          </ElButton>
        </div>
      </aside>
    </div>
  </div>
</template>

<style scoped>
.prv-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 340px;
  gap: 16px;
}

.prv-title {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  margin-bottom: 10px;
  font-size: 15px;
}

.prv-muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.prv-run {
  display: flex;
  gap: 8px;
  align-items: center;
}

.prv-comment {
  margin-top: 4px;
  padding: 4px 8px;
  font-size: 13px;
  border-radius: 4px;
  background: var(--el-fill-color-light);
}

.prv-right {
  position: sticky;
  top: 0;
  align-self: start;
}

.prv-box {
  padding: 12px;
  margin-bottom: 12px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: var(--el-fill-color-lighter);
}

.prv-box__title {
  display: flex;
  gap: 6px;
  align-items: center;
  margin-bottom: 4px;
  font-weight: 600;
}

.prv-actions {
  display: flex;
  gap: 8px;
  margin-top: 10px;
}

.prv-actions .el-button {
  flex: 1;
}

.prv-inline {
  display: flex;
  gap: 6px;
}

.prv-opt-hint {
  float: right;
  margin-left: 10px;
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}
</style>
