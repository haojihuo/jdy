/**
 * 审批列表标题后面带一句单据自己的内容（RT3 O12）：同一张表单的十几条待办，光看表单名分不清是哪一张。
 *
 * 取值只用列表接口给的 form_data。后端已经按这条任务所在节点剪掉了隐藏字段（和详情同一套算法），
 * 所以这里显示的不会比点进详情看到的多。取的是第一个有值的流水号，没有就取第一个有值的单行文本；
 * 只看主表字段，不看明细行。取不到字段表时退回第一个像标题的短文本。
 */
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import { loadApprovalFieldSchemas, schemaCacheKey } from '@/views/approval-app/utils/form-display';

const MAX = 24;
const fieldsByColumn = new Map<string, PersistedFieldSchema[]>();

interface Row {
  system_id?: number | string | null;
  column_id?: number | string | null;
  form_data?: Record<string, unknown> | null;
}

const cut = (v: string): string => (v.length > MAX ? `${v.slice(0, MAX)}…` : v);

/** 取不到字段表时（比如表单结构接口不让看）：退回第一个像标题的短文本，口径同 form-display 的 firstPlainTextValue */
function firstPlainText(data: Record<string, unknown>): string {
  for (const [k, raw] of Object.entries(data)) {
    if (k.startsWith('_') || typeof raw !== 'string') continue;
    const v = raw.replace(/\s+/g, ' ').trim();
    if (!v || v.length > 64 || /^[<{[]/.test(v) || /^[a-f0-9]{24}$/i.test(v) || /^https?:/i.test(v)) continue;
    return cut(v);
  }
  return '';
}

export function summaryFromFields(formData: Record<string, unknown> | null | undefined, fields: PersistedFieldSchema[]): string {
  const data = formData || {};
  if (fields.length === 0) return firstPlainText(data);
  for (const type of ['serial_number', 'input_text']) {
    for (const f of fields) {
      if (!f || f.type !== type || f.parentId || !f.code || f.visible === false) continue;
      const raw = data[f.code];
      if (typeof raw !== 'string' && typeof raw !== 'number') continue;
      const v = String(raw).replace(/\s+/g, ' ').trim();
      if (v) return cut(v);
    }
  }
  return '';
}

/** 先把列表里各栏目的字段表取好（按栏目缓存，取不到就当没有，不挡列表） */
export async function loadApprovalSummaryFields(rows: Row[]): Promise<void> {
  const pairs = rows.map((r) => ({ systemId: Number(r.system_id || 0), columnId: Number(r.column_id || 0) }));
  try {
    const got = await loadApprovalFieldSchemas(pairs);
    for (const [k, v] of got) fieldsByColumn.set(k, v);
  } catch {
    // 标题退回只有表单名
  }
}

/** 「表单名 · 单据内容」；取不到内容就只有表单名 */
export function approvalTitleWithSummary(columnName: string | null | undefined, row: Row): string {
  const name = String(columnName || '').trim();
  const fields = fieldsByColumn.get(schemaCacheKey(Number(row.system_id || 0), Number(row.column_id || 0))) || [];
  const summary = summaryFromFields(row.form_data, fields);
  if (!summary) return name;
  return name ? `${name} · ${summary}` : summary;
}
