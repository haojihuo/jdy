<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import type { DialogBeforeCloseFn } from 'element-plus'
import { Delete, WarningFilled } from '@element-plus/icons-vue'
import { ElMessage } from 'element-plus'
import { copyFlow, deleteFlow, DF_API_PREFIX, pollFlowRunUntilTerminal, runFlowNow } from '../api/flow'
import FlowScheduleLogDrawer from '../components/data-factory/FlowScheduleLogDrawer.vue'
import { http } from '../api/http'
import type { FlowSummary } from '../types/flow'

const router = useRouter()
const route = useRoute()
const loading = ref(false)
const loadError = ref('')
const copyError = ref('')
const copySubmitting = ref(false)
const copyDialogOpen = ref(false)
const copyTarget = ref<FlowSummary | null>(null)
/** 复制弹窗内可编辑的新数据流标题（默认「原名_副本」） */
const copyFlowNameDraft = ref('')

function defaultCopyFlowTitle(sourceName: string): string {
  const suffix = '_副本'
  const base = (sourceName.trim() || '未命名数据准备').slice(0, Math.max(0, 128 - suffix.length))
  return (base + suffix).slice(0, 128)
}

/** 删除确认弹窗：待删除的数据流（打开弹窗时赋值，关闭后清空） */
const deleteDialogOpen = ref(false)
const deleteTarget = ref<FlowSummary | null>(null)
/** 弹窗内「确认删除」请求中，防止重复提交 */
const deleteDialogSubmitting = ref(false)

/** 正在执行「更新数据」的数据流 ID（POST 提交后轮询直至终态，防重复点击） */
const refreshingFlowIds = ref<number[]>([])

/** 「更新规则和日志」抽屉 */
const scheduleDrawerOpen = ref(false)
const scheduleDrawerFlow = ref<FlowSummary | null>(null)
const scheduleDrawerRef = ref<InstanceType<typeof FlowScheduleLogDrawer> | null>(null)

watch(scheduleDrawerOpen, (v) => {
  if (!v) scheduleDrawerFlow.value = null
})

/** 正在删除的数据流 ID 列表（用于删除按钮 loading，避免 Set 响应式问题） */
const deletingFlowIds = ref<number[]>([])

const flows = ref<FlowSummary[]>([])

interface FlowListApiItem {
  id: number
  flow_name: string
  output_table_name?: string | null
  output_dataset_name?: string | null
  display_update_time?: string | null
  updated_at?: string | null
}

function goDesigner(flowId?: string | number): void {
  router.push({
    name: 'flow-designer',
    query: {
      app_id: String(resolveAppId()),
      ...(flowId !== undefined && flowId !== null && String(flowId) !== ''
        ? { flowId: String(flowId) }
        : {}),
    },
  })
}

function resolveAppId(): number {
  const q = route.query.app_id ?? route.query.appId
  if (q !== undefined && q !== null && String(q) !== '') {
    const n = parseInt(String(q), 10)
    if (Number.isInteger(n) && n > 0) return n
  }
  const raw = import.meta.env.VITE_DF_APP_ID
  const parsed = Number(raw)
  if (Number.isInteger(parsed) && parsed > 0) return parsed
  return 1
}

async function loadFlowList(): Promise<void> {
  loading.value = true
  loadError.value = ''
  try {
    const appId = resolveAppId()
    const { data } = await http.get(`${DF_API_PREFIX}/flows`, {
      params: {
        app_id: appId,
        status: 1,
        per_page: 50,
      },
    })
    const rows = Array.isArray(data?.data) ? (data.data as FlowListApiItem[]) : []
    flows.value = rows.map((row) => ({
      id: row.id,
      name: row.flow_name,
      outputTable: row.output_table_name || row.output_dataset_name || '-',
      updatedAt: row.display_update_time || row.updated_at || '-',
    }))
  } catch (e: unknown) {
    loadError.value = e instanceof Error ? e.message : String(e)
    flows.value = []
  } finally {
    loading.value = false
  }
}

/** 编辑：进入编排页 */
function onEditFlow(flow: FlowSummary): void {
  goDesigner(flow.id)
}

/** 打开「更新规则和日志」抽屉（调度规则 + 运行日志） */
function openScheduleDrawer(flow: FlowSummary): void {
  scheduleDrawerFlow.value = flow
  scheduleDrawerOpen.value = true
}

function isFlowRefreshing(flow: FlowSummary): boolean {
  const id = resolveFlowNumericId(flow)
  return id !== null && refreshingFlowIds.value.includes(id)
}

/** 手动「更新数据」：异步投递物化任务，前端轮询运行记录直至成功/失败 */
async function onUpdateFlowData(flow: FlowSummary): Promise<void> {
  const id = resolveFlowNumericId(flow)
  if (id === null) {
    ElMessage.error('数据流 ID 无效')
    return
  }
  const appId = resolveAppId()
  refreshingFlowIds.value = [...refreshingFlowIds.value, id]
  try {
    const res = await runFlowNow(id, appId)
    const runId = Number(res.data?.data?.id)
    if (!Number.isInteger(runId) || runId < 1) {
      ElMessage.error('未返回运行任务编号')
      return
    }
    const pollResult = await pollFlowRunUntilTerminal(id, runId, appId)
    await loadFlowList()
    if (pollResult.ok) {
      ElMessage.success('数据更新成功')
    } else {
      ElMessage.error(pollResult.message || '数据更新失败')
    }
    if (scheduleDrawerOpen.value && scheduleDrawerFlow.value && resolveFlowNumericId(scheduleDrawerFlow.value) === id) {
      scheduleDrawerRef.value?.refreshRunLogs()
    }
  } catch (e: unknown) {
    const status =
      e && typeof e === 'object' && 'response' in e
        ? (e as { response?: { status?: number } }).response?.status
        : undefined
    if (status === 409) {
      ElMessage.warning(extractApiErrorMessage(e) || '当前数据流已有执行中的任务')
    } else {
      ElMessage.error(extractApiErrorMessage(e) || '更新数据失败')
    }
  } finally {
    refreshingFlowIds.value = refreshingFlowIds.value.filter((x) => x !== id)
  }
}

function openCopyDialog(flow: FlowSummary): void {
  copyTarget.value = flow
  copyError.value = ''
  copyFlowNameDraft.value = defaultCopyFlowTitle(flow.name)
  copyDialogOpen.value = true
}

function closeCopyDialog(): void {
  copyDialogOpen.value = false
  copyTarget.value = null
  copyFlowNameDraft.value = ''
}

async function confirmCopyFlow(): Promise<void> {
  const flow = copyTarget.value
  if (!flow || copySubmitting.value) return
  const sourceId = typeof flow.id === 'number' ? flow.id : parseInt(String(flow.id), 10)
  if (!Number.isInteger(sourceId) || sourceId < 1) {
    copyError.value = '无法复制：数据流 ID 无效'
    closeCopyDialog()
    return
  }
  copySubmitting.value = true
  copyError.value = ''
  const title = copyFlowNameDraft.value.trim()
  if (title === '') {
    copyError.value = '请填写数据流名称'
    copySubmitting.value = false
    return
  }
  try {
    const appId = resolveAppId()
    await copyFlow(sourceId, appId, title)
    ElMessage.success('复制成功')
    closeCopyDialog()
    await loadFlowList()
  } catch (e: unknown) {
    let msg = ''
    if (e && typeof e === 'object' && 'response' in e) {
      const d = (e as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } }).response
        ?.data
      if (d?.message) msg = String(d.message)
      else if (d?.errors && typeof d.errors === 'object') {
        const first = Object.values(d.errors)[0]
        if (Array.isArray(first) && first[0]) msg = String(first[0])
      }
    }
    copyError.value =
      (msg && msg !== '' ? msg : '') ||
      (e instanceof Error ? e.message : String(e)) ||
      '复制失败'
  } finally {
    copySubmitting.value = false
  }
}

function resolveFlowNumericId(flow: FlowSummary): number | null {
  const raw = flow.id
  const n = typeof raw === 'number' ? raw : parseInt(String(raw), 10)
  return Number.isInteger(n) && n > 0 ? n : null
}

function isFlowDeleting(flow: FlowSummary): boolean {
  const id = resolveFlowNumericId(flow)
  return id !== null && deletingFlowIds.value.includes(id)
}

function pushDeleting(id: number): void {
  if (!deletingFlowIds.value.includes(id)) {
    deletingFlowIds.value = [...deletingFlowIds.value, id]
  }
}

function removeDeleting(id: number): void {
  deletingFlowIds.value = deletingFlowIds.value.filter((x) => x !== id)
}

function extractApiErrorMessage(e: unknown): string {
  if (e && typeof e === 'object' && 'response' in e) {
    const d = (e as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } }).response
      ?.data
    if (d?.message) return String(d.message)
    if (d?.errors && typeof d.errors === 'object') {
      const first = Object.values(d.errors)[0]
      if (Array.isArray(first) && first[0]) return String(first[0])
    }
  }
  if (e instanceof Error) return e.message

  return String(e)
}

/** 打开删除确认弹窗（仅展示文案与二次确认，不发起删除请求） */
function openDeleteConfirm(flow: FlowSummary): void {
  const flowId = resolveFlowNumericId(flow)
  if (flowId === null) {
    ElMessage.error('数据流 ID 无效，无法删除')
    return
  }
  deleteTarget.value = flow
  deleteDialogOpen.value = true
}

/** 关闭删除弹窗（取消 / 右上角关闭） */
function closeDeleteDialog(): void {
  if (deleteDialogSubmitting.value) return
  deleteDialogOpen.value = false
}

/** 弹窗关闭动画结束后重置状态，避免闪现空名称 */
function onDeleteDialogClosed(): void {
  deleteTarget.value = null
  deleteDialogSubmitting.value = false
}

/**
 * 用户确认后执行删除：逻辑与原先 ElMessageBox.confirm 通过后一致（默认 DROP 物理结果表）。
 */
async function confirmDeleteFlow(): Promise<void> {
  const flow = deleteTarget.value
  if (!flow || deleteDialogSubmitting.value) return
  const flowId = resolveFlowNumericId(flow)
  if (flowId === null) {
    ElMessage.error('数据流 ID 无效，无法删除')
    closeDeleteDialog()
    return
  }

  const appId = resolveAppId()
  deleteDialogSubmitting.value = true
  pushDeleting(flowId)
  try {
    await deleteFlow(flowId, appId, true)
    ElMessage.success('数据流删除成功')
    deleteDialogOpen.value = false
    await loadFlowList()
  } catch (e: unknown) {
    ElMessage.error(extractApiErrorMessage(e) || '删除失败')
  } finally {
    removeDeleting(flowId)
    deleteDialogSubmitting.value = false
  }
}

/** 删除进行中时禁止关闭弹窗，避免请求中断与状态错乱 */
const onDeleteDialogBeforeClose: DialogBeforeCloseFn = (done) => {
  if (deleteDialogSubmitting.value) {
    done(false)
    return
  }
  done()
}

onMounted(() => {
  loadFlowList()
})
</script>

<template>
  <div class="df-page">
    <header class="page-header">
      <div class="page-header__text">
        <p class="page-header__eyebrow">数据工厂</p>
        <h1 class="page-header__title">数据流</h1>
        <p class="page-header__desc">管理数据准备与编排任务，支持规则更新与数据刷新。</p>
      </div>
      <button type="button" class="btn btn--primary" @click="goDesigner()">
        <span class="btn__icon" aria-hidden="true">+</span>
        新建数据流
      </button>
    </header>

    <div v-if="loading" class="state-card">正在加载数据流列表...</div>
    <div v-else-if="loadError" class="state-card state-card--error">
      <p>加载失败：{{ loadError }}</p>
      <button type="button" class="btn btn--secondary" @click="loadFlowList">重试</button>
    </div>
    <div v-else-if="flows.length === 0" class="state-card">暂无数据流，请点击右上角新建。</div>
    <transition-group v-else name="fade-card" tag="div" class="card-grid">
      <article v-for="flow in flows" :key="flow.id" class="flow-card">
        <div class="flow-card__head">
          <div class="flow-card__title-row">
            <div class="flow-card__logo" aria-hidden="true">
              <svg class="flow-card__logo-svg" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                <path
                  d="M6 18V6m0 12h4M6 6h4m4 12V10m0 8h4M14 10h4M10 14h4"
                  stroke="currentColor"
                  stroke-width="2"
                  stroke-linecap="round"
                  stroke-linejoin="round"
                />
              </svg>
            </div>
            <h2 class="flow-card__title">{{ flow.name }}</h2>
          </div>
          <div class="flow-card__icon-actions">
            <button
              type="button"
              class="icon-btn"
              title="编辑"
              aria-label="编辑"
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
            <el-tooltip content="删除数据流" placement="top">
              <el-button
                circle
                text
                type="danger"
                class="flow-card__del-el"
                :icon="Delete"
                :loading="isFlowDeleting(flow)"
                aria-label="删除数据流"
                @click.stop="openDeleteConfirm(flow)"
              />
            </el-tooltip>
          </div>
        </div>
        <dl class="flow-card__meta">
          <div class="meta-row">
            <dt>输出表</dt>
            <dd><code class="code-chip">{{ flow.outputTable }}</code></dd>
          </div>
          <div class="meta-row">
            <dt>最后更新</dt>
            <dd class="meta-row__muted">{{ flow.updatedAt }}</dd>
          </div>
        </dl>
        <div class="flow-card__actions">
          <button type="button" class="btn btn--secondary" @click="openScheduleDrawer(flow)">更新规则和日志</button>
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
    </transition-group>

    <Teleport to="body">
      <div
        v-if="copyDialogOpen"
        class="copy-dlg-overlay"
        role="presentation"
        @click.self="!copySubmitting && closeCopyDialog()"
      >
        <div class="copy-dlg" role="dialog" aria-modal="true" aria-labelledby="copy-dlg-title">
          <h2 id="copy-dlg-title" class="copy-dlg__title">复制数据流</h2>
          <p class="copy-dlg__body">
            将基于「<strong>{{ copyTarget?.name }}</strong
            >」创建副本。请在下方填写新数据流标题（已预填「原名_副本」，可直接修改）。输出表将在重新发布后生成。
          </p>
          <div class="copy-dlg__field">
            <label class="copy-dlg__label" for="copy-flow-name-input">新数据流标题</label>
            <el-input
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
            <button type="button" class="btn btn--secondary" :disabled="copySubmitting" @click="closeCopyDialog">
              取消
            </button>
            <button type="button" class="btn btn--primary" :disabled="copySubmitting" @click="confirmCopyFlow">
              {{ copySubmitting ? '复制中…' : '确定复制' }}
            </button>
          </div>
        </div>
      </div>
    </Teleport>

    <!-- 删除数据流：企业级二次确认弹窗（文案与样式与业务对齐，删除 API 不变） -->
    <el-dialog
      v-model="deleteDialogOpen"
      width="560px"
      class="df-delete-flow-dialog"
      align-center
      :close-on-click-modal="false"
      :close-on-press-escape="!deleteDialogSubmitting"
      :before-close="onDeleteDialogBeforeClose"
      append-to-body
      @closed="onDeleteDialogClosed"
    >
      <template #header>
        <div class="df-delete-flow-dialog__title-bar">
          <span class="df-delete-flow-dialog__title">删除数据流</span>
        </div>
      </template>
      <div class="df-delete-flow-dialog__content">
        <div class="df-delete-flow-dialog__hero">
          <el-icon class="df-delete-flow-dialog__warn-icon" :size="22">
            <WarningFilled />
          </el-icon>
          <div class="df-delete-flow-dialog__hero-text">
            <p class="df-delete-flow-dialog__confirm-line">
              确定删除数据流
              <span class="df-delete-flow-dialog__flow-name">「{{ deleteTarget?.name ?? '' }}」</span>？
            </p>
          </div>
        </div>
        <div class="df-delete-flow-dialog__resource-box">
          <div class="df-delete-flow-dialog__resource-title">系统将同步删除以下资源：</div>
          <ul class="df-delete-flow-dialog__resource-list">
            <li>流程配置</li>
            <li>节点信息与连线关系</li>
            <li>执行日志</li>
            <li>缓存文件（如存在）</li>
            <li>输出结果元数据</li>
            <li>物理结果表（默认删除）</li>
          </ul>
        </div>
        <p class="df-delete-flow-dialog__risk">删除后无法恢复，请谨慎操作。</p>
      </div>
      <template #footer>
        <div class="df-delete-flow-dialog__footer">
          <el-button :disabled="deleteDialogSubmitting" @click="closeDeleteDialog">取消</el-button>
          <el-button type="danger" :loading="deleteDialogSubmitting" @click="confirmDeleteFlow">确认删除</el-button>
        </div>
      </template>
    </el-dialog>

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
  max-width: 1200px;
  margin: 0 auto;
  padding: 28px 24px 40px;
}

.page-header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 20px;
  margin-bottom: 28px;
  padding: 24px 26px;
  background: var(--card-bg);
  border: 1px solid var(--border-color);
  border-radius: var(--radius-lg);
  box-shadow: var(--shadow-sm);
}

.page-header__eyebrow {
  margin: 0 0 6px;
  font-size: 12px;
  font-weight: 600;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  color: var(--primary-color);
}

.page-header__title {
  margin: 0 0 8px;
  font-size: 22px;
  font-weight: 700;
  color: var(--text-primary);
  letter-spacing: -0.02em;
}

.page-header__desc {
  margin: 0;
  max-width: 520px;
  font-size: 13px;
  color: var(--text-secondary);
  line-height: 1.6;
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
  border-radius: var(--radius-md);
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
  background: var(--primary-color);
  border-color: var(--primary-color);
  color: #fff;
  box-shadow: 0 2px 6px rgba(22, 119, 255, 0.35);
}

.btn--primary:hover {
  background: var(--primary-hover);
  border-color: var(--primary-hover);
}

.btn--primary:active {
  background: var(--primary-active);
  border-color: var(--primary-active);
}

.btn--secondary {
  background: var(--card-bg);
  border-color: var(--border-color);
  color: var(--text-primary);
}

.btn--secondary:hover {
  border-color: var(--primary-color);
  color: var(--primary-color);
  background: var(--primary-soft);
}

.btn--ghost {
  background: transparent;
  border-color: var(--border-color);
  color: var(--text-secondary);
}

.btn--ghost:hover {
  border-color: var(--primary-color);
  color: var(--primary-color);
  background: var(--primary-soft);
}

.card-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
  gap: 18px;
}

.state-card {
  padding: 24px;
  border-radius: var(--radius-lg);
  border: 1px solid var(--border-color);
  background: var(--card-bg);
  color: var(--text-secondary);
  box-shadow: var(--shadow-sm);
}

.state-card--error {
  color: #b91c1c;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.flow-card {
  display: flex;
  flex-direction: column;
  padding: 20px 22px;
  background: var(--card-bg);
  border: 1px solid var(--border-color);
  border-radius: var(--radius-lg);
  box-shadow: var(--shadow-sm);
  transition:
    box-shadow 0.2s ease,
    border-color 0.2s ease;
}

.flow-card:hover {
  box-shadow: var(--shadow-md);
  border-color: var(--border-subtle);
}

.flow-card__head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 14px;
  padding-bottom: 14px;
  border-bottom: 1px solid var(--border-subtle);
}

.flow-card__title-row {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  min-width: 0;
  flex: 1;
}

.flow-card__logo {
  flex-shrink: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
  border-radius: var(--radius-md);
  background: linear-gradient(145deg, #d1fae5 0%, #a7f3d0 100%);
  color: #047857;
  box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.65);
}

.flow-card__logo-svg {
  width: 20px;
  height: 20px;
}

.flow-card__title {
  margin: 0;
  padding-top: 6px;
  font-size: 16px;
  font-weight: 600;
  color: var(--text-primary);
  line-height: 1.35;
  word-break: break-word;
}

.flow-card__icon-actions {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  gap: 2px;
}

.icon-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
  padding: 0;
  color: var(--text-secondary);
  background: transparent;
  border: none;
  border-radius: 999px;
  cursor: pointer;
  transition:
    background 0.15s ease,
    color 0.15s ease;
}

.icon-btn:hover {
  color: var(--primary-color);
  background: var(--primary-soft);
}

.icon-btn:active {
  color: var(--primary-active);
  background: var(--primary-soft-strong);
}

.icon-btn--danger:hover {
  color: var(--danger-color);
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
  color: var(--text-tertiary);
}

.meta-row dd {
  margin: 0;
  font-size: 13px;
  color: var(--text-primary);
}

.meta-row__muted {
  color: var(--text-secondary);
}

.code-chip {
  display: inline-block;
  max-width: 100%;
  padding: 3px 8px;
  font-size: 12px;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
  color: var(--text-primary);
  background: var(--bg-color);
  border: 1px solid var(--border-color);
  border-radius: var(--radius-sm);
  word-break: break-all;
}

.flow-card__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  margin-top: 18px;
  padding-top: 16px;
  border-top: 1px solid var(--border-subtle);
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
  border-radius: var(--radius-lg);
  background: var(--card-bg);
  border: 1px solid var(--border-color);
  box-shadow: var(--shadow-md);
}

.copy-dlg__title {
  margin: 0 0 12px;
  font-size: 18px;
  font-weight: 600;
  color: var(--text-primary);
}

.copy-dlg__body {
  margin: 0 0 20px;
  font-size: 14px;
  line-height: 1.55;
  color: var(--text-secondary);
}

.copy-dlg__body strong {
  color: var(--text-primary);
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
  color: var(--text-primary);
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

/* 列表卡片删除/重排过渡（transition-group） */
.fade-card-move {
  transition: transform 0.3s ease;
}

.fade-card-enter-active,
.fade-card-leave-active {
  transition: all 0.3s ease;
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

<style lang="css">
/**
 * 删除数据流确认弹窗（Element Plus Dialog 挂载到 body）
 * 使用 df- 前缀避免与全局样式冲突；层次：标题区 → 警示图标 + 主问句 → 资源清单卡片 → 红色风险行 → 底部按钮
 */
.df-delete-flow-dialog.el-dialog {
  padding: 0;
  border-radius: 12px;
  overflow: hidden;
  box-shadow:
    0 4px 6px -1px rgba(15, 23, 42, 0.06),
    0 24px 48px -12px rgba(15, 23, 42, 0.14);
}

.df-delete-flow-dialog .el-dialog__header {
  margin: 0;
  padding: 18px 22px 14px;
  border-bottom: 1px solid #e8eaef;
}

.df-delete-flow-dialog .el-dialog__headerbtn {
  top: 14px;
  right: 14px;
}

.df-delete-flow-dialog .el-dialog__body {
  padding: 20px 22px 10px;
}

.df-delete-flow-dialog .el-dialog__footer {
  padding: 14px 22px 18px;
  border-top: 1px solid #eef1f5;
}

.df-delete-flow-dialog__title {
  font-size: 16px;
  font-weight: 600;
  color: #111827;
  letter-spacing: -0.02em;
}

.df-delete-flow-dialog__content {
  font-family: inherit;
}

.df-delete-flow-dialog__hero {
  display: flex;
  gap: 14px;
  align-items: flex-start;
  margin-bottom: 16px;
}

.df-delete-flow-dialog__warn-icon {
  flex-shrink: 0;
  margin-top: 2px;
  color: #ea580c;
}

.df-delete-flow-dialog__confirm-line {
  margin: 0;
  font-size: 15px;
  line-height: 1.6;
  color: #374151;
}

.df-delete-flow-dialog__flow-name {
  font-weight: 700;
  color: #1677ff;
}

.df-delete-flow-dialog__resource-box {
  margin-bottom: 14px;
  padding: 14px 16px;
  background: #f4f6f9;
  border: 1px solid #e8eaef;
  border-radius: 10px;
}

.df-delete-flow-dialog__resource-title {
  margin: 0 0 10px;
  font-size: 13px;
  font-weight: 600;
  color: #475569;
}

.df-delete-flow-dialog__resource-list {
  margin: 0;
  padding-left: 18px;
  font-size: 13px;
  line-height: 1.8;
  color: #64748b;
}

.df-delete-flow-dialog__risk {
  margin: 0;
  font-size: 12px;
  font-weight: 500;
  line-height: 1.55;
  color: #dc2626;
}

.df-delete-flow-dialog__footer {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 10px;
}
</style>
