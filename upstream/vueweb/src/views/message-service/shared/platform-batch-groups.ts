/** 发送服务提供 batch_id 的新记录准确归批；旧记录单独交给时间聚类。 */
export function splitPlatformRecordsByBatchId<T extends { batch_id?: string | null }>(
  records: T[],
): { exact: T[][]; legacy: T[] } {
  const exact = new Map<string, T[]>();
  const legacy: T[] = [];
  for (const record of records) {
    const batchId = String(record.batch_id || '').trim();
    if (!batchId) {
      legacy.push(record);
    } else {
      const group = exact.get(batchId) || [];
      group.push(record);
      exact.set(batchId, group);
    }
  }
  return { exact: [...exact.values()], legacy };
}
