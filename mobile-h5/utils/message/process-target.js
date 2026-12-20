/**
 * 消息「去处理」的地址 → 手机上的页面。认不出来返回 ''，由调用方提示去电脑上处理。
 * 纯函数：同站判断由调用方传进来，别的网站的地址一律不转成站内页面。
 */

/** 消息可以直接打开的手机页面（都在 pages.json 里） */
const PHONE_PAGES = new Set([
	'/pages/home/index',
	'/pages/work/index',
	'/pages/system/list',
	'/pages/column/list',
	'/pages/single/form/page',
	'/pages/single/form/list',
	'/pages/single/dashboard/index',
	'/pages/single/aggregate/index',
	'/pages/runtime/form/index',
	'/pages/runtime/dashboard/index',
	'/pages/runtime/aggregate/index',
	'/pages/approval/list',
	'/pages/approval/detail',
	'/pages/survey/index',
	'/pages/survey/fill',
	'/pages/survey/stats',
	'/pages/ai/report-detail'
])

const APPROVAL_KINDS = {
	todo: { type: 1, mode: 'todo', needTask: true },
	initiated: { type: 2, mode: 'initiated', needTask: false },
	done: { type: 3, mode: 'done', needTask: true },
	cc: { type: 4, mode: 'cc', needTask: true }
}

function decode(text) {
	try {
		return decodeURIComponent(text)
	} catch {
		return text
	}
}

function parseQuery(search) {
	const out = {}
	String(search || '').split('&').forEach((part) => {
		if (!part) return
		const at = part.indexOf('=')
		const key = decode(at < 0 ? part : part.slice(0, at))
		if (key) out[key] = at < 0 ? '' : decode(part.slice(at + 1))
	})
	return out
}

/** 只留数字和字母编号，别的字符不拼进地址 */
function idOf(...values) {
	for (const v of values) {
		const s = String(v ?? '').trim()
		if (/^[A-Za-z0-9_-]{1,64}$/.test(s)) return s
	}
	return ''
}

function join(path, params) {
	const q = Object.entries(params).filter(([, v]) => v !== '' && v !== undefined && v !== null).map(([k, v]) => `${k}=${v}`)
	return q.length ? `${path}?${q.join('&')}` : path
}

function approvalPage(segment, q) {
	const hit = /^(todo|initiated|done|cc)(-detail)?$/.exec(segment)
	if (!hit) return ''
	const kind = APPROVAL_KINDS[hit[1]]
	const list = join('/pages/approval/list', { approvalType: kind.type })
	const instanceId = idOf(q.id, q.instanceId, q.instance_id)
	const taskId = idOf(q.taskId, q.task_id)
	const systemId = idOf(q.systemId, q.system_id)
	// 缺了编号就到对应的列表，至少能找到那一条
	if (!instanceId || !systemId || (kind.needTask && !taskId)) return list
	return join('/pages/approval/detail', {
		approvalType: kind.type,
		mode: kind.mode,
		instanceId,
		taskId: kind.needTask ? taskId : '',
		systemId
	})
}

export function resolveProcessTarget(raw, { isSameSite = () => false } = {}) {
	// eslint-disable-next-line no-control-regex
	let url = String(raw ?? '').replace(/[\u0000-\u001F\u007F]/g, '').trim()
	if (!url || /^[\\/]{2}/.test(url)) return ''

	if (/^[a-z][a-z0-9+.-]*:/i.test(url)) {
		if (!/^https?:\/\//i.test(url) || !isSameSite(url)) return ''
		url = url.replace(/^https?:\/\/[^/?#]+/i, '') || '/'
	}

	// 手机版链接：/m/?cid=1#/pages/…；电脑端 hash 路由同理
	const hashAt = url.indexOf('#/')
	if (hashAt >= 0) url = url.slice(hashAt + 1)
	if (!url.startsWith('/')) url = `/${url}`
	if (url.includes('\\') || url.split('?')[0].includes('..')) return ''

	const [pathRaw, searchRaw = ''] = [url.split('?')[0], url.includes('?') ? url.slice(url.indexOf('?') + 1).split('#')[0] : '']
	const path = pathRaw.split('#')[0].replace(/\/+$/, '') || '/'
	const q = parseQuery(searchRaw)

	if (path.startsWith('/pages/')) {
		if (!PHONE_PAGES.has(path)) return ''
		return searchRaw ? `${path}?${searchRaw.replace(/\s/g, '')}` : path
	}

	const approval = /^\/approval-app(?:\/([a-z-]+))?$/.exec(path)
	if (approval) return approvalPage(approval[1] || 'todo', q)

	if (path === '/cube/system-manage') {
		const systemId = idOf(q.systemId, q.system_id)
		if (!systemId) return ''
		const columnId = idOf(q.columnId, q.column_id)
		const recordId = idOf(q.recordId, q.record_id)
		if (columnId && recordId) return join('/pages/single/form/page', { systemId, columnId, recordId, mode: 'view' })
		if (columnId) return join('/pages/single/form/list', { systemId, columnId })
		return join('/pages/column/list', { systemId })
	}

	const survey = /^\/s\/([A-Za-z0-9]{4,12})$/.exec(path)
	if (survey) return `/pages/survey/fill?code=${survey[1]}`

	return ''
}
