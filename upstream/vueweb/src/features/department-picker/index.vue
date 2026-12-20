<script setup lang="ts">
import StandardDialog from '@/components/common/standard-dialog.vue';
import DeptTree from './components/dept-tree.vue';
import SelectedPanel from './components/selected-panel.vue';
import { useDepartmentPickerDialog } from './composables/use-department-picker';

defineOptions({ name: 'DepartmentPicker' });

const {
  visible,
  title,
  multiple,
  keyword,
  filteredTree,
  selectionHint,
  selectedDepartments,
  isSelected,
  isNodeDisabled,
  toggleDepartment,
  removeSelected,
  clearSelected,
  conditionMode,
  showUnfilled,
  showIncludeSubDepts,
  isAllSelected,
  setSelectAll,
  setIncludeSubDepts,
  includeEmpty,
  includeSubDepts,
  confirm,
  cancel,
} = useDepartmentPickerDialog();
</script>

<template>
  <StandardDialog
    v-model="visible"
    :title="title"
    width="760px"
    class="department-picker-dialog"
    @close="cancel"
  >
    <div class="department-picker">
      <DeptTree
        :data="filteredTree"
        :keyword="keyword"
        :multiple="multiple"
        :is-selected="isSelected"
        :is-node-disabled="isNodeDisabled"
        :condition-mode="conditionMode"
        :show-unfilled="showUnfilled"
        :show-include-sub-depts="showIncludeSubDepts"
        :include-empty="includeEmpty"
        :include-sub-depts="includeSubDepts"
        :is-all-selected="isAllSelected"
        :notice="selectionHint"
        @update:keyword="keyword = $event"
        @update:include-empty="includeEmpty = $event"
        @update:include-sub-depts="setIncludeSubDepts"
        @toggle="toggleDepartment"
        @select-all="setSelectAll"
      />
      <SelectedPanel
        :departments="selectedDepartments"
        :include-sub-depts="includeSubDepts"
        @remove="removeSelected"
        @clear="clearSelected"
      />
    </div>

    <template #footer>
      <ElButton @click="cancel">取消</ElButton>
      <ElButton type="primary" @click="confirm">确定</ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.department-picker {
  display: flex;
  height: 480px;
  overflow: hidden;
  border: 1px solid var(--dp-border);
  border-radius: 8px;
  background: #fff;
  font-family: var(--dp-font);
  font-size: var(--dp-text-body);
  color: var(--dp-text-primary);
  -webkit-font-smoothing: antialiased;
}
</style>

<style lang="scss">
.department-picker-dialog {
  --dp-font:
    -apple-system, BlinkMacSystemFont, 'Segoe UI', 'PingFang SC', 'Hiragino Sans GB',
    'Microsoft YaHei', Arial, sans-serif;
  --dp-text-primary: #1f2329;
  --dp-text-regular: #373c43;
  --dp-text-secondary: #646a73;
  --dp-text-tertiary: #8f959e;
  --dp-text-caption: #a8adb4;
  --dp-text-body: 13px;
  --dp-text-sm: 12px;
  --dp-text-weight-medium: 500;
  --dp-text-weight-semibold: 600;
  --dp-primary: #3370ff;
  --dp-primary-hover: #4e83fd;
  --dp-border: #eef0f3;
  --dp-bg-hover: #f5f6f7;

  font-family: var(--dp-font);
  -webkit-font-smoothing: antialiased;

  .el-dialog__body {
    padding: 0 20px;
  }

  .el-dialog__footer {
    .el-button {
      font-family: var(--dp-font);
      font-size: var(--dp-text-body);
    }

    .el-button--primary {
      --el-button-bg-color: var(--dp-primary);
      --el-button-border-color: var(--dp-primary);
      --el-button-hover-bg-color: var(--dp-primary-hover);
      --el-button-hover-border-color: var(--dp-primary-hover);
    }
  }
}
</style>
