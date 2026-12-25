/** 手机端产品首页：等我办的事（待审批、待办理、被退回要改的） */
import { fetchMyTasks } from '@/api/approval.js'
import { countBySystem, homeOnFor } from '@/utils/app/product-home-core.js'
import { readHomeState } from '@/utils/app/product-home.js'

const listOf = (p) => (Array.isArray(p) ? p : p?.items || [])

/** 审批和退回重提在接口里是两类，要各问一次；被退回的排前面。有一次没问到就整个算没取到，不少报 */
export async function pendingTasks(params) {
	const [back, todo] = await Promise.all(['resubmit', 'approve'].map((t) => fetchMyTasks({ ...params, status: 'pending', task_type: t })))
	return listOf(back).concat(listOf(todo))
}

/** 首页、工作台的系统卡片：{ 系统号: 几件 }，只算开了新首页的系统。取不到给空的，卡片照原样显示 */
export async function todoCountsFor(systems) {
	const state = await readHomeState()
	const ids = (systems || []).map((s) => s.id).filter((id) => homeOnFor(state, id))
	if (!ids.length) return {}
	try {
		return countBySystem(await pendingTasks({ system_ids: ids.join(',') }))
	} catch {
		return {}
	}
}
