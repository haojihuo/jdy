/**
 * 语音输入：开关判断、识别结果怎么接到已有内容后面（对齐电脑端 views/voice-input）。纯函数。
 */

/** 能开语音输入的控件：单行文本、多行文本；设计器的开关存在 specialSettings.voiceInput */
export function voiceInputEnabled(field) {
	if (field?.type !== 'input_text' && field?.type !== 'textarea') return false
	return field.specialSettings?.voiceInput === true
}

/** 单行文本只有一行：识别结果里的换行去掉，句末的句号去掉（「张三。」这种不是填表人想要的） */
export function tidyForSingleLine(text) {
	return String(text)
		.replace(/\s*[\r\n]+\s*/g, '')
		.replace(/[。.]$/, '')
		.trim()
}

/** 时长显示成 m:ss */
export function clock(seconds) {
	const s = Math.max(0, Math.floor(seconds))
	return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`
}

/**
 * 这一项最多能填多少字。单行文本没设时服务端按 50 判（FormSubmittedValueChecker，电脑端同）；
 * 多行文本没设时手机端输入框是 500。不限回 0。
 */
export function voiceMaxLength(field) {
	const raw = field?.specialSettings?.maxLength
	if (field?.type === 'textarea') {
		const n = Number(raw)
		return Number.isFinite(n) && n > 0 ? n : 500
	}
	const n = Number(raw ?? 50)
	return Number.isFinite(n) && n > 0 ? Math.floor(n) : 0
}

/**
 * 把识别出来的一句接在已有内容后面。
 * @param continued 已有内容就是上一句语音填进去的（中间没有手改过）：单行文本两句之间补一个逗号
 * @returns {{ next: string, full: boolean }} full = 到最大长度了，这一句没填全
 */
export function appendVoiceText({ current, text, singleLine, max, continued }) {
	const piece = singleLine ? tidyForSingleLine(text) : String(text).trim()
	if (!piece) return { next: current, full: false }
	const needComma = singleLine && current !== '' && continued && !/[，。；：、,.;:!?！？\s]$/.test(current)
	const next = current + (needComma ? '，' : '') + piece
	if (!max || next.length <= max) return { next, full: false }
	// 只截新加的部分：已有内容本来就超长（电脑端填的）时一个字也不动它
	return { next: current.length >= max ? current : next.slice(0, max), full: true }
}
