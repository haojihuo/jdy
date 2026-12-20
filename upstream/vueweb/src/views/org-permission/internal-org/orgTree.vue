<script setup lang="ts">
import { ref, watch } from 'vue';
import { Delete, Edit, MoreFilled, Plus, Search } from '@element-plus/icons-vue';

defineOptions({ name: 'InternalOrgTree' });

interface OrgTreeNode {
  id: string;
  parentId?: string;
  name: string;
  count?: number;
  sortOrder?: number;
  children?: OrgTreeNode[];
}

defineProps<{
  orgTreeData: OrgTreeNode[];
  selectedOrgId: string;
  treeLoading: boolean;
  sidebarWidth: number;
  isResizing: boolean;
  isRootOrgNode: (node: OrgTreeNode) => boolean;
  getOrgMemberCount: (nodeId: string) => number;
  filterOrgTreeNode: (value: string, data: Record<string, unknown>, node: unknown) => boolean;
}>();

const emit = defineEmits<{
  'tree-node-click': [node: OrgTreeNode];
  'node-expand': [node: OrgTreeNode];
  'node-collapse': [node: OrgTreeNode];
  'open-search': [];
  'search-blur': [];
  resizeStart: [event: MouseEvent];
  createOrg: [parentId: string];
  editOrg: [node: OrgTreeNode];
  deleteOrg: [node: OrgTreeNode];
  more: [command: string];
}>();

const treeRef = defineModel<unknown>('treeRef', { required: true });
const searchInputRef = defineModel<unknown>('searchInputRef', { required: true });
const searchKeyword = defineModel<string>('searchKeyword', { required: true });
const searchActive = defineModel<boolean>('searchActive', { required: true });

const localTreeRef = ref();
const localSearchInputRef = ref();

watch(
  localTreeRef,
  (value) => {
    treeRef.value = value;
  },
  { immediate: true },
);

watch(
  localSearchInputRef,
  (value) => {
    searchInputRef.value = value;
  },
  { immediate: true },
);
</script>

<template>
  <aside class="org-sidebar" :style="{ width: `${sidebarWidth}px` }">
    <div class="org-sidebar-header">
      <h3 class="org-sidebar-title">组织架构</h3>
      <div class="org-sidebar-actions">
        <div class="org-sidebar-search" :class="{ 'is-active': searchActive }">
          <ElInput
            v-show="searchActive"
            ref="localSearchInputRef"
            v-model="searchKeyword"
            clearable
            class="org-sidebar-search__input"
            placeholder="搜索组织"
            @blur="emit('search-blur')"
          />
          <ElButton
            v-show="!searchActive"
            class="org-sidebar-search__trigger org-sidebar-action-btn"
            text
            :icon="Search"
            aria-label="搜索组织"
            @mouseenter="emit('open-search')"
            @click="emit('open-search')"
          />
        </div>
        <ElDropdown trigger="click" @command="(command) => emit('more', String(command))">
          <ElButton class="org-sidebar-action-btn" text :icon="MoreFilled" aria-label="更多操作" />
          <template #dropdown>
            <ElDropdownMenu>
              <ElDropdownItem command="expand">展开全部</ElDropdownItem>
              <ElDropdownItem command="collapse">收起全部</ElDropdownItem>
              <ElDropdownItem command="refresh">刷新组织树</ElDropdownItem>
            </ElDropdownMenu>
          </template>
        </ElDropdown>
      </div>
    </div>

    <div v-loading="treeLoading" class="org-tree-wrap">
      <ElTree
        ref="localTreeRef"
        :data="orgTreeData"
        node-key="id"
        :indent="18"
        :props="{ children: 'children', label: 'name' }"
        highlight-current
        :current-node-key="selectedOrgId"
        :expand-on-click-node="false"
        :filter-node-method="filterOrgTreeNode"
        class="org-tree"
        @node-click="(data) => emit('tree-node-click', data as OrgTreeNode)"
        @node-expand="(data) => emit('node-expand', data as OrgTreeNode)"
        @node-collapse="(data) => emit('node-collapse', data as OrgTreeNode)"
      >
        <template #default="{ node, data }">
          <div class="org-tree-node">
            <div class="org-tree-node-left">
              <SvgIcon v-if="node.level === 1" local-icon="company" class="org-tree-icon company" />
              <SvgIcon
                v-else-if="node.level === 2"
                local-icon="folder"
                class="org-tree-icon dept"
              />
              <span v-else class="org-tree-icon child" aria-hidden="true" />

              <span class="org-tree-label" :title="data.name">{{ data.name }}</span>
              <span v-if="node.level > 1" class="org-tree-count">
                (
                <span class="org-tree-count-num">{{ getOrgMemberCount(data.id) }}</span>
                )
              </span>
            </div>

            <div class="org-tree-node-actions">
              <button
                type="button"
                class="org-tree-node-action-btn"
                aria-label="编辑组织"
                @click.stop="emit('editOrg', data)"
              >
                <ElIcon :size="14"><Edit /></ElIcon>
              </button>
              <button
                type="button"
                class="org-tree-node-action-btn"
                aria-label="新增子组织"
                @click.stop="emit('createOrg', data.id)"
              >
                <ElIcon :size="14"><Plus /></ElIcon>
              </button>
              <button
                v-if="!isRootOrgNode(data)"
                type="button"
                class="org-tree-node-action-btn org-tree-node-action-btn--danger"
                aria-label="删除组织"
                @click.stop="emit('deleteOrg', data)"
              >
                <ElIcon :size="14"><Delete /></ElIcon>
              </button>
            </div>
          </div>
        </template>
      </ElTree>
    </div>
  </aside>

  <div
    class="org-sidebar-resizer"
    :class="{ 'is-resizing': isResizing }"
    @mousedown="emit('resizeStart', $event)"
  >
    <SvgIcon local-icon="sidebar-resize-grip" class="org-sidebar-resizer__grip" />
  </div>
</template>

<style scoped lang="scss">
.org-sidebar {
  position: relative;
  display: flex;
  height: 100%;
  flex-shrink: 0;
  flex-direction: column;
  overflow: hidden;
  border: 1px solid var(--el-border-color-lighter);
  border-right: 1px solid #eef0f5;
  border-radius: 8px;
  background: #fff;
}

.org-sidebar-header {
  display: flex;
  height: 48px;
  flex-shrink: 0;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 0 14px 0 16px;
  border-bottom: 1px solid #f0f2f5;
}

.org-sidebar-title {
  margin: 0;
  flex-shrink: 0;
  font-size: 15px;
  font-weight: 600;
  color: #1f2937;
}

.org-sidebar-actions {
  display: flex;
  min-width: 0;
  flex: 1;
  align-items: center;
  justify-content: flex-end;
  gap: 6px;
}

.org-sidebar-search {
  position: relative;
  width: 24px;
  height: 28px;
  flex-shrink: 0;
  transition: width 0.25s cubic-bezier(0.4, 0, 0.2, 1);

  &.is-active {
    width: 132px;
  }

  &__trigger {
    position: absolute;
    top: 50%;
    right: 0;
    transform: translateY(-50%);
  }

  &__input {
    position: absolute;
    top: 0;
    right: 0;
    width: 132px;

    :deep(.el-input__wrapper) {
      height: 28px;
      min-height: 28px;
      padding-top: 0;
      padding-bottom: 0;
      box-shadow: 0 0 0 1px var(--el-border-color) inset;
    }

    :deep(.el-input__inner) {
      height: 26px;
      line-height: 26px;
      font-size: 12px;
    }
  }
}

.org-sidebar-action-btn {
  width: 24px;
  height: 24px;
  padding: 0;
  border-radius: 6px;
  color: #64748b;

  &:hover {
    background: #f5f7fb;
    color: #1677ff;
  }
}

.org-tree-wrap {
  height: calc(100% - 48px);
  padding: 12px 10px;
  overflow: auto;
}

.org-tree {
  background: transparent;
  color: #334155;
  font-size: 13px;

  :deep(.el-tree-node__content) {
    height: 34px;
    border-radius: 6px;
    padding-right: 8px;
  }

  :deep(.el-tree-node__content:hover) {
    background: #f5f7fb;
  }

  :deep(.el-tree-node.is-current > .el-tree-node__content) {
    background: #edf4ff;
    color: #1677ff;
    font-weight: 600;

    .org-tree-label,
    .org-tree-count,
    .org-tree-count-num,
    .org-tree-icon {
      color: #1677ff;
    }

    .org-tree-icon.child {
      background: #1677ff;
    }
  }

  :deep(.el-tree-node__expand-icon) {
    font-size: 12px;
    color: #64748b;
  }

  :deep(.el-tree-node__expand-icon.is-leaf) {
    color: transparent;
  }
}

.org-tree-node {
  display: flex;
  width: 100%;
  min-width: 0;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}

.org-tree-node-left {
  display: flex;
  min-width: 0;
  flex: 1;
  align-items: center;
  gap: 6px;
}

.org-tree-node-actions {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  gap: 2px;
  opacity: 0;
  transition: all 0.2s;
}

.org-tree :deep(.el-tree-node__content:hover) .org-tree-node-actions,
.org-tree :deep(.el-tree-node.is-current > .el-tree-node__content) .org-tree-node-actions {
  opacity: 1;
}

.org-tree-node-action-btn {
  display: inline-flex;
  width: 22px;
  height: 22px;
  align-items: center;
  justify-content: center;
  padding: 0;
  border: none;
  border-radius: 4px;
  color: #64748b;
  background: transparent;
  cursor: pointer;
  transition: all 0.2s;

  &:hover {
    color: #1677ff;
    background: #f0f5ff;
  }

  &--danger:hover {
    color: #f56c6c;
    background: #fef0f0;
  }
}

.org-tree-icon {
  flex-shrink: 0;
  font-size: 15px;
  color: #64748b;

  &.company {
    color: #1677ff;
  }

  &.dept {
    font-size: 16px;
    color: #64748b;
  }

  &.child {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: #64748b;
  }
}

.org-tree-label {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.org-tree-count {
  flex-shrink: 0;
  margin-left: 2px;
  font-size: 12px;
  color: #94a3b8;
}

.org-tree-count-num {
  color: #94a3b8;
}

.org-sidebar-resizer {
  position: relative;
  display: flex;
  flex-shrink: 0;
  width: 10px;
  align-items: center;
  justify-content: center;
  cursor: col-resize;
  background: transparent;

  &::after {
    content: '';
    position: absolute;
    top: 0;
    left: 50%;
    width: 1px;
    height: 100%;
    background: transparent;
    transform: translateX(-50%);
    transition: background 0.15s ease;
  }

  &:hover,
  &.is-resizing {
    background: rgb(22 119 255 / 6%);
  }

  &:hover::after,
  &.is-resizing::after {
    background: #1677ff;
  }

  :deep(.org-sidebar-resizer__grip) {
    position: relative;
    z-index: 1;
    display: block;
    width: 10px !important;
    height: 24px !important;
    flex-shrink: 0;
    color: #c0c4cc;
    opacity: 0.45;
    pointer-events: none;
    shape-rendering: geometricPrecision;
    transition:
      opacity 0.15s ease,
      color 0.15s ease;
  }

  &:hover :deep(.org-sidebar-resizer__grip),
  &.is-resizing :deep(.org-sidebar-resizer__grip) {
    color: #1677ff;
    opacity: 1;
  }
}

@media (max-width: 768px) {
  .org-sidebar {
    width: 100% !important;
    max-height: 320px;
    border-right: none;
    border-bottom: 1px solid #eef0f5;
  }

  .org-sidebar-resizer {
    display: none;
  }

  .org-tree-wrap {
    height: calc(320px - 48px);
  }
}
</style>
