/**
 * 批次明细统计：保留全部发送记录行，同时标出「记录条数 vs 去重人数」，
 * 便于发现同分钟多触发，禁止前端删行掩盖。
 */

export type BatchRecipientLike = {
  id?: string;
  enterprise?: string;
  receiveRole?: string;
  readStatus?: string;
  confirmStatus?: string;
  /** 平台发送记录 adminid；有则按人去重，避免「未知人员」被合成一人 */
  adminId?: string;
};

export function countUniqueRecipients(
  recipients: BatchRecipientLike[],
  /** 默认：企业端 enterprise 列为人名 */
  getKey: (row: BatchRecipientLike) => string = (row) => String(row.enterprise || '').trim(),
): number {
  const keys = new Set<string>();
  for (const row of recipients) {
    const key = getKey(row);
    if (key && key !== '-') keys.add(key);
  }
  return keys.size || 0;
}

/** 平台端：优先 adminid；否则公司 + 接收人（receiveRole 里「人名 · 角色」取人名） */
export function platformRecipientDedupeKey(row: BatchRecipientLike): string {
  const adminId = String(row.adminId || '').trim();
  if (adminId) return `id:${adminId}`;
  const company = String(row.enterprise || '').trim();
  const role = String(row.receiveRole || '').trim();
  const person = role.split('·')[0]?.trim() || role;
  // 老记录缺 adminid 时不能把所有「未知人员」合成同一个真实接收人。
  if ((person === '未知人员' || person === '收件人姓名待核实') && row.id) return `record:${row.id}`;
  if (
    company &&
    company !== '-' &&
    person &&
    person !== '未知人员' &&
    person !== '收件人姓名待核实'
  ) {
    return `${company}::${person}`;
  }
  return person || company || '';
}

/** 企业端：同名员工不应合并；缺 user_id 的历史行也不能冒充已识别人员。 */
export function enterpriseRecipientDedupeKey(row: BatchRecipientLike): string {
  const adminId = String(row.adminId || '').trim();
  if (adminId) return `id:${adminId}`;
  const name = String(row.enterprise || '').trim();
  if ((!name || name === '未知人员' || name === '-') && row.id) return `record:${row.id}`;
  return name;
}

/** 本批范围文案：人数一致只写人数；有重复发送时同时标记录数与去重人数 */
export function formatBatchRecordScope(params: {
  recordCount: number;
  uniqueCount: number;
  /** enterprise=按人；platform=按企业展示时可改主语 */
  subject?: '人' | '接收对象';
}): string {
  const { recordCount, uniqueCount } = params;
  const subject = params.subject || '人';
  if (recordCount <= 0) return '本批暂无接收记录';
  if (uniqueCount <= 0) return `本批记录 ${recordCount} 条`;
  if (recordCount === uniqueCount) return `本批 ${recordCount} ${subject}`;
  return `本批记录 ${recordCount} 条 · 去重 ${uniqueCount} ${subject}`;
}

export function formatBatchStatusDesc(params: {
  recordCount: number;
  uniqueCount: number;
  hasPending?: boolean;
  hasFailed?: boolean;
  /** 平台端同一账号可因不同企业产生多条独立投递，不能只凭账号相同判重复。 */
  warnOnRepeatedAccounts?: boolean;
}): string {
  if (params.hasFailed) return '存在发送失败';
  if (params.hasPending) return '部分接收中';
  if (
    params.warnOnRepeatedAccounts !== false &&
    params.recordCount > params.uniqueCount &&
    params.uniqueCount > 0
  ) {
    return `发送记录（疑似重复触达：${params.recordCount} 条 / ${params.uniqueCount} 人）`;
  }
  return '发送记录';
}

export function summarizeBatchReadStats(
  recipients: BatchRecipientLike[],
  getKey?: (row: BatchRecipientLike) => string,
) {
  const recordCount = recipients.length;
  const uniqueCount = countUniqueRecipients(recipients, getKey);
  return {
    recordCount,
    uniqueCount,
    /** 卡片「接收人」优先展示去重人数；无去重信息时回退条数 */
    recipientCount: uniqueCount || recordCount,
    readCount: recipients.filter((item) => item.readStatus === 'read').length,
    unreadCount: recipients.filter((item) => item.readStatus === 'unread').length,
    unconfirmedCount: recipients.filter((item) => item.confirmStatus === 'unconfirmed').length,
    pendingCount: recipients.filter((item) => item.readStatus === 'pending').length,
    failedCount: recipients.filter((item) => item.readStatus === 'failed').length,
  };
}

/** 只在记录完整且每条成功投递记录有平台 user_id 时，才能报告真实去重人数。 */
export function summarizeVerifiedPlatformDeliveries(
  recipients: BatchRecipientLike[],
  recordTotal: number | null,
) {
  const complete = recordTotal !== null && recordTotal === recipients.length;
  const delivered = recipients.filter(
    (item) => item.readStatus === 'read' || item.readStatus === 'unread',
  );
  const identified = delivered.every((item) => /^\d+$/.test(String(item.adminId || '').trim()));
  const observedUniquePersonCount = identified
    ? new Set(delivered.map((item) => String(item.adminId).trim())).size
    : null;
  return {
    recordCount: recipients.length,
    total: recordTotal,
    deliveredRecordCount: delivered.length,
    observedUniquePersonCount,
    uniquePersonCount: complete ? observedUniquePersonCount : null,
  };
}
