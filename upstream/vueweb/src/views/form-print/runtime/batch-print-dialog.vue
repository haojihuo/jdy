<script setup lang="ts">
/**
 * Cube 数据管理「批量打印」弹窗。
 * 仅承载打印逻辑；Cube 只负责打开并传入 systemId/columnId/selectedRowIds。
 */
import { computed, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import {
  type FormInstanceItem,
  getFormInstanceDetail,
  getFormInstancePage,
} from '@/service/api/form-designer';
import StandardDialog from '@/components/common/standard-dialog.vue';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import PrintPreviewDialog from '@/views/form-print/editor/components/print-preview-dialog.vue';
import { analyzeFieldMismatch } from '@/views/form-print/editor/utils/field-mismatch';
import {
  getFormDefinitionSchema,
  peekFormDefinitionSchemaCache,
} from '@/views/form-print/service/form-definition';
import { getPrintTemplate, listPrintTemplates } from '@/views/form-print/service/print-template';
import type { PrintTemplateListItem } from '@/views/form-print/service/print-template-types';
import { assertTemplateData, mapPool } from '@/views/form-print/service/batch-utils';
import { apiErrorMessage } from '@/views/form-print/service/http';
import {
  isNoFormDefinitionError,
  noticeNoDefinition,
} from '@/views/form-print/service/user-facing-messages';
import type { FormInstanceData } from '@/views/form-print/types/instance';

defineOptions({ name: 'FormPrintBatchPrintDialog' });

const visible = defineModel<boolean>({ required: true });

const props = withDefaults(
  defineProps<{
    systemId?: number | null;
    columnId?: number | null;
    selectedRowIds?: number[];
    formName?: string;
  }>(),
  {
    systemId: null,
    columnId: null,
    selectedRowIds: () => [],
    formName: '',
  },
);

const DETAIL_CONCURRENCY = 8;
const MAX_PAGES = 20;

const loading = ref(false);
const preparing = ref(false);
const templates = ref<PrintTemplateListItem[]>([]);
const selectedTemplateId = ref<number | null>(null);

const fields = ref<PersistedFieldSchema[]>([]);
const previewVisible = ref(false);
const previewTemplateData = ref<ReturnType<typeof assertTemplateData> | null>(null);
const previewTemplateName = ref('');
const previewTemplateId = ref<number | null>(null);
const previewBatch = ref<FormInstanceData[]>([]);

const selectedCount = computed(() => props.selectedRowIds?.length ?? 0);

const canPrepare = computed(
  () =>
    Boolean(props.systemId) &&
    Boolean(props.columnId) &&
    selectedCount.value > 0 &&
    selectedTemplateId.value !== null &&
    selectedTemplateId.value !== undefined &&
    !loading.value &&
    !preparing.value,
);

function closeDialog(): void {
  visible.value = false;
}

function normalizeSubformValues(raw: unknown): Record<string, Array<Record<string, unknown>>> {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return {};
  const out: Record<string, Array<Record<string, unknown>>> = {};
  for (const [key, value] of Object.entries(raw as Record<string, unknown>)) {
    out[key] = Array.isArray(value) ? (value as Array<Record<string, unknown>>) : [];
  }
  return out;
}

async function loadTemplates(): Promise<void> {
  const systemId = props.systemId;
  const columnId = props.columnId;
  templates.value = [];
  selectedTemplateId.value = null;

  if (!systemId || !columnId) {
    ElMessage.warning('缺少系统或栏目信息，无法加载打印模板');
    return;
  }

  loading.value = true;
  try {
    const list = await listPrintTemplates(systemId, columnId);
    templates.value = list;
    const defaultTpl = list.find((t) => t.is_default) ?? list[0];
    selectedTemplateId.value = defaultTpl?.id ?? null;
    // 默认模板立刻预取，缩短首次「预览打印」等待
    if (defaultTpl?.id) {
      void getPrintTemplate(defaultTpl.id, systemId).catch(() => undefined);
    }
  } catch {
    ElMessage.warning('打印模板列表暂时不可用，请稍后重试或先在打印配置页确认模板');
  } finally {
    loading.value = false;
  }
}

function itemNeedsSubformDetail(item: FormInstanceItem): boolean {
  const subs = item.subforms;
  if (!subs || typeof subs !== 'object') return false;
  return Object.values(subs).some((s) => (s?.line_count ?? 0) > 0);
}

function instanceFromListItem(item: FormInstanceItem): FormInstanceData {
  return {
    root_values: item.root_values ?? {},
    subform_values: {},
    meta: {
      created_by: item.created_by ?? null,
      created_at: item.created_at ?? null,
      updated_at: item.updated_at ?? null,
      index_id: item.index_id ?? null,
      mongo_instance_id: item.mongo_instance_id ?? null,
    },
  };
}

async function collectSelectedInstances(
  systemId: number,
  columnId: number,
  definitionId: number,
): Promise<FormInstanceData[]> {
  const wanted = new Set(
    (props.selectedRowIds ?? []).filter((id) => Number.isFinite(id) && id > 0),
  );
  if (!wanted.size) return [];

  const matched: FormInstanceItem[] = [];
  const remaining = new Set(wanted);
  let page = 1;
  let lastPage = 1;
  let hitPageCap = false;

  while (page <= lastPage && remaining.size > 0) {
    if (page > MAX_PAGES) {
      hitPageCap = true;
      break;
    }
    const res = await getFormInstancePage({
      system_id: systemId,
      column_id: columnId,
      definition_id: definitionId,
      page,
      per_page: 100,
    });
    lastPage = Math.max(1, res.pagination?.last_page ?? 1);
    for (const item of res.items ?? []) {
      if (remaining.has(item.index_id)) {
        matched.push(item);
        remaining.delete(item.index_id);
      }
    }
    page += 1;
  }

  if (!matched.length) {
    const hint = hitPageCap ? `（当前仅扫描前 ${MAX_PAGES} 页列表，约 ${MAX_PAGES * 100} 条）` : '';
    throw new Error(`未找到勾选行对应的表单实例${hint}，请刷新列表后重试`);
  }

  if (remaining.size > 0) {
    const sample = [...remaining].slice(0, 5).join('、');
    const more = remaining.size > 5 ? '…' : '';
    const capHint = hitPageCap ? `；列表仅扫描前 ${MAX_PAGES} 页，靠后的勾选可能匹配不到` : '';
    ElMessage.warning(
      `勾选 ${wanted.size} 条，仅匹配到 ${matched.length} 条（未匹配 id：${sample}${more}${capHint}），将按已匹配数据打印`,
    );
  }

  // 列表接口已带 root_values；无子表行时不必再打 N 次详情（常见超时点）
  // 仍按 matched 原顺序组装，避免「无子表先打、有子表后打」打乱勾选顺序
  const needDetailItems = matched.filter(itemNeedsSubformDetail);
  const detailByIndexId = new Map<
    number,
    | {
        ok: true;
        root_values: Record<string, unknown>;
        subform_values: Record<string, unknown>;
        meta: {
          created_by: number | null;
          created_at: string | null;
          updated_at: string | null;
          index_id: number | null;
          mongo_instance_id: string | null;
        };
      }
    | { ok: false; fallback: ReturnType<typeof instanceFromListItem> }
  >();

  if (needDetailItems.length) {
    const details = await mapPool(needDetailItems, DETAIL_CONCURRENCY, async (item) => {
      try {
        const detail = await getFormInstanceDetail({
          system_id: systemId,
          column_id: columnId,
          definition_id: definitionId,
          mongo_instance_id: item.mongo_instance_id,
        });
        return { ok: true as const, item, detail };
      } catch (err: unknown) {
        return {
          ok: false as const,
          item,
          error: err instanceof Error ? err.message : '详情拉取失败',
          fallback: instanceFromListItem(item),
        };
      }
    });

    const failed = details.filter((d) => !d.ok);
    for (const d of details) {
      if (d.ok) {
        detailByIndexId.set(d.item.index_id, {
          ok: true,
          root_values: d.detail.root_values ?? {},
          subform_values: normalizeSubformValues(d.detail.subform_values),
          meta: {
            created_by: d.detail.created_by ?? null,
            created_at: d.detail.created_at ?? null,
            updated_at: d.detail.updated_at ?? null,
            index_id: d.detail.index_id ?? null,
            mongo_instance_id: d.detail.mongo_instance_id ?? null,
          },
        });
      } else {
        detailByIndexId.set(d.item.index_id, { ok: false, fallback: d.fallback });
      }
    }

    if (failed.length) {
      const sample = failed
        .slice(0, 8)
        .map((f) => String(f.item.index_id))
        .join('、');
      const more = failed.length > 8 ? '…' : '';
      ElMessage.warning({
        message: `部分实例详情失败 ${failed.length} 条（id：${sample}${more}），已用列表主表数据打印`,
        duration: 8000,
      });
    }
  }

  const batch = matched.map((item) => {
    if (!itemNeedsSubformDetail(item)) {
      return instanceFromListItem(item);
    }
    const got = detailByIndexId.get(item.index_id);
    if (!got) return instanceFromListItem(item);
    if (got.ok) {
      return {
        root_values: got.root_values,
        subform_values: got.subform_values,
        meta: got.meta,
      };
    }
    return got.fallback;
  });

  if (!batch.length) {
    throw new Error('实例详情全部拉取失败，请稍后重试');
  }

  return batch;
}

async function onPreviewPrint(): Promise<void> {
  const systemId = props.systemId;
  const columnId = props.columnId;
  const templateId = selectedTemplateId.value;
  if (!systemId || !columnId || templateId === null || templateId === undefined) return;

  if (selectedCount.value > 50) {
    ElMessage.warning('单次批量打印最多 50 条，请减少勾选后重试');
    return;
  }

  preparing.value = true;
  try {
    // 定义 schema 优先用短缓存，与模板/单据并行，少一轮串行等待
    const cachedDef = peekFormDefinitionSchemaCache(systemId, columnId);
    const defPromise = cachedDef
      ? Promise.resolve(cachedDef)
      : getFormDefinitionSchema({ system_id: systemId, column_id: columnId });

    const def = await defPromise;
    const definitionId = def.definition?.id;
    if (!definitionId || definitionId <= 0) {
      const tip = noticeNoDefinition();
      ElMessage.warning(`${tip.title}：请先在表单设计器保存后再批量打印`);
      return;
    }
    fields.value = def.fields;

    const [tpl, batch] = await Promise.all([
      getPrintTemplate(templateId, systemId),
      collectSelectedInstances(systemId, columnId, definitionId),
    ]);

    const tplData = assertTemplateData(tpl?.data);
    const mismatch = analyzeFieldMismatch(tplData, fields.value);
    if (mismatch.missing.length) {
      const names = mismatch.missing
        .slice(0, 8)
        .map((m) => m.display)
        .join('、');
      const more = mismatch.missing.length > 8 ? '…' : '';
      try {
        await ElMessageBox.confirm(
          `所选模板有 ${mismatch.missing.length} 处字段与当前表单不匹配（${names}${more}）。继续预览可能导致空白，是否仍要继续？`,
          '字段不匹配',
          {
            type: 'warning',
            confirmButtonText: '仍要预览',
            cancelButtonText: '取消',
            closeOnClickModal: false,
          },
        );
      } catch {
        return;
      }
    }

    previewTemplateData.value = tplData;
    previewTemplateName.value = tpl.template?.name || props.formName || '批量打印';
    previewTemplateId.value = tpl.template?.id ?? templateId;
    previewBatch.value = batch;
    previewVisible.value = true;
  } catch (e: unknown) {
    if (isNoFormDefinitionError(e)) {
      ElMessage.warning('当前栏目还没有表单，请先在表单设计器保存后再批量打印');
    } else {
      const raw = e instanceof Error && e.message.trim() ? e.message.trim() : '';
      const detail = raw || apiErrorMessage(e);
      const isTimeout = /timeout|超时|ECONNABORTED/i.test(detail);
      ElMessage.warning(
        isTimeout
          ? '准备批量打印超时，请稍后重试；也可先减少勾选条数再试。'
          : detail && detail !== '请求失败'
            ? `准备批量打印失败：${detail}`
            : '准备批量打印失败，请稍后重试',
      );
      if (import.meta.env.DEV) {
        console.warn('[batch-print] prepare failed', e);
      }
    }
  } finally {
    preparing.value = false;
  }
}

watch(visible, (open) => {
  if (open) {
    previewVisible.value = false;
    previewTemplateData.value = null;
    previewBatch.value = [];
    void loadTemplates();
  }
});

/** 选中模板后后台预取详情，点「预览打印」时尽量命中 60s 缓存 */
watch(selectedTemplateId, (id) => {
  const systemId = props.systemId;
  if (!id || !systemId) return;
  void getPrintTemplate(id, systemId).catch(() => {
    /* 预取失败不打扰；真正准备时再报错 */
  });
});

watch(previewVisible, (open) => {
  if (!open) {
    previewBatch.value = [];
  }
});
</script>

<template>
  <StandardDialog v-model="visible" title="批量打印" width="640px">
    <div class="batch-print">
      <p class="batch-print__meta">
        <span v-if="formName" class="batch-print__form">{{ formName }}</span>
        <span>已选 {{ selectedCount }} 条</span>
      </p>

      <div class="batch-print__field">
        <div class="batch-print__label">打印模板</div>
        <ElSelect
          v-model="selectedTemplateId"
          class="batch-print__select"
          filterable
          clearable
          :loading="loading"
          placeholder="请选择打印模板"
        >
          <ElOption
            v-for="tpl in templates"
            :key="tpl.id"
            :label="tpl.is_default ? `${tpl.name}（默认）` : tpl.name"
            :value="tpl.id"
          />
        </ElSelect>
      </div>

      <p v-if="!loading && templates.length === 0" class="batch-print__empty">
        当前表单还没有打印模板。请先到栏目配置打开「打印模板」，新建或选用一套后再回来批量打印。
      </p>
      <p v-else class="batch-print__hint">
        将按所选模板连续预览已勾选的单据，字段码分别绑定对应单据。确认预览无误后，点击「浏览器打印」；如需
        PDF，请在浏览器打印窗口选择「另存为 PDF」。
      </p>
    </div>

    <template #footer>
      <ElButton @click="closeDialog">关闭</ElButton>
      <ElButton type="primary" :loading="preparing" :disabled="!canPrepare" @click="onPreviewPrint">
        预览并打印
      </ElButton>
    </template>
  </StandardDialog>

  <PrintPreviewDialog
    v-if="previewTemplateData"
    v-model="previewVisible"
    dialog-title="打印预览"
    :template-data="previewTemplateData"
    :template-name="previewTemplateName"
    :template-id="previewTemplateId"
    :system-id="systemId"
    :fields="fields"
    :instance-batch="previewBatch"
    preview-record-source="selected"
  />
</template>

<style scoped>
.batch-print {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.batch-print__meta {
  margin: 0;
  display: flex;
  flex-wrap: wrap;
  gap: 8px 16px;
  color: var(--el-text-color-regular);
  font-size: 13px;
}

.batch-print__form {
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.batch-print__field {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.batch-print__label {
  font-size: 13px;
  color: var(--el-text-color-regular);
}

.batch-print__select {
  width: 100%;
}

.batch-print__hint,
.batch-print__empty {
  margin: 0;
  max-width: 100%;
  font-size: 12px;
  line-height: 1.5;
  color: var(--el-text-color-secondary);
  overflow-wrap: anywhere;
  word-break: break-word;
}

.batch-print__empty {
  color: var(--el-color-warning-dark-2);
}
</style>
