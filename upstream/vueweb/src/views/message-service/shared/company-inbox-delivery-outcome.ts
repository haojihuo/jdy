import type { SendRecordItem } from '../api/send-record';

export type CompanyInboxDeliveryOutcome = 'success' | 'failed' | 'partial' | 'unknown';

export function getCompanyInboxRecordState(
  record: SendRecordItem,
): 'success' | 'failed' | undefined {
  if (String(record.isdel ?? '0') === '1' || !String(record.recordid ?? '').trim()) {
    return undefined;
  }
  const result = `${record.result || ''} ${record.error || ''}`.toLowerCase();
  return Number(record.status) === 2 || /失败|fail|error/.test(result) ? 'failed' : 'success';
}

/** 仅判断站内信记录；服务号的异步结果由独立字段展示。 */
export function summarizeCompanyInboxDelivery(
  records: SendRecordItem[],
  total?: number,
): CompanyInboxDeliveryOutcome | undefined {
  const inboxRecords = records.filter((record) => getCompanyInboxRecordState(record));
  if (!inboxRecords.length) return records.length || (total ?? 0) > 0 ? 'unknown' : undefined;
  // 接口若只返回部分行，不能断言整批都成功或都失败。
  if (total !== undefined && total > records.length) return 'unknown';
  const failedCount = inboxRecords.filter(
    (record) => getCompanyInboxRecordState(record) === 'failed',
  ).length;
  if (failedCount === 0) return 'success';
  return failedCount === inboxRecords.length ? 'failed' : 'partial';
}
