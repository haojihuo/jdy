/**
 * H5 大文件分片上传。接口见网关 Jdy2ChunkUploadController，电脑端同样的逻辑在 vueweb 的 service/api/oss-chunk.ts。
 *
 *   POST {root}                    → { upload_id, part_size, parts }
 *   POST {root}/{id}/parts/{n}     multipart：part（n 从 1 数）
 *   POST {root}/{id}/complete      → 和直接上传一样的文件记录；可以重复调
 *   DELETE {root}/{id}             放弃
 *
 * 不直接抛 HTTP 错误：返回 { status, body }，由 api/oss.js 按原来的方式解包（401 跳登录、显示服务端原因）。
 */

/** 超过这个大小才分片；小文件照旧一次传完 */
export const CHUNK_THRESHOLD = 8 * 1024 * 1024

/** 手机上同时传 2 片：上行带宽小，再多只会互相抢 */
const PARALLEL = 2
const RETRY_DELAYS = [1000, 2000, 4000, 8000, 15000]
const TIMEOUT = 300000

const ok = (status) => status >= 200 && status < 300
/** 0 = 断网 / 超时 */
const canRetry = (status) => status === 0 || status === 408 || status === 429 || status >= 500

function send(method, url, headers, body, onProgress) {
	return new Promise((resolve) => {
		const xhr = new XMLHttpRequest()
		xhr.open(method, url)
		xhr.timeout = TIMEOUT
		Object.keys(headers).forEach((key) => xhr.setRequestHeader(key, headers[key]))
		if (onProgress && xhr.upload) xhr.upload.onprogress = (e) => onProgress(e.loaded)
		xhr.onload = () => resolve({ status: xhr.status, body: xhr.responseText })
		const lost = () => resolve({ status: 0, body: { message: '网络中断，请重试' } })
		xhr.onerror = lost
		xhr.ontimeout = lost
		xhr.send(body)
	})
}

async function sendWithRetry(make, delays) {
	for (let i = 0; ; i += 1) {
		const res = await make()
		if (!canRetry(res.status) || i >= delays.length) return res
		await new Promise((resolve) => setTimeout(resolve, delays[i]))
	}
}

/**
 * @param {Blob} blob
 * @param {{ root: string, headers: () => Object, fields: Object, onProgress?: (percent: number) => void, retryDelays?: number[] }} options
 *   headers 每次请求现取：传得久时登录凭证可能已经换过
 * @returns {Promise<{ status: number, body: any }>} 成功时是「完成」接口的结果；失败时是出错那一步的结果
 */
export async function uploadBlobInChunks(blob, options) {
	const { root, headers, fields, onProgress } = options
	const delays = options.retryDelays || RETRY_DELAYS

	const started = await send('POST', root, { ...headers(), 'Content-Type': 'application/json' }, JSON.stringify({ ...fields, size: blob.size }))
	if (!ok(started.status)) return started
	const { upload_id: id, part_size: partSize, parts } = JSON.parse(started.body)
	const url = `${root}/${id}`

	const sent = {}
	const report = (n, bytes) => {
		sent[n] = bytes
		if (onProgress) {
			const total = Object.keys(sent).reduce((sum, key) => sum + sent[key], 0)
			onProgress(Math.min(100, Math.round((total / blob.size) * 100)))
		}
	}

	let next = 1
	let failed = null
	const worker = async () => {
		while (!failed && next <= parts) {
			const n = next
			next += 1
			const piece = blob.slice((n - 1) * partSize, Math.min(n * partSize, blob.size))
			const res = await sendWithRetry(() => {
				const form = new FormData()
				form.append('part', piece, 'part.bin')
				// loaded 含表单头，不能超过这一片本身的大小
				return send('POST', `${url}/parts/${n}`, headers(), form, (loaded) => report(n, Math.min(loaded, piece.size)))
			}, delays)
			if (!ok(res.status)) failed = failed || res
			else report(n, piece.size)
		}
	}
	await Promise.all(Array.from({ length: PARALLEL }, worker))

	const done = failed || (await sendWithRetry(() => send('POST', `${url}/complete`, headers(), null), delays))
	if (!ok(done.status)) send('DELETE', url, headers(), null)
	return done
}
