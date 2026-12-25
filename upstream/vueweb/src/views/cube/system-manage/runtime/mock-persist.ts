/** mock 模式写入表格时跳过的字段类型（与 use-system-manage-page 保持一致） */
export const MOCK_NON_EDITABLE_FIELD_TYPES = new Set([
  'divider',
  'serial_number',
  'member_picker',
  'member_multi',
  'department_picker',
  'department_multi',
  'tabs',
]);

export type MockPersistableField = {
  key: string;
  type: string;
};

export type MockPersistRowContext = {
  submitModel: Record<string, unknown>;
  formatValue: (type: string, value: unknown) => string | number;
};

export function buildMockTableRowValues(
  persistableFields: MockPersistableField[],
  ctx: MockPersistRowContext,
): Record<string, unknown> {
  const values: Record<string, unknown> = {};
  for (const field of persistableFields) {
    if (!MOCK_NON_EDITABLE_FIELD_TYPES.has(String(field.type))) {
      values[field.key] = ctx.formatValue(String(field.type), ctx.submitModel[field.key]);
    }
  }
  return values;
}

export function applyMockTableRowValues(
  row: Record<string, unknown>,
  persistableFields: MockPersistableField[],
  ctx: MockPersistRowContext,
): void {
  Object.assign(row, buildMockTableRowValues(persistableFields, ctx));
}
