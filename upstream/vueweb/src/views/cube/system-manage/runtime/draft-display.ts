export type DraftPersistableField = {
  key: string;
  label: string;
  type: string;
};

export function resolveDraftRowTitle(
  persistableFields: Array<Pick<DraftPersistableField, 'key' | 'type'>>,
  row: Record<string, unknown>,
): string {
  const inputField = persistableFields.find(
    (field) => field.type === 'input_text' && String(row[field.key] ?? '').trim(),
  );
  if (inputField) return String(row[inputField.key] ?? '').trim();
  const id = row.id;
  if (id !== null && id !== undefined) return `编号 ${id}`;
  return '未命名草稿';
}

export function resolveDraftRowSummary(
  persistableFields: DraftPersistableField[],
  row: Record<string, unknown>,
  formatDisplay: (field: DraftPersistableField, value: unknown) => string,
): Array<{ label: string; value: string }> {
  const items: Array<{ label: string; value: string }> = [];
  for (const field of persistableFields) {
    if (items.length >= 3) break;
    const key = String(field.key || '');
    if (key) {
      const value = formatDisplay(field, row[key]).trim();
      if (value) {
        items.push({ label: String(field.label || key), value });
      }
    }
  }
  return items;
}
