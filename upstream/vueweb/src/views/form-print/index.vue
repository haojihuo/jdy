<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import {
  type FormDefinitionSchemaPayload,
  getFormDefinitionSchema,
  peekFormDefinitionSchemaCache,
} from '@/views/form-print/service/form-definition';
import { loadPreviewInstanceBatch } from '@/views/form-print/service/form-instance';
import {
  type FormPrintNotice,
  noticeEmptyFields,
  noticeFromDefinitionLoadError,
  noticeMissingScope,
  noticeNoDefinition,
  noticePreviewInstanceFailed,
  noticeStaleFormFields,
} from '@/views/form-print/service/user-facing-messages';
import type { FormInstanceData } from '@/views/form-print/types/instance';
import PrintTemplateEditor from './editor/index.vue';

defineOptions({ name: 'FormPrintPage' });

/** 配置页预览：最近 1 条真实单据即可看排版；要连打多份请走批量打印 */
const PREVIEW_RECENT_LIMIT = 1;

const props = withDefaults(
  defineProps<{
    mode?: 'create' | 'edit';
    formId?: string;
    formName?: string;
    /** 当前系统 id → 保存时 body.system_id */
    parentId?: string;
    /** 当前栏目 id → body.column_id */
    formsColumnId?: number;
  }>(),
  {
    mode: 'create',
    formId: '',
    formName: '',
    parentId: '',
    formsColumnId: undefined,
  },
);

const emit = defineEmits<{
  back: [];
  saved: [];
}>();

const route = useRoute();
const router = useRouter();

const fields = ref<PersistedFieldSchema[]>([]);
const fieldsLoading = ref(false);
const formNotice = ref<FormPrintNotice | null>(null);
const resolvedTitle = ref('');
/** 近期真实单据，供模板预览 */
const previewInstances = ref<FormInstanceData[]>([]);
const previewInstancesHint = ref('');
/** 防止快速切换栏目时，旧请求回写新栏目 */
let loadSeq = 0;

const systemIdNum = computed(() => {
  const n = Number(props.parentId);
  return Number.isFinite(n) && n > 0 ? Math.trunc(n) : undefined;
});

const columnIdNum = computed(() => {
  const n = props.formsColumnId;
  return n !== undefined && Number.isFinite(n) && n > 0 ? Math.trunc(n) : undefined;
});

/**
 * 页头展示名：与栏目配置左侧树 / 表单设计器侧栏一致（leaf.name → formName）。
 * 不优先用 definition.title（可能来自 formSchema.title / AI 生成标题，与栏目名不一致）。
 */
const displayTitle = computed(
  () => props.formName.trim() || resolvedTitle.value.trim() || '未命名表单',
);

const hasFormDefinition = computed(() => formNotice.value?.hasDefinition !== false);

const noticeAlertType = computed(() => {
  const level = formNotice.value?.level;
  if (level === 'error') return 'error';
  if (level === 'info') return 'info';
  return 'warning';
});

const canRetryFields = computed(() => {
  const kind = formNotice.value?.kind;
  return kind === 'network' || kind === 'unknown' || kind === 'auth' || kind === 'no_definition';
});

function exitStandaloneRoute(): void {
  if (route.name === 'form-print') {
    router.back();
  }
}

function onBack(): void {
  emit('back');
  exitStandaloneRoute();
}

function applyDefinitionPayload(res: FormDefinitionSchemaPayload): number | undefined {
  const definitionId = Number(res.definition?.id);
  const hasDef = Number.isFinite(definitionId) && definitionId > 0;

  if (!hasDef) {
    formNotice.value = noticeNoDefinition();
    fields.value = [];
    resolvedTitle.value = props.formName || '未命名表单';
    return undefined;
  }

  fields.value = res.fields;
  resolvedTitle.value = (props.formName || res.title || '').trim();
  formNotice.value = res.fields.length ? null : noticeEmptyFields();
  return definitionId;
}

async function loadPreviewQuietly(
  systemId: number,
  columnId: number,
  definitionId: number,
  seq: number,
): Promise<void> {
  try {
    const batch = await loadPreviewInstanceBatch({
      system_id: systemId,
      column_id: columnId,
      definition_id: definitionId,
      limit: PREVIEW_RECENT_LIMIT,
    });
    if (seq !== loadSeq) return;
    previewInstances.value = batch;
    previewInstancesHint.value = batch.length ? '' : '本栏目暂无单据，预览将使用简短演示数据';
  } catch (err) {
    if (seq !== loadSeq) return;
    console.warn('[form-print] loadPreviewInstanceBatch failed', err);
    previewInstancesHint.value = noticePreviewInstanceFailed();
    previewInstances.value = [];
  }
}

/**
 * 拉字段 + 近期实例。
 * - 有短缓存时：侧栏立刻显示，后台静默刷新（不再干等转圈）
 * - 无缓存：才显示「正在加载本表单字段…」
 * - 失败：优先用过期缓存顶住侧栏，绝不因 500/点重试把字段清空
 */
async function loadCurrentFormFields(opts?: { force?: boolean }): Promise<void> {
  const systemId = systemIdNum.value;
  const columnId = columnIdNum.value;
  const seq = ++loadSeq;
  previewInstances.value = [];
  previewInstancesHint.value = '';

  if (!systemId || !columnId) {
    fields.value = [];
    formNotice.value = noticeMissingScope();
    fieldsLoading.value = false;
    return;
  }

  // 重试只强制打网关，不先清缓存——清掉后再 500 会侧栏全空
  const cachedFresh = peekFormDefinitionSchemaCache(systemId, columnId);
  const cachedStale = peekFormDefinitionSchemaCache(systemId, columnId, { allowStale: true });
  const cached = cachedFresh ?? cachedStale;

  if (cached) {
    applyDefinitionPayload(cached);
    fieldsLoading.value = false;
  } else {
    formNotice.value = null;
    resolvedTitle.value = '';
    fieldsLoading.value = true;
  }

  try {
    const res = await getFormDefinitionSchema({
      system_id: systemId,
      column_id: columnId,
      force: Boolean(opts?.force) || Boolean(cachedFresh),
    });
    if (seq !== loadSeq) return;

    const definitionId = applyDefinitionPayload(res);
    fieldsLoading.value = false;

    if (definitionId) {
      void loadPreviewQuietly(systemId, columnId, definitionId, seq);
    }
  } catch (e: unknown) {
    if (seq !== loadSeq) return;
    const fallback =
      cached ??
      peekFormDefinitionSchemaCache(systemId, columnId, { allowStale: true }) ??
      (fields.value.length
        ? {
            definition: { id: 1, title: resolvedTitle.value },
            fields: fields.value,
            title: resolvedTitle.value || '未命名表单',
          }
        : null);

    if (fallback && (fallback.fields.length > 0 || Number(fallback.definition?.id) > 0)) {
      applyDefinitionPayload(fallback);
      formNotice.value = noticeStaleFormFields();
    } else {
      formNotice.value = noticeFromDefinitionLoadError(e);
      // 仅在确实没有任何字段可展示时才清空
      if (!fields.value.length) fields.value = [];
    }
  } finally {
    if (seq === loadSeq) fieldsLoading.value = false;
  }
}

watch(
  [systemIdNum, columnIdNum],
  () => {
    void loadCurrentFormFields();
  },
  { immediate: true },
);
</script>

<template>
  <div
    class="form-print h-full min-h-0 w-full flex flex-col flex-1 overflow-hidden bg-[var(--el-bg-color)]"
  >
    <div
      v-if="fieldsLoading || formNotice || previewInstancesHint"
      class="form-print__notice shrink-0 border-b border-[var(--el-border-color-lighter)] border-solid px-16px py-8px"
    >
      <span v-if="fieldsLoading" class="text-12px text-[var(--el-text-color-secondary)]">
        正在加载本表单字段…
      </span>
      <div v-else-if="formNotice" class="flex items-center gap-12px">
        <ElAlert
          class="min-w-0 flex-1"
          :type="noticeAlertType"
          :closable="false"
          show-icon
          :title="formNotice.title"
          :description="formNotice.description"
        />
        <ElButton
          v-if="canRetryFields"
          size="small"
          :loading="fieldsLoading"
          @click="loadCurrentFormFields({ force: true })"
        >
          重试
        </ElButton>
      </div>
      <span v-else class="text-12px text-[var(--el-text-color-secondary)]">
        {{ previewInstancesHint }}
      </span>
    </div>

    <div class="form-print__body min-h-0 flex-1 overflow-hidden">
      <PrintTemplateEditor
        class="h-full"
        :system-id="systemIdNum"
        :column-id="columnIdNum"
        :fields="fields"
        :form-title="displayTitle"
        :preview-instances="previewInstances"
        :has-form-definition="hasFormDefinition"
        @back="onBack"
        @reload-fields="() => loadCurrentFormFields({ force: true })"
      />
    </div>
  </div>
</template>
