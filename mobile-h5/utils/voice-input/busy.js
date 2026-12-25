/**
 * 有没有语音输入还没转完。提交、存草稿、审批保存前查一下（runtime-model 的 findUploadingFieldMessage），
 * 不然刚说的那句还没填进来，单子就提交走了。
 */
const live = new Map()

/** phase：recording 正在录 / finishing 录完了还在转；其它值 = 不忙 */
export function setVoiceInputPhase(owner, phase) {
	if (phase === 'recording' || phase === 'finishing') live.set(owner, phase)
	else live.delete(owner)
}

export function voiceInputBusyMessage() {
	if (!live.size) return ''
	return [...live.values()].includes('recording')
		? '正在语音输入，先点「完成」再提交'
		: '语音正在转成文字，稍等再提交'
}
