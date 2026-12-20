<script setup lang="ts">
import { computed, provide, ref } from 'vue';
import { Lock } from '@element-plus/icons-vue';
import AggregatePageRuntime from '@/views/aggregate-page/runtime/index.vue';
import DashboardPageRuntime from '@/views/dashboard-page/runtime/index.vue';
import CustomPageHost from '@/views/custom-page/host.vue';
import CreateOnlyPage from './pages/create-only/index.vue';
import DataManagePage from './pages/data-manage/index.vue';
import { systemManagePageKey } from './service/system-manage-page-key';
import SystemManageSidebar from './components/sidebar.vue';
import { useSystemManagePage } from './service/use-system-manage-page';

defineOptions({ name: 'CubeSystemManage' });

const page = useSystemManagePage();
provide(systemManagePageKey, page);

const formPageComponent = computed(() =>
  page.runtimeMode.value === 'create-only' ? CreateOnlyPage : DataManagePage,
);

const selectedLeafKind = computed(() => page.selectedNode.value?.kind ?? null);

const runtimeColumnId = computed(() => {
  const node = page.selectedNode.value;
  if (!node) return 0;
  const columnId = node.column_id ?? Number(node.id);
  return Number.isFinite(columnId) && columnId > 0 ? Math.trunc(columnId) : 0;
});

const runtimeSystemAppId = computed(() => page.currentSystem.value?.id ?? 0);

const runtimeNodeName = computed(() => page.selectedNode.value?.name ?? '');

const leafContextLoading = computed(
  () => page.formContextLoading.value && page.isRuntimeLeafSelected.value,
);

const showColumnAccessDenied = computed(() => page.showColumnAccessDenied.value);

const dashboardRuntimeRef = ref<InstanceType<typeof DashboardPageRuntime> | null>(null);

function enterDashboardFullscreen(): void {
  dashboardRuntimeRef.value?.enterFullscreen();
}
</script>

<template>
  <div
    class="cube-system-manage cube-column-layout h-full min-h-0 w-full flex flex-col flex-1 overflow-hidden sm:flex-row"
  >
    <SystemManageSidebar @dashboard-fullscreen="enterDashboardFullscreen" />

    <section
      class="cube-form-preview-chrome min-h-0 min-w-0 flex flex-col flex-1 overflow-hidden bg-white"
    >
      <div
        v-loading="leafContextLoading"
        element-loading-background="rgba(255, 255, 255, 0.78)"
        element-loading-text="加载中..."
        class="h-full min-h-0 flex-1 overflow-y-auto"
      >
        <div v-if="showColumnAccessDenied" class="column-access-denied">
          <ElEmpty :image-size="96">
            <template #image>
              <ElIcon class="column-access-denied__icon" aria-hidden="true">
                <Lock />
              </ElIcon>
            </template>
            <template #description>
              <p class="column-access-denied__title">无访问权限</p>
              <p class="column-access-denied__desc">
                您没有访问「{{
                  runtimeNodeName || '当前栏目'
                }}」的权限，请联系管理员在发布配置中为您授权。
              </p>
            </template>
          </ElEmpty>
        </div>

        <AggregatePageRuntime
          v-else-if="selectedLeafKind === 'aggregate'"
          :system-app-id="runtimeSystemAppId"
          :column-id="runtimeColumnId"
          :node-name="runtimeNodeName"
          schema-view="published"
        />
        <DashboardPageRuntime
          v-else-if="selectedLeafKind === 'dashboard'"
          ref="dashboardRuntimeRef"
          :system-app-id="runtimeSystemAppId"
          :column-id="runtimeColumnId"
          :node-name="runtimeNodeName"
          schema-view="published"
        />
        <CustomPageHost
          v-else-if="selectedLeafKind === 'custom_page'"
          :system-app-id="runtimeSystemAppId"
          :column-id="runtimeColumnId"
          :node-name="runtimeNodeName"
          view="published"
        />
        <component :is="formPageComponent" v-else />
      </div>
    </section>
  </div>
</template>

<style scoped lang="scss">
.cube-column-layout {
  display: flex;
  flex: 1;
  flex-direction: column;
  align-items: stretch;
  min-height: 0;
  overflow: hidden;

  @media (width >= 640px) {
    flex-direction: row;
  }

  > .cube-form-preview-chrome {
    flex: 1;
    min-width: 0;
    margin-left: -1px;
  }
}

.column-access-denied {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 360px;
  padding: 24px;
}

.column-access-denied__icon {
  font-size: 72px;
  color: var(--el-text-color-placeholder);
}

.column-access-denied__title {
  margin: 0 0 8px;
  color: var(--el-text-color-primary);
  font-size: 16px;
  font-weight: 600;
  line-height: 1.5;
}

.column-access-denied__desc {
  margin: 0;
  max-width: 420px;
  color: var(--el-text-color-secondary);
  font-size: 13px;
  line-height: 1.6;
}
</style>
