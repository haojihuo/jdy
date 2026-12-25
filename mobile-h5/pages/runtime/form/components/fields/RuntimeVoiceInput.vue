<template>
	<view v-if="enabled" ref="rootRef" class="voice-input">
		<view
			v-if="phase === 'idle'"
			class="voice-input__start"
			role="button"
			:aria-label="`语音输入：${field.label || ''}`"
			@click="start"
		>
			<view class="voice-input__mic" />
			<text>语音输入</text>
		</view>
		<view v-else class="voice-input__live">
			<view class="voice-input__dot" :class="{ 'voice-input__dot--on': speaking }" />
			<text class="voice-input__state" role="status">{{ stateText }}</text>
			<view v-if="phase === 'recording'" class="voice-input__level">
				<view v-for="(h, i) in bars" :key="i" class="voice-input__bar" :style="{ transform: `scaleY(${h})` }" />
			</view>
			<text v-if="phase === 'recording'" class="voice-input__time">{{ clock(elapsed) }}</text>
			<view class="voice-input__actions">
				<text class="voice-input__btn" role="button" @click="cancel">取消</text>
				<text v-if="phase === 'recording'" class="voice-input__btn voice-input__btn--done" role="button" @click="finish()">完成</text>
			</view>
		</view>
		<text v-if="note" class="voice-input__note" role="alert">{{ note }}</text>
	</view>
</template>

<script setup>
/**
 * 单行文本 / 多行文本下方的「语音输入」（H5）。行为对齐电脑端 views/voice-input/runtime/voice-input-bar.vue：
 * 点一下开始听，说一句停一下就转一句，接在已有内容后面；点「完成」结束，点「取消」撤掉这次填进去的。
 * 一句一个请求，按顺序发、按顺序填；用量按每句录音的时长计入套餐的「语音转文字」。
 *
 * 只往「点开始时的那条记录的那个字段」里写：子表按行号复用组件，删行、切换记录后同一个组件会换成别的行，
 * 一换就中止，没转完的不填。
 */
import { computed, inject, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { fetchSpeechStatus, forgetSpeechStatus, peekSpeechStatus, recognizeSpeech } from '@/api/speech.js'
import { VoiceRecorder, claimMicrophone, voiceRecorderSupport } from '@/utils/voice-input/recorder.js'
import { appendVoiceText, clock, voiceInputEnabled, voiceMaxLength } from '@/utils/voice-input/text.js'
import { setVoiceInputPhase } from '@/utils/voice-input/busy.js'
import { extNames } from '@/utils/extension/names.js'

const props = defineProps({
	field: { type: Object, required: true },
	/** 字段值所在的记录：主表就是整张表单，子表是当前这一行 */
	record: { type: Object, required: true }
})

/** 一次语音输入最长多久（秒）：防止忘了关一直开着麦克风 */
const MAX_SESSION_SECONDS = 300
/** 连着几句都没识别出文字就停（多半是环境噪声被当成了说话） */
const MAX_EMPTY_RUN = 3
const KEPT = '已填的内容不受影响。'

const uploadScope = inject('runtimeUploadScope', null)
const enabled = computed(() => voiceInputEnabled(props.field))
const singleLine = computed(() => props.field.type === 'input_text')

const rootRef = ref(null)
/** idle / starting 正在开麦克风 / recording 正在录 / finishing 录完了还在转 */
const phase = ref('idle')
const speaking = ref(false)
const level = ref(0)
const elapsed = ref(0)
/** 还没转完的句子数（排队的 + 正在转的） */
const pending = ref(0)
/** 显示在按钮下面的提示：出错、自动停止的原因。留着直到下一次开始，切后台回来也看得到 */
const note = ref('')

const owner = {}
let recorder = null
let releaseMicrophone = null
let queue = []
let sending = false
let emptyRun = 0
let ticker = null
/** 每开始 / 中止一次加一：上一次的请求晚回来时不再往里填 */
let session = 0
/** 这次往哪条记录的哪个字段写 */
let target = null
/** 取消时恢复成什么；手改过就不恢复了 */
let baseValue
let canRevert = true
/** 上一句语音填进去以后的内容 */
let lastWritten = null

const stateText = computed(() => {
	if (phase.value === 'starting') return '正在打开麦克风…'
	if (phase.value === 'finishing') return '正在转成文字…'
	if (speaking.value) return '正在听…'
	return pending.value > 0 ? '正在转成文字…' : '请说话'
})

/** 五根音量柱：中间高两边低 */
const bars = computed(() => [0.45, 0.75, 1, 0.75, 0.45].map((w) => Math.max(0.18, Math.min(1, level.value * w * 1.6))))

watch(phase, (value) => setVoiceInputPhase(owner, value), { flush: 'sync' })

const asText = (value) => (value === null || value === undefined ? '' : String(value))
const targetAlive = () => !!target && props.record === target.record && props.field === target.field

function deniedText() {
	const ua = navigator.userAgent || ''
	if (/MicroMessenger/i.test(ua)) return '没有麦克风权限。请在手机「设置」里允许微信使用麦克风，再回来重试；还不行就点右上角「…」用浏览器打开。'
	if (/iPhone|iPad|iPod/i.test(ua)) return '没有麦克风权限。请点地址栏左边的图标 →「网站设置」→ 麦克风选「允许」，再重试。'
	return '没有麦克风权限。请点地址栏左边的图标 →「权限」，允许使用麦克风，再重试。'
}

function failureText(reason) {
	if (reason === 'denied') return deniedText()
	if (reason === 'insecure') return '当前页面不是安全连接（HTTPS），浏览器不允许使用麦克风。'
	if (reason === 'unsupported') {
		return /MicroMessenger/i.test(navigator.userAgent || '')
			? '微信里不能录音。请点右上角「…」用浏览器打开，或把微信升级到最新版。'
			: '这个浏览器不支持录音，请换用手机自带浏览器或新版 Chrome。'
	}
	if (reason === 'no-device') return '没有找到麦克风。'
	if (reason === 'busy') return '麦克风打不开，可能正在通话或被别的 App 占用。'
	return '麦克风打不开，请稍后再试。'
}

const QUOTA_TEXT = '语音转文字的分钟数用完了，请联系企业管理员升级套餐或购买资源包。'

/** 现在用不了的原因；能用回空串 */
function blockedText(status) {
	if (!status) return ''
	if (status.configured === false) return '语音输入还没有开通，请联系管理员。'
	if (status.consent_ok === false) return `企业还没有授权使用语音识别。请企业管理员在电脑端「${extNames.center} → 外部 AI 授权」里开启后再用。`
	return status.quota?.exhausted ? QUOTA_TEXT : ''
}

/** 额度、套餐、余额的拒绝（billing 的 402 / 403 原样透传） */
function billingText(error) {
	if (error?.statusCode === 402 || error?.code === 'QUOTA_EXCEEDED') return QUOTA_TEXT
	if (error?.code === 'FEATURE_NOT_IN_PLAN') return '当前套餐不包含语音转文字，请联系企业管理员升级套餐。'
	return ''
}

/** 开始之前先问一句能不能用；问不到（网络抖动）不拦，让识别时的回答说了算 */
async function precheck() {
	let blocked
	try {
		blocked = blockedText(peekSpeechStatus() || (await fetchSpeechStatus()))
	} catch (error) {
		blocked = billingText(error)
	}
	// 下次点再问一遍：管理员可能刚开通
	if (blocked) forgetSpeechStatus()
	return blocked
}

async function start() {
	if (phase.value !== 'idle') return
	note.value = ''
	const unsupported = voiceRecorderSupport()
	if (unsupported) {
		note.value = failureText(unsupported)
		return
	}

	phase.value = 'starting'
	session += 1
	const mine = session
	target = { record: props.record, field: props.field }
	baseValue = props.record[props.field.id]
	canRevert = true
	lastWritten = null
	queue = []
	emptyRun = 0
	pending.value = 0
	elapsed.value = 0

	const rec = new VoiceRecorder({
		onSegment: (segment) => {
			if (mine !== session) return
			queue.push(segment)
			pending.value += 1
			pump(mine)
		},
		onLevel: (v) => {
			level.value = v
		},
		onSpeaking: (v) => {
			speaking.value = v
		},
		onIdle: () => finish('一直没有听到声音，语音输入已停止。'),
		onLost: () => finish('麦克风断开了（来电或被别的 App 占用），语音输入已停止。')
	})
	recorder = rec
	// 要在点击的这一下里做，后面 await 过就不算手势了
	rec.prepare()
	// 同一时间只让一个输入框在听：先把正在听的那个停掉
	releaseMicrophone = claimMicrophone(() => finish())

	const blocked = await precheck()
	if (mine !== session || recorder !== rec) return
	if (blocked) {
		abort(blocked)
		return
	}

	try {
		await rec.start()
	} catch (error) {
		if (mine === session && recorder === rec) abort(failureText(error?.reason))
		return
	}
	// 权限框开着的时候被停掉了（取消、离开、点了别的输入框的语音输入）
	if (mine !== session || recorder !== rec) return
	if (document.hidden) {
		abort('刚才离开了页面，语音输入没有开始。')
		return
	}

	phase.value = 'recording'
	const startedAt = Date.now()
	ticker = setInterval(() => {
		elapsed.value = (Date.now() - startedAt) / 1000
		if (elapsed.value >= MAX_SESSION_SECONDS) {
			finish(`一次最长 ${MAX_SESSION_SECONDS / 60} 分钟，已自动停止。要继续请再点一次。`)
		} else if (!isShown()) {
			// 子表行收起、跳到了别的页面（原页面还在后台留着）
			finish('这一项已收起或离开了页面，语音输入已停止。')
		}
	}, 250)
}

function isShown() {
	const el = rootRef.value?.$el || rootRef.value
	return !el?.getClientRects || el.getClientRects().length > 0
}

function stopRecorder(flush) {
	clearInterval(ticker)
	ticker = null
	const rec = recorder
	recorder = null
	releaseMicrophone?.()
	releaseMicrophone = null
	// flush 会同步回调 onSegment，把最后半句排进队列
	rec?.stop(flush)
	speaking.value = false
	level.value = 0
}

/** 正常结束：正在说的这一句收尾，排着的句子转完再回到空闲 */
function finish(message = '') {
	if (phase.value === 'idle' || phase.value === 'finishing') return
	stopRecorder(true)
	phase.value = sending || queue.length > 0 ? 'finishing' : 'idle'
	if (message) note.value = message
}

/** 中止：不再录、排着的句子不发了、正在转的那句回来也不填 */
function abort(message = '') {
	session += 1
	queue = []
	pending.value = 0
	stopRecorder(false)
	phase.value = 'idle'
	if (message) note.value = message
}

function cancel() {
	const wrote = lastWritten !== null
	const revert = wrote && canRevert && targetAlive() && asText(props.record[props.field.id]) === lastWritten
	abort()
	if (revert) props.record[props.field.id] = baseValue ?? ''
	note.value = wrote && !revert ? '已取消。这一项手动改过，前面转好的文字没有撤掉。' : ''
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))

/** 按顺序一句一句发：后一句等前一句回来再发，文字不会乱序 */
async function pump(mine) {
	if (sending) return
	sending = true
	try {
		while (mine === session && queue.length) {
			const segment = queue.shift()
			// 这一段录音的号：重发时带同一个，服务端不会重复识别、重复计时
			const key = `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`
			const goOn = await sendOne(segment.audio, key, mine)
			if (mine !== session || !goOn) break
			pending.value = Math.max(0, pending.value - 1)
		}
	} finally {
		sending = false
		// 还有排着的：中止后马上又开始了一次，新的句子在等上一次的请求回来
		if (queue.length) pump(session)
		else if (phase.value === 'finishing') phase.value = 'idle'
	}
}

/** @returns false = 已经中止，后面的不用发了 */
async function sendOne(audio, key, mine) {
	for (let attempt = 0; ; attempt += 1) {
		let result
		try {
			result = await recognizeSpeech(audio, speechContext(), key)
		} catch (error) {
			if (mine !== session) return false
			const verdict = judgeFailure(error, attempt)
			if (verdict === 'skip') return true
			if (verdict === 'stop') return false
			await sleep(verdict)
			if (mine !== session) return false
			continue
		}
		return mine === session && accept(result)
	}
}

function speechContext() {
	const scope = typeof uploadScope === 'function' ? uploadScope() : null
	const cut = (v) => (v === null || v === undefined || v === '' ? undefined : String(v).slice(0, 128))
	return {
		system_key: cut(scope?.systemId),
		column_key: cut(scope?.columnId),
		field_id: cut(props.field.id),
		field_label: cut(props.field.label)
	}
}

/** 一句识别回来了。@returns false = 已经中止 */
function accept(result) {
	if (result?.billed) forgetSpeechStatus()
	const text = asText(result?.text)
	if (text.trim()) {
		emptyRun = 0
		return append(text)
	}
	emptyRun += 1
	if (emptyRun >= MAX_EMPTY_RUN && phase.value === 'recording') {
		abort('没有听清。请靠近麦克风、在安静一点的地方再试一次。')
		return false
	}
	// 只说了一句就点「完成」、又没识别出来：说一声，不然像是没反应
	if (phase.value === 'finishing' && !queue.length && lastWritten === null) note.value = '没有听清，请再说一遍。'
	return true
}

/**
 * 一句没识别成。
 * @returns 'skip' = 这一句不要了，接着听；'stop' = 已经中止；数字 = 等这么多毫秒再发一次（带同一个号）
 */
function judgeFailure(error, attempt) {
	const denied = billingText(error)
	if (denied) {
		forgetSpeechStatus()
		abort(denied + KEPT)
		return 'stop'
	}
	const body = error?.body && typeof error.body === 'object' ? error.body : {}
	if (error?.code === 'SPEECH_BAD_AUDIO') {
		note.value = '有一句没有识别出来，请再说一遍。'
		return 'skip'
	}
	if (attempt === 0 && error?.code === 'SPEECH_RATE_LIMITED') return Math.min(10, Math.max(1, Number(body.retry_after) || 3)) * 1000
	// 没有业务错误码 = 断网、超时、网关出错；或者服务端说可以重试
	const transient = error?.message !== 'Unauthorized' && (!error?.code || body.retryable === true)
	if (attempt === 0 && transient) return 800
	// 没配密钥、没授权这类：下次点的时候重新问
	forgetSpeechStatus()
	const reason = String(error?.message || '语音识别暂时不可用，请稍后再试').replace(/[。.]?$/, '。')
	abort(reason + (transient ? '没转完的话要再说一遍，' : '') + KEPT)
	return 'stop'
}

/** 接在已有内容后面。@returns false = 已中止 */
function append(text) {
	if (!targetAlive()) {
		abort()
		return false
	}
	const { record, field } = target
	const current = asText(record[field.id])
	if (lastWritten === null) baseValue = record[field.id]
	else if (current !== lastWritten) canRevert = false

	const max = voiceMaxLength(field)
	const { next, full } = appendVoiceText({ current, text, singleLine: singleLine.value, max, continued: lastWritten === current })
	if (next !== current) {
		record[field.id] = next
		lastWritten = next
	}
	if (full) {
		abort(`最多 ${max} 个字，已经填满，后面的没有填入。`)
		return false
	}
	return true
}

// 换了行、换了记录、关了语音输入：麦克风马上放开，没转完的不填
watch([() => props.record, () => props.field, enabled], () => {
	if (phase.value !== 'idle') abort('这一项的内容换了，没转完的语音没有填入。')
	else note.value = ''
}, { flush: 'sync' })

function onHidden() {
	if (document.hidden && phase.value === 'recording') finish('刚才离开了页面，语音输入已停止。')
}

function onPageHide() {
	if (phase.value !== 'idle') abort()
}

onMounted(() => {
	if (!enabled.value) return
	document.addEventListener('visibilitychange', onHidden)
	window.addEventListener('pagehide', onPageHide)
	// 先问好能不能用，点的时候就不用等
	fetchSpeechStatus().catch(() => {})
})

onBeforeUnmount(() => {
	document.removeEventListener('visibilitychange', onHidden)
	window.removeEventListener('pagehide', onPageHide)
	if (phase.value === 'idle') return
	const lostWords = phase.value !== 'starting'
	abort()
	if (lostWords) uni.showToast({ title: '语音输入已停止，没转完的没有填入', icon: 'none', duration: 2500 })
})
</script>

<style scoped lang="scss">
.voice-input {
	margin-top: 8rpx;
	font-size: 26rpx;
	line-height: 1.4;
}

.voice-input__start {
	display: inline-flex;
	align-items: center;
	gap: 8rpx;
	min-height: 72rpx;
	padding: 0 24rpx 0 8rpx;
	color: #1989fa;
}

.voice-input__start:active {
	opacity: 0.6;
}

.voice-input__mic {
	width: 32rpx;
	height: 32rpx;
	background: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Cpath fill='%231989fa' d='M12 15a3.5 3.5 0 0 0 3.5-3.5v-5a3.5 3.5 0 1 0-7 0v5A3.5 3.5 0 0 0 12 15Zm6-3.5a.9.9 0 0 0-1.8 0 4.2 4.2 0 0 1-8.4 0 .9.9 0 0 0-1.8 0 6 6 0 0 0 5.1 5.93V19.6H8.9a.9.9 0 0 0 0 1.8h6.2a.9.9 0 0 0 0-1.8h-2.2v-2.17A6 6 0 0 0 18 11.5Z'/%3E%3C/svg%3E") center / contain no-repeat;
}

.voice-input__live {
	display: flex;
	align-items: center;
	gap: 12rpx;
	min-height: 80rpx;
	padding: 0 12rpx 0 20rpx;
	background: #f0f7ff;
	border-radius: 16rpx;
	box-sizing: border-box;
}

.voice-input__dot {
	flex-shrink: 0;
	width: 16rpx;
	height: 16rpx;
	border-radius: 50%;
	background: #ee0a24;
	opacity: 0.45;
}

.voice-input__dot--on {
	opacity: 1;
	animation: voice-input-pulse 1.1s ease-in-out infinite;
}

.voice-input__state {
	color: #323233;
	white-space: nowrap;
}

.voice-input__level {
	display: flex;
	align-items: center;
	gap: 4rpx;
	height: 28rpx;
}

.voice-input__bar {
	width: 4rpx;
	height: 28rpx;
	border-radius: 2rpx;
	background: #1989fa;
	transition: transform 0.08s linear;
}

.voice-input__time {
	color: #86909c;
	font-variant-numeric: tabular-nums;
}

.voice-input__actions {
	display: flex;
	margin-left: auto;
}

.voice-input__btn {
	min-width: 88rpx;
	height: 80rpx;
	line-height: 80rpx;
	text-align: center;
	color: #646566;
}

.voice-input__btn--done {
	color: #1989fa;
	font-weight: 500;
}

.voice-input__note {
	display: block;
	padding: 4rpx 8rpx 0;
	font-size: 24rpx;
	line-height: 1.5;
	color: #b25a00;
}

@keyframes voice-input-pulse {
	0%,
	100% {
		box-shadow: 0 0 0 0 rgba(238, 10, 36, 0.4);
	}

	50% {
		box-shadow: 0 0 0 10rpx rgba(238, 10, 36, 0);
	}
}
</style>
