<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDescriptions,
  ElDescriptionsItem,
  ElDrawer,
  ElEmpty,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
  ElTooltip,
} from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import {
  adminDelegationAction,
  decideAdminReview,
  fetchAdminDelegation,
  fetchAdminDelegationSummary,
  fetchAdminDelegations,
  fetchAdminDesignLocks,
  forceUnlockDesignLock,
  requestForceTerminate,
} from '@/service/api/partner-delegation';
import { usePartnerError } from '@/components/partner/use-partner-error';
import {
  ATTENTION_META,
  DELEGATION_STATUS,
  PUBLISH_STATUS,
  STAFF_ROLE_LABEL,
  TARGET_LABEL,
  TERMINATED_BY_LABEL,
  can,
  fmtTime,
  kindsText,
} from '@/components/delegation/delegation-dict';
import DelegationStatusTag from '@/components/delegation/delegation-status-tag.vue';
import DelegationScopeView from '@/components/delegation/delegation-scope-view.vue';
import DelegationTimeline from '@/components/delegation/delegation-timeline.vue';
import DelegationAuditTable from '@/components/delegation/delegation-audit-table.vue';

/**
 * 平台管理 → 委托监管（routeKey platform-manage_partner-delegations，契约 §8 F 行；第二批 W4 打磨）。
 * 全平台委托单列表 / 详情 / 审计；风控暂停、恢复、终止；设计锁列表与强制解锁（解锁会给委托打「有冲突风险」标记）。
 * W4：顶部「需要关注」（卡在发布中、待复核终止、发布后待终止、授权同步失败、发布已放弃）可一键筛选；
 *     卡在 PUBLISHING 的单子：发布任务结束或超时后可发起「终止卡住的发布」，另一位平台管理员复核后执行（双人，F §5 第 24 条）。
 */
defineOptions({ name: 'PlatformManagePartnerDelegations' });

type Dlg = Api.PartnerDelegation.Delegation;
type Attention = Api.PartnerDelegation.AttentionKind;

const route = useRoute();
const { handlePartnerError } = usePartnerError();

const mainTab = ref<'list' | 'locks'>('list');

// ---- 汇总 ----
const summary = ref<Api.PartnerDelegation.AdminSummary | null>(null);
async function loadSummary() {
  try {
    summary.value = await fetchAdminDelegationSummary();
  } catch {
    summary.value = null; // 汇总失败不挡列表
  }
}
const ATTENTION_ORDER: Attention[] = ['publishing_stuck', 'pending_review', 'terminate_deferred', 'sync_error', 'publish_abandoned'];

// ---- 列表 ----
const rows = ref<Dlg[]>([]);
const total = ref(0);
const loading = ref(false);
const q = reactive({ page: 1, page_size: 20, status: '', keyword: '', attention: '' as Attention | '' });

async function load() {
  loading.value = true;
  try {
    const r = await fetchAdminDelegations({
      page: q.page,
      page_size: q.page_size,
      status: q.status || undefined,
      keyword: q.keyword.trim() || undefined,
      attention: q.attention || undefined,
    });
    rows.value = r.items;
    total.value = r.total;
  } catch (e) {
    handlePartnerError(e, '委托列表加载失败');
  } finally {
    loading.value = false;
  }
}
function search() {
  q.page = 1;
  load();
}
function refreshAll() {
  load();
  loadSummary();
}
function pickAttention(k: Attention) {
  q.attention = q.attention === k ? '' : k;
  q.status = '';
  search();
}

/** 列表里的「关注」小标签 */
function rowAlerts(row: Dlg): { label: string; type: 'danger' | 'warning' | 'info' }[] {
  const out: { label: string; type: 'danger' | 'warning' | 'info' }[] = [];
  if (row.publishing) {
    out.push({
      label: `发布中 ${minutesText(row.publishing.minutes)}`,
      type: row.publishing.timed_out ? 'danger' : 'info',
    });
  }
  if (row.terminate_deferred) out.push({ label: '发布后终止', type: 'warning' });
  if (row.access_sync_error) out.push({ label: '授权同步失败', type: 'danger' });
  return out;
}

function minutesText(m: number): string {
  if (m < 60) return `${m} 分钟`;
  const h = Math.floor(m / 60);
  return h < 48 ? `${h} 小时 ${m % 60} 分` : `${Math.floor(h / 24)} 天`;
}

// ---- 详情 ----
const detailId = ref<number | null>(null);
const detail = ref<Dlg | null>(null);
const detailLoading = ref(false);
const detailTab = ref('overview');
const busy = ref('');

async function loadDetail() {
  if (detailId.value === null) return;
  detailLoading.value = true;
  try {
    detail.value = await fetchAdminDelegation(detailId.value);
  } catch (e) {
    handlePartnerError(e, '委托详情加载失败');
  } finally {
    detailLoading.value = false;
  }
}
watch(detailId, (id) => {
  detail.value = null;
  detailTab.value = 'overview';
  if (id !== null) loadDetail();
});

async function afterAction() {
  await Promise.all([loadDetail(), load(), loadSummary()]);
}

const TERMINABLE_FALLBACK = [
  'PENDING_ACCEPT',
  'PREPARING',
  'PREPARE_FAILED',
  'READY',
  'IN_PROGRESS',
  'PAUSED',
  'SUBMITTED',
  'REJECTED',
  'APPROVED',
  'PUBLISH_FAILED',
  'ROLLED_BACK',
  'PUBLISHED',
  'ACCEPTANCE',
];

async function act(action: 'pause' | 'terminate') {
  if (!detail.value) return;
  const id = detail.value.id;
  const title = action === 'pause' ? '风控暂停' : '强制终止';
  const afterPublish = ['PUBLISHED', 'ACCEPTANCE'].includes(detail.value.status);
  const hint =
    action === 'pause'
      ? '暂停后会立即吊销这张委托的全部委托身份；平台暂停的只能由平台在这里恢复（企业不能自行恢复）。请填写原因（企业与服务商都能看到）：'
      : `终止不可恢复：吊销全部委托身份、释放设计锁、沙箱进入清理流程。${afterPublish ? '这张委托已经发布到生产，终止不会撤回已发布的内容（企业仍可在验收期内自行回滚）。' : ''}请填写原因（企业与服务商都能看到）：`;
  try {
    const { value } = await ElMessageBox.prompt(hint, title, {
      type: 'warning',
      inputType: 'textarea',
      confirmButtonText: title,
      inputValidator: (v: string) => (v && v.trim().length >= 4) || '原因至少 4 个字',
    });
    busy.value = action;
    await adminDelegationAction(id, action, value.trim());
    ElMessage.success(`${title}已执行`);
    await afterAction();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handlePartnerError(e, '操作失败');
  } finally {
    busy.value = '';
  }
}

/** 恢复暂停（R3 P1-13）：平台能恢复任何来源的暂停；恢复后服务商需要重新进入 */
const PAUSED_BY_LABEL: Record<string, string> = { CUSTOMER: '企业暂停', PLATFORM: '平台暂停', FREEZE: '伙伴冻结自动暂停', COOP: '合作结束自动暂停' };
async function resume() {
  if (!detail.value) return;
  const id = detail.value.id;
  const by = detail.value.paused_by || 'CUSTOMER';
  try {
    await ElMessageBox.confirm(
      `${by === 'FREEZE' ? '这张委托是因为伙伴被冻结而自动暂停的，请确认冻结已解除。' : ''}恢复后委托回到暂停前的状态，服务商需要重新进入。确定恢复？`,
      `恢复委托（${PAUSED_BY_LABEL[by] || by}）`,
      { type: 'warning', confirmButtonText: '恢复' },
    );
    busy.value = 'resume';
    await adminDelegationAction(id, 'resume', '');
    ElMessage.success('已恢复');
    await afterAction();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handlePartnerError(e, '恢复失败');
  } finally {
    busy.value = '';
  }
}

// ---- 卡在发布中（W4） ----
const check = computed(() => detail.value?.force_terminate_check ?? null);
const pendingReview = computed(() => detail.value?.pending_review ?? check.value?.pending_review ?? null);

async function startForceTerminate() {
  if (!detail.value || !check.value) return;
  const id = detail.value.id;
  const c = check.value;
  try {
    const { value } = await ElMessageBox.prompt(
      `发布已进行 ${minutesText(c.minutes)}，沙箱任务状态「${c.task_state}」。终止会放弃这次发布（生产上可能有发布了一半的内容，需要事后核对），` +
        '收回全部委托身份、释放设计锁。提交后需要另一位平台管理员复核才执行。请填写原因：',
      '终止卡住的发布（双人）',
      {
        type: 'warning',
        inputType: 'textarea',
        confirmButtonText: '提交复核',
        inputValidator: (v: string) => (v && v.trim().length >= 4) || '原因至少 4 个字',
      },
    );
    busy.value = 'force';
    await requestForceTerminate(id, value.trim());
    ElMessage.success('已提交，等另一位平台管理员复核');
    await afterAction();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handlePartnerError(e, '发起失败');
  } finally {
    busy.value = '';
  }
}

async function decide(verdict: 'approve' | 'reject') {
  const r = pendingReview.value;
  if (!r) return;
  try {
    const { value } = await ElMessageBox.prompt(
      verdict === 'approve'
        ? '复核通过后立即执行：系统会先按沙箱最新状态同步一次——发布其实已成功的不会终止；仍卡着的放弃发布并终止。复核意见（可选）：'
        : '驳回后这张终止单作废，委托保持发布中。驳回理由：',
      verdict === 'approve' ? '复核通过' : '驳回终止',
      {
        type: verdict === 'approve' ? 'warning' : 'info',
        inputType: 'textarea',
        confirmButtonText: verdict === 'approve' ? '通过并执行' : '驳回',
        inputValidator: (v: string) => verdict === 'approve' || (v && v.trim().length >= 2) || '请填写驳回理由',
      },
    );
    busy.value = verdict;
    const res = await decideAdminReview(r.id, verdict, value?.trim());
    if (verdict === 'reject') ElMessage.success('已驳回');
    else if (res?.result && res.result.terminated === false) ElMessage.info(String(res.result.message || '发布已经结束，未终止'));
    else ElMessage.success('已终止');
    await afterAction();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handlePartnerError(e, '复核失败（发起人本人不能复核）');
  } finally {
    busy.value = '';
  }
}

// ---- 设计锁 ----
const locks = ref<Api.PartnerDelegation.DesignLock[]>([]);
const locksLoading = ref(false);
async function loadLocks() {
  locksLoading.value = true;
  try {
    locks.value = await fetchAdminDesignLocks();
  } catch (e) {
    handlePartnerError(e, '设计锁加载失败');
  } finally {
    locksLoading.value = false;
  }
}
async function unlock(lock: Api.PartnerDelegation.DesignLock) {
  try {
    const { value } = await ElMessageBox.prompt(
      `强制解锁「${lock.system_name || `系统 #${lock.system_id}`}」后，企业可以直接修改结构；委托单 ${lock.delegation_no || `#${lock.delegation_id}`} 会被标记「有冲突风险」，发布时需要重新核对冲突。请填写原因：`,
      '强制解锁',
      {
        type: 'warning',
        inputType: 'textarea',
        confirmButtonText: '强制解锁',
        inputValidator: (v: string) => (v && v.trim().length >= 4) || '原因至少 4 个字',
      },
    );
    busy.value = `unlock-${lock.id}`;
    await forceUnlockDesignLock(lock.id, value.trim());
    ElMessage.success('已解锁');
    await loadLocks();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handlePartnerError(e, '解锁失败');
  } finally {
    busy.value = '';
  }
}

watch(mainTab, (t) => {
  if (t === 'locks') loadLocks();
});

const partnerStaff = computed(() => (detail.value?.staff ?? []).filter((s) => s.side === 'partner'));
const customerStaff = computed(() => (detail.value?.staff ?? []).filter((s) => s.side === 'customer'));

onMounted(() => {
  const att = String(route.query.attention ?? '') as Attention;
  if (ATTENTION_ORDER.includes(att)) q.attention = att;
  load();
  loadSummary();
  const id = Number(route.query.id);
  if (Number.isFinite(id) && id > 0) detailId.value = id;
});
</script>

<template>
  <div class="pm-dlg">
    <ElCard shadow="never">
      <ElTabs v-model="mainTab">
        <ElTabPane label="委托单" name="list">
          <div v-if="summary" class="pm-dlg__summary">
            <div class="pm-dlg__stat">
              <div class="pm-dlg__stat-num">{{ summary.open }}</div>
              <div class="pm-dlg__stat-label">在途委托</div>
            </div>
            <ElTooltip v-for="k in ATTENTION_ORDER" :key="k" :content="ATTENTION_META[k].desc" placement="top">
              <div
                class="pm-dlg__stat is-click"
                :class="[{ 'is-active': q.attention === k, 'is-hot': summary.attention[k] > 0 }, `is-${ATTENTION_META[k].type}`]"
                @click="pickAttention(k)"
              >
                <div class="pm-dlg__stat-num">{{ summary.attention[k] }}</div>
                <div class="pm-dlg__stat-label">{{ ATTENTION_META[k].label }}</div>
              </div>
            </ElTooltip>
          </div>
          <div class="mb-12px flex flex-wrap items-center gap-8px">
            <ElInput v-model="q.keyword" placeholder="单号 / 企业 / 服务商" clearable class="w-240px" @keyup.enter="search" @clear="search" />
            <ElSelect v-model="q.status" placeholder="全部状态" clearable class="w-180px" @change="search">
              <ElOption v-for="(m, k) in DELEGATION_STATUS" :key="k" :label="`${m.label}${summary?.by_status[k as Api.PartnerDelegation.Status] ? `（${summary.by_status[k as Api.PartnerDelegation.Status]}）` : ''}`" :value="k" />
            </ElSelect>
            <ElSelect v-model="q.attention" placeholder="需要关注" clearable class="w-160px" @change="search">
              <ElOption v-for="k in ATTENTION_ORDER" :key="k" :label="ATTENTION_META[k].label" :value="k" />
            </ElSelect>
            <ElButton type="primary" @click="search">查询</ElButton>
            <ElButton :icon="Refresh" @click="refreshAll" />
          </div>
          <ElTable v-loading="loading" :data="rows" stripe @row-click="(r: Dlg) => (detailId = r.id)">
            <ElTableColumn label="单号" prop="no" width="160" />
            <ElTableColumn label="企业" min-width="140">
              <template #default="{ row }">{{ row.customer_name || `#${row.customer_company_id}` }}</template>
            </ElTableColumn>
            <ElTableColumn label="服务商" min-width="140">
              <template #default="{ row }">{{ row.partner_name || `#${row.partner_subject_id}` }}</template>
            </ElTableColumn>
            <ElTableColumn label="类型" min-width="120">
              <template #default="{ row }">{{ kindsText(row.types) }}</template>
            </ElTableColumn>
            <ElTableColumn label="状态" min-width="170">
              <template #default="{ row }"><DelegationStatusTag :status="row.status" :flags="row.flags" /></template>
            </ElTableColumn>
            <ElTableColumn label="关注" min-width="150">
              <template #default="{ row }">
                <div class="flex flex-wrap gap-4px">
                  <ElTag v-for="a in rowAlerts(row)" :key="a.label" :type="a.type" size="small" effect="plain">{{ a.label }}</ElTag>
                  <span v-if="!rowAlerts(row).length" class="text-#c0c4cc">—</span>
                </div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="发出" width="140">
              <template #default="{ row }">{{ fmtTime(row.sent_at || row.created_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="交付期限" width="140">
              <template #default="{ row }">{{ fmtTime(row.deliver_by) }}</template>
            </ElTableColumn>
          </ElTable>
          <ElPagination
            v-model:current-page="q.page"
            class="mt-12px justify-end"
            :page-size="q.page_size"
            :total="total"
            layout="total, prev, pager, next"
            @current-change="load"
          />
        </ElTabPane>
        <ElTabPane label="设计锁" name="locks">
          <div class="mb-8px text-13px text-#606266">委托修改已有系统期间，生产上该系统的结构被锁定。确有必要时可强制解锁（留痕，并给委托打冲突风险标记）。</div>
          <ElTable v-loading="locksLoading" :data="locks" stripe>
            <ElTableColumn label="企业" min-width="150">
              <template #default="{ row }">{{ row.company_name || `#${row.company_id}` }}</template>
            </ElTableColumn>
            <ElTableColumn label="系统" min-width="150">
              <template #default="{ row }">{{ row.system_name || `#${row.system_id}` }}</template>
            </ElTableColumn>
            <ElTableColumn label="委托单" width="170">
              <template #default="{ row }">
                <ElButton link type="primary" @click="detailId = row.delegation_id">{{ row.delegation_no || `#${row.delegation_id}` }}</ElButton>
              </template>
            </ElTableColumn>
            <ElTableColumn label="锁定时间" width="150">
              <template #default="{ row }">{{ fmtTime(row.locked_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="预计解除" width="150">
              <template #default="{ row }">{{ fmtTime(row.expected_end_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="操作" width="110" fixed="right">
              <template #default="{ row }">
                <ElButton link type="danger" :loading="busy === `unlock-${row.id}`" @click="unlock(row)">强制解锁</ElButton>
              </template>
            </ElTableColumn>
          </ElTable>
        </ElTabPane>
      </ElTabs>
    </ElCard>

    <ElDrawer :model-value="detailId !== null" size="min(1000px, 94vw)" :with-header="false" @update:model-value="(v: boolean) => { if (!v) detailId = null; }">
      <div v-loading="detailLoading" class="min-h-300px px-8px py-4px">
        <template v-if="detail">
          <div class="pm-dlg__head">
            <div>
              <div class="flex items-center gap-8px">
                <span class="text-18px font-semibold">委托单 {{ detail.no }}</span>
                <DelegationStatusTag :status="detail.status" :flags="detail.flags" />
              </div>
              <div class="mt-4px text-13px text-#606266">
                {{ detail.customer_name || `企业 #${detail.customer_company_id}` }} ← {{ detail.partner_name || `服务商 #${detail.partner_subject_id}` }} · {{ kindsText(detail.types) }}
              </div>
            </div>
            <div class="flex flex-wrap gap-6px">
              <ElButton
                v-if="can(detail, 'admin-pause', ['PREPARING', 'READY', 'IN_PROGRESS', 'SUBMITTED', 'REJECTED'])"
                type="warning"
                :loading="busy === 'pause'"
                @click="act('pause')"
              >
                风控暂停
              </ElButton>
              <ElButton v-if="can(detail, 'admin-resume', ['PAUSED'])" type="primary" plain :loading="busy === 'resume'" @click="resume">
                恢复{{ detail.paused_by ? `（${PAUSED_BY_LABEL[detail.paused_by] || detail.paused_by}）` : '' }}
              </ElButton>
              <ElButton v-if="can(detail, 'admin-terminate', TERMINABLE_FALLBACK)" type="danger" :loading="busy === 'terminate'" @click="act('terminate')">
                强制终止
              </ElButton>
              <ElButton :icon="Refresh" :loading="detailLoading" @click="loadDetail" />
            </div>
          </div>

          <!-- W4：卡在发布中 -->
          <div v-if="detail.status === 'PUBLISHING'" class="pm-dlg__publishing" :class="{ 'is-stuck': check?.allowed }">
            <div class="flex flex-wrap items-center justify-between gap-8px">
              <div>
                <div class="font-medium">
                  发布中 · 已 {{ minutesText(detail.publishing?.minutes ?? 0) }}
                  <span class="ml-6px text-12px text-#909399">（超过 {{ minutesText(detail.publishing?.stuck_after_minutes ?? 120) }} 视为卡住）</span>
                </div>
                <div class="mt-4px text-13px text-#606266">
                  开始于 {{ fmtTime(detail.publishing?.since) }} · 沙箱任务状态
                  <ElTag size="small" :type="check?.task_ended ? 'warning' : 'info'" effect="plain">{{ check?.task_state || '—' }}</ElTag>
                  <span v-if="detail.publishing?.task_id" class="ml-6px">任务 {{ detail.publishing.task_id }}</span>
                </div>
              </div>
              <div v-if="!pendingReview && can(detail, 'admin-force-terminate', ['PUBLISHING'])">
                <ElTooltip :disabled="Boolean(check?.allowed)" content="发布任务还在进行且未超时：请等发布结束或超时后再终止" placement="top">
                  <span>
                    <ElButton type="danger" plain :disabled="!check?.allowed" :loading="busy === 'force'" @click="startForceTerminate">终止卡住的发布</ElButton>
                  </span>
                </ElTooltip>
              </div>
            </div>
            <ElAlert v-if="pendingReview" class="mt-10px" type="warning" :closable="false" show-icon>
              <template #title>
                已由平台管理员 #{{ pendingReview.requested_by }} 于 {{ fmtTime(pendingReview.created_at) }} 发起终止，等另一位平台管理员复核
              </template>
              <div class="mt-4px">原因：{{ pendingReview.reason || '—' }}</div>
              <div class="mt-8px flex gap-6px">
                <ElButton size="small" type="danger" :loading="busy === 'approve'" @click="decide('approve')">复核通过并执行</ElButton>
                <ElButton size="small" :loading="busy === 'reject'" @click="decide('reject')">驳回</ElButton>
              </div>
            </ElAlert>
          </div>
          <ElAlert
            v-if="detail.terminate_deferred"
            class="mb-10px"
            type="warning"
            :closable="false"
            show-icon
            title="服务商身份或合作已结束，这张委托正在发布：发布一结束（成功或失败）系统会自动终止。发布若一直不结束，可在上方发起「终止卡住的发布」。"
          />
          <ElAlert
            v-if="detail.flags.includes('publish_abandoned')"
            class="mb-10px"
            type="error"
            :closable="false"
            show-icon
            title="这次发布已被放弃（平台双人复核终止）：生产上可能有发布了一半的内容，请与企业核对，必要时走沙箱的残留清理。"
          />
          <ElAlert v-if="detail.access_sync_error" class="mb-10px" type="error" :closable="false" show-icon :title="`授权同步失败：${detail.access_sync_error}`">
            系统每分钟自动重试；在此期间网关每 30 秒向委托服务复核一次状态，吊销最迟 30 秒生效。
          </ElAlert>
          <ElAlert
            v-if="detail.terminate_requested_at && !['TERMINATED', 'COMPLETED', 'CLOSED'].includes(detail.status)"
            class="mb-10px"
            type="info"
            :closable="false"
            show-icon
            :title="`服务商于 ${fmtTime(detail.terminate_requested_at)} 申请终止：${detail.terminate_request_reason || '—'}（需企业确认）`"
          />

          <ElTabs v-model="detailTab">
            <ElTabPane label="概览" name="overview">
              <ElDescriptions :column="2" border size="small">
                <ElDescriptionsItem label="企业">{{ detail.customer_name || `#${detail.customer_company_id}` }}</ElDescriptionsItem>
                <ElDescriptionsItem label="服务商">{{ detail.partner_name || `#${detail.partner_subject_id}` }}</ElDescriptionsItem>
                <ElDescriptionsItem label="发出">{{ fmtTime(detail.sent_at) }}</ElDescriptionsItem>
                <ElDescriptionsItem label="接受">{{ fmtTime(detail.accepted_at) }}</ElDescriptionsItem>
                <ElDescriptionsItem label="交付期限">{{ fmtTime(detail.deliver_by) }}</ElDescriptionsItem>
                <ElDescriptionsItem label="访问有效期">{{ fmtTime(detail.access_expires_at) }}</ElDescriptionsItem>
                <ElDescriptionsItem label="首次进入">{{ fmtTime(detail.first_entered_at) }}</ElDescriptionsItem>
                <ElDescriptionsItem label="轮次">{{ detail.round || '—' }}</ElDescriptionsItem>
                <ElDescriptionsItem label="AI 点数">
                  {{ detail.ai_payer === 'CUSTOMER' ? `企业承担${detail.ai_cap_points !== null ? `（上限 ${detail.ai_cap_points} 点）` : ''}` : '服务商承担' }}
                </ElDescriptionsItem>
                <ElDescriptionsItem label="沙箱">{{ detail.sandbox_company_id ? `#${detail.sandbox_company_id}（${detail.sandbox_state || '—'}）` : '—' }}</ElDescriptionsItem>
                <ElDescriptionsItem label="创建">{{ fmtTime(detail.created_at) }}</ElDescriptionsItem>
                <ElDescriptionsItem label="发布">{{ fmtTime(detail.published_at) }}</ElDescriptionsItem>
                <ElDescriptionsItem label="终止">
                  <template v-if="detail.terminated_at">
                    {{ fmtTime(detail.terminated_at) }} · {{ TERMINATED_BY_LABEL[detail.terminated_by || ''] || detail.terminated_by || '—' }}
                  </template>
                  <template v-else>—</template>
                </ElDescriptionsItem>
                <ElDescriptionsItem label="终止原因">{{ detail.terminated_reason || '—' }}</ElDescriptionsItem>
              </ElDescriptions>
              <div class="pm-dlg__title">委托范围</div>
              <DelegationScopeView :scope="detail.scope" />
            </ElTabPane>
            <ElTabPane label="人员与会话" name="people">
              <div class="pm-dlg__title mt-0!">服务商人员</div>
              <ElTable :data="partnerStaff" size="small" border>
                <ElTableColumn label="成员" min-width="140">
                  <template #default="{ row }">{{ row.name || `#${row.user_id}` }}</template>
                </ElTableColumn>
                <ElTableColumn label="委托内角色" width="120">
                  <template #default="{ row }">{{ STAFF_ROLE_LABEL[row.role] || row.role }}</template>
                </ElTableColumn>
                <ElTableColumn label="状态" width="90">
                  <template #default="{ row }">
                    <ElTag size="small" :type="row.status === 'active' ? 'success' : 'info'" effect="plain">{{ row.status === 'active' ? '在册' : '已移出' }}</ElTag>
                  </template>
                </ElTableColumn>
                <ElTableColumn label="首次进入" width="150">
                  <template #default="{ row }">{{ fmtTime(row.first_entered_at) }}</template>
                </ElTableColumn>
              </ElTable>
              <template v-if="customerStaff.length">
                <div class="pm-dlg__title">企业审核人</div>
                <div class="flex flex-wrap gap-6px">
                  <ElTag v-for="s in customerStaff" :key="s.user_id" effect="plain">{{ s.name || `#${s.user_id}` }}</ElTag>
                </div>
              </template>
              <div class="pm-dlg__title">委托会话（最近 500 条）</div>
              <ElTable :data="detail.sessions || []" size="small" border max-height="360">
                <ElTableColumn label="成员" min-width="120">
                  <template #default="{ row }">{{ row.user_name || `#${row.user_id}` }}</template>
                </ElTableColumn>
                <ElTableColumn label="进入" width="90">
                  <template #default="{ row }">{{ TARGET_LABEL[row.target_kind] || row.target_kind }}</template>
                </ElTableColumn>
                <ElTableColumn label="IP" width="130" prop="ip" />
                <ElTableColumn label="开始" width="150">
                  <template #default="{ row }">{{ fmtTime(row.issued_at) }}</template>
                </ElTableColumn>
                <ElTableColumn label="结束" min-width="170">
                  <template #default="{ row }">
                    <template v-if="row.revoked_at">{{ fmtTime(row.revoked_at) }} · {{ row.revoke_reason || '—' }}</template>
                    <ElTag v-else size="small" type="success" effect="plain">进行中</ElTag>
                  </template>
                </ElTableColumn>
                <template #empty><ElEmpty :image-size="60" description="还没有人进入过" /></template>
              </ElTable>
            </ElTabPane>
            <ElTabPane v-if="(detail.publishes || []).length" label="发布记录" name="publishes">
              <ElTable :data="detail.publishes || []" size="small" border>
                <ElTableColumn label="#" width="60" prop="id" />
                <ElTableColumn label="提交" width="80">
                  <template #default="{ row }">#{{ row.submission_id }}</template>
                </ElTableColumn>
                <ElTableColumn label="状态" width="100">
                  <template #default="{ row }">
                    <ElTag size="small" :type="(PUBLISH_STATUS[row.status] || { type: 'info' }).type" effect="plain">
                      {{ (PUBLISH_STATUS[row.status] || { label: row.status }).label }}
                    </ElTag>
                  </template>
                </ElTableColumn>
                <ElTableColumn label="发起" width="150">
                  <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
                </ElTableColumn>
                <ElTableColumn label="完成" width="150">
                  <template #default="{ row }">{{ fmtTime(row.published_at) }}</template>
                </ElTableColumn>
                <ElTableColumn label="可回滚至" width="150">
                  <template #default="{ row }">{{ fmtTime(row.rollback_until) }}</template>
                </ElTableColumn>
                <ElTableColumn label="任务" min-width="140">
                  <template #default="{ row }">{{ row.task_id || '—' }}{{ row.rollback_task_id ? ` / 回滚 ${row.rollback_task_id}` : '' }}</template>
                </ElTableColumn>
              </ElTable>
            </ElTabPane>
            <ElTabPane label="时间线" name="timeline">
              <DelegationTimeline v-if="detailTab === 'timeline'" :id="detail.id" side="admin" />
            </ElTabPane>
            <ElTabPane label="审计" name="audit">
              <DelegationAuditTable v-if="detailTab === 'audit'" :id="detail.id" side="admin" />
            </ElTabPane>
          </ElTabs>
        </template>
      </div>
    </ElDrawer>
  </div>
</template>

<style scoped>
.pm-dlg__summary {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  margin-bottom: 14px;
}
.pm-dlg__stat {
  min-width: 112px;
  padding: 10px 14px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: var(--el-fill-color-blank);
  transition:
    border-color 0.15s,
    box-shadow 0.15s;
}
.pm-dlg__stat.is-click {
  cursor: pointer;
}
.pm-dlg__stat.is-click:hover {
  border-color: var(--el-color-primary-light-5);
}
.pm-dlg__stat.is-active {
  border-color: var(--el-color-primary);
  box-shadow: 0 0 0 1px var(--el-color-primary-light-7);
}
.pm-dlg__stat-num {
  font-size: 20px;
  font-weight: 600;
  line-height: 1.2;
  color: var(--el-text-color-primary);
}
.pm-dlg__stat.is-hot.is-danger .pm-dlg__stat-num {
  color: var(--el-color-danger);
}
.pm-dlg__stat.is-hot.is-warning .pm-dlg__stat-num {
  color: var(--el-color-warning);
}
.pm-dlg__stat-label {
  margin-top: 2px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.pm-dlg__head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  padding-bottom: 12px;
  margin-bottom: 8px;
  border-bottom: 1px solid var(--el-border-color-lighter);
}
.pm-dlg__publishing {
  padding: 12px 14px;
  margin-bottom: 10px;
  border: 1px solid var(--el-color-primary-light-7);
  border-radius: 8px;
  background: var(--el-color-primary-light-9);
}
.pm-dlg__publishing.is-stuck {
  border-color: var(--el-color-danger-light-5);
  background: var(--el-color-danger-light-9);
}
.pm-dlg__title {
  margin: 16px 0 8px;
  font-size: 14px;
  font-weight: 600;
}
:deep(.el-table__row) {
  cursor: pointer;
}
</style>
