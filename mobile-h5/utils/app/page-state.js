/**
 * 空页面怎么说（方案 70 的 4.4）：这里是什么、为什么空、下一步点哪。
 * 两条规矩：看不到的来源表不写名字；不说「别人有数据但您看不到」。
 */

const HOME = { key: 'home', text: '回到首页' }
const RETRY = { key: 'retry', text: '重新加载' }
const DESK = { key: 'desk', text: '回到工作台' }

function join(sources) {
	return (sources || []).slice(0, 3).map((s) => `「${s.name}」`).join('、')
}

/** 接口报错 → 哪一种情况 */
export function kindOfError(e) {
	if (e?.code === 'SYSTEM_CLOSED') return 'closed'
	if (e?.code === 'SYSTEM_DELETED') return 'deleted'
	if (e?.statusCode === 403) return 'denied'
	if (e?.statusCode === 404) return 'missing'
	return 'failed'
}

/** 有的老页面只留下一句话，按这句话认 */
export function kindOfMessage(message) {
	const m = String(message || '')
	if (m.includes('该系统已关闭')) return 'closed'
	if (m.includes('该系统已删除')) return 'deleted'
	if (/(没有|暂无).*权限|无权|不可访问/.test(m)) return 'denied'
	if (/不存在|已经?删除/.test(m)) return 'missing'
	return 'failed'
}

/**
 * @param {string} kind auto | first | view | scoped | mine | stat | denied | missing | unready | nothing | failed | pc | closed | deleted
 * @returns {{ icon: string, title: string, lines: string[], sources: object[], buttons: { key: string, text: string }[] }}
 */
export function describeState(kind, { name = '', scope = '', canCreate = false, sources = [], sourceHidden = false, message = '' } = {}) {
	const from = join(sources)
	const page = (icon, title, lines, buttons, src = []) => ({ icon, title, lines: lines.filter(Boolean), buttons, sources: src })
	switch (kind) {
		case 'auto':
			return page('refresh', '这里不用您填', [
				from ? `这里的记录由${from}自动生成${sourceHidden ? '，另外还有前面别的步骤' : ''}。` : '这里的记录由前面的步骤自动生成。',
				scope && scope !== 'manage_all' ? '现在没有您能看的记录。' : '现在还没有记录。',
				'轮到您处理的，会出现在首页「现在要做的」里。'
			], [HOME], sources.slice(0, 3))
		case 'first':
			return page('clipboard-edit', '还没有记录', ['您可以填第一条。'], [{ key: 'create', text: '开始填' }, HOME])
		case 'view':
			return page('file-text', '还没有记录', ['您可以看数据，不用填表。有人填了以后，会出现在这里。'], [HOME])
		case 'scoped':
			return page('clipboard-edit', scope === 'manage_dept' ? '没有您部门提交的记录' : '没有您提交的记录',
				[scope === 'manage_dept' ? '您现在只能看本部门提交的。' : '您现在只能看自己提交的。'], canCreate ? [{ key: 'create', text: '开始填' }, HOME] : [HOME])
		case 'mine':
			return page('clock', '您还没有填过', ['填好提交以后，会出现在这里。'], [HOME])
		case 'stat':
			return page('chart-bar', '还没有数可以统计', [
				from ? `这里的数来自${from}${sourceHidden ? '和别的表' : ''}，有记录后会自动算出来。` : '有记录后会自动算出来，不用手动填。'
			], [HOME], sources.slice(0, 3))
		case 'denied':
			return page('lock', '您还不能看这一页', ['不是没有数据，是还没给您开通。', '需要的话，请联系管理员。'], [HOME])
		case 'nothing':
			return page('lock', '还没有给您开通功能', ['这个系统里还没有您能用的功能，请联系管理员。'], [DESK])
		case 'missing':
			return page('info', '这一页找不到了', ['可能已经删掉或者搬走了。'], [HOME])
		case 'unready':
			return page('info', '这一页还没做好', [message || '管理员还没有发布，发布后就能用。'], [HOME])
		case 'pc':
			return page('layout', '这一页要在电脑上用', [`${name ? `「${name}」` : '这一页'}是为电脑做的，请在电脑上登录后，从同一个系统进入。`], [HOME])
		case 'closed':
			return page('lock', '该系统已关闭', ['请联系管理员恢复。'], [DESK])
		case 'deleted':
			return page('info', '该系统已删除', ['需要的话，请联系管理员。'], [DESK])
		default:
			return page('alert-circle', '没加载出来', [message && !/^Request failed|SQLSTATE|undefined/i.test(message) ? message : '可能是网络不好，请再试一次。'], [RETRY, HOME])
	}
}
