import type { Component } from 'vue';
import { Finished, MagicStick, Operation, Postcard, Reading, Share, VideoPlay } from '@element-plus/icons-vue';
import type {
  AiParamSpec,
  AiParamType,
  AiToolDefinition,
  AiToolRunStep,
  AiToolsMeta,
  AiWfAssign,
  AiWfAssignOp,
  AiWfBranch,
  AiWfCondition,
  AiWfEdge,
  AiWfGroup,
  AiWfLlmConfig,
  AiWfNode,
  AiWfNodeType,
  AiWfOperand,
  AiWorkflow,
} from '@/service/api/ai-tools';
import { compactParamSpec } from '../param-types';
import { extName } from '@/utils/ext-name';

/**
 * 工作流（logic.workflow）在前端的全部「不带界面」的逻辑：
 * 节点有哪些变量、一个节点能引用谁、本地体检、新建 / 删除 / 插入节点、自动排列、和单步处理互转、存盘前的精简。
 *
 * 规则和后端 Workflow\WorkflowParser 保持一致（后端保存时还会再校验一遍，以后端为准）；
 * 这里的体检只是为了让问题在画布上当场标出来，不用等保存。
 */

export const ELSE_PORT = 'else';
export const WF_KEY_PATTERN = /^[a-z][a-z0-9_]{0,31}$/;
const REF_PATTERN = /^([a-z][a-z0-9_]{0,31})\.([a-z][a-z0-9_]{0,31})$/;
const TEMPLATE_REF = /\{\{\s*([a-z][a-z0-9_]*)\s*\}\}/g;
const TEMPLATE_DOT_REF = /\{\{\s*([a-z][a-z0-9_]*\.[a-z][a-z0-9_]*)\s*\}\}/g;

export interface WfNodeMeta {
  type: AiWfNodeType;
  label: string;
  hint: string;
  icon: Component;
  /** 新节点标识的前缀 */
  prefix: string;
  /** 能不能从左侧面板添加（开始 / 结束各只有一个，不能加也不能删） */
  addable: boolean;
}

export const WF_NODE_METAS: Record<AiWfNodeType, WfNodeMeta> = {
  start: { type: 'start', label: '开始', get hint() {
    return `${extName.tool}的输入从这里进来`;
  }, icon: VideoPlay, prefix: 'start', addable: false },
  llm: { type: 'llm', label: '大模型', hint: '看图、理解文字、提取、判断、写内容', icon: MagicStick, prefix: 'llm', addable: true },
  ocr: { type: 'ocr', label: '标准证照识别', hint: '发票、行驶证这类固定版式，更准更省', icon: Postcard, prefix: 'ocr', addable: true },
  knowledge: { type: 'knowledge', label: '知识检索', hint: '取企业专家库里的资料，交给后面的大模型参考', icon: Reading, prefix: 'kb', addable: true },
  condition: { type: 'condition', label: '条件判断', hint: '按规则分情况走不同的路，不花额度', icon: Share, prefix: 'cond', addable: true },
  transform: { type: 'transform', label: '变量处理', hint: '算日期、算数、拼文字、按条件取值，不花额度', icon: Operation, prefix: 'calc', addable: true },
  end: { type: 'end', label: '结束', get hint() {
    return `把结果交给${extName.tool}的输出`;
  }, icon: Finished, prefix: 'end', addable: false },
};

export const WF_ADDABLE_TYPES: AiWfNodeType[] = ['llm', 'ocr', 'knowledge', 'condition', 'transform'];

export const WF_DEFAULT_LIMITS = { nodes: 30, llm: 8, branches: 8, assigns: 20, sources: 6, seconds: 180 };

export const WF_COMPARE_OPS: { value: AiWfCondition['op']; label: string; unary: boolean }[] = [
  { value: 'eq', label: '等于', unary: false },
  { value: 'ne', label: '不等于', unary: false },
  { value: 'gt', label: '大于', unary: false },
  { value: 'gte', label: '大于等于', unary: false },
  { value: 'lt', label: '小于', unary: false },
  { value: 'lte', label: '小于等于', unary: false },
  { value: 'contains', label: '包含', unary: false },
  { value: 'not_contains', label: '不包含', unary: false },
  { value: 'in', label: '属于', unary: false },
  { value: 'not_in', label: '不属于', unary: false },
  { value: 'empty', label: '为空', unary: true },
  { value: 'not_empty', label: '不为空', unary: true },
];

export const WF_ASSIGN_OPS: { value: AiWfAssignOp; label: string; hint: string }[] = [
  { value: 'value', label: '取值', hint: '原样取一个变量或固定值' },
  { value: 'case', label: '按条件取值', hint: '满足哪种情况就取哪个值' },
  { value: 'coalesce', label: '取第一个有值的', hint: '按顺序看几个来源，谁先有值用谁' },
  { value: 'date_add', label: '日期加减', hint: '日期加上或减去若干天' },
  { value: 'date_diff', label: '相差天数', hint: '结束日期减开始日期' },
  { value: 'math', label: '数值计算', hint: '两个数加减乘除' },
  { value: 'text', label: '文本拼接', hint: '把几个变量拼成一段话' },
  { value: 'count', label: '列表计数', hint: '明细表或多选有几项' },
  { value: 'pick', label: '取第几项', hint: '从明细表或多选里取一项' },
];

/** 体检 / 找变量时用到的上下文：工作流本身 + 工具的输入输出 + 证照识别各模板的固定字段 */
export interface WfContext {
  wf: AiWorkflow;
  inputs: AiParamSpec[];
  outputs: AiParamSpec[];
  ocrTemplates: AiToolsMeta['ocr_templates'];
}

export function wfContext(definition: AiToolDefinition, meta: AiToolsMeta | null): WfContext {
  return {
    wf: definition.logic.workflow ?? { nodes: [], edges: [] },
    inputs: definition.inputs,
    outputs: definition.outputs,
    ocrTemplates: meta?.ocr_templates ?? [],
  };
}

// ---------- 值从哪来 ----------

export function isRefOperand(op: AiWfOperand | null | undefined): op is string {
  return typeof op === 'string';
}

export function isConstOperand(op: AiWfOperand | null | undefined): op is { const: unknown } {
  return typeof op === 'object' && op !== null && 'const' in op;
}

export function isTodayOperand(op: AiWfOperand | null | undefined): op is { today: number } {
  return typeof op === 'object' && op !== null && 'today' in op;
}

export function operandFilled(op: AiWfOperand | null | undefined): boolean {
  if (isRefOperand(op)) return op.trim() !== '';
  if (isTodayOperand(op)) return true;
  if (isConstOperand(op)) return !(op.const === null || op.const === undefined || op.const === '' || (Array.isArray(op.const) && !op.const.length));
  return false;
}

export function splitRef(ref: string): [string, string] | null {
  const m = REF_PATTERN.exec(ref);
  return m ? [m[1], m[2]] : null;
}

/** 固定值输入框里的文字 → 存的值：像数的存成数（「0123」这种编号不算），其余存文字 */
export function parseConstText(text: string, asList = false): unknown {
  if (asList) {
    return text
      .split(/[,，、;；\n]/)
      .map((s) => s.trim())
      .filter(Boolean);
  }
  const t = text.trim();
  if (/^-?(?:0|[1-9]\d*)(?:\.\d+)?$/.test(t)) return Number(t);
  return text;
}

export function constText(value: unknown): string {
  if (value === null || value === undefined) return '';
  if (Array.isArray(value)) return value.map(String).join('、');
  if (typeof value === 'boolean') return value ? '是' : '否';
  return String(value);
}

// ---------- 节点、连线 ----------

export function findNode(wf: AiWorkflow, id: string | null | undefined): AiWfNode | undefined {
  return id ? wf.nodes.find((n) => n.id === id) : undefined;
}

export function nodeTitle(node: AiWfNode): string {
  return node.name.trim() || WF_NODE_METAS[node.type].label;
}

export function llmOutputs(node: AiWfNode): AiParamSpec[] {
  return Array.isArray(node.outputs) ? node.outputs : [];
}

export function endMapping(node: AiWfNode): Record<string, (AiWfOperand | null)[]> {
  return node.outputs && !Array.isArray(node.outputs) ? node.outputs : {};
}

export function edgeId(e: AiWfEdge): string {
  return `${e.from}>${e.to}>${e.port ?? ''}`;
}

export function outgoing(wf: AiWorkflow, id: string): AiWfEdge[] {
  return wf.edges.filter((e) => e.from === id);
}

export function incoming(wf: AiWorkflow, id: string): AiWfEdge[] {
  return wf.edges.filter((e) => e.to === id);
}

function reach(wf: AiWorkflow, root: string, forward: boolean): Set<string> {
  const seen = new Set<string>([root]);
  const stack = [root];
  while (stack.length) {
    const id = stack.pop() as string;
    wf.edges.forEach((e) => {
      const [a, b] = forward ? [e.from, e.to] : [e.to, e.from];
      if (a === id && !seen.has(b)) {
        seen.add(b);
        stack.push(b);
      }
    });
  }
  return seen;
}

/** 一个节点的所有上游节点（不含自己） */
export function ancestorsOf(wf: AiWorkflow, id: string): Set<string> {
  const set = reach(wf, id, false);
  set.delete(id);
  return set;
}

/** 新连一条线会不会成环：to 已经能走到 from 就会 */
export function wouldCycle(wf: AiWorkflow, from: string, to: string): boolean {
  return from === to || reach(wf, to, true).has(from);
}

/** 拓扑顺序；成环时返回 null */
export function topoOrder(wf: AiWorkflow): string[] | null {
  const indeg = new Map<string, number>(wf.nodes.map((n) => [n.id, 0]));
  wf.edges.forEach((e) => {
    if (indeg.has(e.to) && indeg.has(e.from)) indeg.set(e.to, (indeg.get(e.to) ?? 0) + 1);
  });
  const queue = wf.nodes.filter((n) => indeg.get(n.id) === 0).map((n) => n.id);
  const order: string[] = [];
  while (queue.length) {
    const id = queue.shift() as string;
    order.push(id);
    wf.edges.forEach((e) => {
      if (e.from !== id || !indeg.has(e.to)) return;
      const d = (indeg.get(e.to) ?? 0) - 1;
      indeg.set(e.to, d);
      if (d === 0) queue.push(e.to);
    });
  }
  return order.length === wf.nodes.length ? order : null;
}

// ---------- 变量 ----------

const KNOWLEDGE_VARS: AiParamSpec[] = [
  { key: 'text', label: '资料内容', type: 'long_text' },
  { key: 'count', label: '资料篇数', type: 'number' },
];

function constType(value: unknown): AiParamType {
  if (typeof value === 'boolean') return 'boolean';
  return typeof value === 'number' ? 'number' : 'text';
}

/**
 * 一个来源的类型：变量 → 它的定义；固定值 → 按值猜；今天 ± N → 日期。
 * local 是变量处理节点里排在前面、已经算出来的变量。
 */
function operandSpec(ctx: WfContext, op: AiWfOperand | null | undefined, selfId: string, local: Map<string, AiParamSpec>, depth: number): { spec: AiParamSpec | null; type: AiParamType } {
  if (isRefOperand(op)) {
    const parts = splitRef(op);
    if (!parts) return { spec: null, type: 'text' };
    const spec = parts[0] === selfId ? (local.get(parts[1]) ?? null) : (varsOf(ctx, findNode(ctx.wf, parts[0]), depth + 1).find((v) => v.key === parts[1]) ?? null);
    return { spec, type: spec?.type ?? 'text' };
  }
  if (isTodayOperand(op)) return { spec: null, type: 'date' };
  if (isConstOperand(op)) return { spec: null, type: constType(op.const) };
  return { spec: null, type: 'text' };
}

function assignSpec(ctx: WfContext, a: AiWfAssign, selfId: string, local: Map<string, AiParamSpec>, depth: number): AiParamSpec {
  const label = a.label?.trim() || a.key;
  let source: AiParamSpec | null = null;
  let inferred: AiParamType = 'text';
  if (a.op === 'value') ({ spec: source, type: inferred } = operandSpec(ctx, a.value, selfId, local, depth));
  else if (a.op === 'coalesce') ({ spec: source, type: inferred } = operandSpec(ctx, a.values?.[0], selfId, local, depth));
  else if (a.op === 'case') inferred = operandSpec(ctx, a.cases?.[0]?.then, selfId, local, depth).type;
  else if (a.op === 'math' || a.op === 'date_diff' || a.op === 'count') inferred = 'number';
  else if (a.op === 'date_add') inferred = 'date';

  if (!a.type && source) {
    const spec: AiParamSpec = { key: a.key, label, type: source.type };
    if (source.enum) spec.enum = source.enum;
    if (source.item) spec.item = source.item;
    return spec;
  }
  return { key: a.key, label, type: a.type ?? inferred };
}

function varsOf(ctx: WfContext, node: AiWfNode | undefined, depth: number): AiParamSpec[] {
  // 引用关系是有向无环的，正常不会递归很深；防一手坏数据
  if (!node || depth > 40) return [];
  switch (node.type) {
    case 'start':
      return ctx.inputs;
    case 'llm':
      return llmOutputs(node);
    case 'ocr': {
      const t = ctx.ocrTemplates.find((x) => x.key === node.config?.ocr_template);
      return (t?.outputs ?? []).map((o) => ({ key: o.key, label: o.label, type: o.type }));
    }
    case 'knowledge':
      return KNOWLEDGE_VARS;
    case 'transform': {
      const local = new Map<string, AiParamSpec>();
      (node.assigns ?? []).forEach((a) => {
        if (a.key && !local.has(a.key)) local.set(a.key, assignSpec(ctx, a, node.id, local, depth));
      });
      return [...local.values()];
    }
    default:
      return [];
  }
}

/** 这个节点对外提供的变量（条件判断、结束没有） */
export function nodeVars(ctx: WfContext, node: AiWfNode | undefined): AiParamSpec[] {
  return varsOf(ctx, node, 0);
}

export interface WfVar {
  ref: string;
  spec: AiParamSpec;
}

export interface WfVarGroup {
  nodeId: string;
  title: string;
  type: AiWfNodeType;
  vars: WfVar[];
}

/**
 * 一个节点里能选的变量：它所有上游节点的变量，按流程先后分组（开始在最前）。
 * 变量处理节点里，第 assignIndex 个变量还能用本节点里排在它前面的。
 */
export function varGroups(ctx: WfContext, nodeId: string, assignIndex?: number): WfVarGroup[] {
  const up = ancestorsOf(ctx.wf, nodeId);
  const order = topoOrder(ctx.wf) ?? ctx.wf.nodes.map((n) => n.id);
  const groups: WfVarGroup[] = [];
  order.forEach((id) => {
    if (!up.has(id)) return;
    const node = findNode(ctx.wf, id);
    const vars = nodeVars(ctx, node);
    if (!node || !vars.length) return;
    groups.push({
      nodeId: id,
      title: node.type === 'start' ? `${extName.tool}的输入` : nodeTitle(node),
      type: node.type,
      vars: vars.map((spec) => ({ ref: `${id}.${spec.key}`, spec })),
    });
  });
  const self = findNode(ctx.wf, nodeId);
  if (self?.type === 'transform' && assignIndex !== undefined && assignIndex > 0) {
    const before = new Set((self.assigns ?? []).slice(0, assignIndex).map((a) => a.key));
    const vars = nodeVars(ctx, self).filter((v) => before.has(v.key));
    if (vars.length) groups.push({ nodeId, title: '本节点前面算出的', type: 'transform', vars: vars.map((spec) => ({ ref: `${nodeId}.${spec.key}`, spec })) });
  }
  return groups;
}

/** 给人看的变量名：「节点名 · 变量名」；开始节点的变量就是工具的输入，只写变量名。ok = false 表示引用已经失效 */
export function refLabel(ctx: WfContext, ref: string): { text: string; ok: boolean } {
  const parts = splitRef(ref);
  const node = parts ? findNode(ctx.wf, parts[0]) : undefined;
  const spec = parts ? nodeVars(ctx, node).find((v) => v.key === parts[1]) : undefined;
  if (!node || !spec) return { text: ref || '未选择', ok: false };
  const label = spec.label || spec.key;
  return { text: node.type === 'start' ? label : `${nodeTitle(node)} · ${label}`, ok: true };
}

export function operandLabel(ctx: WfContext, op: AiWfOperand | null | undefined): string {
  if (isRefOperand(op)) return op ? refLabel(ctx, op).text : '未选择';
  if (isTodayOperand(op)) {
    if (!op.today) return '今天';
    return op.today > 0 ? `今天 + ${op.today} 天` : `今天 − ${Math.abs(op.today)} 天`;
  }
  if (isConstOperand(op)) return `「${constText(op.const)}」`;
  return '未选择';
}

// ---------- 本地体检 ----------

export interface WfProblem {
  text: string;
  /** 问题出在哪个节点；null = 整体问题 */
  nodeId: string | null;
}

class Checker {
  readonly problems: WfProblem[] = [];

  private readonly up = new Map<string, Set<string>>();

  constructor(readonly ctx: WfContext) {}

  add(nodeId: string | null, text: string) {
    this.problems.push({ nodeId, text });
  }

  private ancestors(id: string): Set<string> {
    let set = this.up.get(id);
    if (!set) {
      set = ancestorsOf(this.ctx.wf, id);
      this.up.set(id, set);
    }
    return set;
  }

  /** 引用是否有效；无效时记一条问题 */
  ref(node: AiWfNode, ref: string, where: string, local?: Set<string>): AiParamSpec | null {
    const parts = splitRef(ref);
    if (!parts) {
      this.add(node.id, `${where}还没有选`);
      return null;
    }
    const [from, key] = parts;
    if (from === node.id) {
      const spec = local?.has(key) ? nodeVars(this.ctx, node).find((v) => v.key === key) : undefined;
      if (!spec) this.add(node.id, `${where}只能用本节点里排在它前面的变量`);
      return spec ?? null;
    }
    const src = findNode(this.ctx.wf, from);
    if (!src) {
      this.add(node.id, `${where}用到的节点已经删掉了`);
      return null;
    }
    if (!this.ancestors(node.id).has(from)) {
      this.add(node.id, `${where}用了「${nodeTitle(src)}」的变量，但它不在这个节点的上游`);
      return null;
    }
    const spec = nodeVars(this.ctx, src).find((v) => v.key === key);
    if (!spec) this.add(node.id, `${where}用到的变量在「${nodeTitle(src)}」里已经没有了`);
    return spec ?? null;
  }

  operand(node: AiWfNode, op: AiWfOperand | null | undefined, where: string, local?: Set<string>): boolean {
    if (!operandFilled(op)) {
      this.add(node.id, `${where}还没有填`);
      return false;
    }
    return isRefOperand(op) ? this.ref(node, op, where, local) !== null : true;
  }

  group(node: AiWfNode, g: AiWfGroup, where: string, local?: Set<string>) {
    if (!g.conditions?.length) {
      this.add(node.id, `${where}至少要有一个条件`);
      return;
    }
    g.conditions.forEach((c, j) => {
      const at = `${where}第 ${j + 1} 个条件`;
      this.operand(node, c.left, `${at}的左边`, local);
      const unary = WF_COMPARE_OPS.find((o) => o.value === c.op)?.unary;
      if (!unary) this.operand(node, c.right, `${at}的右边`, local);
    });
  }
}

function checkLlm(c: Checker, node: AiWfNode) {
  const inputs = node.inputs ?? [];
  if (!inputs.length) c.add(node.id, '至少要选一个输入变量');
  inputs.forEach((i) => c.ref(node, i.from, `输入「${i.key}」`));
  const keys = new Set(inputs.map((i) => i.key));
  const template = node.config?.template ?? '';
  if (!template.trim()) c.add(node.id, '任务说明还是空的');
  new Set([...template.matchAll(TEMPLATE_REF)].map((m) => m[1])).forEach((k) => {
    if (!keys.has(k)) c.add(node.id, `任务说明里用了没有选进来的变量 {{${k}}}`);
  });
  const outs = llmOutputs(node);
  if (!outs.length) c.add(node.id, '至少要有一个输出项');
  if (outs.some((o) => !o.label.trim())) c.add(node.id, '有输出项没有名称');
  if (outs.some((o) => (o.type === 'enum' || o.type === 'multi_enum') && !(o.enum ?? []).filter((s) => s.trim()).length)) c.add(node.id, '选项类的输出项要写上有哪些选项');
  if (new Set(outs.map((o) => o.key)).size < outs.length) c.add(node.id, '输出项的标识重复了');
  (node.config?.knowledge_from ?? []).forEach((kid) => {
    if (findNode(c.ctx.wf, kid)?.type !== 'knowledge' || !ancestorsOf(c.ctx.wf, node.id).has(kid)) c.add(node.id, '参考资料只能取自它上游的「知识检索」节点');
  });
}

function checkCondition(c: Checker, node: AiWfNode, limits: typeof WF_DEFAULT_LIMITS) {
  const { ctx } = c;
  const branches = node.branches ?? [];
  if (!branches.length) c.add(node.id, '至少要有一个分支');
  if (branches.length > limits.branches) c.add(node.id, `分支最多 ${limits.branches} 个`);
  const wired = new Set(outgoing(ctx.wf, node.id).map((e) => e.port ?? ''));
  branches.forEach((b) => {
    c.group(node, b, `「${b.name || '分支'}」`);
    if (!wired.has(b.id)) c.add(node.id, `分支「${b.name || '分支'}」后面没有连线`);
  });
  if (!wired.has(ELSE_PORT)) c.add(node.id, '「否则」后面没有连线');
}

function checkAssign(c: Checker, node: AiWfNode, a: AiWfAssign, local: Set<string>, limits: typeof WF_DEFAULT_LIMITS) {
  const at = `「${a.label?.trim() || a.key}」`;
  if (!a.label?.trim()) c.add(node.id, '有变量没有名称');
  switch (a.op) {
    case 'value':
      c.operand(node, a.value, `${at}的来源`, local);
      break;
    case 'text': {
      const tpl = a.template ?? '';
      if (!tpl.trim()) c.add(node.id, `${at}还没有写拼接的内容`);
      new Set([...tpl.matchAll(TEMPLATE_DOT_REF)].map((m) => m[1])).forEach((r) => c.ref(node, r, `${at}里的 {{${r}}} `, local));
      break;
    }
    case 'math':
      c.operand(node, a.left, `${at}的第一个数`, local);
      c.operand(node, a.right, `${at}的第二个数`, local);
      break;
    case 'date_add':
      c.operand(node, a.date, `${at}的日期`, local);
      c.operand(node, a.days, `${at}的天数`, local);
      break;
    case 'date_diff':
      c.operand(node, a.from, `${at}的开始日期`, local);
      c.operand(node, a.to, `${at}的结束日期`, local);
      break;
    case 'count':
    case 'pick':
      c.operand(node, a.list, `${at}的列表`, local);
      break;
    case 'coalesce': {
      const values = a.values ?? [];
      if (!values.length) c.add(node.id, `${at}至少要有一个来源`);
      if (values.length > limits.sources) c.add(node.id, `${at}的来源最多 ${limits.sources} 个`);
      values.forEach((v, j) => c.operand(node, v, `${at}的第 ${j + 1} 个来源`, local));
      break;
    }
    case 'case': {
      const cases = a.cases ?? [];
      if (!cases.length) c.add(node.id, `${at}至少要有一种情况`);
      if (cases.length > limits.branches) c.add(node.id, `${at}的情况最多 ${limits.branches} 种`);
      cases.forEach((cs, j) => {
        c.group(node, cs, `${at}的第 ${j + 1} 种情况`, local);
        c.operand(node, cs.then, `${at}第 ${j + 1} 种情况的结果`, local);
      });
      if (a.else !== undefined && a.else !== null && isRefOperand(a.else)) c.operand(node, a.else, `${at}「其它情况」的结果`, local);
      break;
    }
    default:
      c.add(node.id, `${at}的算法不支持`);
  }
}

function checkNode(c: Checker, node: AiWfNode, limits: typeof WF_DEFAULT_LIMITS) {
  const { ctx } = c;
  switch (node.type) {
    case 'llm':
      checkLlm(c, node);
      break;
    case 'ocr': {
      if (!node.config?.ocr_template) c.add(node.id, '还没有选证照类型');
      else if (!ctx.ocrTemplates.some((t) => t.key === node.config?.ocr_template)) c.add(node.id, '选的证照类型现在不支持');
      const image = node.config?.image ?? '';
      if (!image) c.add(node.id, '还没有选要识别哪张图片');
      else {
        const spec = c.ref(node, image, '要识别的图片');
        if (spec && spec.type !== 'image' && spec.type !== 'images') c.add(node.id, '要识别的必须是图片类的输入');
      }
      break;
    }
    case 'knowledge':
      if (!(node.config?.knowledge_refs ?? []).length) c.add(node.id, '至少选一个专家库');
      break;
    case 'condition':
      checkCondition(c, node, limits);
      break;
    case 'transform': {
      const assigns = node.assigns ?? [];
      if (!assigns.length) c.add(node.id, '至少要有一个变量');
      if (assigns.length > limits.assigns) c.add(node.id, `变量最多 ${limits.assigns} 个`);
      const local = new Set<string>();
      assigns.forEach((a) => {
        checkAssign(c, node, a, local, limits);
        local.add(a.key);
      });
      break;
    }
    case 'end': {
      const map = endMapping(node);
      ctx.outputs.forEach((o) => {
        const sources = (map[o.key] ?? []).filter(operandFilled);
        const at = `输出「${o.label || o.key}」`;
        if (!sources.length) c.add(node.id, `${at}还没有指定来源`);
        if (sources.length > limits.sources) c.add(node.id, `${at}的来源最多 ${limits.sources} 个`);
        sources.forEach((s) => {
          if (!isRefOperand(s)) return;
          const spec = c.ref(node, s, `${at}的来源`);
          if (spec && o.type === 'table' && spec.type !== 'table') c.add(node.id, `${at}是明细表，来源也必须是明细表`);
        });
      });
      break;
    }
    default:
  }
}

/** 本地体检：和后端的校验同一套口径，问题带节点 id，画布据此标红 */
export function validateWorkflow(ctx: WfContext, limits = WF_DEFAULT_LIMITS): WfProblem[] {
  const c = new Checker(ctx);
  const { wf } = ctx;
  const start = wf.nodes.find((n) => n.type === 'start');
  const end = wf.nodes.find((n) => n.type === 'end');
  if (!start || !end) {
    c.add(null, '工作流要有一个「开始」和一个「结束」');
    return c.problems;
  }
  if (wf.nodes.length > limits.nodes) c.add(null, `工作流最多 ${limits.nodes} 个节点`);
  const llmCount = wf.nodes.filter((n) => n.type === 'llm').length;
  if (llmCount > limits.llm) c.add(null, `一条工作流里最多 ${limits.llm} 个大模型节点（现在 ${llmCount} 个）`);
  if (!topoOrder(wf)) {
    c.add(null, '连线成了环，流程会转不出来');
    return c.problems;
  }

  const forward = reach(wf, start.id, true);
  const backward = reach(wf, end.id, false);
  wf.nodes.forEach((n) => {
    if (!forward.has(n.id)) c.add(n.id, '没有接到流程里（从「开始」走不到它）');
    else if (!backward.has(n.id)) c.add(n.id, n.type === 'start' ? '后面还没有连到「结束」' : '后面没有连到「结束」');
  });
  // 没接进流程的节点先不查里面的内容：接上以后可选的变量会变
  wf.nodes.forEach((n) => {
    if (forward.has(n.id)) checkNode(c, n, limits);
  });
  return c.problems;
}

// ---------- 新建 / 删除 / 插入 ----------

function uniqueId(used: Iterable<string>, prefix: string): string {
  const set = new Set(used);
  for (let i = 1; i < 1000; i += 1) {
    const id = `${prefix}${i}`;
    if (!set.has(id)) return id;
  }
  return `${prefix}${Date.now().toString(36)}`;
}

export function uniqueKey(used: Iterable<string>, base: string): string {
  const set = new Set(used);
  const clean = WF_KEY_PATTERN.test(base) ? base.slice(0, 28) : 'v';
  if (clean !== 'v' && !set.has(clean)) return clean;
  return uniqueId(set, clean === 'v' ? 'v' : `${clean}_`);
}

function uniqueName(wf: AiWorkflow, base: string): string {
  const used = new Set(wf.nodes.map((n) => n.name));
  if (!used.has(base)) return base;
  for (let i = 2; i < 100; i += 1) {
    if (!used.has(`${base} ${i}`)) return `${base} ${i}`;
  }
  return base;
}

export function newCondition(): AiWfCondition {
  return { left: null, op: 'eq', right: null };
}

export function newBranch(existing: AiWfBranch[]): AiWfBranch {
  return { id: uniqueId(existing.map((b) => b.id), 'b'), name: `情况 ${existing.length + 1}`, match: 'all', conditions: [newCondition()] };
}

export function newAssign(existing: AiWfAssign[], op: AiWfAssignOp = 'value'): AiWfAssign {
  const a: AiWfAssign = { key: uniqueId(existing.map((x) => x.key), 'v'), label: `变量 ${existing.length + 1}`, op };
  resetAssignOp(a, op);
  return a;
}

/** 换算法：清掉别的算法的字段，给新算法摆好空位 */
export function resetAssignOp(a: AiWfAssign, op: AiWfAssignOp) {
  const keep: AiWfAssign = { key: a.key, label: a.label, op, type: a.type ?? null };
  (Object.keys(a) as (keyof AiWfAssign)[]).forEach((k) => Reflect.deleteProperty(a, k));
  Object.assign(a, keep);
  if (op === 'value') a.value = null;
  if (op === 'text') a.template = '';
  if (op === 'math') Object.assign(a, { left: null, operator: '+', right: null, digits: null });
  if (op === 'date_add') Object.assign(a, { date: { today: 0 }, days: null });
  if (op === 'date_diff') Object.assign(a, { from: { today: 0 }, to: null });
  if (op === 'count') a.list = null;
  if (op === 'pick') Object.assign(a, { list: null, index: 1, field: null });
  if (op === 'coalesce') a.values = [null];
  if (op === 'case') Object.assign(a, { cases: [{ match: 'all', conditions: [newCondition()], then: null }], else: null });
}

export function createNode(ctx: WfContext, type: AiWfNodeType, pos: [number, number]): AiWfNode {
  const meta = WF_NODE_METAS[type];
  const node: AiWfNode = { id: uniqueId(ctx.wf.nodes.map((n) => n.id), meta.prefix), type, name: uniqueName(ctx.wf, meta.label), pos };
  if (type === 'llm') Object.assign(node, { inputs: [], config: { system: '', template: '', model_tier: 'auto', temperature: 0.1 }, outputs: [] });
  if (type === 'ocr') {
    const image = ctx.inputs.find((p) => p.type === 'image' || p.type === 'images');
    node.config = { ocr_template: ctx.ocrTemplates[0]?.key ?? '', image: image ? `start.${image.key}` : '' };
  }
  if (type === 'knowledge') node.config = { knowledge_refs: [] };
  if (type === 'condition') node.branches = [newBranch([])];
  if (type === 'transform') node.assigns = [newAssign([])];
  return node;
}

const COL = 300;
const ROW = 170;

/**
 * 加一个节点。选中了某个节点时接在它后面：它后面只有一条线就插进这条线中间，没有线就直接连上；
 * 条件判断后面有好几个出口，不替用户决定接哪个，只放在旁边。
 */
export function addNode(ctx: WfContext, type: AiWfNodeType, anchorId: string | null): AiWfNode {
  const { wf } = ctx;
  const anchor = findNode(wf, anchorId);
  const usable = anchor && anchor.type !== 'end' ? anchor : undefined;
  let pos: [number, number];
  if (usable) pos = [usable.pos[0] + COL, usable.pos[1]];
  else {
    const xs = wf.nodes.map((n) => n.pos[0]);
    const ys = wf.nodes.map((n) => n.pos[1]);
    pos = [Math.round((Math.min(...xs) + Math.max(...xs)) / 2), Math.max(...ys) + ROW];
  }
  const node = createNode(ctx, type, pos);

  if (usable && usable.type !== 'condition') {
    const outs = outgoing(wf, usable.id);
    if (outs.length === 1) {
      const next = outs[0].to;
      // 给新节点腾位置：它右边（含原来的下一个节点）的整体右移一格
      wf.nodes.forEach((n) => {
        if (n.id !== usable.id && n.pos[0] >= pos[0]) n.pos = [n.pos[0] + COL, n.pos[1]];
      });
      wf.edges.splice(wf.edges.indexOf(outs[0]), 1);
      wf.edges.push({ from: usable.id, to: node.id });
      wf.edges.push(type === 'condition' ? { from: node.id, to: next, port: ELSE_PORT } : { from: node.id, to: next });
    } else if (!outs.length) {
      wf.edges.push({ from: usable.id, to: node.id });
    } else {
      node.pos = [pos[0], Math.max(...outs.map((e) => findNode(wf, e.to)?.pos[1] ?? pos[1])) + ROW];
    }
  }
  wf.nodes.push(node);
  return node;
}

/** 删节点：连线一起删；它前后各只有一条线时把前后接起来，流程不断 */
export function removeNode(wf: AiWorkflow, id: string): boolean {
  const node = findNode(wf, id);
  if (!node || node.type === 'start' || node.type === 'end') return false;
  const ins = incoming(wf, id);
  const outs = outgoing(wf, id);
  const targets = [...new Set(outs.map((e) => e.to))];
  wf.edges = wf.edges.filter((e) => e.from !== id && e.to !== id);
  if (ins.length === 1 && targets.length === 1 && ins[0].from !== targets[0]) {
    const bridge: AiWfEdge = { from: ins[0].from, to: targets[0] };
    if (ins[0].port) bridge.port = ins[0].port;
    if (!wf.edges.some((e) => edgeId(e) === edgeId(bridge))) wf.edges.push(bridge);
  }
  wf.nodes = wf.nodes.filter((n) => n.id !== id);
  return true;
}

/** 能不能连这条线；不能时返回原因 */
export function connectProblem(wf: AiWorkflow, link: { from: string; to: string; port: string | null }): string | null {
  const { from, to, port } = link;
  const a = findNode(wf, from);
  const b = findNode(wf, to);
  if (!a || !b) return '节点不存在';
  if (from === to) return '不能连到自己';
  if (b.type === 'start') return '不能把线连回「开始」';
  if (a.type === 'end') return '「结束」后面不能再接节点';
  if (a.type === 'condition' && !port) return '从条件判断拉线要从某个分支的出口拉';
  if (wf.edges.some((e) => e.from === from && e.to === to && (e.port ?? '') === (port ?? ''))) return '这条线已经有了';
  if (wouldCycle(wf, from, to)) return '这样连会成环';
  return null;
}

/** 按流程先后从左到右排：列 = 离开始最远要走几步，同一列按原来的上下顺序排开 */
export function autoLayout(wf: AiWorkflow) {
  const order = topoOrder(wf);
  if (!order) return;
  const depth = new Map<string, number>();
  order.forEach((id) => {
    const d = Math.max(-1, ...incoming(wf, id).map((e) => depth.get(e.from) ?? 0)) + 1;
    depth.set(id, d);
  });
  const end = wf.nodes.find((n) => n.type === 'end');
  // 结束永远在最右一列
  if (end) depth.set(end.id, Math.max(...depth.values()));
  const cols = new Map<number, AiWfNode[]>();
  wf.nodes.forEach((n) => {
    const d = depth.get(n.id) ?? 0;
    cols.set(d, [...(cols.get(d) ?? []), n]);
  });
  cols.forEach((nodes, d) => {
    nodes
      .sort((a, b) => a.pos[1] - b.pos[1])
      .forEach((n, i) => {
        n.pos = [40 + d * COL, Math.round(220 + (i - (nodes.length - 1) / 2) * ROW)];
      });
  });
  // 有的线会跨过中间几列（比如条件判断的「否则」直接连到后面）。中间那一列如果只有一个节点、又正好挡在这条线上，
  // 把它往上挪一排，线从它下面过，不从它身上穿过去
  const lifted = new Set<string>();
  wf.edges.forEach((e) => {
    const from = findNode(wf, e.from);
    const to = findNode(wf, e.to);
    const a = depth.get(e.from) ?? 0;
    const b = depth.get(e.to) ?? 0;
    if (!from || !to || b - a < 2 || from.pos[1] !== to.pos[1]) return;
    for (let d = a + 1; d < b; d += 1) {
      const only = cols.get(d) ?? [];
      const n = only[0];
      if (only.length === 1 && n.pos[1] === from.pos[1] && !lifted.has(n.id)) {
        n.pos = [n.pos[0], n.pos[1] - ROW];
        lifted.add(n.id);
      }
    }
  });
}

// ---------- 和单步处理互转 ----------

function clone<T>(v: T): T {
  return JSON.parse(JSON.stringify(v)) as T;
}

/** 「AI 理解」→ 工作流：开始 → 一个大模型节点（原来的任务说明、规则、示例、资料都带过去）→ 结束 */
export function promptToWorkflow(def: AiToolDefinition): AiWorkflow {
  const l = def.logic;
  const config: AiWfLlmConfig = { system: l.system ?? '', template: l.template ?? '', model_tier: l.model_tier ?? 'auto', temperature: typeof l.temperature === 'number' ? l.temperature : 0.1 };
  if (l.examples?.length) config.examples = clone(l.examples);
  if (l.knowledge?.length) config.knowledge = clone(l.knowledge);
  if (l.knowledge_refs?.length) config.knowledge_refs = [...l.knowledge_refs];
  const mapping: Record<string, AiWfOperand[]> = {};
  def.outputs.forEach((o) => {
    mapping[o.key] = [`main.${o.key}`];
  });
  return {
    nodes: [
      { id: 'start', type: 'start', name: '开始', pos: [40, 220] },
      { id: 'main', type: 'llm', name: '大模型处理', pos: [40 + COL, 220], inputs: def.inputs.map((p) => ({ key: p.key, from: `start.${p.key}` })), config, outputs: clone(def.outputs) },
      { id: 'end', type: 'end', name: '结束', pos: [40 + COL * 2, 220], outputs: mapping },
    ],
    edges: [
      { from: 'start', to: 'main' },
      { from: 'main', to: 'end' },
    ],
  };
}

/** 「标准证照 OCR」→ 工作流：开始 → 证照识别 → 结束（输出本来就是证照的固定字段，一一对上） */
export function ocrToWorkflow(def: AiToolDefinition): AiWorkflow {
  const image = def.inputs.find((p) => p.type === 'image' || p.type === 'images');
  const mapping: Record<string, AiWfOperand[]> = {};
  def.outputs.forEach((o) => {
    mapping[o.key] = [`ocr.${o.key}`];
  });
  return {
    nodes: [
      { id: 'start', type: 'start', name: '开始', pos: [40, 220] },
      { id: 'ocr', type: 'ocr', name: '证照识别', pos: [40 + COL, 220], config: { ocr_template: def.logic.ocr_template ?? '', image: image ? `start.${image.key}` : '' } },
      { id: 'end', type: 'end', name: '结束', pos: [40 + COL * 2, 220], outputs: mapping },
    ],
    edges: [
      { from: 'start', to: 'ocr' },
      { from: 'ocr', to: 'end' },
    ],
  };
}

// ---------- 存盘前精简 ----------

function compactCondition(c: AiWfCondition): AiWfCondition {
  const unary = WF_COMPARE_OPS.find((o) => o.value === c.op)?.unary;
  const out: AiWfCondition = { left: c.left ?? null, op: c.op };
  if (!unary) out.right = c.right ?? null;
  return out;
}

function compactGroup(g: AiWfGroup): AiWfGroup {
  return { match: g.match === 'any' ? 'any' : 'all', conditions: (g.conditions ?? []).map(compactCondition) };
}

function compactAssign(a: AiWfAssign): AiWfAssign {
  const out: AiWfAssign = { key: a.key, label: a.label?.trim() || a.key, op: a.op };
  if (a.type) out.type = a.type;
  switch (a.op) {
    case 'value':
      out.value = a.value ?? null;
      break;
    case 'text':
      out.template = a.template ?? '';
      break;
    case 'math':
      Object.assign(out, { left: a.left ?? null, operator: a.operator ?? '+', right: a.right ?? null });
      if (typeof a.digits === 'number') out.digits = a.digits;
      break;
    case 'date_add':
      Object.assign(out, { date: a.date ?? null, days: a.days ?? null });
      break;
    case 'date_diff':
      Object.assign(out, { from: a.from ?? null, to: a.to ?? null });
      break;
    case 'count':
      out.list = a.list ?? null;
      break;
    case 'pick':
      Object.assign(out, { list: a.list ?? null, index: a.index || 1 });
      if (a.field) out.field = a.field;
      break;
    case 'coalesce':
      out.values = (a.values ?? []).filter(operandFilled);
      break;
    case 'case':
      out.cases = (a.cases ?? []).map((c) => ({ ...compactGroup(c), then: c.then ?? null }));
      if (operandFilled(a.else)) out.else = a.else;
      break;
    default:
  }
  return out;
}

function compactLlmConfig(c: AiWfLlmConfig | undefined): AiWfLlmConfig {
  const out: AiWfLlmConfig = { system: c?.system ?? '', template: c?.template ?? '', model_tier: c?.model_tier ?? 'auto' };
  if (typeof c?.temperature === 'number') out.temperature = c.temperature;
  if (c?.examples?.length) out.examples = c.examples;
  if (c?.knowledge?.length) out.knowledge = c.knowledge;
  if (c?.knowledge_refs?.length) out.knowledge_refs = c.knowledge_refs;
  if (c?.knowledge_from?.length) out.knowledge_from = c.knowledge_from;
  return out;
}

/** 发给后端的工作流：每种节点只带它自己的字段，去掉界面上的空位 */
export function compactWorkflow(wf: AiWorkflow, outputs: AiParamSpec[]): AiWorkflow {
  const nodes = wf.nodes.map((n): AiWfNode => {
    const out: AiWfNode = { id: n.id, type: n.type, name: nodeTitle(n), pos: [Math.round(n.pos[0]), Math.round(n.pos[1])] };
    if (n.type === 'llm') {
      out.inputs = (n.inputs ?? []).map((i) => (i.label?.trim() ? { key: i.key, from: i.from, label: i.label.trim() } : { key: i.key, from: i.from }));
      out.config = compactLlmConfig(n.config);
      out.outputs = llmOutputs(n).map(compactParamSpec);
    } else if (n.type === 'ocr') {
      out.config = { ocr_template: n.config?.ocr_template ?? '', image: n.config?.image ?? '' };
    } else if (n.type === 'knowledge') {
      out.config = { knowledge_refs: n.config?.knowledge_refs ?? [] };
    } else if (n.type === 'condition') {
      out.branches = (n.branches ?? []).map((b) => ({ id: b.id, name: b.name?.trim() || '分支', ...compactGroup(b) }));
    } else if (n.type === 'transform') {
      out.assigns = (n.assigns ?? []).map(compactAssign);
    } else if (n.type === 'end') {
      const map = endMapping(n);
      const kept: Record<string, AiWfOperand[]> = {};
      outputs.forEach((o) => {
        kept[o.key] = (map[o.key] ?? []).filter((s): s is AiWfOperand => operandFilled(s));
      });
      out.outputs = kept;
    }
    return out;
  });
  const ids = new Set(nodes.map((n) => n.id));
  const edges = wf.edges.filter((e) => ids.has(e.from) && ids.has(e.to)).map((e): AiWfEdge => (e.port ? { from: e.from, to: e.to, port: e.port } : { from: e.from, to: e.to }));
  return { nodes, edges };
}

// ---------- 运行记录 ----------

/** 上一次测试里各节点算出的变量值（节点 id → 变量名 → 值），单独重跑某一步时当作它的上游 */
export function seedVars(steps: AiToolRunStep[]): Record<string, Record<string, unknown>> {
  const out: Record<string, Record<string, unknown>> = {};
  steps.forEach((s) => {
    if (s.status === 'succeeded' && s.outputs?.values) out[s.node_id] = s.outputs.values;
  });
  return out;
}

/** 节点卡片上的一两行摘要 */
export function nodeSummary(ctx: WfContext, node: AiWfNode): string[] {
  switch (node.type) {
    case 'start':
      return [ctx.inputs.length ? ctx.inputs.map((p) => p.label || p.key).join('、') : '还没有输入字段'];
    case 'llm': {
      const outs = llmOutputs(node);
      return [outs.length ? `输出：${outs.map((o) => o.label || o.key).join('、')}` : '还没有输出项'];
    }
    case 'ocr': {
      const t = ctx.ocrTemplates.find((x) => x.key === node.config?.ocr_template);
      return [t ? t.label : '还没有选证照类型'];
    }
    case 'knowledge': {
      const n = (node.config?.knowledge_refs ?? []).length;
      return [n ? `${n} 个专家库` : '还没有选专家库'];
    }
    case 'transform': {
      const list = node.assigns ?? [];
      return [list.length ? list.map((a) => a.label || a.key).join('、') : '还没有变量'];
    }
    case 'end':
      return [ctx.outputs.length ? ctx.outputs.map((o) => o.label || o.key).join('、') : '还没有输出字段'];
    default:
      return [];
  }
}
