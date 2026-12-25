/** 手机端产品首页（契约 product/79） */
import request from '@/utils/core/request.js'

const header = { 'content-type': 'application/json' }

/** 哪些系统开了新首页：{ enabled, all, systems: { 系统号: true/false } } */
export function fetchMobileHomeState() {
	return request({ url: '/api/v1/mobile-home/state', header, timeout: 6000 })
}

/** 一个系统的首页；没开时只有 { enabled: false } */
export function fetchMobileHome(systemId) {
	return request({ url: `/api/v1/system-apps/${encodeURIComponent(systemId)}/mobile-home`, header })
}

/** 统计页的数从哪几张表来：{ sources: [{ system_id, column_id, name, node_type }], source_hidden } */
export function fetchMobileSources(systemId, columnId) {
	return request({ url: `/api/v1/system-apps/${encodeURIComponent(systemId)}/columns/${encodeURIComponent(columnId)}/mobile-sources`, header })
}
