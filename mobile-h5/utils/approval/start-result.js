/**
 * 提交单据后，服务端会在返回的 approval 里说审批有没有发起成功。没成功时要告诉用户，不能照样提示「提交成功」。
 * 判断和电脑端 describeApprovalStartResult 一致。
 *
 * @param {Object} saved 新增或修改单据接口的返回
 * @returns {null | { isDraft: boolean, title: string, content: string }} 没问题时返回 null
 */
export function readApprovalStartProblem(saved) {
	const approval = saved?.approval
	if (!approval || typeof approval !== 'object') return null
	const isDraft = approval.reverted_to_draft === true
	// 没配审批流的表单会跳过审批，按普通表单处理
	if (!isDraft && (approval.ok !== false || approval.skipped === true)) return null

	const text = (value) => (typeof value === 'string' ? value.trim() : '')
	// 英文报错用户看不懂，只显示中文原因
	const reason = [approval.message, approval.body?.message, approval.error, approval.reason]
		.map(text)
		.find((value) => /[一-龥]/.test(value)) || ''
	if (isDraft) {
		return {
			isDraft: true,
			title: '还没有提交成功',
			content: `${reason || '审批没有发起成功，单据已退回草稿，请稍后重新提交'}\n\n填写的内容没有丢，已存为草稿。改好后可以在这个栏目列表的「草稿」里继续提交。`
		}
	}
	return {
		isDraft: false,
		title: '没有进入审批',
		content: `${reason || '审批没有发起成功，请稍后再试'}\n\n改动的内容已经保存，但单据还没有进入审批，改好后请再提交一次。`
	}
}

/** 弹窗说明原因，用户点「知道了」之后才继续 */
export function showApprovalStartProblem(problem) {
	return new Promise((resolve) => {
		uni.showModal({
			title: problem.title,
			content: problem.content,
			showCancel: false,
			confirmText: '知道了',
			complete: () => resolve()
		})
	})
}
