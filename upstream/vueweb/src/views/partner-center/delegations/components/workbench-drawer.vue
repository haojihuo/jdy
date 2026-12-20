<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCheckbox,
  ElDescriptions,
  ElDescriptionsItem,
  ElDialog,
  ElDrawer,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import {
  acceptDelegation,
  declineDelegation,
  enterDelegation,
  fetchWorkbenchDelegation,
  fetchWorkbenchStaff,
  requestTerminateDelegation,
  saveDelegationProgress,
  saveDelegationStaff,
  submitDelegation,
  withdrawDelegation,
} from '@/service/api/partner-delegation';
import { usePartnerError } from '@/components/partner/use-partner-error';
import PartnerMembershipPicker from '@/components/partner/partner-membership-picker.vue';
import { can, countdown, fmtTime, kindsText } from '@/components/delegation/delegation-dict';
import { enterInNewTab } from '@/components/delegation/use-delegate-enter';
import DelegationStatusTag from '@/components/delegation/delegation-status-tag.vue';
import DelegationScopeView from '@/components/delegation/delegation-scope-view.vue';
import DelegationTimeline from '@/components/delegation/delegation-timeline.vue';
import StaffEditor from './staff-editor.vue';

/**
 * 伙伴侧委托详情（委托工作台）：接受（选身份 + 指派成员 + 确认 AI 付款方）、拒绝、成员指派、进入沙箱 / 客户企业、进度、提交 / 撤回、申请终止。
 * 「进入」只在新标签页里换委托 token，本页（伙伴自己的会话）不受影响。
 * 伙伴侧只看得到委托单和沙箱信息，看不到客户的业务数据（P5 §7）。
 */
defineOptions({ name: 'WorkbenchDelegationDrawer' });

const props = defineProps<{ id: number | null }>();
const emit = defineEmits<{ close: []; changed: [] }>();
const { handlePartnerError } = usePartnerError();

type StaffRow = { user_id: number; role: Api.PartnerDelegation.StaffRole };

const d = ref<Api.PartnerDelegation.Delegation | null>(null);
/** 最近一轮被驳回的提交（工作台详情带 submissions，倒序） */
const lastRejected = computed(() => (d.value?.submissions ?? []).find((x) => x.status === 'rejected') ?? null);
const pausedText = computed(() => {
  const by = d.value?.paused_by || 'CUSTOMER';
  if (by === 'PLATFORM') return '平台暂停了这张委托，所有委托身份已收回；需等平台恢复后再进入。';
  if (by === 'FREEZE') return '你们的伙伴资格被平台冻结，委托已自动暂停；解除冻结、平台恢复后再进入。';
  if (by === 'COOP') return '与该企业的合作已结束或暂停，委托已自动暂停。';
  return '企业已暂停这张委托，所有委托身份已收回；企业恢复后再进入。';
});
const loading = ref(false);
const busy = ref('');
const tab = ref('overview');
const staff = ref<StaffRow[]>([]);
const staffDirty = ref(false);
const milestones = ref<Api.PartnerDelegation.Milestone[]>([]);

const visible = computed(() => props.id !== null);
const hasBuild = computed(() => (d.value?.types ?? []).some((k) => k === 'build_new' || k === 'modify'));
const hasData = computed(() => d.value?.types.includes('data') ?? false);
const capability = computed(() => (hasBuild.value ? 'CAP_DELEGATE_BUILD' : 'CAP_DELEGATE_DATA'));
const acceptCountdown = computed(() => (d.value?.status === 'PENDING_ACCEPT' ? countdown(d.value.accept_by) : null));
const enterCountdown = computed(() => (d.value?.status === 'READY' ? countdown(d.value.first_enter_by) : null));

async function load() {
  if (props.id === null) return;
  loading.value = true;
  try {
    d.value = await fetchWorkbenchDelegation(props.id);
    milestones.value = d.value.milestones.map((m) => ({ ...m }));
    staffDirty.value = false;
    if (!['PENDING_ACCEPT', 'DECLINED', 'EXPIRED', 'CANCELLED'].includes(d.value.status)) {
      staff.value = (await fetchWorkbenchStaff(props.id).catch(() => []))
        .filter((s) => s.side !== 'customer')
        .map((s) => ({ user_id: s.user_id, role: s.role }));
    } else {
      staff.value = [];
    }
  } catch (e) {
    handlePartnerError(e, '委托详情加载失败');
  } finally {
    loading.value = false;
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

function allowed(action: string, fallback: string[]) {
  return d.value ? can(d.value, action, fallback) : false;
}

async function run(key: string, fn: () => Promise<unknown>, ok: string) {
  busy.value = key;
  try {
    await fn();
    ElMessage.success(ok);
    emit('changed');
    await load();
  } catch (e) {
    handlePartnerError(e, '操作失败');
  } finally {
    busy.value = '';
  }
}

// ---- 接受 ----
const acceptOpen = ref(false);
const acceptMembership = ref<number | null>(null);
const acceptAiConfirmed = ref(false);
const acceptStaff = ref<StaffRow[]>([]);
function openAccept() {
  acceptMembership.value = d.value?.membership_id ?? null;
  acceptAiConfirmed.value = false;
  acceptStaff.value = [];
  acceptOpen.value = true;
}
async function doAccept() {
  if (!d.value) return;
  if (!acceptStaff.value.some((s) => s.role === 'lead')) {
    ElMessage.warning('请至少指派一位负责人');
    return;
  }
  if (!acceptAiConfirmed.value) {
    ElMessage.warning('请确认 AI 点数付款方');
    return;
  }
  const id = d.value.id;
  acceptOpen.value = false;
  await run('accept', () => acceptDelegation(id, { membership_id: acceptMembership.value, staff: acceptStaff.value, ai_payer_confirmed: true }), '已接受委托');
}

async function decline() {
  if (!d.value) return;
  const id = d.value.id;
  try {
    const { value } = await ElMessageBox.prompt('请填写拒绝原因（企业可以看到）：', '拒绝委托', {
      inputValidator: (v: string) => (v && v.trim().length >= 2) || '请填写原因',
    });
    await run('decline', () => declineDelegation(id, value.trim()), '已拒绝');
  } catch {
    // 取消
  }
}

async function saveStaff() {
  if (!d.value) return;
  if (!staff.value.some((s) => s.role === 'lead')) {
    ElMessage.warning('至少需要一位负责人');
    return;
  }
  const id = d.value.id;
  await run('staff', () => saveDelegationStaff(id, staff.value), '成员已更新（被移除的人约 15 秒内失去访问）');
}

async function enter(target: Api.PartnerDelegation.Target) {
  if (!d.value) return;
  const id = d.value.id;
  busy.value = `enter-${target}`;
  try {
    await enterInNewTab(() => enterDelegation(id, target), { via: 'workbench', delegation_id: id, target });
  } catch (e) {
    handlePartnerError(e, '进入失败');
  } finally {
    busy.value = '';
  }
}

function addMilestone() {
  milestones.value.push({ title: '', done: false, note: '' });
}
async function saveProgress() {
  if (!d.value) return;
  const list = milestones.value.filter((m) => m.title.trim());
  const id = d.value.id;
  await run('progress', () => saveDelegationProgress(id, list), '进度已更新');
}

async function submit() {
  if (!d.value) return;
  const id = d.value.id;
  try {
    const { value } = await ElMessageBox.prompt(
      hasBuild.value ? '提交后沙箱对你们只读，企业开始审核差异。填写提交说明：' : '声明数据维护已完成，企业开始核对变更账本。填写说明：',
      '提交审核',
      { inputType: 'textarea', inputValidator: (v: string) => (v && v.trim().length >= 2) || '请填写说明' },
    );
    await run('submit', () => submitDelegation(id, value.trim()), '已提交');
  } catch {
    // 取消
  }
}

async function withdraw() {
  if (!d.value) return;
  const id = d.value.id;
  try {
    await ElMessageBox.confirm('撤回提交后可以继续修改。', '撤回提交', { type: 'warning' });
    await run('withdraw', () => withdrawDelegation(id), '已撤回');
  } catch {
    // 取消
  }
}

async function requestTerminate() {
  if (!d.value) return;
  const id = d.value.id;
  try {
    const { value } = await ElMessageBox.prompt('申请终止需要企业确认。请填写原因：', '申请终止', {
      type: 'warning',
      inputValidator: (v: string) => (v && v.trim().length >= 2) || '请填写原因',
    });
    await run('terminate', () => requestTerminateDelegation(id, value.trim()), '已提交终止申请');
  } catch {
    // 取消
  }
}
</script>

<template>
  <ElDrawer :model-value="visible" size="min(980px, 92vw)" :with-header="false" @update:model-value="(v: boolean) => { if (!v) emit('close'); }">
    <div v-loading="loading" class="wb-detail">
      <template v-if="d">
        <div class="wb-detail__head">
          <div>
            <div class="flex items-center gap-8px">
              <span class="text-18px font-semibold">委托单 {{ d.no }}</span>
              <DelegationStatusTag :status="d.status" :flags="d.flags" />
            </div>
            <div class="mt-4px text-13px text-#606266">
              {{ d.customer_name || '客户企业' }} · {{ kindsText(d.types) }} · 交付期限 {{ fmtTime(d.deliver_by) }}
            </div>
            <div v-if="acceptCountdown" class="mt-4px text-13px" :class="acceptCountdown.overdue ? 'text-#f56c6c' : 'text-#e6a23c'">
              接受时限：{{ acceptCountdown.overdue ? '已超时' : `还剩 ${acceptCountdown.text}` }}
            </div>
            <div v-if="enterCountdown" class="mt-4px text-13px" :class="enterCountdown.overdue ? 'text-#f56c6c' : 'text-#e6a23c'">
              首次进入时限：{{ enterCountdown.overdue ? '已超时（会计入评分）' : `还剩 ${enterCountdown.text}` }}
            </div>
          </div>
          <div class="wb-detail__actions">
            <ElButton v-if="allowed('accept', ['PENDING_ACCEPT'])" type="primary" @click="openAccept">接受</ElButton>
            <ElButton v-if="allowed('decline', ['PENDING_ACCEPT'])" :loading="busy === 'decline'" @click="decline">拒绝</ElButton>
            <ElButton
              v-if="hasBuild && d.sandbox_company_id && allowed('enter-sandbox', ['READY', 'IN_PROGRESS', 'REJECTED'])"
              type="warning"
              :loading="busy === 'enter-sandbox'"
              @click="enter('sandbox')"
            >
              进入沙箱
            </ElButton>
            <ElButton v-if="hasData && allowed('enter-production', ['READY', 'IN_PROGRESS', 'REJECTED'])" type="danger" plain :loading="busy === 'enter-production'" @click="enter('production')">
              进入客户企业（数据维护）
            </ElButton>
            <ElButton v-if="allowed('submit', ['IN_PROGRESS', 'REJECTED'])" type="primary" :loading="busy === 'submit'" @click="submit">提交审核</ElButton>
            <ElButton v-if="allowed('withdraw', ['SUBMITTED'])" :loading="busy === 'withdraw'" @click="withdraw">撤回提交</ElButton>
            <ElButton v-if="allowed('request-terminate', ['READY', 'IN_PROGRESS', 'PAUSED', 'REJECTED'])" type="danger" link :loading="busy === 'terminate'" @click="requestTerminate">申请终止</ElButton>
          </div>
        </div>

        <ElAlert
          v-if="d.status === 'PAUSED'"
          type="warning"
          :closable="false"
          show-icon
          :title="pausedText"
          class="mb-8px"
        />
        <ElAlert
          v-if="d.status === 'REJECTED' && lastRejected"
          type="error"
          :closable="false"
          show-icon
          :title="`第 ${lastRejected.round} 轮提交被驳回`"
          class="mb-8px"
        >
          <div class="whitespace-pre-wrap">{{ lastRejected.comment || '（客户没有填写总体意见）' }}</div>
          <div v-if="Object.keys(lastRejected.comment_items || {}).length" class="mt-4px">
            另有 {{ Object.keys(lastRejected.comment_items || {}).length }} 条逐项意见，见「审核记录」页签。
          </div>
        </ElAlert>

        <ElTabs v-model="tab">
          <ElTabPane label="概览" name="overview">
            <ElDescriptions :column="2" border size="small">
              <ElDescriptionsItem label="客户企业">{{ d.customer_name || '—' }}</ElDescriptionsItem>
              <ElDescriptionsItem label="类型">{{ kindsText(d.types) }}</ElDescriptionsItem>
              <ElDescriptionsItem label="交付期限">{{ fmtTime(d.deliver_by) }}</ElDescriptionsItem>
              <ElDescriptionsItem label="访问有效期">{{ fmtTime(d.access_expires_at) }}</ElDescriptionsItem>
              <ElDescriptionsItem label="AI 点数">
                {{ d.ai_payer === 'CUSTOMER' ? '客户承担' : '我方承担' }}
                <template v-if="d.ai_payer === 'CUSTOMER' && d.ai_cap_points !== null">（上限 {{ d.ai_cap_points }} 点）</template>
              </ElDescriptionsItem>
              <ElDescriptionsItem label="最多进入人数">{{ d.max_staff ?? '—' }}</ElDescriptionsItem>
            </ElDescriptions>
            <div class="section-title">委托范围</div>
            <DelegationScopeView :scope="d.scope" />
            <div class="section-title">需求说明</div>
            <pre class="requirement">{{ d.requirement_md || '—' }}</pre>
          </ElTabPane>

          <ElTabPane v-if="!['PENDING_ACCEPT', 'DECLINED', 'EXPIRED', 'CANCELLED'].includes(d.status)" label="成员" name="staff">
            <StaffEditor v-model="staff" :max-staff="d.max_staff" :has-build="hasBuild" :has-data="hasData" @update:model-value="staffDirty = true" />
            <div class="mt-10px">
              <ElButton type="primary" :disabled="!staffDirty || !allowed('staff', ['READY', 'IN_PROGRESS', 'PAUSED', 'REJECTED', 'SUBMITTED'])" :loading="busy === 'staff'" @click="saveStaff">
                保存指派
              </ElButton>
            </div>
          </ElTabPane>

          <ElTabPane v-if="!['PENDING_ACCEPT', 'DECLINED', 'EXPIRED', 'CANCELLED'].includes(d.status)" label="进度" name="progress">
            <div v-for="(m, i) in milestones" :key="i" class="ms-row">
              <ElCheckbox v-model="m.done" />
              <ElInput v-model="m.title" placeholder="里程碑" class="w-260px" size="small" />
              <ElInput v-model="m.note" placeholder="备注（可选）" class="flex-1" size="small" />
              <ElButton link type="danger" size="small" @click="milestones.splice(i, 1)">删除</ElButton>
            </div>
            <div class="mt-8px flex gap-8px">
              <ElButton size="small" @click="addMilestone">添加里程碑</ElButton>
              <ElButton size="small" type="primary" :loading="busy === 'progress'" @click="saveProgress">保存进度</ElButton>
            </div>
            <div class="mt-6px text-12px text-#909399">企业在委托详情里能看到你们填写的进度。</div>
          </ElTabPane>

          <ElTabPane v-if="(d.submissions || []).length" label="审核记录" name="reviews">
            <ElTable :data="d.submissions" size="small" border>
              <ElTableColumn label="轮次" prop="round" width="60" />
              <ElTableColumn label="结果" width="90">
                <template #default="{ row }">
                  <ElTag size="small" :type="row.status === 'approved' ? 'success' : row.status === 'rejected' ? 'danger' : row.status === 'pending' ? 'warning' : 'info'">
                    {{ ({ pending: '待审核', approved: '已通过', rejected: '已驳回', withdrawn: '已撤回' } as Record<string, string>)[row.status] || row.status }}
                  </ElTag>
                </template>
              </ElTableColumn>
              <ElTableColumn label="客户意见" min-width="260">
                <template #default="{ row }">
                  <div v-if="row.comment" class="whitespace-pre-wrap">{{ row.comment }}</div>
                  <ul v-if="Object.keys(row.comment_items || {}).length" class="comment-items">
                    <li v-for="(text, key) in row.comment_items" :key="key"><span class="text-#909399">{{ key }}：</span>{{ text }}</li>
                  </ul>
                  <span v-if="!row.comment && !Object.keys(row.comment_items || {}).length" class="text-#c0c4cc">—</span>
                </template>
              </ElTableColumn>
              <ElTableColumn label="提交时间" width="140">
                <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
              </ElTableColumn>
              <ElTableColumn label="审核时间" width="140">
                <template #default="{ row }">{{ fmtTime(row.reviewed_at) }}</template>
              </ElTableColumn>
            </ElTable>
          </ElTabPane>

          <ElTabPane label="时间线" name="timeline">
            <DelegationTimeline v-if="tab === 'timeline'" :id="d.id" side="workbench" />
          </ElTabPane>
        </ElTabs>
      </template>
    </div>

    <ElDialog v-model="acceptOpen" title="接受委托" width="680px" append-to-body>
      <template v-if="d">
        <div class="section-title mt-0">以哪个身份接受</div>
        <PartnerMembershipPicker v-model="acceptMembership" :capability="capability" class="w-320px" />
        <div class="section-title">指派成员</div>
        <StaffEditor v-model="acceptStaff" :max-staff="d.max_staff" :has-build="hasBuild" :has-data="hasData" />
        <div class="section-title">AI 点数</div>
        <ElCheckbox v-model="acceptAiConfirmed">
          已确认：委托期间 AI 点数由{{ d.ai_payer === 'CUSTOMER' ? `客户承担${d.ai_cap_points !== null ? `（上限 ${d.ai_cap_points} 点，超出后不能再用）` : ''}` : '我方承担' }}
        </ElCheckbox>
        <ElAlert type="info" :closable="false" class="mt-10px" title="接受后会占用一个「同时委托数」名额；成员用自己的账号进入，全程留痕、带水印。" />
      </template>
      <template #footer>
        <ElButton @click="acceptOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="busy === 'accept'" @click="doAccept">接受</ElButton>
      </template>
    </ElDialog>
  </ElDrawer>
</template>

<style scoped>
.wb-detail {
  min-height: 300px;
  padding: 4px 8px;
}
.wb-detail__head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  padding-bottom: 12px;
  margin-bottom: 8px;
  border-bottom: 1px solid var(--el-border-color-lighter);
}
.wb-detail__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.wb-detail__actions :deep(.el-button + .el-button) {
  margin-left: 0;
}
.comment-items {
  padding-left: 16px;
  margin: 4px 0 0;
  font-size: 12px;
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
.ms-row {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 6px;
}
</style>
