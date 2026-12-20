/** 连续相同值分组 key（按 rowspan 列前缀） */
export function rowGroupKey(row: Record<string, unknown>, cols: string[]): string {
  return cols.map((c) => String(row[c] ?? '')).join('\0');
}

/**
 * 为每行每列计算 rowspan：首行填 span，续行填 null（不渲染 td）。
 * 按 rowspanColumns 顺序，前缀列相同才合并。
 */
export function buildRowSpanMatrix(
  rows: Array<Record<string, unknown>>,
  columns: string[],
  rowspanColumns: string[],
): Record<string, Array<number | null>> {
  const effective = rowspanColumns.filter((c) => columns.includes(c));
  const result: Record<string, Array<number | null>> = {};

  for (const col of effective) {
    const prefix = effective.slice(0, effective.indexOf(col) + 1);
    const spans: Array<number | null> = Array.from({ length: rows.length }).fill(null);
    let i = 0;
    while (i < rows.length) {
      const key = rowGroupKey(rows[i], prefix);
      let j = i + 1;
      while (j < rows.length && rowGroupKey(rows[j], prefix) === key) j++;
      spans[i] = j - i;
      i = j;
    }
    result[col] = spans;
  }
  return result;
}

/** 无 layout 时：前几列若存在连续重复值，则启用 rowspan */
export function inferFallbackRowspanColumns(
  rows: Array<Record<string, unknown>>,
  columns: string[],
): string[] {
  const out: string[] = [];
  const maxProbe = Math.min(5, columns.length);
  for (let i = 0; i < maxProbe; i++) {
    const col = columns[i];
    let repeats = false;
    for (let r = 1; r < rows.length; r++) {
      const cur = String(rows[r][col] ?? '');
      const prev = String(rows[r - 1][col] ?? '');
      if (cur !== '' && cur === prev) {
        repeats = true;
        break;
      }
    }
    if (repeats) out.push(col);
    else if (out.length > 0) break;
  }
  return out;
}
