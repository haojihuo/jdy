<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { Folder, Grid, Promotion, Search } from '@element-plus/icons-vue';
import {
  type ApprovalFlowStatus,
  type ApprovalFlowVersion,
  fetchApprovalFlowVersions,
} from '@/service/api/approval-flow';
import { formatPlatformUserName, loadPlatformUserNameMap } from '@/service/api/org-user-names';
import { fetchSystemAppList } from '@/service/api/system-app';
import {
  type TreeNode,
  type TreeNodeKind,
  fetchSystemColumnTree,
  isFlowFormNode,
} from '@/service/api/system-column';

import StuckInstances from '@/jdy2/approval/stuck-instances.vue'; // jdy2-p4: stuck import

defineOptions({ name: 'BasicSettingsApprovalFlow' });

const router = useRouter();

/** 审批流设置左侧树节点：cube 系统 / 分组 / 栏目页 */
interface FlowTreeNode {
  /** 唯一 key：`sys-${systemAppId}` 或 `col-${systemAppId}-${columnId}` */
  key: string;
  label: string;
  type: 'system' | 'group' | 'column';
  systemAppId: number;
  /** 所属系统名（选中栏目后右侧展示用） */
  systemName: string;
  /** 栏目主键（type=column 时有值） */
  columnId?: number;
  /** 栏目类型（form/aggregate/dashboard/group） */
  kind?: TreeNodeKind;
  children?: FlowTreeNode[];
}

const treeRef = ref();
const treeData = ref<FlowTreeNode[]>([]);
const loading = ref(false);
const loadError = ref('');
const keyword = ref('');

const selected = ref<FlowTreeNode | null>(null);
const userNameMap = ref<Map<number, string>>(new Map());

const treeProps = { children: 'children', label: 'label' } as const;

/**
 * 递归：后端栏目树 → 左侧树节点。
 *
 * 只有流程表单栏目能配审批流，因此普通表单 / 聚合页 / 仪表盘一律剔除；
 * 分组仅在其下（含子孙）存在流程表单时保留，避免树里堆满点不开的空节点。
 */
function mapColumns(nodes: TreeNode[], systemAppId: number, systemName: string): FlowTreeNode[] {
  const out: FlowTreeNode[] = [];

  for (const n of nodes) {
    if (n.kind === 'group') {
      const children = mapColumns(n.children ?? [], systemAppId, systemName);
      if (children.length > 0) {
        out.push({
          key: `col-${systemAppId}-${n.id}`,
          label: n.name,
          type: 'group',
          systemAppId,
          systemName,
          kind: n.kind,
          children,
        });
      }
    } else if (isFlowFormNode(n)) {
      out.push({
        key: `col-${systemAppId}-${n.id}`,
        label: n.name,
        type: 'column',
        systemAppId,
        systemName,
        columnId: n.column_id,
        kind: n.kind,
      });
    }
  }

  return out;
}

/** 加载全部 cube 系统 + 各自栏目树 */
async function loadTree(): Promise<void> {
  loading.value = true;
  loadError.value = '';
  try {
    const [systems, names] = await Promise.all([fetchSystemAppList(), loadPlatformUserNameMap()]);
    userNameMap.value = names;
    const trees = await Promise.all(
      systems.map((s) => fetchSystemColumnTree(s.id).catch(() => [] as TreeNode[])),
    );
    // 没有流程表单的系统整体隐藏，列表只呈现真正可配审批流的路径
    treeData.value = systems
      .map((s, i) => ({
        key: `sys-${s.id}`,
        label: s.name,
        type: 'system' as const,
        systemAppId: s.id,
        systemName: s.name,
        children: mapColumns(trees[i] ?? [], s.id, s.name),
      }))
      .filter((sys) => sys.children.length > 0);
  } catch (error) {
    loadError.value = error instanceof Error ? error.message : '加载 cube 系统失败';
    treeData.value = [];
  } finally {
    loading.value = false;
  }
}

/** 节点图标 */
function nodeIcon(node: FlowTreeNode) {
  if (node.type === 'system') return Grid;
  if (node.type === 'group') return Folder;
  return Promotion;
}

/** 树里只可能出现流程表单栏目，类型标签固定 */
const COLUMN_KIND_LABEL = '流程表单';

function onNodeClick(node: FlowTreeNode): void {
  // 只有栏目页（叶子）可选中查看审批流配置；系统 / 分组仅用于展开
  if (node.type !== 'column') return;
  selected.value = node;
}

/** 搜索过滤（本地，over 已加载节点） */
function filterNode(value: string, data: Record<string, unknown>): boolean {
  if (!value) return true;
  return String(data.label ?? '').includes(value);
}

watch(keyword, (val) => {
  treeRef.value?.filter(val);
});

const selectedKindLabel = computed(() =>
  selected.value?.type === 'column' ? COLUMN_KIND_LABEL : '',
);

/* ---------------- 右侧：该栏目的审批流配置概要（取自后端） ---------------- */
const flowVersions = ref<ApprovalFlowVersion[]>([]);
const flowLoading = ref(false);

/** 概要以启用中版本为准；无启用版本时取最新版本 */
const summaryVersion = computed(
  () => flowVersions.value.find((v) => v.status === 'active') ?? flowVersions.value[0] ?? null,
);

const STATUS_TEXT: Record<ApprovalFlowStatus, string> = {
  active: '已启用',
  draft: '设计中',
  history: '历史',
};

const statusText = computed(() =>
  summaryVersion.value ? STATUS_TEXT[summaryVersion.value.status] : '未配置',
);
const statusTagType = computed<'success' | 'warning' | 'info'>(() => {
  const s = summaryVersion.value?.status;
  if (s === 'active') return 'success';
  if (s === 'draft') return 'warning';
  return 'info';
});

const detailRows = computed(() => {
  const v = summaryVersion.value;
  const dash = (x: unknown) => (x === null || x === undefined || x === '' ? '—' : String(x));

  return [
    { label: '配置状态', value: statusText.value, kind: 'status' as const },
    { label: '流程节点数', value: v ? String(v.node_count) : '—' },
    { label: '当前版本', value: v ? `V${v.version}` : '—' },
    { label: '最近保存时间', value: dash(v?.updated_at) },
    {
      label: '发布人',
      value: v?.published_by ? formatPlatformUserName(userNameMap.value, v.published_by) : '—',
    },
    { label: '发布时间', value: dash(v?.published_at) },
  ];
});

/** 选中栏目变化时拉取该栏目的审批流版本 */
watch(selected, async (node) => {
  flowVersions.value = [];
  if (!node?.systemAppId || !node.columnId) return;
  flowLoading.value = true;
  try {
    flowVersions.value = await fetchApprovalFlowVersions(node.systemAppId, node.columnId);
  } catch {
    // 未配置或接口不可用时保持空态，不打断栏目浏览
    flowVersions.value = [];
  } finally {
    flowLoading.value = false;
  }
});

function onConfigFlow(): void {
  if (!selected.value) return;
  router.push({
    path: '/basic-settings/approval-flow-designer',
    query: {
      systemAppId: String(selected.value.systemAppId),
      columnId: String(selected.value.columnId ?? ''),
      name: selected.value.label,
    },
  });
}

onMounted(loadTree);
</script>

<template>
  <div class="approval-flow-page flex flex-col gap-12px p-12px">
    <header class="approval-flow-page__head">
      <h2 class="m-0 text-20px text-[var(--el-text-color-primary)] font-700">流转设置</h2>
      <p class="m-0 mt-4px text-13px text-[var(--el-text-color-secondary)]">
        仅流程表单栏目可配置流转（审批、告知确认、下发办理），一个栏目只保留一套配置。普通表单请在 CUBE
        系统设置中新建流程表单。
      </p>
    </header>

    <div class="approval-flow-page__body min-h-0 flex flex-1 gap-12px">
      <!-- 左：cube 系统栏目树 -->
      <aside
        class="approval-flow-page__sidebar w-300px flex flex-col shrink-0 overflow-hidden b-1 b-[var(--el-border-color-light)] rd-8px b-solid bg-[var(--el-bg-color)]"
      >
        <div class="shrink-0 px-16px pb-8px pt-16px">
          <p class="m-0 mb-12px text-15px text-[var(--el-text-color-primary)] font-600">
            系统栏目树
          </p>
          <ElInput v-model="keyword" clearable placeholder="搜索系统 / 分组 / 流程表单">
            <template #prefix>
              <ElIcon><Search /></ElIcon>
            </template>
          </ElInput>
        </div>

        <div class="min-h-0 flex-1 overflow-auto px-8px pb-16px">
          <p class="m-0 px-8px py-6px text-12px text-[var(--el-text-color-secondary)] font-600">
            <!-- jdy2-audit: Z-179 CUBE 与菜单写法统一 -->CUBE 系统
          </p>

          <ElSkeleton v-if="loading" :rows="6" animated class="px-8px pt-8px" />

          <ElAlert
            v-else-if="loadError"
            type="error"
            :closable="false"
            :title="loadError"
            class="mx-8px"
          />

          <ElEmpty
            v-else-if="!treeData.length"
            description="暂无流程表单栏目，请先在 CUBE 系统设置中新建流程表单"
            :image-size="80"
          />

          <ElTree
            v-else
            ref="treeRef"
            data-ai="approval.tree"
            :data="treeData"
            :props="treeProps"
            node-key="key"
            highlight-current
            :expand-on-click-node="true"
            :filter-node-method="filterNode"
            @node-click="onNodeClick"
          >
            <template #default="{ data }">
              <span class="flow-tree-node flex items-center gap-6px"
                :data-ai-tree="(data as FlowTreeNode).key"
                :data-ai-leaf="(data as FlowTreeNode).type === 'column' || undefined"
              >
                <ElIcon class="shrink-0 text-[var(--el-text-color-secondary)]">
                  <component :is="nodeIcon(data as FlowTreeNode)" />
                </ElIcon>
                <span class="truncate">{{ (data as FlowTreeNode).label }}</span>
              </span>
            </template>
          </ElTree>
        </div>
      </aside>

      <!-- 右：选中栏目审批流配置 -->
      <section
        class="approval-flow-page__detail min-h-0 min-w-0 flex-1 overflow-auto b-1 b-[var(--el-border-color-light)] rd-8px b-solid bg-[var(--el-bg-color)] p-24px"
      >
        <ElEmpty
          v-if="!selected"
          description="请从左侧选择一个流程表单栏目，查看并配置流转"
          :image-size="120"
        />

        <template v-else>
          <div class="flex items-start justify-between gap-16px">
            <div class="min-w-0">
              <h3 class="m-0 text-22px text-[var(--el-text-color-primary)] font-700 leading-tight">
                {{ selected.systemName }} / {{ selected.label }}
              </h3>
              <p class="m-0 mt-6px text-13px text-[var(--el-text-color-secondary)]">
                <!-- jdy2-audit: Z-179 CUBE 与菜单写法统一 -->CUBE 系统
                <template v-if="selectedKindLabel">· {{ selectedKindLabel }}</template>
              </p>
            </div>
            <div class="flex shrink-0 gap-12px">
              <ElButton type="primary" data-ai="approval.configure" :data-ai-column="selected.columnId" @click="onConfigFlow">配置流程</ElButton>
            </div>
          </div>

          <ElDivider class="my-20px" />

          <StuckInstances
            :key="selected.key"
            :system-id="selected.systemAppId"
            :column-id="selected.columnId ?? 0"
            :user-names="userNameMap"
          />

          <div class="approval-flow-page__rows flex flex-col gap-12px">
            <div
              v-for="row in detailRows"
              :key="row.label"
              class="flow-detail-row flex items-center gap-16px rd-8px bg-[var(--el-fill-color-light)] px-20px py-16px"
            >
              <span class="w-120px shrink-0 text-14px text-[var(--el-text-color-secondary)]">
                {{ row.label }}
              </span>
              <ElTag v-if="row.kind === 'status'" :type="statusTagType" effect="light">
                {{ row.value }}
              </ElTag>
              <span v-else class="text-14px text-[var(--el-text-color-primary)] font-600">
                {{ row.value }}
              </span>
            </div>
          </div>
        </template>
      </section>
    </div>
  </div>
</template>

<style scoped lang="scss">
.approval-flow-page {
  height: 100%;
}

.flow-tree-node {
  min-width: 0;
  font-size: 14px;
}

:deep(.el-tree-node__content) {
  height: 34px;
}
</style>
