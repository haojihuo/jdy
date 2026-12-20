import type { FieldType, FormSchema, PersistedFieldSchema } from '@/views/form-designer/types/schema';
import { FIELD_TYPE_LABEL_MAP, defaultFormSchema } from '@/views/form-designer/types/schema';
import type {
  ApprovalNode,
  ConditionBranch,
  ConditionNode,
  FlowModel,
  FlowNode,
} from '@/views/basic-settings/approval-flow-designer/types';
import { createFlowSettings } from '@/views/basic-settings/approval-flow-designer/types';
import { createApprovalNode } from '@/views/basic-settings/approval-flow-designer/use-flow-designer';
import type { TemplateData } from '@/views/form-print/editor/types';
import {
  SHEET_DEFAULTS,
  makeCell,
  makeDefaultPaper,
  makeDefaultPrintOptions,
} from '@/views/form-print/editor/types';

/**
 * 客户中心只读定义查看器：把 custops 返回的定义（各服务原样存储的 JSON）整理成上游组件能吃的形状。
 * 坏数据一律补默认值而不是抛错，抛错的情况由查看器 onErrorCaptured 兜底显示「定义无法渲染」。
 * 所有结果都是深拷贝，查看器里即使有组件改了对象也不会回写任何地方（本来也没有保存入口）。
 */

function asRecord(v: unknown): Record<string, unknown> | null {
  return v && typeof v === 'object' && !Array.isArray(v) ? (v as Record<string, unknown>) : null;
}

function clone<T>(v: T): T {
  return JSON.parse(JSON.stringify(v)) as T;
}

// ---------------- 表单 schema ----------------

const KNOWN_TYPES = new Set<string>(Object.keys(FIELD_TYPE_LABEL_MAP));

/** C0 §3.3 精简字段：{key, label, type, required, options?, sub_fields?} → 上游持久化字段（FormRuntime 能吃的形状） */
function fromSimpleFields(list: unknown[], parentId: string | null, out: PersistedFieldSchema[]): void {
  for (const item of list) {
    const f = asRecord(item);
    if (!f) continue;
    const id = String(f.key ?? f.id ?? `f_${out.length + 1}`);
    const rawType = String(f.type ?? 'input_text');
    const type = (KNOWN_TYPES.has(rawType) ? rawType : 'input_text') as FieldType;
    const options = Array.isArray(f.options)
      ? (f.options as unknown[]).map((o) => {
          const r = asRecord(o);
          const label = String(r ? (r.label ?? r.value ?? '') : o);
          return { label, value: String(r ? (r.value ?? label) : o), color: String(r?.color ?? '#3b82f6') };
        })
      : undefined;
    const full = type === 'subform' || type === 'textarea' || type === 'rich_text' || type === 'divider' || type === 'tabs';
    out.push({
      id,
      parentId,
      order: out.length + 1,
      code: String(f.code ?? f.key ?? id),
      label: String(f.label ?? id),
      type,
      typeLabel: FIELD_TYPE_LABEL_MAP[type] ?? rawType,
      layoutSpan: full ? 'full' : '1/3',
      effectiveSpan: full ? 'full' : '1/3',
      required: f.required === true,
      readonly: f.readonly === true,
      visible: f.visible !== false,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: options ? { options } : {},
    } as PersistedFieldSchema);
    if (Array.isArray(f.sub_fields)) fromSimpleFields(f.sub_fields as unknown[], id, out);
  }
}

/**
 * 表单定义 → FormSchema。认三种形状：
 *  1) C0 §3.3：{version, published_at, fields:[{key,label,type,required,options?,sub_fields?}], layout?}
 *  2) 上游持久化：{formSchema, fieldSchema, runtimeState}（或包在 schema 里）
 *  3) 其他：空表单（查看器另有字段表 / 结构树兜底）
 */
/** 只读预览：子表空行提示换掉设计器默认的「拖拽左侧控件到这里…」，免得看起来能编辑 */
export const SUBFORM_EMPTY_TEXT = '只读预览，不展示记录数据';

function readonlyTweaks(schema: FormSchema): FormSchema {
  for (const f of schema.fieldSchema) {
    if (f.type === 'subform') f.specialSettings = { ...(f.specialSettings ?? {}), emptyText: SUBFORM_EMPTY_TEXT };
  }
  return schema;
}

export function normalizeFormSchema(payload: unknown): FormSchema {
  return readonlyTweaks(normalizeFormSchemaRaw(payload));
}

function normalizeFormSchemaRaw(payload: unknown): FormSchema {
  const outer = asRecord(payload);
  const raw = asRecord(outer?.schema) ?? outer;
  const base = clone(defaultFormSchema);
  if (!raw) return base;
  if (!Array.isArray(raw.fieldSchema) && Array.isArray(raw.fields)) {
    const out: PersistedFieldSchema[] = [];
    fromSimpleFields(raw.fields as unknown[], null, out);
    const title = typeof raw.title === 'string' ? raw.title : base.formSchema.title;
    return clone({
      formSchema: { ...base.formSchema, title },
      fieldSchema: out,
      runtimeState: { selectedFieldId: null, visibleFieldCount: out.filter((f) => f.visible !== false).length },
    });
  }
  const fieldSchema = Array.isArray(raw.fieldSchema)
    ? (raw.fieldSchema as unknown[]).filter((f): f is PersistedFieldSchema => !!asRecord(f) && typeof (f as PersistedFieldSchema).id === 'string')
    : [];
  const formSchema = { ...base.formSchema, ...(asRecord(raw.formSchema) ?? {}) } as FormSchema['formSchema'];
  return clone({
    formSchema,
    fieldSchema: fieldSchema.map((f, i) => ({
      parentId: null,
      order: i + 1,
      code: '',
      typeLabel: FIELD_TYPE_LABEL_MAP[f.type as FieldType] ?? String(f.type ?? ''),
      layoutSpan: '1/3',
      effectiveSpan: f.layoutSpan ?? '1/3',
      required: false,
      readonly: false,
      visible: true,
      description: '',
      subformWidth: 'standard',
      tabId: null,
      specialSettings: {},
      ...(f as Partial<PersistedFieldSchema>),
    })) as PersistedFieldSchema[],
    runtimeState: {
      selectedFieldId: null,
      visibleFieldCount: fieldSchema.filter((f) => f.visible !== false).length,
    },
  });
}

export interface FieldRow {
  id: string;
  label: string;
  code: string;
  typeLabel: string;
  required: boolean;
  readonly: boolean;
  visible: boolean;
  depth: number;
  parentLabel: string;
  optionCount: number | null;
}

/** 字段表（按 parentId 展开成带缩进的平铺行；子表 / 标签页的子字段跟在父字段后面） */
export function formFieldRows(schema: FormSchema): FieldRow[] {
  const fields = schema.fieldSchema ?? [];
  const byParent = new Map<string | null, PersistedFieldSchema[]>();
  for (const f of fields) {
    const pid = f.parentId ?? null;
    const list = byParent.get(pid) ?? [];
    list.push(f);
    byParent.set(pid, list);
  }
  for (const list of byParent.values()) list.sort((a, b) => (a.order ?? 0) - (b.order ?? 0));
  const ids = new Set(fields.map((f) => f.id));
  const rows: FieldRow[] = [];
  const seen = new Set<string>();
  const walk = (pid: string | null, depth: number, parentLabel: string) => {
    for (const f of byParent.get(pid) ?? []) {
      if (seen.has(f.id)) continue;
      seen.add(f.id);
      const opts = (f.specialSettings as { options?: unknown } | undefined)?.options;
      rows.push({
        id: f.id,
        label: f.label || '(未命名)',
        code: f.code || '',
        typeLabel: f.typeLabel || FIELD_TYPE_LABEL_MAP[f.type] || String(f.type),
        required: f.required === true,
        readonly: f.readonly === true,
        visible: f.visible !== false,
        depth,
        parentLabel,
        optionCount: Array.isArray(opts) ? opts.length : null,
      });
      walk(f.id, depth + 1, f.label || '');
    }
  };
  walk(null, 0, '');
  // 父节点丢失的孤儿字段放最后，不吞掉
  for (const f of fields) {
    if (!seen.has(f.id) && (f.parentId === null || !ids.has(f.parentId))) {
      seen.add(f.id);
      rows.push({
        id: f.id,
        label: f.label || '(未命名)',
        code: f.code || '',
        typeLabel: f.typeLabel || String(f.type),
        required: f.required === true,
        readonly: f.readonly === true,
        visible: f.visible !== false,
        depth: 0,
        parentLabel: '',
        optionCount: null,
      });
    }
  }
  return rows;
}

// ---------------- 流程图 ----------------

function normalizeFlowNodes(raw: unknown): FlowNode[] {
  if (!Array.isArray(raw)) return [];
  const out: FlowNode[] = [];
  for (const item of raw) {
    const n = asRecord(item);
    if (!n) continue;
    if (n.type === 'condition') {
      const branches = Array.isArray(n.branches) ? (n.branches as unknown[]) : [];
      const node: ConditionNode = {
        id: String(n.id ?? `cond_${out.length}`),
        type: 'condition',
        name: String(n.name ?? '条件分支'),
        branches: branches
          .map((b) => asRecord(b))
          .filter((b): b is Record<string, unknown> => !!b)
          .map((b, i): ConditionBranch => {
            const cond = asRecord(b.condition) ?? {};
            return {
              ...(b as unknown as ConditionBranch),
              id: String(b.id ?? `br_${i}`),
              name: String(b.name ?? `条件${i + 1}`),
              priority: Number(b.priority ?? i + 1),
              isDefault: b.isDefault === true,
              condition: {
                logic: cond.logic === 'any' ? 'any' : 'all',
                rules: Array.isArray(cond.rules) ? (cond.rules as ConditionBranch['condition']['rules']) : [],
              },
              children: normalizeFlowNodes(b.children),
            };
          }),
      };
      out.push(node);
      continue;
    }
    // 其余一律按审核节点（上游只有 approval / condition 两种）
    const def = createApprovalNode();
    const approver = { ...def.approver, ...(asRecord(n.approver) ?? {}) } as ApprovalNode['approver'];
    approver.members = Array.isArray(approver.members) ? approver.members : [];
    approver.roles = Array.isArray(approver.roles) ? approver.roles : [];
    const cc = { ...def.cc, ...(asRecord(n.cc) ?? {}) } as ApprovalNode['cc'];
    cc.members = Array.isArray(cc.members) ? cc.members : [];
    cc.roles = Array.isArray(cc.roles) ? cc.roles : [];
    const node: ApprovalNode = {
      ...def,
      ...(n as unknown as ApprovalNode),
      id: String(n.id ?? def.id),
      type: 'approval',
      name: String(n.name ?? def.name),
      approver,
      cc,
      fields: Array.isArray(n.fields) ? (n.fields as ApprovalNode['fields']) : [],
      buttons: Array.isArray(n.buttons) ? (n.buttons as ApprovalNode['buttons']) : def.buttons,
      advanced: { ...def.advanced, ...(asRecord(n.advanced) ?? {}) } as ApprovalNode['advanced'],
      signature: { ...def.signature, ...(asRecord(n.signature) ?? {}) } as ApprovalNode['signature'],
    };
    out.push(node);
  }
  return out;
}

/** 是否上游审批设计器的节点树（只有 approval / condition 两种节点）；不是的话（例如通用 nodes+edges 图）查看器改用结构树 */
export function isDesignerFlow(payload: unknown): boolean {
  const outer = asRecord(payload) ?? {};
  const flow = asRecord(outer.flow) ?? outer;
  const nodes = flow.nodes;
  if (!Array.isArray(nodes)) return false;
  const ok = (list: unknown[]): boolean =>
    list.every((n) => {
      const r = asRecord(n);
      if (!r) return false;
      if (r.type === 'approval') return true;
      if (r.type === 'condition') {
        const branches = Array.isArray(r.branches) ? (r.branches as unknown[]) : [];
        return branches.every((b) => {
          const children = asRecord(b)?.children;
          return children === undefined || (Array.isArray(children) && ok(children));
        });
      }
      return false;
    });
  return ok(nodes as unknown[]);
}

/** payload 可能是 {flow:{nodes,settings}}、{nodes,settings} 或带 version 的外壳 */
export function normalizeFlow(payload: unknown, columnName = ''): FlowModel {
  const outer = asRecord(payload) ?? {};
  const flow = asRecord(outer.flow) ?? outer;
  const settings = { ...createFlowSettings(), ...(asRecord(flow.settings) ?? {}) } as FlowModel['settings'];
  return {
    version: Number(outer.version ?? flow.version ?? 1) || 1,
    systemAppId: null,
    columnId: null,
    columnName,
    nodes: normalizeFlowNodes(clone(flow.nodes ?? [])),
    settings,
  };
}

/** 统计节点数（查看器标题用；也给单测） */
export function countFlowNodes(nodes: FlowNode[]): { approval: number; condition: number } {
  let approval = 0;
  let condition = 0;
  const walk = (list: FlowNode[]) => {
    for (const n of list) {
      if (n.type === 'condition') {
        condition += 1;
        n.branches.forEach((b) => walk(b.children));
      } else approval += 1;
    }
  };
  walk(nodes);
  return { approval, condition };
}

// ---------------- 打印模板 ----------------

/** payload 可能是 {template_data, fields} 或直接是 TemplateData；缺 cells / 尺寸的按编辑器默认补齐 */
export function printTemplateSource(payload: unknown): Record<string, unknown> | null {
  const outer = asRecord(payload) ?? {};
  for (const k of ['template_data', 'templateData', 'content', 'data', 'layout']) {
    const r = asRecord(outer[k]);
    if (r && Array.isArray(r.cells)) return r;
  }
  return Array.isArray(outer.cells) ? outer : null;
}

/** 有没有可预览的版式（cells 网格）；没有的话查看器改用结构树 */
export function hasPrintLayout(payload: unknown): boolean {
  return printTemplateSource(payload) !== null;
}

export function normalizePrintTemplate(payload: unknown): { data: TemplateData; fields: PersistedFieldSchema[] } {
  const outer = asRecord(payload) ?? {};
  const raw = printTemplateSource(payload) ?? {};
  const fields = Array.isArray(outer.fields) ? (clone(outer.fields) as PersistedFieldSchema[]) : [];
  const cellsRaw = Array.isArray(raw.cells) ? (raw.cells as unknown[]) : [];
  const rows = Math.max(cellsRaw.length, 1);
  const cols = Math.max(
    1,
    ...cellsRaw.map((r) => (Array.isArray(r) ? r.length : 0)),
    Array.isArray(raw.colWidths) ? (raw.colWidths as unknown[]).length : 0,
  );
  const cells = Array.from({ length: rows }, (_, r) => {
    const row = Array.isArray(cellsRaw[r]) ? (cellsRaw[r] as unknown[]) : [];
    return Array.from({ length: cols }, (_, c) => {
      const cell = asRecord(row[c]);
      return cell ? { ...makeCell(), ...clone(cell), style: asRecord(cell.style) ?? {} } : makeCell();
    });
  });
  const nums = (v: unknown, len: number, dft: number) =>
    Array.from({ length: len }, (_, i) => {
      const n = Array.isArray(v) ? Number((v as unknown[])[i]) : NaN;
      return Number.isFinite(n) && n > 0 ? n : dft;
    });
  const data: TemplateData = {
    ...(clone(raw) as unknown as TemplateData),
    cells: cells as TemplateData['cells'],
    rowHeights: nums(raw.rowHeights, rows, SHEET_DEFAULTS.defaultRowHeight),
    colWidths: nums(raw.colWidths, cols, SHEET_DEFAULTS.defaultColWidth),
    merges: Array.isArray(raw.merges) ? (clone(raw.merges) as TemplateData['merges']) : [],
    printOptions: { ...makeDefaultPrintOptions(), ...(asRecord(raw.printOptions) ?? {}) } as TemplateData['printOptions'],
    paper: { ...makeDefaultPaper(), ...(asRecord(raw.paper) ?? {}) } as TemplateData['paper'],
    repeatRows: Array.isArray(raw.repeatRows) ? (raw.repeatRows as number[]) : [],
    subformRegions: Array.isArray(raw.subformRegions) ? (clone(raw.subformRegions) as TemplateData['subformRegions']) : [],
  };
  return { data, fields };
}

// ---------------- 其他定义（页面 / 仪表盘 / 聚合页 / 数据工厂） ----------------

export interface JsonTreeNode {
  id: string;
  label: string;
  children?: JsonTreeNode[];
}

/** 被视为敏感的键：值一律不展示（定义里不该有，但 DF 画布可能带连接配置，前端再挡一次） */
const SECRET_KEY = /pass(word)?|secret|token|api[_-]?key|access[_-]?key|credential|dsn|conn(ection)?_?str/i;

/** 结构化 JSON → 只读树（最多 depth 层、每层最多 limit 项，避免巨型定义卡死页面） */
export function jsonToTree(v: unknown, depth = 6, limit = 200): JsonTreeNode[] {
  let seq = 0;
  const build = (key: string, val: unknown, d: number): JsonTreeNode => {
    seq += 1;
    const id = `n${seq}`;
    if (SECRET_KEY.test(key)) return { id, label: `${key}: ******` };
    if (val === null || typeof val !== 'object') {
      const text = typeof val === 'string' ? (val.length > 120 ? `${val.slice(0, 120)}…` : val) : String(val);
      return { id, label: key ? `${key}: ${text}` : text };
    }
    const entries = Array.isArray(val) ? val.map((x, i) => [`[${i}]`, x] as const) : Object.entries(val as object);
    const label = Array.isArray(val) ? `${key} [${val.length}]` : `${key} {${entries.length}}`;
    if (d >= depth) return { id, label: `${label} …` };
    const children = entries.slice(0, limit).map(([k, x]) => build(String(k), x, d + 1));
    if (entries.length > limit) children.push({ id: `${id}_more`, label: `… 另有 ${entries.length - limit} 项未展开` });
    return { id, label, children };
  };
  const root = asRecord(v);
  if (root) return Object.entries(root).map(([k, x]) => build(k, x, 1));
  if (Array.isArray(v)) return v.map((x, i) => build(`[${i}]`, x, 1));
  return [build('', v, 1)];
}
