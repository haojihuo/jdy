/**
 * 明细表「显示前 N 条」窗口配置。
 * 取数：先筛选，再按 created_at（无则 id）取最新 N 条主表；
 * 子表跟随这些主表全量带出；排序/合计只作用于该窗口。
 */
export const TABLE_ROW_LIMIT_OPTIONS = [10, 25, 50, 100, 200] as const;

export type TableRowLimit = (typeof TABLE_ROW_LIMIT_OPTIONS)[number];

export const TABLE_ROW_LIMIT_DEFAULT: TableRowLimit = 50;

export function coerceTableRowLimit(raw: unknown): TableRowLimit {
  const n = Number(raw);
  if ((TABLE_ROW_LIMIT_OPTIONS as readonly number[]).includes(n)) {
    return n as TableRowLimit;
  }
  return TABLE_ROW_LIMIT_DEFAULT;
}

/** 解析行上的创建时间，供本地/数据工厂窗口排序。 */
export function parseRowCreatedAtMs(row: Record<string, unknown>): number | null {
  const raw = row.created_at ?? row.createdAt;
  if (raw === null || raw === undefined || raw === '') return null;
  if (typeof raw === 'number' && Number.isFinite(raw)) return raw;
  if (typeof raw === 'string') {
    const t = Date.parse(raw.includes(' ') ? raw.replace(' ', 'T') : raw);
    return Number.isFinite(t) ? t : null;
  }
  if (typeof raw === 'object' && raw !== null && '$date' in raw) {
    const t = Date.parse(String((raw as { $date: unknown }).$date));
    return Number.isFinite(t) ? t : null;
  }
  return null;
}

function isIntegerText(value: string): boolean {
  return /^-?\d+$/.test(value);
}

/** 按数值降序比较整数字符串，不转成浮点数。返回值小于 0 表示 left 更大。 */
function compareIntegerTextDesc(left: string, right: string): number {
  const leftNeg = left.startsWith('-');
  const rightNeg = right.startsWith('-');
  const leftDigits = (leftNeg ? left.slice(1) : left).replace(/^0+/, '') || '0';
  const rightDigits = (rightNeg ? right.slice(1) : right).replace(/^0+/, '') || '0';
  if (leftNeg !== rightNeg) return leftNeg ? 1 : -1;
  let magnitude = 0;
  if (leftDigits.length !== rightDigits.length) {
    magnitude = leftDigits.length < rightDigits.length ? -1 : 1;
  } else if (leftDigits !== rightDigits) {
    magnitude = leftDigits < rightDigits ? -1 : 1;
  }
  return leftNeg ? magnitude : -magnitude;
}

function compareIdDesc(left: string, right: string): number {
  if (isIntegerText(left) && isIntegerText(right)) return compareIntegerTextDesc(left, right);
  return right.localeCompare(left);
}

function rowIdText(row: Record<string, unknown>): string {
  // Mongo 文档主键字段名为 _id
  // eslint-disable-next-line no-underscore-dangle -- 协议字段
  const raw = row._id ?? row.id ?? row.mongo_instance_id;
  if (raw === null || raw === undefined) return '';
  if (typeof raw === 'string' || typeof raw === 'number') return String(raw);
  if (typeof raw === 'object' && raw !== null && '$oid' in raw) {
    return String((raw as { $oid: unknown }).$oid ?? '');
  }
  return '';
}

/**
 * 按创建时间降序取最新 N 条主表行；无创建时间则按 id 降序。
 * 与后端 FormDashboardQueryService 窗口语义对齐。
 */
export function takeLatestTableRows<T extends Record<string, unknown>>(
  rows: T[],
  limit: number,
): T[] {
  const n = coerceTableRowLimit(limit);
  if (rows.length <= n) return rows;
  const ranked = rows
    .map((row, index) => ({ row, index }))
    .sort((left, right) => {
      const tl = parseRowCreatedAtMs(left.row);
      const tr = parseRowCreatedAtMs(right.row);
      if (tl !== null || tr !== null) {
        const diff = (tr ?? Number.NEGATIVE_INFINITY) - (tl ?? Number.NEGATIVE_INFINITY);
        if (diff !== 0) return diff;
      }
      const idCmp = compareIdDesc(rowIdText(left.row), rowIdText(right.row));
      if (idCmp !== 0) return idCmp;
      return left.index - right.index;
    });
  return ranked.slice(0, n).map((item) => item.row);
}
