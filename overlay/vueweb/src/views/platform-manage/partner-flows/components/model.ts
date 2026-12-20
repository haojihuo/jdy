import type { Component, InjectionKey, Ref } from 'vue';
import {
  Bell,
  CircleCheck,
  CircleClose,
  Coin,
  DocumentChecked,
  EditPen,
  Finished,
  Guide,
  Money,
  Operation,
  Reading,
  Share,
  Stamp,
  Timer,
  Upload,
  VideoPlay,
} from '@element-plus/icons-vue';
import { fieldsFromServer, fieldsToServer } from '@/service/api/partner-flow';

/**
 * 伙伴流程画布的模型与前端校验（P2 §3）。
 *
 * 图存成 {nodes:[{id,type,name,position,config}], edges:[{id,source,target,port}]}，PUT 给 B 包的草稿接口（表单字段经 graphToServer 转成引擎 FormSchema 格式）；
 * 编译（ancestors、compiled_json）在后端做。前端校验只是「边画边提示」，发布以服务端 validate 为准（V1~V13）。
 */

type NodeType = Api.PartnerFlow.NodeType;
type GraphNode = Api.PartnerFlow.GraphNode;
type Graph = Api.PartnerFlow.Graph;

export interface NodeMeta {
  label: string;
  actor: Api.PartnerFlow.Actor;
  group: string;
  icon: Component;
  hint: string;
  /** 预留：画布可见、置灰不可拖（P2 §3.3 末尾） */
  reserved?: boolean;
  /** 只能有一个 / 不能删 */
  single?: boolean;
}

export const NODE_META: Record<NodeType, NodeMeta> = {
  start: { label: '开始', actor: 'S', group: '基础', icon: VideoPlay, hint: '流程入口，门槛在挂载点上配', single: true },
  end_pass: { label: '结束（通过）', actor: 'S', group: '基础', icon: CircleCheck, hint: '执行用途内置效果：开通、改档、注销…' },
  end_reject: { label: '结束（驳回）', actor: 'S', group: '基础', icon: CircleClose, hint: '驳回结束，可设冷却期' },
  form: { label: '提交表单', actor: 'E', group: '企业办理', icon: EditPen, hint: '企业填写资料表' },
  upload: { label: '上传文件 / 合同', actor: 'E', group: '企业办理', icon: Upload, hint: '下载模板、盖章回传' },
  self_check: { label: '自查确认', actor: 'E', group: '企业办理', icon: DocumentChecked, hint: '清单勾选 + 协议阅读确认' },
  exam: { label: '考试 / 培训', actor: 'E', group: '企业办理', icon: Reading, hint: '在线考试或培训资料学习' },
  esign: { label: '在线签署', actor: 'E', group: '企业办理', icon: Stamp, hint: '即将开通', reserved: true },
  review: { label: '平台审核', actor: 'P', group: '平台办理', icon: Finished, hint: '岗位审核：或签 / 会签 / 依次' },
  payment: { label: '缴费', actor: 'E', group: '资金', icon: Money, hint: '年费、保证金、预存款，走收银台' },
  condition: { label: '条件判断', actor: 'S', group: '控制', icon: Share, hint: '按门槛指标或表单字段分支' },
  wait: { label: '等待', actor: 'S', group: '控制', icon: Timer, hint: '定时、到日期、手动放行' },
  goto: { label: '退回 / 跳转', actor: 'S', group: '控制', icon: Guide, hint: '跳回某个前序节点' },
  subflow: { label: '子流程', actor: 'S', group: '控制', icon: Operation, hint: '即将开通', reserved: true },
  action: { label: '自动动作', actor: 'S', group: '自动', icon: Coin, hint: '发礼包、上名录、打标签…' },
  notify: { label: '通知', actor: 'S', group: '自动', icon: Bell, hint: '站内信 / 短信 / 邮件' },
};

export const PALETTE_GROUPS = ['基础', '企业办理', '平台办理', '资金', '控制', '自动'];

export const PORT_LABEL: Record<string, string> = {
  next: '下一步',
  pass: '通过',
  reject: '驳回',
  return: '退回',
  paid: '已支付',
  timeout: '超时',
  done: '继续',
  fail: '未通过',
  default: '默认',
};

/** 需要人办理的节点（V6：环上至少一个） */
export const HUMAN_TYPES: NodeType[] = ['form', 'upload', 'review', 'self_check', 'payment', 'exam', 'wait', 'esign'];

export interface Port {
  id: string;
  label: string;
  /** 不连也行（走默认）：审核的驳回 / 退回、缴费 / 等待的超时、考试未通过 */
  optional?: boolean;
}

export function portsOf(node: GraphNode): Port[] {
  const c = node.config ?? {};
  switch (node.type) {
    case 'end_pass':
    case 'end_reject':
    case 'goto':
      return [];
    case 'review': {
      const list: Port[] = [
        { id: 'pass', label: '通过' },
        { id: 'reject', label: '驳回', optional: true },
        { id: 'return', label: '退回', optional: true },
      ];
      if (c.timeout_action === 'timeout_port') list.push({ id: 'timeout', label: '超时' });
      return list;
    }
    case 'payment':
      return [
        { id: 'paid', label: '已支付' },
        { id: 'timeout', label: '超时未付', optional: true },
      ];
    case 'wait':
      return [
        { id: 'next', label: '继续' },
        { id: 'timeout', label: '超时', optional: true },
      ];
    case 'exam':
      return c.mode === 'training'
        ? [{ id: 'pass', label: '完成' }]
        : [
            { id: 'pass', label: '通过' },
            { id: 'fail', label: '未通过', optional: true },
          ];
    case 'condition': {
      const branches = (c.branches ?? []) as { id: string; name?: string }[];
      return [...branches.map((b, i) => ({ id: b.id, label: b.name || `分支 ${i + 1}` })), { id: 'default', label: '默认' }];
    }
    default:
      return [{ id: 'next', label: '下一步' }];
  }
}

export function uid(prefix = 'n'): string {
  return `${prefix}_${Math.random().toString(36).slice(2, 8)}`;
}

export function defaultConfig(type: NodeType): Record<string, any> {
  switch (type) {
    case 'form':
      return { description: '', allow_draft: true, fields: [], prefill: [], sla_hours: 336, timeout_action: 'close' };
    case 'upload':
      return { description: '', stamp_hint: '', slots: [], sla_hours: 336, timeout_action: 'close' };
    case 'self_check':
      return { description: '', items: [], agreement: null, sla_hours: 336, timeout_action: 'close' };
    case 'exam':
      return { mode: 'exam', paper_code: null, pass_score: 60, time_limit_minutes: 30, max_attempts: 3, taker: 'admin', min_people: 1, training_code: null, sla_hours: 336, timeout_action: 'close' };
    case 'review':
      return {
        post_code: null,
        user_ids: [],
        mode: 'any',
        sign_count: 1,
        or_reject_all: false,
        visible_nodes: [],
        fields: [],
        buttons: { approve: true, reject: true, return: true, transfer: true, addsign: false },
        return_scope: 'any',
        return_targets: [],
        allow_resume_current: false,
        opinion_required: false,
        sla_hours: 48,
        timeout_action: 'escalate',
        claim_release_hours: 2,
      };
    case 'payment':
      return {
        fee_source: 'auto',
        items: [{ fee_kind: 'annual_fee', name: '', amount: { source: 'plan', cents: 0, var: '', unit: 'annual_fee' }, wallet_type: null }],
        pay_channels: ['BALANCE', 'TRANSFER'],
        allow_gift: false,
        expire_hours: 72,
        refund_policy: 'to_cash',
      };
    case 'wait':
      return { mode: 'delay', hours: 24, until: null, until_var: '', event_key: '', wait_text: '', timeout_hours: null };
    case 'condition':
      return { branches: [{ id: uid('b'), name: '条件 1', when: { logic: 'AND', items: [] } }] };
    case 'goto':
      return { target: null, notice: '' };
    case 'action':
      return { actions: [], retry: 3 };
    case 'notify':
      return { to: ['applicant'], channels: ['inbox'], title: '', content: '' };
    case 'end_pass':
      return { message: '', effect_when: '', benefits: [] };
    case 'end_reject':
      return { message: '', cooldown_days: null };
    case 'subflow':
      return { flow_code: null };
    default:
      return {};
  }
}

export function newNode(type: NodeType, position: { x: number; y: number }, graph: Graph): GraphNode {
  const base = NODE_META[type].label.replace(/（.*）| \/ .*/g, '');
  let name = base;
  let i = 2;
  while (graph.nodes.some((n) => n.name === name)) {
    name = `${base} ${i}`;
    i += 1;
  }
  return { id: uid(type === 'start' ? 'start' : 'n'), type, name, position, config: defaultConfig(type) };
}

/** 带表单字段的节点：库里存引擎 FormSchema 格式，设计器里用页面格式 */
const FIELD_NODES: NodeType[] = ['form', 'review'];

/** 服务端图 → 设计器图（字段格式转换；兼容旧键名） */
export function graphFromServer(g: Graph): Graph {
  const out: Graph = JSON.parse(JSON.stringify(g));
  out.nodes.forEach((n) => {
    const c = (n.config ??= {});
    if (FIELD_NODES.includes(n.type)) c.fields = fieldsFromServer(c.fields);
    if (n.type === 'self_check' && !c.agreement && Array.isArray(c.agreements) && c.agreements.length) c.agreement = c.agreements[0];
  });
  return out;
}

/** 设计器图 → 服务端图 */
export function graphToServer(g: Graph): Graph {
  const out: Graph = JSON.parse(JSON.stringify(g));
  out.nodes.forEach((n) => {
    const c = n.config ?? {};
    if (FIELD_NODES.includes(n.type)) c.fields = fieldsToServer(c.fields);
    if (n.type === 'self_check') delete c.agreements;
  });
  return out;
}

export function emptyGraph(): Graph {
  return {
    nodes: [
      { id: 'start', type: 'start', name: '开始', position: { x: 40, y: 160 }, config: {} },
      { id: uid('n'), type: 'end_pass', name: '结束（通过）', position: { x: 420, y: 160 }, config: defaultConfig('end_pass') },
    ],
    edges: [],
  };
}

export function findNode(graph: Graph, id: string | null | undefined) {
  return id ? graph.nodes.find((n) => n.id === id) : undefined;
}

/** DFS 标出回边（指向 DFS 栈上节点的边）：画虚线 +「退回」标签；其余边构成 DAG，用来算祖先 */
export function backEdgeIds(graph: Graph): Set<string> {
  const out = new Map<string, Api.PartnerFlow.GraphEdge[]>();
  graph.edges.forEach((e) => out.set(e.source, [...(out.get(e.source) ?? []), e]));
  const state = new Map<string, 1 | 2>();
  const back = new Set<string>();
  const visit = (id: string) => {
    state.set(id, 1);
    (out.get(id) ?? []).forEach((e) => {
      const s = state.get(e.target);
      if (s === 1) back.add(e.id);
      else if (!s) visit(e.target);
    });
    state.set(id, 2);
  };
  const start = graph.nodes.find((n) => n.type === 'start');
  if (start) visit(start.id);
  graph.nodes.forEach((n) => {
    if (!state.has(n.id)) visit(n.id);
  });
  return back;
}

/** 去掉回边后的祖先（退回 / 跳转目标候选，与 P2 §3.7 编译结果的 ancestors 同口径） */
export function ancestorsOf(graph: Graph, nodeId: string, back?: Set<string>): string[] {
  const b = back ?? backEdgeIds(graph);
  const into = new Map<string, string[]>();
  graph.edges.forEach((e) => {
    if (!b.has(e.id)) into.set(e.target, [...(into.get(e.target) ?? []), e.source]);
  });
  const seen = new Set<string>();
  const stack = [...(into.get(nodeId) ?? [])];
  while (stack.length) {
    const id = stack.pop()!;
    if (seen.has(id)) continue;
    seen.add(id);
    stack.push(...(into.get(id) ?? []));
  }
  return graph.nodes.filter((n) => seen.has(n.id)).map((n) => n.id);
}

function descendants(graph: Graph, nodeId: string, back: Set<string>): Set<string> {
  const out = new Map<string, string[]>();
  graph.edges.forEach((e) => {
    if (!back.has(e.id)) out.set(e.source, [...(out.get(e.source) ?? []), e.target]);
  });
  const seen = new Set<string>();
  const stack = [nodeId];
  while (stack.length) {
    const id = stack.pop()!;
    if (seen.has(id)) continue;
    seen.add(id);
    stack.push(...(out.get(id) ?? []));
  }
  return seen;
}

/** goto 节点画一条虚拟虚线到目标（不是真实的边，不能点选） */
export function gotoLinks(graph: Graph): { source: string; target: string }[] {
  return graph.nodes
    .filter((n) => n.type === 'goto' && n.config?.target && findNode(graph, n.config.target))
    .map((n) => ({ source: n.id, target: String(n.config.target) }));
}

export function connectProblem(graph: Graph, source: string, target: string): string | null {
  if (source === target) return '不能连到自己';
  const s = findNode(graph, source);
  const t = findNode(graph, target);
  if (!s || !t) return '节点不存在';
  if (t.type === 'start') return '不能连回「开始」';
  if (s.type === 'end_pass' || s.type === 'end_reject') return '结束节点不能再往后连';
  return null;
}

// ---------------- 节点卡片摘要 ----------------

const SIGN_MODE: Record<string, string> = { any: '或签', all: '会签', order: '依次' };
const FEE_KIND: Record<string, string> = { annual_fee: '年费', deposit: '保证金', prepay: '预存款', onboarding_fee: '入驻费', other: '其他费用' };

export function nodeSummary(node: GraphNode, opts?: { posts?: Api.PartnerFlow.Option[] }): string[] {
  const c = node.config ?? {};
  switch (node.type) {
    case 'form':
      return [`${(c.fields ?? []).length} 个字段`, c.sla_hours ? `限 ${c.sla_hours}h 内提交` : ''].filter(Boolean);
    case 'upload':
      return [`${(c.slots ?? []).length} 个文件槽位`];
    case 'self_check':
      return [`${(c.items ?? []).length} 项自查${c.agreement ? ` · 协议《${c.agreement.title ?? ''}》` : ''}`];
    case 'exam':
      return [c.mode === 'training' ? `培训 ${c.training_code ?? '未选'}` : `考试 · 及格 ${c.pass_score ?? '-'} 分 · ${c.max_attempts ?? '-'} 次`];
    case 'review': {
      const post = opts?.posts?.find((p) => String(p.id) === String(c.post_code));
      const who = post?.name ?? (c.post_code ? `岗位 ${c.post_code}` : (c.user_ids ?? []).length ? `${c.user_ids.length} 名指定人` : '未选岗位');
      return [`${who} · ${SIGN_MODE[c.mode] ?? ''}`, c.sla_hours ? `超时 ${c.sla_hours}h` : ''].filter(Boolean);
    }
    case 'payment': {
      if ((c.fee_source ?? 'auto') !== 'custom' && !(c.items ?? []).length) return ['按身份订单收费（套餐定价）', `${c.expire_hours ?? 72}h 未付超时`];
      const items = (c.items ?? []) as { fee_kind: string; amount?: { source?: string; cents?: number; var?: string } }[];
      const lines = items.map((it) => {
        let amt = '取档位价格';
        if (it.amount?.source === 'fixed') amt = `¥${((it.amount.cents ?? 0) / 100).toLocaleString('zh-CN')}`;
        else if (it.amount?.source === 'var') amt = `取变量 ${it.amount.var || '?'}`;
        return `${FEE_KIND[it.fee_kind] ?? it.fee_kind} ${amt}`;
      });
      return [...(lines.length ? lines : ['未配置费用项']), `${c.expire_hours ?? 72}h 未付超时`];
    }
    case 'wait':
      if (c.mode === 'delay') return [`等待 ${c.hours ?? 24} 小时`];
      if (c.mode === 'until') return [`等到 ${c.until_var || c.until || '?'}`];
      if (c.mode === 'manual') return ['等平台手动放行'];
      return [`等事件 ${c.event_key || '?'}`];
    case 'condition':
      return [`${(c.branches ?? []).length} 个分支 + 默认`];
    case 'action':
      return [(c.actions ?? []).length ? `${(c.actions ?? []).length} 个动作` : '未配置动作'];
    case 'notify':
      return [(c.channels ?? []).join(' / ') || '未选渠道'];
    case 'end_reject':
      return [c.cooldown_days !== null && c.cooldown_days !== undefined ? `冷却 ${c.cooldown_days} 天` : '冷却期按门槛默认'];
    case 'end_pass':
      return [c.effect_when === 'PERIOD_END' ? '本期到期后生效' : c.effect_when === 'NOW' ? '立即生效' : '按用途默认生效'];
    default:
      return [];
  }
}

// ---------------- 前端校验（发布以服务端为准） ----------------

export interface Problem {
  level: 'error' | 'warning';
  nodeId: string | null;
  text: string;
  server?: boolean;
}

const PURPOSE_ALLOWED: Partial<Record<Api.PartnerFlow.Purpose, NodeType[]>> = {
  profile_change: ['start', 'end_pass', 'end_reject', 'form', 'upload', 'review', 'notify', 'condition', 'goto'],
};

export function validateGraph(graph: Graph, purpose: Api.PartnerFlow.Purpose | undefined): Problem[] {
  const ps: Problem[] = [];
  const add = (level: Problem['level'], nodeId: string | null, text: string) => ps.push({ level, nodeId, text });
  const starts = graph.nodes.filter((n) => n.type === 'start');
  if (starts.length !== 1) add('error', null, '必须恰好有 1 个「开始」');
  if (purpose !== 'fragment' && !graph.nodes.some((n) => n.type === 'end_pass')) add('error', null, '至少要有 1 个「结束（通过）」');
  if (graph.nodes.length > 60) add('error', null, '节点不能超过 60 个');

  const names = new Map<string, number>();
  graph.nodes.forEach((n) => names.set(n.name.trim(), (names.get(n.name.trim()) ?? 0) + 1));

  const back = backEdgeIds(graph);
  const outEdges = new Map<string, Api.PartnerFlow.GraphEdge[]>();
  graph.edges.forEach((e) => outEdges.set(e.source, [...(outEdges.get(e.source) ?? []), e]));

  // V2 可达
  const reach = starts[0] ? descendantsAll(graph, starts[0].id) : new Set<string>();
  const allowed = purpose ? PURPOSE_ALLOWED[purpose] : undefined;

  graph.nodes.forEach((n) => {
    const meta = NODE_META[n.type];
    if (!n.name.trim()) add('error', n.id, '节点名不能为空');
    else if ((names.get(n.name.trim()) ?? 0) > 1) add('error', n.id, '节点名重复');
    if (meta?.reserved) add('error', n.id, `「${meta.label}」一期未开通，请删除`);
    if (n.type !== 'start' && !reach.has(n.id)) add('error', n.id, '从「开始」走不到这个节点');
    if (allowed && !allowed.includes(n.type)) add('error', n.id, `用途「资料变更」不允许使用「${meta.label}」`);

    // V3 出口
    const outs = outEdges.get(n.id) ?? [];
    portsOf(n).forEach((p) => {
      if (!p.optional && !outs.some((e) => (e.port ?? 'next') === p.id)) add('error', n.id, `出口「${p.label}」还没连线`);
    });

    const c = n.config ?? {};
    switch (n.type) {
      case 'form':
        if (!(c.fields ?? []).some((f: Api.PartnerFlow.FormField) => f.type !== 'divider')) add('error', n.id, '表单还没有字段');
        break;
      case 'upload':
        if (!(c.slots ?? []).length) add('error', n.id, '还没有文件槽位');
        break;
      case 'self_check':
        if (!(c.items ?? []).length && !c.agreement) add('error', n.id, '至少配置一项自查或一份协议');
        break;
      case 'exam':
        if (c.mode !== 'training' && !c.paper_code) add('error', n.id, '请选择试卷');
        if (c.mode === 'training' && !c.training_code) add('error', n.id, '请选择培训资料');
        break;
      case 'review':
        if (!c.post_code && !(c.user_ids ?? []).length) add('error', n.id, '请选择审核岗位或指定审核人');
        break;
      case 'payment':
        // 入驻 / 加身份 / 续费 / 升级默认用 A 的身份订单（按套餐定价），fee_source=custom 才按费用项自建订单
        if (['onboard', 'add_role', 'renew', 'upgrade'].includes(purpose ?? '') && (c.fee_source ?? 'auto') !== 'custom') break;
        if (!(c.items ?? []).length) add('error', n.id, '还没有费用项');
        (c.items ?? []).forEach((it: { fee_kind: string; wallet_type?: string | null; amount?: { source?: string; cents?: number; var?: string } }) => {
          if (it.amount?.source === 'fixed' && !(Number(it.amount.cents) > 0)) add('error', n.id, '金额必须大于 0');
          if (it.amount?.source === 'var' && !it.amount.var) add('error', n.id, '请选择金额变量');
          if ((it.fee_kind === 'deposit' || it.fee_kind === 'prepay') && !it.wallet_type) add('error', n.id, '保证金 / 预存款必须选择入账钱包类型');
          if (purpose === 'downgrade' && it.fee_kind !== 'deposit') add('error', n.id, '降级流程只允许收保证金');
        });
        break;
      case 'condition':
        if (!(c.branches ?? []).length) add('warning', n.id, '只有默认分支，条件判断没有意义');
        (c.branches ?? []).forEach((b: { name?: string; when?: Api.PartnerFlow.RuleGroup }, i: number) => {
          if (!b.when?.items?.length) add('error', n.id, `分支「${b.name || i + 1}」还没有条件`);
        });
        break;
      case 'goto': {
        const anc = ancestorsOf(graph, n.id, back);
        if (!c.target) add('error', n.id, '请选择跳转目标');
        else if (!anc.includes(c.target)) add('error', n.id, '跳转目标必须是前序节点');
        break;
      }
      case 'action':
        if (!(c.actions ?? []).length) add('warning', n.id, '没有配置任何动作');
        if (purpose === 'exit' && (c.actions ?? []).some((a: { type: string }) => ['activate_role', 'set_plan', 'grant_gift'].includes(a.type))) add('error', n.id, '退出流程不允许「开通角色 / 设档位 / 发赠送权益」');
        break;
      case 'wait':
        if (c.mode === 'event') add('error', n.id, '「等外部事件」一期未开通');
        break;
      default:
        break;
    }
  });

  // V6 禁止纯自动环：回边 u→v 围成的环上必须有人办理的节点
  graph.edges
    .filter((e) => back.has(e.id))
    .forEach((e) => {
      const down = descendants(graph, e.target, back);
      const up = new Set([...ancestorsOf(graph, e.source, back), e.source]);
      const loop = graph.nodes.filter((n) => down.has(n.id) && up.has(n.id));
      if (!loop.some((n) => HUMAN_TYPES.includes(n.type))) add('error', e.source, '这条退回线围成的环里没有需要人办理的节点，会死循环');
      if (loop.some((n) => n.type === 'action')) add('warning', e.source, '环里有自动动作，退回后会再执行一次（已执行的不回滚）');
      if (loop.some((n) => n.type === 'payment')) add('warning', e.source, '退回后会再次经过缴费：已付金额保留，不会重复收');
    });

  // V12 入驻类全自动通过
  if (purpose && !['renew', 'downgrade', 'fragment'].includes(purpose) && !graph.nodes.some((n) => n.type === 'review')) {
    add('warning', null, '流程里没有「平台审核」，申请会全自动通过');
  }
  return ps;
}

function descendantsAll(graph: Graph, from: string): Set<string> {
  const out = new Map<string, string[]>();
  graph.edges.forEach((e) => out.set(e.source, [...(out.get(e.source) ?? []), e.target]));
  graph.nodes.filter((n) => n.type === 'goto' && n.config?.target).forEach((n) => out.set(n.id, [...(out.get(n.id) ?? []), n.config.target]));
  const seen = new Set<string>();
  const stack = [from];
  while (stack.length) {
    const id = stack.pop()!;
    if (seen.has(id)) continue;
    seen.add(id);
    stack.push(...(out.get(id) ?? []));
  }
  return seen;
}

// ---------------- 条件判断可用变量（P2 §3.3 condition 左值） ----------------

export function variablesFor(graph: Graph, nodeId: string): Api.PartnerFlow.FlowVariable[] {
  const vars: Api.PartnerFlow.FlowVariable[] = [
    { key: 'apply.purpose', name: '申请用途', value_type: 'enum', group: '申请上下文', options: Object.entries(PURPOSE_TEXT).map(([value, label]) => ({ value, label })) },
    { key: 'apply.role_code', name: '申请角色编码', value_type: 'string', group: '申请上下文' },
    { key: 'apply.tier_code', name: '目标档位编码', value_type: 'string', group: '申请上下文' },
    { key: 'apply.is_partner', name: '已经是伙伴', value_type: 'bool', group: '申请上下文' },
    {
      key: 'apply.subject_type',
      name: '主体类型',
      value_type: 'enum',
      group: '申请上下文',
      options: [
        { value: 'COMPANY', label: '企业' },
        { value: 'INDIVIDUAL_BIZ', label: '个体户' },
        { value: 'PERSON', label: '自然人' },
      ],
    },
  ];
  ancestorsOf(graph, nodeId).forEach((id) => {
    const n = findNode(graph, id);
    if (!n) return;
    const g = `「${n.name}」`;
    const c = n.config ?? {};
    const fieldVars = (fields: Api.PartnerFlow.FormField[], prefix: string) =>
      fields
        .filter((f) => f.type !== 'divider' && f.type !== 'attachment' && f.type !== 'image')
        .forEach((f) => {
          let vt: Api.PartnerFlow.ValueType = 'string';
          if (f.type === 'number' || f.type === 'money') vt = 'decimal';
          else if (f.type === 'date') vt = 'date';
          else if (f.type === 'radio' || f.type === 'select') vt = 'enum';
          else if (f.type === 'checkbox') vt = 'string[]';
          vars.push({ key: `${prefix}.${n.id}.${f.field}`, name: `${f.label}`, value_type: vt, group: `${g}字段`, options: f.options });
        });
    switch (n.type) {
      case 'form':
        fieldVars(c.fields ?? [], 'form');
        break;
      case 'review':
        vars.push({
          key: `review.${n.id}.result`,
          name: '审核结果',
          value_type: 'enum',
          group: g,
          options: [
            { value: 'approve', label: '通过' },
            { value: 'reject', label: '驳回' },
            { value: 'return', label: '退回' },
          ],
        });
        fieldVars(c.fields ?? [], 'review');
        break;
      case 'payment':
        vars.push({
          key: `pay.${n.id}.status`,
          name: '缴费状态',
          value_type: 'enum',
          group: g,
          options: [
            { value: 'PAID', label: '已支付' },
            { value: 'TIMEOUT', label: '超时未付' },
          ],
        });
        vars.push({ key: `pay.${n.id}.amount`, name: '实付金额（分）', value_type: 'int', group: g });
        break;
      case 'exam':
        vars.push({ key: `exam.${n.id}.score`, name: '考试分数', value_type: 'int', group: g });
        vars.push({ key: `exam.${n.id}.passed`, name: '是否通过', value_type: 'bool', group: g });
        break;
      case 'self_check':
        vars.push({ key: `check.${n.id}.all_ok`, name: '全部勾选', value_type: 'bool', group: g });
        break;
      case 'action':
        vars.push({ key: `action.${n.id}.ok`, name: '动作成功', value_type: 'bool', group: g });
        break;
      default:
        break;
    }
  });
  return vars;
}

const PURPOSE_TEXT: Record<string, string> = {
  onboard: '入驻',
  add_role: '加身份',
  upgrade: '升级',
  downgrade: '降级',
  renew: '续费',
  exit: '退出',
  reactivate: '恢复',
  profile_change: '资料变更',
};

// ---------------- 设计器上下文 ----------------

export interface DesignerOptions {
  posts: Api.PartnerFlow.Option[];
  papers: Api.PartnerFlow.Option[];
  trainings: Api.PartnerFlow.Option[];
  walletTypes: Api.PartnerFlow.Option[];
  metrics: Api.PartnerFlow.Metric[];
  flows: Api.PartnerFlow.FlowRow[];
  reviewers: Api.PartnerFlow.PlatformUser[];
}

export interface DesignerContext {
  graph: Graph;
  readonly: Ref<boolean>;
  purpose: Ref<Api.PartnerFlow.Purpose | undefined>;
  options: DesignerOptions;
  problems: Ref<Map<string, Problem[]>>;
  selectedId: Ref<string | null>;
  pathIds: Ref<Set<string>>;
}

export const DESIGNER_KEY: InjectionKey<DesignerContext> = Symbol('partner-flow-designer');

export const DEFAULT_WALLET_TYPES: Api.PartnerFlow.Option[] = [
  { id: 'DEPOSIT', code: 'DEPOSIT', name: '保证金' },
  { id: 'PREPAID', code: 'PREPAID', name: '预存款' },
];
