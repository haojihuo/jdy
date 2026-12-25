import type { AiParamSpec, AiParamType, AiTool } from '@/service/api/ai-tools';
import type { ExtCardOutput } from '@/service/api/ext-build';
import {
  FIELD_TYPE_LABEL_MAP,
  type FieldSchema,
  type FieldType,
  type FormSchema,
  type PersistedFieldSchema,
  newFieldId,
} from '@/views/form-designer/types/schema';
import { createFieldCodeAllocator, flattenFields, getDefaultSpecialSettings } from '@/views/form-designer/utils/schema-state';
import { applyRootFieldLayout } from '@/views/form-designer/modules/runtime/utils/grid-span';
import { AI_BINDINGS_KEY, type AiBinding, type AiBindingInput, createAiBindingId, fieldCanFeedParam, fieldCanReceiveParam, fieldSupportsAiBindings } from '../shared/binding';
import { isFileInput, isPhotoInput } from './view-model';

/**
 * 把扩展挂到一张表单上：先算出「会多哪几项、哪几项会自动填」给人看，点确认才真的改。
 *
 * 直接在存下来的那份表单定义上加，不经过设计器的「读进来补缺省值再写回去」：
 * 原有的每一项原样不动（类型、必填、公式、默认值、选项、位置、已经挂的扩展都不变），只做两件事——
 *   1. 在最后面加新的项；2. 在照片那一项的 aiBindings 后面追加一条。
 * 纯函数，attach-plan.test.ts 直接跑。
 */

export const NEW = 'new';
/** 不填 / 运行时现问 / 整张表单 */
/** 不能用空串：下拉框会把空串当成没选，显示「请选择」 */
export const SKIP = '__skip__';
export const PROMPT = 'prompt';
export const RECORD = 'record';

export interface AttachOption {
  value: string;
  label: string;
  /** 选它之前要知道的事：有公式、已经被别的扩展填 */
  note?: string;
}

export interface AttachInputRow {
  key: string;
  label: string;
  type: AiParamType;
  required: boolean;
  options: AttachOption[];
  choice: string;
}

export interface AttachOutputRow {
  key: string;
  label: string;
  type: AiParamType;
  judgement: boolean;
  options: AttachOption[];
  choice: string;
  /** 本来能对上、但不替用户做主的原因 */
  note: string;
}

export interface AttachPlan {
  inputs: AttachInputRow[];
  outputs: AttachOutputRow[];
  /** 什么时候识别：点按钮（缺省），或者传完照片自动 */
  trigger: 'auto_on_upload' | 'button';
}

type Rec = PersistedFieldSchema;
const asField = (r: Rec) => r as unknown as FieldSchema;

export function parseSchema(raw: unknown): FormSchema | null {
  let value = raw;
  if (typeof value === 'string') {
    try {
      value = JSON.parse(value);
    } catch {
      return null;
    }
  }
  const s = value as Partial<FormSchema> | null;
  return s && typeof s === 'object' && s.formSchema && Array.isArray(s.fieldSchema) ? (s as FormSchema) : null;
}

/** 在哪张明细表里；主表（含标签页里的）为 null */
function ownerOf(records: Rec[], r: Pick<Rec, 'parentId'>): string | null {
  const parent = r.parentId ? records.find((x) => x.id === r.parentId) : undefined;
  if (!parent) return null;
  return parent.type === 'subform' ? parent.id : ownerOf(records, parent);
}

function rawBindings(r: Pick<Rec, 'specialSettings'>): Partial<AiBinding>[] {
  const list = r.specialSettings?.[AI_BINDINGS_KEY];
  return Array.isArray(list) ? (list as Partial<AiBinding>[]) : [];
}

/** 同一个扩展已经挂在这张表的哪一项上；没挂过返回 null */
export function boundField(schema: FormSchema, toolId: number): { id: string; label: string } | null {
  const hit = schema.fieldSchema.find((r) => rawBindings(r).some((b) => Number(b.toolId) === toolId));
  return hit ? { id: hit.id, label: hit.label } : null;
}

/** 这一项为什么不能自动对上；能对上返回空串 */
export function occupiedWhy(schema: FormSchema, r: Rec): string {
  const s = r.specialSettings ?? {};
  if (String(s.formulaText ?? '').trim() || (s.defaultMode === 'formula' && String(s.defaultFormulaText ?? '').trim())) return '里面有公式';
  if (s.defaultMode === 'linkage' && s.defaultLinkage) return '会跟着别的数据自动带出来';
  const other = schema.fieldSchema.flatMap(rawBindings).find((b) => Array.isArray(b.outputs) && b.outputs.some((o) => o?.targetFieldId === r.id));
  return other ? `已经由「${other.toolName || '别的扩展'}」填` : '';
}

const fold = (s: string) => s.replace(/[\s:：*（）()]/g, '').toLowerCase();

const NEW_TYPES: Partial<Record<AiParamType, FieldType>> = {
  text: 'input_text',
  long_text: 'textarea',
  number: 'number',
  date: 'date_time',
  datetime: 'date_time',
  boolean: 'radio',
  enum: 'select',
  multi_enum: 'multi_select',
  member: 'member_picker',
  department: 'department_picker',
  image: 'image_upload',
  images: 'image_upload',
  file: 'attachment',
  files: 'attachment',
};

function labelIn(records: Rec[], r: Rec): string {
  const owner = ownerOf(records, r);
  const sub = owner ? records.find((x) => x.id === owner) : null;
  return sub ? `${sub.label} · ${r.label}` : r.label || r.id;
}

type ToolSpec = Pick<AiTool, 'id' | 'name' | 'version' | 'has_judgement' | 'inputs' | 'outputs'>;

/** 照片放哪：能放照片的项里选；一个都没有就新加一项 */
function inputRow(schema: FormSchema, spec: AiParamSpec, taken: Set<string>): AttachInputRow {
  const recs = schema.fieldSchema;
  const upload = isPhotoInput(spec.type) || isFileInput(spec.type);
  const base = { key: spec.key, label: spec.label, type: spec.type, required: spec.required === true };
  if (spec.type === 'json') return { ...base, options: [{ value: RECORD, label: '整张表单的内容' }], choice: RECORD };
  const list = recs.filter((r) => r.visible !== false && fieldSupportsAiBindings(asField(r)) && fieldCanFeedParam(asField(r), spec.type));
  const options: AttachOption[] = list.map((r) => ({ value: r.id, label: labelIn(recs, r) }));
  if (upload) options.push({ value: NEW, label: `新加一项「${newLabel(recs, spec.label)}」` });
  else options.push({ value: PROMPT, label: '用的时候再问填表的人' });
  const same = list.find((r) => !taken.has(r.id) && fold(r.label) === fold(spec.label));
  const free = upload ? list.find((r) => !taken.has(r.id) && ownerOf(recs, r) === null && fold(r.label).includes(fold(spec.label).replace(/照片|图片|附件/g, ''))) : undefined;
  const choice = (same ?? free)?.id ?? (upload ? NEW : PROMPT);
  taken.add(choice);
  return { ...base, options, choice };
}

function newLabel(recs: Rec[], label: string): string {
  return recs.some((r) => fold(r.label) === fold(label)) ? `${label}（识别）` : label;
}

/** 出来的结果填到哪：只在和照片同一张表（主表，或同一张明细表）里选 */
export function outputRows(schema: FormSchema, outputs: AiParamSpec[], hostId: string, hints: ExtCardOutput[]): AttachOutputRow[] {
  const recs = schema.fieldSchema;
  const host = recs.find((r) => r.id === hostId);
  const place = host ? ownerOf(recs, host) : null;
  const pool = recs.filter((r) => r.id !== hostId && r.visible !== false && ownerOf(recs, r) === place);
  const used = new Set<string>();
  return outputs.map((spec) => {
    const fits = pool.filter((r) => fieldCanReceiveParam(asField(r), spec.type));
    const options: AttachOption[] = fits.map((r) => ({ value: r.id, label: r.label || r.id, note: occupiedWhy(schema, r) || undefined }));
    if (NEW_TYPES[spec.type]) options.push({ value: NEW, label: `新加一项「${newLabel(recs, spec.label)}」` });
    options.push({ value: SKIP, label: '不填' });
    const hint = hints.find((h) => h.key === spec.key)?.target;
    const hit = fits.find((r) => hint?.field_id === r.id) ?? fits.find((r) => fold(r.label) === fold(hint?.label || spec.label)) ?? fits.find((r) => fold(r.label) === fold(spec.label));
    const why = hit ? occupiedWhy(schema, hit) || (used.has(hit.id) ? '已经有一项结果要填到这里' : '') : '';
    let choice = NEW_TYPES[spec.type] ? NEW : SKIP;
    if (hit) choice = why ? SKIP : hit.id;
    if (choice === hit?.id) used.add(choice);
    return { key: spec.key, label: spec.label, type: spec.type, judgement: spec.judgement === true, options, choice, note: hit && why ? `「${hit.label}」${why}，请您来选` : '' };
  });
}

export function makePlan(schema: FormSchema, tool: ToolSpec, hints: ExtCardOutput[]): AttachPlan {
  const taken = new Set<string>();
  const inputs = tool.inputs.map((spec) => inputRow(schema, spec, taken));
  const host = hostRow(inputs);
  return { inputs, outputs: outputRows(schema, tool.outputs, host?.choice ?? '', hints), trigger: 'button' };
}

const isUpload = (type: AiParamType) => isPhotoInput(type) || isFileInput(type);

/** 扩展挂在哪一项上：先看照片 / 文件，没有就看第一项取自表单的 */
export function hostRow(inputs: AttachInputRow[]): AttachInputRow | undefined {
  return inputs.find((i) => isUpload(i.type)) ?? inputs.find((i) => i.choice !== PROMPT && i.choice !== RECORD);
}

/** 不能确认的原因；能确认返回空串 */
export function planProblem(plan: AttachPlan): string {
  if (!hostRow(plan.inputs)) return '这个扩展没有要从表单里取的内容，请到表单设计里自己挂。';
  if (!plan.outputs.some((o) => o.choice !== SKIP)) return '至少选一项要自动填的。';
  const picked = plan.outputs.map((o) => o.choice).filter((c) => c !== SKIP && c !== NEW);
  if (new Set(picked).size !== picked.length) return '有两项结果选了同一个地方，请改一下。';
  return '';
}

function createRecord(schema: FormSchema, spec: Pick<AiParamSpec, 'type' | 'label' | 'enum'>, parentId: string | null, tabId: string | null, code: () => string): Rec {
  const type = NEW_TYPES[spec.type] ?? 'input_text';
  const settings = getDefaultSpecialSettings(type);
  if (type === 'date_time') settings.format = spec.type === 'datetime' ? 'YYYY-MM-DD HH:mm' : 'YYYY-MM-DD';
  const names = spec.type === 'boolean' ? ['是', '否'] : spec.enum;
  if (names?.length && ['radio', 'select', 'multi_select'].includes(type)) settings.options = names.map((label) => ({ label, color: '#64748b' }));
  if (type === 'input_text') settings.maxLength = 200;
  const inSubform = Boolean(parentId) && schema.fieldSchema.find((r) => r.id === parentId)?.type === 'subform';
  const field: FieldSchema = {
    id: newFieldId(),
    label: newLabel(schema.fieldSchema, spec.label),
    type,
    span: inSubform ? '1/4' : '1/3',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId,
    specialSettings: settings,
    children: [],
  };
  if (!inSubform) applyRootFieldLayout(field, schema.formSchema.layoutMode);
  const [record] = flattenFields([field], [], code);
  return { ...record, parentId, typeLabel: FIELD_TYPE_LABEL_MAP[type] };
}

export interface AttachResult {
  schema: FormSchema;
  hostId: string;
  /** 新加的项 */
  added: string[];
  /** 会自动填的项 */
  filled: string[];
}

/** 按确认过的方案算出新的表单定义。传进来的 schema 不会被改 */
export function applyPlan(schema: FormSchema, tool: ToolSpec, plan: AttachPlan): AttachResult {
  const next = structuredClone(schema);
  const recs = next.fieldSchema;
  const codes = createFieldCodeAllocator([], recs, Number(next.formSchema.fieldCodeSeq) || 0);
  let order = recs.reduce((m, r) => Math.max(m, Number(r.order) || 0), recs.length);
  const added: string[] = [];

  const host = hostRow(plan.inputs);
  const hostRec = host && host.choice !== NEW ? recs.find((r) => r.id === host.choice) : undefined;
  const add = (spec: Pick<AiParamSpec, 'type' | 'label' | 'enum'>) => {
    const rec = createRecord(next, spec, hostRec?.parentId ?? null, hostRec?.tabId ?? null, codes.next);
    order += 1;
    rec.order = order;
    recs.push(rec);
    added.push(rec.label);
    return rec.id;
  };

  const inputs: Record<string, AiBindingInput> = {};
  let hostId = hostRec?.id ?? '';
  for (const row of plan.inputs) {
    if (row === host) {
      if (!hostId) hostId = add(row);
      inputs[row.key] = { source: 'self' };
    } else if (row.choice === RECORD || row.choice === PROMPT) inputs[row.key] = { source: row.choice };
    else inputs[row.key] = { source: 'field', fieldId: row.choice === NEW ? add(row) : row.choice };
  }

  const filled: string[] = [];
  const outputs: AiBinding['outputs'] = [];
  for (const row of plan.outputs.filter((o) => o.choice !== SKIP)) {
    const spec = tool.outputs.find((o) => o.key === row.key);
    const targetFieldId = row.choice === NEW ? add({ type: row.type, label: row.label, enum: spec?.enum }) : row.choice;
    outputs.push({ paramKey: row.key, targetFieldId, mode: 'fill_empty' });
    filled.push(recs.find((r) => r.id === targetFieldId)?.label ?? row.label);
  }

  const binding: AiBinding = {
    id: createAiBindingId(),
    toolId: tool.id,
    toolVersion: tool.has_judgement ? tool.version : null,
    toolName: tool.name,
    trigger: plan.trigger,
    confirm: 'preview',
    inputs,
    outputs,
  };
  const target = recs.find((r) => r.id === hostId);
  if (target) target.specialSettings = { ...target.specialSettings, [AI_BINDINGS_KEY]: [...rawBindings(target), binding] };
  if (added.length) {
    next.formSchema.fieldCodeSeq = codes.watermark();
    if (next.runtimeState) next.runtimeState.visibleFieldCount = recs.filter((r) => r.visible).length;
  }
  return { schema: next, hostId, added, filled };
}
