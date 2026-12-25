import { ElMessage, ElMessageBox } from 'element-plus';
import { resolveSellerError } from '@/components/market-seller';
import { submitProductVersion } from '@/service/api/market-admin';
import { governErrorText } from './govern-error';

/** 没有安装包的商品：审核只看资料和价格，不用先打包 */
export const PACKAGELESS = ['BUNDLE', 'SERVICE'];

let busy = false;
/** 提交审核（没有安装包的商品）。返回 true = 已提交 */
export async function submitPackageless(p: { id: number; title: string }): Promise<boolean> {
  if (busy) return false;
  busy = true;
  try {
    await ElMessageBox.confirm('提交后由另一位同事审核，自己提交的自己不能通过。审核通过后还要点「上架」，客户才看得到。', `把「${p.title}」提交审核？`, {
      confirmButtonText: '提交审核',
      cancelButtonText: '再看看',
      type: 'warning',
    });
  } catch {
    busy = false;
    return false;
  }
  try {
    await submitProductVersion(p.id);
    ElMessage.success('已提交审核，请通知另一位平台人员');
    return true;
  } catch (e) {
    const text = governErrorText(e, '提交审核失败');
    const errors = resolveSellerError(e)?.data?.errors;
    const more = errors && typeof errors === 'object' ? [...new Set(Object.values(errors).flat().map(String))].filter((x) => !text.includes(x)) : [];
    ElMessageBox.alert([text, ...more].join('；'), '没有提交成功', { type: 'error' }).catch(() => {});
    return false;
  } finally {
    busy = false;
  }
}
