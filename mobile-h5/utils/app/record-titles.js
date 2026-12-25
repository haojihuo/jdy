/** 首页、「我填过的」、待办：把单号变成看得懂的一句话。取不到就用表名，不挡着页面显示 */
import { fetchFormDefinition, fetchFormInstanceDetail, parseDefinitionPayload, parseRecordPayload } from '@/api/form.js'
import { fetchApprovalStatesByForms } from '@/api/form-list.js'
import { onSessionReset } from '@/store/user.js'
import { recordTitle } from '@/utils/app/product-home-core.js'

const PARALLEL = 4
const definitions = new Map()
const titles = new Map()

onSessionReset(() => {
	definitions.clear()
	titles.clear()
})

/** 表单的名字和字段；没权限、没做好时给空的 */
export function formShape(systemId, columnId) {
	const key = `${systemId}:${columnId}`
	if (!definitions.has(key)) {
		definitions.set(key, fetchFormDefinition(systemId, columnId).then(parseDefinitionPayload).catch(() => {
			definitions.delete(key)
			return { title: '', fieldSchema: [], definitionId: '' }
		}))
	}
	return definitions.get(key)
}

async function titleOf(systemId, row) {
	const key = `${systemId}:${row.record_id}`
	if (titles.has(key)) return titles.get(key)
	try {
		const shape = await formShape(systemId, row.column_id)
		const payload = await fetchFormInstanceDetail({ systemId, columnId: row.column_id, definitionId: row.definition_id || shape.definitionId, mongoInstanceId: row.record_id })
		const text = recordTitle(shape.fieldSchema, parseRecordPayload(payload))
		if (text) titles.set(key, text)
		return text
	} catch {
		return ''
	}
}

/** 一条条取标题，取到一条交一条；同时最多 4 个请求 */
export function fillTitles(systemId, rows, onTitle) {
	const queue = [...rows]
	const worker = async () => {
		while (queue.length) {
			const row = queue.shift()
			const text = await titleOf(systemId, row)
			if (text) onTitle(row.record_id, text)
		}
	}
	return Promise.all(Array.from({ length: PARALLEL }, worker))
}

/** 单号 → 审批状态；取不到给空的 */
export async function flowStates(systemId, recordIds) {
	try {
		const got = await fetchApprovalStatesByForms(systemId, recordIds)
		return Object.fromEntries((Array.isArray(got?.items) ? got.items : []).map((f) => [String(f.form_instance_id), f]))
	} catch {
		return {}
	}
}
