import { describe, expect, it } from 'vitest';
import {
  CONTRACT_AMOUNT_MIN_MESSAGE,
  PAYMENT_AMOUNT_MIN_MESSAGE,
  firstNegativeContractMoneyMessage,
} from './company-contract-money';

describe('firstNegativeContractMoneyMessage', () => {
  it('allows empty and zero amounts', () => {
    expect(
      firstNegativeContractMoneyMessage({ contract_amount: null, payment_amount: null }),
    ).toBeNull();
    expect(firstNegativeContractMoneyMessage({ contract_amount: 0, payment_amount: 0 })).toBeNull();
    expect(
      firstNegativeContractMoneyMessage({ contract_amount: 14, payment_amount: 199 }),
    ).toBeNull();
  });

  it('rejects a negative contract amount', () => {
    expect(firstNegativeContractMoneyMessage({ contract_amount: -14, payment_amount: 10 })).toBe(
      CONTRACT_AMOUNT_MIN_MESSAGE,
    );
  });

  it('rejects a negative payment amount', () => {
    expect(firstNegativeContractMoneyMessage({ contract_amount: 14, payment_amount: -199 })).toBe(
      PAYMENT_AMOUNT_MIN_MESSAGE,
    );
  });
});
