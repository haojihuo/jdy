import { onBeforeUnmount, ref } from 'vue'
import { fetchSpeechStatus, forgetSpeechStatus, recognizeSpeech } from '@/api/speech.js'
import { VoiceRecorder, claimMicrophone, voiceRecorderSupport } from '@/utils/voice-input/recorder.js'
import { extNames } from '@/utils/extension/names.js'

/** AI 搭建输入框的语音输入：说一句转一句，接在光标处。录音、识别、计量都用表单语音输入那一套 */

const MAX_SECONDS = 300
const WHY = {
	insecure: '当前页面不是安全连接（HTTPS），浏览器不允许使用麦克风。',
	unsupported: '这个浏览器不能录音，请换用手机自带浏览器，或把微信升级到最新版。',
	denied: '没有麦克风权限，请在手机或浏览器设置里允许使用麦克风后再试。',
	'no-device': '没有找到麦克风。',
	busy: '麦克风打不开，可能正在通话或被别的 App 占用。',
	unknown: '麦克风打不开，请稍后再试。'
}
const say = (title) => uni.showToast({ title, icon: 'none', duration: 3500 })

function refusal(error) {
	if (error && (error.statusCode === 402 || error.code === 'QUOTA_EXCEEDED')) return '语音时长用完了，请联系企业管理员升级套餐或购买资源包。'
	if (error && error.code === 'FEATURE_NOT_IN_PLAN') return '当前套餐不包含语音转文字，请联系企业管理员升级套餐。'
	return ''
}

export function useComposerVoice(write) {
	const state = ref('idle')
	let rec = null
	let release = null
	let timer = null
	let chain = Promise.resolve()
	let run = 0

	function close(flush) {
		clearTimeout(timer)
		const r = rec
		rec = null
		if (release) release()
		release = null
		if (r) r.stop(flush)
	}
	function stop(message) {
		if (state.value === 'idle' || state.value === 'finishing') return
		const mine = run
		close(true)
		state.value = 'finishing'
		chain.finally(() => {
			if (mine === run) state.value = 'idle'
		})
		if (message) say(message)
	}
	function abort(message) {
		run += 1
		close(false)
		state.value = 'idle'
		if (message) say(message)
	}
	async function recognize(audio, mine) {
		if (mine !== run) return
		try {
			const r = await recognizeSpeech(audio, { field_label: 'AI 搭建输入框' }, `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`)
			if (r && r.billed) forgetSpeechStatus()
			const text = String((r && r.text) || '').trim()
			if (mine === run && text) write(text)
		} catch (error) {
			if (mine === run && error.code !== 'SPEECH_BAD_AUDIO') abort(refusal(error) || error.message || '语音识别暂时不可用，请稍后再试。')
		}
	}
	async function start() {
		if (state.value !== 'idle') return
		const no = voiceRecorderSupport()
		if (no) {
			say(WHY[no])
			return
		}
		run += 1
		const mine = run
		state.value = 'starting'
		const r = new VoiceRecorder({
			onSegment: (seg) => {
				chain = chain.then(() => recognize(seg.audio, mine))
			},
			onLevel: () => {},
			onSpeaking: () => {},
			onIdle: () => stop('一直没有听到声音，语音输入已停止。'),
			onLost: () => stop('麦克风断开了，语音输入已停止。')
		})
		rec = r
		// 要在点击的这一下里做，后面 await 过就不算手势了
		r.prepare()
		release = claimMicrophone(() => stop())
		try {
			const s = await fetchSpeechStatus()
			if (mine === run && (s.configured === false || s.consent_ok === false)) {
				forgetSpeechStatus()
				abort(s.configured === false ? '语音输入还没有开通，请联系管理员。' : `企业还没有授权使用语音识别，请管理员在电脑端「${extNames.center} → 外部 AI 授权」里开启。`)
				return
			}
		} catch (error) {
			if (refusal(error)) {
				abort(refusal(error))
				return
			}
		}
		if (mine !== run || rec !== r) return
		try {
			await r.start()
		} catch (error) {
			if (mine === run) abort(WHY[error && error.reason] || WHY.unknown)
			return
		}
		if (mine !== run || rec !== r) return
		state.value = 'listening'
		timer = setTimeout(() => stop('一次最长 5 分钟，已自动停止。'), MAX_SECONDS * 1000)
	}
	onBeforeUnmount(() => abort())
	return { state, start, stop }
}
