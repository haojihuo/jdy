import request from '@/utils/core/request.js'
import { useUserStore } from '@/store/user.js'

function buildScopeHeaders(systemAppId = '') {
	const userStore = useUserStore()
	const headers = {
		'content-type': 'application/json'
	}
	if (systemAppId !== '' && systemAppId !== undefined && systemAppId !== null) {
		headers['X-System-Id'] = String(systemAppId)
	}
	if (userStore.companyId) {
		headers['X-Company-Id'] = String(userStore.companyId)
	}
	return headers
}

function dashboardBase(systemAppId, columnId) {
	return `/api/v1/system-apps/${systemAppId}/columns/${columnId}/dashboard`
}

function runtimeBase(systemAppId, columnId) {
	return `${dashboardBase(systemAppId, columnId)}/runtime-query`
}

/**
 * GET .../dashboard/definition
 * 超管运行态 / 草稿预览读取。
 */
export function fetchDashboardDraftSchema(systemAppId, columnId) {
	return request({
		url: `${dashboardBase(systemAppId, columnId)}/definition`,
		method: 'GET',
		header: buildScopeHeaders(systemAppId)
	})
}

/**
 * GET .../dashboard/published
 * 403 / schema 为空 → null，普通用户不得回退草稿。
 */
export async function fetchDashboardPublishedSchema(systemAppId, columnId) {
	if (!systemAppId || !columnId) return null
	try {
		const payload = await request({
			url: `${dashboardBase(systemAppId, columnId)}/published`,
			method: 'GET',
			header: buildScopeHeaders(systemAppId)
		})
		if (!payload || typeof payload !== 'object') return null
		if (typeof payload.schema === 'string' && payload.schema.trim()) return payload
		if (payload.schema && typeof payload.schema === 'object') return payload
		if (payload.pageType === 'dashboard' || Array.isArray(payload.widgets)) {
			return { schema: payload }
		}
		return null
	} catch (error) {
		if (error?.statusCode === 403 || error?.statusCode === 404 || error?.statusCode === 204) {
			return null
		}
		throw error
	}
}

function queryMode(mode) {
	return mode === 'draft' ? 'draft' : 'published'
}

/**
 * POST .../runtime-query（bulk 预加载）
 * 响应 datasets[id].rows[] — 与明细表专用 table 接口的 items[] 不是同一 DTO。
 * 用途：数据集预热、field-distinct 等；明细表 widget 必须走 fetchDashboardRuntimeTable。
 */
export function fetchDashboardRuntimeDataset(systemAppId, columnId, mode = 'published') {
	const suffix = queryMode(mode) === 'draft' ? '/draft-dataset' : ''
	return request({
		url: `${runtimeBase(systemAppId, columnId)}${suffix}`,
		method: 'POST',
		data: {},
		header: buildScopeHeaders(systemAppId)
	})
}

/**
 * POST .../runtime-query/aggregate
 * 指标卡、柱状图、折线图、饼图、排行榜、进度图。
 *
 * 进度图 growth（progressDisplay=growth + mom|yoy）消费字段：
 * - series[i]（current 系列）：rawValues/values、compareValues、changePercents
 * - 不读 comparison{}、periods[]
 * - series 顺序：[current0.., target0..]；growth 的 compare/percent 仅用 current 系列
 */
export function fetchDashboardRuntimeAggregate(systemAppId, columnId, body, mode = 'published') {
	const suffix = queryMode(mode) === 'draft' ? '/draft-aggregate' : '/aggregate'
	return request({
		url: `${runtimeBase(systemAppId, columnId)}${suffix}`,
		method: 'POST',
		data: body,
		header: buildScopeHeaders(systemAppId)
	})
}

/**
 * POST .../runtime-query/table（及 draft-table）
 * 明细表专用契约 — 行数组字段名必须是 items[]，不是 bulk 的 rows[]。
 *
 * 请求：{ widget_id, page: 1, per_page, filters[], sort_field?, sort_order? }
 * 响应：{ widget_id, dataset_id, columns[], items[], page, per_page, has_more, total, summary, last_update_time? }
 *
 * items 缺失或非数组 → 前端当 0 行；不读取响应中的 rows 字段。
 */
export function fetchDashboardRuntimeTable(systemAppId, columnId, body, mode = 'published') {
	const suffix = queryMode(mode) === 'draft' ? '/draft-table' : '/table'
	return request({
		url: `${runtimeBase(systemAppId, columnId)}${suffix}`,
		method: 'POST',
		data: body,
		header: buildScopeHeaders(systemAppId)
	})
}

/**
 * POST .../runtime-query/field-distinct
 * 筛选器下拉选项。
 */
export function fetchDashboardRuntimeFieldDistinct(systemAppId, columnId, body, mode = 'published') {
	const suffix = queryMode(mode) === 'draft' ? '/draft-field-distinct' : '/field-distinct'
	return request({
		url: `${runtimeBase(systemAppId, columnId)}${suffix}`,
		method: 'POST',
		data: body,
		header: buildScopeHeaders(systemAppId)
	})
}

export { fetchColumnEffectiveAccess } from '@/api/form.js'
