<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElMessage, ElMessageBox } from 'element-plus';
import type { Node } from 'element-plus/es/components/tree/src/model/node';
import type { NodeDropType } from 'element-plus/es/components/tree/src/tree.type';
import {
  Connection,
  DataAnalysis,
  Document,
  Folder,
  Menu,
  Monitor,
  Plus,
  Promotion,
  Search,
} from '@element-plus/icons-vue';
import {
  type FormSubType,
  type SystemColumnDto,
  type TreeNode,
  createSystemColumn,
  deleteSystemColumn,
  fetchSystemColumnTree,
  mapSystemColumnDtoToUi,
  moveSystemColumn,
  renameSystemColumn,
  toApiNodeType,
} from '@/service/api/system-column';
import { extractSystemAppErrorMessage, isSystemAppAuthError } from '@/service/api/system-app';
import { useAuthStore } from '@/store/modules/auth';
import { confirmDelete } from '@/hooks/common/confirm-delete';
import { reportTree, useCubeAiTree } from '@/jdy2/cube-ai/ui'; // jdy2-cube-ai: tree import

defineOptions({ name: 'CubeSystemColumnTree' });

const MISSING_COLUMN_ID_MESSAGE = '当前节点缺少栏目主键 column_id，请刷新栏目树后再试';

function isColumnToolbarLeaf(node: TreeNode | null | undefined): node is TreeNode {
  if (!node) return false;
  return node.kind === 'form' || node.kind === 'aggregate' || node.kind === 'dashboard';
}

function resolveLeafColumnId(node: TreeNode): number | null {
  const columnId = node.column_id;
  if (columnId === undefined || !Number.isFinite(columnId) || columnId <= 0) {
    return null;
  }
  return Math.trunc(columnId);
}

function buildColumnEditorQuery(systemAppId: number, node: TreeNode): Record<string, string> {
  const columnId = node.column_id ?? Number(node.id);
  return {
    systemAppId: String(systemAppId),
    columnId: String(columnId),
    nodeId: node.id,
    nodeName: node.name,
  };
}

type NodeKind = 'group' | 'form' | 'aggregate' | 'dashboard' | 'custom_page';

const props = withDefaults(
  defineProps<{
    systemAppId?: number;
    systemName?: string;
    /** 首次加载后要选中的节点 id，取不到时仍回落到第一个叶子 */
    initialNodeId?: string;
  }>(),
  {
    systemAppId: 0,
    systemName: '',
    initialNodeId: '',
  },
);

const emit = defineEmits<{
  activeChange: [leaf: TreeNode | null];
  openFormDesigner: [
    payload: { mode: 'create' | 'edit'; formId: string; formName: string; columnId: number },
  ];
}>();

const authStore = useAuthStore();
const router = useRouter();

const systemTitle = computed(() => props.systemName || '未命名系统');

const searchKeyword = ref('');
const treeData = ref<TreeNode[]>([]);
const treeLoading = ref(false);

function handleColumnApiError(error: unknown) {
  if (isSystemAppAuthError(error)) {
    ElMessage.warning('登录已失效，请重新登录');
    authStore.resetStore();
    return;
  }
  ElMessage.error(extractSystemAppErrorMessage(error));
}

function firstLeafId(nodes: TreeNode[]): string | null {
  for (const n of nodes) {
    if (n.kind !== 'group') return n.id;
    if (n.children?.length) {
      const id = firstLeafId(n.children);
      if (id) return id;
    }
  }
  return null;
}

const selectedNodeId = ref<string | null>(
  firstLeafId(treeData.value) ?? treeData.value[0]?.id ?? null,
);

/** 指定节点存在于当前树时才用它，避免切换系统后带着上一个系统的节点 id */
function preferredNodeId(): string | null {
  const id = props.initialNodeId;
  if (!id) return null;
  return findNodeById(treeData.value, id) ? id : null;
}

async function loadTreeData() {
  const appId = props.systemAppId;
  if (!appId || appId <= 0) {
    treeData.value = [];
    selectedNodeId.value = null;
    return;
  }

  treeLoading.value = true;
  try {
    treeData.value = await fetchSystemColumnTree(appId);
    selectedNodeId.value =
      preferredNodeId() ?? firstLeafId(treeData.value) ?? treeData.value[0]?.id ?? null;
  } catch (error) {
    handleColumnApiError(error);
    treeData.value = [];
    selectedNodeId.value = null;
  } finally {
    treeLoading.value = false;
  }
}

const treeRef = ref<{ filter: (query: string) => void } | null>(null);

watch(
  () => props.systemAppId,
  async () => {
    await loadTreeData();
  },
  { immediate: true },
);

watch(searchKeyword, (v) => {
  treeRef.value?.filter(v.trim());
});

function filterNode(value: string, data: unknown): boolean {
  if (!value.trim()) return true;
  const node = data as TreeNode;
  return node.name.toLowerCase().includes(value.trim().toLowerCase());
}

function findNodeById(list: TreeNode[], id: string): TreeNode | null {
  for (const n of list) {
    if (n.id === id) return n;
    if (n.children?.length) {
      const f = findNodeById(n.children, id);
      if (f) return f;
    }
  }
  return null;
}

function removeNodeById(list: TreeNode[], id: string): boolean {
  const i = list.findIndex((n) => n.id === id);
  if (i !== -1) {
    list.splice(i, 1);
    return true;
  }
  for (const n of list) {
    if (n.kind === 'group' && n.children?.length && removeNodeById(n.children, id)) return true;
  }
  return false;
}

function allNames(nodes: TreeNode[]): Set<string> {
  const s = new Set<string>();
  function walk(arr: TreeNode[]) {
    for (const n of arr) {
      s.add(n.name);
      if (n.children?.length) walk(n.children);
    }
  }
  walk(nodes);
  return s;
}

function nextUniqueName(prefix: string) {
  const used = allNames(treeData.value);
  let n = 1;
  let name = `${prefix}${n}`;
  while (used.has(name)) {
    n += 1;
    name = `${prefix}${n}`;
  }
  return name;
}

const activeLeaf = computed(() => {
  if (!selectedNodeId.value) return null;
  const n = findNodeById(treeData.value, selectedNodeId.value);
  if (n && n.kind !== 'group') return n;
  return null;
});

watch(
  activeLeaf,
  (leaf) => {
    emit('activeChange', leaf);
  },
  { immediate: true },
);

type ElTreeNodeCtx = {
  expanded: boolean;
  expand: () => void;
  collapse: () => void;
};

function onNodeClick(data: TreeNode, node: ElTreeNodeCtx) {
  if (data.kind === 'group') {
    if (node.expanded) node.collapse();
    else node.expand();
    return;
  }
  selectedNodeId.value = data.id;
}

const addMenuLabelPrefix = {
  'new-form': '未命名表单',
  'new-flow-form': '未命名流程表单',
  'new-aggregate': '未命名聚合页',
  'new-dashboard': '未命名仪表盘',
  'new-custom-page': '未命名页面',
} as const;

/** 要创建的栏目类型：kind 决定「是什么」，formType 只在表单下区分「走不走审批」 */
interface ColumnTarget {
  kind: NodeKind;
  formType: FormSubType | null;
}

const GROUP_TARGET: ColumnTarget = { kind: 'group', formType: null };

/** 叶子命令 → 栏目类型。流程表单与普通表单同属 form，只在 formType 上分层 */
const addLeafType = {
  'new-form': { kind: 'form', formType: 'normal' },
  'new-flow-form': { kind: 'form', formType: 'flow' },
  'new-aggregate': { kind: 'aggregate', formType: null },
  'new-dashboard': { kind: 'dashboard', formType: null },
  'new-custom-page': { kind: 'custom_page', formType: null },
} as const satisfies Record<string, ColumnTarget>;

type AddLeafCommand = keyof typeof addLeafType;

function insertCreatedNode(parentId: string | null, dto: SystemColumnDto): TreeNode {
  const node = mapSystemColumnDtoToUi(dto);
  if (parentId) {
    const parent = findNodeById(treeData.value, parentId);
    if (parent?.kind === 'group') {
      if (!parent.children) parent.children = [];
      parent.children.push(node);
    }
  } else {
    treeData.value.push(node);
  }
  selectedNodeId.value = node.id;
  return node;
}

async function createColumnNode(
  target: ColumnTarget,
  parentId: string | null,
  name: string,
): Promise<TreeNode | null> {
  if (denyMaintain()) return null;
  const appId = props.systemAppId;
  if (!appId || appId <= 0) return null;
  try {
    const dto = await createSystemColumn(appId, {
      node_type: toApiNodeType(target.kind, target.formType),
      parent_id: parentId ? Number(parentId) : undefined,
      name,
    });
    return insertCreatedNode(parentId, dto);
  } catch (error) {
    handleColumnApiError(error);
    return null;
  }
}

async function promptGroupName(title: string): Promise<string | null> {
  try {
    const { value } = await ElMessageBox.prompt('请输入分组名称', title, {
      confirmButtonText: '确定',
      cancelButtonText: '取消',
      inputPlaceholder: '分组名称',
      inputValidator: (val) => {
        if (val === null || val === undefined || !String(val).trim()) {
          return '名称不能为空';
        }
        return true;
      },
    });
    return String(value).trim();
  } catch (error) {
    if (!isDialogCancel(error)) handleColumnApiError(error);
    return null;
  }
}

async function addRootGroupNode() {
  const name = await promptGroupName('添加分组');
  if (!name) return;
  await createColumnNode(GROUP_TARGET, null, name);
}

async function addSubGroupTo(parentId: string) {
  const name = await promptGroupName('添加子分组');
  if (!name) return;
  await createColumnNode(GROUP_TARGET, parentId, name);
}

async function addLeafToGroupById(parentId: string, cmd: AddLeafCommand): Promise<TreeNode | null> {
  const leaf = addLeafType[cmd];
  if (!leaf) return null;
  const name = nextUniqueName(addMenuLabelPrefix[cmd]!);
  return createColumnNode(leaf, parentId, name);
}

async function addRootLeafNode(cmd: AddLeafCommand): Promise<TreeNode | null> {
  const leaf = addLeafType[cmd];
  if (!leaf) return null;
  const name = nextUniqueName(addMenuLabelPrefix[cmd]!);
  return createColumnNode(leaf, null, name);
}

function canMaintainFormDesigner(): boolean {
  return authStore.formDesignerMaintainAccess === 'edit';
}

function denyMaintain(): boolean {
  if (canMaintainFormDesigner()) return false;
  ElMessage.warning('没有表单设计器维护权限');
  return true;
}

function openFormDesignerForLeaf(node: TreeNode, mode: 'create' | 'edit') {
  if (denyMaintain()) return;
  const columnId = resolveLeafColumnId(node);
  if (columnId === null) {
    ElMessage.error(MISSING_COLUMN_ID_MESSAGE);
    return;
  }
  emit('openFormDesigner', {
    mode,
    formId: node.id,
    formName: node.name,
    columnId,
  });
}

function openAggregateEditor(node: TreeNode) {
  if (denyMaintain()) return;
  const columnId = resolveLeafColumnId(node);
  if (columnId === null) {
    ElMessage.error(MISSING_COLUMN_ID_MESSAGE);
    return;
  }
  router.push({
    name: 'aggregate-page_editor',
    query: buildColumnEditorQuery(props.systemAppId, node),
  });
}

function openDashboardEditor(node: TreeNode) {
  if (denyMaintain()) return;
  const columnId = resolveLeafColumnId(node);
  if (columnId === null) {
    ElMessage.error(MISSING_COLUMN_ID_MESSAGE);
    return;
  }
  router.push({
    name: 'dashboard-page_editor',
    query: buildColumnEditorQuery(props.systemAppId, node),
  });
}

function openEditorIfNewLeaf(node: TreeNode | null) {
  if (!isColumnToolbarLeaf(node)) return;
  if (node.kind === 'aggregate') {
    openAggregateEditor(node);
    return;
  }
  if (node.kind === 'dashboard') {
    openDashboardEditor(node);
    return;
  }
  openFormDesignerForLeaf(node, 'create');
}

function onAddMenuCommand(cmd: string | number) {
  const c = String(cmd);

  if (c === 'add-group') {
    addRootGroupNode();
    return;
  }

  const leafCmd = c as AddLeafCommand;
  if (!(leafCmd in addLeafType)) return;

  addRootLeafNode(leafCmd).then((node) => openEditorIfNewLeaf(node));
}

type TreeDropNode = Node;

function resolveMoveParentId(dropNode: TreeDropNode): number | undefined {
  const parent = dropNode.parent;
  if (!parent || parent.level === 0 || !parent.data) return undefined;
  return Number((parent.data as TreeNode).id);
}

async function onNodeDrop(
  draggingNode: TreeDropNode,
  dropNode: TreeDropNode,
  dropType: Exclude<NodeDropType, 'none'>,
) {
  if (denyMaintain()) {
    await loadTreeData();
    return;
  }
  const drag = draggingNode.data as TreeNode;
  const drop = dropNode.data as TreeNode;
  const columnId = Number(drag.id);
  if (!Number.isFinite(columnId) || columnId <= 0) return;

  const payload: Parameters<typeof moveSystemColumn>[1] = {
    version: drag.version,
  };

  if (dropType === 'inner') {
    payload.parent_id = Number(drop.id);
  } else {
    const parentId = resolveMoveParentId(dropNode);
    if (parentId !== undefined) payload.parent_id = parentId;
    const dropId = Number(drop.id);
    if (dropType === 'before') payload.next_id = dropId;
    else payload.prev_id = dropId;
  }

  try {
    const updated = await moveSystemColumn(columnId, payload, props.systemAppId);
    drag.version = updated.version;
  } catch (error) {
    handleColumnApiError(error);
    await loadTreeData();
  }
}

function renameDialogTitle(kind: NodeKind) {
  if (kind === 'group') return '修改分组名称';
  if (kind === 'form') return '修改表单名称';
  if (kind === 'aggregate') return '修改聚合页名称';
  if (kind === 'custom_page') return '修改页面名称';
  return '修改仪表盘名称';
}

function allowDrag() {
  return canMaintainFormDesigner();
}

function allowDrop(
  draggingNode: unknown,
  dropNode: unknown,
  type: 'prev' | 'inner' | 'next',
): boolean {
  const drag = draggingNode as { parent: unknown; data: TreeNode };
  const dropN = dropNode as { parent: unknown; data: TreeNode };
  const drop = dropN.data;

  if (type === 'inner') {
    return drop.kind === 'group';
  }

  return drag.parent === dropN.parent;
}

function isDialogCancel(error: unknown) {
  return error === 'cancel' || error === 'close';
}

async function handleRenameNode(data: TreeNode) {
  if (denyMaintain()) return;
  try {
    const { value } = await ElMessageBox.prompt('请输入名称', renameDialogTitle(data.kind), {
      confirmButtonText: '确定',
      cancelButtonText: '取消',
      inputValue: data.name,
      inputPlaceholder: '名称',
      inputValidator: (val) => {
        if (val === null || val === undefined || !String(val).trim()) {
          return '名称不能为空';
        }
        return true;
      },
    });
    const name = String(value).trim();
    const updated = await renameSystemColumn(
      Number(data.id),
      {
        name,
        version: data.version,
      },
      props.systemAppId,
    );
    const target = findNodeById(treeData.value, data.id);
    if (target) {
      target.name = updated.name;
      target.version = updated.version;
    }
    ElMessage.success('已修改名称');
  } catch (error) {
    if (!isDialogCancel(error)) handleColumnApiError(error);
  }
}

// eslint-disable-next-line complexity -- 删除确认、级联与关联任务停用结果需要分别反馈
async function handleDeleteNode(data: TreeNode) {
  if (denyMaintain()) return;
  const isGroup = data.kind === 'group';
  const childCount = isGroup ? (data.children?.length ?? 0) : 0;
  let tip = `确定删除「${data.name}」吗？`;
  if (isGroup && childCount > 0) {
    tip = `确定删除分组「${data.name}」及其下 ${childCount} 个子项吗？`;
  } else if (isGroup) {
    tip = `确定删除分组「${data.name}」吗？`;
  }
  const accepted = await confirmDelete({ title: '删除', message: tip });
  if (!accepted) return;
  try {
    const deleted = await deleteSystemColumn(
      Number(data.id),
      { cascade: isGroup && childCount > 0 },
      props.systemAppId,
    );
    removeNodeById(treeData.value, data.id);
    if (selectedNodeId.value === data.id) {
      selectedNodeId.value = firstLeafId(treeData.value) ?? treeData.value[0]?.id ?? null;
    }
    const stop = deleted.push_task_stop;
    if (stop?.warning) {
      ElMessageBox.alert(
        `${stop.warning}${stop.failed_task_ids?.length ? `（任务 ID：${stop.failed_task_ids.join('、')}）` : ''}`,
        '关联推送任务需处理',
        { type: 'warning', confirmButtonText: '知道了' },
      ).catch(() => undefined);
    } else if (stop?.stopped) {
      ElMessage.success(`已删除，并自动停用 ${stop.stopped} 条关联推送任务`);
    } else {
      ElMessage.success('已删除');
    }
  } catch (error) {
    handleColumnApiError(error);
  }
}

async function onRowCommand(cmd: string | number, data: TreeNode) {
  const c = String(cmd);

  if (c === 'add-sub-group') {
    if (data.kind === 'group') addSubGroupTo(data.id);
    return;
  }

  const leafCmd = c as AddLeafCommand;
  if (leafCmd in addLeafType) {
    if (data.kind === 'group') {
      addLeafToGroupById(data.id, leafCmd).then((node) => openEditorIfNewLeaf(node));
    }
    return;
  }

  if (c === 'rename') {
    await handleRenameNode(data);
    return;
  }

  if (c === 'delete') {
    await handleDeleteNode(data);
  }
}

function renameFormById(formId: string, name: string, version?: number) {
  const trimmed = name.trim();
  if (!trimmed) return;
  const node = findNodeById(treeData.value, formId);
  if (node && node.kind === 'form') {
    node.name = trimmed;
    if (version !== undefined && version > 0) node.version = version;
  }
}

// jdy2-cube-ai: tree bridge
watch([treeLoading, () => treeData.value.length], () => {
  if (!treeLoading.value) reportTree(props.systemAppId, treeData.value.length);
});
useCubeAiTree((columnId) => {
  if (findNodeById(treeData.value, String(columnId))) selectedNodeId.value = String(columnId);
});

defineExpose({ renameFormById });
</script>

<template>
  <aside
    class="column-page__sidebar max-h-45vh min-h-0 w-full flex flex-col shrink-0 bg-[var(--el-fill-color-light)] sm:max-h-none sm:w-280px"
  >
    <div class="flex items-center gap-12px px-16px pb-12px pt-16px">
      <div
        class="h-40px w-40px flex-center shrink-0 overflow-hidden rd-8px bg-[var(--el-color-primary)] text-white"
      >
        <ElIcon :size="22">
          <Document />
        </ElIcon>
      </div>
      <span class="min-w-0 truncate text-16px text-[var(--el-text-color-primary)] font-600">
        {{ systemTitle }}
      </span>
    </div>

    <div class="flex shrink-0 items-center gap-8px px-16px pb-12px">
      <ElInput
        v-model="searchKeyword"
        clearable
        class="min-w-0 flex-1"
        placeholder="输入名称来搜索"
      >
        <template #prefix>
          <ElIcon class="text-[var(--el-text-color-placeholder)]">
            <Search />
          </ElIcon>
        </template>
      </ElInput>
      <ElDropdown
        trigger="click"
        placement="bottom-end"
        popper-class="column-page-add-dropdown"
        @command="onAddMenuCommand"
      >
        <ElButton circle class="shrink-0" data-ai="tree.add">
          <ElIcon>
            <Plus />
          </ElIcon>
        </ElButton>
        <template #dropdown>
          <ElDropdownMenu>
            <ElDropdownItem command="add-group" data-ai="tree.add-group">添加分组</ElDropdownItem>
            <ElDropdownItem command="new-form" divided data-ai="tree.new-form">新建表单</ElDropdownItem>
            <ElDropdownItem command="new-flow-form" data-ai="tree.new-flow-form">新建流程表单</ElDropdownItem>
            <ElDropdownItem command="new-aggregate">新建聚合页</ElDropdownItem>
            <ElDropdownItem command="new-dashboard">新建仪表盘</ElDropdownItem>
            <Jdy2AiAppGate need="custom_page"><ElDropdownItem command="new-custom-page" data-pg-menu="root">新建自定义页面</ElDropdownItem></Jdy2AiAppGate>
            <ElDropdownItem disabled divided class="column-page-add-dropdown__hint">
              表单类型创建后不可更改
            </ElDropdownItem>
          </ElDropdownMenu>
        </template>
      </ElDropdown>
    </div>

    <div
      v-loading="treeLoading"
      class="cube-sidebar-tree-wrap column-page__tree-wrap min-h-0 flex-1 overflow-y-auto"
    >
      <ElTree
        ref="treeRef"
        :data="treeData"
        node-key="id"
        :props="{ children: 'children', label: 'name' }"
        :expand-on-click-node="false"
        highlight-current
        :current-node-key="selectedNodeId ?? undefined"
        default-expand-all
        draggable
        :allow-drag="allowDrag"
        :allow-drop="allowDrop"
        :filter-node-method="filterNode"
        class="cube-sidebar-tree column-page__tree"
        @node-click="onNodeClick"
        @node-drop="onNodeDrop"
      >
        <template #default="{ data }">
          <div
            class="column-page__tree-node group min-h-32px w-full flex items-center gap-6px pr-4px"
            :data-ai-column="data.id"
            :data-ai-kind="data.kind"
          >
            <ElIcon class="shrink-0 text-[var(--el-text-color-secondary)]">
              <Folder v-if="data.kind === 'group'" />
              <Promotion v-else-if="data.kind === 'form' && data.formType === 'flow'" />
              <Document v-else-if="data.kind === 'form'" />
              <Connection v-else-if="data.kind === 'aggregate'" />
              <Monitor v-else-if="data.kind === 'custom_page'" />
              <DataAnalysis v-else />
            </ElIcon>
            <span
              :title="data.name"
              class="min-w-0 flex-1 truncate text-14px text-[var(--el-text-color-primary)]"
            >
              {{ data.name }}
            </span>
            <ElDropdown
              class="column-page__row-actions"
              trigger="click"
              @command="(cmd) => onRowCommand(cmd, data)"
            >
              <ElButton
                text
                circle
                class="column-page__row-menu shrink-0 opacity-0 group-hover:opacity-100"
                data-ai="tree.row-menu"
                @click.stop
              >
                <ElIcon class="text-[var(--el-text-color-secondary)]">
                  <Menu />
                </ElIcon>
              </ElButton>
              <template #dropdown>
                <ElDropdownMenu>
                  <template v-if="data.kind === 'group'">
                    <ElDropdownItem command="add-sub-group">添加子分组</ElDropdownItem>
                    <ElDropdownItem command="new-form" data-ai="tree.group.new-form">新建表单</ElDropdownItem>
                    <ElDropdownItem command="new-flow-form" data-ai="tree.group.new-flow-form">新建流程表单</ElDropdownItem>
                    <ElDropdownItem command="new-aggregate">新建聚合页</ElDropdownItem>
                    <ElDropdownItem command="new-dashboard">新建仪表盘</ElDropdownItem>
                    <Jdy2AiAppGate need="custom_page"><ElDropdownItem command="new-custom-page" data-pg-menu="group">新建自定义页面</ElDropdownItem></Jdy2AiAppGate>
                    <ElDropdownItem command="rename" divided>修改名称</ElDropdownItem>
                  </template>
                  <ElDropdownItem v-else command="rename">修改名称</ElDropdownItem>
                  <ElDropdownItem command="delete" data-ai-human="tree.delete" class="text-[var(--el-color-danger)]">
                    删除
                  </ElDropdownItem>
                </ElDropdownMenu>
              </template>
            </ElDropdown>
          </div>
        </template>
      </ElTree>
    </div>
  </aside>
</template>

<style scoped lang="scss">
.column-page__tree-wrap {
  min-width: 0;
  overflow-x: hidden;
}

.column-page__tree-node {
  box-sizing: border-box;
  flex: 1 1 0;
  width: 0;
  min-width: 0;
}

.column-page__row-actions {
  flex: 0 0 auto;
}

.column-page__tree :deep(.el-tree-node__content) {
  min-width: 0;
  overflow: hidden;
}

.column-page__row-menu :deep(.el-button.is-text) {
  padding: 4px;
}
</style>

<style lang="scss">
.column-page-add-dropdown.el-popper {
  min-width: 132px !important;

  .el-dropdown-menu {
    padding: 4px 0;
  }

  .el-dropdown-menu__item {
    padding: 6px 14px;
    font-size: 13px;
    line-height: 1.35;
  }
}
</style>
