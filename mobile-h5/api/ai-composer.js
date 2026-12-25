import request from '@/utils/core/request.js'
import { closeGap, markPlain, noteUnsure, openGap, wireFor } from '@/utils/ai/mention-store.js'

/** AI 搭建输入框的「/」菜单、「@」选人（E4），和电脑端 service/api/ai-composer.ts 同一组接口。菜单里有什么、谁能用由服务端说了算 */

const BASE = '/api/v1/ai-generator'
const call = (method, path, data) =>
	request({ url: `${BASE}${path}`, method, data, header: { 'content-type': 'application/json' }, timeout: 20000 }).then((body) =>
		body && typeof body === 'object' && 'data' in body ? body.data : body
	)

/** 还没有会话（第一页）时 sessionId 传 0 */
export const fetchComposerMenu = (sessionId) => call('GET', sessionId ? `/sessions/${sessionId}/composer/menu?client=h5` : '/composer/menu?client=h5')
export const searchPeople = (q) => call('GET', `/composer/people?q=${encodeURIComponent(q)}`)
export const fetchTeam = (sessionId) =>
	call('GET', `/sessions/${sessionId}/experts`).then(({ team }) => ({
		lead_id: team && team.lead ? team.lead.expert_id : null,
		member_ids: ((team && team.members) || []).map((m) => m.expert_id)
	}))
export const saveTeam = (sessionId, team) => call('PUT', `/sessions/${sessionId}/experts`, team)

export const fixApprover = (sessionId, step, choice, person) =>
	call('POST', `/sessions/${sessionId}/composer/approver-fix`, {
		form: step.form,
		node: step.node,
		choice,
		...(person ? { user_id: person.user_id, iam_user_id: person.iam_user_id } : {})
	})

/** 说话的接口都从这里过：带上这句话里 @ 的人；服务端问「是哪位」时记下候选，输入框上面让用户选 */
export async function withMentions(text, send) {
	try {
		const result = await send(wireFor(text))
		markPlain(text, false)
		return result
	} catch (error) {
		const names = error && error.code === 'MENTION_AMBIGUOUS' && error.body && error.body.names
		if (names && names.length) noteUnsure(text, names)
		throw error
	}
}

/** 发布 / 同步从这里过：@ 了人却没设上时先问一声，用户说不要了才继续 */
export async function withApproverCheck(sessionId, send) {
	closeGap(sessionId)
	try {
		return await send({})
	} catch (error) {
		if (error && error.code === 'APPROVER_INVALID' && error.body && (error.body.steps || []).length) openGap(sessionId, error.body.steps)
		if (!error || error.code !== 'MENTION_UNMET' || !error.body || !error.body.can_ignore) throw error
		const go = await new Promise((resolve) => {
			uni.showModal({
				title: '有审批人还没设上',
				content: error.message,
				confirmText: '继续发布',
				cancelText: '先不发布',
				success: (r) => resolve(r.confirm),
				fail: () => resolve(false)
			})
		})
		if (!go) throw error
		return send({ ignore_mentions: true })
	}
}
