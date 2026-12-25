/**
 * 把 AI 返回的操作集翻译成人话。
 *
 * 操作集是后端刻意选定的输出格式（见 ai-service 的 ModifyOps）：模型只说
 * 「改哪个对象、怎么改」，不重写整份蓝图。好处之一就是能原样摊给用户看
 * 「这次到底改了什么」—— 但 `{"op":"update_field","formKey":"frm_3",...}`
 * 不是人话，所以在这里过一道。
 *
 * 认不出来的操作照原样显示 op 名（普通说法里说「还改了一处」），而不是丢掉：
 * 不能让他以为这次改动比实际更小。
 */

import { extName } from '@/utils/ext-name';

/** 关着时原样是「 AI 小工具」（前面有个空格），一个字都不变 */
const toolWord = () => (extName.enabled ? extName.full : ` ${extName.full}`);
interface Op {
  op?: string;
  key?: string;
  name?: string;
  formKey?: string;
  fieldId?: string;
  nodeId?: string;
  fieldIds?: string[];
  field?: { label?: string; key?: string };
  set?: Record<string, unknown>;
  patternCode?: string;
  flowCode?: string;
  [key: string]: unknown;
}

/** 字段名优先取标签，没有标签才退回 id / key —— 用户认得的是标签 */
function fieldName(op: Op): string {
  return op.field?.label || op.field?.key || op.fieldId || '字段';
}

const VISIBILITY: Record<string, string> = { editable: '能填', readonly: '只能看', hidden: '看不到' };

/** set_node_fields：「能填 2 项，看不到 1 项」；op 里只有字段 id，说个数 */
function nodeFields(op: Op): string[] {
  const counts: Record<string, number> = {};
  for (const item of Array.isArray(op.fields) ? (op.fields as Array<Record<string, unknown>>) : []) {
    const word = VISIBILITY[String(item.visibility ?? '')];
    if (word) counts[word] = (counts[word] ?? 0) + 1;
  }
  return Object.entries(counts).map(([word, n]) => `${word} ${n} 项`);
}

const SET_LABELS: Record<string, string> = {
  label: '名称',
  required: '必填',
  readonly: '只读',
  description: '说明',
  type: '类型',
  options: '选项',
  span: '宽度',
};

function describeSet(set: Record<string, unknown> | undefined): string {
  const keys = Object.keys(set ?? {});
  if (!keys.length) return '';
  return keys.map((key) => SET_LABELS[key] ?? key).join('、');
}

/**
 * 每种操作怎么说。
 *
 * 写成查表而不是一长串 switch，是因为这张表要跟着 ai-service 的 ModifyOps
 * 一起长：新增一种操作时改这里一行，比在分支里找位置插进去更难漏。
 *
 * `inForm` 是「在某张表单里」那半句，栏目级操作不带它。
 */
const DESCRIBERS: Record<
  string,
  (op: Op, inForm: string, names: Record<string, string>) => string
> = {
  add_group: (op) => `新建分组「${op.name ?? ''}」`,
  add_form: (op) => `新建表单「${op.name ?? ''}」`,
  rename_column: (op) => `栏目改名为「${op.name ?? ''}」`,
  move_column: (op, _inForm, names) => `移动栏目「${names[op.key ?? ''] ?? op.key ?? ''}」`,
  remove_column: (op, _inForm, names) => `删除栏目「${names[op.key ?? ''] ?? op.key ?? ''}」`,

  add_field: (op, inForm) =>
    op.parentFieldId ? `${inForm}子表新增列「${fieldName(op)}」` : `${inForm}新增字段「${fieldName(op)}」`,
  add_subform: (op, inForm) => `${inForm}新增明细表「${fieldName(op)}」`,
  update_field: (op, inForm) => {
    const changed = describeSet(op.set);
    return `${inForm}调整字段${changed ? `的${changed}` : ''}`;
  },
  remove_field: (_op, inForm) => `${inForm}删除字段`,
  reorder_fields: (op, inForm) => `${inForm}调整了 ${op.fieldIds?.length ?? 0} 个字段的顺序`,

  set_pattern: (_op, inForm) => `${inForm}换了一套审批走法`,
  update_node_approver: (_op, inForm) => `${inForm}改了审批节点的审批人`,
  rename_node: (op, inForm) => `${inForm}审批节点改名为「${op.name ?? ''}」`,
  insert_node: (op, inForm) =>
    `${inForm}新增审批节点「${op.name ?? ''}」${op.position === 'first' ? '（插到最前）' : ''}`,
  remove_node: (_op, inForm) => `${inForm}删除一个审批节点`,
  move_node: (op, inForm) => `${inForm}调整审批节点 ${op.nodeId ?? ''} 的顺序`,
  set_node_fields: (op, inForm) => `${inForm}设置节点 ${op.nodeId ?? ''} 的字段权限（${nodeFields(op).join('，')}）`,
  set_node_rollback: (op, inForm) =>
    `${inForm}节点 ${op.nodeId ?? ''} ${op.enabled === false ? '关闭' : '开启'}退回（${op.scope ?? 'prev'}）`,
  convert_to_flow: (op, inForm) => `${inForm}普通表单转为流程表单（${op.patternCode ?? ''}）`,

  regenerate_print: (_op, inForm) => `${inForm}重做了打印模板`,

  // 数据工厂的报表名多半和 flowCode 对不上（code 是版式的），能说名字就说名字
  regenerate_data_flow: (op) => `重做了数据工厂报表「${op.name ?? op.flowCode ?? ''}」`,
  remove_data_flow: (op) => `删除数据工厂报表「${op.name ?? op.flowCode ?? ''}」`,

  // AI 小工具挂载：工具名在 op 里没有（只有 toolId），后端 notes 里会有完整一句；这里说清挂到哪、怎么触发
  bind_ai_tool: (op, inForm) => {
    const how = op.trigger === 'button' ? '点按钮运行' : '上传后自动运行';
    const outputs = Array.isArray(op.outputs) ? op.outputs.length : 0;
    // hostLabel 只是候选名：后端先找同名字段，找不到才新建，所以这里不能说死「新建」
    let host = '字段';
    if (typeof op.hostLabel === 'string' && op.hostLabel) host = `字段「${op.hostLabel}」`;
    else if (op.hostFieldId) host = '已有字段';
    return `${inForm}把${toolWord()} #${op.toolId ?? ''} 挂到${host}上，${how}${outputs ? `，回填 ${outputs} 个字段` : '，回填全部出参'}`;
  },
  unbind_ai_tool: (op, inForm) => `${inForm}摘掉${toolWord()}${op.toolId ? ` #${op.toolId}` : ''}的绑定`,
};

/**
 * 给普通用户看的说法（product/41 第 6 节「改动说明」）：「进货单里加上了『送货人』」，不说字段、栏目、节点。
 * 打开「看技术细节」时用上面那张表的原说法。
 */
const PLAIN: Record<string, (op: Op, inForm: string, names: Record<string, string>) => string> = {
  add_group: (op) => `加了一个分组「${op.name ?? ''}」`,
  add_form: (op) => `新加了「${op.name ?? ''}」`,
  rename_column: (op, _inForm, names) => {
    const old = names[op.key ?? ''];
    return old && old !== op.name ? `「${old}」改叫「${op.name ?? ''}」` : `改名为「${op.name ?? ''}」`;
  },
  move_column: (op, _inForm, names) => `挪了「${names[op.key ?? ''] ?? '一项'}」的位置`,
  remove_column: (op, _inForm, names) => `去掉了「${names[op.key ?? ''] ?? '一项'}」`,

  add_field: (op, inForm) =>
    op.parentFieldId
      ? `${inForm ? `${inForm}的` : ''}明细里加了一列「${fieldName(op).replace(/^字段$/, '一项')}」`
      : `${inForm ? `${inForm}里` : ''}加上了「${fieldName(op).replace(/^字段$/, '一项')}」`,
  add_subform: (op, inForm) => `${inForm ? `${inForm}里` : ''}加了一组明细「${fieldName(op).replace(/^字段$/, '明细')}」，一次可以填好几行`,
  update_field: (op, inForm) => {
    const what = op.field?.label ? `「${op.field.label}」` : '一项';
    const set = op.set ?? {};
    if (set.required === true) return `${inForm}${what}以后必须填`;
    if (set.required === false) return `${inForm}${what}以后可以不填`;
    if (typeof set.label === 'string') return `${inForm}${what}改叫「${set.label}」`;
    if (Array.isArray(set.options)) return `${inForm}${what}的可选项改成：${(set.options as unknown[]).map((o) => (typeof o === 'object' && o ? String((o as Record<string, unknown>).label ?? (o as Record<string, unknown>).value ?? '') : String(o))).filter(Boolean).join('、')}`;
    if (set.type) return `${inForm}${what}换了填写方式`;
    return `${inForm}调整了${what}`;
  },
  remove_field: (_op, inForm) => `${inForm ? `${inForm}里` : ''}去掉了一项`,
  reorder_fields: (op, inForm) => `${inForm}调整了 ${op.fieldIds?.length ?? 0} 项的先后顺序`,

  set_pattern: (_op, inForm) => `${inForm}换了审批的走法`,
  update_node_approver: (_op, inForm) => `${inForm}换了审批人`,
  rename_node: (op, inForm) => `${inForm}有一步审批改叫「${op.name ?? ''}」`,
  insert_node: (op, inForm) =>
    op.position === 'first'
      ? `${inForm}最前面加了一步审批「${op.name ?? ''}」`
      : `${inForm}加了一步审批「${op.name ?? ''}」`,
  remove_node: (_op, inForm) => `${inForm}去掉了一步审批`,
  move_node: (op, inForm) => `${inForm}调整了审批的先后顺序${op.position === 'first' ? '，这一步挪到了最前面' : ''}`,
  set_node_fields: (op, inForm) => {
    const parts = nodeFields(op);
    return `${inForm}设好了这一步审批${parts.length ? parts.join('，') : '能填和能看的内容'}`;
  },
  set_node_rollback: (op, inForm) =>
    op.enabled === false
      ? `${inForm}这一步审批不能再退回`
      : `${inForm}这一步审批没弄好可以退回${op.scope === 'all_before' ? '前面任意一步' : '上一步'}重做`,
  convert_to_flow: (_op, inForm) => `${inForm}改成了要审批的单据`,

  regenerate_print: (_op, inForm) => `${inForm}重新排了打印样式`,
  regenerate_data_flow: (op) => `重新做了统计「${op.name ?? ''}」`.replace('「」', ''),
  remove_data_flow: (op) => `去掉了统计「${op.name ?? ''}」`.replace('「」', ''),

  bind_ai_tool: (op, inForm) => {
    const how = op.trigger === 'button' ? '点按钮运行' : '上传后自动运行';
    const host = typeof op.hostLabel === 'string' && op.hostLabel ? `「${op.hostLabel}」` : '一项';
    return `${inForm}在${host}上装了${toolWord()}，${how}，结果自动填好`;
  },
  unbind_ai_tool: (_op, inForm) => `${inForm}摘掉了${toolWord()}`,
};

/**
 * 一条操作一句话。
 *
 * @param formNames 栏目 key → 栏目名，用来把 `frm_3` 说成「合同台账」
 * @param tech 打开了「看技术细节」：用原来的说法（字段、栏目、审批节点）
 */
export function describeOp(
  raw: Record<string, unknown>,
  formNames: Record<string, string>,
  tech = false,
): string {
  const op = raw as Op;
  const form = op.formKey ? (formNames[op.formKey] ?? (tech ? op.formKey : '')) : '';
  const inForm = form ? `「${form}」` : '';

  const describe = (tech ? DESCRIBERS : PLAIN)[op.op ?? ''] ?? DESCRIBERS[op.op ?? ''];

  if (describe) return describe(op, inForm, formNames);
  // 认不出来的操作：技术细节里照原样给操作名；普通说法里不露操作名，但也不能装作没改
  return tech ? `${inForm}${op.op ?? '未知操作'}` : `${inForm}还改了一处`;
}

export function describeOps(
  ops: Array<Record<string, unknown>> | null | undefined,
  formNames: Record<string, string>,
  tech = false,
): string[] {
  return (ops ?? []).map((op) => describeOp(op, formNames, tech));
}
