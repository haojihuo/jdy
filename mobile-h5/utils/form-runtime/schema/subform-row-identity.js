/** 子表行标记（对齐 PC subform-row-identity.ts）：区分「本次新增的行」和「数据库里已有的行」 */
import { toRaw } from 'vue'

const newRows = new WeakSet()
const rowIds = new WeakMap()
let nextRowId = 0

export function markNewSubformRow(row) {
	newRows.add(toRaw(row))
	return row
}

export function isNewSubformRow(row) {
	return newRows.has(toRaw(row))
}

export function getSubformRowId(row) {
	const raw = toRaw(row)
	if (!rowIds.has(raw)) {
		nextRowId += 1
		rowIds.set(raw, nextRowId)
	}
	return rowIds.get(raw)
}
