import type { AiColumn, AiPrecheckIssue } from '@/service/api/ai-generator';

/**
 * 自检问题 → 目录树 / 页签上的标记（H2 2026-12-20）。
 *
 * 后端每条自检问题都带 locator（stage、column_key、artifact_kind、field_id…），以前前端
 * 一条都没用上：只把 error 文字堆在对话卡片里，警告级（实际占绝大多数）完全不显示。
 * 这里把它们按栏目、按页签归好，界面只管画。纯函数，单测直接测。
 */

export type StudioTab = 'form' | 'flow' | 'print' | 'data_flow' | 'page';

export interface ColumnIssueMark {
  errors: number;
  warnings: number;
  issues: AiPrecheckIssue[];
}

export interface PrecheckMarks {
  /** 栏目 key → 这一栏的问题（只算能在目录里找到的栏目） */
  byColumn: Record<string, ColumnIssueMark>;
  /** 没有栏目可跳的问题：整体完整度、缺整张表、全局看板等，放顶部横条 */
  global: AiPrecheckIssue[];
  errors: number;
  warnings: number;
}

export const TAB_LABELS: Record<StudioTab, string> = {
  form: '表单字段',
  flow: '流转',
  print: '打印模板',
  data_flow: '数据工厂',
  page: '仪表盘',
};

/**
 * 这条问题该在哪个页签里改。
 *
 * fields / relations → 表单字段；approval_flow → 流转；print_template → 打印模板；
 * data_flow → 数据工厂；dashboard → 仪表盘。locator 不全时按分类兜底。
 */
export function tabOf(issue: AiPrecheckIssue): StudioTab {
  const loc = issue.locator ?? {};
  const kind = typeof loc.artifact_kind === 'string' ? loc.artifact_kind : '';

  if (kind === 'approval_flow') return 'flow';
  if (kind === 'print_template') return 'print';
  if (kind === 'data_flow') return 'data_flow';
  if (kind === 'dashboard' || kind === 'aggregate_page') return 'page';

  if (loc.stage === 'fields' || loc.stage === 'relations') return 'form';

  if (issue.category === 'approval' && kind) return 'flow';
  if (issue.category === 'print') return 'print';
  if (issue.category === 'data_flow') return 'data_flow';

  return 'form';
}

/** 定位到的栏目 key：新口径 column_key，老的完整度缺项用 form */
export function columnKeyOf(issue: AiPrecheckIssue): string {
  const loc = issue.locator ?? {};
  if (typeof loc.column_key === 'string' && loc.column_key) return loc.column_key;
  if (loc.stage === 'fields' && typeof loc.form === 'string') return loc.form;
  return '';
}

export function buildPrecheckMarks(issues: AiPrecheckIssue[] | undefined, columns: AiColumn[]): PrecheckMarks {
  const known = new Set(columns.map((c) => c.key));
  const byColumn: Record<string, ColumnIssueMark> = {};
  const global: AiPrecheckIssue[] = [];
  let errors = 0;
  let warnings = 0;

  for (const issue of issues ?? []) {
    const isError = issue.level === 'error';
    if (isError) errors += 1;
    else warnings += 1;

    const key = columnKeyOf(issue);
    if (key && known.has(key)) {
      byColumn[key] ??= { errors: 0, warnings: 0, issues: [] };
      const mark = byColumn[key];
      if (isError) mark.errors += 1;
      else mark.warnings += 1;
      mark.issues.push(issue);
    } else {
      global.push(issue);
    }
  }

  // 错误排前面：悬停列表里先看到要紧的
  Object.values(byColumn).forEach((mark) => mark.issues.sort((a, b) => rank(a) - rank(b)));
  global.sort((a, b) => rank(a) - rank(b));

  return { byColumn, global, errors, warnings };
}

function rank(issue: AiPrecheckIssue): number {
  return issue.level === 'error' ? 0 : 1;
}

/** 当前栏目各页签上的点：有错误红、只有警告橙 */
export function tabMarks(mark: ColumnIssueMark | undefined): Partial<Record<StudioTab, 'error' | 'warning'>> {
  const out: Partial<Record<StudioTab, 'error' | 'warning'>> = {};
  for (const issue of mark?.issues ?? []) {
    const tab = tabOf(issue);
    if (issue.level === 'error') out[tab] = 'error';
    else if (!out[tab]) out[tab] = 'warning';
  }
  return out;
}

/**
 * 发布被 error 拦住时那句提示：哪几个栏目、各几条。
 * 例：「采购订单」2 处（表单字段）、「入库单」1 处（流转），以及 1 处整体问题
 */
export function blockingSummary(marks: PrecheckMarks, names: Record<string, string>): string {
  const parts: string[] = [];

  Object.entries(marks.byColumn)
    .filter(([, mark]) => mark.errors > 0)
    .forEach(([key, mark]) => {
      const tabs = [...new Set(mark.issues.filter((i) => i.level === 'error').map((i) => TAB_LABELS[tabOf(i)]))];
      parts.push(`「${names[key] ?? key}」${mark.errors} 处（${tabs.join('、')}）`);
    });

  const globalErrors = marks.global.filter((i) => i.level === 'error').length;
  if (globalErrors) parts.push(`${globalErrors} 处整体问题`);

  return parts.join('、');
}
