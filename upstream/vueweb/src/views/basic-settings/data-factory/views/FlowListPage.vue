<script lang="ts">
/** 列表卸载后仍保留分页（进编辑再返回）；按 app 隔离。刷新页面会丢掉。 */
</script>

<script setup lang="ts">
import { h, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import type { RouteLocationRaw } from 'vue-router';
import { ElMessage, ElSkeleton, ElSkeletonItem } from 'element-plus';
import axios from 'axios';
import { Delete } from '@element-plus/icons-vue';
import { confirmDelete } from '@/hooks/common/confirm-delete';
import {
  DATA_FACTORY_QUOTA_EXCEEDED_FALLBACK,
  DF_API_PREFIX,
  copyFlow,
  deleteFlow,
  extractDataFactoryErrorMessage,
  fetchFlowQuota,
  pollFlowRunUntilTerminal,
  runFlowNow,
} from '../api/flow';
import FlowScheduleLogDrawer from '../components/data-factory/FlowScheduleLogDrawer.vue';
import FlowOutputDataDialog from '../components/data-factory/FlowOutputDataDialog.vue';
import { http } from '../api/http';
import type { FlowSummary } from '../types/flow';
import { DATA_FACTORY_DESIGNER_ROUTE } from '../constants/navigation';
const FLOW_LIST_PAGE_SIZES = [10, 15, 20] as const;
type FlowListPager = { page: number; pageSize: number };
const flowListPagerByAppId = new Map<number, FlowListPager>();

function clampFlowListPager(page: number, pageSize: number): FlowListPager {
  const size = (FLOW_LIST_PAGE_SIZES as readonly number[]).includes(pageSize) ? pageSize : 10;
  const p = Number.isInteger(page) && page >= 1 ? page : 1;
  return { page: p, pageSize: size };
}

function readFlowListPager(appId: number): FlowListPager {
  const hit = flowListPagerByAppId.get(appId);
  if (!hit) return { page: 1, pageSize: 10 };
  return clampFlowListPager(hit.page, hit.pageSize);
}

function writeFlowListPager(appId: number, page: number, pageSize: number): void {
  flowListPagerByAppId.set(appId, clampFlowListPager(page, pageSize));
}

const DESIGNER_PATH = '/basic-settings/data-factory/designer';

const LIST_REQUEST_TIMEOUT_MS = 8000;

const router = useRouter();
const route = useRoute();
const loading = ref(true);
const loaded = ref(false);
const loadError = ref('');
const timedOut = ref(false);
const copyError = ref('');
const copySubmitting = ref(false);
const copyDialogOpen = ref(false);
const copyTarget = ref<FlowSummary | null>(null);
/** 复制弹窗内可编辑的新数据流标题（默认「原名_副本」） */
const copyFlowNameDraft = ref('');

function defaultCopyFlowTitle(sourceName: string): string {
  const suffix = '_副本';
  const base = (sourceName.trim() || '未命名数据准备').slice(0, Math.max(0, 128 - suffix.length));
  return (base + suffix).slice(0, 128);
}

/** 正在执行「更新数据」的数据流 ID（POST 提交后轮询直至终态，防重复点击） */
const refreshingFlowIds = ref<number[]>([]);

/** 「更新规则和日志」抽屉 */
const scheduleDrawerOpen = ref(false);
const scheduleDrawerFlow = ref<FlowSummary | null>(null);
const scheduleDrawerRef = ref<InstanceType<typeof FlowScheduleLogDrawer> | null>(null);

watch(scheduleDrawerOpen, (v) => {
  if (!v) scheduleDrawerFlow.value = null;
});

/** 正在删除的数据流 ID 列表（用于删除按钮 loading，避免 Set 响应式问题） */
const deletingFlowIds = ref<number[]>([]);

const flows = ref<FlowSummary[]>([]);
const page = ref(1);
const pageSize = ref(10);
const total = ref(0);
/** 用于忽略 ElPagination 挂载时误触发的 size-change，避免把恢复的页码打回 1 */
let lastAppliedPageSize = 10;

interface FlowListApiItem {
  id: number;
  flow_name: string;
  output_table_name?: string | null;
  output_dataset_name?: string | null;
  display_update_time?: string | null;
  updated_at?: string | null;
  publish_status?: number | null;
  publish_version?: number | null;
  published_at?: string | null;
}

function buildDesignerLocation(flowId?: string | number): RouteLocationRaw {
  return {
    name: DATA_FACTORY_DESIGNER_ROUTE,
    query: {
      app_id: String(resolveAppId()),
      ...(flowId !== undefined && flowId !== null && String(flowId) !== ''
        ? { flowId: String(flowId) }
        : {}),
    },
  };
}

function buildDesignerHref(flowId?: string | number): string {
  try {
    const resolved = router.resolve(buildDesignerLocation(flowId));
    if (resolved.href) return resolved.href;
  } catch {
    // router 尚未注册设计器路由时回退到直链 path
  }

  const base = (import.meta.env.VITE_BASE_URL ?? '/').replace(/\/$/, '');
  const qs = new URLSearchParams({ app_id: String(resolveAppId()) });
  if (flowId !== undefined && flowId !== null && String(flowId) !== '') {
    qs.set('flowId', String(flowId));
  }
  return `${base}${DESIGNER_PATH}?${qs.toString()}`;
}

function goDesigner(flowId?: string | number): void {
  router.push(buildDesignerLocation(flowId));
}

function publishBadgeTitle(flow: FlowSummary): string {
  if (flow.publishStatus !== 1) {
    return '尚未发布，保存不会写入输出表';
  }
  const version = flow.publishVersion > 0 ? `v${flow.publishVersion}` : '';
  const at = flow.publishedAt ? `最近发布：${flow.publishedAt}` : '';
  return [version, at].filter(Boolean).join(' · ') || '已发布';
}

/** 新建数据流：新浏览器标签页打开设计器，避免占用当前框架页签 */
function openDesignerInNewTab(flowId?: string | number): void {
  window.open(buildDesignerHref(flowId), '_blank', 'noopener,noreferrer');
}

const createSubmitting = ref(false);

/** 列表「新建」预检：超限则本页 toast，不打开设计器 */
async function onCreateFlowClick(): Promise<void> {
  if (createSubmitting.value) return;
  createSubmitting.value = true;
  try {
    const quota = await fetchFlowQuota();
    if (!quota.can_create) {
      ElMessage.error(quota.message || DATA_FACTORY_QUOTA_EXCEEDED_FALLBACK);
      return;
    }
    openDesignerInNewTab();
  } catch (e: unknown) {
    ElMessage.error(extractDataFactoryErrorMessage(e, '无法校验套餐额度，请稍后重试'));
  } finally {
    createSubmitting.value = false;
  }
}

function resolveAppId(): number {
  const q = route.query.app_id ?? route.query.appId;
  if (q !== undefined && q !== null && String(q) !== '') {
    const n = Number.parseInt(String(q), 10);
    if (Number.isInteger(n) && n > 0) return n;
  }
  const raw = import.meta.env.VITE_DF_APP_ID;
  const parsed = Number(raw);
  if (Number.isInteger(parsed) && parsed > 0) return parsed;
  return 1;
}

{
  const restored = readFlowListPager(resolveAppId());
  page.value = restored.page;
  pageSize.value = restored.pageSize;
  lastAppliedPageSize = restored.pageSize;
}

function listErrorDetail(e: unknown): string {
  if (axios.isAxiosError(e)) {
    const msg =
      e.response?.data && typeof e.response.data === 'object'
        ? String((e.response.data as { message?: string }).message || '')
        : '';
    if (msg) return msg;
    if (e.message) return e.message;
  }
  if (e instanceof Error && e.message) return e.message;
  return String(e);
}

function mapFlowListItem(row: FlowListApiItem): FlowSummary {
  return {
    id: row.id,
    name: row.flow_name,
    outputTable: (row.output_dataset_name && String(row.output_dataset_name).trim()) || '-',
    outputPhysicalTable: (row.output_table_name && String(row.output_table_name).trim()) || '',
    updatedAt: row.display_update_time || row.updated_at || '-',
    publishStatus: row.publish_status === 1 ? 1 : 0,
    publishVersion: typeof row.publish_version === 'number' ? row.publish_version : 0,
    publishedAt: row.published_at || null,
  };
}

async function requestFlowList(): Promise<void> {
  const appId = resolveAppId();
  const requestedPage = page.value;
  const { data } = await http.get(`${DF_API_PREFIX}/flows`, {
    timeout: LIST_REQUEST_TIMEOUT_MS,
    params: {
      app_id: appId,
      status: 1,
      page: requestedPage,
      per_page: pageSize.value,
    },
  });
  const rows = Array.isArray(data?.data) ? (data.data as FlowListApiItem[]) : [];
  const pg = (data?.pagination ?? {}) as {
    total?: number;
    last_page?: number;
  };
  total.value = typeof pg.total === 'number' ? pg.total : rows.length;
  const lastPage =
    typeof pg.last_page === 'number' && pg.last_page > 0
      ? pg.last_page
      : Math.max(1, Math.ceil(total.value / pageSize.value) || 1);
  if (rows.length === 0 && requestedPage > lastPage) {
    page.value = lastPage;
    writeFlowListPager(appId, page.value, pageSize.value);
    await requestFlowList();
    return;
  }
  flows.value = rows.map(mapFlowListItem);
  writeFlowListPager(appId, page.value, pageSize.value);
}

async function loadFlowList(): Promise<void> {
  loading.value = true;
  loadError.value = '';
  timedOut.value = false;
  try {
    await requestFlowList();
    loaded.value = true;
  } catch (e: unknown) {
    loaded.value = false;
    flows.value = [];
    total.value = 0;
    if (axios.isAxiosError(e) && e.code === 'ECONNABORTED') {
      timedOut.value = true;
    } else {
      loadError.value = listErrorDetail(e);
    }
  } finally {
    loading.value = false;
  }
}

function onListPageChange(): void {
  writeFlowListPager(resolveAppId(), page.value, pageSize.value);
  void loadFlowList();
}

function onListPageSizeChange(): void {
  if (pageSize.value === lastAppliedPageSize) {
    return;
  }
  lastAppliedPageSize = pageSize.value;
  if (page.value !== 1) {
    page.value = 1;
    writeFlowListPager(resolveAppId(), page.value, pageSize.value);
    return;
  }
  writeFlowListPager(resolveAppId(), page.value, pageSize.value);
  void loadFlowList();
}

/** 编辑：进入编排页 */
function onEditFlow(flow: FlowSummary): void {
  goDesigner(flow.id);
}

function hasOutputPhysicalTable(flow: FlowSummary): boolean {
  return flow.outputPhysicalTable.trim() !== '';
}

const outputDialogOpen = ref(false);
const outputDialogFlowId = ref<number | null>(null);
const outputDialogTitle = ref('');

function onOpenOutputData(flow: FlowSummary): void {
  const id = resolveFlowNumericId(flow);
  if (id === null) {
    ElMessage.error('数据流 ID 无效');
    return;
  }
  if (!hasOutputPhysicalTable(flow)) {
    ElMessage.error('暂无输出数据，请先保存并更新数据');
    return;
  }
  outputDialogFlowId.value = id;
  outputDialogTitle.value = flow.outputTable !== '-' ? flow.outputTable : flow.name;
  outputDialogOpen.value = true;
}

/** 打开「更新规则和日志」抽屉（调度规则 + 运行日志） */
function openScheduleDrawer(flow: FlowSummary): void {
  scheduleDrawerFlow.value = flow;
  scheduleDrawerOpen.value = true;
}

function isFlowRefreshing(flow: FlowSummary): boolean {
  const id = resolveFlowNumericId(flow);
  return id !== null && refreshingFlowIds.value.includes(id);
}

/** 手动「更新数据」：异步投递物化任务，前端轮询运行记录直至成功/失败 */
async function onUpdateFlowData(flow: FlowSummary): Promise<void> {
  const id = resolveFlowNumericId(flow);
  if (id === null) {
    ElMessage.error('数据流 ID 无效');
    return;
  }
  const appId = resolveAppId();
  refreshingFlowIds.value = [...refreshingFlowIds.value, id];
  try {
    const res = await runFlowNow(id, appId);
    const runId = Number(res.data?.data?.id);
    if (!Number.isInteger(runId) || runId < 1) {
      ElMessage.error('未返回运行任务编号');
      return;
    }
    const pollResult = await pollFlowRunUntilTerminal(id, runId, appId);
    await loadFlowList();
    if (pollResult.ok) {
      ElMessage.success('数据更新成功');
    } else {
      ElMessage.error(pollResult.message || '数据更新失败');
    }
    if (
      scheduleDrawerOpen.value &&
      scheduleDrawerFlow.value &&
      resolveFlowNumericId(scheduleDrawerFlow.value) === id
    ) {
      scheduleDrawerRef.value?.refreshRunLogs();
    }
  } catch (e: unknown) {
    const status =
      e && typeof e === 'object' && 'response' in e
        ? (e as { response?: { status?: number } }).response?.status
        : undefined;
    if (status === 409) {
      ElMessage.warning(extractApiErrorMessage(e) || '当前数据流已有执行中的任务');
    } else {
      ElMessage.error(extractApiErrorMessage(e) || '更新数据失败');
    }
  } finally {
    refreshingFlowIds.value = refreshingFlowIds.value.filter((x) => x !== id);
  }
}

function openCopyDialog(flow: FlowSummary): void {
  void (async () => {
    try {
      const quota = await fetchFlowQuota();
      if (!quota.can_create) {
        ElMessage.error(quota.message || DATA_FACTORY_QUOTA_EXCEEDED_FALLBACK);
        return;
      }
    } catch (e: unknown) {
      ElMessage.error(extractDataFactoryErrorMessage(e, '无法校验套餐额度，请稍后重试'));
      return;
    }
    copyTarget.value = flow;
    copyError.value = '';
    copyFlowNameDraft.value = defaultCopyFlowTitle(flow.name);
    copyDialogOpen.value = true;
  })();
}

function closeCopyDialog(): void {
  copyDialogOpen.value = false;
  copyTarget.value = null;
  copyFlowNameDraft.value = '';
}

async function confirmCopyFlow(): Promise<void> {
  const flow = copyTarget.value;
  if (!flow || copySubmitting.value) return;
  const sourceId = typeof flow.id === 'number' ? flow.id : Number.parseInt(String(flow.id), 10);
  if (!Number.isInteger(sourceId) || sourceId < 1) {
    copyError.value = '无法复制：数据流 ID 无效';
    closeCopyDialog();
    return;
  }
  copySubmitting.value = true;
  copyError.value = '';
  const title = copyFlowNameDraft.value.trim();
  if (title === '') {
    copyError.value = '请填写数据流名称';
    copySubmitting.value = false;
    return;
  }
  try {
    const appId = resolveAppId();
    await copyFlow(sourceId, appId, title);
    ElMessage.success('复制成功');
    closeCopyDialog();
    await loadFlowList();
  } catch (e: unknown) {
    copyError.value = extractDataFactoryErrorMessage(e, '复制失败');
  } finally {
    copySubmitting.value = false;
  }
}

function resolveFlowNumericId(flow: FlowSummary): number | null {
  const raw = flow.id;
  const n = typeof raw === 'number' ? raw : Number.parseInt(String(raw), 10);
  return Number.isInteger(n) && n > 0 ? n : null;
}

function isFlowDeleting(flow: FlowSummary): boolean {
  const id = resolveFlowNumericId(flow);
  return id !== null && deletingFlowIds.value.includes(id);
}

function pushDeleting(id: number): void {
  if (!deletingFlowIds.value.includes(id)) {
    deletingFlowIds.value = [...deletingFlowIds.value, id];
  }
}

function removeDeleting(id: number): void {
  deletingFlowIds.value = deletingFlowIds.value.filter((x) => x !== id);
}

function extractApiErrorMessage(e: unknown): string {
  if (e && typeof e === 'object' && 'response' in e) {
    const d = (
      e as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } }
    ).response?.data;
    if (d?.message) return String(d.message);
    if (d?.errors && typeof d.errors === 'object') {
      const first = Object.values(d.errors)[0];
      if (Array.isArray(first) && first[0]) return String(first[0]);
    }
  }
  if (e instanceof Error) return e.message;

  return String(e);
}

const FLOW_DELETE_RESOURCES = [
  '流程配置',
  '节点信息与连线关系',
  '执行日志',
  '缓存文件（如存在）',
  '输出结果元数据',
  '物理结果表（默认删除）',
];

function buildDeleteFlowMessage(name: string) {
  return h('div', { class: 'confirm-delete-detail' }, [
    h('p', `确定删除数据流「${name}」？`),
    h('p', '系统将同步删除以下资源：'),
    h(
      'ul',
      FLOW_DELETE_RESOURCES.map((item) => h('li', item)),
    ),
    h('p', '删除后无法恢复，请谨慎操作。'),
  ]);
}

/** 确认框未关闭前禁止再开一个，避免重复提交。 */
let deleteConfirmBusy = false;

/** 打开删除确认。取消、关闭或 Esc 不发请求；确认后在弹窗内提交，失败则保持弹窗。 */
async function openDeleteConfirm(flow: FlowSummary): Promise<void> {
  const flowId = resolveFlowNumericId(flow);
  if (flowId === null) {
    ElMessage.error('数据流 ID 无效，无法删除');
    return;
  }
  if (deleteConfirmBusy || isFlowDeleting(flow)) return;

  const appId = resolveAppId();
  deleteConfirmBusy = true;
  let deleted = false;
  try {
    deleted = await confirmDelete({
      title: '删除数据流',
      message: buildDeleteFlowMessage(flow.name),
      execute: async () => {
        pushDeleting(flowId);
        try {
          await deleteFlow(flowId, appId, true);
        } catch (e: unknown) {
          ElMessage.error(extractApiErrorMessage(e) || '删除失败');
          throw e;
        } finally {
          removeDeleting(flowId);
        }
      },
    });
    if (!deleted) return;
    ElMessage.success('数据流删除成功');
    await loadFlowList();
  } finally {
    deleteConfirmBusy = false;
  }
}

onMounted(() => {
  loadFlowList();
});
</script>

<template>
  <div class="df-page">
    <header class="page-header">
      <div class="page-header__text">
        <p class="page-header__eyebrow">数据工厂</p>
        <h1 class="page-header__title">数据流</h1>
        <p class="page-header__desc">管理数据准备与编排任务，支持规则更新与数据刷新。</p>
      </div>
      <div class="page-header__actions">
        <button
          type="button"
          class="btn btn--primary"
          :disabled="createSubmitting"
          @click="onCreateFlowClick"
        >
          <span class="btn__icon" aria-hidden="true">+</span>
          新建数据流
        </button>
      </div>
    </header>

    <div v-if="loading && flows.length === 0" class="card-grid" aria-busy="true">
      <article v-for="i in 3" :key="`sk-${i}`" class="flow-card flow-card--skeleton">
        <ElSkeleton animated>
          <template #template>
            <div class="sk-title">
              <ElSkeletonItem
                variant="rect"
                style="width: 40px; height: 40px; border-radius: 10px"
              />
              <div class="sk-title__text">
                <ElSkeletonItem variant="h3" style="width: 56%; height: 16px" />
                <ElSkeletonItem variant="text" style="width: 28%; height: 12px; margin-top: 8px" />
              </div>
            </div>
            <ElSkeletonItem variant="text" style="width: 78%; margin-top: 18px" />
            <ElSkeletonItem variant="text" style="width: 52%; margin-top: 8px" />
            <div class="sk-actions">
              <ElSkeletonItem variant="button" style="width: 46%; height: 36px" />
              <ElSkeletonItem variant="button" style="width: 46%; height: 36px" />
            </div>
          </template>
        </ElSkeleton>
      </article>
    </div>
    <div v-else-if="loadError" class="state-panel">
      <div class="state-panel__icon state-panel__icon--error" aria-hidden="true">!</div>
      <h2 class="state-panel__title">数据流加载失败</h2>
      <p class="state-panel__desc">可能是数据工厂服务异常、网络异常或当前账号没有权限。</p>
      <button type="button" class="btn btn--primary" @click="loadFlowList">重新加载</button>
      <details v-if="loadError" class="state-panel__details">
        <summary>错误详情</summary>
        <pre>{{ loadError }}</pre>
      </details>
    </div>
    <div v-else-if="timedOut" class="state-panel">
      <div class="state-panel__icon" aria-hidden="true">!</div>
      <h2 class="state-panel__title">加载超时</h2>
      <p class="state-panel__desc">加载时间较长，请检查数据工厂服务是否正常。</p>
      <button type="button" class="btn btn--primary" @click="loadFlowList">重新加载</button>
    </div>
    <div v-else-if="loaded && flows.length === 0" class="state-panel">
      <div class="state-panel__icon state-panel__icon--empty" aria-hidden="true">+</div>
      <h2 class="state-panel__title">暂无数据流</h2>
      <p class="state-panel__desc">
        你可以创建一个数据流，接入 Excel、数据库或 CUBE
        魔方应用栏目数据，并通过可视化节点完成清洗、关联、分组和输出。
      </p>
      <button
        type="button"
        class="btn btn--primary"
        :disabled="createSubmitting"
        @click="onCreateFlowClick"
      >
        <span class="btn__icon" aria-hidden="true">+</span>
        新建数据流
      </button>
    </div>
    <TransitionGroup
      v-else-if="loaded && flows.length > 0"
      :key="`${page}-${pageSize}`"
      name="fade-card"
      tag="div"
      class="card-grid"
    >
      <article
        v-for="flow in flows"
        :key="flow.id"
        class="flow-card"
        :class="{ 'flow-card--busy': isFlowDeleting(flow) }"
      >
        <div class="flow-card__head">
          <div class="flow-card__title-row">
            <div class="flow-card__icon data-factory-icon" aria-hidden="true">
              <svg
                class="data-factory-svg"
                viewBox="0 0 48 48"
                fill="none"
                xmlns="http://www.w3.org/2000/svg"
              >
                <rect
                  x="11"
                  y="10"
                  width="19"
                  height="24"
                  rx="4"
                  stroke="#ffffff"
                  stroke-width="3"
                />
                <path
                  d="M16 17H25M16 23H25M16 29H22"
                  stroke="#ffffff"
                  stroke-width="2.5"
                  stroke-linecap="round"
                />
                <path
                  d="M31 19L38 24L31 29"
                  stroke="#ffffff"
                  stroke-width="3"
                  stroke-linecap="round"
                  stroke-linejoin="round"
                />
              </svg>
            </div>
            <div class="flow-card__title-wrap">
              <h2 class="flow-card__title" :title="flow.name">{{ flow.name }}</h2>
              <span
                class="flow-card__publish-badge"
                :class="flow.publishStatus === 1 ? 'is-published' : 'is-draft'"
                :title="publishBadgeTitle(flow)"
              >
                {{ flow.publishStatus === 1 ? '已发布' : '草稿' }}
              </span>
            </div>
          </div>
          <div class="flow-card__icon-actions">
            <button
              type="button"
              class="icon-btn"
              title="编辑画布"
              aria-label="编辑画布"
              @click.stop="onEditFlow(flow)"
            >
              <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true">
                <path
                  fill="currentColor"
                  d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04a1 1 0 0 0 0-1.41l-2.34-2.34a1 1 0 0 0-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z"
                />
              </svg>
            </button>
            <button
              type="button"
              class="icon-btn"
              title="复制"
              aria-label="复制"
              @click.stop="openCopyDialog(flow)"
            >
              <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true">
                <path
                  fill="currentColor"
                  d="M16 1H4c-1.1 0-2 .9-2 2v12h2V3h12V1zm3 4H8c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h11c1.1 0 2-.9 2-2V7c0-1.1-.9-2-2-2zm0 16H8V7h11v14z"
                />
              </svg>
            </button>
            <ElTooltip content="删除数据流" placement="top">
              <ElButton
                circle
                text
                type="danger"
                class="flow-card__del-el"
                :icon="Delete"
                :loading="isFlowDeleting(flow)"
                aria-label="删除数据流"
                @click.stop="openDeleteConfirm(flow)"
              />
            </ElTooltip>
          </div>
        </div>
        <dl class="flow-card__meta">
          <div class="meta-row">
            <dt>输出表</dt>
            <dd>
              <button
                v-if="hasOutputPhysicalTable(flow)"
                type="button"
                class="output-name-link"
                :title="flow.outputPhysicalTable"
                @click.stop="onOpenOutputData(flow)"
              >
                {{ flow.outputTable }}
              </button>
              <span v-else class="code-chip">{{ flow.outputTable }}</span>
            </dd>
          </div>
          <div class="meta-row">
            <dt>最后更新</dt>
            <dd class="meta-row__muted">{{ flow.updatedAt }}</dd>
          </div>
        </dl>
        <div class="flow-card__actions">
          <button type="button" class="btn btn--secondary" @click="openScheduleDrawer(flow)">
            更新规则和日志
          </button>
          <button
            type="button"
            class="btn btn--secondary"
            :disabled="isFlowRefreshing(flow)"
            @click="onUpdateFlowData(flow)"
          >
            {{ isFlowRefreshing(flow) ? '更新中...' : '更新数据' }}
          </button>
        </div>
      </article>
    </TransitionGroup>

    <section v-if="loaded && total > 0" class="list-pager" aria-label="分页">
      <span class="list-pager__total">共 {{ total }} 条</span>
      <ElPagination
        v-model:current-page="page"
        v-model:page-size="pageSize"
        class="list-pager__control"
        :total="total"
        :page-sizes="[10, 15, 20]"
        layout="sizes, prev, pager, next, jumper"
        background
        @current-change="onListPageChange"
        @size-change="onListPageSizeChange"
      />
    </section>

    <Teleport to="body">
      <div
        v-if="copyDialogOpen"
        class="copy-dlg-overlay df-theme"
        role="presentation"
        @click.self="!copySubmitting && closeCopyDialog()"
      >
        <div class="copy-dlg" role="dialog" aria-modal="true" aria-labelledby="copy-dlg-title">
          <h2 id="copy-dlg-title" class="copy-dlg__title">复制数据流</h2>
          <p class="copy-dlg__body">
            将基于「
            <strong>{{ copyTarget?.name }}</strong>
            」创建副本。请在下方填写新数据流标题（已预填「原名_副本」，可直接修改）。输出表将在重新发布后生成。
          </p>
          <div class="copy-dlg__field">
            <label class="copy-dlg__label" for="copy-flow-name-input">新数据流标题</label>
            <ElInput
              id="copy-flow-name-input"
              v-model="copyFlowNameDraft"
              maxlength="128"
              show-word-limit
              placeholder="请输入新数据流名称"
              clearable
              :disabled="copySubmitting"
            />
          </div>
          <p v-if="copyError" class="copy-dlg__err">{{ copyError }}</p>
          <div class="copy-dlg__actions">
            <button
              type="button"
              class="btn btn--secondary"
              :disabled="copySubmitting"
              @click="closeCopyDialog"
            >
              取消
            </button>
            <button
              type="button"
              class="btn btn--primary"
              :disabled="copySubmitting"
              @click="confirmCopyFlow"
            >
              {{ copySubmitting ? '复制中…' : '确定复制' }}
            </button>
          </div>
        </div>
      </div>
    </Teleport>

    <FlowOutputDataDialog
      v-model:open="outputDialogOpen"
      :flow-id="outputDialogFlowId"
      :app-id="resolveAppId()"
      :fallback-title="outputDialogTitle"
    />

    <!-- 更新规则 + 运行日志（调度与监控） -->
    <FlowScheduleLogDrawer
      ref="scheduleDrawerRef"
      v-model:open="scheduleDrawerOpen"
      :flow="scheduleDrawerFlow"
      :app-id="resolveAppId()"
    />
  </div>
</template>

<style scoped>
.df-page {
  width: 100%;
  min-height: 100%;
  box-sizing: border-box;
  padding: 0 0 8px;
}

.page-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 20px;
  margin-bottom: 20px;
  padding: 20px 24px;
  background: var(--df-card-bg);
  border: 1px solid var(--df-border-color);
  border-radius: var(--df-radius-lg);
  box-shadow: var(--df-shadow-sm);
}

.page-header__eyebrow {
  margin: 0 0 6px;
  font-size: 12px;
  font-weight: 600;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  color: var(--df-primary-color);
}

.page-header__title {
  margin: 0 0 8px;
  font-size: 22px;
  font-weight: 700;
  color: var(--df-text-primary);
  letter-spacing: -0.02em;
}

.page-header__desc {
  margin: 0;
  max-width: none;
  font-size: 13px;
  color: var(--df-text-secondary);
  line-height: 1.6;
}
.page-header__actions {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-shrink: 0;
}

.btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  height: 38px;
  padding: 0 16px;
  font-size: 14px;
  font-weight: 500;
  border-radius: var(--df-radius-md);
  border: 1px solid transparent;
  cursor: pointer;
  transition:
    background 0.15s ease,
    border-color 0.15s ease,
    color 0.15s ease,
    box-shadow 0.15s ease;
}

.btn__icon {
  font-size: 18px;
  font-weight: 400;
  line-height: 1;
  opacity: 0.9;
}

.btn--primary {
  background: var(--df-primary-color);
  border-color: var(--df-primary-color);
  color: #fff;
  box-shadow: 0 2px 6px rgba(22, 119, 255, 0.35);
}

.btn--primary:hover {
  background: var(--df-primary-hover);
  border-color: var(--df-primary-hover);
}

.btn--primary:active {
  background: var(--df-primary-active);
  border-color: var(--df-primary-active);
}

.btn--secondary {
  background: var(--df-card-bg);
  border-color: var(--df-border-color);
  color: var(--df-text-primary);
}

.btn--secondary:hover {
  border-color: var(--df-primary-color);
  color: var(--df-primary-color);
  background: var(--df-primary-soft);
}

.btn--ghost {
  background: transparent;
  border-color: var(--df-border-color);
  color: var(--df-text-secondary);
}

.btn--ghost:hover {
  border-color: var(--df-primary-color);
  color: var(--df-primary-color);
  background: var(--df-primary-soft);
}
.btn:disabled {
  opacity: 0.55;
  cursor: not-allowed;
  box-shadow: none;
}

.card-grid {
  position: relative;
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
  gap: 16px;
}

.list-pager {
  display: flex;
  width: 100%;
  min-height: 56px;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-top: 16px;
}

.list-pager__total {
  flex-shrink: 0;
  font-size: 13px;
  color: var(--df-text-secondary);
}

.list-pager__control {
  flex: 1;
  justify-content: flex-end;
}

.state-panel {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  text-align: center;
  min-height: 320px;
  padding: 40px 32px;
  border-radius: var(--df-radius-lg);
  border: 1px solid var(--df-border-color);
  background: var(--df-card-bg);
  box-shadow: var(--df-shadow-sm);
}
.state-panel__icon {
  width: 56px;
  height: 56px;
  margin-bottom: 16px;
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: 14px;
  background: var(--df-primary-soft);
  color: var(--df-primary-color);
  font-size: 26px;
  font-weight: 700;
}
.state-panel__icon--error {
  background: rgba(239, 68, 68, 0.1);
  color: var(--df-danger-color);
}
.state-panel__icon--empty {
  font-size: 28px;
  font-weight: 400;
}
.state-panel__title {
  margin: 0 0 8px;
  font-size: 18px;
  font-weight: 700;
  color: var(--df-text-primary);
}
.state-panel__desc {
  margin: 0 0 20px;
  max-width: 520px;
  font-size: 13px;
  line-height: 1.7;
  color: var(--df-text-secondary);
}
.state-panel__details {
  margin-top: 16px;
  width: min(520px, 100%);
  text-align: left;
  font-size: 12px;
  color: var(--df-text-tertiary);
}
.state-panel__details summary {
  cursor: pointer;
  color: var(--df-text-secondary);
}
.state-panel__details pre {
  margin: 8px 0 0;
  padding: 10px 12px;
  border-radius: 8px;
  background: var(--df-bg-color);
  white-space: pre-wrap;
  word-break: break-word;
  color: var(--df-text-secondary);
}
.flow-card--skeleton {
  min-height: 220px;
}
.sk-title {
  display: flex;
  align-items: flex-start;
  gap: 12px;
}
.sk-title__text {
  flex: 1;
  min-width: 0;
}
.sk-actions {
  display: flex;
  gap: 10px;
  margin-top: 22px;
}

.flow-card {
  display: flex;
  flex-direction: column;
  min-width: 0;
  padding: 20px 22px;
  background: var(--df-card-bg);
  border: 1px solid var(--df-border-color);
  border-radius: var(--df-radius-lg);
  box-shadow: var(--df-shadow-sm);
  transition:
    box-shadow 0.2s ease,
    border-color 0.2s ease;
}

.flow-card:hover {
  box-shadow: var(--df-shadow-md);
  border-color: var(--df-border-subtle);
}

.flow-card__head {
  position: relative;
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 8px;
  margin-bottom: 14px;
  padding-bottom: 14px;
  border-bottom: 1px solid var(--df-border-subtle);
}

.flow-card__title-row {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  min-width: 0;
  flex: 1;
}

.flow-card__icon.data-factory-icon {
  width: 44px;
  height: 44px;
  border-radius: 14px;
  display: flex;
  align-items: center;
  justify-content: center;
  background: linear-gradient(135deg, #4aa3ff 0%, #1d6fff 100%);
  box-shadow: 0 8px 18px rgba(29, 111, 255, 0.22);
  flex-shrink: 0;
}

.flow-card__icon.data-factory-icon .data-factory-svg {
  width: 30px;
  height: 30px;
  display: block;
}

.flow-card__title-wrap {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 6px;
}

.flow-card__title {
  margin: 0;
  padding-top: 2px;
  max-width: 100%;
  font-size: 16px;
  font-weight: 500;
  color: var(--df-text-primary);
  line-height: 1.35;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.flow-card__publish-badge {
  display: inline-flex;
  align-items: center;
  flex-shrink: 0;
  padding: 2px 8px;
  font-size: 12px;
  font-weight: 600;
  line-height: 1.4;
  border-radius: 999px;
  white-space: nowrap;
  user-select: none;
}

.flow-card__publish-badge.is-published {
  color: #fff;
  background: var(--df-primary-color, #3b82f6);
}

.flow-card__publish-badge.is-draft {
  color: var(--df-text-secondary, #64748b);
  background: var(--df-primary-soft, #eef2ff);
}

.flow-card__icon-actions {
  position: absolute;
  top: 0;
  right: 0;
  z-index: 1;
  display: flex;
  flex-shrink: 0;
  align-items: center;
  gap: 2px;
  padding-left: 12px;
  background: linear-gradient(90deg, transparent, var(--df-card-bg) 28%);
}

@media (hover: hover) and (pointer: fine) {
  .flow-card__icon-actions {
    opacity: 0;
    pointer-events: none;
    transition: opacity 0.15s ease;
  }

  .flow-card:hover .flow-card__icon-actions,
  .flow-card:focus-within .flow-card__icon-actions,
  .flow-card--busy .flow-card__icon-actions {
    opacity: 1;
    pointer-events: auto;
  }
}

.icon-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
  padding: 0;
  color: var(--df-text-secondary);
  background: transparent;
  border: none;
  border-radius: 999px;
  cursor: pointer;
  transition:
    background 0.15s ease,
    color 0.15s ease;
}

.icon-btn:hover {
  color: var(--df-primary-color);
  background: var(--df-primary-soft);
}

.icon-btn:active {
  color: var(--df-primary-active);
  background: var(--df-primary-soft-strong);
}

.icon-btn--danger:hover {
  color: var(--df-danger-color);
  background: rgba(239, 68, 68, 0.1);
}

.icon-btn--danger:active {
  color: #b91c1c;
  background: rgba(239, 68, 68, 0.16);
}

.flow-card__meta {
  margin: 0;
  flex: 1;
}

.meta-row {
  display: grid;
  grid-template-columns: 88px 1fr;
  gap: 10px;
  align-items: baseline;
  margin-bottom: 10px;
}

.meta-row:last-child {
  margin-bottom: 0;
}

.meta-row dt {
  margin: 0;
  font-size: 12px;
  font-weight: 500;
  color: var(--df-text-tertiary);
}

.meta-row dd {
  margin: 0;
  font-size: 13px;
  color: var(--df-text-primary);
}

.meta-row__muted {
  color: var(--df-text-secondary);
}

.code-chip {
  display: inline-block;
  max-width: 100%;
  padding: 3px 8px;
  font-size: 12px;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  color: var(--df-text-primary);
  background: var(--df-bg-color);
  border: 1px solid var(--df-border-color);
  border-radius: var(--df-radius-sm);
  word-break: break-all;
}

.output-name-link {
  display: inline;
  max-width: 100%;
  padding: 0;
  margin: 0;
  border: 0;
  background: none;
  font: inherit;
  font-size: 13px;
  line-height: 1.5;
  color: var(--df-primary-color, #1677ff);
  text-align: left;
  cursor: pointer;
  word-break: break-all;
  text-decoration: none;
}

.output-name-link:hover {
  text-decoration: underline;
}

.flow-card__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  margin-top: 18px;
  padding-top: 16px;
  border-top: 1px solid var(--df-border-subtle);
}

.flow-card__actions .btn {
  flex: 1;
  min-width: 120px;
  height: 36px;
  font-size: 13px;
}

.copy-dlg-overlay {
  position: fixed;
  inset: 0;
  z-index: 2000;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 24px;
  background: rgba(15, 23, 42, 0.45);
}

.copy-dlg {
  width: 100%;
  max-width: 420px;
  padding: 22px 24px 20px;
  border-radius: var(--df-radius-lg);
  background: var(--df-card-bg);
  border: 1px solid var(--df-border-color);
  box-shadow: var(--df-shadow-md);
}

.copy-dlg__title {
  margin: 0 0 12px;
  font-size: 18px;
  font-weight: 600;
  color: var(--df-text-primary);
}

.copy-dlg__body {
  margin: 0 0 20px;
  font-size: 14px;
  line-height: 1.55;
  color: var(--df-text-secondary);
}

.copy-dlg__body strong {
  color: var(--df-text-primary);
  font-weight: 600;
}

.copy-dlg__field {
  margin: 0 0 14px;
}

.copy-dlg__label {
  display: block;
  margin: 0 0 8px;
  font-size: 13px;
  font-weight: 500;
  color: var(--df-text-primary);
}

.copy-dlg__err {
  margin: 0 0 16px;
  font-size: 13px;
  color: #b91c1c;
  line-height: 1.45;
}

.copy-dlg__actions {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
}

/* 列表卡片删除/重排过渡（transition-group）；翻页用 :key 拆组，避免两页叠在同一网格 */
.fade-card-move {
  transition: transform 0.3s ease;
}

.fade-card-enter-active,
.fade-card-leave-active {
  transition: all 0.3s ease;
}

.fade-card-leave-active {
  position: absolute;
  pointer-events: none;
}

.fade-card-enter-from,
.fade-card-leave-to {
  opacity: 0;
  transform: scale(0.95);
}

/* Element Plus 删除按钮与原有 icon 行对齐 */
.flow-card__del-el {
  flex-shrink: 0;
}

.flow-card__del-el :deep(.el-icon) {
  font-size: 16px;
}
</style>
