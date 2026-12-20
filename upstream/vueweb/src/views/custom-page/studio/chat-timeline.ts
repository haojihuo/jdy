import type { AssistantEvent } from '@/service/api/custom-page';
import { beijingMs } from './use-studio';

/**
 * 把助手的事件排成对话里的一条一条：人说的话、助手说的话、「它在干什么」的过程、问题、方案、结果。
 * 连着的步骤（看表单、写代码、编译、截图、存版本）收成一组「过程」，免得刷屏；
 * 正在做的那一组是展开的，做完的收成一行（「做了 6 步，用了 3 分 20 秒」），点开还能看。
 */

type Of<T extends AssistantEvent['type']> = Extract<AssistantEvent, { type: T }>;

export type WorkRow =
  | { kind: 'step'; seq: number; event: Of<'step'> }
  | { kind: 'build'; seq: number; event: Of<'build'> }
  | { kind: 'version'; seq: number; event: Of<'version'> }
  | { kind: 'shot'; seq: number; event: Of<'screenshot'> };

export interface WorkGroup {
  kind: 'work';
  key: string;
  rows: WorkRow[];
  /** 这一组里还有没做完的步骤 */
  running: boolean;
  failed: number;
  /** 从第一步到最后一步隔了多少秒（做完的组才有意义） */
  seconds: number;
  summary: string;
}

export type TimelineItem =
  | { kind: 'user'; key: string; event: Of<'user_message'> }
  | { kind: 'text'; key: string; event: Of<'assistant_text'> }
  | WorkGroup
  | { kind: 'question'; key: string; event: Of<'question'> }
  | { kind: 'plan'; key: string; event: Of<'plan'> }
  | { kind: 'notice'; key: string; event: Of<'notice'> }
  | { kind: 'done'; key: string; event: Of<'done'> }
  | { kind: 'error'; key: string; event: Of<'error'>; last: boolean };

/** 这几样「步骤」只是下一条（问题 / 方案 / 结果）的前奏，顺利的时候不用单列一行 */
const QUIET_TOOLS = new Set(['ask_user', 'propose_plan', 'done']);
/** 慢的步骤：一般要一两分钟 */
const SLOW_TOOLS = new Set(['write_page', 'edit_page', 'screenshot']);

/** 取回来的截图（转成了本地图片地址）：同一张只取一次——对话重排、折叠再展开都会重新挂缩略图。最多留 8 张 */
export const shotCache = new Map<string, string>();

export function isSlowTool(tool: string): boolean {
  return SLOW_TOOLS.has(tool);
}

function closeGroup(group: WorkGroup, from: string, to: string) {
  const steps = group.rows.filter((row) => row.kind === 'step');
  const versions = group.rows.filter((row): row is Extract<WorkRow, { kind: 'version' }> => row.kind === 'version');
  const shots = group.rows.filter((row) => row.kind === 'shot').length;
  group.running = steps.some((row) => row.kind === 'step' && row.event.status === 'running');
  group.failed = steps.filter((row) => row.kind === 'step' && row.event.status === 'failed').length;
  const a = beijingMs(from);
  const b = beijingMs(to);
  group.seconds = a && b && b >= a ? Math.round((b - a) / 1000) : 0;
  const parts = [`做了 ${steps.length || group.rows.length} 步`];
  if (versions.length) parts.push(`存到第 ${versions[versions.length - 1].event.no} 版`);
  if (shots) parts.push(`看了 ${shots} 次截图`);
  if (group.failed) parts.push(`${group.failed} 步没成`);
  group.summary = parts.join('，');
}

/** 这个事件是不是「过程」里的一行；不是（或者不用单列）回 null */
function workRow(event: AssistantEvent): WorkRow | null {
  switch (event.type) {
    case 'step':
      return QUIET_TOOLS.has(event.tool) && event.status === 'ok' ? null : { kind: 'step', seq: event.seq, event };
    case 'build':
      // 编译通过的不单列（前面那一步「编译检查」自己会写「编译通过」）；没过的把问题列出来
      return !event.ok && event.errors?.length ? { kind: 'build', seq: event.seq, event } : null;
    case 'version':
      return { kind: 'version', seq: event.seq, event };
    case 'screenshot':
      return { kind: 'shot', seq: event.seq, event };
    default:
      return null;
  }
}

/** 单独成一条的事件（人话、助手的话、问题、方案、提示、结果） */
function plainItem(event: AssistantEvent): TimelineItem | null {
  const key = `e${event.seq}`;
  switch (event.type) {
    case 'user_message':
      return { kind: 'user', key, event };
    case 'assistant_text':
      return event.text || event.streaming ? { kind: 'text', key, event } : null;
    case 'question':
      return { kind: 'question', key, event };
    case 'plan':
      return { kind: 'plan', key, event };
    case 'notice':
      return { kind: 'notice', key, event };
    case 'done':
      return { kind: 'done', key, event };
    case 'error':
      return { kind: 'error', key, event, last: false };
    default:
      return null;
  }
}

export function buildTimeline(events: AssistantEvent[]): TimelineItem[] {
  const out: TimelineItem[] = [];
  let group: WorkGroup | null = null;
  let groupFrom = '';
  let groupTo = '';
  let lastError = -1;

  const flush = () => {
    if (!group) return;
    if (group.rows.length) {
      closeGroup(group, groupFrom, groupTo);
      out.push(group);
    }
    group = null;
  };
  const work = (row: WorkRow, at: string) => {
    if (!group) {
      group = { kind: 'work', key: `w${row.seq}`, rows: [], running: false, failed: 0, seconds: 0, summary: '' };
      groupFrom = at;
    }
    group.rows.push(row);
    groupTo = at;
  };

  for (const event of events) {
    const row = workRow(event);
    const item = row ? null : plainItem(event);
    if (row) work(row, event.at);
    if (item) {
      flush();
      if (item.kind === 'error') lastError = out.length;
      out.push(item);
    }
  }
  flush();

  // 「再试一次」只放在最后一条出错上，而且它后面没有新的人话（有的话说明已经接着聊了）
  if (lastError >= 0) {
    const later = out.slice(lastError + 1).some((item) => item.kind === 'user');
    const item = out[lastError];
    if (item.kind === 'error') item.last = !later;
  }
  return out;
}
