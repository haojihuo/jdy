import { h } from 'vue';
import { ElMessageBox } from 'element-plus';
import { isOpsStepUpError, opsVerifyHeaders } from '@/service/api/ops';

/** 用户自己关掉了验证框：不是出错，不提示 */
export const isCancelled = (e: unknown) => (e as Error | null)?.message === 'cancelled';

/**
 * 同意前确认是本人。沿用平台现有的二次验证（service/api/ops.ts），这里只把话说得明白些。
 * 每次都重新输入，不沿用之前验证过的：点一次同意，验证一次。
 */
export async function verifyMyself(title: string): Promise<Record<string, string>> {
  const r = await ElMessageBox.prompt(
    h('div', { style: 'line-height:1.7' }, [
      h('div', `要执行的是：${title}`),
      h('div', '打开手机上的身份验证器，输入现在显示的 6 位数字。每组数字只能用一次，刚用过就等它换成下一组。'),
    ]),
    '确认是你本人',
    {
      inputPattern: /^\d{6}$/,
      inputErrorMessage: '请输入 6 位数字',
      inputPlaceholder: '6 位数字',
      confirmButtonText: '验证并同意',
      cancelButtonText: '先不做',
      closeOnClickModal: false,
    },
  ).catch(() => null);
  if (!r) throw new Error('cancelled');
  return opsVerifyHeaders(r.value);
}

/** 先按卡片说的来；服务端仍要求验证时补一次，不会反复弹 */
export async function withIdentity<T>(
  needed: boolean,
  title: string,
  run: (headers: Record<string, string>) => Promise<T>,
): Promise<T> {
  if (needed) return run(await verifyMyself(title));
  try {
    return await run({});
  } catch (e) {
    if (!isOpsStepUpError(e)) throw e;
    return run(await verifyMyself(title));
  }
}
