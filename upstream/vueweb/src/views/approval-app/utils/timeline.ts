/**
 * 审批轨迹：待办详情、发起详情、抄送详情共用一份。
 *
 * 各页各写一套的时候，退回在一处显示成「已拒绝」、在另一处带着 rollback 这样的英文动作名，
 * 同一条流程在不同页面读出来的说法对不上。
 */

import type { Component } from 'vue';
import {
  Check,
  CirclePlus,
  Close,
  MagicStick,
  MoreFilled,
  Promotion,
  Refresh,
  RefreshLeft,
  Remove,
  Switch,
} from '@element-plus/icons-vue';
import type {
  ApprovalAddSignRecord,
  ApprovalRuntimeInstance,
  ApprovalRuntimeTask,
} from '@/service/api/approval-runtime';
import { formatPlatformUserName } from '@/service/api/org-user-names';
import { formatApprovalDateTime } from './datetime';
import { signLabel } from './sign-mode';
import { readNodeKind as jdy2ReadNodeKind } from '@/jdy2/approval/node-kind'; // jdy2-r4: timeline import

export type ApprovalTimelineTone = 'start' | 'ok' | 'bad' | 'warn';

export interface ApprovalTimelineItem {
  text: string;
  time: string;
  tone: ApprovalTimelineTone;
  /** 节点上的图标；退回、转交、加签同为橙色，光看色调分不出是哪一种 */
  icon: Component;
  /** 操作时填写的意见 */
  comment?: string;
  /** 操作时手写签名的 OSS 文件 id */
  signatureFileId?: number;
}

/** 动作的中文说法、色调与图标；退回、重新提交都不是拒绝，别混成一种 */
const ACTION_VIEW: Record<string, { label: string; tone: ApprovalTimelineTone; icon: Component }> =
  {
    approve: { label: '审批通过', tone: 'ok', icon: Check },
    jdy2_confirm: { label: '已确认收到', tone: 'ok', icon: Check }, // jdy2-r4: timeline labels
    jdy2_handled: { label: '已办完提交', tone: 'ok', icon: Check },
    // 单独一格：这一步没有人点过，图标要一眼看得出是系统给的
    auto_approve: { label: '自动通过', tone: 'ok', icon: MagicStick },
    reject: { label: '已拒绝', tone: 'bad', icon: Close },
    rollback: { label: '已退回', tone: 'warn', icon: RefreshLeft },
    resubmit: { label: '重新提交', tone: 'start', icon: Refresh },
    transfer: { label: '已转交', tone: 'warn', icon: Switch },
  };

/** 排序用：同一条轨迹里既有已办时刻也有加签时刻，得按真实时间穿插 */
type TimedItem = ApprovalTimelineItem & { at: string };

type NameOf = (id?: number | null) => string;

function nodeOf(task: ApprovalRuntimeTask): string {
  return task.node_name || task.node_id;
}

/** 空意见、空签名不带出来，免得轨迹上多一行空白 */
function remarkOf(comment: string | null | undefined, signatureFileId: number | null | undefined) {
  const text = (comment || '').trim();
  return {
    ...(text ? { comment: text } : {}),
    ...(signatureFileId && signatureFileId > 0 ? { signatureFileId } : {}),
  };
}

/**
 * 「谁在什么时候请了谁」。
 *
 * 加签本身没有对应的已办任务——发起加签的人手上那条待办还挂着。不补这一条，
 * 加签人会在轨迹里凭空冒出来，看不出是谁请他来的、请的是前加签还是后加签。
 *
 * 按加签操作记录出条目：加签时写的意见和签名只在那里，一次加几个人也只算一步。
 */
function addSignEntries(
  records: ApprovalAddSignRecord[],
  tasks: ApprovalRuntimeTask[],
  name: NameOf,
): TimedItem[] {
  const byId = new Map(tasks.map((task) => [task.id, task]));

  return records.map((record) => {
    const host = byId.get(record.task_id);
    const invited = record.to_user_ids.map((id) => name(id)).join('、');
    return {
      text: `${name(record.actor_id)} / ${host ? nodeOf(host) : record.node_id} / ${signLabel(
        String(record.mode || ''),
      )}给 ${invited}`,
      time: formatApprovalDateTime(record.created_at),
      at: record.created_at || '',
      tone: 'warn' as const,
      icon: CirclePlus,
      ...remarkOf(record.comment, record.signature_file_id),
    };
  });
}

/** 后端还没下发加签操作记录时，只能从加签人的任务反推出「谁请了谁」 */
function addSignEntriesFromTasks(tasks: ApprovalRuntimeTask[], name: NameOf): TimedItem[] {
  const byId = new Map(tasks.map((task) => [task.id, task]));

  return tasks
    .filter((task) => Boolean(task.sign_mode))
    .map((task) => {
      const host = task.parent_task_id ? byId.get(task.parent_task_id) : undefined;
      return {
        text: `${name(host?.assignee_id)} / ${nodeOf(task)} / ${signLabel(
          String(task.sign_mode),
        )}给 ${name(task.assignee_id)}`,
        time: formatApprovalDateTime(task.created_at),
        at: task.created_at || '',
        tone: 'warn' as const,
        icon: CirclePlus,
      };
    });
}

/** 光有动作名说不清的两种：转交要交代去向，自动通过要交代凭的哪条规则 */
function detailedLabel(task: ApprovalRuntimeTask, label: string, name: NameOf): string {
  // 只写「已转交」的话，接手的人得等他处理完才在轨迹上出现
  if (task.action === 'transfer' && task.transferred_to) {
    return `${label}给 ${name(task.transferred_to)}`;
  }
  // 不写理由，看起来就像这个人自己批的
  if (task.action === 'auto_approve' && task.comment) {
    return `${label}（${task.comment}）`;
  }
  return label;
}

function handledEntries(tasks: ApprovalRuntimeTask[], name: NameOf): TimedItem[] {
  return tasks
    .filter((task) => task.status === 'done' && Boolean(task.action))
    .map((task) => {
      const action = String(task.action);
      // 认不出的动作原样带出来，总比吞掉一条轨迹强
      const view = ACTION_VIEW[action] || {
        label: action,
        tone: 'warn' as const,
        icon: MoreFilled,
      };
      const label = detailedLabel(task, view.label, name);
      // 加签人处理时标一下身份，否则读者会以为节点上本来就配了这个人
      const who = task.sign_mode
        ? `${name(task.assignee_id)}（${signLabel(String(task.sign_mode))}）`
        : name(task.assignee_id);

      return {
        text: `${who} / ${nodeOf(task)} / ${label}`,
        time: formatApprovalDateTime(task.completed_at),
        at: task.completed_at || '',
        tone: view.tone,
        icon: view.icon,
        // 自动通过的「意见」是系统写的理由，已经拼进动作说法里了
        ...remarkOf(action === 'auto_approve' ? null : task.comment, task.signature_file_id),
      };
    });
}

export function buildApprovalTimeline(
  instance: ApprovalRuntimeInstance | null,
  userNameMap: Map<number, string>,
): ApprovalTimelineItem[] {
  const items: ApprovalTimelineItem[] = [
    {
      text: `${formatPlatformUserName(userNameMap, instance?.initiator_id)} / 发起提交 / 发起流程`,
      time: formatApprovalDateTime(instance?.started_at),
      tone: 'start',
      icon: Promotion,
    },
  ];

  // jdy2-r4: timeline kinds —— 告知确认 / 下发办理节点上的「同意」说成「已确认收到」「已办完提交」
  const tasks = (instance?.tasks || []).map((t) => {
    if (t.action !== 'approve') return t;
    const kind = jdy2ReadNodeKind(instance?.flow_snapshot, t.node_id);
    if (kind === 'notify') return { ...t, action: 'jdy2_confirm' };
    if (kind === 'handle') return { ...t, action: 'jdy2_handled' };
    return t;
  });
  const name: NameOf = (id) => formatPlatformUserName(userNameMap, id ?? undefined);

  const addSigns = Array.isArray(instance?.add_signs)
    ? addSignEntries(instance.add_signs, tasks, name)
    : addSignEntriesFromTasks(tasks, name);
  const middle = [...addSigns, ...handledEntries(tasks, name)].sort((a, b) =>
    a.at.localeCompare(b.at),
  );
  for (const { at: _at, ...item } of middle) items.push(item);

  // 撤回没有对应的已办任务——操作人是发起人，他不站在任何节点上，
  // 轨迹里不补这一条就会停在撤回前的最后一次审批，看不出单子是怎么结束的
  if (instance?.status === 'revoked') {
    items.push({
      text: `${formatPlatformUserName(userNameMap, instance.initiator_id)} / 发起人撤回 / 已撤回`,
      time: formatApprovalDateTime(instance.ended_at),
      tone: 'warn',
      icon: Remove,
    });
  }

  return items;
}

/**
 * 「我这一条任务的结果」的说法；已办列表和只读详情共用。
 *
 * 和轨迹里的措辞不同——那里在讲流程走到哪一步，这里在讲我给了什么答复。但认的是同一批
 * 动作值，各页各写一套 if 的话，新增一种动作就会有地方漏掉、显示成一个横杠。
 */
export function approvalResultLabel(action: string | null | undefined): string {
  if (action === 'approve') return '已同意';
  if (action === 'auto_approve') return '自动通过';
  if (action === 'reject') return '已拒绝';
  return '-';
}

/** ElTimelineItem 的 type */
export function approvalTimelineItemType(
  tone: ApprovalTimelineTone,
): 'primary' | 'success' | 'danger' | 'warning' {
  if (tone === 'ok') return 'success';
  if (tone === 'bad') return 'danger';
  if (tone === 'warn') return 'warning';
  return 'primary';
}
