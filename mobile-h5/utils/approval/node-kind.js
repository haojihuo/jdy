/**
 * 需求 4 流转设置（product/47）：手机端认节点类型。
 * 节点类型在流程快照的节点上：kind = notify 告知确认 / handle 下发办理，缺省为审批。
 * 待办列表每行由 workflow-service 补 node_kind、jdy2_remind_count。
 */

function findNode(nodes, nodeId) {
	if (!Array.isArray(nodes) || !nodeId) return null
	for (const n of nodes) {
		if (!n || typeof n !== 'object') continue
		if (n.id === nodeId) return n
		for (const b of n.branches || []) {
			const hit = findNode(b && b.children, nodeId)
			if (hit) return hit
		}
	}
	return null
}

export function normalizeKind(raw) {
	return raw === 'notify' || raw === 'handle' ? raw : 'approve'
}

/** 待办主按钮的说法；告知确认不出拒绝，下发办理按节点配置（默认不出） */
export function kindActionLabels(snapshot, nodeId, base) {
	const node = findNode(snapshot && snapshot.nodes, nodeId)
	const kind = normalizeKind(node && node.kind)
	if (kind === 'approve') return { ...base, canReject: true, done: '已同意', commentLabel: '审批意见' }
	const required = !!(node && node.notify && node.notify.commentRequired === true)
	const rejectBtn = ((node && node.buttons) || []).find((b) => b && b.key === 'reject')
	if (kind === 'notify') {
		return {
			...base,
			approve: '确认收到',
			signApprove: '签字确认',
			canReject: false,
			done: '已确认收到',
			commentLabel: required ? '意见（必填）' : '意见（选填）'
		}
	}
	return {
		...base,
		approve: '办完提交',
		signApprove: '签字提交',
		canReject: !!(rejectBtn && rejectBtn.enabled !== false),
		done: '已提交',
		commentLabel: required ? '办理情况（必填）' : '办理情况（选填）'
	}
}

/** 待办列表：节点名前加【告知确认】【下发办理】，被催办过加（已催办） */
export function kindNodeLabel(row, nodeName) {
	const kind = normalizeKind(row && row.node_kind)
	const tag = kind === 'notify' ? '【告知确认】' : kind === 'handle' ? '【下发办理】' : ''
	const count = Number((row && row.jdy2_remind_count) || 0)
	const reminded = count > 0 ? '（已催办）' : ''
	const escalated = row && row.source === 'escalate' ? '（超时升级）' : ''
	if (!nodeName) return ''
	return `${tag}${nodeName}${escalated}${reminded}`
}
