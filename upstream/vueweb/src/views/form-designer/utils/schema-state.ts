import {
  type DesignerState,
  FIELD_TYPE_LABEL_MAP,
  type FieldRelationConfig,
  type FieldSchema,
  type FieldSpecialSettings,
  type FieldType,
  type FormSchema,
  type PersistedFieldSchema,
} from '../types/schema';

const FULL_WIDTH_LOCKED_TYPES = new Set<FieldType>(['tabs', 'subform', 'divider']);

function normalizeSpecialSettings(
  type: FieldType,
  source: FieldSpecialSettings | undefined,
): FieldSpecialSettings {
  const base = getDefaultSpecialSettings(type);
  const merged = { ...base, ...(source || {}) };
  return merged;
}

function cloneSettings<T>(value: T): T {
  // structuredClone 在现代浏览器/Node 可用；否则退回 JSON 方式（仅用于纯数据对象）
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  const sc = (globalThis as any).structuredClone as undefined | ((v: unknown) => unknown);
  if (typeof sc === 'function') return sc(value) as T;
  return JSON.parse(JSON.stringify(value)) as T;
}

const STATIC_DEFAULTS: Partial<Record<FieldType, FieldSpecialSettings>> = {
  input_text: {
    placeholder: '请输入',
    maxLength: 50,
    formulaText: '',
    formulaMode: 'auto',
    defaultMode: 'custom',
    defaultValue: '',
    defaultLinkage: null,
    defaultFormulaText: '',
  },
  textarea: {
    placeholder: '请输入',
    rows: 4,
    defaultMode: 'custom',
    defaultValue: '',
    defaultLinkage: null,
    defaultFormulaText: '',
  },
  number: {
    placeholder: '请输入数字',
    precision: 0,
    numberFormat: 'number',
    keepDecimalDigits: false,
    showThousandsSeparator: false,
    formulaText: '',
    formulaMode: 'auto',
    defaultMode: 'custom',
    defaultValue: '',
    defaultLinkage: null,
    defaultFormulaText: '',
  },
  date_time: {
    format: 'YYYY-MM-DD',
    placeholder: '请选择日期',
    allowWeekdaysOnly: false,
    enableMinTime: false,
    enableMaxTime: false,
    defaultCurrentTime: false,
    formulaText: '',
    formulaMode: 'auto',
    defaultMode: 'custom',
    defaultValue: '',
    defaultLinkage: null,
    defaultFormulaText: '',
  },
  date_range: { format: 'YYYY-MM-DD', startPlaceholder: '开始日期', endPlaceholder: '结束日期' },
  select: {
    placeholder: '请选择',
    sourceMode: 'custom',
    enableOptionColor: true,
    options: [
      { label: '选项1', color: '#ef4444' },
      { label: '选项2', color: '#f59e0b' },
      { label: '选项3', color: '#22c55e' },
    ],
    defaultMode: 'custom',
    defaultValue: '',
    defaultLinkage: null,
    defaultFormulaText: '',
  },
  multi_select: {
    placeholder: '请选择',
    sourceMode: 'custom',
    enableOptionColor: true,
    options: [
      { label: '选项1', color: '#ef4444' },
      { label: '选项2', color: '#f59e0b' },
      { label: '选项3', color: '#22c55e' },
    ],
    defaultMode: 'custom',
    defaultValue: [],
    defaultLinkage: null,
    defaultFormulaText: '',
  },
  radio: {
    direction: 'vertical',
    enableOptionColor: false,
    options: [
      { label: '选项1', color: '#ef4444' },
      { label: '选项2', color: '#f59e0b' },
      { label: '选项3', color: '#22c55e' },
    ],
    defaultMode: 'custom',
    defaultValue: '',
    defaultLinkage: null,
    defaultFormulaText: '',
  },
  checkbox: {
    direction: 'vertical',
    enableOptionColor: false,
    options: [
      { label: '选项1', color: '#ef4444' },
      { label: '选项2', color: '#f59e0b' },
      { label: '选项3', color: '#22c55e' },
    ],
    defaultMode: 'custom',
    defaultValue: [],
    defaultLinkage: null,
    defaultFormulaText: '',
  },
  attachment: {
    placeholder: '上传附件',
    maxCount: 9,
    maxSizeMB: 20,
    allowedTypes: '.pdf,.doc,.docx,.xls,.xlsx,.zip',
    buttonText: '上传附件',
  },
  image_upload: {
    placeholder: '上传图片',
    maxCount: 9,
    maxSizeMB: 10,
    allowedTypes: '.jpg,.jpeg,.png,.gif,.webp',
    buttonText: '上传图片',
    displayMode: 'card',
    enableImageRecognition: false,
  },
  rich_text: { minHeight: 240 },
  divider: {
    styleType: 'jd-line-01',
    lineColor: '',
    titleColor: '',
    align: 'left',
    marginTop: 8,
    marginBottom: 8,
  },
  subform: {
    addable: true,
    deletable: true,
    addButtonText: '新增一行',
    emptyText: '拖拽左侧控件到这里，新增子表字段',
  },
  select_data: {
    sourceFormName: '请选择数据源表单',
    buttonText: '选择数据',
    placeholder: '请选择关联数据',
    displayFieldsText: '名称\n编码',
    selectedDisplayFields: ['名称', '编码'],
    formDisplayFields: [],
    formDisplayFieldIds: [],
    formDisplayConfigured: false,
    filterMatchMode: 'all',
    filters: [],
    mappingRules: [],
    sortField: '',
    sortOrder: 'asc',
    processConfigured: false,
    allowCreateSourceData: false,
    quickFilter: false,
  },
  query: {
    showTitle: true,
    sourceFormName: '请选择数据源表单',
    placeholder: '',
    allowMultiple: false,
    displayFieldsText: '',
    selectedDisplayFields: [],
    formDisplayFields: [],
    formDisplayFieldIds: [],
    formDisplayConfigured: false,
    filterMatchMode: 'all',
    filters: [],
    mappingRules: [],
    sortField: '',
    processConfigured: false,
    allowCreateSourceData: false,
    quickFilter: false,
  },
  tabs: {
    tabs: [
      { id: 'tab_1', label: '标签页1' },
      { id: 'tab_2', label: '标签页2' },
    ],
    activeTabId: 'tab_1',
    enableCustomColor: false,
    customColor: '#5F6FFF',
  },
  member_picker: {
    buttonText: '选择成员',
    scope: 'all_members',
    allowSelf: true,
    relatedDepartmentFieldId: '',
    customScopeMembers: [],
    defaultCurrentAccount: false,
  },
  member_multi: {
    buttonText: '选择成员',
    scope: 'all_members',
    allowSelf: true,
    relatedDepartmentFieldId: '',
    customScopeMembers: [],
  },
  department_picker: {
    buttonText: '选择部门',
    scope: 'all',
    allowSelectParent: true,
    defaultCurrentDepartment: false,
  },
  department_multi: {
    buttonText: '选择部门',
    scope: 'all',
    maxCount: 50,
    allowSelectParent: true,
  },
};

export function getDefaultSpecialSettings(type: FieldType): FieldSpecialSettings {
  if (type === 'serial_number')
    return {
      rules: [
        {
          id: `counter_${Date.now()}`,
          type: 'counter',
          digits: 5,
          fixedDigits: true,
          resetCycle: 'none',
          initialValue: 1,
        },
      ],
    };
  const preset = STATIC_DEFAULTS[type];
  return preset ? cloneSettings(preset) : {};
}

function mapPersistedFieldType(type: unknown): FieldType {
  const s = String(type || '').trim();
  if (s === 'relation_data') return 'query';
  if (s === 'relation_subtable') return 'subform';
  return s as FieldType;
}

/** 读写 fieldSchema JSON 时使用，避免保存后再打开丢失或未定义污染 */
export function normalizeRelationConfig(
  raw: FieldRelationConfig | undefined | null,
): FieldRelationConfig | undefined {
  if (!raw || typeof raw !== 'object') return undefined;
  const enabled = raw.enabled === true;
  const sourceFieldId = String(raw.sourceFieldId ?? '').trim();
  const sourceFieldKeyRaw = String(raw.sourceFieldKey ?? '').trim();
  const sourceFieldKey = sourceFieldKeyRaw || sourceFieldId;
  const value = String(raw.value ?? '').trim();
  if (!enabled && !sourceFieldId && !value) return undefined;
  return {
    enabled,
    sourceFieldId,
    sourceFieldKey,
    value,
  };
}

function hydrateField(field: FieldSchema): FieldSchema {
  const lockedFullWidth = FULL_WIDTH_LOCKED_TYPES.has(field.type);
  return {
    ...field,
    span: lockedFullWidth ? 'full' : field.span,
    spanCustomized: lockedFullWidth ? false : field.spanCustomized === true,
    visible: field.visible !== false,
    required: field.required === true,
    readonly: field.readonly === true,
    description: typeof field.description === 'string' ? field.description : '',
    subformWidth: field.subformWidth || 'standard',
    tabId: field.tabId || null,
    specialSettings: normalizeSpecialSettings(field.type, field.specialSettings),
    relationConfig: normalizeRelationConfig(field.relationConfig),
    children: Array.isArray(field.children) ? field.children.map(hydrateField) : [],
  };
}

export function inflateFields(fieldSchema: PersistedFieldSchema[]): FieldSchema[] {
  const records = Array.isArray(fieldSchema) ? [...fieldSchema] : [];
  records.sort((a, b) => Number(a.order || 0) - Number(b.order || 0));
  const map = new Map<string, FieldSchema>();
  records.forEach((item) => {
    const resolvedType = mapPersistedFieldType(item.type);
    const lockedFullWidth = FULL_WIDTH_LOCKED_TYPES.has(resolvedType);
    map.set(item.id, {
      id: item.id,
      code: typeof item.code === 'string' ? item.code.trim() : '',
      label: item.label || FIELD_TYPE_LABEL_MAP[resolvedType],
      type: resolvedType,
      span: lockedFullWidth ? 'full' : item.layoutSpan,
      spanCustomized: lockedFullWidth ? false : item.layoutSpanCustomized === true,
      required: item.required === true,
      readonly: item.readonly === true,
      visible: item.visible !== false,
      description: typeof item.description === 'string' ? item.description : '',
      subformWidth: item.subformWidth || 'standard',
      tabId: item.tabId || null,
      specialSettings: normalizeSpecialSettings(resolvedType, item.specialSettings),
      relationConfig: normalizeRelationConfig(item.relationConfig),
      children: [],
    });
  });

  const roots: FieldSchema[] = [];
  records.forEach((item) => {
    const field = map.get(item.id);
    if (!field) return;
    if (item.parentId && map.has(item.parentId)) map.get(item.parentId)?.children.push(field);
    else roots.push(field);
  });
  return roots.map(hydrateField);
}

const CODE_SEQ_PATTERN = /^field_(\d+)$/;

export interface FieldCodeAllocator {
  next: () => string;
  /** 已发放到的序号，存回表单配置供下次保存接着往后发 */
  watermark: () => number;
}

/**
 * 字段 code 发号器。
 *
 * code 是数据存储键，一旦发出去就不能再变、也不能给别的字段用，
 * 所以这里只认已占用的号和历史水位线，永远往后发。
 */
export function createFieldCodeAllocator(
  fields: FieldSchema[],
  bucket: PersistedFieldSchema[] = [],
  seed = 0,
): FieldCodeAllocator {
  const used = new Set<string>();
  let seq = Number.isFinite(seed) && seed > 0 ? Math.trunc(seed) : 0;

  const take = (raw: string | undefined): void => {
    const code = String(raw || '').trim();
    if (!code) return;
    used.add(code);
    const matched = CODE_SEQ_PATTERN.exec(code);
    if (matched) seq = Math.max(seq, Number(matched[1]));
  };

  const walk = (list: FieldSchema[]): void => {
    list.forEach((field) => {
      take(field.code);
      if (field.children?.length) walk(field.children);
    });
  };

  walk(fields);
  bucket.forEach((item) => take(item.code));

  return {
    next: () => {
      do {
        seq += 1;
      } while (used.has(`field_${seq}`));
      const code = `field_${seq}`;
      used.add(code);
      return code;
    },
    watermark: () => seq,
  };
}

interface FlattenContext {
  bucket: PersistedFieldSchema[];
  allocateCode: () => string;
}

export function flattenFields(
  fields: FieldSchema[],
  bucket: PersistedFieldSchema[] = [],
  allocateCode: () => string = createFieldCodeAllocator(fields, bucket).next,
) {
  pushFields(fields, { bucket, allocateCode }, null);
  return bucket;
}

function pushFields(fields: FieldSchema[], ctx: FlattenContext, parentId: string | null): void {
  const { bucket, allocateCode } = ctx;
  fields.forEach((field) => {
    const normalizedRelation = normalizeRelationConfig(field.relationConfig);
    bucket.push({
      id: field.id,
      parentId,
      order: bucket.length + 1,
      code: String(field.code || '').trim() || allocateCode(),
      label: field.label,
      type: field.type,
      typeLabel: FIELD_TYPE_LABEL_MAP[field.type],
      layoutSpan: field.span,
      effectiveSpan: field.span,
      layoutSpanCustomized: field.spanCustomized === true,
      required: field.required,
      readonly: field.readonly,
      visible: field.visible,
      description: field.description,
      subformWidth: field.subformWidth,
      tabId: field.tabId || null,
      specialSettings: field.specialSettings || {},
      placeholder: String(field.specialSettings?.placeholder ?? ''),
      maxLength:
        field.type === 'input_text' ? Number(field.specialSettings?.maxLength ?? 50) : undefined,
      ...(normalizedRelation ? { relationConfig: normalizedRelation } : {}),
    });
    if (field.children?.length) pushFields(field.children, ctx, field.id);
  });
}

export function buildSchemaFromState(state: DesignerState): FormSchema {
  const allocator = createFieldCodeAllocator(
    state.fields,
    [],
    Number(state.formSchema?.fieldCodeSeq) || 0,
  );
  const fieldSchema = flattenFields(state.fields, [], allocator.next);
  return {
    formSchema: { ...state.formSchema, fieldCodeSeq: allocator.watermark() },
    fieldSchema,
    runtimeState: {
      selectedFieldId: state.selectedFieldId,
      visibleFieldCount: fieldSchema.filter((item) => item.visible).length,
    },
  };
}
