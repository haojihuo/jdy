<script setup lang="ts">
import { computed, onMounted, provide, reactive, ref, watchEffect } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElMessage } from 'element-plus';
import { ArrowDown, ArrowLeft, Check, Setting } from '@element-plus/icons-vue';
import {
  type ApprovalFlowPayload,
  type ApprovalFlowStatus,
  type ApprovalFlowVersion,
  createApprovalFlowVersion,
  deleteApprovalFlowVersion,
  enableApprovalFlow,
  extractApprovalFlowErrorMessage,
  fetchApprovalFlowVersion,
  fetchApprovalFlowVersions,
  fetchCurrentApprovalFlow,
  saveApprovalFlow,
} from '@/service/api/approval-flow';
import MemberPicker from '@/features/member-picker/index.vue';
import FlowChain from './components/flow-chain.vue';
import SettingsPanel from './components/settings-panel.vue';
import FlowSettingsDrawer from './components/flow-settings.vue';
import VersionManageDialog from './components/version-manage-dialog.vue';
import UnsavedGuardDialog from './components/unsaved-guard-dialog.vue';
import Jdy2MissingContext from '@/components/jdy2-ui/jdy2-missing-context.vue'; // jdy2-audit: Z-177 import
import { createFlowDesigner, createNewApprovalNode, flowDesignerKey } from './use-flow-designer'; // jdy2-g1: new node pauses on empty
import { pruneBrokenFlowNodes } from './utils/flow-nodes';
import { ensureKindDefaults as jdy2EnsureKindDefaults } from './utils/node-kind'; // jdy2-r4: designer import
import { noteApprovalSave, registerApprovalDesigner } from '@/jdy2/cube-ai/engine/approval/bridge'; // jdy2-cube-ai: approval import
import {
  createFlowSettings,
  normalizeEmptyPolicy,
  normalizeFieldVisibility,
  normalizeFlowSettings,
} from './types';
import type { ApprovalNode, ButtonKey, FlowModel, FlowNode } from './types';

defineOptions({ name: 'BasicSettingsApprovalFlowDesigner' });

const route = useRoute();
const router = useRouter();

const systemAppId = computed(() => {
  const v = Number(route.query.systemAppId);
  return Number.isFinite(v) && v > 0 ? v : null;
});
const columnId = computed(() => {
  const v = Number(route.query.columnId);
  return Number.isFinite(v) && v > 0 ? v : null;
});
const columnName = computed(() => String(route.query.name ?? '') || '未命名栏目');

/** 旧数据无 enabled 时：同意/拒绝默认开，其余默认关（与新建节点一致） */
const DEFAULT_BUTTON_ENABLED: Record<ButtonKey, boolean> = {
  approve: true,
  reject: true,
  transfer: false,
  addSign: false,
  rollback: false,
};

/** 撤回曾经错放在节点按钮里（从未实现），已挪到流程设置，老数据里的这项直接丢掉 */
const DROPPED_BUTTON_KEYS = new Set(['revoke']);

/** 早期字段权限只有可见/隐藏两档，可见即现在的只读；非法值一并归到只读 */
function normalizeFieldPerms(node: ApprovalNode): void {
  if (!Array.isArray(node.fields)) return;
  for (const perm of node.fields) {
    perm.visibility = normalizeFieldVisibility(perm.visibility);
  }
}

function normalizeApprovalButtons(node: ApprovalNode): void {
  if (!Array.isArray(node.buttons)) return;
  const dropped = node.buttons.filter((btn) => DROPPED_BUTTON_KEYS.has(btn.key));
  for (const btn of dropped) {
    node.buttons.splice(node.buttons.indexOf(btn), 1);
  }
  for (const btn of node.buttons) {
    if (typeof btn.enabled !== 'boolean') {
      btn.enabled = DEFAULT_BUTTON_ENABLED[btn.key] ?? false;
    }
    // 退回的三项配置是后加的，老版本流程里没有，补默认值否则面板绑不上
    if (btn.key === 'rollback') {
      btn.scope ??= 'all_before';
      btn.resumeMode ??= 'restart';
      btn.commentRequired ??= true;
    }
    // 转交、加签的候选人同理，老流程里没有这一项
    if (btn.key === 'transfer' || btn.key === 'addSign') {
      btn.candidates ??= [];
    }
  }
}

/** 高级设置整块可能缺失（很老的快照），补齐后再把空审批人策略归一化 */
function normalizeAdvanced(node: ApprovalNode): void {
  node.advanced ??= { autoApprove: [], emptyPolicy: 'skip', emptyPolicyMembers: [] };
  node.advanced.autoApprove ??= [];
  node.advanced.emptyPolicyMembers ??= [];
  node.advanced.emptyPolicy = normalizeEmptyPolicy(node.advanced.emptyPolicy);
}

/** 手写签名是后加的，老流程里没有；关着的时候必填没有意义，一并清掉 */
function normalizeSignature(node: ApprovalNode): void {
  const enabled = node.signature?.enabled === true;
  node.signature = { enabled, required: enabled && node.signature?.required === true };
}

function normalizeConditionBranches(node: Extract<FlowNode, { type: 'condition' }>): void {
  for (const branch of node.branches) {
    const b = branch as unknown as { condition?: { logic?: string; rules?: unknown[] } };
    if (!b.condition || !Array.isArray(b.condition.rules)) {
      b.condition = { logic: 'all', rules: [] };
    }
    normalizeNodes(branch.children);
  }
}

/** 兼容早期数据：条件分支 structure + 按钮 enabled；并清掉删条件后留下的空壳 */
function normalizeNodes(nodes: FlowNode[]): void {
  pruneBrokenFlowNodes(nodes);
  for (const node of nodes) {
    if (node.type === 'approval') {
      normalizeApprovalButtons(node);
      normalizeFieldPerms(node);
      normalizeAdvanced(node);
      normalizeSignature(node);
      jdy2EnsureKindDefaults(node); // jdy2-r4: designer normalize
    } else if (node.type === 'condition') {
      normalizeConditionBranches(node);
    }
  }
}

const ctx = createFlowDesigner(
  reactive({
    version: 1,
    systemAppId: systemAppId.value,
    columnId: columnId.value,
    columnName: columnName.value,
    nodes: [],
    settings: createFlowSettings(),
  }) as FlowModel,
);
provide(flowDesignerKey, ctx);

const loading = ref(false);
const saving = ref(false);
const flowSettingsVisible = ref(false);
/** 当前正在编辑的版本记录 id（该栏目从未配置过时为 null） */
const currentFlowId = ref<number | null>(null);
const versions = ref<ApprovalFlowVersion[]>([]);

const current = computed(() => versions.value.find((v) => v.id === currentFlowId.value) ?? null);
const currentVersionNo = computed(() => current.value?.version ?? 1);
const currentStatus = computed<ApprovalFlowStatus>(() => current.value?.status ?? 'draft');

/** 仅「设计中」可编辑；启用中 / 历史 均只读（不可增删节点、不可保存） */
const isEditable = computed(() => currentStatus.value === 'draft');
const isReadonly = computed(() => !isEditable.value);
watchEffect(() => {
  ctx.readonly.value = isReadonly.value;
});

const STATUS_LABEL: Record<ApprovalFlowStatus, string> = {
  active: '启用中',
  draft: '设计中',
  history: '历史',
};
function statusTagType(s: ApprovalFlowStatus): 'success' | 'warning' | 'info' {
  if (s === 'active') return 'success';
  if (s === 'draft') return 'warning';
  return 'info';
}

/* ---------------- 未保存改动检测 ---------------- */
const savedBaseline = ref('');
function snapshotFlow(): string {
  return JSON.stringify({ nodes: ctx.flow.nodes, settings: ctx.flow.settings });
}
/** 仅设计中版本才有"可保存的改动"；与最近一次加载/保存对比 */
const isDirty = computed(() => isEditable.value && snapshotFlow() !== savedBaseline.value);

/**
 * 把服务端流程结构写入画布，并重置未改动基线。
 *
 * seedWhenEmpty：空白的设计中版本预置一个审核节点，省掉「先点 + 号」这一步。
 * 预置节点刻意排在基线之后，它属于尚未保存的改动。
 */
function applyFlow(
  flow: { nodes?: unknown; settings?: unknown } | undefined,
  seedWhenEmpty = false,
): void {
  const list = (Array.isArray(flow?.nodes) ? flow?.nodes : []) as FlowNode[];
  normalizeNodes(list);
  ctx.flow.nodes.splice(0, ctx.flow.nodes.length, ...list);
  Object.assign(ctx.flow.settings, normalizeFlowSettings(flow?.settings));
  ctx.clearSelection();
  savedBaseline.value = snapshotFlow();

  if (seedWhenEmpty && ctx.flow.nodes.length === 0) {
    ctx.flow.nodes.push(createNewApprovalNode()); // jdy2-g1: new node pauses on empty
  }
}

/** 从未配置过（无 status）或设计中的版本才预置节点；启用中 / 历史版本按原样展示 */
function canSeed(status?: ApprovalFlowStatus): boolean {
  return status === undefined || status === 'draft';
}

/**
 * 保存载荷：字段权限只存「非默认」项（默认为只读），显著减小体积。
 */
function buildFlowPayload(): ApprovalFlowPayload {
  const strip = (nodes: FlowNode[]): unknown[] =>
    nodes.map((node) => {
      if (node.type === 'condition') {
        return {
          ...node,
          branches: node.branches.map((b) => ({ ...b, children: strip(b.children) })),
        };
      }
      return { ...node, fields: node.fields.filter((f) => f.visibility !== 'readonly') };
    });

  return { nodes: strip(ctx.flow.nodes), settings: { ...ctx.flow.settings } };
}

function fail(e: unknown, fallback: string): void {
  ElMessage.error(extractApprovalFlowErrorMessage(e) || fallback);
}

async function loadVersions(): Promise<void> {
  if (!systemAppId.value || !columnId.value) return;
  versions.value = await fetchApprovalFlowVersions(systemAppId.value, columnId.value);
}

async function loadFlow(): Promise<void> {
  if (!systemAppId.value || !columnId.value) {
    ElMessage.error('缺少栏目信息，无法加载流转设置');
    return;
  }
  loading.value = true;
  try {
    const res = await fetchCurrentApprovalFlow(systemAppId.value, columnId.value);
    currentFlowId.value = res.id;
    applyFlow(res.flow, canSeed(res.status));
    await loadVersions();
  } catch (e) {
    fail(e, '加载流转设置失败');
  } finally {
    loading.value = false;
  }
}

function goBack(): void {
  router.push('/basic-settings/approval-flow');
}

async function onSave(): Promise<void> {
  if (!systemAppId.value || !columnId.value) return;
  saving.value = true;
  try {
    const res = await saveApprovalFlow({
      systemId: systemAppId.value,
      columnId: columnId.value,
      id: currentFlowId.value,
      flow: buildFlowPayload(),
    });
    currentFlowId.value = res.id;
    await loadVersions();
    savedBaseline.value = snapshotFlow();
    ElMessage.success('保存成功');
    noteApprovalSave(); // jdy2-cube-ai: approval save ok
  } catch (e) {
    fail(e, '保存失败');
    noteApprovalSave(e); // jdy2-cube-ai: approval save fail
  } finally {
    saving.value = false;
  }
}

/* ---------------- 未保存拦截 ---------------- */
const guardVisible = ref(false);
let guardResolve: ((choice: 'save' | 'discard' | 'stay') => void) | null = null;

function askUnsaved(): Promise<'save' | 'discard' | 'stay'> {
  guardVisible.value = true;
  return new Promise((resolve) => {
    guardResolve = resolve;
  });
}

function onGuard(choice: 'save' | 'discard' | 'stay'): void {
  guardVisible.value = false;
  const r = guardResolve;
  guardResolve = null;
  r?.(choice);
}

/** 有未保存改动时先弹窗询问，再执行离开当前流程的动作 */
async function runWithGuard(action: () => void | Promise<void>): Promise<void> {
  if (isDirty.value) {
    const choice = await askUnsaved();
    if (choice === 'stay') return;
    if (choice === 'save') {
      await onSave();
      if (isDirty.value) return; // 保存失败则留在当前
    }
  }
  await action();
}

async function selectVersion(id: number): Promise<void> {
  if (!systemAppId.value || id === currentFlowId.value) return;
  loading.value = true;
  try {
    const res = await fetchApprovalFlowVersion(id, systemAppId.value);
    currentFlowId.value = res.id;
    applyFlow(res.flow, canSeed(res.status));
  } catch (e) {
    fail(e, '切换版本失败');
  } finally {
    loading.value = false;
  }
}

async function addVersion(): Promise<void> {
  if (!systemAppId.value || !columnId.value) return;
  loading.value = true;
  try {
    const res = await createApprovalFlowVersion({
      systemId: systemAppId.value,
      columnId: columnId.value,
      copyFromId: currentFlowId.value,
    });
    currentFlowId.value = res.id;
    applyFlow(res.flow, canSeed(res.status));
    await loadVersions();
    ElMessage.success(`已新增流程版本(V${res.version})`);
  } catch (e) {
    fail(e, '新增版本失败');
  } finally {
    loading.value = false;
  }
}

const versionDialogVisible = ref(false);

function manageVersions(): void {
  versionDialogVisible.value = true;
}

/** 版本管理弹框：启用指定版本 */
async function enableVersionById(id: number): Promise<void> {
  if (!systemAppId.value) return;
  loading.value = true;
  try {
    const res = await enableApprovalFlow(id, systemAppId.value);
    await loadVersions();
    ElMessage.success(`流程版本(V${res.version}) 已启用`);
  } catch (e) {
    fail(e, '启用失败');
  } finally {
    loading.value = false;
  }
}

/** 版本管理弹框：删除版本；删掉的是当前编辑版本时重新加载 */
async function removeVersionById(id: number): Promise<void> {
  if (!systemAppId.value) return;
  loading.value = true;
  try {
    await deleteApprovalFlowVersion(id, systemAppId.value);
    ElMessage.success('已删除');
    if (id === currentFlowId.value) {
      await loadFlow();
    } else {
      await loadVersions();
    }
  } catch (e) {
    fail(e, '删除失败');
  } finally {
    loading.value = false;
  }
}

/** 启用当前版本：服务端会把原启用版本降为历史 */
async function enableFlow(): Promise<void> {
  if (!systemAppId.value) return;
  if (!currentFlowId.value) {
    ElMessage.warning('请先保存流程后再启用');
    return;
  }
  // 启用的是服务端已保存的版本，画布上未保存的改动不会生效
  if (isDirty.value) {
    ElMessage.warning('流程有未保存的改动，请先保存后再启用');
    return;
  }
  loading.value = true;
  try {
    const res = await enableApprovalFlow(currentFlowId.value, systemAppId.value);
    await loadVersions();
    ElMessage.success(`流程版本(V${res.version}) 已启用`);
  } catch (e) {
    fail(e, '启用失败');
  } finally {
    loading.value = false;
  }
}

/** 带未保存拦截的：切版本 / 新建版本 / 返回 */
function guardedSelectVersion(id: number): void {
  runWithGuard(() => selectVersion(id)).catch(() => {});
}
function guardedAddVersion(): void {
  runWithGuard(() => addVersion()).catch(() => {});
}
function guardedGoBack(): void {
  runWithGuard(goBack).catch(() => {});
}

function onVersionCommand(command: { type: string; id?: number }): void {
  if (command.type === 'select' && command.id !== undefined) guardedSelectVersion(command.id);
  else if (command.type === 'add') guardedAddVersion();
  else if (command.type === 'manage') manageVersions();
}

onMounted(loadFlow);

// jdy2-cube-ai: approval register —— 把当前状态只读地交给 AI 鼠标；restore 只给「撤销 AI 这一步」用
registerApprovalDesigner({
  read: () => ({
    systemAppId: systemAppId.value,
    columnId: columnId.value,
    columnName: columnName.value,
    flowId: currentFlowId.value,
    version: currentVersionNo.value,
    status: currentStatus.value,
    loading: loading.value,
    saving: saving.value,
    dirty: isDirty.value,
    selectedId: ctx.selectedId.value,
    flow: JSON.parse(snapshotFlow()),
    saved: JSON.parse(savedBaseline.value || '{"nodes":[],"settings":{}}'),
  }),
  restore: (flow) => {
    if (!isEditable.value) return;
    ctx.flow.nodes.splice(0, ctx.flow.nodes.length, ...(JSON.parse(JSON.stringify(flow.nodes)) as FlowNode[]));
    Object.assign(ctx.flow.settings, flow.settings);
    ctx.clearSelection();
  },
  fetchSaved: () => fetchCurrentApprovalFlow(systemAppId.value!, columnId.value!),
});
</script>

<template>
  <div class="afd">
    <!-- jdy2-audit: Z-177 approval flow template：直接访问 / 刷新丢参时原来仍显示可点「保存」「启用」的空画布 -->
    <Jdy2MissingContext
      v-if="$route.name === 'basic-settings_approval-flow-designer' && (!systemAppId || !columnId)"
      title="无法打开流转设计"
      description="链接里缺少系统或栏目信息。请从「基础设置 → 流转设置」中选择栏目后点「配置流程」进入。"
      back-text="返回流转设置"
      back-to="/basic-settings/approval-flow"
    />
    <!-- 顶栏 -->
    <header class="afd__topbar">
      <div class="afd__topbar-left">
        <button class="afd__back" type="button" @click="guardedGoBack">
          <ElIcon><ArrowLeft /></ElIcon>
        </button>
        <div>
          <p class="afd__meta">流转设计</p>
          <h1 class="afd__title" data-ai="approval.blank">{{ columnName }}</h1>
        </div>
      </div>
      <div class="afd__topbar-right">
        <!-- 流程版本 -->
        <ElDropdown trigger="click" @command="onVersionCommand">
          <span class="afd__version" data-ai-human="approval.version-menu">
            <span class="afd__version-dot" :class="`is-${currentStatus}`" />
            流程版本(V{{ currentVersionNo }})
            <ElIcon class="afd__version-arrow"><ArrowDown /></ElIcon>
          </span>
          <template #dropdown>
            <ElDropdownMenu>
              <ElDropdownItem
                v-for="v in versions"
                :key="v.id"
                :command="{ type: 'select', id: v.id }"
              >
                <span class="afd__version-item">
                  <ElIcon class="afd__version-check" :class="{ 'is-on': v.id === currentFlowId }">
                    <Check />
                  </ElIcon>
                  <span class="afd__version-name">流程版本(V{{ v.version }})</span>
                  <ElTag :type="statusTagType(v.status)" size="small" effect="light">
                    {{ STATUS_LABEL[v.status] }}
                  </ElTag>
                </span>
              </ElDropdownItem>
              <ElDropdownItem divided :command="{ type: 'add' }">添加新版本</ElDropdownItem>
              <ElDropdownItem :command="{ type: 'manage' }">管理已有版本</ElDropdownItem>
            </ElDropdownMenu>
          </template>
        </ElDropdown>

        <!-- 流程级配置。只读版本下也能打开查看，所以不放进下面的可编辑分支里 -->
        <ElButton text :icon="Setting" @click="flowSettingsVisible = true">流程设置</ElButton>

        <span class="afd__topbar-divider" />

        <!-- 仅设计中可保存；启用中/历史只读，改为新建版本入口 -->
        <template v-if="isEditable">
          <ElButton :loading="saving" data-ai="approval.save" @click="onSave">保存</ElButton>
          <ElButton type="primary" :disabled="loading" @click="enableFlow" data-ai-human="approval.enable">启用流程</ElButton>
        </template>
        <template v-else>
          <ElButton type="primary" :disabled="loading" @click="guardedAddVersion" data-ai-human="approval.new-version">
            新建版本
          </ElButton>
        </template>
      </div>
    </header>

    <div class="afd__body">
      <!-- 左侧主区：只读提示 + 画布（不覆盖右侧设置面板） -->
      <div class="afd__main">
        <!-- 只读版本（启用中 / 历史）的提示 -->
        <div v-if="isReadonly" class="afd__readonly-tip">
          <ElAlert type="warning" :closable="false" show-icon>
            <template #title>
              当前为{{ currentStatus === 'active' ? '启用中' : '历史' }}版本，不可编辑。如需编辑请
              <!-- jdy2-audit: Z-184 el-link underline：布尔值写法在 Element Plus 3.0 废弃 -->
              <ElLink type="primary" data-ai-human="approval.new-version-link" underline="never" @click="guardedAddVersion">
                添加新版本
              </ElLink>
              ，或在「流程版本」中切换到设计中状态的版本。
            </template>
          </ElAlert>
        </div>

        <!-- 画布 -->
        <div v-loading="loading" class="afd__canvas">
          <div class="afd__flow">
            <div class="afd__endpoint afd__endpoint--start">
              <span class="afd__endpoint-title">开始</span>
              <span class="afd__endpoint-sub">流转开始</span>
            </div>

            <FlowChain :chain="ctx.flow.nodes" data-ai-chain="main" />

            <div class="afd__endpoint afd__endpoint--end">结束</div>
          </div>
        </div>
      </div>

      <!-- 右侧设置面板 -->
      <aside class="afd__panel">
        <SettingsPanel @open-flow-settings="flowSettingsVisible = true" />
      </aside>
    </div>

    <FlowSettingsDrawer v-model="flowSettingsVisible" />

    <VersionManageDialog
      data-ai-human="approval.versions"
      v-model="versionDialogVisible"
      :versions="versions"
      :current-id="currentFlowId"
      :loading="loading"
      @edit="guardedSelectVersion"
      @enable="enableVersionById"
      @remove="removeVersionById"
    />

    <UnsavedGuardDialog
      v-model="guardVisible"
      @save="onGuard('save')"
      @discard="onGuard('discard')"
      @stay="onGuard('stay')"
    />

    <MemberPicker />
  </div>
</template>

<style scoped lang="scss">
.afd {
  display: flex;
  flex-direction: column;
  height: 100%;
  min-height: 0;
  background: var(--el-bg-color-page);
}

.afd__topbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  height: 56px;
  padding: 0 20px;
  background: #fff;
  border-bottom: 1px solid var(--el-border-color-lighter);
  flex-shrink: 0;
}

.afd__topbar-left {
  display: flex;
  align-items: center;
  gap: 12px;
}

.afd__back {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
  border: 1px solid var(--el-border-color);
  border-radius: 8px;
  background: #fff;
  cursor: pointer;

  &:hover {
    color: var(--el-color-primary);
    border-color: var(--el-color-primary);
  }
}

.afd__meta {
  margin: 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.afd__title {
  margin: 0;
  font-size: 16px;
  font-weight: 600;
}

.afd__topbar-right {
  display: flex;
  align-items: center;
  gap: 12px;
}

/* 左边是「这条流程本身」，右边是保存/启用这类动作，中间断一下免得读成同一组 */
.afd__topbar-divider {
  width: 1px;
  height: 16px;
  background: var(--el-border-color);
}

.afd__version {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 5px 10px;
  border: 1px solid var(--el-border-color);
  border-radius: 6px;
  font-size: 13px;
  color: var(--el-text-color-primary);
  cursor: pointer;
  outline: none;

  &:hover {
    border-color: var(--el-color-primary);
  }
}

.afd__version-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;

  &.is-active {
    background: var(--el-color-success);
  }

  &.is-draft {
    background: var(--el-color-warning);
  }

  &.is-history {
    background: var(--el-text-color-secondary);
  }
}

.afd__version-arrow {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.afd__version-item {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 200px;
}

.afd__version-check {
  font-size: 14px;
  color: var(--el-color-primary);
  opacity: 0;

  &.is-on {
    opacity: 1;
  }
}

.afd__version-name {
  flex: 1;
}

// 左侧主区：只读提示 + 画布，宽度不含右侧设置面板
.afd__main {
  flex: 1;
  min-width: 0;
  min-height: 0;
  display: flex;
  flex-direction: column;
}

.afd__readonly-tip {
  flex-shrink: 0;
  padding: 10px 20px 0;
}

.afd__body {
  flex: 1;
  min-height: 0;
  display: flex;
}

.afd__canvas {
  flex: 1;
  min-width: 0;
  overflow: auto;
  padding: 40px 24px 80px;
}

.afd__flow {
  display: flex;
  flex-direction: column;
  align-items: center;
  min-width: max-content;
  margin: 0 auto;
}

.afd__endpoint {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 2px;
  width: 160px;
  padding: 10px 0;
  border-radius: 8px;
  font-size: 14px;
  font-weight: 600;
  color: #fff;
}

.afd__endpoint--start {
  background: linear-gradient(90deg, #5cbf7a, #3fae63);
}

.afd__endpoint--end {
  background: linear-gradient(90deg, #ff8f9c, #ff6b7d);
}

.afd__endpoint-title {
  font-size: 14px;
}

.afd__endpoint-sub {
  font-size: 12px;
  font-weight: 400;
  opacity: 0.9;
}

.afd__panel {
  width: 380px;
  flex-shrink: 0;
  border-left: 1px solid var(--el-border-color-lighter);
  background: #fff;
}
</style>
