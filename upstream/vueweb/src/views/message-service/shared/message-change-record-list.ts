/** 与 Api.messagechangerecordlist 条目字段对齐的最小形状 */
export interface MessageChangeRecordListItem {
  recordid?: string;
  taskmessage_id?: string;
  admins?: string;
  adminid?: string;
  content?: string;
  timer?: string;
  status?: string;
  isdel?: string;
}

/**
 * 归一化变更记录回包：旧客户端拿数组；传 page/page_size 时为 {list,...}。
 * 自动规则（package_expiry / package_grace 等）服务端会按 autotypes 合并历次任务 ID（含已删）。
 */
export function normalizeMessageChangeRecordList(raw: unknown): MessageChangeRecordListItem[] {
  if (Array.isArray(raw)) return raw as MessageChangeRecordListItem[];
  if (raw && typeof raw === 'object' && Array.isArray((raw as { list?: unknown }).list)) {
    return (raw as { list: MessageChangeRecordListItem[] }).list;
  }
  return [];
}
