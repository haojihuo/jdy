import { isFormulaField } from '@/features/formula-editor/runtime';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import { resolveCubeFieldKey } from './form-runtime-adapter';

export { resolveCubeFieldKey };

/** 子表单元格可编辑类型（与 use-system-manage-page 保持一致） */
export const SUBFORM_SUPPORTED_CELL_TYPES = new Set([
  'input_text',
  'textarea',
  'number',
  'date_time',
  'date_range',
  'radio',
  'checkbox',
  'select',
  'multi_select',
  'attachment',
  'image_upload',
  'member_picker',
  'member_multi',
  'department_picker',
  'department_multi',
  'select_data',
  'data_select',
]);

export type CubeFieldOption = {
  label: string;
  value: string;
  color?: string;
};

/** 与 payload / detail / 子表明细兼容的 Cube 字段树节点 */
export type CubeFieldSchemaNode = {
  key: string;
  schemaFieldId: string;
  schemaFieldCode: string;
  label: string;
  type: string;
  visible: boolean;
  readonly: boolean;
  /** 只读限制交互，但当前人员/部门默认值仍需保存。 */
  persistReadonlyOrgDefault?: boolean;
  options: CubeFieldOption[];
  enableOptionColor?: boolean;
  subformCellUnsupported?: boolean;
  tabsNestedPlaceholder?: boolean;
  tabsTabList?: Array<{ id: string; label: string }>;
  tabsPaneFieldsByTabId?: Record<string, CubeFieldSchemaNode[]>;
  subformColumnFields?: CubeFieldSchemaNode[];
  subformDefaultRows?: number;
  subformMinRows?: number;
};

export type CubeFieldSchemaWalkOptions = {
  /** 仅过滤顶层不可见字段 */
  filterInvisibleRoots?: boolean;
  /** 查看模式：整表强制只读 */
  dialogReadonly?: boolean;
};

export type CubeFieldSchemaWalkVisitContext = {
  depth: number;
  containerKind: 'root' | 'tabs-pane' | 'subform-column';
  tabId?: string;
};

/** 与 property-registry 别名、旧数据一致 */
export function normalizeCubeFieldType(type: unknown): string {
  const s = String(type ?? '').trim();
  if (!s) return '';
  const key = s.toLowerCase().replace(/-/g, '_');
  if (key === 'richtext' || key === 'rich_text') return 'rich_text';
  return s;
}

export function resolveCubeFieldVisible(field: PersistedFieldSchema): boolean {
  return field.visible !== false;
}

export function resolveCubeFieldReadonly(
  field: PersistedFieldSchema,
  options?: Pick<CubeFieldSchemaWalkOptions, 'dialogReadonly'>,
): boolean {
  if (options?.dialogReadonly) return true;
  const schemaReadonly = field.readonly === true;
  const ss = (field.specialSettings || {}) as Record<string, unknown>;
  return schemaReadonly || isFormulaField(ss);
}

function isBlankParentId(parentId: string | null | undefined): boolean {
  return parentId === null || parentId === undefined || String(parentId).trim() === '';
}

function getRootFields(fieldSchema: PersistedFieldSchema[]): PersistedFieldSchema[] {
  return fieldSchema.filter((field) => isBlankParentId(field.parentId));
}

function getChildFields(
  fieldSchema: PersistedFieldSchema[],
  parentId: string,
): PersistedFieldSchema[] {
  return fieldSchema
    .filter((field) => field.parentId === parentId)
    .sort((a, b) => (Number(a.order) || 0) - (Number(b.order) || 0));
}

function getSpecialSettings(field: PersistedFieldSchema): Record<string, unknown> {
  return (field.specialSettings || {}) as Record<string, unknown>;
}

function resolveFieldOptions(field: PersistedFieldSchema): CubeFieldOption[] {
  const ss = getSpecialSettings(field);
  const raw = ss.options;
  if (!Array.isArray(raw)) return [];
  return raw.map((opt, index) => {
    const item = (opt || {}) as Record<string, unknown>;
    const base: CubeFieldOption = {
      label: String(item.label || `选项${index + 1}`),
      value: String(item.value || item.label || `option_${index + 1}`),
    };
    const c = item.color;
    if (typeof c === 'string' && c.trim()) {
      return { ...base, color: c.trim() };
    }
    return base;
  });
}

function resolveEnableOptionColorFlag(
  field: PersistedFieldSchema,
  canonicalType: string,
): boolean | undefined {
  if (
    canonicalType !== 'radio' &&
    canonicalType !== 'checkbox' &&
    canonicalType !== 'select' &&
    canonicalType !== 'multi_select'
  ) {
    return undefined;
  }
  return getSpecialSettings(field).enableOptionColor === true ? true : undefined;
}

function toOptionalNumber(value: unknown): number | undefined {
  if (value === null || value === undefined || value === '') return undefined;
  const n = Number(value);
  return Number.isFinite(n) ? n : undefined;
}

function clampSubformInitialRowCount(
  defaultRows: number,
  minRows: number,
  maxRows: number,
): number {
  let n = defaultRows;
  if (!Number.isFinite(n) || n < 1) n = 1;
  n = Math.max(minRows, Math.floor(n));
  if (Number.isFinite(maxRows) && maxRows >= 1) {
    n = Math.min(n, Math.floor(maxRows));
  }
  return n;
}

export function resolveSubformRowBoundsFromSettings(ss: Record<string, unknown>): {
  subformDefaultRows: number;
  subformMinRows: number;
} {
  const minRows = Math.max(1, Math.floor(toOptionalNumber(ss.minRows) ?? 1));
  let defaultRows = toOptionalNumber(ss.defaultRows);
  if (defaultRows === undefined || !Number.isFinite(defaultRows)) defaultRows = 1;
  defaultRows = Math.max(1, Math.floor(defaultRows));

  const maxRaw = toOptionalNumber(ss.maxRows);
  const maxRows =
    maxRaw !== undefined && Number.isFinite(maxRaw) && maxRaw >= 1
      ? Math.floor(maxRaw)
      : Number.POSITIVE_INFINITY;

  return {
    subformDefaultRows: clampSubformInitialRowCount(defaultRows, minRows, maxRows),
    subformMinRows: minRows,
  };
}

function resolveTabsTabList(
  specialSettings: Record<string, unknown>,
): Array<{ id: string; label: string }> {
  const rawTabsCfg = Array.isArray(specialSettings.tabs)
    ? (specialSettings.tabs as Array<{ id?: string; label?: string }>)
    : [];
  if (rawTabsCfg.length > 0) {
    return rawTabsCfg.map((t, idx) => ({
      id: String(t?.id ?? '').trim() || `tab_${idx + 1}`,
      label: String(t?.label ?? '').trim() || `标签页${idx + 1}`,
    }));
  }
  return [
    { id: 'tab_1', label: '标签页1' },
    { id: 'tab_2', label: '标签页2' },
  ];
}

export function isSubformCellUnsupported(
  canonicalType: string,
  meta?: { nestedUnderTabs?: boolean; inSubformColumn?: boolean },
): boolean {
  if (meta?.inSubformColumn && (canonicalType === 'subform' || canonicalType === 'tabs')) {
    return true;
  }
  if (meta?.nestedUnderTabs && canonicalType === 'tabs') {
    return true;
  }
  if (meta?.inSubformColumn) {
    return !SUBFORM_SUPPORTED_CELL_TYPES.has(canonicalType);
  }
  return false;
}

type BuildNodeMeta = {
  nestedUnderTabs?: boolean;
  inSubformColumn?: boolean;
  containerReadonly?: boolean;
};

type CubeFieldSchemaBuildContext = {
  fieldSchema: PersistedFieldSchema[];
  options: CubeFieldSchemaWalkOptions;
  meta?: BuildNodeMeta;
};

function buildCubeFieldSchemaBase(
  field: PersistedFieldSchema,
  options: CubeFieldSchemaWalkOptions,
  meta?: BuildNodeMeta,
): Omit<CubeFieldSchemaNode, 'tabsTabList' | 'tabsPaneFieldsByTabId' | 'subformColumnFields'> {
  const canonicalType = normalizeCubeFieldType(field.type);
  const enableOptionColor = resolveEnableOptionColorFlag(field, canonicalType);
  const readonly =
    Boolean(meta?.containerReadonly) ||
    resolveCubeFieldReadonly(field, { dialogReadonly: options.dialogReadonly });
  const unsupported = isSubformCellUnsupported(canonicalType, meta);

  return {
    key: resolveCubeFieldKey(field),
    schemaFieldId: field.id,
    schemaFieldCode: String(field.code ?? '').trim(),
    label: field.label || field.code || '未命名字段',
    type: canonicalType,
    options: resolveFieldOptions(field),
    visible: resolveCubeFieldVisible(field),
    readonly,
    ...(!isFormulaField(field.specialSettings || {}) &&
    ((canonicalType === 'member_picker' && Boolean(field.specialSettings?.defaultCurrentAccount)) ||
      (canonicalType === 'department_picker' &&
        field.specialSettings?.defaultCurrentDepartment === true))
      ? { persistReadonlyOrgDefault: true }
      : {}),
    ...(enableOptionColor !== undefined ? { enableOptionColor } : {}),
    ...(unsupported ? { subformCellUnsupported: true } : {}),
  };
}

function buildTabsSectionNode(
  field: PersistedFieldSchema,
  ctx: CubeFieldSchemaBuildContext,
): CubeFieldSchemaNode {
  const { fieldSchema, options, meta } = ctx;
  const specialSettings = getSpecialSettings(field);
  const base = buildCubeFieldSchemaBase(field, options, meta);
  const tabsTabList = resolveTabsTabList(specialSettings);
  const tabsPaneFieldsByTabId: Record<string, CubeFieldSchemaNode[]> = {};

  for (const tab of tabsTabList) {
    const rows = fieldSchema
      .filter((item) => item.parentId === field.id && String(item.tabId ?? '').trim() === tab.id)
      .sort((a, b) => (Number(a.order) || 0) - (Number(b.order) || 0));
    tabsPaneFieldsByTabId[tab.id] = rows
      .map((rowItem) =>
        buildCubeFieldSchemaNode(rowItem, {
          fieldSchema,
          options,
          meta: {
            nestedUnderTabs: true,
            inSubformColumn: meta?.inSubformColumn,
            containerReadonly: base.readonly,
          },
        }),
      )
      .filter((node): node is CubeFieldSchemaNode => node !== null);
  }

  return {
    ...base,
    tabsTabList,
    tabsPaneFieldsByTabId,
  };
}

function buildSubformSectionNode(
  field: PersistedFieldSchema,
  ctx: CubeFieldSchemaBuildContext,
): CubeFieldSchemaNode {
  const { fieldSchema, options, meta } = ctx;
  const specialSettings = getSpecialSettings(field);
  const base = buildCubeFieldSchemaBase(field, options, meta);
  const containerReadonly = base.readonly === true;
  const children = getChildFields(fieldSchema, field.id);

  const subformColumnFields = children
    .map((rowItem) =>
      buildCubeFieldSchemaNode(rowItem, {
        fieldSchema,
        options,
        meta: {
          nestedUnderTabs: meta?.nestedUnderTabs,
          inSubformColumn: true,
          containerReadonly,
        },
      }),
    )
    .filter((node): node is CubeFieldSchemaNode => node !== null)
    .map((col) => {
      const unsupported =
        col.subformCellUnsupported === true || !SUBFORM_SUPPORTED_CELL_TYPES.has(col.type);
      return {
        ...col,
        readonly: Boolean(col.readonly) || containerReadonly,
        subformCellUnsupported: unsupported,
      };
    });

  const bounds = resolveSubformRowBoundsFromSettings(specialSettings);

  return {
    ...base,
    subformColumnFields,
    ...bounds,
  };
}

function buildCubeFieldSchemaNode(
  field: PersistedFieldSchema,
  ctx: CubeFieldSchemaBuildContext,
): CubeFieldSchemaNode | null {
  const { options, meta } = ctx;
  const canonicalType = normalizeCubeFieldType(field.type);
  const key = resolveCubeFieldKey(field);
  if (!key) return null;

  if (meta?.inSubformColumn && (canonicalType === 'subform' || canonicalType === 'tabs')) {
    return {
      ...buildCubeFieldSchemaBase(field, options, meta),
      subformCellUnsupported: true,
    };
  }

  if (meta?.nestedUnderTabs && canonicalType === 'tabs') {
    return {
      ...buildCubeFieldSchemaBase(field, options, meta),
      type: 'tabs',
      tabsNestedPlaceholder: true,
      readonly: true,
    };
  }

  if (canonicalType === 'tabs' && !meta?.nestedUnderTabs) {
    return buildTabsSectionNode(field, ctx);
  }

  if (canonicalType === 'subform') {
    return buildSubformSectionNode(field, ctx);
  }

  return buildCubeFieldSchemaBase(field, options, meta);
}

/** 基于 fieldSchema 构建 Cube 字段树 */
export function buildCubeFieldSchemaTree(
  fieldSchema: PersistedFieldSchema[],
  options: CubeFieldSchemaWalkOptions = {},
): CubeFieldSchemaNode[] {
  const schema = Array.isArray(fieldSchema) ? fieldSchema : [];
  const roots = getRootFields(schema)
    .map((field) => buildCubeFieldSchemaNode(field, { fieldSchema: schema, options }))
    .filter((node): node is CubeFieldSchemaNode => node !== null);

  if (options.filterInvisibleRoots === false) {
    return roots;
  }

  return roots.filter((node) => node.visible && Boolean(node.key));
}

/** 是否存在可弹框编辑的可见根字段 */
export function hasVisibleCubeFields(fieldSchema: PersistedFieldSchema[]): boolean {
  const schema = Array.isArray(fieldSchema) ? fieldSchema : [];
  return buildCubeFieldSchemaTree(schema).length > 0;
}

/** 扁平化可持久化 schema walker 字段节点 */
export function getPersistableCubeFieldNodesFromSchema(
  fieldSchema: PersistedFieldSchema[],
): CubeFieldSchemaNode[] {
  const schema = Array.isArray(fieldSchema) ? fieldSchema : [];
  return flattenPersistableCubeFieldNodes(buildCubeFieldSchemaTree(schema));
}

/** 扁平化可提交叶子（跳过 tabs 容器；含 tab 内字段） */
export function flattenPersistableCubeFieldNodes(
  nodes: CubeFieldSchemaNode[],
): CubeFieldSchemaNode[] {
  const out: CubeFieldSchemaNode[] = [];
  for (const node of nodes) {
    if (node.type === 'tabs') {
      if (!node.tabsNestedPlaceholder) {
        for (const tab of node.tabsTabList || []) {
          const pane = node.tabsPaneFieldsByTabId?.[tab.id] || [];
          out.push(...flattenPersistableCubeFieldNodes(pane));
        }
      }
    } else {
      out.push(node);
    }
  }
  return out;
}

/** 按 cube key 查找字段（含 tabs 内嵌套） */
export function findCubeFieldSchemaNodeByKey(
  nodes: CubeFieldSchemaNode[],
  key: string,
): CubeFieldSchemaNode | null {
  for (const node of nodes) {
    if (node.key === key) return node;
    if (node.type === 'tabs' && !node.tabsNestedPlaceholder) {
      for (const tab of node.tabsTabList || []) {
        const found = findCubeFieldSchemaNodeByKey(node.tabsPaneFieldsByTabId?.[tab.id] || [], key);
        if (found) return found;
      }
    }
  }
  return null;
}

function visitCubeFieldSchemaNodes(
  nodes: CubeFieldSchemaNode[],
  visitor: {
    enter?: (node: CubeFieldSchemaNode, ctx: CubeFieldSchemaWalkVisitContext) => void;
    leave?: (node: CubeFieldSchemaNode, ctx: CubeFieldSchemaWalkVisitContext) => void;
    leaf?: (node: CubeFieldSchemaNode, ctx: CubeFieldSchemaWalkVisitContext) => void;
  },
  ctx: CubeFieldSchemaWalkVisitContext,
): void {
  for (const node of nodes) {
    visitor.enter?.(node, ctx);

    if (node.type === 'tabs' && !node.tabsNestedPlaceholder) {
      for (const tab of node.tabsTabList || []) {
        const paneCtx: CubeFieldSchemaWalkVisitContext = {
          depth: ctx.depth + 1,
          containerKind: 'tabs-pane',
          tabId: tab.id,
        };
        visitCubeFieldSchemaNodes(node.tabsPaneFieldsByTabId?.[tab.id] || [], visitor, paneCtx);
      }
    } else if (node.type === 'subform') {
      const columnCtx: CubeFieldSchemaWalkVisitContext = {
        depth: ctx.depth + 1,
        containerKind: 'subform-column',
      };
      visitCubeFieldSchemaNodes(node.subformColumnFields || [], visitor, columnCtx);
    } else if (node.type !== 'divider' && node.type !== 'query') {
      visitor.leaf?.(node, ctx);
    }

    visitor.leave?.(node, ctx);
  }
}

/**
 * 统一遍历 fieldSchema 树。
 * 默认构建规则与 buildCubeFieldSchemaTree 一致。
 */
export function walkCubeFieldSchema(
  fieldSchema: PersistedFieldSchema[],
  visitor: {
    enter?: (node: CubeFieldSchemaNode, ctx: CubeFieldSchemaWalkVisitContext) => void;
    leave?: (node: CubeFieldSchemaNode, ctx: CubeFieldSchemaWalkVisitContext) => void;
    leaf?: (node: CubeFieldSchemaNode, ctx: CubeFieldSchemaWalkVisitContext) => void;
  },
  options: CubeFieldSchemaWalkOptions = {},
): void {
  const tree = buildCubeFieldSchemaTree(fieldSchema, options);
  visitCubeFieldSchemaNodes(tree, visitor, { depth: 0, containerKind: 'root' });
}
