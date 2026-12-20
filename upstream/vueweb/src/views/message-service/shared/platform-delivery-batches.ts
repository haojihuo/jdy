export interface PlatformDeliveryBatch {
  batch_id: string;
  snapshot: boolean;
  trigger: string;
  trigger_label: string;
  sent_at: string;
  company_ids: string[];
  success_users: number;
  success_deliveries: number;
  failed: number;
  skipped: number;
  read: number;
  unread: number;
  failed_companies: Array<{ company_id?: string | number; error?: string }>;
}

export interface PlatformDeliveryBatchPage {
  list: PlatformDeliveryBatch[];
  total: number;
  page: number;
  page_size: number;
}

function nonnegativeInteger(value: unknown): number | null {
  const number = Number(value);
  return value !== null &&
    value !== undefined &&
    String(value).trim() !== '' &&
    Number.isSafeInteger(number) &&
    number >= 0
    ? number
    : null;
}

function readCompanyIds(value: unknown): string[] {
  let raw: unknown[] = [];
  if (Array.isArray(value)) raw = value;
  else if (typeof value === 'string') raw = value.split(',');
  return [...new Set(raw.map((id) => String(id).trim()).filter(Boolean))];
}

function triggerLabel(trigger: string, provided: unknown): string {
  const label = String(provided ?? '').trim();
  if (label) return label;
  const known: Record<string, string> = {
    package_expiry: '套餐到期提醒',
    package_grace: '套餐宽限提醒',
  };
  return known[trigger] || (trigger ? '其他触发方式' : '历史记录');
}

function parseBatch(value: unknown): PlatformDeliveryBatch | null {
  if (!value || typeof value !== 'object' || Array.isArray(value)) return null;
  const batch = value as Record<string, unknown>;
  const batchId = String(batch.batch_id ?? '').trim();
  const successUsers = nonnegativeInteger(batch.success_users);
  if (!batchId || successUsers === null) return null;
  const count = (field: unknown) => nonnegativeInteger(field) ?? 0;
  const trigger = String(batch.trigger ?? '').trim();
  return {
    batch_id: batchId,
    snapshot: batch.snapshot !== false,
    trigger,
    trigger_label: triggerLabel(trigger, batch.trigger_label),
    sent_at: String(batch.sent_at ?? '').trim(),
    company_ids: readCompanyIds(batch.company_ids),
    success_users: successUsers,
    success_deliveries: count(batch.success_deliveries),
    failed: count(batch.failed),
    skipped: count(batch.skipped),
    read: count(batch.read),
    unread: count(batch.unread),
    failed_companies: Array.isArray(batch.failed_companies)
      ? (batch.failed_companies as PlatformDeliveryBatch['failed_companies'])
      : [],
  };
}

export function parsePlatformDeliveryBatchPage(raw: unknown): PlatformDeliveryBatchPage | null {
  if (!raw || typeof raw !== 'object' || Array.isArray(raw)) return null;
  const data = raw as Record<string, unknown>;
  if (!Array.isArray(data.list)) return null;
  const total = nonnegativeInteger(data.total);
  const page = nonnegativeInteger(data.page);
  const pageSize = nonnegativeInteger(data.page_size);
  if (total === null || page === null || page < 1 || pageSize === null || pageSize < 1) return null;
  if (total < data.list.length) return null;

  const list: PlatformDeliveryBatch[] = [];
  for (const item of data.list) {
    const batch = parseBatch(item);
    if (!batch) return null;
    list.push(batch);
  }
  return { list, total, page, page_size: pageSize };
}
