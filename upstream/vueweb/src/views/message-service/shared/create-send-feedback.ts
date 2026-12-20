/**
 * 创建 / 即时发送提示：短句，不数人数/企业数。
 */
import type { CompanyPushChannelState } from './company-push-channel-state';

function formatChannelResult(options: {
  channelStates?: CompanyPushChannelState[];
  inboxRequested?: boolean;
}): { type: 'success' | 'warning'; message: string } | null {
  const { channelStates, inboxRequested } = options;
  if (!channelStates?.length) return null;
  const inbox = channelStates.map((state) => state.inbox);
  const weixin = channelStates.map((state) => state.weixin);
  if (weixin.some((state) => !state) || (inboxRequested && inbox.some((state) => !state))) {
    return null;
  }

  const parts: string[] = [];
  let allSucceeded = true;
  if (inboxRequested) {
    if (inbox.every((state) => state === 'success')) parts.push('站内信已发送');
    else {
      allSucceeded = false;
      if (inbox.every((state) => state === 'failed')) parts.push('站内信发送失败');
      else if (inbox.every((state) => state === 'skipped')) parts.push('站内信未发送');
      else parts.push('站内信部分未发出');
    }
  }
  if (weixin.every((state) => state === 'sent')) parts.push('服务号已发送');
  else if (weixin.every((state) => state === 'pending')) {
    // 接口已受理，但微信最终结果仍需回执；这是正常异步状态，不弹失败色提示。
    parts.push('服务号已受理，待回执');
  } else {
    allSucceeded = false;
    if (weixin.every((state) => state === 'failed')) parts.push('服务号发送失败');
    else if (weixin.every((state) => state === 'skipped')) parts.push('服务号未发送');
    else if (weixin.every((state) => state === 'partial')) parts.push('服务号部分失败');
    else if (weixin.every((state) => state === 'sent' || state === 'pending')) {
      parts.push('服务号部分待回执');
    } else parts.push('服务号结果不一致');
  }
  return {
    type: allSucceeded ? 'success' : 'warning',
    message: `${parts.join('；')}，详情可查`,
  };
}

export function formatCreateSendSuccessMessage(options: {
  enabled?: boolean;
  /** 用户点了「此刻 / 创建并发送」 */
  wantImmediate?: boolean;
  immediate?: {
    sent: number;
    failed: number;
    channelStates?: Array<CompanyPushChannelState | null>;
  };
  /** 推送仍在后台进行（UI 已超时关转圈） */
  immediatePending?: boolean;
  /** 服务号结果异步产生；请求受理不代表微信已发送成功。 */
  serviceAccountRequested?: boolean;
  inboxRequested?: boolean;
  /** 仅发送记录接口核实后的结果可用于明确提示；即时接口 channel_state 不是终态。 */
  verifiedChannelStates?: CompanyPushChannelState[];
  /** @deprecated 保留入参兼容，文案不再区分人/企业 */
  audience?: 'person' | 'enterprise';
}): { type: 'success' | 'warning'; message: string } {
  const { immediate, wantImmediate, immediatePending, serviceAccountRequested } = options;

  if (options.verifiedChannelStates?.length) {
    if (!serviceAccountRequested && options.inboxRequested) {
      const inbox = options.verifiedChannelStates.map((state) => state.inbox);
      if (inbox.every((state) => state === 'success')) {
        return { type: 'success', message: '站内信已发送，详情可查' };
      }
      return {
        type: 'warning',
        message: inbox.every((state) => state === 'failed')
          ? '站内信发送失败，详情可查'
          : '站内信部分未发出，详情可查',
      };
    }
    const verified = formatChannelResult({
      channelStates: options.verifiedChannelStates,
      inboxRequested: options.inboxRequested,
    });
    if (verified) return verified;
  }

  if (immediatePending) {
    return { type: 'warning', message: '发送结果待确认，请在详情核对，暂勿重发' };
  }

  if (immediate && immediate.sent > 0 && immediate.failed === 0) {
    return {
      type: 'success',
      message: serviceAccountRequested ? '发送请求已完成，服务号结果请在详情查看' : '发送成功',
    };
  }

  if (immediate && immediate.sent > 0 && immediate.failed > 0) {
    return {
      type: 'warning',
      message: '部分发送结果待确认，请在详情核对，暂勿重发',
    };
  }

  if (immediate && (immediate.failed > 0 || immediate.sent <= 0)) {
    return { type: 'warning', message: '发送结果待确认，请在详情核对，暂勿重发' };
  }

  // 选了此刻但没跑成即时推送：绝不能说「请启用」（过点启用也不会补发）
  if (wantImmediate) {
    return { type: 'warning', message: '任务已创建，但未确认发出；请先查看详情，勿直接启用或重发' };
  }

  return { type: 'success', message: '创建成功，请启用' };
}
