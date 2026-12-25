<script setup lang="ts">
import { computed, defineAsyncComponent, provide, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElMessage } from 'element-plus';
import { Lock } from '@element-plus/icons-vue';
import { useAuthStore } from '@/store/modules/auth';
import AggregatePageRuntime from '@/views/aggregate-page/runtime/index.vue';
import DashboardPageRuntime from '@/views/dashboard-page/runtime/index.vue';
import CustomPageHost from '@/views/custom-page/host.vue';
import CreateOnlyPage from './pages/create-only/index.vue';
import DataManagePage from './pages/data-manage/index.vue';
import { systemManagePageKey } from './service/system-manage-page-key';
import SystemManageSidebar from './components/sidebar.vue';
import SystemShutNotice from './components/system-shut-notice.vue'; // jdy2-sysclose: shut notice import
import { useSystemShut } from './service/use-system-shut';
import { fetchSystemShut } from '@/service/api/system-close';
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

// ---------- 从通知点进来：地址里带着栏目和单据，直接翻到那张表单并打开那张单据 ----------

const DocgenRecordViewDialog = defineAsyncComponent(() => import('@/views/docgen/record-view-dialog.vue'));

const DocgenRulesDialog = defineAsyncComponent(() => import('@/views/docgen/rules-dialog.vue'));

/** 自动化失败提醒点进来的：打开那条规则的执行记录 */
const runs = reactive({ visible: false, systemId: 0, columnId: 0, title: '', focus: { ruleId: 0, triggerId: 0 } });

type LinkNode = NonNullable<(typeof page.selectedNode)['value']>;

const route = useRoute();
const router = useRouter();
const authStore = useAuthStore();
const linked = reactive({ visible: false, systemId: 0, columnId: 0, recordId: '', title: '' });
/** 已经处理过的那个地址：栏目树会反复刷新，同一个地址只翻一次 */
let handledLink = '';
let openWhenReady = false;
// jdy2-sysclose: shut state —— 地址里的系统已关闭 / 已删除
const shut = useSystemShut(
  computed(() => Number(route.query.systemId) || 0),
  computed(() => page.currentSystem.value !== null),
);

function columnIdOf(node: LinkNode): number {
  return Number(node.column_id ?? node.id);
}

function findColumnNode(nodes: LinkNode[], columnId: number): LinkNode | null {
  for (const node of nodes) {
    if (node.kind !== 'group' && columnIdOf(node) === columnId) return node;
    const inside = findColumnNode((node.children ?? []) as LinkNode[], columnId);
    if (inside) return inside;
  }
  return null;
}

/** 看完就把地址里的单据去掉：再点同一条通知时地址有变化，才会再打开一次 */
function clearLink() {
  handledLink = '';
  openWhenReady = false;
  const { columnId: _column, recordId: _record, automation: _automation, ruleId: _rule, triggerId: _trigger, ...query } = route.query;
  router.replace({ path: route.path, query }).catch(() => undefined);
}

/** 不是管理员的，规则看不了：就按普通列表显示 */
async function openRuns(ruleId: number, at: { systemId: number; columnId: number; title: string }) {
  const triggerId = Number(route.query.triggerId) || 0;
  const access = authStore.formDesignerMaintainAccess ?? (await authStore.refreshFormDesignerMaintainAccess());
  if (access === 'edit') Object.assign(runs, { ...at, focus: { ruleId, triggerId }, visible: true });
}

watch(
  () => runs.visible,
  (open) => {
    if (!open && route.query.automation) clearLink();
  },
);

// 排在「栏目树变了就选第一张表单」之后执行，所以这里选的算数
watch(
  () => [page.treeData.value, page.treeLoading.value, route.query.systemId, route.query.columnId, route.query.recordId, route.query.triggerId] as const,
  ([tree, treeLoading, rawSystem, rawColumn, rawRecord], before) => {
    const columnId = Number(rawColumn);
    const systemId = Number(rawSystem);
    if (!Number.isInteger(columnId) || columnId <= 0 || treeLoading) return;
    // 空的栏目树：刚取完还是空的，才是真的一张表单都看不到；没开始取的先等着
    if (!tree.length && !before?.[1]) return;
    const recordId = typeof rawRecord === 'string' ? rawRecord : '';
    const node = findColumnNode(tree as LinkNode[], columnId);
    const ruleId = route.query.automation === '1' ? Number(route.query.ruleId) || 0 : 0;
    const key = `${systemId}/${columnId}/${recordId}/${ruleId}/${route.query.triggerId ?? ''}`;
    if (key === handledLink) return;
    if (!node) {
      // jdy2-sysclose: shut link —— 系统已关闭的，整页已经说明了，不再叠一句
      fetchSystemShut(systemId).then((kind) => {
        if (!kind) ElMessage.warning('打不开这张单据：它所在的表单已经不在了，或者你没有查看权限');
      });
      clearLink();
      return;
    }
    handledLink = key;
    page.selectedNodeId.value = node.id;
    if (ruleId > 0) openRuns(ruleId, { systemId, columnId, title: node.name });
    if (!recordId) return;
    Object.assign(linked, { visible: false, systemId, columnId, recordId, title: node.name });
    openWhenReady = true;
  },
  { immediate: true, deep: true },
);

// 等这张表单的权限查完再开：没有权限的显示原来的「无访问权限」，不再叠一个打不开的框
watch(
  () => [linked.recordId, page.formContextLoading.value, page.currentColumnId.value, showColumnAccessDenied.value] as const,
  ([recordId, contextLoading, columnId, denied]) => {
    if (!openWhenReady || !recordId || contextLoading || columnId !== linked.columnId) return;
    openWhenReady = false;
    if (!denied) linked.visible = true;
  },
  { flush: 'post' },
);

watch(
  () => linked.visible,
  (open) => {
    if (!open && !openWhenReady && linked.recordId && route.query.recordId === linked.recordId) clearLink();
  },
);

function enterDashboardFullscreen(): void {
  dashboardRuntimeRef.value?.enterFullscreen();
}
</script>

<template>
  <div
    class="cube-system-manage cube-column-layout h-full min-h-0 w-full flex flex-col flex-1 overflow-hidden sm:flex-row"
  >
    <!-- jdy2-sysclose: shut notice -->
    <SystemShutNotice v-if="shut" :kind="shut" />
    <SystemManageSidebar v-if="!shut" @dashboard-fullscreen="enterDashboardFullscreen" />

    <section
      v-if="!shut"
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

    <DocgenRecordViewDialog
      v-if="linked.recordId"
      v-model:visible="linked.visible"
      :system-id="linked.systemId"
      :column-id="linked.columnId"
      :definition-id="0"
      :record-id="linked.recordId"
      :title="linked.title"
    />
    <DocgenRulesDialog
      v-if="runs.columnId"
      v-model:visible="runs.visible"
      :system-id="runs.systemId"
      :column-id="runs.columnId"
      :column-name="runs.title"
      :focus="runs.focus"
    />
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
