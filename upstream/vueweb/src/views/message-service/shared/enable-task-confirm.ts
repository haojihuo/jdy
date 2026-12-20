/**
 * 列表「启用」确认文案（平台 / 企业共用）。
 * 创建弹窗改为只创建（停用）后：定时靠列表启用；「当前分钟」靠创建时 pushmessage。
 * 此处挡住「已即时发出又启用」导致的同分钟双发，以及已过点误启用。
 */
import { isFixedSendTimeImmediate, isSendTimeInPast } from './send-time';

export interface EnableTaskConfirmInput {
  title: string;
  repeatCycle?: string;
  fixedSendTime?: string;
  sendTime?: string;
  readCount?: number;
  taskStatus?: string;
  /** 重复任务从停用再启用 */
  recurringDisabled?: boolean;
  /** 企业 B/C 等无固定发送时刻的任务，跳过一次性时间守卫 */
  skipOneShotTimeGuard?: boolean;
}

export interface EnableTaskConfirmBox {
  title: string;
  message: string;
  confirmButtonText: string;
  type: 'warning' | 'info';
}

function isOneShot(repeatCycle?: string): boolean {
  return !repeatCycle || repeatCycle === '不重复';
}

export function buildEnableTaskConfirm(input: EnableTaskConfirmInput): EnableTaskConfirmBox {
  const time = input.fixedSendTime || input.sendTime || '';
  const oneShot = !input.skipOneShotTimeGuard && isOneShot(input.repeatCycle);
  const past = oneShot && Boolean(time) && isSendTimeInPast(time);
  const immediate = oneShot && Boolean(time) && isFixedSendTimeImmediate(time);
  const hasEvidence =
    input.taskStatus === 'sent' || (input.readCount !== undefined && input.readCount > 0);

  if (oneShot && hasEvidence && (past || immediate)) {
    return {
      title: '可能重复发送',
      message: `「${input.title}」已有发出迹象。此时启用会挂上定时，若仍在设定分钟内可能再发一次。建议不要启用，或「复用」新建。仍要启用吗？`,
      confirmButtonText: '仍要启用',
      type: 'warning',
    };
  }

  if (immediate) {
    return {
      title: '当前分钟启用',
      message: `「${input.title}」发送时间是当前分钟。启用后会挂上本分钟定时；若创建时已即时发出过，可能双发。若还没发出，启用后由定时发送。仍要启用吗？`,
      confirmButtonText: '仍要启用',
      type: 'warning',
    };
  }

  if (past) {
    return {
      title: '发送时间已过',
      message: `「${input.title}」的固定发送时间已过，且现网不能改这条任务的时间。启用后通常也不会再触发；请「复用」新建并选未来时间。仍要启用吗？`,
      confirmButtonText: '仍要启用',
      type: 'warning',
    };
  }

  if (input.recurringDisabled) {
    return {
      title: '启用任务',
      message: `确认启用「${input.title}」吗？将从下一触发时间继续发送，停用期间错过的批次不会补发。`,
      confirmButtonText: '启用',
      type: 'info',
    };
  }

  return {
    title: '启用任务',
    message: `确认启用「${input.title}」吗？启用后才会按设定时间发送。`,
    confirmButtonText: '启用',
    type: 'info',
  };
}
