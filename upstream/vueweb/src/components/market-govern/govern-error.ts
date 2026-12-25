import { ElMessage } from 'element-plus';
import { handleSellerError, resolveSellerError, sellerErrorText } from '@/components/market-seller';
import { GOVERN_CODES, errorLines, permText } from './govern-dict';

const CJK = /[\u4e00-\u9fff]/;

/** 后端给了中文说明就用它（里面有是谁发起的、几时过期），没有就用契约里的话 */
export function governErrorText(e: unknown, fallback = '操作失败，请稍后重试'): string {
  const p = resolveSellerError(e);
  if (p?.code === 'OPS_FORBIDDEN') return permText(p.data?.perm);
  if (p && GOVERN_CODES[p.code]) return p.message && CJK.test(p.message) ? p.message : GOVERN_CODES[p.code];
  const lines = p?.status === 422 ? errorLines(p.data?.errors) : [];
  return lines.length > 1 ? lines.join('；') : sellerErrorText(e, fallback);
}

export function governError(e: unknown, fallback?: string): string {
  const p = resolveSellerError(e);
  if (p && (GOVERN_CODES[p.code] || (p.status === 422 && errorLines(p.data?.errors).length > 1))) ElMessage.error(governErrorText(e, fallback));
  else handleSellerError(e, fallback);
  return p?.code ?? '';
}
