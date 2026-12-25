import type { FieldSchema, FieldType } from '@/views/form-designer/types/schema';
import { normalizeDateTypeFormat } from '@/views/form-designer/utils/date-display';
import { getRuntimeOptions } from '@/views/form-designer/modules/runtime/utils/options';
import { createSubformRow } from '@/views/form-designer/modules/runtime/utils/subform';
import { fetchMemberPickerData } from '@/features/member-picker';
import type { AiParamSpec, AiParamType, AiToolDefinition } from '@/service/api/ai-tools';

/**
 * 「AI 小工具挂在表单字段上」的那份配置，存在 field.specialSettings.aiBindings（forms-service 不解析，原样存取）。
 *
 * 一个字段可以挂多个工具；每个绑定说清三件事：
 *  - 用哪个工具（toolId + 钉死的版本 / 跟随最新）
 *  - 工具的每个入参从哪来（本字段 / 别的字段 / 常量 / 整张表单）
 *  - 工具的每个出参写到哪个字段、怎么写（只填空 / 覆盖 / 追加）
 */

/**
 * 触发方式：
 *  - button：字段下方按钮
 *  - auto_on_upload：上传完自动跑（仅图片 / 附件字段）
 *  - on_blur：填完本字段离开时自动跑（第三批）
 *  - before_submit：提交前自动跑（第三批；form-runtime 提交前锚点）
 */
export type AiBindingTrigger = 'button' | 'auto_on_upload' | 'on_blur' | 'before_submit';
/**
 * 确认方式：preview 先看对照卡；direct 直接写入（判断类仍弹卡）；
 * notify 只提示不改值（填写体检：出参只在结果卡里给人看，不写任何字段）
 */
export type AiBindingConfirm = 'preview' | 'direct' | 'notify';
/**
 * 入参来源：self 本字段；field 其它字段；const 固定值；record 整张表单；
 * context 上下文（今天 / 现在 / 当前用户 / 表单名）；prompt 运行时让填表人临时输入
 */
export type AiBindingInputSource = 'self' | 'field' | 'const' | 'record' | 'context' | 'prompt';
export type AiBindingContextKey = 'today' | 'now' | 'user_name' | 'form_name';
export type AiBindingWriteMode = 'fill_empty' | 'overwrite' | 'append';

export const AI_BINDING_CONTEXT_KEYS: { value: AiBindingContextKey; label: string }[] = [
  { value: 'today', label: '今天日期' },
  { value: 'now', label: '当前时间' },
  { value: 'user_name', label: '当前用户姓名' },
  { value: 'form_name', label: '表单名称' },
];

export const AI_BINDING_TRIGGERS: { value: AiBindingTrigger; label: string; hint: string }[] = [
  { value: 'button', label: '点按钮', hint: '字段下方出现按钮，填表人自己点' },
  { value: 'auto_on_upload', label: '上传完自动', hint: '仅图片 / 附件字段：上传完成后自动跑一次' },
  { value: 'on_blur', label: '填完离开时', hint: '本字段失焦且内容有变化时自动跑一次' },
  { value: 'before_submit', label: '提交前', hint: '点「提交」时先跑一次；配合「只提示不改值」做填写体检' },
];

export interface AiBindingInput {
  source: AiBindingInputSource;
  fieldId?: string;
  /** const：固定内容；context：AiBindingContextKey */
  value?: string;
}

export interface AiBindingOutput {
  /** 工具出参键；动态出参工具下与 targetFieldId 一一对应（key 由前端生成） */
  paramKey: string;
  targetFieldId: string;
  mode: AiBindingWriteMode;
  /**
   * 固定出参的明细表写进子表时，工具的哪一列填子表的哪一列：工具列标识 → 子表字段 id。
   * 没有这一项（老绑定）按列名相同自动对；有这一项就只按它来，没列进去的列不写。
   */
  columns?: Record<string, string>;
  /** 明细表写进子表时，每一行另外带上本字段的内容（比如这张照片），填到子表的这一列（字段 id，控件类型要和本字段一样） */
  carrySelfTo?: string;
}

export interface AiBinding {
  id: string;
  toolId: number;
  /** null = 跟随工具最新版本 */
  toolVersion: number | null;
  toolName?: string;
  /** 按钮文字；空 = 「AI 识别」 */
  label?: string;
  trigger: AiBindingTrigger;
  confirm: AiBindingConfirm;
  inputs: Record<string, AiBindingInput>;
  outputs: AiBindingOutput[];
  /** 挂表单的人写给这张表的补充要求（拼进提示词，不改工具本身） */
  extraRules?: string;
}

export const AI_BINDINGS_KEY = 'aiBindings';

const TRIGGERS: AiBindingTrigger[] = ['button', 'auto_on_upload', 'on_blur', 'before_submit'];
const CONFIRMS: AiBindingConfirm[] = ['preview', 'direct', 'notify'];

export function createAiBindingId(): string {
  return `aib_${Date.now().toString(36)}${Math.random().toString(36).slice(2, 7)}`;
}

export function readAiBindings(field: Pick<FieldSchema, 'specialSettings'> | null | undefined): AiBinding[] {
  const raw = field?.specialSettings?.[AI_BINDINGS_KEY];
  if (!Array.isArray(raw)) return [];
  const out: AiBinding[] = [];
  for (const item of raw) {
    if (!item || typeof item !== 'object') continue;
    const b = item as Partial<AiBinding>;
    const toolId = Number(b.toolId);
    if (!Number.isFinite(toolId) || toolId <= 0) continue;
    out.push({
      id: String(b.id || createAiBindingId()),
      toolId,
      toolVersion: typeof b.toolVersion === 'number' && b.toolVersion > 0 ? b.toolVersion : null,
      toolName: typeof b.toolName === 'string' ? b.toolName : undefined,
      label: typeof b.label === 'string' ? b.label : undefined,
      trigger: TRIGGERS.includes(b.trigger as AiBindingTrigger) ? (b.trigger as AiBindingTrigger) : 'button',
      confirm: CONFIRMS.includes(b.confirm as AiBindingConfirm) ? (b.confirm as AiBindingConfirm) : 'preview',
      inputs: b.inputs && typeof b.inputs === 'object' ? (b.inputs as Record<string, AiBindingInput>) : {},
      outputs: Array.isArray(b.outputs)
        ? (b.outputs as AiBindingOutput[]).filter((o) => o && typeof o.targetFieldId === 'string' && typeof o.paramKey === 'string')
        : [],
      extraRules: typeof b.extraRules === 'string' && b.extraRules.trim() ? b.extraRules : undefined,
    });
  }
  return out;
}

/** 哪些控件可以在设计器里挂 AI 小工具（布局 / 流水号 / 查询类不行） */
const AI_BINDING_UNSUPPORTED_TYPES = new Set(['tabs', 'divider', 'subform', 'query', 'serial_number', 'rich_text']);

export function fieldSupportsAiBindings(field: FieldSchema | null | undefined): boolean {
  if (!field) return false;
  return !AI_BINDING_UNSUPPORTED_TYPES.has(field.type);
}

// ---------- 控件类型 ↔ 参数类型 ----------

/** 控件作为「入参」时对应的参数类型 */
export function fieldInputParamType(field: FieldSchema): AiParamType | null {
  switch (field.type) {
    case 'input_text':
    case 'serial_number':
      return 'text';
    case 'textarea':
    case 'rich_text':
      return 'long_text';
    case 'number':
      return 'number';
    case 'date_time':
      return isDateOnly(field) ? 'date' : 'datetime';
    case 'date_range':
      return 'text';
    case 'radio':
    case 'select':
      return 'enum';
    case 'checkbox':
    case 'multi_select':
      return 'multi_enum';
    case 'member_picker':
    case 'member_multi':
      return 'member';
    case 'department_picker':
    case 'department_multi':
      return 'department';
    case 'subform':
      return 'table';
    case 'select_data':
      return 'record';
    case 'attachment':
      return 'files';
    case 'image_upload':
      return 'images';
    default:
      return null;
  }
}

/** 入参类型 → 哪些控件能喂给它 */
export function fieldCanFeedParam(field: FieldSchema, paramType: AiParamType): boolean {
  const own = fieldInputParamType(field);
  if (!own) return false;
  if (own === paramType) return true;
  switch (paramType) {
    case 'image':
      return own === 'images';
    case 'images':
      return own === 'image';
    case 'file':
      return own === 'files';
    case 'files':
      return own === 'file';
    case 'text':
      return ['long_text', 'number', 'date', 'datetime', 'enum', 'multi_enum', 'member', 'department', 'record'].includes(own);
    case 'long_text':
      return ['text', 'number', 'date', 'datetime', 'enum', 'multi_enum', 'member', 'department', 'record', 'table'].includes(own);
    case 'json':
      return false;
    default:
      return false;
  }
}

/** 出参类型 → 哪些控件能接它（成员 / 部门：按姓名 / 部门名在通讯录里对出 id，对不上就不写） */
export function fieldCanReceiveParam(field: FieldSchema, paramType: AiParamType): boolean {
  const t = field.type;
  const textish: FieldType[] = ['input_text', 'textarea', 'rich_text'];
  switch (paramType) {
    case 'text':
      return textish.includes(t) || t === 'radio' || t === 'select';
    case 'long_text':
      return textish.includes(t);
    case 'number':
      return t === 'number' || textish.includes(t);
    case 'date':
    case 'datetime':
      return t === 'date_time' || textish.includes(t);
    case 'boolean':
      return textish.includes(t) || ((t === 'radio' || t === 'select') && getRuntimeOptions(field).length === 2);
    case 'enum':
      return t === 'radio' || t === 'select' || textish.includes(t);
    case 'multi_enum':
      return t === 'checkbox' || t === 'multi_select' || textish.includes(t);
    case 'member':
      return textish.includes(t) || t === 'member_picker' || t === 'member_multi';
    case 'department':
      return textish.includes(t) || t === 'department_picker' || t === 'department_multi';
    case 'record':
      return textish.includes(t) || t === 'select_data';
    case 'table':
      return t === 'subform';
    default:
      return false;
  }
}

/** 控件作为「出参目标」时对应的参数类型（给动态出参工具注入） */
export function fieldOutputParamSpec(field: FieldSchema, key: string): AiParamSpec | null {
  const base = { key, label: field.label || field.id, target_field_id: field.id, description: String(field.description || '') };
  switch (field.type) {
    case 'input_text':
    case 'serial_number':
      return { ...base, type: 'text' };
    case 'textarea':
    case 'rich_text':
      return { ...base, type: 'long_text' };
    case 'number':
      return { ...base, type: 'number' };
    case 'date_time':
      return { ...base, type: isDateOnly(field) ? 'date' : 'datetime' };
    case 'radio':
    case 'select':
      return { ...base, type: 'enum', enum: getRuntimeOptions(field).map((o) => o.label) };
    case 'checkbox':
    case 'multi_select':
      return { ...base, type: 'multi_enum', enum: getRuntimeOptions(field).map((o) => o.label) };
    case 'member_picker':
    case 'member_multi':
      return { ...base, type: 'member' };
    case 'department_picker':
    case 'department_multi':
      return { ...base, type: 'department' };
    case 'subform': {
      const item: AiParamSpec[] = [];
      (field.children || []).forEach((child, i) => {
        if (child.visible === false) return;
        const spec = fieldOutputParamSpec(child, `c${i + 1}`);
        if (spec && spec.type !== 'table') item.push(spec);
      });
      return item.length ? { ...base, type: 'table', item } : null;
    }
    default:
      return null;
  }
}

function isDateOnly(field: FieldSchema): boolean {
  const fmt = normalizeDateTypeFormat(String(field.specialSettings?.format ?? ''));
  return fmt === 'YYYY-MM-DD' || fmt === 'YYYY-MM';
}

// ---------- 字段查找 ----------

export function flattenFields(fields: FieldSchema[]): FieldSchema[] {
  const out: FieldSchema[] = [];
  const walk = (list: FieldSchema[]) => {
    for (const f of list) {
      out.push(f);
      if (f.children?.length) walk(f.children);
    }
  };
  walk(fields);
  return out;
}

export function findField(fields: FieldSchema[], id: string): FieldSchema | undefined {
  return flattenFields(fields).find((f) => f.id === id);
}

/** 字段所在子表 id；主表字段为 null */
export function ownerSubformId(fields: FieldSchema[], id: string): string | null {
  for (const f of fields) {
    if (f.type === 'subform' && f.children?.some((c) => c.id === id)) return f.id;
    if (f.type === 'tabs' && f.children?.length) {
      const inner = ownerSubformId(f.children, id);
      if (inner) return inner;
    }
  }
  return null;
}

// ---------- 运行前：拼动态出参 / 收集入参 ----------

/**
 * 按绑定的出参映射生成要发给后端的 dynamic_outputs。
 * 动态出参工具：从目标字段推出参 spec（key = 绑定里的 paramKey）；
 * 固定出参工具：只传选中的 paramKey（后端按 key 裁剪）。
 */
export function buildDynamicOutputs(binding: AiBinding, definition: AiToolDefinition, fields: FieldSchema[]): AiParamSpec[] {
  const out: AiParamSpec[] = [];
  for (const o of binding.outputs) {
    const target = findField(fields, o.targetFieldId);
    if (!target) continue;
    if (definition.dynamic_outputs) {
      const spec = fieldOutputParamSpec(target, o.paramKey);
      if (spec) out.push(spec);
    } else {
      const spec = definition.outputs.find((p) => p.key === o.paramKey);
      if (!spec) continue;
      if (spec.type === 'table' && target.type === 'subform') {
        // 固定出参的明细表：把每一列要填的子表字段带上，写入时按它对；没对上的列不写
        const map = o.columns ?? matchTableColumns(spec, target);
        out.push({ ...spec, target_field_id: target.id, item: (spec.item ?? []).map((col) => ({ ...col, target_field_id: map[col.key] || undefined })) });
      } else {
        out.push({ ...spec, target_field_id: target.id });
      }
    }
  }
  return out;
}

/** 明细表的一列能填子表的哪些列 */
export function tableColumnCandidates(col: AiParamSpec, subform: FieldSchema): FieldSchema[] {
  return (subform.children || []).filter((c) => c.visible !== false && fieldCanReceiveParam(c, col.type));
}

/** 明细表的列 → 子表的列：按列名相同自动对（一个子表列只用一次） */
export function matchTableColumns(spec: AiParamSpec, subform: FieldSchema): Record<string, string> {
  const map: Record<string, string> = {};
  const used = new Set<string>();
  for (const col of spec.item ?? []) {
    const hit = tableColumnCandidates(col, subform).find((c) => !used.has(c.id) && fold(c.label || '') === fold(col.label));
    if (hit) {
      map[col.key] = hit.id;
      used.add(hit.id);
    }
  }
  return map;
}

/** 「每一行带上本字段」能填子表的哪些列：控件类型和本字段一样的 */
export function carryCandidates(host: FieldSchema, subform: FieldSchema): FieldSchema[] {
  return (subform.children || []).filter((c) => c.visible !== false && c.id !== host.id && c.type === host.type);
}

export interface CollectInputsContext {
  selfValue: unknown;
  /** 当前模型（子表内即当前行；主表即整张表单） */
  currentModel: Record<string, unknown>;
  rootModel: Record<string, unknown>;
  fields: FieldSchema[];
  /** 上下文来源的取值（没给就现算：今天 / 现在；用户名 / 表单名为空） */
  context?: Partial<Record<AiBindingContextKey, string>>;
  /** 运行时输入（source = prompt）：先问过填表人之后再传进来 */
  promptValues?: Record<string, unknown>;
}

/** 绑定里哪些入参要在运行时现问填表人 */
export function promptInputSpecs(binding: AiBinding, definition: AiToolDefinition): AiParamSpec[] {
  return definition.inputs.filter((spec) => binding.inputs[spec.key]?.source === 'prompt');
}

function contextValue(key: string | undefined, ctx: CollectInputsContext): string {
  const given = ctx.context?.[key as AiBindingContextKey];
  if (given !== undefined) return given;
  const d = new Date();
  const pad = (n: number) => String(n).padStart(2, '0');
  const date = `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  if (key === 'today') return date;
  if (key === 'now') return `${date} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
  return '';
}

/** 一个入参按配置的来源取值 */
function sourceValue(cfg: AiBindingInput | undefined, spec: AiParamSpec, ctx: CollectInputsContext): unknown {
  if (!cfg || cfg.source === 'self') return ctx.selfValue;
  switch (cfg.source) {
    case 'const':
      return cfg.value ?? '';
    case 'record':
      return recordSnapshot(ctx.rootModel, flattenFields(ctx.fields));
    case 'context':
      return contextValue(cfg.value, ctx);
    case 'prompt':
      return ctx.promptValues?.[spec.key];
    case 'field':
      if (!cfg.fieldId) return undefined;
      return cfg.fieldId in ctx.currentModel ? ctx.currentModel[cfg.fieldId] : ctx.rootModel[cfg.fieldId];
    default:
      return undefined;
  }
}

/** 按绑定把每个入参的值从表单里取出来 */
export function collectInputs(
  binding: AiBinding,
  definition: AiToolDefinition,
  ctx: CollectInputsContext,
): { inputs: Record<string, unknown>; missing: string[] } {
  const inputs: Record<string, unknown> = {};
  const missing: string[] = [];
  const flat = flattenFields(ctx.fields);
  for (const spec of definition.inputs) {
    let value = sourceValue(binding.inputs[spec.key], spec, ctx);
    if (spec.type === 'json' && (value === undefined || value === null || value === '')) {
      value = recordSnapshot(ctx.rootModel, flat);
    }
    if (spec.type === 'image' || spec.type === 'images' || spec.type === 'file') {
      value = uploadedOnly(value);
    }
    if (isEmptyValue(value)) {
      if (spec.required) missing.push(spec.label);
      continue;
    }
    inputs[spec.key] = value;
  }
  return { inputs, missing };
}

/**
 * 上传控件的值里可能夹着「上传中 / 上传失败」的占位项（status=uploading、blob: 预览地址），
 * 这些服务端读不到，去掉后再送；全被去掉就视为空，让调用方提示「还没上传完」。
 */
function uploadedOnly(value: unknown): unknown {
  const isReady = (x: unknown): boolean => {
    if (!x) return false;
    if (typeof x === 'string') return !x.startsWith('blob:');
    if (typeof x === 'object') {
      const item = x as { url?: unknown; src?: unknown; path?: unknown; status?: unknown };
      if (item.status === 'uploading' || item.status === 'fail' || item.status === 'error') return false;
      const addr = [item.url, item.src, item.path].find((a) => typeof a === 'string' && a !== '') as string | undefined;
      return addr !== undefined && !addr.startsWith('blob:');
    }
    return false;
  };
  if (Array.isArray(value)) return value.filter(isReady);
  return isReady(value) ? value : undefined;
}

/** 整张表单快照：去掉图片 / 附件二进制相关、附上字段名映射 */
function recordSnapshot(model: Record<string, unknown>, flat: FieldSchema[]): Record<string, unknown> {
  const labels: Record<string, string> = {};
  const snap: Record<string, unknown> = {};
  for (const f of flat) {
    if (!(f.id in model)) continue;
    if (f.type === 'divider' || f.type === 'tabs' || f.type === 'query') continue;
    labels[f.id] = f.label || f.id;
    const v = model[f.id];
    if (f.type === 'image_upload' || f.type === 'attachment') {
      snap[f.id] = Array.isArray(v) ? v.map((x) => (x && typeof x === 'object' ? String((x as { name?: unknown }).name ?? '') : String(x))) : v;
    } else if (f.type === 'rich_text' && typeof v === 'string') {
      snap[f.id] = v.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
    } else {
      snap[f.id] = v;
    }
  }
  snap.__labels = labels;
  return snap;
}

export function isEmptyValue(v: unknown): boolean {
  if (v === undefined || v === null) return true;
  if (typeof v === 'string') return v.trim() === '';
  if (Array.isArray(v)) return v.length === 0;
  if (typeof v === 'object') return Object.keys(v as object).length === 0;
  return false;
}

// ---------- 企业通讯录快照（成员 / 部门出参用） ----------

export interface DirectoryMember {
  id: string;
  name: string;
  department?: string;
  jobNo?: string;
}

export interface DirectoryDepartment {
  id: string;
  name: string;
}

/** 运行前由 ensureDirectory 填好；convertOutputForField 是同步的，只能读缓存 */
const directory: { members: DirectoryMember[]; departments: DirectoryDepartment[]; loadedAt: number } = { members: [], departments: [], loadedAt: 0 };
let directoryLoading: Promise<void> | null = null;

/** 绑定的出参里有没有要写进成员 / 部门控件的 */
export function needsDirectory(binding: AiBinding, fields: FieldSchema[]): boolean {
  return binding.outputs.some((o) => {
    const t = findField(fields, o.targetFieldId)?.type;
    return t === 'member_picker' || t === 'member_multi' || t === 'department_picker' || t === 'department_multi';
  });
}

/** 通讯录取到了没有；没取到时成员、部门对不上人，不能当成「查无此人」 */
export function directoryReady(): boolean {
  return directory.loadedAt > 0;
}

/** 拉一次通讯录（5 分钟内复用）；取不到时不算加载过，下次再取 */
export async function ensureDirectory(): Promise<void> {
  if (Date.now() - directory.loadedAt < 5 * 60 * 1000) return;
  if (!directoryLoading) {
    directoryLoading = fetchMemberPickerData()
      .then((data) => {
        // 取失败时这个接口给的是空名单，不会报错
        if (!data.members.length && !data.orgTree.length) return;
        directory.members = data.members.map((m) => ({ id: m.id, name: m.name, department: m.department || undefined, jobNo: m.jobNo || undefined }));
        const deps: DirectoryDepartment[] = [];
        const walk = (nodes: { id: string; name: string; children?: unknown[] }[]) => {
          for (const n of nodes) {
            deps.push({ id: n.id, name: n.name });
            if (Array.isArray(n.children) && n.children.length) walk(n.children as typeof nodes);
          }
        };
        walk(data.orgTree);
        directory.departments = deps;
        directory.loadedAt = Date.now();
      })
      .finally(() => {
        directoryLoading = null;
      });
  }
  await directoryLoading;
}

// ---------- 运行后：把出参换成目标控件能存的值 ----------

export interface ConvertedOutput {
  /** 能直接写的值；null = 这项不能自动写（需手选 / 换不出来） */
  value: unknown;
  /** 展示给人看的文字 */
  display: string;
  /** 不能写的原因 */
  blocked?: string;
  /** 明细表写进子表时：每一行、每一格换算后的样子，给对照卡一行一行列出来 */
  table?: ConvertedTable;
}

export interface ConvertedTable {
  /** 会写进子表的列（工具列标识 + 子表那一列的名字） */
  columns: { key: string; label: string }[];
  rows: {
    /** 在工具返回的那个数组里是第几个（从 0 起） */
    index: number;
    /** 和 columns 一一对应；blocked = 这一格不会写的原因 */
    cells: { text: string; blocked?: string }[];
  }[];
}

export function convertOutputForField(raw: unknown, spec: AiParamSpec, target: FieldSchema): ConvertedOutput {
  if (raw === null || raw === undefined || (typeof raw === 'string' && raw.trim() === '') || (Array.isArray(raw) && raw.length === 0)) {
    return { value: null, display: '—' };
  }
  const t = target.type;
  const textish = t === 'input_text' || t === 'textarea' || t === 'rich_text';

  switch (spec.type) {
    case 'table': {
      if (t !== 'subform' || !Array.isArray(raw)) return { value: null, display: `${Array.isArray(raw) ? raw.length : 0} 行`, blocked: '只能写入明细表' };
      const children = (target.children || []).filter((c) => c.visible !== false);
      // 照子表里列的先后排，对照卡上和表单里看到的顺序一样
      const mapped = (spec.item || [])
        .map((col) => ({ col, child: children.find((c) => c.id === col.target_field_id) }))
        .filter((m): m is { col: AiParamSpec; child: FieldSchema } => Boolean(m.child))
        .sort((a, b) => children.indexOf(a.child) - children.indexOf(b.child));
      const detail: ConvertedTable = { columns: mapped.map((m) => ({ key: m.col.key, label: m.child.label || m.col.label })), rows: [] };
      const rows: Record<string, unknown>[] = [];
      (raw as Record<string, unknown>[]).forEach((r, index) => {
        if (!r || typeof r !== 'object') return;
        const row = createSubformRow(children);
        const cells: ConvertedTable['rows'][number]['cells'] = [];
        for (const { col, child } of mapped) {
          const conv = convertCell(r[col.key], col, child);
          if (conv.value !== null && conv.value !== undefined) row[child.id] = conv.value;
          cells.push({ text: conv.display, blocked: conv.blocked });
        }
        rows.push(row);
        detail.rows.push({ index, cells });
      });
      return { value: rows, display: `${rows.length} 行`, table: detail };
    }
    case 'number': {
      const n = typeof raw === 'number' ? raw : Number(String(raw).replace(/[,，\s]/g, ''));
      if (!Number.isFinite(n)) return { value: null, display: String(raw), blocked: '不是数字' };
      if (t === 'number') {
        const percent = target.specialSettings?.numberFormat === 'percent';
        return { value: percent ? n / 100 : n, display: String(raw) };
      }
      return textish ? { value: String(n), display: String(n) } : { value: null, display: String(n), blocked: '目标字段不能存数字' };
    }
    case 'date':
    case 'datetime': {
      const s = String(raw);
      if (t === 'date_time') {
        const fmt = normalizeDateTypeFormat(String(target.specialSettings?.format ?? ''));
        return { value: formatDateFor(s, fmt), display: s };
      }
      return textish ? { value: s, display: s } : { value: null, display: s, blocked: '目标字段不能存日期' };
    }
    case 'boolean': {
      const yes = raw === true || raw === 'true' || raw === 1;
      const text = yes ? '是' : '否';
      if (t === 'radio' || t === 'select') {
        const opts = getRuntimeOptions(target);
        const hit = opts.find((o) => (yes ? /^(是|有|合格|对|true|yes)$/i : /^(否|无|不合格|错|false|no)$/i).test(o.label));
        return hit ? { value: hit.value, display: hit.label } : { value: null, display: text, blocked: '选项里没有对应的是 / 否' };
      }
      return textish ? { value: text, display: text } : { value: null, display: text, blocked: '目标字段类型不匹配' };
    }
    case 'enum': {
      const s = Array.isArray(raw) ? String(raw[0] ?? '') : String(raw);
      if (t === 'radio' || t === 'select') {
        const opts = getRuntimeOptions(target);
        const hit = opts.find((o) => o.label === s || o.value === s) ?? opts.find((o) => fold(o.label) === fold(s));
        return hit ? { value: hit.value, display: hit.label } : { value: null, display: s, blocked: '不在选项内' };
      }
      return textish ? { value: s, display: s } : { value: null, display: s, blocked: '目标字段类型不匹配' };
    }
    case 'multi_enum': {
      const list = Array.isArray(raw) ? raw.map(String) : String(raw).split(/[,，、;；\n]+/).filter(Boolean);
      if (t === 'checkbox' || t === 'multi_select') {
        const opts = getRuntimeOptions(target);
        const values = list.map((s) => (opts.find((o) => o.label === s || o.value === s) ?? opts.find((o) => fold(o.label) === fold(s)))?.value).filter((v): v is string => Boolean(v));
        return values.length ? { value: values, display: list.join('、') } : { value: null, display: list.join('、'), blocked: '不在选项内' };
      }
      return textish ? { value: list.join('、'), display: list.join('、') } : { value: null, display: list.join('、'), blocked: '目标字段类型不匹配' };
    }
    case 'member':
    case 'department': {
      const names = namesOf(raw);
      const s = names.join('、');
      if (textish) return { value: s, display: s };
      if (spec.type === 'member' && (t === 'member_picker' || t === 'member_multi')) {
        return matchDirectory(names, {
          multi: t === 'member_multi',
          kind: '成员',
          find: (n) => directory.members.filter((m) => m.name === n || (m.jobNo && m.jobNo === n)),
        });
      }
      if (spec.type === 'department' && (t === 'department_picker' || t === 'department_multi')) {
        return matchDirectory(names, { multi: t === 'department_multi', kind: '部门', find: (n) => directory.departments.filter((d) => d.name === n) });
      }
      return { value: null, display: s, blocked: '成员 / 部门请手动选择' };
    }
    case 'record': {
      const shaped = asSelectDataValue(raw);
      if (shaped) {
        const title = selectDataTitle(shaped);
        if (textish) return { value: title, display: title };
        if (t === 'select_data') return { value: shaped, display: title };
      }
      const title = typeof raw === 'string' ? raw.trim() : namesOf(raw).join('、');
      if (textish) return { value: title, display: title || '—' };
      if (t === 'select_data') {
        return { value: null, display: title || '—', blocked: title ? `找不到关联记录「${title}」，请手动选择` : '关联记录请手动选择' };
      }
      return { value: null, display: title || '—', blocked: '目标字段不能存关联记录' };
    }
    default: {
      const s = typeof raw === 'string' ? raw : Array.isArray(raw) ? raw.map(String).join('、') : JSON.stringify(raw);
      if (textish) return { value: t === 'rich_text' ? s.replace(/\n/g, '<br>') : s, display: s };
      if (t === 'radio' || t === 'select') {
        const hit = getRuntimeOptions(target).find((o) => o.label === s || o.value === s);
        return hit ? { value: hit.value, display: hit.label } : { value: null, display: s, blocked: '不在选项内' };
      }
      if (t === 'number') {
        const n = Number(s.replace(/[^\d.-]/g, ''));
        return Number.isFinite(n) ? { value: n, display: s } : { value: null, display: s, blocked: '不是数字' };
      }
      if (t === 'date_time') {
        return { value: formatDateFor(s, normalizeDateTypeFormat(String(target.specialSettings?.format ?? ''))), display: s };
      }
      return { value: null, display: s, blocked: '目标字段类型不匹配' };
    }
  }
}

// ---------- 成员 / 部门：姓名 → 通讯录 id ----------

function nameOfItem(x: unknown): string {
  if (x && typeof x === 'object') return String((x as { name?: unknown }).name ?? '');
  return String(x ?? '');
}

/** 关联记录出参：模型若直接给了控件需要的形状就原样写回 */
function asSelectDataValue(raw: unknown): { mongoInstanceId: string; definitionId: number; displaySnapshot: Record<string, unknown>; indexId?: number } | null {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return null;
  const o = raw as Record<string, unknown>;
  const mongo = String(o.mongoInstanceId ?? o.mongo_instance_id ?? '').trim();
  const def = Number(o.definitionId ?? o.definition_id ?? 0);
  if (!mongo || !Number.isFinite(def) || def <= 0) return null;
  const snap = o.displaySnapshot ?? o.display_snapshot;
  return {
    mongoInstanceId: mongo,
    definitionId: def,
    displaySnapshot: snap && typeof snap === 'object' && !Array.isArray(snap) ? (snap as Record<string, unknown>) : {},
    ...(typeof o.indexId === 'number' || typeof o.index_id === 'number' ? { indexId: Number(o.indexId ?? o.index_id) } : {}),
  };
}

function selectDataTitle(v: { displaySnapshot: Record<string, unknown>; mongoInstanceId: string }): string {
  const snap = v.displaySnapshot;
  for (const key of Object.keys(snap)) {
    const val = snap[key];
    if (val === null || val === undefined || val === '') continue;
    if (typeof val === 'string' || typeof val === 'number') return String(val);
  }
  return v.mongoInstanceId;
}

function namesOf(raw: unknown): string[] {
  const list = Array.isArray(raw) ? raw : String(raw).split(/[,，、;；\n]+/);
  return list
    .map(nameOfItem)
    .map((s) => s.trim())
    .filter(Boolean);
}

function matchDirectory(
  names: string[],
  opts: { multi: boolean; kind: string; find: (name: string) => DirectoryMember[] },
): ConvertedOutput {
  const { multi, kind, find } = opts;
  const display = names.join('、');
  if (!directory.loadedAt) return { value: null, display, blocked: `通讯录还没加载，${kind}请手动选择` };
  const refs: DirectoryMember[] = [];
  const problems: string[] = [];
  for (const n of names) {
    const hits = find(n);
    if (hits.length === 1) refs.push(hits[0]);
    else if (hits.length === 0) problems.push(`找不到${kind}「${n}」`);
    else problems.push(`同名${kind}「${n}」有 ${hits.length} 个`);
  }
  if (!refs.length) return { value: null, display, blocked: `${problems.join('；')}，请手动选择` };
  const picked = multi ? refs : refs.slice(0, 1);
  const value = picked.map((r) => ({ id: r.id, name: r.name, ...(r.department ? { department: r.department } : {}), ...(r.jobNo ? { jobNo: r.jobNo } : {}) }));
  const shown = picked.map((r) => r.name).join('、') + (problems.length ? `（${problems.join('；')}）` : '');
  return { value: multi ? value : value[0], display: shown };
}

function formatDateFor(s: string, fmt: string): string {
  const m = s.match(/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?/);
  if (!m) return s;
  const [, y, mo, d, h = '00', mi = '00', se = '00'] = m;
  if (fmt === 'YYYY-MM') return `${y}-${mo}`;
  if (fmt === 'YYYY-MM-DD') return `${y}-${mo}-${d}`;
  if (fmt === 'YYYY-MM-DD HH:mm') return `${y}-${mo}-${d} ${h}:${mi}`;
  return `${y}-${mo}-${d} ${h}:${mi}:${se}`;
}

function fold(s: string): string {
  return s.replace(/[\s\p{P}]/gu, '').toLowerCase();
}

/**
 * 明细表的一格。文字写进下拉 / 单选的列时对选项放宽一点（见 matchOption），对上的不是原话就把原话带在后面给人看；
 * 别的照单个字段的规矩换算。单个字段不走这里，已有绑定的行为不变。
 */
function convertCell(raw: unknown, col: AiParamSpec, child: FieldSchema): ConvertedOutput {
  const s = typeof raw === 'string' ? raw.trim() : '';
  if (col.type !== 'text' || !s || (child.type !== 'radio' && child.type !== 'select')) return convertOutputForField(raw, col, child);
  const hit = matchOption(getRuntimeOptions(child), s);
  if (!hit) return { value: null, display: s, blocked: '不在选项内' };
  return { value: hit.value, display: hit.label === s ? s : `${hit.label}（识别结果：${s}）` };
}

/**
 * 一段文字对到选项上（只用在明细表的格子里）：
 * 1. 一模一样的，或者去掉空格标点后一样的；
 * 2. 这段文字是用顿号、逗号、分号隔开的几项时，取头一个和某个选项一样的（「危险化学品储存、特种设备安全」→「特种设备安全」）；
 * 3. 只有唯一一个选项的名字整个出现在这段文字里（「一般事故隐患」→「一般」），有两个都出现就不猜。
 * 都对不上返回 undefined，那一格留空让人自己选。
 */
function matchOption<T extends { label: string; value: unknown }>(opts: T[], s: string): T | undefined {
  const same = (piece: string) => opts.find((o) => o.label === piece || o.value === piece) ?? opts.find((o) => fold(o.label) === fold(piece));
  const exact = same(s);
  if (exact) return exact;
  const pieces = s.split(/[,，、;；\n]+/).map((p) => p.trim()).filter(Boolean);
  if (pieces.length > 1) {
    for (const piece of pieces) {
      const hit = same(piece);
      if (hit) return hit;
    }
  }
  const text = fold(s);
  const inside = opts.filter((o) => fold(o.label) !== '' && text.includes(fold(o.label)));
  return inside.length === 1 ? inside[0] : undefined;
}

/**
 * 子表里真正填过的行：去掉和「刚点新增、什么都没动」一模一样的行。
 * 新建单据时子表自带一行空行，不去掉的话「只填空值」会以为已经有内容，「追加」会把那行空行留在最前面。
 */
export function filledSubformRows(subform: FieldSchema, value: unknown): Record<string, unknown>[] {
  if (!Array.isArray(value)) return [];
  const children = (subform.children || []).filter((c) => c.visible !== false);
  const blank = createSubformRow(children);
  const same = (a: unknown, b: unknown) => JSON.stringify(a ?? null) === JSON.stringify(b ?? null);
  return (value as Record<string, unknown>[]).filter((row) => row && typeof row === 'object' && children.some((c) => !same(row[c.id], blank[c.id])));
}

/** 按写入模式合并新旧值 */
export function mergeByMode(existing: unknown, incoming: unknown, mode: AiBindingWriteMode): { value: unknown; skipped: boolean } {
  if (mode === 'fill_empty' && !isEmptyValue(existing)) return { value: existing, skipped: true };
  if (mode === 'append' && !isEmptyValue(existing)) {
    if (Array.isArray(existing) && Array.isArray(incoming)) return { value: [...existing, ...incoming], skipped: false };
    if (typeof existing === 'string' && typeof incoming === 'string') return { value: `${existing}\n${incoming}`, skipped: false };
  }
  return { value: incoming, skipped: false };
}

export function displayValue(v: unknown): string {
  if (v === null || v === undefined || v === '') return '—';
  if (Array.isArray(v)) {
    if (!v.length) return '—';
    if (v.every((x) => x && typeof x === 'object')) return `${v.length} 项`;
    return v.map(String).join('、');
  }
  if (typeof v === 'object') return JSON.stringify(v);
  const s = String(v);
  return s.length > 60 ? `${s.slice(0, 57)}…` : s;
}
