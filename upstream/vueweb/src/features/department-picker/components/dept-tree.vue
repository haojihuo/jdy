<script setup lang="ts">
import { nextTick, ref, watch } from 'vue';
import type { ElInput, ElTree } from 'element-plus';
import { Search } from '@element-plus/icons-vue';
import type { PickerDepartmentNode } from '../types';

defineOptions({ name: 'DepartmentPickerTree' });

const props = defineProps<{
  data: PickerDepartmentNode[];
  keyword: string;
  multiple: boolean;
  isSelected: (id: string) => boolean;
  isNodeDisabled: (node: PickerDepartmentNode) => boolean;
  conditionMode?: boolean;
  showUnfilled?: boolean;
  showIncludeSubDepts?: boolean;
  includeEmpty?: boolean;
  includeSubDepts?: boolean;
  isAllSelected?: boolean;
  notice?: string;
}>();

const emit = defineEmits<{
  'update:keyword': [value: string];
  'update:includeEmpty': [value: boolean];
  'update:includeSubDepts': [value: boolean];
  toggle: [id: string, checked: boolean];
  selectAll: [checked: boolean];
}>();

const treeRef = ref<InstanceType<typeof ElTree>>();
const searchInputRef = ref<InstanceType<typeof ElInput>>();

function filterNode(value: string, data: Record<string, unknown>) {
  const tokens = String(value || '')
    .trim()
    .toLowerCase()
    .split(/\s+/)
    .filter(Boolean);
  if (!tokens.length) return true;
  const name = String(data.name ?? '').toLowerCase();
  return tokens.every((token) => name.includes(token));
}

watch(
  () => props.keyword,
  (value) => {
    treeRef.value?.filter(value.trim());
    if (value.trim()) expandAll();
  },
);

function expandAll() {
  const nodes = treeRef.value?.store?.nodesMap;
  if (!nodes) return;
  Object.values(nodes).forEach((node: { expand: () => void }) => node.expand());
}

function onNodeClick(data: PickerDepartmentNode) {
  if (props.isNodeDisabled(data)) return;
  const checked = !props.isSelected(data.id);
  emit('toggle', data.id, checked);
}

function onCheckChange(data: PickerDepartmentNode, checked: boolean) {
  if (props.isNodeDisabled(data)) return;
  emit('toggle', data.id, checked);
}

function focusSearch() {
  nextTick(() => searchInputRef.value?.focus());
}

defineExpose({ focusSearch, expandAll });
</script>

<template>
  <section class="department-picker__tree-panel">
    <div class="department-picker__toolbar">
      <ElInput
        ref="searchInputRef"
        :model-value="keyword"
        clearable
        :prefix-icon="Search"
        :placeholder="
          conditionMode ? (multiple ? '搜索 (多个关键词用空格隔开)' : '搜索') : '搜索部门'
        "
        class="department-picker__search"
        @update:model-value="emit('update:keyword', String($event || ''))"
      />
    </div>

    <div v-if="conditionMode && (multiple || showUnfilled)" class="department-picker__extras">
      <ElCheckbox
        v-if="multiple"
        :model-value="Boolean(isAllSelected)"
        @update:model-value="emit('selectAll', Boolean($event))"
      >
        全选
      </ElCheckbox>
      <ElCheckbox
        v-if="showUnfilled"
        :model-value="Boolean(includeEmpty)"
        @update:model-value="emit('update:includeEmpty', Boolean($event))"
      >
        未填写
      </ElCheckbox>
    </div>

    <p v-if="notice" class="department-picker__notice">{{ notice }}</p>

    <div class="department-picker__tree-wrap">
      <div v-if="conditionMode" class="department-picker__org-head">
        <span>内部组织</span>
        <ElCheckbox
          v-if="showIncludeSubDepts"
          :model-value="Boolean(includeSubDepts)"
          @update:model-value="emit('update:includeSubDepts', Boolean($event))"
        >
          动态包含下级部门
        </ElCheckbox>
      </div>
      <ElTree
        v-if="data.length"
        ref="treeRef"
        :data="data"
        node-key="id"
        default-expand-all
        highlight-current
        :expand-on-click-node="false"
        :filter-node-method="filterNode"
        :props="{ label: 'name', children: 'children', disabled: 'disabled' }"
        class="department-picker__tree"
        @node-click="onNodeClick"
      >
        <template #default="{ data: node }">
          <div
            class="department-picker__tree-node"
            :class="{
              'is-selected': isSelected(node.id),
              'is-disabled': isNodeDisabled(node),
            }"
          >
            <ElCheckbox
              v-if="multiple"
              :model-value="isSelected(node.id)"
              :disabled="isNodeDisabled(node)"
              @click.stop
              @update:model-value="onCheckChange(node, Boolean($event))"
            />
            <span
              v-else
              class="department-picker__radio"
              :class="{ 'is-checked': isSelected(node.id) }"
            />
            <span class="department-picker__tree-label">{{ node.name }}</span>
          </div>
        </template>
      </ElTree>
      <ElEmpty v-else description="暂无可选部门" />
    </div>
  </section>
</template>

<style scoped lang="scss">
.department-picker__tree-panel {
  display: flex;
  flex-direction: column;
  flex: 1;
  min-width: 0;
  border-right: 1px solid var(--dp-border);
}

.department-picker__toolbar {
  padding: 12px 14px;
  border-bottom: 1px solid var(--dp-border);
}

.department-picker__search {
  width: 100%;
}

.department-picker__extras {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 12px;
  padding: 8px 14px;
  border-bottom: 1px solid var(--dp-border);
}

.department-picker__org-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 4px 4px 10px;
  font-size: var(--dp-text-sm);
  color: var(--dp-text-secondary);
}

.department-picker__notice {
  margin: 0;
  padding: 8px 14px 0;
  font-size: var(--dp-text-sm);
  line-height: 1.5;
  color: var(--el-color-warning, #e6a23c);
}

.department-picker__tree-wrap {
  flex: 1;
  overflow: auto;
  padding: 8px 10px 12px;
}

.department-picker__tree {
  background: transparent;
}

.department-picker__tree-node {
  display: flex;
  align-items: center;
  gap: 8px;
  width: 100%;
  min-width: 0;
  padding-right: 8px;
}

.department-picker__tree-node.is-disabled {
  opacity: 0.45;
  cursor: not-allowed;
}

.department-picker__tree-label {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: var(--dp-text-body);
  color: var(--dp-text-primary);
}

.department-picker__radio {
  flex-shrink: 0;
  width: 14px;
  height: 14px;
  border: 1px solid #c0c4cc;
  border-radius: 50%;
  box-sizing: border-box;
}

.department-picker__radio.is-checked {
  border-color: var(--dp-primary);
  background: radial-gradient(circle, var(--dp-primary) 45%, transparent 48%);
}
</style>
