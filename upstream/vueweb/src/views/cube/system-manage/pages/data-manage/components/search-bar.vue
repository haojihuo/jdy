<script setup lang="ts">
import { inject } from 'vue';
import { Search } from '@element-plus/icons-vue';
import { systemManagePageKey } from '../../../service/system-manage-page-key';

defineOptions({ name: 'SystemManageSearchBar' });

const page = inject(systemManagePageKey)!;
const { searchKeywordDraft, onSearchDynamicTable, onResetDynamicTableSearch } = page;
</script>

<template>
  <div class="dynamic-table-search">
    <ElInput
      v-model="searchKeywordDraft"
      clearable
      class="dynamic-table-search__input"
      placeholder="搜索当前视图数据"
      @clear="onResetDynamicTableSearch"
      @keyup.enter="onSearchDynamicTable"
    >
      <template #prefix>
        <ElIcon class="dynamic-table-search__icon">
          <Search />
        </ElIcon>
      </template>
    </ElInput>
  </div>
</template>

<style scoped lang="scss">
.dynamic-table-search {
  display: block;
  width: 280px;
  min-width: 220px;
  padding: 0;
  border: 0;
  border-radius: 0;
  background: transparent;
}

.dynamic-table-search__header {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.dynamic-table-search__title {
  flex-shrink: 0;
  font-size: 14px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.dynamic-table-search__toggle {
  height: 24px;
  padding: 0 6px;
  border-radius: var(--el-border-radius-base);
  font-size: 12px;
  color: var(--el-text-color-secondary);
  transition: color 0.2s ease;
}

.dynamic-table-search__toggle:hover,
.dynamic-table-search__toggle:focus-visible {
  color: var(--el-color-primary);
}

:deep(.dynamic-table-search__toggle.el-button),
:deep(.dynamic-table-search__toggle.el-button.is-text:hover),
:deep(.dynamic-table-search__toggle.el-button.is-text:focus),
:deep(.dynamic-table-search__toggle.el-button.is-text:active) {
  background-color: transparent !important;
}

.dynamic-table-search__toggle-icon {
  margin-right: 4px;
  color: currentcolor;
  transition: transform 0.2s ease;
}

.dynamic-table-search__toggle-icon.is-collapsed {
  transform: rotate(-90deg);
}

.dynamic-table-search__body {
  width: 100%;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.dynamic-table-search__body--collapsed {
  align-items: center;
  justify-content: flex-start;
  gap: 10px;
}

.dynamic-table-search__single-input {
  flex: 0 0 320px;
  width: 320px;
  min-width: 220px;
}

.dynamic-table-search__form {
  width: 100%;
  display: grid;
  grid-template-columns: repeat(3, minmax(180px, 1fr));
  column-gap: 16px;
  row-gap: 10px;
}

.dynamic-table-search__form :deep(.el-form-item) {
  margin-bottom: 0;
}

.dynamic-table-search__form :deep(.el-form-item__label) {
  width: auto;
  margin-bottom: 6px;
  justify-content: flex-start;
  color: var(--el-text-color-regular);
  font-size: 12px;
  line-height: 1.2;
  padding: 0;
}

.dynamic-table-search__form :deep(.el-input__wrapper) {
  border-radius: var(--el-border-radius-base);
}

.dynamic-table-search__item :deep(.el-form-item__content) {
  min-width: 0;
}

.dynamic-table-search__item--actions {
  display: flex;
  flex-direction: column;
  justify-content: flex-start;
}

.dynamic-table-search__actions-label {
  min-height: 16px;
  margin-bottom: 6px;
  color: var(--el-text-color-regular);
  font-size: 12px;
  line-height: 1.2;
}

.dynamic-table-search__actions {
  display: flex;
  align-items: center;
  gap: 8px;
}

@media (max-width: 1280px) {
  .dynamic-table-search__body {
    align-items: flex-start;
    flex-direction: column;
  }

  .dynamic-table-search__form {
    width: 100%;
    grid-template-columns: repeat(2, minmax(180px, 1fr));
  }

  .dynamic-table-search__single-input {
    flex: 0 0 280px;
    width: 280px;
  }

  .dynamic-table-search__actions {
    justify-content: flex-start;
  }
}

.dynamic-table-search {
  width: 280px;
  min-width: 220px;
}

/* 列表工具栏内：与 table-panel 窄宽策略一致，避免 min-width 撑破单行布局 */
.dynamic-table-search.dynamic-table-toolbar__search {
  width: auto;
  min-width: 0;
  max-width: 100%;
}

.dynamic-table-search__input {
  width: 100%;
}

.dynamic-table-search__input :deep(.el-input__wrapper) {
  min-height: 32px;
  height: 32px;
  padding-top: 0;
  padding-bottom: 0;
  border-radius: var(--cube-ui-radius-sm);
  box-shadow: 0 0 0 1px var(--el-border-color) inset;
}

.dynamic-table-search__input :deep(.el-input__wrapper.is-focus) {
  box-shadow: 0 0 0 1px var(--el-color-primary) inset;
}

.dynamic-table-search__input :deep(.el-input__inner) {
  height: 30px;
  line-height: 30px;
  font-size: 14px;
}

.dynamic-table-search__icon {
  color: var(--el-text-color-placeholder);
}

@media (max-width: 960px) {
  .dynamic-table-search:not(.dynamic-table-toolbar__search) {
    width: 100%;
  }
}
</style>
