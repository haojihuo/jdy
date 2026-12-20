/** 跨应用列表里的一条记录。任务编号、实例编号都只在单个应用内自增。 */
export interface ApprovalRecordRef {
  system_id?: number | null;
  id: number;
}

/**
 * 应用编号加记录编号。
 *
 * 待办、抄送、已办、我发起的都把多个应用的记录拼在一页上，单用任务或实例编号会互相盖住。
 */
export function approvalRecordKey(systemId: unknown, id: unknown): string {
  const system = Number(systemId);
  const record = Number(id);
  const safeSystem = Number.isFinite(system) && system > 0 ? Math.trunc(system) : 0;
  const safeRecord = Number.isFinite(record) && record > 0 ? Math.trunc(record) : 0;
  return `${safeSystem}:${safeRecord}`;
}

export function findApprovalRecord<T extends ApprovalRecordRef>(
  rows: T[],
  recordKey: number | string,
): T | undefined {
  const key = String(recordKey);
  return rows.find((row) => approvalRecordKey(row.system_id, row.id) === key);
}
