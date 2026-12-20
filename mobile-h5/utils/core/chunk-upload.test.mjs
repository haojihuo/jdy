// H5 分片上传。跑法：node --test mobile-h5/utils/core/chunk-upload.test.mjs
import assert from 'node:assert/strict'
import test, { beforeEach } from 'node:test'
import { readFileSync } from 'node:fs'

const src = readFileSync(new URL('./chunk-upload.js', import.meta.url), 'utf8')
const { uploadBlobInChunks } = await import('data:text/javascript,' + encodeURIComponent(src))

let parts, calls, fail, inFlight, peak
globalThis.XMLHttpRequest = class {
	upload = {}
	open(method, url) { this.key = `${method} ${url.replace('/u', '')}` }
	setRequestHeader() {}
	async send(body) {
		calls.push(this.key)
		peak = Math.max(peak, ++inFlight)
		await new Promise((r) => setTimeout(r, 2))
		inFlight--
		const status = fail.get(this.key)
		if (status !== undefined) {
			if (status === 0 || status >= 500) fail.delete(this.key)
			if (status === 0) return this.onerror()
			Object.assign(this, { status, responseText: '{"message":"额度不足"}' })
			return this.onload()
		}
		const m = /parts\/(\d+)$/.exec(this.key)
		if (m) parts.set(+m[1], await body.get('part').text())
		const reply = this.key === 'POST ' ? { upload_id: 'x', part_size: 10, parts: Math.ceil(JSON.parse(body).size / 10) } : { id: 7 }
		Object.assign(this, { status: 200, responseText: JSON.stringify(reply) })
		this.onload()
	}
}
beforeEach(() => { parts = new Map(); calls = []; fail = new Map(); inFlight = 0; peak = 0 })

const text = Array.from({ length: 73 }, (_, i) => i % 10).join('')
const run = (onProgress) => uploadBlobInChunks(new Blob([text]), { root: '/u', headers: () => ({}), fields: { filename: 'a.zip' }, retryDelays: [1, 1], onProgress })
const joined = () => [...parts.keys()].sort((a, b) => a - b).map((n) => parts.get(n)).join('')

test('拼起来和原文件一样，最多 2 片同时传，进度到 100', async () => {
	const seen = []
	const res = await run((p) => seen.push(p))
	assert.equal(res.status, 200)
	assert.equal(JSON.parse(res.body).id, 7)
	assert.equal(joined(), text)
	assert.ok(peak <= 2)
	assert.equal(seen.at(-1), 100)
})
test('断网、502、完成的回应丢失都会重试', async () => {
	fail.set('POST /x/parts/2', 0).set('POST /x/parts/3', 502).set('POST /x/complete', 504)
	assert.equal((await run()).status, 200)
	assert.equal(joined(), text)
})
test('额度不足：开始就返回原因，不传任何内容', async () => {
	fail.set('POST ', 402)
	const res = await run()
	assert.equal(res.status, 402)
	assert.match(res.body, /额度不足/)
	assert.deepEqual(calls, ['POST '])
})
test('一片彻底失败：停止并放弃会话', async () => {
	fail.set('POST /x/parts/1', 403)
	assert.equal((await run()).status, 403)
	assert.ok(parts.size < 7)
	assert.ok(calls.includes('DELETE /x'))
})
