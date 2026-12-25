import { Downsampler, SpeechSegmenter, TARGET_RATE, encodeWav, toBase64 } from './segmenter.js'

/**
 * 语音输入的录音（只在 H5 用）：开麦克风 → 降到 16 kHz → 交给 SpeechSegmenter 切句 → 每句一个 WAV（base64）回调出去。
 * 底子是电脑端 vueweb/src/views/voice-input/runtime/recorder.ts，手机上多处理几件事：
 *  - AudioContext 要在点击的那一下里建好并 resume（iOS 出了手势就一直是 suspended），所以拆成 prepare() + start()；
 *  - 来电、别的 App 占用麦克风：音轨 mute / AudioContext interrupted，过一会儿没恢复就当断了；
 *  - 有的内置浏览器给了权限却不送声音数据：几秒没有数据也当断了。
 * 不用 MediaRecorder：iOS 出 mp4、安卓出 webm，服务端都不收；直接取采样自己拼 WAV，各家一样。
 * 用 ScriptProcessorNode 取采样：所有浏览器都有，不用另外加载模块文件。录音只在内存里过一遍，这里不留。
 */

/** 声音中断后等多久还没恢复就停（毫秒） */
const INTERRUPT_GRACE = 1500
/** 开始录以后多久没有收到任何声音数据就停（毫秒） */
const NO_DATA_LIMIT = 4000

/** reason：insecure 不是 HTTPS / unsupported 浏览器不支持 / denied 没权限 / no-device 没麦克风 / busy 被占用 / unknown */
export class VoiceRecorderError extends Error {
	constructor(reason) {
		super(`voice recorder: ${reason}`)
		this.name = 'VoiceRecorderError'
		this.reason = reason
	}
}

function failureOf(error) {
	const name = String(error?.name || '')
	if (name === 'NotAllowedError' || name === 'SecurityError' || name === 'PermissionDeniedError') return 'denied'
	if (name === 'NotFoundError' || name === 'DevicesNotFoundError' || name === 'OverconstrainedError') return 'no-device'
	if (name === 'NotReadableError' || name === 'TrackStartError' || name === 'AbortError') return 'busy'
	return 'unknown'
}

function audioContextCtor() {
	return window.AudioContext || window.webkitAudioContext || null
}

/** 这个浏览器、这个页面能不能录音（不弹权限框）；能录回 null */
export function voiceRecorderSupport() {
	if (typeof window === 'undefined' || typeof navigator === 'undefined') return 'unsupported'
	if (!navigator.mediaDevices?.getUserMedia) return window.isSecureContext === false ? 'insecure' : 'unsupported'
	if (!audioContextCtor()) return 'unsupported'
	return null
}

let activeStop = null

/**
 * 同一时间只让一个输入框在听：登记自己的「停」，正在听的那个先被停掉。
 * @returns 「我不听了」——只在登记的还是自己时才清掉
 */
export function claimMicrophone(stop) {
	const previous = activeStop
	activeStop = stop
	previous?.()
	return () => {
		if (activeStop === stop) activeStop = null
	}
}

/**
 * handlers：onSegment({ audio, seconds })、onLevel(0～1)、onSpeaking(boolean)、
 * onIdle() 很久没人说话、onLost() 麦克风中途断了（来电、拔耳机、系统收回权限、没有声音数据）
 */
export class VoiceRecorder {
	constructor(handlers) {
		this.handlers = handlers
		this.stream = null
		this.context = null
		this.nodes = []
		this.segmenter = null
		this.timers = []
		this.stopped = false
	}

	/** 在点击事件里同步调用：建好 AudioContext 并 resume */
	prepare() {
		if (this.context || this.stopped) return
		try {
			this.context = new (audioContextCtor())()
			if (this.context.state !== 'running') this.context.resume().catch(() => {})
		} catch {
			this.context = null // start() 里再建一次，还不行才报错
		}
	}

	/** 开始录。失败抛 VoiceRecorderError；权限框还开着时被 stop() 了就悄悄结束。 */
	async start() {
		const unsupported = voiceRecorderSupport()
		if (unsupported) {
			this.stop(false)
			throw new VoiceRecorderError(unsupported)
		}

		let stream
		try {
			stream = await navigator.mediaDevices.getUserMedia({
				audio: { channelCount: 1, echoCancellation: true, noiseSuppression: true, autoGainControl: true },
				video: false
			})
		} catch (error) {
			this.stop(false)
			throw new VoiceRecorderError(failureOf(error))
		}
		if (this.stopped) {
			stream.getTracks().forEach((t) => t.stop())
			return
		}
		this.stream = stream

		try {
			this.prepare()
			this.connect(stream)
		} catch {
			this.stop(false)
			throw new VoiceRecorderError('unknown')
		}
	}

	connect(stream) {
		const context = this.context
		if (context.state !== 'running') context.resume().catch(() => {})

		const down = new Downsampler(context.sampleRate, TARGET_RATE)
		const segmenter = new SpeechSegmenter({
			onSegment: (pcm) => this.handlers.onSegment({ audio: toBase64(encodeWav(pcm)), seconds: pcm.length / TARGET_RATE }),
			onLevel: (level) => this.handlers.onLevel?.(level),
			onSpeaking: (speaking) => this.handlers.onSpeaking?.(speaking),
			onIdle: () => this.handlers.onIdle?.()
		})
		this.segmenter = segmenter

		const source = context.createMediaStreamSource(stream)
		const processor = context.createScriptProcessor(4096, 1, 1)
		// 处理节点要接到输出上才会被驱动；中间垫一个音量为 0 的节点，免得把麦克风的声音放出来
		const sink = context.createGain()
		sink.gain.value = 0
		let gotData = false
		processor.onaudioprocess = (event) => {
			if (this.stopped) return
			gotData = true
			segmenter.push(down.push(event.inputBuffer.getChannelData(0)))
		}
		source.connect(processor)
		processor.connect(sink)
		sink.connect(context.destination)
		this.nodes = [source, processor, sink]

		const lost = () => {
			if (!this.stopped) this.handlers.onLost?.()
		}
		const lostUnless = (recovered, delay) => {
			this.timers.push(setTimeout(() => {
				if (!recovered()) lost()
			}, delay))
		}
		stream.getAudioTracks().forEach((track) => {
			track.addEventListener('ended', lost)
			track.addEventListener('mute', () => lostUnless(() => !track.muted, INTERRUPT_GRACE))
		})
		context.onstatechange = () => {
			if (this.stopped || context.state === 'running') return
			context.resume().catch(() => {})
			lostUnless(() => context.state === 'running', INTERRUPT_GRACE)
		}
		lostUnless(() => gotData, NO_DATA_LIMIT)
	}

	/**
	 * 停止录音并放开麦克风（可重复调用）。
	 * @param flush 正在说的这一句要不要收尾送出去（点「完成」时要；取消、出错时不要）
	 */
	stop(flush = true) {
		if (this.stopped) return
		if (flush) this.segmenter?.flush()
		this.stopped = true
		this.timers.forEach(clearTimeout)
		this.nodes.forEach((node) => {
			node.onaudioprocess = null
			try {
				node.disconnect()
			} catch {
				// 已经断开
			}
		})
		this.stream?.getTracks().forEach((t) => t.stop())
		const context = this.context
		if (context) {
			context.onstatechange = null
			if (context.state !== 'closed') context.close().catch(() => {})
		}
		this.timers = []
		this.nodes = []
		this.stream = null
		this.context = null
		this.segmenter = null
	}
}
