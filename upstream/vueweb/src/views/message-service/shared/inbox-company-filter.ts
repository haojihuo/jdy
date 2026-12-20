import type { MessageItem } from '../types/message';
import { matchesPlatformPushScope } from './platform-push-scope';

export function resolveInboxCid(companyCid?: string | number | null): string | undefined {
  if (companyCid === undefined || companyCid === null) return undefined;
  const cidNum = Number(companyCid);
  return Number.isFinite(cidNum) && cidNum > 0 ? String(cidNum) : undefined;
}

/** 从收件箱原始行还原目标企业；平台库 cid=0 时继续读取 viewCid。 */
export function resolveInboxRecordCid(
  id: string,
  raw: Record<string, unknown>,
): string | undefined {
  for (const value of [
    raw.cid,
    raw.recordCid,
    raw.viewCid,
    raw.viewcid,
    raw.view_cid,
    raw.target_cid,
    raw.targetCid,
    raw.company_id,
    raw.companyId,
    raw.enterprise_id,
    raw.enterpriseId,
  ]) {
    let fromField = '';
    if (typeof value === 'string') fromField = value.trim();
    else if (typeof value === 'number' && Number.isFinite(value)) fromField = String(value);
    if (fromField && fromField !== '0') return fromField;
  }
  const m = /^(\d+)[_-]/.exec(id);
  return m?.[1] && m[1] !== '0' ? m[1] : undefined;
}

/** 套餐到期/宽限：一定有目标企业，不能当平台广播给所有公司看 */
export function isPackageAutoMessage(item: {
  title?: string;
  type?: string;
  content?: string;
}): boolean {
  const title = String(item.title || '').trim();
  if (title === '套餐到期提醒' || title === '套餐宽限提醒') return true;
  if (/套餐(到期|宽限)提醒/.test(title)) return true;
  const type = String(item.type || '').toLowerCase();
  if (type === 'package_expiry' || type === 'package_grace') return true;
  const content = String(item.content || '');
  return /套餐(即将到期|已进入宽限)/.test(content) && /【津点云平台】/.test(content);
}

function resolveTargetCompanyCid(item: { id: string; recordCid?: string }): string | undefined {
  const fromField = String(item.recordCid || '').trim();
  if (fromField && fromField !== '0') return fromField;
  const m = /^(\d+)[_-]/.exec(String(item.id || ''));
  if (m?.[1] && m[1] !== '0') return m[1];
  return undefined;
}

function looksLikePlatformOrigin(item: MessageItem): boolean {
  if (item.origin === 'platform') return true;
  const cid = String(item.recordCid ?? '').trim();
  if (cid === '0') return true;
  return String(item.source || '').includes('平台');
}

/**
 * 当前企业收件箱是否应展示该条。
 * - 套餐到期/宽限：只给「这条发送记录对应的企业」看。规则上的 sendcompany=all
 *   表示扫描所有客户是否到期/宽限，不是把这一封广播给所有公司。
 *   现网常落 cid=0 / id=`0_{recordid}`，解析不出目标企业时必须隐藏（防串公司）。
 * - 平台指定企业：即使 cid=0，也只在 sendcompanyids / 任务快照里的公司可见
 * - 平台全部企业广播可见；目标未知的普通平台推送不再猜成广播
 * - 企业消息：有明确归属且不等于当前企业则隐藏
 */
export function messageBelongsToCompanyInbox(
  item: MessageItem,
  companyCid: string | number | null | undefined,
): boolean {
  const current = resolveInboxCid(companyCid);
  const target = resolveTargetCompanyCid(item);
  if (isPackageAutoMessage(item)) {
    if (!current || !target) return false;
    return target === current;
  }

  const platformScopeMatch = matchesPlatformPushScope(item, current);
  if (platformScopeMatch !== undefined) return platformScopeMatch;
  if (!current) return true;

  if (looksLikePlatformOrigin(item)) {
    if (!target) return false;
    return target === current;
  }

  if (!target) return true;
  return target === current;
}
