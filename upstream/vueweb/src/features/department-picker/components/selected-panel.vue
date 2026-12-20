<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import type { ElInput } from 'element-plus';
import { Close, Search } from '@element-plus/icons-vue';
import type { PickerDepartment } from '../types';

defineOptions({ name: 'DepartmentPickerSelectedPanel' });

const props = defineProps<{
  departments: PickerDepartment[];
  includeSubDepts?: boolean;
}>();

function displayName(name: string): string {
  if (!props.includeSubDepts) return name;
  return name.endsWith('及下级部门') ? name : `${name}及下级部门`;
}

const emit = defineEmits<{
  remove: [id: string];
  clear: [];
}>();

const searchKeyword = ref('');
const searchActive = ref(false);
const searchInputRef = ref<InstanceType<typeof ElInput>>();

const filteredDepartments = computed(() => {
  const keyword = searchKeyword.value.trim().toLowerCase();
  if (!keyword) return props.departments;
  return props.departments.filter(
    (dept) =>
      dept.name.toLowerCase().includes(keyword) ||
      String(dept.path || '')
        .toLowerCase()
        .includes(keyword),
  );
});

function openSearch() {
  searchActive.value = true;
  nextTick(() => searchInputRef.value?.focus());
}

function closeSearchIfIdle() {
  if (!searchKeyword.value.trim()) searchActive.value = false;
}

function handleSearchBlur() {
  window.setTimeout(() => closeSearchIfIdle(), 150);
}
</script>

<template>
  <aside class="department-picker__selected">
    <div class="department-picker__selected-header">
      <span class="department-picker__selected-title">已选部门（{{ departments.length }}）</span>
      <div class="selected-panel-actions">
        <div class="dept-sidebar-search" :class="{ 'is-active': searchActive }">
          <ElInput
            v-show="searchActive"
            ref="searchInputRef"
            v-model="searchKeyword"
            clearable
            class="dept-sidebar-search__input"
            placeholder="搜索已选"
            @blur="handleSearchBlur"
          />
          <ElButton
            v-show="!searchActive"
            class="dept-sidebar-search__trigger"
            text
            :icon="Search"
            aria-label="搜索已选部门"
            @mouseenter="openSearch"
            @click="openSearch"
          />
        </div>
        <button
          type="button"
          class="department-picker__clear-btn"
          :disabled="!departments.length"
          @click="emit('clear')"
        >
          清空
        </button>
      </div>
    </div>

    <ul v-if="filteredDepartments.length" class="department-picker__selected-list">
      <li
        v-for="dept in filteredDepartments"
        :key="dept.id"
        class="department-picker__selected-item"
      >
        <div class="department-picker__dept">
          <div class="department-picker__dept-name">{{ displayName(dept.name) }}</div>
          <div v-if="dept.path" class="department-picker__dept-path">{{ dept.path }}</div>
        </div>
        <button
          type="button"
          class="department-picker__remove-btn"
          aria-label="移除"
          @click="emit('remove', dept.id)"
        >
          <ElIcon :size="12"><Close /></ElIcon>
        </button>
      </li>
    </ul>

    <div v-else-if="departments.length" class="department-picker__empty">暂无匹配部门</div>
    <div v-else class="department-picker__empty">暂未选择部门</div>
  </aside>
</template>

<style scoped lang="scss">
.department-picker__selected {
  display: flex;
  flex-direction: column;
  width: 280px;
  flex-shrink: 0;
  background: #fff;
}

.department-picker__selected-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  min-height: 48px;
  padding: 0 12px;
  border-bottom: 1px solid var(--dp-border);
}

.department-picker__selected-title {
  font-size: var(--dp-text-body);
  font-weight: var(--dp-text-weight-semibold);
  color: var(--dp-text-primary);
}

.selected-panel-actions {
  display: flex;
  align-items: center;
  gap: 4px;
}

.dept-sidebar-search {
  display: flex;
  align-items: center;
}

.dept-sidebar-search.is-active .dept-sidebar-search__input {
  width: 120px;
}

.department-picker__clear-btn {
  border: none;
  background: transparent;
  color: var(--dp-text-secondary);
  font-size: var(--dp-text-sm);
  cursor: pointer;
}

.department-picker__clear-btn:disabled {
  opacity: 0.4;
  cursor: not-allowed;
}

.department-picker__selected-list {
  list-style: none;
  margin: 0;
  padding: 8px;
  overflow: auto;
  flex: 1;
}

.department-picker__selected-item {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  padding: 10px 8px;
  border-radius: 6px;
}

.department-picker__selected-item:hover {
  background: var(--dp-bg-hover);
}

.department-picker__dept {
  flex: 1;
  min-width: 0;
}

.department-picker__dept-name {
  font-size: var(--dp-text-body);
  color: var(--dp-text-primary);
  font-weight: var(--dp-text-weight-medium);
}

.department-picker__dept-path {
  margin-top: 2px;
  font-size: var(--dp-text-sm);
  color: var(--dp-text-tertiary);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.department-picker__remove-btn {
  flex-shrink: 0;
  width: 20px;
  height: 20px;
  border: none;
  border-radius: 4px;
  background: transparent;
  color: var(--dp-text-tertiary);
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}

.department-picker__remove-btn:hover {
  background: var(--dp-bg-hover);
  color: var(--dp-text-primary);
}

.department-picker__empty {
  padding: 24px 12px;
  text-align: center;
  font-size: var(--dp-text-sm);
  color: var(--dp-text-tertiary);
}
</style>
