/**
 * 对用户怎么称呼，只写在这里。开关开着叫新名字，关着叫旧名字（后台 meta.ext 说了算）；
 * 旧后台没有 meta.ext、或者还没问过后台，用旧名字。
 */
const OLD = { center: 'AI 小工具', item: '小工具' }
export const extNames = { ...OLD }

/** 只认开关：后台关着时就算带了新名字，也用旧名字 */
export function setExtNames(ext) {
	const on = ext?.enabled === true
	extNames.center = String((on && ext.name) || OLD.center)
	extNames.item = String((on && ext.item) || OLD.item)
}

/** 按钮上的字：绑定里写了就用写的，没写按用途给一个 */
const BY_CATEGORY = { classify: '帮我判断', generate: '帮我写', check: '帮我检查' }

export function buttonText(binding, tool) {
	return binding.label?.trim() || BY_CATEGORY[tool?.category] || '识别并填写'
}
