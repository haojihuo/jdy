/** 即时发送接口的逐渠道结果；服务号 pending 是已受理、等待异步回执。 */
export interface CompanyPushChannelState {
  inbox?: 'success' | 'failed' | 'skipped';
  weixin?: 'pending' | 'sent' | 'failed' | 'partial' | 'skipped';
}

function asObject(value: unknown): Record<string, unknown> | null {
  return value && typeof value === 'object' && !Array.isArray(value)
    ? (value as Record<string, unknown>)
    : null;
}

export function pickCompanyPushChannelState(raw: unknown): CompanyPushChannelState | null {
  const payload = asObject(raw);
  if (!payload) return null;
  const nested = asObject(payload.data);
  const channelState = asObject(payload.channel_state) || asObject(nested?.channel_state);
  const weixinDetail = asObject(payload.weixin) || asObject(nested?.weixin);
  const inboxValue = channelState?.inbox;
  const weixinValue = channelState?.weixin ?? weixinDetail?.state;
  const inbox =
    inboxValue === 'success' || inboxValue === 'failed' || inboxValue === 'skipped'
      ? inboxValue
      : undefined;
  const weixin =
    weixinValue === 'pending' ||
    weixinValue === 'sent' ||
    weixinValue === 'failed' ||
    weixinValue === 'partial' ||
    weixinValue === 'skipped'
      ? weixinValue
      : undefined;
  return inbox || weixin ? { inbox, weixin } : null;
}
