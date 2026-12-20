/**
 * 条件分支有没有覆盖所有情况。
 *
 * 运行时（workflow-service ConditionEvaluator）按优先级从小到大取第一条符合的分支；
 * 一条都不符合、又没有「其他情况」（isDefault），单据会走不下去，启用时也会被拦。
 * 设计器新建条件分支时自带「其他情况」（补丁 99y），AI 直接用它。
 * 万一没有（补丁没打上），退回老写法：最后一条分支写成「某字段 为空 或 不为空」，永远成立。
 * 判断口径和后端启用检查（workflow-service App\Jdy2\BranchCoverage）一致。
 */
import type { ConditionNode, ConditionRule, FlowNode } from '@/views/basic-settings/approval-flow-designer/types';
import type { RuleSpec } from './types';

export const FALLBACK_NAME = '其他情况';

export function fallbackRules(fieldId: string): RuleSpec[] {
  return [
    { field_id: fieldId, op: 'empty' },
    { field_id: fieldId, op: 'notEmpty' },
  ];
}

type Branch = ConditionNode['branches'][number];

export function isFallback(branch: Branch): boolean {
  if (branch.isDefault) return true;
  if (branch.condition?.logic !== 'any') return false;
  const ops = new Map<string, Set<string>>();
  for (const r of branch.condition.rules ?? []) {
    // 子表字段按「有任意一行」判断，一行都没有时两条都不成立，不能当兜底
    if (r.fieldId && !r.isSubfield) ops.set(r.fieldId, (ops.get(r.fieldId) ?? new Set()).add(r.operator));
  }
  return [...ops.values()].some((s) => s.has('empty') && s.has('notEmpty'));
}

const split = (raw: string) =>
  raw
    .split(/[,，]/)
    .map((s) => s.trim())
    .filter(Boolean);
const isNum = (s: string) => s.trim() !== '' && Number.isFinite(Number(s));

/** 和运行时同一套比较规则（只含标量字段用得到的） */
function matches(rule: ConditionRule, actual: string): boolean {
  const v = rule.value ?? '';
  const order = (b: string): number | null => {
    if (actual === '' || b === '') return null;
    if (isNum(actual) && isNum(b)) return Math.sign(Number(actual) - Number(b));
    if (actual === b) return 0;
    return actual < b ? -1 : 1;
  };
  const a = order(v);
  const b = order(rule.value2 ?? '');
  switch (rule.operator) {
    case 'empty':
      return actual === '';
    case 'notEmpty':
      return actual !== '';
    case 'eq':
      return actual === v;
    case 'ne':
      return actual !== v;
    case 'in':
      return actual !== '' && split(v).includes(actual);
    case 'notIn':
      return actual === '' || !split(v).includes(actual);
    case 'gt':
      return a !== null && a > 0;
    case 'gte':
      return a !== null && a >= 0;
    case 'lt':
      return a !== null && a < 0;
    case 'lte':
      return a !== null && a <= 0;
    case 'between':
      return a !== null && a >= 0 && b !== null && b <= 0;
    default:
      return false;
  }
}

const OPPOSITE: Record<string, string> = { empty: 'notEmpty', eq: 'ne', in: 'notIn', containsAny: 'notIn', contains: 'notContains' };

/** 有没有两条互为反面、各自就能让单据通过的条件，比如「等于 A」和「不等于 A」 */
function hasOppositePair(branches: Branch[]): boolean {
  const single = branches.flatMap((b) => {
    const rules = b.condition?.rules ?? [];
    return rules.length === 1 || b.condition?.logic === 'any' ? rules.filter((r) => r.fieldId && !r.isSubfield) : [];
  });
  return single.some((a) =>
    single.some(
      (b) =>
        a.fieldId === b.fieldId &&
        OPPOSITE[a.operator] === b.operator &&
        (a.operator === 'empty' ||
          ((a.value ?? '').trim() === (b.value ?? '').trim() &&
            !a.includeSubDepts === !b.includeSubDepts &&
            (!b.includeEmpty || Boolean(a.includeEmpty)))),
    ),
  );
}

/** 所有分支只看同一个数字或单选字段时，取遍关键值就能判定；其余情况说不准，一律当没覆盖 */
function coveredBySampling(branches: Branch[]): boolean {
  const rules = branches.flatMap((b) => b.condition?.rules ?? []);
  const field = rules[0]?.fieldId;
  if (!field || rules.some((r) => r.fieldId !== field || r.isSubfield || r.includeEmpty)) return false;
  const type = rules[0].fieldType;
  const samples = new Set(['']);
  const points = rules.flatMap((r) => [...split(r.value ?? ''), ...split(r.value2 ?? '')]);
  if (type === 'number') {
    if (points.some((p) => !isNum(p))) return false;
    const sorted = [...new Set(points.map(Number))].sort((x, y) => x - y);
    sorted.forEach((n, i) => {
      samples.add(String(n));
      samples.add(String(i ? (n + sorted[i - 1]) / 2 : n - 1));
    });
    samples.add(String((sorted.at(-1) ?? 0) + 1));
  } else if (type === 'select' || type === 'radio') {
    const exact = new Set(['eq', 'ne', 'in', 'notIn', 'empty', 'notEmpty']);
    if (rules.some((r) => !exact.has(r.operator))) return false;
    points.forEach((p) => samples.add(p));
    samples.add('\u0000其他选项');
  } else {
    return false;
  }
  return [...samples].every((s) =>
    branches.some((b) => {
      const rs = b.condition?.rules ?? [];
      if (!rs.length) return false;
      return b.condition.logic === 'any' ? rs.some((r) => matches(r, s)) : rs.every((r) => matches(r, s));
    }),
  );
}

/** 返回 null 表示没问题，否则是一句能给用户看的原因 */
export function coverageProblem(node: ConditionNode): string | null {
  const ordered = [...node.branches].sort((a, b) => (a.priority ?? 99) - (b.priority ?? 99));
  const normal = ordered.filter((b) => !b.isDefault);
  const at = normal.findIndex(isFallback);
  if (at >= 0 && at < normal.length - 1) {
    return `「${normal[at].name}」排在前面，后面的「${normal[at + 1].name}」永远轮不到`;
  }
  const blank = normal.find((b) => !b.condition?.rules?.some((r) => r.fieldId));
  if (blank) return `「${blank.name}」还没有设条件，单据不会走到这里`;
  if (ordered.some((b) => b.isDefault) || at >= 0 || hasOppositePair(normal) || coveredBySampling(normal)) return null;
  return `「${node.name}」没有照顾到所有情况，不符合任何一条的单据会提交失败`;
}

export function flowCoverageProblems(nodes: FlowNode[]): string[] {
  return nodes.flatMap((n) => {
    if (n.type !== 'condition') return [];
    const own = coverageProblem(n);
    return [...(own ? [own] : []), ...n.branches.flatMap((b) => flowCoverageProblems(b.children))];
  });
}

/** 有没有一条路从头到尾没人审批。不拦，只提醒 */
export function hasUnattendedPath(nodes: FlowNode[]): boolean {
  return nodes.every((n) => n.type === 'condition' && n.branches.some((b) => hasUnattendedPath(b.children)));
}

/** 和后端启用检查同一口径，保存前先说清楚，免得人点启用时才报错 */
export function approverProblems(nodes: FlowNode[]): string[] {
  return nodes.flatMap((n) => {
    if (n.type === 'condition') return n.branches.flatMap((b) => approverProblems(b.children));
    const a = n.approver;
    const ok =
      (a.mode === 'member' && a.members.length > 0) ||
      (a.mode === 'memberField' && a.memberFieldId !== '') ||
      a.mode === 'initiator' ||
      (a.mode === 'deptLeader' && a.deptLeaderLevel > 0);
    return ok ? [] : [`「${n.name}」还没有设审批人`];
  });
}
