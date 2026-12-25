// 语音输入的纯计算部分：分句、降采样、WAV 头、接文字、字数上限、提交拦截。
// 跑法：在 mobile-h5 目录下 node --test utils/voice-input/voice-input.test.mjs（不依赖浏览器）
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { Downsampler, SpeechSegmenter, TARGET_RATE, encodeWav, toBase64 } from './segmenter.js'
import { appendVoiceText, voiceInputEnabled, voiceMaxLength } from './text.js'
import { setVoiceInputPhase, voiceInputBusyMessage } from './busy.js'

const tone = (seconds, rate = TARGET_RATE, amp = 0.3) =>
	Float32Array.from({ length: Math.round(seconds * rate) }, (_, i) => amp * Math.sin((2 * Math.PI * 300 * i) / rate))
const silence = (seconds, rate = TARGET_RATE) => new Float32Array(Math.round(seconds * rate))

test('开关：只认单行 / 多行文本，且 voiceInput 必须是 true', () => {
	const f = (type, voiceInput) => ({ type, specialSettings: { voiceInput } })
	assert.equal(voiceInputEnabled(f('input_text', true)), true)
	assert.equal(voiceInputEnabled(f('textarea', true)), true)
	assert.equal(voiceInputEnabled(f('number', true)), false)
	assert.equal(voiceInputEnabled(f('input_text', false)), false)
	assert.equal(voiceInputEnabled(f('input_text', 'true')), false)
	assert.equal(voiceInputEnabled({ type: 'input_text' }), false)
	assert.equal(voiceInputEnabled(null), false)
})

test('降采样：各种麦克风采样率分块喂，时长都对', () => {
	for (const rate of [8000, 16000, 24000, 44100, 48000]) {
		const down = new Downsampler(rate)
		const input = tone(2, rate)
		let n = 0
		for (let i = 0; i < input.length; i += 4096) n += down.push(input.subarray(i, i + 4096)).length
		assert.ok(Math.abs(n / TARGET_RATE - 2) < 0.001, `${rate}: ${n}`)
	}
})

test('分句：停顿切开，纯静音和太短的声音不送', () => {
	const got = []
	const s = new SpeechSegmenter({ onSegment: (pcm) => got.push(pcm.length / TARGET_RATE) })
	s.push(silence(2)); s.push(tone(1)); s.push(silence(1.5)); s.push(tone(2)); s.push(silence(0.2))
	assert.equal(got.length, 1)
	s.flush()
	assert.equal(got.length, 2)
	assert.ok(got[0] > 1 && got[0] < 1.6, String(got[0]))
	assert.ok(got[1] > 2 && got[1] < 2.6, String(got[1]))
	s.push(tone(0.1)); s.push(silence(1)); s.flush()
	assert.equal(got.length, 2)
})

test('一直说不停：到 45 秒切开，不超过服务端 60 秒上限，不丢音', () => {
	const got = []
	const s = new SpeechSegmenter({ onSegment: (pcm) => got.push(pcm.length / TARGET_RATE) })
	for (let i = 0; i < 100; i += 1) s.push(tone(1))
	s.flush()
	assert.ok(got.length === 3 && got.every((x) => x <= 45.1), got.join())
	assert.ok(Math.abs(got.reduce((a, b) => a + b, 0) - 100) < 0.1)
	// 最长一段的 base64 不超过接口的 280 万字符
	assert.ok(toBase64(encodeWav(new Float32Array(45 * TARGET_RATE))).length < 2800000)
})

test('WAV 头：16 kHz、16 位、单声道、PCM', () => {
	const b = Buffer.from(toBase64(encodeWav(Float32Array.of(0, 1, -1, 2))), 'base64')
	assert.equal(b.toString('latin1', 0, 4) + b.toString('latin1', 8, 16) + b.toString('latin1', 36, 40), 'RIFFWAVEfmt data')
	assert.deepEqual([b.readUInt16LE(20), b.readUInt16LE(22), b.readUInt32LE(24), b.readUInt16LE(34), b.readUInt32LE(40)], [1, 1, 16000, 16, 8])
	assert.deepEqual([44, 46, 48, 50].map((i) => b.readInt16LE(i)), [0, 32767, -32768, 32767])
})

test('接文字：接在已有内容后面，单行两句之间补逗号、去句号', () => {
	const single = (current, text, continued) => appendVoiceText({ current, text, singleLine: true, max: 50, continued }).next
	assert.equal(single('', '张三。', false), '张三')
	assert.equal(single('张三', '李四。', true), '张三，李四')
	assert.equal(single('手填', '李四。', false), '手填李四')
	assert.equal(single('张三', ' \n ', true), '张三')
	assert.equal(appendVoiceText({ current: '第一句。', text: '第二句。', singleLine: false, max: 500, continued: true }).next, '第一句。第二句。')
})

test('字数上限：只截新加的，已有内容超长也不动', () => {
	assert.deepEqual(appendVoiceText({ current: '一二三', text: '四五六', singleLine: true, max: 5, continued: false }), { next: '一二三四五', full: true })
	assert.deepEqual(appendVoiceText({ current: '一二三四五六七', text: '八', singleLine: false, max: 5, continued: false }), { next: '一二三四五六七', full: true })
	const f = (type, maxLength) => ({ type, specialSettings: { maxLength } })
	assert.equal(voiceMaxLength(f('input_text')), 50)
	assert.equal(voiceMaxLength(f('input_text', 20)), 20)
	assert.equal(voiceMaxLength(f('input_text', 0)), 0)
	assert.equal(voiceMaxLength(f('textarea')), 500)
	assert.equal(voiceMaxLength(f('textarea', 2000)), 2000)
})

test('提交拦截：正在录、正在转时有提示，结束后放开', () => {
	const a = {}, b = {}
	assert.equal(voiceInputBusyMessage(), '')
	setVoiceInputPhase(a, 'starting')
	assert.equal(voiceInputBusyMessage(), '')
	setVoiceInputPhase(a, 'finishing')
	assert.match(voiceInputBusyMessage(), /正在转成文字/)
	setVoiceInputPhase(b, 'recording')
	assert.match(voiceInputBusyMessage(), /先点「完成」/)
	setVoiceInputPhase(a, 'idle')
	setVoiceInputPhase(b, 'idle')
	assert.equal(voiceInputBusyMessage(), '')
})
