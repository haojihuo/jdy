<script setup lang="ts">
import { nextTick, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { type SystemConfigItem, getSystemConfigDetail } from '@/service/mock/system-config';
import FormDesignerPage from '@/views/form-designer/index.vue';
import FormPrintPage from '@/views/form-print/index.vue';
import ColumnPage from './column-config/page.vue';
import { ElMessage } from 'element-plus'; // jdy2-sysclose: shut import
import { SHUT_TEXT } from './system-config/close/system-close-model';
import SystemConfigDialog from './system-config/dialog.vue';
import SystemConfigList from './system-config/list.vue';
import { entersNewSystem, noteCreated, reportCubePage } from '@/jdy2/cube-ai/ui'; // jdy2-cube-ai: page import

defineOptions({ name: 'BasicSettingsCubeSystem' });

const route = useRoute();

/** 列表 / 栏目配置 / 表单设计器 / 打印模板，同一路由内局部切换（不新开路由与页签） */
const subView = ref<'list' | 'column' | 'designer' | 'print'>('list');
const columnTarget = ref<SystemConfigItem | null>(null);
/** 从栏目子页编辑器返回时要选中的节点，正常从列表进入时为空 */
const columnInitialNodeId = ref('');

interface FormDesignerContext {
  mode: 'create' | 'edit';
  formId: string;
  formName: string;
  /** 后端栏目 id，来自左侧树节点 `column_id` */
  columnId: number;
  parentId: string;
}

const formDesignerContext = ref<FormDesignerContext | null>(null);
const formPrintContext = ref<FormDesignerContext | null>(null);

const listRef = ref<InstanceType<typeof SystemConfigList> | null>(null);
const dialogRef = ref<InstanceType<typeof SystemConfigDialog> | null>(null);
const columnPageRef = ref<{
  renameFormById: (formId: string, name: string, version?: number) => void;
  reloadFormPreview: () => Promise<void>;
} | null>(null);

function onDialogSaved() {
  listRef.value?.reload();
}

function onCreateSystem() {
  dialogRef.value?.openCreateDialog();
}

function onEditSystem(item: SystemConfigItem) {
  dialogRef.value?.openEditDialog(item);
}

/** 进入栏目配置（局部切换，不创路由/页签） */
function goToColumnPage(item: SystemConfigItem, initialNodeId = '') {
  columnTarget.value = item;
  columnInitialNodeId.value = initialNodeId;
  formDesignerContext.value = null;
  formPrintContext.value = null;
  subView.value = 'column';
}

function openFormDesigner(payload: Omit<FormDesignerContext, 'parentId'>) {
  formPrintContext.value = null;
  formDesignerContext.value = {
    ...payload,
    // “上一级 id” 以当前系统 id 作为父级标识传给设计器保存（system_id 覆盖用）
    parentId: String(columnTarget.value?.id ?? ''),
  };
  subView.value = 'designer';
}

function openFormPrint(payload: Omit<FormDesignerContext, 'parentId'>) {
  formDesignerContext.value = null;
  formPrintContext.value = {
    ...payload,
    parentId: String(columnTarget.value?.id ?? ''),
  };
  subView.value = 'print';
}

/** 从表单设计器回到栏目树 */
function backToColumnFromDesigner() {
  formDesignerContext.value = null;
  subView.value = 'column';
}

/** 从打印模板配置回到栏目树 */
function backToColumnFromPrint() {
  formPrintContext.value = null;
  subView.value = 'column';
}

function onFormDesignerSaved() {
  nextTick(() => {
    columnPageRef.value?.reloadFormPreview?.().catch(() => {});
  });
}

function onFormDesignerFormNameUpdate(name: string, version?: number) {
  const ctx = formDesignerContext.value;
  if (!ctx) return;
  const trimmed = name.trim();
  if (!trimmed) return;
  ctx.formName = trimmed;
  columnPageRef.value?.renameFormById?.(ctx.formId, trimmed, version);
}

/** 面包屑：返回系统配置列表 */
function backToSystemList() {
  subView.value = 'list';
  columnTarget.value = null;
  columnInitialNodeId.value = '';
  formDesignerContext.value = null;
  formPrintContext.value = null;
}

function readQueryText(raw: unknown): string {
  const text = Array.isArray(raw) ? raw[0] : raw;
  return typeof text === 'string' ? text : '';
}

function readSystemAppIdFromQuery(raw: unknown): number {
  const id = Number(readQueryText(raw));
  return Number.isFinite(id) && id > 0 ? Math.trunc(id) : 0;
}

/**
 * 独立路由的栏目子页编辑器（聚合页等）返回时会带上 systemAppId 与 nodeId。
 * 本页子视图是组件内状态，重新挂载会退回列表，这里按 query 还原到对应系统的栏目配置并选中来时的栏目。
 */
async function syncSubViewFromQuery(raw: unknown) {
  const systemAppId = readSystemAppIdFromQuery(raw);

  if (!systemAppId) {
    backToSystemList();
    return;
  }

  if (subView.value === 'column' && columnTarget.value?.id === systemAppId) return;

  const detail = await getSystemConfigDetail(systemAppId).catch(() => null);
  if (!detail) {
    backToSystemList();
    return;
  }

  // jdy2-sysclose: shut link
  if (detail.closedAt) {
    ElMessage.warning(SHUT_TEXT.closed);
    backToSystemList();
    return;
  }

  goToColumnPage(detail, readQueryText(route.query.nodeId));
}

watch(() => route.query.systemAppId, syncSubViewFromQuery, { immediate: true });

// jdy2-cube-ai: page report —— 悬浮窗挂在外框上，要知道现在看的是哪个系统
watch(
  [subView, columnTarget],
  () => reportCubePage(subView.value, columnTarget.value ? { id: columnTarget.value.id, name: columnTarget.value.name } : null),
  { immediate: true },
);

function onSystemCreated(item: SystemConfigItem) {
  if (!entersNewSystem()) return;
  noteCreated(item.id);
  goToColumnPage(item);
}
</script>

<template>
  <div
    class="h-full min-h-0 flex-col-stretch flex-1 gap-16px overflow-hidden lt-sm:min-h-500px lt-sm:overflow-auto"
  >
    <template v-if="subView === 'list'">
      <SystemConfigList
        ref="listRef"
        @select="goToColumnPage"
        @create="onCreateSystem"
        @edit="onEditSystem"
      />
      <SystemConfigDialog ref="dialogRef" @saved="onDialogSaved" @created="onSystemCreated" />
    </template>

    <ElCard
      v-else
      class="h-full min-h-0 flex flex-col card-wrapper sm:flex-1-hidden"
      body-class="cube-system-card-body"
    >
      <div class="min-h-0 flex flex-col flex-1 overflow-hidden">
        <div
          v-show="subView === 'column'"
          class="h-full min-h-0 flex flex-col flex-1 overflow-hidden"
        >
          <ColumnPage
            v-if="columnTarget"
            ref="columnPageRef"
            class="min-h-0 flex-1"
            :system-app-id="columnTarget.id"
            :system-name="columnTarget.name"
            :initial-node-id="columnInitialNodeId"
            @back="backToSystemList"
            @open-form-designer="openFormDesigner"
            @open-form-print="openFormPrint"
          />
        </div>
        <div
          v-show="subView === 'designer' && formDesignerContext"
          class="h-full min-h-0 flex flex-col flex-1 overflow-hidden"
        >
          <FormDesignerPage
            v-if="formDesignerContext"
            class="min-h-0 flex-1"
            :mode="formDesignerContext.mode"
            :form-id="formDesignerContext.formId"
            :form-name="formDesignerContext.formName"
            :parent-id="formDesignerContext.parentId"
            :forms-column-id="formDesignerContext.columnId"
            preview-runtime-bare
            @back="backToColumnFromDesigner"
            @saved="onFormDesignerSaved"
            @update:form-name="onFormDesignerFormNameUpdate"
          />
        </div>
        <div
          v-show="subView === 'print' && formPrintContext"
          class="h-full min-h-0 flex flex-col flex-1 overflow-hidden"
        >
          <FormPrintPage
            v-if="formPrintContext"
            class="min-h-0 flex-1"
            :mode="formPrintContext.mode"
            :form-id="formPrintContext.formId"
            :form-name="formPrintContext.formName"
            :parent-id="formPrintContext.parentId"
            :forms-column-id="formPrintContext.columnId"
            @back="backToColumnFromPrint"
          />
        </div>
      </div>
    </ElCard>
  </div>
</template>

<style scoped lang="scss">
:deep(.cube-system-card-body) {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-height: 0;
  padding: 0;
  overflow: hidden;
}
</style>
