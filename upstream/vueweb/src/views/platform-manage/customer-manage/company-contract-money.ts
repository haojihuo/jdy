export const CONTRACT_AMOUNT_MIN_MESSAGE = '\u5408\u540C\u91D1\u989D\u4E0D\u80FD\u5C0F\u4E8E 0';
export const PAYMENT_AMOUNT_MIN_MESSAGE = '\u4ED8\u6B3E\u91D1\u989D\u4E0D\u80FD\u5C0F\u4E8E 0';

export function negativeContractMoneyMessage(field: 'contract_amount' | 'payment_amount'): string {
  return field === 'contract_amount' ? CONTRACT_AMOUNT_MIN_MESSAGE : PAYMENT_AMOUNT_MIN_MESSAGE;
}

/** 0 and empty are allowed. A negative contract amount is reported before payment amount. */
export function firstNegativeContractMoneyMessage(amounts: {
  contract_amount: number | null;
  payment_amount: number | null;
}): string | null {
  if (typeof amounts.contract_amount === 'number' && amounts.contract_amount < 0) {
    return CONTRACT_AMOUNT_MIN_MESSAGE;
  }
  if (typeof amounts.payment_amount === 'number' && amounts.payment_amount < 0) {
    return PAYMENT_AMOUNT_MIN_MESSAGE;
  }
  return null;
}
