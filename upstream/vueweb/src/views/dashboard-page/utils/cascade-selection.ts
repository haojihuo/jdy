import type { DashboardWidget } from '../types/schema';
import {
  type DashboardFilterChange,
  type DashboardFilterState,
  filterKind,
  filterNeedsValue,
  listLinkedFilterDescendantIds,
  normalizeFilterOperator,
  readFilterRuntime,
  updateFilterRuntime,
} from './filter';

export type ParentRangeChange = 'unchanged' | 'expanded' | 'cleared' | 'narrowed';
export type CascadeMembership = 'present' | 'absent' | 'unknown';

export interface CascadeOptionPage {
  values: readonly string[];
  hasMore: boolean;
}

type RangeMode = 'inclusive' | 'exclusive' | 'fixed' | 'other';

const MEMBERSHIP_PAGE_LIMIT = 50;

function rangeMode(operator: string): RangeMode {
  if (operator === 'eq' || operator === 'in') return 'inclusive';
  if (operator === 'neq' || operator === 'not_in') return 'exclusive';
  if (!filterNeedsValue(operator)) return 'fixed';
  return 'other';
}

function valueSet(values: readonly string[]): Set<string> {
  return new Set(values.filter((value) => value !== ''));
}

function isSuperset(outer: ReadonlySet<string>, inner: ReadonlySet<string>): boolean {
  for (const value of inner) {
    if (!outer.has(value)) return false;
  }
  return true;
}

function sameSet(left: ReadonlySet<string>, right: ReadonlySet<string>): boolean {
  return left.size === right.size && isSuperset(left, right);
}

function restricts(mode: RangeMode, values: ReadonlySet<string>): boolean {
  return mode === 'fixed' || values.size > 0;
}

function relationForMembershipMode(
  mode: 'inclusive' | 'exclusive',
  previousValues: ReadonlySet<string>,
  nextValues: ReadonlySet<string>,
): ParentRangeChange {
  if (sameSet(previousValues, nextValues)) return 'unchanged';
  const expanded =
    mode === 'inclusive'
      ? isSuperset(nextValues, previousValues)
      : isSuperset(previousValues, nextValues);
  return expanded ? 'expanded' : 'narrowed';
}

/** 判断上级条件是否变化。扩大、收窄、切换和清空都要复核，只有运算符和值都没变才跳过。 */
export function classifyParentRangeChange(input: {
  previousOperator: string;
  nextOperator: string;
  previousValues: readonly string[];
  nextValues: readonly string[];
}): ParentRangeChange {
  const previousMode = rangeMode(input.previousOperator);
  const nextMode = rangeMode(input.nextOperator);
  const previousValues = valueSet(input.previousValues);
  const nextValues = valueSet(input.nextValues);
  if (!restricts(previousMode, previousValues) && !restricts(nextMode, nextValues)) {
    return 'unchanged';
  }
  if (!restricts(nextMode, nextValues)) return 'cleared';
  if (!restricts(previousMode, previousValues) || previousMode !== nextMode) return 'narrowed';
  if (previousMode === 'fixed') {
    return input.previousOperator === input.nextOperator ? 'unchanged' : 'narrowed';
  }
  // 运算符不同就是范围变了，不能因为值集合相同就当成未变化。
  if (input.previousOperator !== input.nextOperator) return 'narrowed';
  if (previousMode === 'other') {
    return sameSet(previousValues, nextValues) ? 'unchanged' : 'narrowed';
  }
  return relationForMembershipMode(previousMode, previousValues, nextValues);
}

/**
 * 已加载的一页选项不能单独证明未出现的值失效。
 * 加载中、请求失败，或这一页后面还有数据时，结果都是未知。
 */
export function membershipFromOptionPage(
  value: string,
  page: CascadeOptionPage | null,
  status: 'loading' | 'success' | 'error',
): CascadeMembership {
  if (status !== 'success' || !page) return 'unknown';
  if (page.values.includes(value)) return 'present';
  if (page.hasMore) return 'unknown';
  return 'absent';
}

async function readMembershipPage(input: {
  value: string;
  loadPage: (page: number) => Promise<CascadeOptionPage>;
  isCurrent: () => boolean;
  pageNo: number;
}): Promise<CascadeMembership> {
  if (input.pageNo > MEMBERSHIP_PAGE_LIMIT || !input.isCurrent()) return 'unknown';
  let page: CascadeOptionPage;
  try {
    page = await input.loadPage(input.pageNo);
  } catch {
    return 'unknown';
  }
  if (!input.isCurrent()) return 'unknown';
  const membership = membershipFromOptionPage(input.value, page, 'success');
  if (membership !== 'unknown') return membership;
  return readMembershipPage({ ...input, pageNo: input.pageNo + 1 });
}

/** 按页确认一个已选值。未完成或失败时保持未知，调用方不得据此取消选择。 */
export function resolveValueMembership(
  value: string,
  loadPage: (page: number) => Promise<CascadeOptionPage>,
  isCurrent: () => boolean,
): Promise<CascadeMembership> {
  return readMembershipPage({ value, loadPage, isCurrent, pageNo: 1 });
}

/** 只去掉已被完整结果证明越界的值。校验开始后新增的选择予以保留。 */
export function retainCascadeValues(input: {
  currentValues: readonly string[];
  requestedValues: readonly string[];
  membership: Readonly<Record<string, CascadeMembership>>;
}): string[] {
  const requested = new Set(input.requestedValues);
  return input.currentValues.filter((value) => {
    if (!requested.has(value)) return true;
    return input.membership[value] !== 'absent';
  });
}

export function applyCascadePruneResult(input: {
  isCurrent: boolean;
  currentValues: readonly string[];
  requestedValues: readonly string[];
  membership: Readonly<Record<string, CascadeMembership>>;
}): string[] | null {
  if (!input.isCurrent) return null;
  return retainCascadeValues(input);
}

export async function confirmCascadeSelection(input: {
  readValues: () => readonly string[];
  loadValuePage: (value: string, page: number) => Promise<CascadeOptionPage>;
  isCurrent: () => boolean;
}): Promise<string[] | null> {
  const requestedValues = input.readValues().filter((value) => value !== '');
  if (!input.isCurrent()) return null;
  const membership: Record<string, CascadeMembership> = {};
  await Promise.all(
    requestedValues.map(async (value) => {
      membership[value] = await resolveValueMembership(
        value,
        (page) => input.loadValuePage(value, page),
        input.isCurrent,
      );
    }),
  );
  if (!input.isCurrent()) return null;
  return applyCascadePruneResult({
    isCurrent: true,
    currentValues: input.readValues(),
    requestedValues,
    membership,
  });
}

export function cascadeRecheckOrder(
  widgets: DashboardWidget[],
  originId: string,
  change: ParentRangeChange,
): string[] {
  if (change === 'unchanged') return [];
  return listLinkedFilterDescendantIds(widgets, originId);
}

export interface CascadeProbeContext {
  isCurrent: () => boolean;
}

type CascadeProbe = (context: CascadeProbeContext) => Promise<void>;

interface CascadeCheckTask {
  token: number;
  status: 'queued' | 'running';
  /** 这项校验依赖的祖先。只有这些祖先的范围变化才会使它失效。 */
  scopeIds: ReadonlySet<string>;
}

interface CascadeWaveStep {
  widgetId: string;
  token: number;
}

const probes = new Map<string, CascadeProbe>();
const tasks = new Map<string, CascadeCheckTask>();
let nextTaskToken = 0;
let cascadeWriteDepth = 0;
let running: Promise<void> = Promise.resolve();

function ancestorScope(widgets: readonly DashboardWidget[], widgetId: string): Set<string> {
  const scope = new Set<string>();
  const seen = new Set<string>([widgetId]);
  let current = widgets.find((widget) => widget.widgetId === widgetId);
  while (current?.widgetType === 'filter' && current.style?.filterLinkMode === 'linked') {
    const parentId = String(current.style.linkedFilterWidgetId || '');
    if (!parentId || seen.has(parentId)) break;
    seen.add(parentId);
    scope.add(parentId);
    current = widgets.find(
      (widget) => widget.widgetId === parentId && widget.widgetType === 'filter',
    );
  }
  return scope;
}

/** 正在请求或排队的校验只跟自己的祖先范围绑定，下级改选或别的分支不会把它取消。 */
function cancelTasksScopedTo(originId: string): void {
  const stale = [...tasks.entries()]
    .filter(([, task]) => task.scopeIds.has(originId))
    .map(([widgetId]) => widgetId);
  stale.forEach((widgetId) => {
    tasks.delete(widgetId);
  });
}

export function isCascadeWrite(): boolean {
  return cascadeWriteDepth > 0;
}

/** 只包住真正写入的那一下，避免校验等待期间把用户的新操作跳过。 */
export function withCascadeWrite<T>(task: () => T): T {
  cascadeWriteDepth += 1;
  try {
    return task();
  } finally {
    cascadeWriteDepth -= 1;
  }
}

/** 字段、配置变化或组件卸载后，进行中的结果不能再写回。 */
export function retireCascadeTask(widgetId: string): void {
  tasks.delete(widgetId);
}

export function registerCascadeProbe(widgetId: string, probe: CascadeProbe): () => void {
  probes.set(widgetId, probe);
  return () => {
    if (probes.get(widgetId) !== probe) return;
    probes.delete(widgetId);
    retireCascadeTask(widgetId);
  };
}

export function resetCascadeSelectionState(): void {
  probes.clear();
  tasks.clear();
  cascadeWriteDepth = 0;
  running = Promise.resolve();
}

export function flushCascadeRecheck(): Promise<void> {
  return running;
}

function queueCascadeWave(widgets: readonly DashboardWidget[], order: readonly string[]): void {
  if (!order.length) return;
  const wave = order.map((widgetId) => {
    nextTaskToken += 1;
    const token = nextTaskToken;
    tasks.set(widgetId, {
      token,
      status: 'queued',
      scopeIds: ancestorScope(widgets, widgetId),
    });
    return { widgetId, token };
  });
  running = running.catch(() => undefined).then(() => runCascadeWave(wave, 0));
}

/** 上级运算符或值变化后，作废依赖它的旧任务，并按当前条件重排下级复核。 */
export function scheduleCascadeRecheck(input: {
  widgets: DashboardWidget[];
  originId: string;
  previous: { operator: string; values: readonly string[] };
  next: { operator: string; values: readonly string[] };
}): void {
  const change = classifyParentRangeChange({
    previousOperator: input.previous.operator,
    nextOperator: input.next.operator,
    previousValues: input.previous.values,
    nextValues: input.next.values,
  });
  if (change === 'unchanged') return;
  cancelTasksScopedTo(input.originId);
  queueCascadeWave(input.widgets, cascadeRecheckOrder(input.widgets, input.originId, change));
}

function taskStillCurrent(step: CascadeWaveStep): boolean {
  return tasks.get(step.widgetId)?.token === step.token;
}

/** 父级复核结束后再处理直接下级。某一步失效只跳过该步，其余步骤各自核对任务号。 */
async function runCascadeWave(wave: readonly CascadeWaveStep[], index: number): Promise<void> {
  const step = wave[index];
  if (!step) return;
  const task = tasks.get(step.widgetId);
  if (!task || task.token !== step.token) {
    await runCascadeWave(wave, index + 1);
    return;
  }
  task.status = 'running';
  const probe = probes.get(step.widgetId);
  if (probe) {
    try {
      await probe({ isCurrent: () => taskStillCurrent(step) });
    } catch {
      // 某一级校验失败时保留该级已选值，并继续处理更下级。
    }
  }
  await runCascadeWave(wave, index + 1);
}

export function commitDashboardFilterChange(
  widgets: DashboardWidget[],
  state: DashboardFilterState,
  change: DashboardFilterChange,
): void {
  const widget = widgets.find(
    (item) => item.widgetId === change.widgetId && item.widgetType === 'filter',
  );
  const previous = widget ? readFilterRuntime(widget, state) : null;
  const previousValues = previous ? [...previous.values] : [];
  const previousOperator = previous?.operator ?? '';
  updateFilterRuntime(widgets, state, change);
  if (!widget || !previous || isCascadeWrite()) return;
  scheduleCascadeRecheck({
    widgets,
    originId: change.widgetId,
    previous: { operator: previousOperator, values: previousValues },
    next: {
      operator: normalizeFilterOperator(change.operator, filterKind(widget)),
      values: change.values,
    },
  });
}
