import { resolveInboxCid } from './inbox-company-filter';

/** 平台消息也必须带当前企业 cid；不能再按无 cid 的全局列表补漏。 */
export function withInboxCompanyCid<T extends object>(
  params: T,
  companyCid?: string | number | null,
): T & { cid?: string } {
  const cid = resolveInboxCid(companyCid);
  return cid ? { ...params, cid } : params;
}
