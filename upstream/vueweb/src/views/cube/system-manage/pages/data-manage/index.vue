<script setup lang="ts">
import { inject } from 'vue';
import { systemManagePageKey } from '../../service/system-manage-page-key';
import SystemManageRowDialog from './dialog.vue';
import SystemManageTablePanel from './table.vue';

defineOptions({ name: 'SystemManageMainCard' });

const page = inject(systemManagePageKey)!;
const { selectedNode, selectedFd, pageContentLoading } = page;
</script>

<template>
  <ElCard shadow="never" class="system-manage-main-card h-full min-h-full card-wrapper">
    <template v-if="selectedNode?.kind === 'form' && selectedFd">
      <div
        v-loading="pageContentLoading"
        element-loading-background="rgba(255, 255, 255, 0.78)"
        element-loading-text="加载中..."
        class="system-manage-content-shell"
      >
        <SystemManageTablePanel v-show="!pageContentLoading" />
      </div>
      <SystemManageRowDialog />
    </template>

    <div
      v-else-if="selectedNode?.kind === 'form' && pageContentLoading"
      v-loading="true"
      element-loading-background="rgba(255, 255, 255, 0.78)"
      element-loading-text="加载中..."
      class="system-manage-page-loading"
    />

    <template v-else-if="selectedNode?.kind === 'form' && !selectedFd">
      <ElAlert
        type="warning"
        :closable="false"
        show-icon
        title="未找到该栏目的表单定义"
        description="请先在「基础设置 → CUBE 系统设置 → 栏目」中打开表单设计器并保存；保存后本页会自动读取 definition_id。"
      />
    </template>

    <template
      v-else-if="selectedNode && selectedNode.kind !== 'form' && selectedNode.kind !== 'group'"
    >
      <ElEmpty description="当前仅支持表单类型栏目的数据管理" class="py-48px" />
    </template>

    <template v-else>
      <ElEmpty description="请从左侧选择菜单项" class="py-48px" />
    </template>
  </ElCard>
</template>

<style scoped lang="scss">
.system-manage-main-card {
  border: none;
  border-radius: 0;
  box-shadow: none;

  :deep(.el-card__body) {
    display: flex;
    flex-direction: column;
    height: 100%;
    min-height: 0;
    padding: 0;
  }
}

.system-manage-content-shell,
.system-manage-page-loading {
  flex: 1;
  min-height: 320px;
  height: 100%;
}

.system-manage-content-shell {
  display: flex;
  flex-direction: column;
  min-height: 0;
  overflow: hidden;
}
</style>
