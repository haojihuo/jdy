import { computed, ref } from 'vue';
import { describe, expect, it, vi } from 'vitest';
import { useFormRules } from './form';

const messages = vi.hoisted(() => ({
  mismatch: '\u4E24\u6B21\u8F93\u5165\u5BC6\u7801\u4E0D\u4E00\u81F4',
  required: '\u8BF7\u8F93\u5165\u786E\u8BA4\u5BC6\u7801',
}));

vi.mock('@/locales', () => ({
  $t: (key: string) => {
    if (key === 'form.confirmPwd.required') return messages.required;
    if (key === 'form.confirmPwd.invalid') return messages.mismatch;
    return key;
  },
}));

type ConfirmValidator = (rule: { message?: string }, value: string) => Promise<void>;

function confirmRules(password: string | ReturnType<typeof computed<string>>) {
  const { createConfirmPwdRule } = useFormRules();
  return createConfirmPwdRule(password);
}

describe('createConfirmPwdRule', () => {
  it('accepts a matching confirmation', async () => {
    const rules = confirmRules('Abc123456');
    const validator = rules[1].asyncValidator as ConfirmValidator;

    await expect(validator({ message: rules[1].message }, 'Abc123456')).resolves.toBeUndefined();
  });

  it('rejects a different confirmation', async () => {
    const rules = confirmRules('Abc123456');
    const validator = rules[1].asyncValidator as ConfirmValidator;

    await expect(validator({ message: String(rules[1].message) }, 'Abc123457')).rejects.toBe(
      messages.mismatch,
    );
  });

  it('leaves an empty confirmation to the required rule', async () => {
    const rules = confirmRules('Abc123456');
    const validator = rules[1].asyncValidator as ConfirmValidator;

    expect(rules[0].required).toBe(true);
    expect(rules[0].message).toBe(messages.required);
    await expect(validator({ message: String(rules[1].message) }, '')).resolves.toBeUndefined();
  });

  it('fails after the original password changes', async () => {
    const password = ref('Abc123456');
    const rules = confirmRules(computed(() => password.value));
    const validator = rules[1].asyncValidator as ConfirmValidator;
    const rule = { message: String(rules[1].message) };

    await expect(validator(rule, 'Abc123456')).resolves.toBeUndefined();
    password.value = 'Abc123457';
    await expect(validator(rule, 'Abc123456')).rejects.toBe(messages.mismatch);
  });
});
