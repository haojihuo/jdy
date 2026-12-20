import type { MessageItem } from '../types/message';
import { parsePlatformPushTargetCompanies } from './platform-sendtype';

function pickScopeText(value: unknown): string {
  if (typeof value === 'string') return value.trim();
  if (typeof value === 'number' && Number.isFinite(value)) return String(value);
  return '';
}

function nestedTaskRows(raw: Record<string, unknown>): Record<string, unknown>[] {
  return [raw.taskmessage, raw.taskMessage, raw.task, raw.message].filter(
    (item): item is Record<string, unknown> =>
      Boolean(item) && typeof item === 'object' && !Array.isArray(item),
  );
}

function pickScopeField(raw: Record<string, unknown>, keys: string[]): string {
  for (const key of keys) {
    const own = pickScopeText(raw[key]);
    if (own) return own;
  }
  for (const nested of nestedTaskRows(raw)) {
    for (const key of keys) {
      const value = pickScopeText(nested[key]);
      if (value) return value;
    }
  }
  return '';
}

export function parsePlatformPushScopeFromRow(raw: Record<string, unknown>): {
  allCompanies: boolean;
  companyIds: string[];
} {
  return parsePlatformPushTargetCompanies({
    sendcompany: pickScopeField(raw, ['sendcompany', 'sendCompany']),
    sendcompanyids: pickScopeField(raw, [
      'sendcompanyids',
      'sendCompanyIds',
      'enterpriseIds',
      'enterprise_ids',
    ]),
    sendtype: pickScopeField(raw, ['sendtype', 'sendType']),
  });
}

export function applyPlatformPushScope(
  message: MessageItem,
  scope: { allCompanies: boolean; companyIds: string[] },
  overwrite = false,
): MessageItem {
  if (
    !overwrite &&
    (message.targetAllCompanies || (message.targetCompanyIds && message.targetCompanyIds.length))
  ) {
    return message;
  }
  if (scope.allCompanies) {
    return {
      ...message,
      platformPushScopeRequired: true,
      targetAllCompanies: true,
      targetCompanyIds: undefined,
    };
  }
  if (scope.companyIds.length) {
    return {
      ...message,
      platformPushScopeRequired: true,
      targetAllCompanies: false,
      targetCompanyIds: scope.companyIds,
    };
  }
  if (overwrite) {
    return {
      ...message,
      platformPushScopeRequired: true,
      targetAllCompanies: undefined,
      targetCompanyIds: undefined,
    };
  }
  return message;
}

/** 原始平台推送即使缺目标字段，也不能默认为跨企业广播。 */
export function requiresPlatformPushScope(
  raw: Record<string, unknown>,
  origin: MessageItem['origin'],
): boolean {
  if (origin !== 'platform') return false;
  const types = pickScopeText(raw.types ?? raw.type ?? raw.msgtype).toLowerCase();
  if (types === 'auto' || types === 'package_expiry' || types === 'package_grace') return false;
  const autoType = pickScopeText(raw.autotypes ?? raw.autoTypes ?? raw.autotype).toLowerCase();
  if (autoType === 'package_expiry' || autoType === 'package_grace') return false;
  const title = pickScopeText(raw.title);
  if (title === '套餐到期提醒' || title === '套餐宽限提醒') return false;
  // 平台来源的非自动消息若缺少 types/sendcompany，也不能凭空认作广播。
  return true;
}

/** undefined 表示非平台定向推送，交由原有企业消息/套餐规则判断。 */
export function matchesPlatformPushScope(
  message: MessageItem,
  companyCid: string | undefined,
): boolean | undefined {
  if (message.targetAllCompanies) return true;
  if (message.targetCompanyIds?.length) {
    return Boolean(companyCid && message.targetCompanyIds.includes(companyCid));
  }
  if (message.platformPushScopeRequired) {
    const targetCid = String(message.recordCid || '').trim();
    if (targetCid && targetCid !== '0') return companyCid === targetCid;
    return false;
  }
  return undefined;
}
