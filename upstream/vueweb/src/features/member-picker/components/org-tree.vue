<script setup lang="ts">
import { nextTick, ref, watch } from 'vue';
import type { ElInput, ElTree } from 'element-plus';
import { MoreFilled, Search } from '@element-plus/icons-vue';

defineOptions({ name: 'MemberPickerOrgTree' });

export interface OrgNode {
  id: string;
  name: string;
  children?: OrgNode[];
}

const props = defineProps<{
  /** 组织树数据 */
  data: OrgNode[];
  /** 当前选中组织 ID（v-model） */
  selectedOrgId: string;
}>();

const emit = defineEmits<{
  'update:selectedOrgId': [orgId: string];
  select: [node: OrgNode];
}>();

const orgTreeRef = ref<InstanceType<typeof ElTree>>();
const orgTreeSearchKeyword = ref('');
const orgTreeSearchActive = ref(false);
const orgTreeSearchInputRef = ref<InstanceType<typeof ElInput>>();

function filterOrgNode(value: string, data: Record<string, unknown>) {
  if (!value) return true;
  return String(data.name ?? '')
    .toLowerCase()
    .includes(value.toLowerCase());
}

function handleOrgTreeSearch() {
  orgTreeRef.value?.filter(orgTreeSearchKeyword.value.trim());
}

function openOrgTreeSearch() {
  orgTreeSearchActive.value = true;
  nextTick(() => {
    orgTreeSearchInputRef.value?.focus();
  });
}

function closeOrgTreeSearchIfIdle() {
  if (!orgTreeSearchKeyword.value.trim()) {
    orgTreeSearchActive.value = false;
  }
}

function handleOrgSearchBlur() {
  window.setTimeout(() => {
    closeOrgTreeSearchIfIdle();
  }, 150);
}

watch(orgTreeSearchKeyword, () => {
  handleOrgTreeSearch();
  if (orgTreeSearchKeyword.value.trim()) {
    expandAllOrg();
  }
});

watch(
  () => props.selectedOrgId,
  (orgId) => {
    if (!orgId) {
      orgTreeRef.value?.setCurrentKey(undefined);
      return;
    }
    orgTreeRef.value?.setCurrentKey(orgId);
  },
  { immediate: true },
);

function onOrgNodeClick(data: OrgNode) {
  emit('update:selectedOrgId', data.id);
  emit('select', data);
}

function expandAllOrg() {
  const nodes = orgTreeRef.value?.store?.nodesMap;
  if (!nodes) return;
  Object.values(nodes).forEach((node: { expand: () => void }) => node.expand());
}

function collapseAllOrg() {
  const nodes = orgTreeRef.value?.store?.nodesMap;
  if (!nodes) return;
  Object.values(nodes).forEach((node: { collapse: () => void }) => node.collapse());
}
</script>

<template>
  <aside class="member-picker__org">
    <div class="member-picker__org-header">
      <span class="member-picker__org-title">组织架构</span>
      <div class="org-sidebar-actions">
        <div class="org-sidebar-search" :class="{ 'is-active': orgTreeSearchActive }">
          <ElInput
            v-show="orgTreeSearchActive"
            ref="orgTreeSearchInputRef"
            v-model="orgTreeSearchKeyword"
            clearable
            class="org-sidebar-search__input"
            placeholder="搜索组织"
            @blur="handleOrgSearchBlur"
          />
          <ElButton
            v-show="!orgTreeSearchActive"
            class="org-sidebar-search__trigger org-sidebar-action-btn"
            text
            :icon="Search"
            aria-label="搜索组织"
            @mouseenter="openOrgTreeSearch"
            @click="openOrgTreeSearch"
          />
        </div>
        <ElDropdown trigger="click">
          <ElButton class="org-sidebar-action-btn" text :icon="MoreFilled" aria-label="更多操作" />
          <template #dropdown>
            <ElDropdownMenu>
              <ElDropdownItem @click="expandAllOrg">展开全部</ElDropdownItem>
              <ElDropdownItem @click="collapseAllOrg">收起全部</ElDropdownItem>
            </ElDropdownMenu>
          </template>
        </ElDropdown>
      </div>
    </div>

    <div class="member-picker__org-body">
      <ElTree
        ref="orgTreeRef"
        :data="data"
        node-key="id"
        :indent="18"
        :props="{ children: 'children', label: 'name' }"
        highlight-current
        :current-node-key="selectedOrgId || undefined"
        :expand-on-click-node="false"
        :filter-node-method="filterOrgNode"
        default-expand-all
        class="member-picker__org-tree"
        @node-click="onOrgNodeClick"
      >
        <template #default="{ node, data: nodeData }">
          <span
            class="member-picker__org-label"
            :class="{
              'is-root': node.level === 1,
              'is-current': nodeData.id === selectedOrgId,
            }"
            :title="nodeData.name"
          >
            {{ nodeData.name }}
          </span>
        </template>
      </ElTree>
    </div>
  </aside>
</template>

<style scoped lang="scss">
.member-picker__org {
  display: flex;
  width: 260px;
  flex-shrink: 0;
  flex-direction: column;
  border-right: 1px solid var(--mp-border, #eef0f3);
  background: #fff;
  font-family: inherit;
}

.member-picker__org-header {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: space-between;
  height: 44px;
  padding: 0 12px;
  border-bottom: 1px solid var(--mp-border, #eef0f3);
}

.member-picker__org-title {
  font-size: var(--mp-text-body, 13px);
  font-weight: var(--mp-text-weight-semibold, 600);
  color: var(--mp-text-primary, #1f2329);
  letter-spacing: -0.01em;
}

.org-sidebar-actions {
  display: flex;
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
      box-shadow: 0 0 0 1px var(--mp-border, #eef0f3) inset;
    }

    :deep(.el-input__inner) {
      height: 26px;
      line-height: 26px;
      font-family: inherit;
      font-size: var(--mp-text-sm, 12px);
      color: var(--mp-text-regular, #373c43);
    }
  }
}

.org-sidebar-action-btn {
  width: 24px;
  height: 24px;
  padding: 0;
  border-radius: 6px;
  color: var(--mp-text-secondary, #646a73);

  &:hover {
    background: var(--mp-bg-hover, #f5f6f7);
    color: var(--mp-primary, #3370ff);
  }
}

.member-picker__org-body {
  flex: 1;
  min-height: 0;
  padding: 8px 6px;
  overflow: auto;
}

.member-picker__org-tree {
  background: transparent;
  font-size: var(--mp-text-body, 13px);
  color: var(--mp-text-regular, #373c43);

  :deep(.el-tree-node__content) {
    height: 32px;
    border-radius: 6px;
    color: var(--mp-text-regular, #373c43);

    &:hover {
      background: var(--mp-bg-hover, #f5f6f7);
    }
  }

  :deep(.el-tree-node.is-current > .el-tree-node__content) {
    background: var(--mp-bg-tree-selected, #f5f8ff);
    color: var(--mp-tree-text-selected, #3370ff);
    font-weight: var(--mp-text-weight-medium, 500);
  }

  :deep(.el-tree-node.is-current > .el-tree-node__content:hover) {
    background: var(--mp-bg-tree-selected, #f5f8ff);
  }
}

.member-picker__org-label {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: inherit;

  &.is-root {
    font-weight: var(--mp-text-weight-medium, 500);
    color: var(--mp-text-primary, #1f2329);
  }

  &.is-current {
    color: var(--mp-tree-text-selected, #3370ff);
    font-weight: var(--mp-text-weight-medium, 500);
  }
}
</style>
