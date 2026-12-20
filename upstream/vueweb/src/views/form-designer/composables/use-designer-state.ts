import { computed, reactive, ref } from 'vue';
import { ElMessage } from 'element-plus';
import { confirmDelete } from '@/hooks/common/confirm-delete';
import { findFieldReferrers } from '../utils/field-dependencies';
import { cloneFromPaletteItem } from '../modules/canvas/palette-clone';
import { applyRootFieldLayout } from '../modules/runtime/utils/grid-span';
import {
  type DesignerState,
  type FieldCatalogItem,
  type FieldSchema,
  type FieldType,
  type FormSchema,
  defaultFormSchema,
  newFieldId,
} from '../types/schema';
import type { FormSchemaPayload } from '../types/ai-schema';
import {
  buildSchemaFromState,
  getDefaultSpecialSettings,
  inflateFields,
} from '../utils/schema-state';
import {
  resolveDroppedField,
  resolveSingletonFieldCopyLimitMessage,
  resolveSingletonFieldLimitMessage,
} from '../utils/field-placement-rules';
import {
  retargetSubformColumnFormulas,
  retargetSubformLabelFormulas,
} from '../utils/subform-formula-ref-rename';

const state = reactive<DesignerState>({
  formSchema: structuredClone(defaultFormSchema.formSchema),
  fields: [],
  selectedFieldId: null,
});
const FULL_WIDTH_LOCKED_TYPES = new Set(['tabs', 'subform']);

const selectedWidgetId = ref('');
const savedSchemaText = ref('');

const selectedField = computed(() => findFieldById(selectedWidgetId.value, state.fields));
const selectedParent = computed(
  () => locateField(selectedWidgetId.value, state.fields)?.parent ?? null,
);
const isInsideSubform = computed(() => {
  const p = selectedParent.value;
  return p?.type === 'subform';
});

const schemaSnapshot = computed<FormSchema>(() => buildSchemaFromState(state));
const fullSchemaText = computed(() => JSON.stringify(schemaSnapshot.value, null, 2));

/** 表单名称在失焦时单独持久化到栏目表，不参与画布 dirty 对比 */
function buildDirtyComparableText(snapshot: FormSchema): string {
  const { title: _title, ...formSchemaWithoutTitle } = snapshot.formSchema;
  return JSON.stringify({
    ...snapshot,
    formSchema: formSchemaWithoutTitle,
    runtimeState: {
      ...snapshot.runtimeState,
      selectedFieldId: null,
    },
  });
}

const comparableSchemaText = computed(() => buildDirtyComparableText(schemaSnapshot.value));
const hasUnsavedChanges = computed(() => comparableSchemaText.value !== savedSchemaText.value);

function captureSavedSchema(): void {
  savedSchemaText.value = comparableSchemaText.value;
}

function resetDesignerState(): void {
  state.formSchema = structuredClone(defaultFormSchema.formSchema);
  state.fields = [];
  state.selectedFieldId = null;
  selectedWidgetId.value = '';
  savedSchemaText.value = '';
}

function applyFormSchema(next: FormSchema): void {
  state.formSchema = { ...next.formSchema };
  state.fields = inflateFields(next.fieldSchema || []);
}

function replaceAllFromAi(payload: FormSchemaPayload): void {
  applyFormSchema({
    formSchema: payload.schema.formSchema,
    fieldSchema: payload.schema.fieldSchema,
    runtimeState: payload.schema.runtimeState,
  });
  selectedWidgetId.value = payload.schema.runtimeState.selectedFieldId || '';
  captureSavedSchema();
}

function appendFromPalette(item: FieldCatalogItem): void {
  const field = cloneFromPaletteItem(item);
  const limitMessage = resolveSingletonFieldLimitMessage(state.fields, field.type);
  if (limitMessage) {
    ElMessage.warning(limitMessage);
    return;
  }
  applyRootFieldLayout(field, state.formSchema.layoutMode);
  state.fields.push(field);
  selectedWidgetId.value = field.id;
}

function onRootCanvasAdd(evt?: { newIndex?: number }): void {
  // 根画布列表由 DesignerCanvasShell 同步；此处初始化布局并选中。
  // 单例字段的落位拦截放在 DesignerCanvasShell：撤回要作用在它的本地列表上，改这里的 state.fields 拦不住
  const added = resolveDroppedField(state.fields, evt?.newIndex);
  if (!added) return;
  // 从多标签页等嵌套区拖入根列表时可能仍带 tabId；根级字段不应带 tabId，否则 tabs 的 children 重建会漏掉该节点
  added.tabId = null;
  applyRootFieldLayout(added, state.formSchema.layoutMode);
  selectedWidgetId.value = added.id;
}

function removeFieldById(id: string, list: FieldSchema[]): boolean {
  const i = list.findIndex((f) => f.id === id);
  if (i >= 0) {
    list.splice(i, 1);
    return true;
  }
  for (const f of list) {
    if (f.children?.length && removeFieldById(id, f.children)) return true;
  }
  return false;
}

async function removeWidget(id: string): Promise<void> {
  const referrers = findFieldReferrers(state.fields, id);
  if (referrers.length) {
    const accepted = await confirmDelete({
      title: '删除引用字段',
      message: `该字段被以下字段的公式或关联配置引用：${referrers.map((field) => field.label || field.id).join('、')}。删除后引用将失效，请修改相关配置。是否继续删除？`,
      confirmButtonText: '继续删除',
    });
    if (!accepted) return;
  }
  const removed = removeFieldById(id, state.fields);
  if (!removed) return;
  if (selectedWidgetId.value === id) selectedWidgetId.value = '';
}

function cloneFieldForDuplicate(field: FieldSchema): FieldSchema {
  function safeClone<T>(value: T): T {
    try {
      return structuredClone(value) as T;
    } catch {
      return JSON.parse(
        JSON.stringify(value, (_key, v) => {
          if (typeof v === 'function') return undefined;
          if (v && typeof v === 'object') {
            const tag = Object.prototype.toString.call(v);
            if (tag === '[object Window]' || tag === '[object HTMLDocument]') return undefined;
          }
          return v;
        }),
      ) as T;
    }
  }

  const duplicated = safeClone(field) as FieldSchema;

  // 副本必须清掉 code：留着就会和原字段共用同一个存储键，两个字段写同一份数据
  function renewIds(node: FieldSchema): void {
    node.id = newFieldId();
    node.code = '';
    node.children.forEach(renewIds);
  }

  renewIds(duplicated);
  return duplicated;
}

function duplicateFieldInList(id: string, list: FieldSchema[]): string | null {
  for (let i = 0; i < list.length; i += 1) {
    const current = list[i]!;
    if (current.id === id) {
      const duplicated = cloneFieldForDuplicate(current);
      list.splice(i + 1, 0, duplicated);
      return duplicated.id;
    }
    if (current.children?.length) {
      const insertedId = duplicateFieldInList(id, current.children);
      if (insertedId) return insertedId;
    }
  }
  return null;
}

function copyWidget(id: string): void {
  const source = findFieldById(id, state.fields);
  if (!source) return;
  const limitMessage = resolveSingletonFieldCopyLimitMessage(state.fields, source);
  if (limitMessage) {
    ElMessage.warning(limitMessage);
    return;
  }
  const insertedId = duplicateFieldInList(id, state.fields);
  if (!insertedId) return;
  selectedWidgetId.value = insertedId;
}

function findFieldById(id: string, fields: FieldSchema[]): FieldSchema | null {
  for (const field of fields) {
    if (field.id === id) return field;
    if (field.children?.length) {
      const child = findFieldById(id, field.children);
      if (child) return child;
    }
  }
  return null;
}

function locateField(
  id: string,
  fields: FieldSchema[],
  parent: FieldSchema | null = null,
): { field: FieldSchema; parent: FieldSchema | null } | null {
  for (const field of fields) {
    if (field.id === id) return { field, parent };
    if (field.children?.length) {
      const inner = locateField(id, field.children, field);
      if (inner) return inner;
    }
  }
  return null;
}

function locateFieldSlot(
  id: string,
  fields: FieldSchema[],
  parent: FieldSchema | null = null,
): { list: FieldSchema[]; index: number; parent: FieldSchema | null } | null {
  const index = fields.findIndex((field) => field.id === id);
  if (index >= 0) return { list: fields, index, parent };
  for (const field of fields) {
    if (field.children?.length) {
      const inner = locateFieldSlot(id, field.children, field);
      if (inner) return inner;
    }
  }
  return null;
}

/**
 * 在指定字段所在容器内、紧随其后插入一个新字段。
 * 供属性面板「填充到新字段」等场景使用：新字段必须与参照字段同容器（子表内即同一行的列）。
 */
function createFieldAfter(
  afterFieldId: string,
  init: { type: FieldType; label: string },
): FieldSchema | null {
  const slot = locateFieldSlot(afterFieldId, state.fields);
  if (!slot) return null;

  const inSubform = slot.parent?.type === 'subform';
  const field: FieldSchema = {
    id: newFieldId(),
    label: init.label || '未命名字段',
    type: init.type,
    span: inSubform ? '1/4' : '1/3',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: inSubform ? null : (slot.list[slot.index]?.tabId ?? null),
    specialSettings: getDefaultSpecialSettings(init.type),
    children: [],
  };

  if (!slot.parent) applyRootFieldLayout(field, state.formSchema.layoutMode);
  slot.list.splice(slot.index + 1, 0, field);
  return field;
}

function flattenFieldList(
  fields: FieldSchema[],
  bucket: Array<{ id: string; label: string; type: string }> = [],
) {
  fields.forEach((field) => {
    bucket.push({ id: field.id, label: field.label || field.id, type: field.type });
    if (field.children?.length) flattenFieldList(field.children, bucket);
  });
  return bucket;
}

function getFormulaFieldCandidates(excludeId: string) {
  return flattenFieldList(state.fields).filter((field) => field.id !== excludeId);
}

function getFormulaColumnSources(_excludeId: string) {
  const currentName = state.formSchema.title || '当前栏目';
  const staticNames = ['表单1', '未命名表单'];
  const names = [currentName, ...staticNames.filter((name) => name !== currentName)];
  return names.map((name, index) => ({
    id: index === 0 ? 'current' : `source_${index}`,
    name,
  }));
}

function getFormulaSourceFields(sourceId: string, excludeId: string) {
  const baseFields = getFormulaFieldCandidates(excludeId);
  if (sourceId === 'current') return baseFields;
  const source = getFormulaColumnSources(excludeId).find((item) => item.id === sourceId);
  const sourceName = source?.name || '其他栏目';
  return baseFields.map((field, index) => ({
    ...field,
    id: `${sourceId}_${field.id}`,
    label: index < 4 ? field.label : `${sourceName}${index - 3}`,
  }));
}

function ownerSubform(
  id: string,
  fields: FieldSchema[],
  owners: FieldSchema[] = [],
): FieldSchema | null {
  for (const field of fields) {
    if (field.id === id) {
      for (let index = owners.length - 1; index >= 0; index -= 1) {
        const owner = owners[index];
        if (owner?.type === 'subform') return owner;
      }
      return null;
    }
    if (field.children?.length) {
      const found = ownerSubform(id, field.children, [...owners, field]);
      if (found) return found;
    }
  }
  return null;
}

function retargetFormulasForLabelChange(
  target: FieldSchema,
  previousLabel: string,
  nextLabel: string,
): void {
  if (target.type === 'subform') {
    retargetSubformLabelFormulas(target, previousLabel, nextLabel);
    return;
  }
  const owner = ownerSubform(target.id, state.fields);
  if (owner) retargetSubformColumnFormulas(owner, previousLabel, nextLabel);
}

function updateField(fieldId: string, path: string, value: unknown): void {
  const target = findFieldById(fieldId, state.fields);
  if (!target) return;
  const previousLabel = path === 'label' ? String(target.label ?? '').trim() : '';
  if (FULL_WIDTH_LOCKED_TYPES.has(target.type)) {
    target.span = 'full';
    target.spanCustomized = false;
  }
  if (path === 'span' && FULL_WIDTH_LOCKED_TYPES.has(target.type)) return;
  if (path === 'span') target.spanCustomized = true;
  if (path === 'relationConfig' && value === undefined) {
    delete target.relationConfig;
    return;
  }
  const keys = path.split('.').filter(Boolean);
  if (!keys.length) return;
  let cursor: Record<string, unknown> = target as unknown as Record<string, unknown>;
  for (let i = 0; i < keys.length - 1; i += 1) {
    const key = keys[i]!;
    const next = cursor[key];
    if (!next || typeof next !== 'object') cursor[key] = {};
    cursor = cursor[key] as Record<string, unknown>;
  }
  cursor[keys[keys.length - 1]!] = value;
  if (FULL_WIDTH_LOCKED_TYPES.has(target.type)) {
    target.span = 'full';
    target.spanCustomized = false;
  }
  if (path === 'label' && typeof value === 'string') {
    retargetFormulasForLabelChange(target, previousLabel, value.trim());
  }
}

export function useDesignerState() {
  return {
    state,
    selectedWidgetId,
    savedSchemaText,
    selectedField,
    selectedParent,
    isInsideSubform,
    schemaSnapshot,
    fullSchemaText,
    comparableSchemaText,
    hasUnsavedChanges,
    captureSavedSchema,
    resetDesignerState,
    applyFormSchema,
    replaceAllFromAi,
    appendFromPalette,
    onRootCanvasAdd,
    removeWidget,
    copyWidget,
    findFieldById,
    locateField,
    createFieldAfter,
    getFormulaColumnSources,
    getFormulaSourceFields,
    updateField,
  };
}
