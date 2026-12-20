import { toRaw } from 'vue';

const rowIds = new WeakMap<object, number>();
const newRows = new WeakSet<object>();
let nextRowId = 0;

export function markNewSubformRow<T extends object>(row: T): T {
  newRows.add(toRaw(row));
  return row;
}

export function isNewSubformRow(row: object): boolean {
  return newRows.has(toRaw(row));
}

export function getSubformRowId(row: object): number {
  const rawRow = toRaw(row);
  const existing = rowIds.get(rawRow);
  if (existing !== undefined) return existing;
  nextRowId += 1;
  rowIds.set(rawRow, nextRowId);
  return nextRowId;
}

export function preserveSubformRowId<T extends object>(row: object, replacement: T): T {
  rowIds.set(toRaw(replacement), getSubformRowId(row));
  if (isNewSubformRow(row)) markNewSubformRow(replacement);
  return replacement;
}
