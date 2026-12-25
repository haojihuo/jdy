import { extNames } from './names.js'

/** 每种失败怎么说（契约 76 第 7 节）。都要让人知道：为什么、找谁、表单照常能填能交 */
const KEEP = '不影响填表和提交。'
const NO_POINTS = '点数不够，请联系管理员。'
const NOT_IN_PLAN = '当前套餐不含这个功能，请联系管理员升级套餐。'
const DOWN = '现在识别不了，请稍后再试，或者先手工填写。'

const BY_CODE = {
	AI_QUOTA_EXCEEDED: NO_POINTS,
	QUOTA_EXCEEDED: NO_POINTS,
	INSUFFICIENT_BALANCE: NO_POINTS,
	AI_NOT_IN_PLAN: NOT_IN_PLAN,
	FEATURE_NOT_IN_PLAN: NOT_IN_PLAN,
	TOOL_FORBIDDEN: '没有权限，请联系企业管理员。',
	TOOL_TIMEOUT: '等了很久还没有结果，请稍后再试，或者先手工填写。',
	NETWORK: '网络断了，没有收到结果。请等网络好了再试，或者先手工填写。',
	SLOW: '网络太慢，没有等到结果。请稍后再试，或者先手工填写。',
	LOGIN: '登录已过期，请重新登录后再试。'
}

/** resolve 接口给的「为什么用不了」 */
const BY_REASON = {
	not_found: '已经被删掉了，请联系管理员。',
	not_visible: '没有给您使用权限，请联系企业管理员。',
	disabled: '已停用，请联系管理员。',
	not_published: '还没有发布，请联系管理员。',
	version_missing: '的这个版本不存在了，请联系管理员。'
}

const HAS_CHINESE = /[\u4e00-\u9fff]/

/** 请求失败 → { code, message, status, missing, photo } */
export function normalizeError(error) {
	const body = error?.body && typeof error.body === 'object' ? error.body : {}
	const message = String(error?.message || '')
	const status = Number(error?.statusCode) || 0
	let code = error?.code || body.code || ''
	if (message === 'Unauthorized') code = 'LOGIN'
	else if (!code && !status && /太慢|timeout/i.test(message)) code = 'SLOW'
	else if (!code && !status && /网络连接不上|request:fail/i.test(message)) code = 'NETWORK'
	else if (!code && status === 402) code = 'QUOTA_EXCEEDED'
	return { code: String(code), message, status, missing: Array.isArray(body.missing) ? body.missing : [], photo: (error?.reason || body.reason) === 'photo' }
}

function consentText(missing) {
	const keys = missing.map((m) => m?.key || m)
	const what = keys.includes('allow_files') ? '把文件发出去' : keys.includes('allow_images') || !keys.length ? '把照片发出去' : keys.includes('allow_personal_data') ? '处理个人信息' : '使用外部识别服务'
	return `管理员还没有同意${what}，请手工填写。`
}

/** 失败了给填表人看的一句话 */
export function errorText(error) {
	const { code, message, status, missing, photo } = normalizeError(error)
	// 服务端说得清的（照片太糊、不是这种证照、已停用）直接用它的话
	const said = HAS_CHINESE.test(message) ? `${message.replace(/[。.]?$/, '')}。` : ''
	if (photo) return `${said || '这张照片认不出来。'}请重拍，或者先手工填写。${KEEP}`
	let text = code === 'TOOL_CONSENT_REQUIRED' ? consentText(missing) : BY_CODE[code]
	if (!text && status === 429) text = '现在用的人太多，请等一会儿再试。'
	if (!text && ['TOOL_BAD_INPUT', 'TOOL_NOT_AVAILABLE', 'TOOL_NOT_FOUND'].includes(code)) text = said
	return `${text || DOWN}${KEEP}`
}

export function reasonText(reason) {
	return `这个${extNames.item}${BY_REASON[reason] || '现在用不了，请手工填写。'}${KEEP}`
}
