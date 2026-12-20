<script setup lang="ts">
import StandardDialog from '@/components/common/standard-dialog.vue';
import OrgTree from './components/org-tree.vue';
import MemberTable from './components/member-table.vue';
import SelectedPanel from './components/selected-panel.vue';
import { useMemberPickerDialog } from './composables/use-member-picker';

defineOptions({ name: 'MemberPicker' });

const {
  visible,
  title,
  readonly,
  blockFrozenSelection,
  orgTree,
  selectedOrgId,
  keyword,
  page,
  pageSize,
  tableMembers,
  panelMembers,
  pageTotal,
  listLoading,
  selectedIds,
  isPageAllChecked,
  isPageIndeterminate,
  showSelectAllFiltered,
  conditionMode,
  showUnfilled,
  includeEmpty,
  setSelectedOrgId,
  setKeyword,
  setPage,
  setPageSize,
  setIncludeEmpty,
  toggleMember,
  togglePageSelectAll,
  removeSelected,
  clearSelected,
  confirm,
  cancel,
} = useMemberPickerDialog();
</script>

<template>
  <StandardDialog v-model="visible" :title="title" width="1040px" data-ai="member-picker" class="member-picker-dialog">
    <div class="member-picker" data-ai="member-picker.body">
      <OrgTree
        :data="orgTree"
        :selected-org-id="selectedOrgId"
        @update:selected-org-id="setSelectedOrgId"
      />

      <MemberTable
        :members="tableMembers"
        :total="pageTotal"
        :page="page"
        :page-size="pageSize"
        :keyword="keyword"
        :selected-ids="selectedIds"
        :is-page-all-checked="isPageAllChecked"
        :is-page-indeterminate="isPageIndeterminate"
        :show-select-all="showSelectAllFiltered"
        :loading="listLoading"
        :readonly="readonly"
        :block-frozen-selection="blockFrozenSelection"
        :condition-mode="conditionMode"
        :show-unfilled="showUnfilled"
        :include-empty="includeEmpty"
        @update:keyword="setKeyword"
        @update:page="setPage"
        @update:page-size="setPageSize"
        @update:include-empty="setIncludeEmpty"
        @toggle-member="toggleMember"
        @toggle-page-all="togglePageSelectAll"
      />

      <SelectedPanel
        :members="panelMembers"
        :readonly="readonly"
        @remove="removeSelected"
        @clear="clearSelected"
      />
    </div>

    <template #footer>
      <template v-if="readonly">
        <ElButton type="primary" @click="confirm">关闭</ElButton>
      </template>
      <template v-else>
        <ElButton @click="cancel">取消</ElButton>
        <ElButton type="primary" data-ai="member-picker.ok" @click="confirm">确定</ElButton>
      </template>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.member-picker {
  display: flex;
  height: 520px;
  overflow: hidden;
  border: 1px solid var(--mp-border);
  border-radius: 8px;
  background: #fff;
  font-family: var(--mp-font);
  font-size: var(--mp-text-body);
  color: var(--mp-text-primary);
  -webkit-font-smoothing: antialiased;
  -moz-osx-font-smoothing: grayscale;
}
</style>

<style lang="scss">
.member-picker-dialog {
  --mp-font:
    -apple-system, BlinkMacSystemFont, 'Segoe UI', 'PingFang SC', 'Hiragino Sans GB',
    'Microsoft YaHei', Arial, sans-serif;
  --mp-text-primary: #1f2329;
  --mp-text-regular: #373c43;
  --mp-text-secondary: #646a73;
  --mp-text-tertiary: #8f959e;
  --mp-text-caption: #a8adb4;
  --mp-text-title: 15px;
  --mp-text-body: 13px;
  --mp-text-sm: 12px;
  --mp-text-weight-medium: 500;
  --mp-text-weight-semibold: 600;
  --mp-primary: #3370ff;
  --mp-primary-hover: #4e83fd;
  --mp-border: #eef0f3;
  --mp-border-light: #f5f6f7;
  --mp-bg-hover: #f5f6f7;
  --mp-bg-selected: rgba(51, 112, 255, 0.06);
  --mp-bg-tree-selected: #f5f8ff;
  --mp-tree-text-selected: #3370ff;

  font-family: var(--mp-font);
  -webkit-font-smoothing: antialiased;

  .el-dialog__body {
    padding: 0 20px;
  }

  .el-dialog__footer {
    .el-button {
      font-family: var(--mp-font);
      font-size: var(--mp-text-body);
    }

    .el-button--primary {
      --el-button-bg-color: var(--mp-primary);
      --el-button-border-color: var(--mp-primary);
      --el-button-hover-bg-color: var(--mp-primary-hover);
      --el-button-hover-border-color: var(--mp-primary-hover);
    }
  }
}
</style>
