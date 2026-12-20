<script setup lang="ts">
import { inject } from 'vue';
import { Connection, DataAnalysis, Document, Folder, Monitor, Promotion } from '@element-plus/icons-vue';
import { systemManagePageKey } from '../service/system-manage-page-key';

defineOptions({ name: 'SystemManageSidebar' });

const page = inject(systemManagePageKey)!;
const {
  displayTitle,
  currentSystem,
  hasSystemId,
  treeData,
  treeLoading,
  selectedNodeId,
  showColumnAccessDenied,
  onTreeNodeClick,
} = page;

const emit = defineEmits<{
  dashboardFullscreen: [];
}>();
</script>

<template>
  <aside
    class="column-page__sidebar max-h-45vh min-h-0 w-full flex flex-col shrink-0 bg-[var(--el-fill-color-light)] sm:max-h-none sm:w-280px"
  >
    <div class="flex items-start gap-12px px-16px pb-12px pt-16px">
      <div
        class="h-40px w-40px flex shrink-0 items-center justify-center overflow-hidden rd-8px bg-[var(--el-color-primary)] text-white"
      >
        <ElIcon :size="22">
          <Document />
        </ElIcon>
      </div>
      <div class="min-w-0 flex-1">
        <p class="m-0 truncate text-16px text-[var(--el-text-color-primary)] font-600 leading-snug">
          {{ displayTitle }}
        </p>
        <p
          v-if="currentSystem"
          class="m-0 mt-4px truncate text-13px text-[var(--el-text-color-secondary)] leading-snug"
        >
          编码 {{ currentSystem.code }}
        </p>
        <p
          v-else-if="hasSystemId"
          class="m-0 mt-4px text-13px text-[var(--el-color-warning)] leading-snug"
        >
          未找到该系统（可能已删除）
        </p>
      </div>
    </div>

    <div
      v-if="!currentSystem && !hasSystemId"
      class="flex flex-1 items-center justify-center px-16px py-24px"
    >
      <p class="text-center text-14px text-[var(--el-text-color-secondary)]">
        <!-- jdy2-audit: Z-179 cube -->
        请从「CUBE」侧栏选择具体系统进入。
      </p>
    </div>

    <div
      v-else-if="hasSystemId && !currentSystem"
      class="flex flex-1 items-center justify-center px-16px py-24px"
    >
      <p class="text-center text-14px text-[var(--el-text-color-secondary)]">
        无法在列表中解析该系统，请返回或重新进入。
      </p>
    </div>

    <div
      v-else-if="treeLoading"
      v-loading="true"
      class="min-h-120px flex flex-1 items-center justify-center px-16px py-24px"
    />

    <div v-else class="cube-sidebar-tree-wrap min-h-0 flex-1 overflow-y-auto">
      <ElTree
        v-if="treeData.length"
        :key="currentSystem?.code ?? ''"
        :data="treeData"
        node-key="id"
        :props="{ children: 'children', label: 'name' }"
        :expand-on-click-node="false"
        highlight-current
        :current-node-key="selectedNodeId || undefined"
        default-expand-all
        class="cube-sidebar-tree"
        @node-click="onTreeNodeClick"
      >
        <template #default="{ data }">
          <div class="cube-sidebar-tree__node min-h-32px flex items-center gap-6px pr-4px">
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
            <FullScreen
              v-if="
                data.kind === 'dashboard' && data.id === selectedNodeId && !showColumnAccessDenied
              "
              class="cube-sidebar-tree__dashboard-fullscreen"
              @click.stop="emit('dashboardFullscreen')"
            />
          </div>
        </template>
      </ElTree>
      <ElEmpty v-else description="暂无菜单数据" class="py-32px" />
    </div>
  </aside>
</template>

<style scoped lang="scss">
.cube-sidebar-tree__node {
  box-sizing: border-box;
  flex: 1 1 0;
  width: 0;
  min-width: 0;
}

.cube-sidebar-tree__dashboard-fullscreen {
  width: 28px;
  height: 28px;
  flex: none;
  color: var(--el-text-color-secondary);

  &:hover {
    color: var(--el-color-primary);
  }
}
</style>
