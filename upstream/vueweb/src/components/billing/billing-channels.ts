import type { PayMethodOption } from './billing-format';

export interface ChannelOption extends PayMethodOption {
  code: 'BANK_TRANSFER' | 'WECHAT_PAY' | 'ALIPAY' | 'HUIFU';
}

/**
 * 充值渠道（契约 D9、product/32 C1）：只返回平台已经填好并测试通过的，没开通的不显示。
 * 目录接口没带 channels（旧后端 / 没取到）时返回空，页面显示「暂时没有可用的付款方式」。
 */
export function resolveChannels(fromCatalog?: Api.Billing.ChannelInfo[] | null): ChannelOption[] {
  const all: Omit<ChannelOption, 'enabled'>[] = [
    { code: 'BANK_TRANSFER', name: '对公转账', desc: '企业账户转账，上传回单后平台审核入账' },
    { code: 'WECHAT_PAY', name: '微信支付', desc: '微信扫码付款，付完自动到账' },
    { code: 'ALIPAY', name: '支付宝', desc: '支付宝扫码付款，付完自动到账' },
    { code: 'HUIFU', name: '扫码支付（微信/支付宝/云闪付）', desc: '一个码，用微信、支付宝或云闪付扫码都能付，付完自动到账' },
  ];
  return all
    .filter((c) => fromCatalog?.some((x) => String(x.code).toUpperCase() === c.code && Boolean(x.enabled)))
    .map((c) => ({ ...c, enabled: true }));
}

/** 一种付款方式都没有时给客户看的话 */
export const NO_CHANNEL_TEXT = '平台暂时没有开通在线充值，请联系平台客服办理。';
