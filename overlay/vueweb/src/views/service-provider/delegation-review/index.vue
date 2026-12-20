<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElButton,
  ElDialog,
  ElEmpty,
  ElIcon,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElProgress,
  ElResult,
  ElSkeleton,
  ElTag,
  ElTooltip,
} from 'element-plus';
import { Check, Close, Position, Refresh, RefreshLeft, Upload, View } from '@element-plus/icons-vue';
import {
  approveSubmission,
  enterSandboxPreview,
  fetchLatestPublish,
  fetchReview,
  fetchSandboxStatus,
  refreshReview,
  rejectSubmission,
  rollbackPublish,
} from '@/service/api/partner-sandbox';
import { SANDBOX_STATE_META, findFirst, findNode, formatTime, handlePartnerError, isChanged, walk } from './modules/review-utils';
import DiffTree from './modules/diff-tree.vue';
import NodeDetail from './modules/node-detail.vue';
import LintPanel from './modules/lint-panel.vue';
import PublishDialog from './modules/publish-dialog.vue';
import LatestPublishCard from './modules/latest-publish-card.vue';

/**
 * 差异审核与发布（routeKey service-provider_delegation-review，菜单隐藏，?id=委托单&submission=提交）。
 *
 * 一页走完 P5 §3.5 的企业侧流程：看差异 / lint → 进沙箱试填 → 通过或驳回（意见可逐条挂在对象上）
 * → 发布（预检、冲突处理、灰度）→ 看进度和报告 → 验收期内回滚。
 *
 * 数据来源：
 *  - 差异 / lint / 预检 / 发布 / 回滚：partner-service 沙箱模块（G 包，/api/v1/partner/sandbox）
 *  - 通过 / 驳回 / 进沙箱试填：委托模块（F 包，/api/v1/partner/delegations/customer）
 * 差异由 installer 异步计算，status=PENDING 时每 2 秒轮询，最多约 2 分钟，超时提示稍后刷新。
 */
defineOptions({ name: 'ServiceProviderDelegationReview' });

const route = useRoute();
const router = useRouter();

function queryNumber(v: unknown) {
  const n = Number(Array.isArray(v) ? v[0] : v);
  return Number.isInteger(n) && n > 0 ? n : 0;
}

const delegationId = computed(() => queryNumber(route.query.id));
const submissionId = computed(() => queryNumber(route.query.submission));
const validParams = computed(() => delegationId.value > 0 && submissionId.value > 0);

const featureDisabled = ref(false);
const loading = ref(false);
const status = ref<Api.PartnerSandbox.SandboxStatus | null>(null);
const review = ref<Api.PartnerSandbox.Review | null>(null);
const latest = ref<Api.PartnerSandbox.PublishRecord | null>(null);
const reviewTimedOut = ref(false);

/** 逐对象审核意见，键 = DiffNode.key；通过 / 驳回时一并提交 */
const comments = reactive<Record<string, string>>({});
/** 删除字段的单独处理，键 = 字段逻辑键；发布时作为 field_overrides */
const fieldOverrides = reactive<Record<string, 'hide' | 'remove'>>({});
const selectedKey = ref<string | null>(null);
const treeRef = ref<InstanceType<typeof DiffTree>>();

// ---------------- 加载 ----------------

const REVIEW_POLL_MS = 2000;
const REVIEW_POLL_MAX = 60; // 约 2 分钟
let reviewTimer: number | null = null;
let reviewPolls = 0;
/** 每次重新加载自增；轮询回来发现代数变了就丢弃结果，避免切换 query 后旧请求覆盖新数据 */
let generation = 0;

function stopReviewPoll() {
  if (reviewTimer !== null) window.clearTimeout(reviewTimer);
  reviewTimer = null;
}

function onError(e: unknown, fallback?: string) {
  if (handlePartnerError(e, fallback) === 'feature_disabled') featureDisabled.value = true;
}

function applyReview(r: Api.PartnerSandbox.Review, gen: number) {
  if (gen !== generation) return;
  review.value = r;
  if (r.status === 'PENDING') {
    if (reviewPolls >= REVIEW_POLL_MAX) {
      reviewTimedOut.value = true;
      return;
    }
    reviewPolls += 1;
    stopReviewPoll();
    reviewTimer = window.setTimeout(() => pollReview(gen), REVIEW_POLL_MS);
    return;
  }
  // 当前选中的对象在新差异里不存在了（刷新后），回落到第一个有变化的对象
  if (!selectedKey.value || !findNode(r.tree, selectedKey.value)) selectedKey.value = firstChangedKey(r.tree);
}

async function pollReview(gen: number) {
  reviewTimer = null;
  if (gen !== generation) return;
  try {
    applyReview(await fetchReview(delegationId.value, submissionId.value), gen);
  } catch (e) {
    if (gen === generation) onError(e, '差异加载失败');
  }
}

function firstChangedKey(tree: Api.PartnerSandbox.DiffNode[] | undefined): string | null {
  // 优先选叶子层面的变化（字段 / 审批…），容器节点只是路径
  const leaf = findFirst(tree, (n) => n.op !== 'unchanged' && !n.children?.length);
  return (leaf ?? findFirst(tree, isChanged))?.key ?? null;
}

async function loadStatus() {
  try {
    status.value = await fetchSandboxStatus(delegationId.value);
  } catch (e) {
    onError(e, '沙箱状态加载失败');
  }
}

async function loadLatest() {
  try {
    latest.value = (await fetchLatestPublish(delegationId.value)) ?? null;
  } catch (e) {
    onError(e, '发布记录加载失败');
  }
}

async function loadAll() {
  generation += 1;
  const gen = generation;
  stopReviewPoll();
  reviewPolls = 0;
  reviewTimedOut.value = false;
  featureDisabled.value = false;
  if (!validParams.value) return;
  loading.value = true;
  try {
    const reviewTask = fetchReview(delegationId.value, submissionId.value)
      .then((r) => applyReview(r, gen))
      .catch((e) => {
        if (gen === generation) onError(e, '差异加载失败');
      });
    await Promise.all([reviewTask, loadStatus(), loadLatest()]);
  } finally {
    if (gen === generation) loading.value = false;
  }
}

function resetLocal() {
  review.value = null;
  status.value = null;
  latest.value = null;
  selectedKey.value = null;
  rollbackTaskId.value = null;
  Object.keys(comments).forEach((k) => delete comments[k]);
  Object.keys(fieldOverrides).forEach((k) => delete fieldOverrides[k]);
}

// 同一页面换了 ?id / ?submission（从列表点进另一单）时组件复用，需要整页重置
watch(
  () => [delegationId.value, submissionId.value] as const,
  () => {
    resetLocal();
    loadAll();
  },
  { immediate: true },
);

onBeforeUnmount(() => {
  generation += 1;
  stopReviewPoll();
});

// ---------------- 派生 ----------------

const summary = computed(() => review.value?.summary);
const lint = computed(() => review.value?.lint ?? []);
const lintErrors = computed(() => summary.value?.lint_errors ?? lint.value.filter((l) => l.level === 'error').length);
const lintWarnings = computed(() => summary.value?.lint_warnings ?? lint.value.filter((l) => l.level === 'warning').length);
const reviewReady = computed(() => review.value?.status === 'READY');
const selectedNode = computed(() => (selectedKey.value ? findNode(review.value?.tree, selectedKey.value) : null));
const stateMeta = computed(() => (status.value ? SANDBOX_STATE_META[status.value.state] : null));

const removedFieldCount = computed(() => {
  let n = 0;
  walk(review.value?.tree, (node) => {
    if (node.type === 'field' && node.op === 'removed') n += 1;
  });
  return n;
});

const commentCount = computed(() => Object.values(comments).filter((v) => v.trim()).length);

/** 已进入发布 / 已发布 / 已回滚 / 已销毁的委托不能再改审核结论（后端也会 409，这里提前置灰） */
const decisionLocked = computed(() =>
  ['PUBLISHING', 'PUBLISHED', 'ROLLED_BACK', 'DESTROYED'].includes(status.value?.state ?? ''),
);

const publishBusy = computed(
  () =>
    status.value?.state === 'PUBLISHING' ||
    latest.value?.status === 'PUBLISHING' ||
    latest.value?.status === 'ROLLING_BACK',
);

/** 同一次提交已经发布成功过就不再显示可发布 */
const alreadyPublished = computed(
  () => latest.value?.submission_id === submissionId.value && latest.value?.status === 'PUBLISHED',
);

function nonEmptyComments() {
  const out: Record<string, string> = {};
  Object.entries(comments).forEach(([k, v]) => {
    if (v.trim()) out[k] = v.trim();
  });
  return out;
}

// ---------------- 交互 ----------------

function onSelect(node: Api.PartnerSandbox.DiffNode) {
  selectedKey.value = node.key;
}

async function onLocate(key: string) {
  const ok = await treeRef.value?.focus(key);
  if (!ok) ElMessage.info('差异树里没有找到这个对象（可能未纳入本次提交）');
}

const refreshing = ref(false);
async function onRefreshDiff() {
  refreshing.value = true;
  generation += 1;
  const gen = generation;
  stopReviewPoll();
  reviewPolls = 0;
  reviewTimedOut.value = false;
  try {
    applyReview(await refreshReview(delegationId.value, submissionId.value), gen);
    ElMessage.success(review.value?.status === 'PENDING' ? '已重新计算，请稍候' : '差异已刷新');
  } catch (e) {
    onError(e, '刷新差异失败');
  } finally {
    refreshing.value = false;
  }
}

/**
 * 进沙箱试填：先同步开一个空白窗口再填地址。
 * 为什么：等接口回来再 window.open 会被浏览器当成非用户触发的弹窗拦掉。
 */
const entering = ref(false);
async function onEnterSandbox() {
  const win = window.open('', '_blank');
  entering.value = true;
  try {
    const { code } = await enterSandboxPreview(delegationId.value);
    if (!code) throw new Error('没有拿到进入码');
    const href = router.resolve({ path: '/delegate-enter', query: { code } }).href;
    if (win) win.location.href = href;
    else window.open(href, '_blank');
  } catch (e) {
    win?.close();
    onError(e, '进入沙箱失败');
  } finally {
    entering.value = false;
  }
}

const approving = ref(false);
async function onApprove() {
  let comment = '';
  try {
    const res = await ElMessageBox.prompt(
      commentCount.value
        ? `将同时提交 ${commentCount.value} 条逐对象意见。通过后即可发布到生产。`
        : '通过后即可发布到生产。可以填写总体意见（选填）。',
      '通过审核',
      {
        confirmButtonText: '通过',
        cancelButtonText: '取消',
        inputType: 'textarea',
        inputPlaceholder: '总体意见（选填）',
      },
    );
    // prompt 的类型是 MessageBoxData（输入结果或 Action 字符串的联合），这里只关心输入值
    comment = String((res as unknown as { value?: string }).value ?? '');
  } catch {
    return; // 取消
  }
  approving.value = true;
  try {
    await approveSubmission(delegationId.value, submissionId.value, {
      comment: comment.trim() || undefined,
      comments: nonEmptyComments(),
    });
    ElMessage.success('已通过，可以发布了');
    loadStatus();
  } catch (e) {
    onError(e, '操作失败');
  } finally {
    approving.value = false;
  }
}

const rejectVisible = ref(false);
const rejectComment = ref('');
const rejecting = ref(false);
function openReject() {
  rejectComment.value = '';
  rejectVisible.value = true;
}
async function confirmReject() {
  const comment = rejectComment.value.trim();
  if (!comment) {
    ElMessage.warning('请填写驳回理由');
    return;
  }
  rejecting.value = true;
  try {
    await rejectSubmission(delegationId.value, submissionId.value, { comment, comments: nonEmptyComments() });
    rejectVisible.value = false;
    ElMessage.success('已驳回，服务商会在对应对象上看到你的意见');
    loadStatus();
  } catch (e) {
    onError(e, '驳回失败');
  } finally {
    rejecting.value = false;
  }
}

const publishVisible = ref(false);
function onPublishStarted() {
  loadStatus();
  loadLatest();
}
function onPublishFinished() {
  loadStatus();
  loadLatest();
}

const rollbackTaskId = ref<number | null>(null);
const rollingBack = ref(false);
async function onRollback() {
  try {
    await ElMessageBox.confirm(
      '回滚会把本次发布改动的系统、栏目、表单、审批、打印模板等恢复到发布前的样子。只回配置，不回数据：验收期内录入的数据全部保留，被隐藏的字段数据仍在。新建的系统 / 栏目没有数据会删除，有数据则改为隐藏。',
      '回滚本次发布',
      { type: 'warning', confirmButtonText: '确认回滚', cancelButtonText: '取消', confirmButtonClass: 'el-button--danger' },
    );
  } catch {
    return;
  }
  rollingBack.value = true;
  try {
    const { task_id: taskId } = await rollbackPublish(delegationId.value);
    rollbackTaskId.value = taskId;
    ElMessage.success('已开始回滚');
    loadLatest();
    loadStatus();
  } catch (e) {
    onError(e, '回滚失败');
  } finally {
    rollingBack.value = false;
  }
}

function onLatestTaskFinished() {
  rollbackTaskId.value = null;
  loadLatest();
  loadStatus();
}

function goBack() {
  if (window.history.length > 1) router.back();
  else router.push('/').catch(() => undefined);
}
</script>

<template>
  <div class="dr-page">
    <!-- 参数缺失 / 功能未开放：整页空状态 -->
    <section v-if="!validParams" class="dr-card dr-blank">
      <ElEmpty description="缺少委托单或提交编号，请从「委托与验收」进入">
        <ElButton type="primary" @click="goBack">返回</ElButton>
      </ElEmpty>
    </section>

    <section v-else-if="featureDisabled" class="dr-card dr-blank">
      <ElEmpty description="沙箱功能未开放">
        <p class="dr-blank__hint">平台暂未开放委托沙箱，请联系平台管理员或稍后再试。</p>
        <ElButton @click="goBack">返回</ElButton>
      </ElEmpty>
    </section>

    <template v-else>
      <!-- ① 头部 -->
      <header class="dr-card dr-head">
        <div class="dr-head__main">
          <div class="dr-head__title">
            <h1>差异审核与发布</h1>
            <span class="dr-head__id">委托 #{{ delegationId }} · 提交 #{{ submissionId }}</span>
            <ElTag v-if="stateMeta" :type="stateMeta.tag" round effect="light">{{ stateMeta.label }}</ElTag>
            <ElTooltip v-if="status?.error" :content="status.error" placement="top">
              <ElTag type="danger" round effect="plain">异常</ElTag>
            </ElTooltip>
          </div>
          <div class="dr-head__stats">
            <span class="dr-stat is-added"><b>{{ summary?.added ?? 0 }}</b>新增</span>
            <span class="dr-stat is-modified"><b>{{ summary?.modified ?? 0 }}</b>修改</span>
            <span class="dr-stat is-removed"><b>{{ summary?.removed ?? 0 }}</b>删除</span>
            <span class="dr-stat__sep" />
            <span class="dr-stat is-error"><b>{{ lintErrors }}</b>错误</span>
            <span class="dr-stat is-warning"><b>{{ lintWarnings }}</b>警告</span>
            <span v-if="review?.generated_at" class="dr-head__time">生成于 {{ formatTime(review.generated_at) }}</span>
          </div>
        </div>
        <div class="dr-head__actions">
          <ElButton :icon="View" :loading="entering" @click="onEnterSandbox">进沙箱试填</ElButton>
          <ElButton :icon="Refresh" :loading="refreshing" @click="onRefreshDiff">刷新差异</ElButton>
          <ElButton type="danger" plain :icon="Close" :disabled="decisionLocked || !reviewReady" @click="openReject">
            驳回
          </ElButton>
          <ElButton
            type="success"
            plain
            :icon="Check"
            :loading="approving"
            :disabled="decisionLocked || !reviewReady"
            @click="onApprove"
          >
            通过
          </ElButton>
          <ElTooltip :disabled="lintErrors === 0" content="存在错误级问题，预检会拦截发布" placement="top">
            <ElButton
              type="primary"
              :icon="Upload"
              :disabled="!reviewReady || publishBusy || alreadyPublished"
              @click="publishVisible = true"
            >
              发布
            </ElButton>
          </ElTooltip>
          <ElButton v-if="latest?.can_rollback" type="danger" :icon="RefreshLeft" :loading="rollingBack" @click="onRollback">
            回滚本次发布
          </ElButton>
        </div>
      </header>

      <!-- ② 差异计算中 / 失败 -->
      <section v-if="loading && !review" class="dr-card dr-pad">
        <ElSkeleton :rows="8" animated />
      </section>

      <section v-else-if="review?.status === 'PENDING'" class="dr-card dr-pending">
        <ElIcon class="dr-pending__icon"><Position /></ElIcon>
        <h2>{{ reviewTimedOut ? '差异计算时间较长' : '正在计算差异…' }}</h2>
        <p>
          {{ reviewTimedOut ? '安装器仍在处理，请稍后点「刷新差异」查看。' : '安装器正在比对沙箱与生产的配置，通常不超过一分钟。' }}
        </p>
        <ElProgress v-if="!reviewTimedOut" :percentage="100" :indeterminate="true" :show-text="false" class="dr-pending__bar" />
        <ElButton v-else type="primary" @click="loadAll">重新获取</ElButton>
      </section>

      <section v-else-if="review?.status === 'FAILED'" class="dr-card">
        <ElResult icon="error" title="差异计算失败" :sub-title="review.error || '请稍后重试'">
          <template #extra>
            <ElButton type="primary" :loading="refreshing" @click="onRefreshDiff">重新计算</ElButton>
          </template>
        </ElResult>
      </section>

      <section v-else-if="!review" class="dr-card dr-blank">
        <ElEmpty description="暂时没有差异数据">
          <ElButton type="primary" @click="loadAll">重新加载</ElButton>
        </ElEmpty>
      </section>

      <!-- ③ 主体：左树右明细 -->
      <div v-else v-loading="loading" class="dr-body">
        <aside class="dr-card dr-body__tree">
          <DiffTree ref="treeRef" :review="review" :selected-key="selectedKey" @select="onSelect" />
        </aside>
        <div class="dr-body__right">
          <section class="dr-card">
            <NodeDetail
              :node="selectedNode"
              :comment="selectedKey ? (comments[selectedKey] ?? '') : ''"
              :field-override="selectedKey ? fieldOverrides[selectedKey] : undefined"
              :readonly="decisionLocked"
              @update:comment="(v) => selectedKey && (comments[selectedKey] = v)"
              @update:field-override="(v) => selectedKey && (fieldOverrides[selectedKey] = v)"
            />
          </section>
          <section class="dr-card dr-pad-sm">
            <div class="dr-sec-head">
              <h3>规则检查</h3>
              <p>点击带定位的条目可在左侧差异树里找到对象</p>
            </div>
            <LintPanel :lint="lint" @locate="onLocate" />
          </section>
        </div>
      </div>

      <!-- ④ 最近一次发布 -->
      <LatestPublishCard
        v-if="latest"
        class="dr-latest-wrap"
        :record="latest"
        :rollback-task-id="rollbackTaskId"
        @task-finished="onLatestTaskFinished"
      />
    </template>

    <!-- 驳回 -->
    <ElDialog v-model="rejectVisible" title="驳回本次提交" width="520px" align-center :close-on-click-modal="false">
      <p class="dr-dialog-hint">
        驳回后沙箱会重新对服务商开放修改。
        <template v-if="commentCount">将同时提交 {{ commentCount }} 条逐对象意见。</template>
      </p>
      <ElInput
        v-model="rejectComment"
        type="textarea"
        :rows="5"
        maxlength="1000"
        show-word-limit
        placeholder="必填：说明需要服务商修改什么"
      />
      <template #footer>
        <ElButton @click="rejectVisible = false">取消</ElButton>
        <ElButton type="danger" :loading="rejecting" :disabled="!rejectComment.trim()" @click="confirmReject">
          确认驳回
        </ElButton>
      </template>
    </ElDialog>

    <!-- 发布 -->
    <PublishDialog
      v-if="validParams"
      v-model="publishVisible"
      :delegation-id="delegationId"
      :submission-id="submissionId"
      :field-overrides="fieldOverrides"
      :removed-field-count="removedFieldCount"
      @started="onPublishStarted"
      @finished="onPublishFinished"
      @feature-disabled="featureDisabled = true"
    />
  </div>
</template>

<style scoped lang="scss">
@use './modules/review.scss' as *;

.dr-page {
  /* 布局外层是 flex-column，auto 外边距会让元素缩成内容宽度，必须显式占满 */
  width: 100%;
  max-width: 1440px;
  margin: 0 auto;
  padding: 20px 24px 48px;
  color: var(--el-text-color-primary);
  font-variant-numeric: tabular-nums;
}

.dr-card {
  @include dr-card;
}

.dr-pad {
  padding: 24px;
}

.dr-pad-sm {
  padding: 16px 18px;
}

.dr-sec-head {
  @include dr-section-head;
}

.dr-blank {
  padding: 48px 24px;

  &__hint {
    margin: 0 0 12px;
    font-size: 13px;
    color: var(--el-text-color-secondary);
  }
}

// ---------- 头部 ----------
.dr-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  padding: 18px 20px;

  &__main {
    min-width: 0;
  }

  &__title {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;

    h1 {
      margin: 0;
      font-size: 20px;
      font-weight: 700;
      letter-spacing: 0.2px;
    }
  }

  &__id {
    font-size: 13px;
    color: var(--el-text-color-secondary);
  }

  &__stats {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 16px;
    margin-top: 10px;
  }

  &__time {
    font-size: 12px;
    color: var(--el-text-color-placeholder);
  }

  &__actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;

    .el-button + .el-button {
      margin-left: 0;
    }
  }
}

.dr-stat {
  display: inline-flex;
  align-items: baseline;
  gap: 4px;
  font-size: 12px;
  color: var(--el-text-color-secondary);

  b {
    font-size: 18px;
    font-weight: 700;
  }

  &.is-added b {
    color: var(--el-color-success);
  }

  &.is-modified b {
    color: var(--el-color-warning);
  }

  &.is-removed b {
    color: var(--el-color-danger);
  }

  &.is-error b {
    color: var(--el-color-danger);
  }

  &.is-warning b {
    color: var(--el-color-warning);
  }

  &__sep {
    width: 1px;
    height: 16px;
    background: var(--el-border-color);
  }
}

// ---------- 计算中 ----------
.dr-pending {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
  margin-top: 16px;
  padding: 48px 24px;
  text-align: center;

  &__icon {
    display: grid;
    place-items: center;
    width: 52px;
    height: 52px;
    border-radius: 16px;
    background: var(--el-color-primary-light-9);
    color: var(--el-color-primary);
    font-size: 26px;
  }

  h2 {
    margin: 6px 0 0;
    font-size: 16px;
  }

  p {
    margin: 0;
    font-size: 13px;
    color: var(--el-text-color-secondary);
  }

  &__bar {
    width: min(360px, 80%);
    margin-top: 8px;
  }
}

// ---------- 主体：两栏，窄屏（< 1100px）上下堆叠 ----------
.dr-body {
  display: grid;
  grid-template-columns: minmax(340px, 420px) minmax(0, 1fr);
  gap: 16px;
  align-items: start;
  margin-top: 16px;

  &__tree {
    position: sticky;
    top: 12px;
    overflow: hidden;
  }

  &__right {
    display: flex;
    flex-direction: column;
    gap: 16px;
    min-width: 0;
  }
}

.dr-head + .dr-card,
.dr-head + .dr-body {
  margin-top: 16px;
}

.dr-latest-wrap {
  margin-top: 16px;
}

.dr-dialog-hint {
  margin: 0 0 10px;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

@media (max-width: 1100px) {
  .dr-body {
    grid-template-columns: minmax(0, 1fr);

    &__tree {
      position: static;
    }
  }

  .dr-head__actions {
    width: 100%;
  }
}

@media (max-width: 768px) {
  .dr-page {
    padding: 12px 10px 32px;
  }
}
</style>
