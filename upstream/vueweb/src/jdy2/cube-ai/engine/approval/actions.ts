/* eslint-disable no-await-in-loop -- 鼠标动作本来就要一步一步来 */
/**
 * 审批流设计器的动作库。
 *
 * 每个动作都是「朝目标靠拢」：先看现状，已经是了就跳过，做了一半就接着做。
 * 所以被打断、刷新、重试都可以原样再跑一遍，不会多加节点。
 * 人改过的、删掉的以人为准：不覆盖、不加回来，回执里写 taken_over。
 */
import type {
  ApprovalNode,
  ConditionBranch,
  ConditionNode,
  FlowNode,
} from '@/views/basic-settings/approval-flow-designer/types';
import {
  CONDITION_OP_LABEL,
  isDateFieldType,
  isDepartmentFieldType,
  isMemberFieldType,
  operatorNeedsRange,
  operatorNeedsValue,
} from '@/views/basic-settings/approval-flow-designer/utils/condition-ops';
import { designerPort, lastSave, readApprovalState } from './bridge';
import {
  FALLBACK_NAME,
  approverProblems,
  fallbackRules,
  flowCoverageProblems,
  hasUnattendedPath,
  isFallback,
} from './coverage';
import { normalizeFieldVisibility } from '@/views/basic-settings/approval-flow-designer/types';
import { attr, choose, fill, find, mark, tap, topmost, visible, waitFor } from './dom';
import type { ApprovalContext } from './host';
import {
  type AddConditionParams,
  type AddNodeParams,
  ApprovalActionError,
  type ApprovalActionName,
  type ApprovalReceipt,
  type ApprovalState,
  type ApprovalStep,
  type FlowContent,
  type OpenParams,
  type RuleSpec,
  type SetApproverParams,
  type SetBranchParams,
  type SetFieldsParams,
} from './types';

const LIST_PATH = '/basic-settings/approval-flow';
const STRATEGY_LABEL = { all: '会签（需全部同意）', any: '或签（任意一人同意）', order: '依次审批' } as const;
const SOURCES = ['member', 'memberField', 'initiator', 'deptLeader'];

class TakenOver extends Error {}

// ---------- 读现状 ----------

function need(editable = true): ApprovalState {
  const s = readApprovalState();
  if (!s) throw new ApprovalActionError('designer_closed', '流转设计器没有打开', true);
  if (editable && s.status !== 'draft') {
    throw new ApprovalActionError(
      'readonly',
      s.status === 'active'
        ? '这条流转正在启用，启用中的版本不能改。要改的话，请你点右上角「新建版本」，再让我继续'
        : '打开的是历史版本，不能改。请你点右上角「新建版本」，或换到设计中的版本，再让我继续',
      true,
    );
  }
  return s;
}

export function fingerprint(flow: FlowContent): string {
  return JSON.stringify({ nodes: flow.nodes, settings: flow.settings });
}

function walk(nodes: FlowNode[], visit: (n: FlowNode | ConditionBranch, chain: string) => void, chain = 'main'): void {
  nodes.forEach((n) => {
    visit(n, chain);
    if (n.type === 'condition') {
      n.branches.forEach((b) => {
        visit(b, n.id);
        walk(b.children, visit, b.id);
      });
    }
  });
}

function lookup(id: string): FlowNode | ConditionBranch | null {
  let hit: FlowNode | ConditionBranch | null = null;
  walk(need(false).flow.nodes, (n) => {
    if (n.id === id) hit = n;
  });
  return hit;
}

/** 代号没登记过 = 前面的步骤没做；登记过但画布上没了 = 人删掉了 */
function byKey(ctx: ApprovalContext, key: string): FlowNode | ConditionBranch {
  const id = ctx.refs[key];
  if (id === null) throw new TakenOver('这个节点已经去掉了，我就不加回来了');
  if (!id) throw new ApprovalActionError('ref_missing', '这一步要用的节点还没有搭出来');
  const hit = lookup(id);
  if (!hit) throw new TakenOver('你删掉了这个节点，我就不加回来了');
  return hit;
}

function chainOf(id: string): FlowNode[] {
  const s = need(false);
  if (id === 'main') return s.flow.nodes;
  return (lookup(id) as ConditionBranch | null)?.children ?? [];
}

function remember(ctx: ApprovalContext, id: string, facet: string, value: string): void {
  ctx.written[`${id}.${facet}`] = value;
}

/** AI 写完过：和写的不一样就是人改的。还没写完过：既不是出厂的、也不像做了一半，就是人改的 */
function guardHuman(ctx: ApprovalContext, id: string, facet: string, now: string, untouched: boolean, what: string): void {
  const mine = ctx.written[`${id}.${facet}`];
  if (mine === undefined ? untouched : mine === now) return;
  throw new TakenOver(`${what}你改过，按你的来`);
}

// ---------- 节点：增、删、改名 ----------

async function select(ctx: ApprovalContext, id: string): Promise<void> {
  if (need().selectedId === id) return;
  const el = find(`${attr('node', id)} ${mark('approval.node-body')}, ${attr('branch', id)} ${mark('approval.branch-expr')}`);
  if (!el) throw new ApprovalActionError('target_missing', '画布上没找到这个节点', true);
  await tap(ctx, el, '这个节点');
  await waitFor(ctx, () => need().selectedId === id, '右侧设置');
}

async function rename(ctx: ApprovalContext, id: string, name: string, defaults: RegExp): Promise<void> {
  const now = lookup(id)?.name ?? '';
  if (now === name) return;
  // 名字打到一半被打断，失焦时设计器会把半截名字存下，这不算人改的
  const half = ctx.written[`${id}.typing`] === name && name.startsWith(now);
  guardHuman(ctx, id, 'name', now, half || defaults.test(now), `「${now}」这个名字`);
  await select(ctx, id);
  const title = await waitFor(ctx, () => find(mark('approval.panel-title')), '节点名称');
  if (!title.querySelector('input')) {
    await tap(ctx, title.querySelector<HTMLElement>(mark('approval.rename')) ?? title, '改名');
  }
  remember(ctx, id, 'typing', name);
  await fill(ctx, await waitFor(ctx, () => title.querySelector<HTMLInputElement>('input'), '名称输入框'), name, '名称输入框');
  await waitFor(ctx, () => lookup(id)?.name === name, '新名称');
  remember(ctx, id, 'name', name);
}

function isBlankNode(n: FlowNode | undefined): n is ApprovalNode {
  return (
    n?.type === 'approval' &&
    n.name === '审核节点' &&
    n.approver.mode === 'member' &&
    !n.approver.members.length &&
    n.cc.mode === 'member' &&
    !n.cc.members.length &&
    !n.fields.length
  );
}

/** 空白流程打开时设计器自己放的那个审核节点：没存过、没改过、也不是 AI 建的 */
function seedNode(ctx: ApprovalContext): ApprovalNode | null {
  const s = need();
  const [first] = s.flow.nodes;
  if (s.flow.nodes.length !== 1 || s.saved.nodes.length || !isBlankNode(first)) return null;
  return Object.values(ctx.refs).includes(first.id) ? null : first;
}

async function insert(
  ctx: ApprovalContext,
  key: string,
  chain: string,
  after: string | undefined,
  kind: 'approval' | 'condition',
): Promise<void> {
  const before = new Set(chainOf(chain).map((n) => n.id));
  const at = after ? chainOf(chain).findIndex((n) => n.id === after) + 1 : 0;
  if (after && at === 0) throw new ApprovalActionError('ref_missing', '要接在后面的那个节点不在这条线上');
  const root = find(attr('chain', chain));
  const plus = root?.querySelector<HTMLElement>(
    `:scope > ${attr('add', at)} button, :scope > .flow-chain__seg > ${attr('add', at)} button`,
  );
  if (!plus) throw new ApprovalActionError('target_missing', '画布上没找到加号', true);
  const item = () => find(mark(`approval.pick.${kind}`));
  // 上一次点开的气泡可能还在收起，等它收完，免得点到旧的
  await waitFor(ctx, () => !item(), '上一个菜单收起');
  await tap(ctx, plus, '加号');
  const option = await waitFor(ctx, item, '添加菜单');
  const register = () => {
    const added = chainOf(chain).find((n) => !before.has(n.id));
    if (added) ctx.refs[key] = added.id;
    return added;
  };
  try {
    await tap(ctx, option, kind === 'approval' ? '「审核节点」' : '「条件分支」');
  } finally {
    // 点下去的同时被人打断，节点也已经加上了：先记下来，接着做时才不会再加一个
    register();
  }
  await waitFor(ctx, register, '新节点');
}

async function addNode(ctx: ApprovalContext, p: AddNodeParams): Promise<void> {
  const chain = p.in ? byKey(ctx, p.in).id : 'main';
  if (ctx.refs[p.key] === undefined) {
    const seed = chain === 'main' && !p.after ? seedNode(ctx) : null;
    if (seed) {
      ctx.refs[p.key] = seed.id;
      await select(ctx, seed.id);
    } else {
      const after = p.after ? byKey(ctx, p.after).id : undefined;
      await insert(ctx, p.key, chain, after, 'approval');
    }
  }
  await rename(ctx, byKey(ctx, p.key).id, p.name, /^审核节点$/);
}

// ---------- 审批人 ----------

const approverText = (n: ApprovalNode): string => {
  const a = n.approver;
  return JSON.stringify([
    a.mode,
    a.mode === 'member' ? a.members.map((m) => m.iam_user_id ?? m.id).sort() : '',
    a.mode === 'memberField' ? a.memberFieldId : '',
    a.mode === 'deptLeader' ? a.deptLeaderLevel : '',
  ]);
};

function wantedApprover(p: SetApproverParams): string {
  return JSON.stringify([
    p.source,
    p.source === 'member' ? (p.members ?? []).map((m) => m.id).sort() : '',
    p.source === 'memberField' ? p.field_id : '',
    p.source === 'deptLeader' ? (p.level ?? 1) : '',
  ]);
}

/** 只可能有一个人时界面不显示多人策略，也就不用设 */
function strategyMatters(n: ApprovalNode): boolean {
  const a = n.approver;
  if (a.mode === 'initiator') return false;
  if (a.mode === 'member') return a.members.length >= 2;
  return a.mode === 'memberField' ? a.memberFieldMulti : true;
}

/** 选人弹窗是 AI 给哪个节点打开的。被打断后接着做时，自己开的就接着用，人开的不碰 */
let pickerFor = '';

async function pickMembers(ctx: ApprovalContext, node: string, members: { id: number; name: string }[]): Promise<void> {
  const chosen = () => (lookup(node) as ApprovalNode).approver.members.map((m) => Number(m.iam_user_id ?? m.id));
  const wanted = members.map((m) => m.id);
  if (pickerFor !== node || !topmost(mark('member-picker'))) {
    await tap(ctx, await waitFor(ctx, () => find(mark('approval.members')), '「添加/修改成员」'), '「添加/修改成员」');
    pickerFor = node;
  }
  const dialog = await waitFor(ctx, () => topmost(mark('member-picker')), '选人弹窗');
  const card = (id: number) => find(attr('member', id), dialog);
  const ticked = () =>
    Array.from(dialog.querySelectorAll<HTMLElement>('[data-ai-picked]')).map((e) => Number(e.dataset.aiPicked));
  for (const id of chosen().filter((x) => !wanted.includes(x))) {
    const row = dialog.querySelector<HTMLElement>(`${attr('picked', id)} button`);
    if (row) await tap(ctx, row, '移除成员');
  }
  for (const m of members) {
    if (!ticked().includes(m.id)) {
      const search = dialog.querySelector<HTMLInputElement>(`input${mark('member-picker.search')}`);
      if (!card(m.id) || (search && search.value)) await fill(ctx, search, m.name, '成员搜索框');
      const el = await waitFor(ctx, () => card(m.id), `成员「${m.name}」`, 8000).catch((e) => {
        if (!(e instanceof ApprovalActionError)) throw e;
        throw new ApprovalActionError('member_not_found', `没找到成员「${m.name}」，可能已离职或改了名字`);
      });
      if (el.classList.contains('is-frozen-locked')) {
        throw new ApprovalActionError('member_frozen', `「${m.name}」的账号已冻结，不能当审批人`);
      }
      await tap(ctx, el, `「${m.name}」`);
      await waitFor(ctx, () => ticked().includes(m.id), `选中「${m.name}」`);
    }
  }
  await tap(ctx, await waitFor(ctx, () => find(mark('member-picker.ok'), dialog), '「确定」'), '「确定」');
  await waitFor(ctx, () => !visible(dialog), '选人弹窗关闭');
  pickerFor = '';
  const missing = members.filter((m) => !chosen().includes(m.id));
  if (missing.length) {
    throw new ApprovalActionError('member_unusable', `「${missing[0].name}」还没有平台账号，不能当审批人`);
  }
}

async function setApprover(ctx: ApprovalContext, p: SetApproverParams): Promise<void> {
  const node = byKey(ctx, p.node) as ApprovalNode;
  if (node.type !== 'approval' || !SOURCES.includes(p.source)) {
    throw new ApprovalActionError('bad_params', '这一步的内容不对，没有执行');
  }
  if ((p.source === 'member' && !p.members?.length) || (p.source === 'memberField' && !p.field_id)) {
    throw new ApprovalActionError('bad_params', '没有说明由谁来审批');
  }
  const now = () => lookup(node.id) as ApprovalNode;
  const wanted = wantedApprover(p);
  const strategyOk = () => !p.strategy || !strategyMatters(now()) || now().approver.strategy === p.strategy;
  if (approverText(now()) === wanted && strategyOk()) {
    await pauseWhenEmpty(ctx, node.id);
    return;
  }

  const blank = now().approver.mode === 'member' && !now().approver.members.length;
  // 做了一半被打断：来源已经切过去，但字段、人还没选
  const half = now().approver.mode === p.source && !now().approver.members.length && !now().approver.memberFieldId;
  if (approverText(now()) !== wanted) {
    guardHuman(ctx, node.id, 'approver', approverText(now()), blank || half, `「${now().name}」的审批人`);
  }

  if (pickerFor !== node.id || !topmost(mark('member-picker'))) await select(ctx, node.id);
  // 选人弹窗开着时就在「审批人」这一页，也点不到页签
  if (!topmost(mark('member-picker'))) await tabTo(ctx, 'approver', '审批人');

  if (now().approver.mode !== p.source) {
    const radio = await waitFor(ctx, () => find(mark(`approval.source.审批人.${p.source}`)), '审批人来源');
    await tap(ctx, radio, '审批人来源');
    await waitFor(ctx, () => now().approver.mode === p.source, '切换审批人来源');
  }
  if (p.source === 'member' && approverText(now()) !== wanted) {
    await pickMembers(ctx, node.id, p.members!);
  }
  if (p.source === 'memberField' && now().approver.memberFieldId !== p.field_id) {
    const box = await waitFor(ctx, () => find(mark('approval.member-field')), '「成员字段」');
    await choose(ctx, box, (o) => o.dataset.aiOption === p.field_id, '「成员字段」');
  }
  if (p.source === 'deptLeader' && now().approver.deptLeaderLevel !== (p.level ?? 1)) {
    const box = await waitFor(ctx, () => find(mark('approval.dept-level')), '「部门层级」');
    await choose(ctx, box, (o) => o.dataset.aiOption === String(p.level), '「部门层级」');
  }
  await waitFor(ctx, () => approverText(now()) === wanted, '审批人生效');
  remember(ctx, node.id, 'approver', wanted);

  if (!strategyOk()) {
    const s = now().approver.strategy;
    guardHuman(ctx, node.id, 'strategy', s, s === 'all', `「${now().name}」的多人审批方式`);
    const box = await waitFor(ctx, () => find(mark('approval.strategy')), '「多人审批策略」');
    await choose(ctx, box, (o) => o.textContent?.trim() === STRATEGY_LABEL[p.strategy!], '「多人审批策略」');
    await waitFor(ctx, strategyOk, '多人审批策略生效');
    remember(ctx, node.id, 'strategy', p.strategy!);
  }
  await pauseWhenEmpty(ctx, node.id);
}

/** 切到右侧的某个页签 */
async function tabTo(ctx: ApprovalContext, name: string, label: string): Promise<void> {
  const tab = await waitFor(ctx, () => find(`#tab-${name}`), `「${label}」页签`);
  if (tab.getAttribute('aria-selected') !== 'true') await tap(ctx, tab, `「${label}」页签`);
}

/**
 * 找不到审批人时怎么办：设计器给新节点写的是「自动跳过」，等于没人审就过了。
 * AI 搭的一律改成「流程暂停」；之后人改成别的就随他。发起人本人不会为空，不用设。
 */
const emptyOk = (ctx: ApprovalContext, n: ApprovalNode): boolean =>
  n.approver.mode === 'initiator' || n.advanced?.emptyPolicy !== 'skip' || ctx.written[`${n.id}.empty`] !== undefined;

async function pauseWhenEmpty(ctx: ApprovalContext, node: string): Promise<void> {
  const now = () => lookup(node) as ApprovalNode;
  if (emptyOk(ctx, now())) return;
  await select(ctx, node);
  await tabTo(ctx, 'advanced', '高级设置');
  const radio = await waitFor(ctx, () => find(mark('approval.empty.pause')), '「流程暂停」');
  await tap(ctx, radio, '「流程暂停」');
  await waitFor(ctx, () => now().advanced.emptyPolicy === 'pause', '「审批人为空时」生效');
  remember(ctx, node, 'empty', 'pause');
}

// ---------- 字段权限 ----------

const accessOf = (n: ApprovalNode, id: string) => normalizeFieldVisibility(n.fields.find((f) => f.fieldId === id)?.visibility);

async function setFields(ctx: ApprovalContext, p: SetFieldsParams): Promise<void> {
  const node = byKey(ctx, p.node) as ApprovalNode;
  const bad = node.type !== 'approval' || !p.fields?.length || p.fields.some((f) => !f.field_id || !['editable', 'readonly', 'hidden'].includes(f.access));
  if (bad) throw new ApprovalActionError('bad_params', '没有说明哪些字段能看、能改');
  const now = () => lookup(node.id) as ApprovalNode;
  await select(ctx, node.id);
  await tabTo(ctx, 'field', '字段属性');
  const row = (id: string) => find(attr('field', id));
  await waitFor(ctx, () => find('[data-ai-field]'), '字段列表', 8000);
  const lost = p.fields.find((f) => !row(f.field_id));
  if (lost) throw new ApprovalActionError('field_missing', '要设权限的字段在这张表单里找不到，可能还没保存或已删除');
  // 明细表整张一设，里面的列会跟着变，所以先设整张
  const whole = (id: string) => (row(id)?.dataset.aiWhole ? 0 : 1);
  const kept: string[] = [];
  for (const f of [...p.fields].sort((a, b) => whole(a.field_id) - whole(b.field_id))) {
    const was = accessOf(now(), f.field_id);
    const mine = ctx.written[`${node.id}.field.${f.field_id}`];
    const label = row(f.field_id)?.querySelector('.field-table__name')?.textContent?.trim() ?? '';
    if (was !== f.access && (mine === undefined ? was !== 'readonly' : mine !== was)) {
      kept.push(label);
    } else if (was !== f.access) {
      const before = now().fields.map((x) => ({ ...x }));
      const radio = await waitFor(ctx, () => row(f.field_id)?.querySelector<HTMLElement>(mark(`approval.field.${f.access}`)), '字段权限');
      if (radio.classList.contains('is-disabled')) {
        throw new ApprovalActionError('option_disabled', `「${label}」跟着整张明细表走，不能比整张表更宽`);
      }
      await tap(ctx, radio, `「${label}」的权限`);
      await waitFor(ctx, () => accessOf(now(), f.field_id) === f.access, '字段权限生效');
      now().fields.forEach((x) => {
        if (before.find((y) => y.fieldId === x.fieldId)?.visibility !== x.visibility) {
          remember(ctx, node.id, `field.${x.fieldId}`, x.visibility);
        }
      });
    }
  }
  if (kept.length) throw new TakenOver(`「${kept.join('」「')}」的权限你改过，按你的来`);
}

// ---------- 条件 ----------

async function addCondition(ctx: ApprovalContext, p: AddConditionParams): Promise<void> {
  const fallbacks = p.branches.filter((b) => b.fallback);
  if (p.branches.length < 2 || fallbacks.length !== 1 || !p.branches.at(-1)?.fallback) {
    throw new ApprovalActionError('coverage', '条件没有照顾到所有情况，最后要有一条「其他情况」');
  }
  if (ctx.refs[p.key] === undefined) {
    if (!p.after) {
      const seed = seedNode(ctx);
      if (seed) {
        const del = find(`${attr('node', seed.id)} ${mark('approval.node-del')}`);
        if (del) await tap(ctx, del, '空白节点的删除');
        await waitFor(ctx, () => !lookup(seed.id), '空白节点移除');
      }
    }
    await insert(ctx, p.key, 'main', p.after ? byKey(ctx, p.after).id : undefined, 'condition');
  }
  const id = byKey(ctx, p.key).id;
  const branches = () => (lookup(id) as ConditionNode).branches;
  const known = new Set(p.branches.map((b) => ctx.refs[b.key]).filter(Boolean));
  for (const spec of p.branches) {
    if (ctx.refs[spec.key] === undefined) {
      // 设计器自带「其他情况」（isDefault）时兜底直接用它；没有就拿最后一条普通分支来写成兜底
      const hasDefault = branches().some((b) => b.isDefault);
      const fits = (b: ConditionBranch) => !known.has(b.id) && (!hasDefault || b.isDefault === Boolean(spec.fallback));
      let free = branches().find(fits);
      if (!free) {
        const add = find(`${attr('condition', id)} ${mark('approval.branch-add')}`);
        if (!add) throw new ApprovalActionError('target_missing', '画布上没找到「添加条件」', true);
        await tap(ctx, add, '「添加条件」');
        free = await waitFor(ctx, () => branches().find(fits), '新分支');
      }
      ctx.refs[spec.key] = free.id;
      known.add(free.id);
    }
    await rename(ctx, byKey(ctx, spec.key).id, spec.fallback ? spec.name || FALLBACK_NAME : spec.name, /^(条件\d+|其[他它]情况)$/);
  }
}

const ruleText = (b: ConditionBranch): string =>
  JSON.stringify([
    b.condition.rules.length > 1 ? b.condition.logic : 'all',
    b.condition.rules.map((r) => [
      r.fieldId,
      r.operator,
      operatorNeedsValue(r.operator) ? r.value : '',
      operatorNeedsRange(r.operator) ? r.value2 : '',
    ]),
  ]);

function wantedRules(rules: RuleSpec[], logic: 'all' | 'any'): string {
  return JSON.stringify([
    rules.length > 1 ? logic : 'all',
    rules.map((r) => [r.field_id, r.op, r.value ?? '', r.value2 ?? '']),
  ]);
}

/** 兜底分支用哪个字段都一样成立；优先用兄弟分支里已经出现的，读起来顺 */
async function fallbackField(branchId: string): Promise<string> {
  let sibling = '';
  walk(need().flow.nodes, (n) => {
    if ('type' in n && n.type === 'condition' && n.branches.some((b) => b.id === branchId)) {
      const rule = n.branches.flatMap((b) => b.condition.rules).find((r) => r.fieldId && !r.isSubfield);
      sibling = rule?.fieldId ?? '';
    }
  });
  if (!sibling) throw new ApprovalActionError('coverage', '先把前面的条件设好，再设「其他情况」');
  return sibling;
}

async function applyRule(ctx: ApprovalContext, branchId: string, index: number, spec: RuleSpec): Promise<void> {
  const rule = () => (lookup(branchId) as ConditionBranch).condition.rules[index];
  if (!rule()) {
    await tap(ctx, await waitFor(ctx, () => find(mark('approval.rule-add')), '「添加条件」'), '「添加条件」');
    await waitFor(ctx, rule, '新的一条条件');
  }
  const row = await waitFor(ctx, () => find(attr('rule', rule().id)), '这条条件');
  const part = (name: string) => row.querySelector<HTMLElement>(mark(name));
  if (rule().fieldId !== spec.field_id) {
    await choose(ctx, part('approval.rule.field'), (o) => o.dataset.aiOption === spec.field_id, '条件字段').catch((e) => {
      if (!(e instanceof ApprovalActionError) || e.reason !== 'target_missing') throw e;
      throw new ApprovalActionError('field_missing', '条件要用的字段在这张表单里找不到，可能还没保存或已删除');
    });
    await waitFor(ctx, () => rule().fieldId === spec.field_id, '条件字段生效');
  }
  const type = rule().fieldType;
  if (operatorNeedsValue(spec.op as any) && (isMemberFieldType(type) || isDepartmentFieldType(type))) {
    throw new ApprovalActionError('unsupported', `按「${rule().fieldLabel}」选人或选部门分条件，需要你来设`);
  }
  if (rule().operator !== spec.op) {
    const label = CONDITION_OP_LABEL[spec.op as keyof typeof CONDITION_OP_LABEL];
    await choose(ctx, part('approval.rule.op'), (o) => o.textContent?.trim() === label, '比较方式');
    await waitFor(ctx, () => rule().operator === spec.op, '比较方式生效');
  }
  if (!operatorNeedsValue(rule().operator)) return;
  if (operatorNeedsRange(rule().operator) && isDateFieldType(type)) {
    throw new ApprovalActionError('unsupported', '按日期范围分条件，需要你来设');
  }
  if (rule().value !== (spec.value ?? '')) {
    // 日期控件不把标记带到页面上，从这一行里找不属于下拉的那个输入框
    const date = () => Array.from(row.querySelectorAll<HTMLElement>(`${mark('approval.rule.line')} input`)).find((i) => !i.closest('.el-select'));
    const box = part('approval.rule.value') ?? part('approval.rule.value1') ?? date() ?? null;
    await fill(ctx, box, spec.value ?? '', '条件的值');
    await waitFor(ctx, () => rule().value === spec.value, '条件的值生效');
  }
  if (operatorNeedsRange(rule().operator) && rule().value2 !== (spec.value2 ?? '')) {
    await fill(ctx, part('approval.rule.value2'), spec.value2 ?? '', '条件的最大值');
    await waitFor(ctx, () => rule().value2 === spec.value2, '条件的最大值生效');
  }
}

async function setBranch(ctx: ApprovalContext, p: SetBranchParams): Promise<void> {
  const id = byKey(ctx, p.branch).id;
  const now = () => lookup(id) as ConditionBranch;
  if (p.fallback && isFallback(now())) return;
  const rules = p.fallback ? fallbackRules(await fallbackField(id)) : (p.rules ?? []);
  const logic = p.fallback ? 'any' : (p.logic ?? 'all');
  if (!rules.length || rules.some((r) => !r.field_id || !(r.op in CONDITION_OP_LABEL))) {
    throw new ApprovalActionError('bad_params', '这条分支没有写清楚条件');
  }
  if (rules.some((r) => operatorNeedsValue(r.op as any) && !r.value)) {
    throw new ApprovalActionError('bad_params', '条件里少了要比较的值');
  }
  const wanted = wantedRules(rules, logic);
  if (ruleText(now()) === wanted) return;
  // 已有的条件和目标开头对得上（字段一样、值是打了一半的），是 AI 没做完；否则就是人设的
  const firstOps = ['eq', 'contains', 'containsAny'];
  const half = now().condition.rules.every((r, i) => {
    const t = rules[i];
    if (!r.fieldId) return true;
    return (
      r.fieldId === t?.field_id &&
      (r.operator === t.op || firstOps.includes(r.operator)) &&
      (t.value ?? '').startsWith(r.value) &&
      (t.value2 ?? '').startsWith(r.value2)
    );
  });
  guardHuman(ctx, id, 'rules', ruleText(now()), half, `「${now().name}」的条件`);

  await select(ctx, id);
  if (rules.length > 1 && now().condition.logic !== logic) {
    const label = logic === 'any' ? '任一' : '所有';
    const box = await waitFor(ctx, () => find(mark('approval.logic')), '「所有 / 任一」');
    await choose(ctx, box, (o) => o.textContent?.trim() === label, '「所有 / 任一」');
  }
  for (let i = 0; i < rules.length; i += 1) await applyRule(ctx, id, i, rules[i]);
  while (now().condition.rules.length > rules.length) {
    const extra = now().condition.rules.at(-1)!;
    const del = find(`${attr('rule', extra.id)} ${mark('approval.rule.del')}`);
    if (!del) throw new ApprovalActionError('target_missing', '没找到多余条件的删除按钮', true);
    await tap(ctx, del, '多余的条件');
    await waitFor(ctx, () => !now().condition.rules.some((r) => r.id === extra.id), '多余的条件移除');
  }
  await waitFor(ctx, () => ruleText(now()) === wanted, '条件生效');
  remember(ctx, id, 'rules', wanted);
}

// ---------- 打开、保存 ----------

/**
 * 刚打开的画布是上次存下的样子。没存过就刷新的话，之前登记的节点已经不在了——
 * 那是丢了，不是人删的，要忘掉重搭，不能当成「你删掉了」。
 */
function forgetLost(ctx: ApprovalContext): void {
  const alive = new Set<string>();
  walk(need(false).flow.nodes, (n) => alive.add(n.id));
  const lost = (id: string | null) => id !== null && /^(appr|cond|branch)_/.test(id) && !alive.has(id);
  Object.keys(ctx.refs).forEach((k) => lost(ctx.refs[k]) && delete ctx.refs[k]);
  Object.keys(ctx.written).forEach((k) => lost(k.slice(0, k.lastIndexOf('.'))) && delete ctx.written[k]);
}

async function open(ctx: ApprovalContext, p: OpenParams): Promise<void> {
  const here = () => {
    const s = readApprovalState();
    return s && s.systemAppId === p.system_app_id && s.columnId === p.column_id && !s.loading ? s : null;
  };
  if (!here()) {
    const other = readApprovalState();
    // 只有设计器自己放的空白节点，不算没保存的修改
    const onlySeed = other && !other.saved.nodes.length && other.flow.nodes.length === 1 && isBlankNode(other.flow.nodes[0]);
    if (other?.dirty && !onlySeed) {
      throw new ApprovalActionError('unsaved', '另一条流转还有没保存的修改，先保存或放弃它');
    }
    if (location.pathname.replace(/\/$/, '') !== LIST_PATH) {
      const menu = Array.from(document.querySelectorAll<HTMLElement>('.el-menu-item')).find(
        (m) => visible(m) && ['流转设置', '审批流设置'].includes(m.textContent?.trim() || ''), // jdy2-r4: menu renamed
      );
      if (menu) await tap(ctx, menu, '菜单「流转设置」');
      else await ctx.push(LIST_PATH);
    }
    await waitFor(ctx, () => find(mark('approval.tree')), '流转设置页', 15000);
    const column = () => find(attr('tree', `col-${p.system_app_id}-${p.column_id}`));
    const closed = () =>
      Array.from(document.querySelectorAll<HTMLElement>(`${mark('approval.tree')} .el-tree-node:not(.is-expanded)`)).find((n) => {
        const own = n.querySelector<HTMLElement>(':scope > .el-tree-node__content');
        const label = own?.querySelector<HTMLElement>('[data-ai-tree]');
        const mine = label?.dataset.aiTree === `sys-${p.system_app_id}` || n.parentElement?.closest(`.el-tree-node[data-key="sys-${p.system_app_id}"]`);
        return visible(own) && mine && !label?.dataset.aiLeaf;
      });
    while (!column()) {
      const next = closed();
      if (!next) {
        throw new ApprovalActionError('column_missing', `没找到流程表单「${p.column_name ?? ''}」，它可能被删掉了，或建成了普通表单`);
      }
      const content = next.querySelector<HTMLElement>(':scope > .el-tree-node__content [data-ai-tree]')!;
      await tap(ctx, content, `「${content.textContent?.trim()}」`);
      await waitFor(ctx, () => next.classList.contains('is-expanded'), '展开');
      await ctx.hand.sleep(320);
    }
    await tap(ctx, column()!, `「${p.column_name ?? '流程表单'}」`);
    await tap(ctx, await waitFor(ctx, () => find(`${mark('approval.configure')}${attr('column', p.column_id)}`), '「配置流程」'), '「配置流程」');
    await waitFor(ctx, here, '流转设计器', 15000);
    forgetLost(ctx);
  }
  const { nodes } = need().flow;
  // 已经有人搭好的内容：不往上面加，也不替他删
  const mine = new Set(Object.values(ctx.refs));
  let own = !nodes.length || (nodes.length === 1 && isBlankNode(nodes[0]));
  walk(nodes, (n) => {
    own ||= mine.has(n.id);
  });
  if (!own) {
    throw new ApprovalActionError('occupied', '这条流转里已经有内容了，我不往上面加。你可以接着自己改；要我来搭，请先把原来的节点删掉', true);
  }
}

export function draftProblems(flow: FlowContent): string[] {
  if (!flow.nodes.length) return ['流程里还没有审核节点'];
  return [...approverProblems(flow.nodes), ...flowCoverageProblems(flow.nodes)];
}

/** 保存时字段权限只存非默认项，空数组和没有这一项是一回事；后台还会把空文字存成 null。比对前先抹平 */
function comparable(nodes: unknown): string {
  return JSON.stringify(nodes, (key, value) => {
    if (key === 'fields' && Array.isArray(value)) return value.filter((f) => f?.visibility !== 'readonly');
    if (value && typeof value === 'object' && !Array.isArray(value)) {
      return Object.fromEntries(
        Object.entries(value)
          .filter(([, v]) => v !== null && v !== '' && v !== undefined)
          .sort(([a], [b]) => (a < b ? -1 : 1)),
      );
    }
    return value;
  });
}

async function saveDraft(ctx: ApprovalContext): Promise<Record<string, unknown>> {
  const problems = draftProblems(need().flow);
  if (problems.length) throw new ApprovalActionError('incomplete', `还不能保存：${problems.join('；')}`);
  if (need().dirty || !need().flowId) {
    const { seq } = lastSave();
    const button = await waitFor(ctx, () => find(mark('approval.save')), '「保存」');
    await ctx.withTicket(need().flowId, async () => {
      const sent = () => need(false).saving || lastSave().seq !== seq;
      try {
        await tap(ctx, button, '「保存」');
      } catch (e) {
        if (!sent()) throw e;
      }
      // 已经点下去了：这时人插手也要等到结果，否则不知道存没存上。所以这里不看有没有人插手
      const end = performance.now() + 30000;
      while (lastSave().seq === seq) {
        if (performance.now() > end || !readApprovalState()) {
          throw new ApprovalActionError('save_unknown', '保存没有回应，先看看网络', true);
        }
        await new Promise((r) => {
          setTimeout(r, 50);
        });
      }
    });
    const res = lastSave();
    if (!res.ok) {
      if (res.status === 409) {
        throw new ApprovalActionError('conflict', res.message || '这条流转刚被别人改过，要先看看最新的', false, res.code);
      }
      if (res.status === 403 || res.status === 423) {
        throw new ApprovalActionError('denied', res.message || '你没有修改这条流转的权限', false, res.code);
      }
      if (res.status === 0 || res.status >= 500) {
        throw new ApprovalActionError('save_network', '保存没有送到，检查网络后再试', true, res.code);
      }
      throw new ApprovalActionError('save_failed', res.message || '保存没有通过检查', false, res.code);
    }
  }
  const s = need(false);
  const server = await designerPort()!.fetchSaved();
  if (server.status !== 'draft' || comparable(server.flow?.nodes) !== comparable(s.flow.nodes)) {
    throw new ApprovalActionError('save_mismatch', '保存后的内容和画布不一致，先停下来看看');
  }
  return {
    flow_id: server.id,
    version: s.version,
    status: server.status,
    updated_at: server.updated_at ?? null,
    /** 有一条路从头到尾没人审批：交给界面提醒人 */
    unattended_path: hasUnattendedPath(s.flow.nodes),
  };
}

// ---------- 核对 ----------

/** 只看现状，不动鼠标。null = 已经做到了 */
export function checkStep(ctx: ApprovalContext, step: ApprovalStep): string | null {
  const s = readApprovalState();
  if (!s) return '流转设计器没有打开';
  const get = (key: string) => (ctx.refs[key] ? lookup(ctx.refs[key]!) : null);
  const p = step.params;
  switch (step.action) {
    case 'approval.open':
      return s.systemAppId === p.system_app_id && s.columnId === p.column_id && !s.loading ? null : '打开的不是这张表单的流转';
    case 'approval.add_node': {
      const id = ctx.refs[p.key];
      const chain = p.in ? ctx.refs[p.in] : 'main';
      if (!id || !chain || !get(p.key)) return `没有节点「${p.name}」`;
      if (!chainOf(chain).some((n) => n.id === id)) return `「${p.name}」不在该在的位置`;
      return get(p.key)!.name === p.name ? null : `节点名称不是「${p.name}」`;
    }
    case 'approval.set_approver': {
      const n = get(p.node) as ApprovalNode | null;
      if (!n) return '没有这个节点';
      const ok = approverText(n) === wantedApprover(p) && (!p.strategy || !strategyMatters(n) || n.approver.strategy === p.strategy);
      if (!ok) return `「${n.name}」的审批人和计划不一样`;
      return emptyOk(ctx, n) ? null : `「${n.name}」找不到审批人时会自动通过`;
    }
    case 'approval.set_fields': {
      const n = get(p.node) as ApprovalNode | null;
      if (!n) return '没有这个节点';
      const ok = (p as SetFieldsParams).fields?.every((f) => accessOf(n, f.field_id) === f.access);
      return ok ? null : `「${n.name}」的字段权限和计划不一样`;
    }
    case 'approval.add_condition': {
      const n = get(p.key) as ConditionNode | null;
      if (!n) return '没有条件分支';
      const miss = (p as AddConditionParams).branches.find((b) => !n.branches.some((x) => x.id === ctx.refs[b.key] && x.name === b.name));
      return miss ? `没有分支「${miss.name}」` : null;
    }
    case 'approval.set_branch': {
      const b = get(p.branch) as ConditionBranch | null;
      if (!b) return '没有这条分支';
      if (p.fallback) return isFallback(b) ? null : `「${b.name}」接不住其他情况`;
      return ruleText(b) === wantedRules(p.rules ?? [], p.logic ?? 'all') ? null : `「${b.name}」的条件和计划不一样`;
    }
    case 'approval.save_draft':
      if (s.status !== 'draft') return '这条流转已经不是草稿';
      return s.flowId && !s.dirty ? null : '还没有保存';
    default:
      return null;
  }
}

// ---------- 入口 ----------

/** 白名单之外的键一律不认，不猜 */
const PARAM_KEYS: Record<ApprovalActionName, string[]> = {
  'approval.open': ['system_app_id', 'column_id', 'column_name'],
  'approval.add_node': ['key', 'name', 'in', 'after'],
  'approval.set_approver': ['node', 'source', 'members', 'field_id', 'level', 'strategy'],
  'approval.set_fields': ['node', 'fields'],
  'approval.add_condition': ['key', 'after', 'branches'],
  'approval.set_branch': ['branch', 'fallback', 'logic', 'rules'],
  'approval.save_draft': [],
  'approval.verify': [],
};

function added(now: Record<string, string | null>, old: Record<string, string | null>): Record<string, string> {
  return Object.fromEntries(Object.entries(now).filter(([k, v]) => v !== null && old[k] !== v)) as Record<string, string>;
}

/** refs / written 由引擎持有，只能原地改 */
function reset<T>(target: Record<string, T>, next: Record<string, T>): void {
  Object.keys(target).forEach((k) => delete target[k]);
  Object.assign(target, next);
}

/**
 * 执行一步。batch 是本批全部步骤，只有 approval.verify 用（按它逐条核对）。
 * 做不成抛 ApprovalActionError；人插手时 hand 抛什么就原样往外抛，之后原样再调一次就能接着做。
 * 抛错时 ctx.refs / ctx.written 里可能已经有新东西，引擎要把 ctx 一直留着用。
 */
export async function runApprovalStep(
  ctx: ApprovalContext,
  step: ApprovalStep,
  batch: ApprovalStep[] = [],
): Promise<ApprovalReceipt> {
  const allowed = PARAM_KEYS[step.action];
  if (!allowed || Object.keys(step.params ?? {}).some((k) => !allowed.includes(k))) {
    throw new ApprovalActionError('unsupported', '不认识的动作，没有执行');
  }
  const before = readApprovalState();
  const prior = { refs: { ...ctx.refs }, written: { ...ctx.written } };
  const receipt = (status: ApprovalReceipt['status'], note = '', data?: Record<string, unknown>): ApprovalReceipt => {
    const after = readApprovalState();
    return {
      status,
      note,
      refs: added(ctx.refs, prior.refs),
      written: added(ctx.written, prior.written),
      before: before ? fingerprint(before.flow) : '',
      after: after ? fingerprint(after.flow) : '',
      prior,
      data,
    };
  };
  if (!['approval.open', 'approval.save_draft', 'approval.verify'].includes(step.action) && checkStep(ctx, step) === null) {
    need();
    return receipt('skipped');
  }
  try {
    let data: Record<string, unknown> | undefined;
    switch (step.action) {
      case 'approval.open':
        {
          const here = checkStep(ctx, step) === null;
          await open(ctx, step.params);
          // 打开前后的画布不是同一张，不提供撤销
          return { ...receipt(here ? 'skipped' : 'done'), before: '', after: '' };
        }
      case 'approval.add_node':
        await addNode(ctx, step.params);
        break;
      case 'approval.set_approver':
        await setApprover(ctx, step.params);
        break;
      case 'approval.set_fields':
        await setFields(ctx, step.params);
        break;
      case 'approval.add_condition':
        await addCondition(ctx, step.params);
        break;
      case 'approval.set_branch':
        await setBranch(ctx, step.params);
        break;
      case 'approval.save_draft':
        // 没有新改动就不重复存，也不领凭证
        {
          const clean = need().flowId !== null && !need().dirty;
          data = await saveDraft(ctx);
          if (clean) return receipt('skipped', '', data);
        }
        break;
      case 'approval.verify': {
        const s = need(false);
        const differences = batch.map((x) => ({ step: x.id, problem: checkStep(ctx, x) })).filter((x) => x.problem);
        data = { differences, problems: draftProblems(s.flow), unattended_path: hasUnattendedPath(s.flow.nodes), status: s.status };
        return receipt('done', '', data);
      }
      default:
        throw new ApprovalActionError('unsupported', '不认识的动作，没有执行');
    }
    const problem = checkStep(ctx, step);
    if (problem) throw new ApprovalActionError('not_applied', problem, true);
    return receipt('done', '', data);
  } catch (e) {
    if (e instanceof TakenOver) return receipt('taken_over', e.message);
    throw e;
  }
}

/**
 * 撤销一步。撤回整条时传 { ...最早一步的回执, after: 最后一步的 after }。
 * 只在画布还停在 AI 做完那一刻时才撤，人动过就不撤，免得把人的改动一起冲掉。
 * 只改画布，不碰已经存下的草稿；存过以后撤销，要再存一次才算数。
 */
export function undoApproval(
  ctx: ApprovalContext,
  receipt: Pick<ApprovalReceipt, 'before' | 'after' | 'prior'>,
): { ok: boolean; reason: string } {
  const s = readApprovalState();
  if (!s || !receipt.before) return { ok: false, reason: '这一步不能撤销' };
  if (s.status !== 'draft') return { ok: false, reason: '这条流转已经不是草稿' };
  if (fingerprint(s.flow) !== receipt.after) return { ok: false, reason: '你后来又改过，直接撤销会丢掉你的改动' };
  designerPort()!.restore(JSON.parse(receipt.before));
  reset(ctx.refs, receipt.prior.refs);
  reset(ctx.written, receipt.prior.written);
  return { ok: true, reason: '' };
}
