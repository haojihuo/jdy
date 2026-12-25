import type {
  FormDesignerDisplayFieldItem,
  FormInstanceDetailRes,
  FormInstanceItem,
} from '@/service/api/form-designer';
import {
  getFormDesignerDisplayFields,
  getFormInstanceDetail,
  getFormInstancePage,
  queryFormInstances,
} from '@/service/api/form-designer';
import type { FieldSchema } from '../types/schema';
import { getSubformRowId } from './subform-row-identity';
import { applyDefaultFormulasToDialogModel } from './default-value-formula-runtime';
import {
  type DefaultLinkageConfig,
  applyStaticDefaultToRecord,
  coerceDefaultValueByFieldType,
  hasEffectiveModelValueForCustomDefault,
  parseDefaultLinkageConfig,
  resolveCustomDefaultValue,
} from './default-value-utils';
import {
  type SelectDataFilterEvalContext,
  buildLinkageServerQuery,
  extractFieldValueFromDetail,
  indexDisplayFieldItems,
  instanceMatchesSelectDataFilters,
  itemToDetailShape,
} from './select-data-runtime-utils';

export {
  coerceDefaultValueByFieldType,
  hasEffectiveModelValueForCustomDefault,
  resolveDefaultCurrentTimeFromField,
} from './default-value-utils';

export function resolveCustomDefaultFromField(field: FieldSchema): unknown {
  const mode = String(field.specialSettings.defaultMode ?? 'none');
  if (mode !== 'custom') return undefined;
  return resolveCustomDefaultValue(field.type, field.specialSettings);
}

export function resolveCustomDefaultFromDialogField(field: Record<string, unknown>): unknown {
  const specialSettings = (field.specialSettings ?? {}) as Record<string, unknown>;
  const mode = String(specialSettings.defaultMode ?? 'none');
  if (mode !== 'custom') return undefined;
  return resolveCustomDefaultValue(String(field.type ?? ''), specialSettings);
}

function buildDialogFieldBySchemaId(
  dialogFields: Array<Record<string, unknown>>,
): Map<string, Record<string, unknown>> {
  const map = new Map<string, Record<string, unknown>>();
  for (const field of dialogFields) {
    const schemaId = String(field.schemaFieldId ?? '').trim();
    if (schemaId) map.set(schemaId, field);
  }
  return map;
}

function flattenDialogFields(
  fields: Array<Record<string, unknown>>,
  out: Array<Record<string, unknown>> = [],
): Array<Record<string, unknown>> {
  for (const field of fields) {
    if (String(field.type) === 'divider') {
      /* skip */
    } else if (String(field.type) === 'tabs' && !field.tabsNestedPlaceholder) {
      const tabList = field.tabsTabList as Array<{ id: string }> | undefined;
      const panes = field.tabsPaneFieldsByTabId as
        | Record<string, Array<Record<string, unknown>>>
        | undefined;
      for (const tab of tabList || []) {
        flattenDialogFields(panes?.[tab.id] || [], out);
      }
    } else if (String(field.type) !== 'subform') {
      out.push(field);
    }
  }
  return out;
}

function isDefaultLinkageConfiguredSafe(
  config: DefaultLinkageConfig | null | undefined,
): config is DefaultLinkageConfig {
  if (!config) return false;
  if (config.sourceSystemId <= 0 || config.sourceColumnId <= 0) return false;
  if (!config.sourceFieldId && !config.sourceDisplayPath) return false;
  return true;
}

type LinkageDisplayFieldsRes = {
  items: FormDesignerDisplayFieldItem[];
  definitionId: number | null;
};

/**
 * 一次联动刷新内共享的取数缓存：多个联动字段指向同一张源表单时只请求一次。
 * 只在单次刷新内存活，故源表单改了字段或数据不会读到过期内容。
 */
export interface LinkageFetchCache {
  displayFields: Map<string, Promise<LinkageDisplayFieldsRes>>;
  instances: Map<string, Promise<{ items: FormInstanceItem[]; complete: boolean }>>;
  details: Map<string, Promise<FormInstanceDetailRes[]>>;
}

export function createLinkageFetchCache(): LinkageFetchCache {
  return { displayFields: new Map(), instances: new Map(), details: new Map() };
}

function linkageSourceKey(linkage: DefaultLinkageConfig, definitionId?: number): string {
  return `${linkage.sourceSystemId}:${linkage.sourceColumnId}:${definitionId ?? ''}`;
}

async function loadLinkageDisplayFields(
  linkage: DefaultLinkageConfig,
  cache?: LinkageFetchCache,
): Promise<LinkageDisplayFieldsRes> {
  if (linkage.sourceSystemId <= 0 || linkage.sourceColumnId <= 0) {
    return { items: [], definitionId: null };
  }
  const key = linkageSourceKey(linkage);
  const cached = cache?.displayFields.get(key);
  if (cached) return cached;

  const task = getFormDesignerDisplayFields({
    system_id: linkage.sourceSystemId,
    column_id: linkage.sourceColumnId,
  }).then((res) => ({
    items: res.items ?? [],
    definitionId: Number(res.definition_id ?? 0) || null,
  }));
  cache?.displayFields.set(key, task);
  return task;
}

async function loadLinkageInstanceItems(
  linkage: DefaultLinkageConfig,
  definitionId: number,
  cache?: LinkageFetchCache,
): Promise<{ items: FormInstanceItem[]; complete: boolean }> {
  const key = linkageSourceKey(linkage, definitionId);
  const cached = cache?.instances.get(key);
  if (cached) return cached;

  const task = getFormInstancePage({
    definition_id: definitionId,
    system_id: linkage.sourceSystemId,
    column_id: linkage.sourceColumnId,
    page: 1,
    per_page: 100,
  }).then((res) => {
    const items = res.items ?? [];
    const pagination = res.pagination;
    const complete = pagination
      ? pagination.last_page <= 1 && pagination.total <= items.length
      : items.length < 100;
    return { items, complete };
  });
  cache?.instances.set(key, task);
  return task;
}

/** 列表接口只返回主表字段，联动读到子表列时才需要逐条取详情 */
function linkageNeedsSubformValues(input: {
  linkage: DefaultLinkageConfig;
  sourceItem: FormDesignerDisplayFieldItem;
  byId: Map<string, FormDesignerDisplayFieldItem>;
  byPath: Map<string, FormDesignerDisplayFieldItem>;
}): boolean {
  if (input.sourceItem.subform_field_id) return true;
  return input.linkage.filters.some((filter) => {
    const item =
      (filter.sourceFieldId ? input.byId.get(filter.sourceFieldId) : undefined) ||
      (filter.sourceDisplayPath ? input.byPath.get(filter.sourceDisplayPath) : undefined);
    return Boolean(item?.subform_field_id);
  });
}

async function fetchLinkageCandidateDetails(input: {
  linkage: DefaultLinkageConfig;
  definitionId: number | null;
  needsSubformValues: boolean;
  cache?: LinkageFetchCache;
}): Promise<{ details: FormInstanceDetailRes[]; complete: boolean }> {
  const resolvedDefId = input.definitionId;
  if (!resolvedDefId || resolvedDefId <= 0) return { details: [], complete: false };

  const { items, complete } = await loadLinkageInstanceItems(
    input.linkage,
    resolvedDefId,
    input.cache,
  );
  // 只匹配、只读取主表字段时，列表里的 root_values 就够用，可省掉每条一次的详情请求
  if (!input.needsSubformValues) {
    return { details: items.map((item) => itemToDetailShape(item)), complete };
  }

  const key = linkageSourceKey(input.linkage, resolvedDefId);
  const cached = input.cache?.details.get(key);
  if (cached) return { details: await cached, complete: complete && items.length <= 30 };

  // 列表没有子表数据，详情失败时不能用列表判断无匹配或空值。
  const task = Promise.all(
    items.slice(0, 30).map((item) =>
      getFormInstanceDetail({
        definition_id: resolvedDefId,
        mongo_instance_id: item.mongo_instance_id,
        system_id: input.linkage.sourceSystemId,
        column_id: input.linkage.sourceColumnId,
      }),
    ),
  );
  input.cache?.details.set(key, task);
  return { details: await task, complete: complete && items.length <= 30 };
}

function findMatchingLinkageDetail(
  details: FormInstanceDetailRes[],
  ctxBase: Omit<SelectDataFilterEvalContext, 'detail'>,
): FormInstanceDetailRes | undefined {
  return details.find((detail) =>
    instanceMatchesSelectDataFilters({
      ...ctxBase,
      detail,
    }),
  );
}

/** 最近一页里没有匹配、源表又不止一页时，让服务端在全部数据里按条件找最近创建的一条 */
async function queryMatchingLinkageDetail(
  source: {
    linkage: DefaultLinkageConfig;
    definitionId: number;
    sourceItem: FormDesignerDisplayFieldItem;
  },
  ctxBase: Omit<SelectDataFilterEvalContext, 'detail'>,
): Promise<Pick<FormInstanceDetailRes, 'root_values' | 'subform_values'> | undefined> {
  const { linkage, definitionId, sourceItem } = source;
  const plan = buildLinkageServerQuery({
    sourceItem,
    filters: ctxBase.filters,
    filterMatchMode: ctxBase.matchMode,
    fieldById: ctxBase.fieldById,
    fieldByPath: ctxBase.fieldByPath,
    currentFormModel: ctxBase.currentFormModel,
    dialogFieldBySchemaId: ctxBase.dialogFieldBySchemaId,
  });
  if (plan.kind === 'empty') return undefined;
  const res = await queryFormInstances({
    ...plan.query,
    definition_id: definitionId,
    system_id: linkage.sourceSystemId,
    column_id: linkage.sourceColumnId,
    page: 1,
    per_page: 1,
  });
  const item = res.items?.[0];
  return item && { root_values: item.root_values ?? {}, subform_values: item.subform_values ?? {} };
}

/** 查询完成后写回目标字段。keep 表示配置无效或筛选条件已变，不能拿来清空。请求失败会抛出，同样不写回。 */
export type LinkageApplyResult = { action: 'write'; value: unknown } | { action: 'keep' };

function readLinkageFilterSnapshot(
  linkage: DefaultLinkageConfig,
  model: Record<string, unknown>,
): string {
  return linkage.filters
    .map((filter) => {
      const target =
        filter.valueType === 'form_field' && filter.targetFieldId
          ? serializeLinkageDependencyValue(model[filter.targetFieldId])
          : serializeLinkageDependencyValue(filter.staticValue);
      return [filter.sourceFieldId, filter.operator, target].join('~');
    })
    .join('|');
}

function writeResolvedLinkageValue(
  target: Record<string, unknown>,
  key: string,
  result: LinkageApplyResult,
): void {
  if (result.action === 'write' && key) target[key] = result.value;
}

export async function resolveDefaultLinkageValue(input: {
  linkage: DefaultLinkageConfig | null | undefined;
  targetFieldType: string;
  currentFormModel: Record<string, unknown>;
  dialogFields: Array<Record<string, unknown>>;
  cache?: LinkageFetchCache;
}): Promise<LinkageApplyResult> {
  const linkage = input.linkage ? parseDefaultLinkageConfig(input.linkage) : null;
  if (!isDefaultLinkageConfiguredSafe(linkage)) return { action: 'keep' };

  // 这次请求只对调用当时的筛选条件负责。条件在取数期间变了，就不能把旧结果写回去。
  const filterSnapshot = readLinkageFilterSnapshot(linkage, input.currentFormModel);
  const filtersStillCurrent = (): boolean =>
    readLinkageFilterSnapshot(linkage, input.currentFormModel) === filterSnapshot;

  const { items: displayFields, definitionId } = await loadLinkageDisplayFields(
    linkage,
    input.cache,
  );
  if (!filtersStillCurrent()) return { action: 'keep' };

  const { byId, byPath } = indexDisplayFieldItems(displayFields);
  const flatDialogFields = flattenDialogFields(input.dialogFields);
  const dialogFieldBySchemaId = buildDialogFieldBySchemaId(flatDialogFields);

  const sourceItem =
    (linkage.sourceFieldId ? byId.get(linkage.sourceFieldId) : undefined) ||
    (linkage.sourceDisplayPath ? byPath.get(linkage.sourceDisplayPath) : undefined);
  if (!sourceItem) return { action: 'keep' };

  const resolvedDefId = definitionId ?? linkage.sourceDefinitionId;
  if (!resolvedDefId || resolvedDefId <= 0) return { action: 'keep' };

  const { details, complete } = await fetchLinkageCandidateDetails({
    linkage,
    definitionId: resolvedDefId,
    needsSubformValues: linkageNeedsSubformValues({ linkage, sourceItem, byId, byPath }),
    cache: input.cache,
  });
  if (!filtersStillCurrent()) return { action: 'keep' };

  const ctxBase: Omit<SelectDataFilterEvalContext, 'detail'> = {
    filters: linkage.filters,
    matchMode: linkage.filterMatchMode,
    fieldById: byId,
    fieldByPath: byPath,
    currentFormModel: input.currentFormModel,
    dialogFieldBySchemaId,
  };
  let matched: Pick<FormInstanceDetailRes, 'root_values' | 'subform_values'> | undefined =
    findMatchingLinkageDetail(details, ctxBase);
  if (!matched && !complete) {
    matched = await queryMatchingLinkageDetail(
      { linkage, definitionId: resolvedDefId, sourceItem },
      ctxBase,
    );
    if (!filtersStillCurrent()) return { action: 'keep' };
  }
  const raw = matched ? extractFieldValueFromDetail(matched, sourceItem) : undefined;
  return {
    action: 'write',
    value: coerceDefaultValueByFieldType(raw, input.targetFieldType),
  };
}

export const RUNTIME_LINKAGE_DEBOUNCE_MS = 200;

/** 控制静态默认值的写入范围。缺省时主表字段和全部子表行都会补。 */
export interface ApplyCustomDefaultsOptions {
  /** 主表、标签页字段是否写入静态默认值。 */
  includeRootFields?: boolean;
  /** 子表行过滤器。缺省时每一行都写入。 */
  includeRow?: (row: object) => boolean;
}

/** 子表只给已存在的行补列默认值；行本身由子表容器按 defaultRows 创建 */
function applyCustomDefaultsToSubformRows(
  subform: FieldSchema,
  model: Record<string, unknown>,
  options?: ApplyCustomDefaultsOptions,
): void {
  const rows = model[subform.id];
  if (!Array.isArray(rows)) return;
  const columns = (subform.children ?? []).filter(
    (child) => child.type !== 'divider' && child.type !== 'query',
  );
  for (const row of rows) {
    if (row && typeof row === 'object' && (options?.includeRow?.(row) ?? true)) {
      for (const column of columns) {
        applyStaticDefaultToRecord(column, row as Record<string, unknown>);
      }
    }
  }
}

export function applyCustomDefaultsToModel(
  fields: FieldSchema[],
  model: Record<string, unknown>,
  options?: ApplyCustomDefaultsOptions,
): void {
  const includeRootFields = options?.includeRootFields !== false;
  for (const field of fields) {
    if (field.type === 'tabs' && field.children?.length) {
      applyCustomDefaultsToModel(field.children, model, options);
    } else if (field.type === 'subform') {
      applyCustomDefaultsToSubformRows(field, model, options);
    } else if (includeRootFields && field.type !== 'divider' && field.type !== 'query') {
      applyStaticDefaultToRecord(field, model);
    }
  }
}

/**
 * Runtime 适配：filter 评估读 model[field.id]，不写 field.key。
 * 子表列也要登记，否则过滤条件引用同子表的列时取不到值（逐行求值时行内值会覆盖同名键）。
 */
function buildRuntimeLinkageDialogFields(fields: FieldSchema[]): Array<Record<string, unknown>> {
  const out: Array<Record<string, unknown>> = [];

  function walk(list: FieldSchema[]): void {
    for (const field of list) {
      if (field.type === 'tabs' && field.children?.length) {
        walk(field.children);
      } else if (field.type === 'subform') {
        if (field.children?.length) walk(field.children);
      } else if (field.type !== 'divider' && field.type !== 'query') {
        out.push({
          schemaFieldId: field.id,
          key: field.id,
          type: field.type,
          specialSettings: field.specialSettings,
        });
      }
    }
  }

  walk(fields);
  return out;
}

function collectRuntimeLinkageTargetFields(
  fields: FieldSchema[],
  out: FieldSchema[] = [],
): FieldSchema[] {
  for (const field of fields) {
    if (field.type === 'tabs' && field.children?.length) {
      collectRuntimeLinkageTargetFields(field.children, out);
    } else if (field.type !== 'subform' && field.type !== 'divider' && field.type !== 'query') {
      if (String(field.specialSettings.defaultMode ?? '') === 'linkage') {
        out.push(field);
      }
    }
  }
  return out;
}

type SubformLinkageTarget = {
  subform: FieldSchema;
  /** 该子表内配了数据联动的列 */
  columns: FieldSchema[];
};

function collectRuntimeSubformLinkageTargets(
  fields: FieldSchema[],
  out: SubformLinkageTarget[] = [],
): SubformLinkageTarget[] {
  for (const field of fields) {
    if (field.type === 'subform') {
      const columns = (field.children ?? []).filter(
        (child) => String(child.specialSettings.defaultMode ?? '') === 'linkage',
      );
      if (columns.length) out.push({ subform: field, columns });
    } else if (field.type === 'tabs' && field.children?.length) {
      collectRuntimeSubformLinkageTargets(field.children, out);
    }
  }
  return out;
}

/**
 * 子表行的过滤上下文：主表值 + 当前行同表列（行内值按列 id 覆盖）。
 * 读的是当前对象，取数期间行或主表被改掉时，过期请求能发现条件已经变了。
 */
function buildSubformRowLinkageModel(
  model: Record<string, unknown>,
  row: Record<string, unknown>,
): Record<string, unknown> {
  return new Proxy(row, {
    get(target, key, receiver) {
      if (typeof key === 'string' && Object.hasOwn(target, key)) {
        return Reflect.get(target, key, receiver);
      }
      if (typeof key === 'string' && Object.hasOwn(model, key)) {
        return model[key];
      }
      return undefined;
    },
  });
}

type RuntimeLinkageTarget = {
  record: Record<string, unknown>;
  context: Record<string, unknown>;
};

async function resolveAndWriteRuntimeLinkage(input: {
  field: FieldSchema;
  target: RuntimeLinkageTarget;
  getCurrentTarget: () => RuntimeLinkageTarget | undefined;
  dialogFields: Array<Record<string, unknown>>;
  cache: LinkageFetchCache;
}): Promise<void> {
  const { field, target, dialogFields, cache } = input;
  const linkage = parseDefaultLinkageConfig(field.specialSettings.defaultLinkage);
  if (!isDefaultLinkageConfiguredSafe(linkage)) return;
  const snapshot = readLinkageFilterSnapshot(linkage, target.context);
  const result = await resolveDefaultLinkageValue({
    linkage,
    targetFieldType: field.type,
    currentFormModel: target.context,
    dialogFields,
    cache,
  });
  const current = input.getCurrentTarget();
  if (current && readLinkageFilterSnapshot(linkage, current.context) === snapshot) {
    writeResolvedLinkageValue(current.record, field.id, result);
  }
}

function subformLinkageScope(subformId: string, rowId: number): string {
  return JSON.stringify([subformId, rowId]);
}

/** 子表列的数据联动：对每一行独立取数并写回该行 */
function buildSubformLinkageTasks(input: {
  fields: FieldSchema[];
  model: Record<string, unknown>;
  getCurrentModel: () => Record<string, unknown> | undefined;
  dialogFields: Array<Record<string, unknown>>;
  cache: LinkageFetchCache;
  shouldRefresh: (scopeKey: string, fieldId: string) => boolean;
}): Array<Promise<void>> {
  const targets = collectRuntimeSubformLinkageTargets(input.fields);

  const tasks: Array<Promise<void>> = [];
  const pushRowTasks = (
    row: unknown,
    rowIndex: number,
    { subform, columns }: SubformLinkageTarget,
  ): void => {
    if (!row || typeof row !== 'object') return;
    const rowRecord = row as Record<string, unknown>;
    const rowId = getSubformRowId(rowRecord);
    const scopeKey = subformLinkageScope(subform.id, rowId);
    const target = {
      record: rowRecord,
      context: buildSubformRowLinkageModel(input.model, rowRecord),
    };
    const getCurrentTarget = (): RuntimeLinkageTarget | undefined => {
      const currentModel = input.getCurrentModel();
      const rows = currentModel?.[subform.id];
      if (!currentModel || !Array.isArray(rows)) return undefined;
      const isSameRow = (item: unknown): item is Record<string, unknown> =>
        Boolean(item && typeof item === 'object' && getSubformRowId(item) === rowId);
      const indexedRow: unknown = rows[rowIndex];
      const currentRow = isSameRow(indexedRow) ? indexedRow : rows.find(isSameRow);
      if (!currentRow) return undefined;
      return { record: currentRow, context: buildSubformRowLinkageModel(currentModel, currentRow) };
    };
    for (const column of columns.filter((field) => input.shouldRefresh(scopeKey, field.id))) {
      tasks.push(
        resolveAndWriteRuntimeLinkage({
          field: column,
          target,
          getCurrentTarget,
          dialogFields: input.dialogFields,
          cache: input.cache,
        }),
      );
    }
  };

  for (const target of targets) {
    const rows = input.model[target.subform.id];
    if (Array.isArray(rows)) {
      rows.forEach((row, index) => pushRowTasks(row, index, target));
    }
  }

  return tasks;
}

function serializeLinkageDependencyValue(value: unknown): string {
  if (value === null || value === undefined) return '';
  if (typeof value === 'object') {
    try {
      return JSON.stringify(value);
    } catch {
      return '';
    }
  }
  return String(value);
}

/**
 * 联动取数只依赖过滤条件引用的那几个字段，据此生成签名。
 * 运行态是「任意字段变化就调度一次刷新」，若不比签名，改动无关字段、
 * 甚至联动自己写回目标字段，都会再请求一遍源表单。
 * 目标字段是否为空也计入签名：用户手动清空后仍会重新取数回填，与既有行为一致。
 */
function linkageTargetKey(scopeKey: string, fieldId: string): string {
  return JSON.stringify([scopeKey, fieldId]);
}

export function buildRuntimeLinkageDependencySignatures(
  fields: FieldSchema[],
  model: Record<string, unknown>,
  options?: { filtersOnly?: boolean },
): ReadonlyMap<string, string> {
  const parts = new Map<string, string>();

  const appendPart = (input: {
    field: FieldSchema;
    scopeKey: string;
    valueModel: Record<string, unknown>;
  }): void => {
    const linkage = parseDefaultLinkageConfig(input.field.specialSettings.defaultLinkage);
    if (isDefaultLinkageConfiguredSafe(linkage)) {
      const filterParts = linkage.filters.map((filter) => {
        const target =
          filter.valueType === 'form_field' && filter.targetFieldId
            ? serializeLinkageDependencyValue(input.valueModel[filter.targetFieldId])
            : filter.staticValue;
        return [filter.sourceFieldId, filter.sourceDisplayPath, filter.operator, target].join('~');
      });
      parts.set(
        linkageTargetKey(input.scopeKey, input.field.id),
        [
          linkage.sourceSystemId,
          linkage.sourceColumnId,
          linkage.sourceDefinitionId,
          linkage.sourceFieldId,
          linkage.sourceDisplayPath,
          linkage.filterMatchMode,
          !options?.filtersOnly &&
            hasEffectiveModelValueForCustomDefault(input.valueModel[input.field.id]),
          filterParts.join('|'),
        ].join('#'),
      );
    }
  };

  for (const field of collectRuntimeLinkageTargetFields(fields)) {
    appendPart({ field, scopeKey: 'root', valueModel: model });
  }

  // 子表列逐行取数，签名要按行展开，否则改某一行的引用字段不会触发刷新
  for (const target of collectRuntimeSubformLinkageTargets(fields)) {
    const rows = model[target.subform.id];
    if (Array.isArray(rows)) {
      rows.forEach((row) => {
        if (row && typeof row === 'object') {
          const rowModel = buildSubformRowLinkageModel(model, row as Record<string, unknown>);
          for (const column of target.columns) {
            appendPart({
              field: column,
              scopeKey: subformLinkageScope(target.subform.id, getSubformRowId(row)),
              valueModel: rowModel,
            });
          }
        }
      });
    }
  }

  return parts;
}

export function buildRuntimeLinkageDependencySignature(
  fields: FieldSchema[],
  model: Record<string, unknown>,
): string {
  const signatures = buildRuntimeLinkageDependencySignatures(fields, model);
  return signatures.size ? JSON.stringify([...signatures]) : '';
}

export async function applyDefaultLinkagesToRuntimeModel(
  fields: FieldSchema[],
  model: Record<string, unknown>,
  options?: {
    changedTargets?: ReadonlySet<string>;
    getCurrentModel?: () => Record<string, unknown> | undefined;
  },
): Promise<void> {
  const linkageFields = collectRuntimeLinkageTargetFields(fields);
  const subformTargets = collectRuntimeSubformLinkageTargets(fields);
  if (!linkageFields.length && !subformTargets.length) return;

  const dialogFields = buildRuntimeLinkageDialogFields(fields);
  const cache = createLinkageFetchCache();
  const { changedTargets, getCurrentModel = () => model } = options ?? {};
  const shouldRefresh = (scopeKey: string, fieldId: string) =>
    !changedTargets || changedTargets.has(linkageTargetKey(scopeKey, fieldId));
  // 等本轮其他字段写回结束后再释放刷新队列，避免新旧两轮交错。
  const results = await Promise.allSettled([
    ...linkageFields.map(async (field) => {
      if (!shouldRefresh('root', field.id)) return;
      await resolveAndWriteRuntimeLinkage({
        field,
        target: { record: model, context: model },
        getCurrentTarget: () => {
          const current = getCurrentModel();
          return current ? { record: current, context: current } : undefined;
        },
        dialogFields,
        cache,
      });
    }),
    ...buildSubformLinkageTasks({
      fields,
      model,
      getCurrentModel,
      dialogFields,
      cache,
      shouldRefresh,
    }),
  ]);
  const failure = results.find((result) => result.status === 'rejected');
  if (failure?.status === 'rejected') throw failure.reason;
}

async function applyLinkageDefaultForField(input: {
  field: Record<string, unknown>;
  model: Record<string, unknown>;
  dialogFields: Array<Record<string, unknown>>;
  cache?: LinkageFetchCache;
}): Promise<void> {
  const specialSettings = (input.field.specialSettings ?? {}) as Record<string, unknown>;
  if (String(specialSettings.defaultMode ?? '') !== 'linkage') return;
  const linkage = parseDefaultLinkageConfig(specialSettings.defaultLinkage);
  const key = String(input.field.key ?? '');
  if (!key) return;
  const result = await resolveDefaultLinkageValue({
    linkage,
    targetFieldType: String(input.field.type ?? ''),
    currentFormModel: input.model,
    dialogFields: input.dialogFields,
    cache: input.cache,
  });
  writeResolvedLinkageValue(input.model, key, result);
}

export async function applyDefaultLinkagesToDialogModel(input: {
  dialogFields: Array<Record<string, unknown>>;
  model: Record<string, unknown>;
}): Promise<void> {
  const linkageFields = input.dialogFields.filter((field) => {
    const specialSettings = (field.specialSettings ?? {}) as Record<string, unknown>;
    return String(specialSettings.defaultMode ?? '') === 'linkage';
  });
  const cache = createLinkageFetchCache();
  await Promise.all(
    linkageFields.map((field) =>
      applyLinkageDefaultForField({
        field,
        model: input.model,
        dialogFields: input.dialogFields,
        cache,
      }),
    ),
  );
}

export async function applyDefaultValuesToDialogModel(input: {
  dialogFields: Array<Record<string, unknown>>;
  model: Record<string, unknown>;
  schemaFields?: FieldSchema[];
}): Promise<void> {
  await applyDefaultFormulasToDialogModel({
    dialogFields: input.dialogFields,
    model: input.model,
    schemaFields: input.schemaFields ?? [],
  });
  await applyDefaultLinkagesToDialogModel({
    dialogFields: input.dialogFields,
    model: input.model,
  });
}
