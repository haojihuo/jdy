/**
 * 退款审核时给财务看的话：钱去哪里、什么会被收回（RT3 N1）。
 * 两种退款完全不同：ORDER 是套餐 / 资源包订单，钱退到企业余额；PAYOUT 是把余额里的钱退回客户原来的付款方式。
 * 规则以 billing-service 的 OrderRefundService / FinanceService 为准，这里只负责说清楚。
 */
export interface RefundTextRow {
  kind?: 'ORDER' | 'PAYOUT';
  channel?: string | null;
  entitlement_action?: string | null;
  entitlement_note?: string | null;
}

/** 系统能自动退回去的渠道；其余（对公转账、后台入账）要财务线下打款 */
const ONLINE: Record<string, string> = { WECHAT_PAY: '微信支付', ALIPAY: '支付宝', HUIFU: '扫码支付' };

function entitlementText(row: RefundTextRow): string {
  const note = String(row.entitlement_note ?? '').replace(/^通过后/, '').trim();
  switch (row.entitlement_action) {
    case 'REVOKE':
      return `同时收回权益：${note || '这张订单开通的套餐或资源包'}，收回后不能恢复。`;
    case 'KEEP':
      return '只退差价，套餐和资源包不收回。';
    case 'GONE':
      return `${note || '没有可收回的权益'}。`;
    case 'MANUAL':
      return `系统不会自动收回权益，${note || '请先确认已人工处理'}。`;
    default:
      return '';
  }
}

export function refundConfirmText(row: RefundTextRow, company: string, amount: string): string {
  if (row.kind === 'ORDER') {
    return `通过后，${amount} 立即退到「${company}」的余额，不会退到银行卡、微信或支付宝。${entitlementText(row)}`;
  }
  const online = ONLINE[String(row.channel ?? '')];
  const way = online
    ? `原路退回客户付款用的${online}`
    : '系统不会自动打款，需要财务线下转回客户账户';
  return `通过后，${amount} 从「${company}」的余额里扣掉，${way}。已开通的套餐和资源包不受影响。`;
}

export function refundDoneText(row: RefundTextRow, amount: string): string {
  if (row.kind === 'ORDER') return `已通过，${amount} 已退到企业余额`;
  const online = ONLINE[String(row.channel ?? '')];
  return online ? `已通过，正在原路退回${online}` : `已通过，${amount} 已从余额扣掉，请财务线下转回客户账户`;
}
