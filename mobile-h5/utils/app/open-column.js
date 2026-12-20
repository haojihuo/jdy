/** 打开一个栏目：栏目树和搜索结果共用，免得两处规则不一样 */
import { buildUniappPageUrl } from '@/utils/core/entry-url.js'
import { isRuntimeLeafNode } from '@/utils/app/system-column.js'

const PAGES = {
	dashboard: '/pages/single/dashboard/index',
	aggregate: '/pages/single/aggregate/index',
	// 先到数据列表：只有查看权限的人也能进，有新增权限的在列表里点「新增」
	form: '/pages/single/form/list'
}

/** 手机上没有对应页面的栏目（如自定义页面）：说清楚去哪用，不要点了没反应 */
export function explainPcOnly(name) {
	uni.showModal({
		title: '这个页面要在电脑上用',
		content: `「${name || '这个页面'}」是为电脑做的页面，手机上还打不开。请在电脑浏览器里登录后，从同一个系统进入。`,
		showCancel: false,
		confirmText: '知道了'
	})
}

export function openColumn(node, systemId) {
	if (!node) return
	if (!isRuntimeLeafNode(node)) {
		explainPcOnly(node.name)
		return
	}
	const params = { systemId, columnId: node.column_id ?? node.id ?? '', title: node.name || '' }
	if (node.kind === 'form') params.formType = node.formType || ''
	uni.navigateTo({ url: buildUniappPageUrl(PAGES[node.kind], params) })
}
