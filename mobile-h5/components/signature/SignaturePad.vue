<template>
	<view class="signature-pad">
		<!-- #ifdef H5 -->
		<!-- H5：自己建原生 <canvas>（uni 的 <canvas> 在 H5 是 uni-canvas 包装，id 落在外层、还会全局改写 2d 上下文做 hidpi，和这里的 dpr 缩放冲突） -->
		<view ref="h5HostRef" class="signature-pad__host" />
		<!-- #endif -->
		<!-- #ifndef H5 -->
		<canvas
			type="2d"
			id="signaturePadCanvas"
			class="signature-pad__canvas"
			@touchstart.stop.prevent="onTouchStart"
			@touchmove.stop.prevent="onTouchMove"
			@touchend.stop.prevent="onTouchEnd"
			@mousedown.stop.prevent="onMouseDown"
			@mousemove.stop.prevent="onMouseMove"
			@mouseup.stop.prevent="onMouseUp"
			@mouseleave.stop.prevent="onMouseUp"
		/>
		<!-- #endif -->
	</view>
</template>

<script setup>
import { ref, getCurrentInstance, onBeforeUnmount } from 'vue'

const emit = defineEmits(['change'])

const componentInstance = getCurrentInstance()
const hasSignature = ref(false)

let canvasNode = null
let ctx = null
let isDrawing = false
let lastX = 0
let lastY = 0
let canvasWidth = 0
let canvasHeight = 0

const getPoint = (e) => {
	const touch = e.touches?.[0] || e.changedTouches?.[0]
	if (touch) {
		return { x: touch.x, y: touch.y }
	}

	if (canvasNode?.getBoundingClientRect) {
		const rect = canvasNode.getBoundingClientRect()
		const clientX = e.clientX ?? e.detail?.x ?? e.offsetX ?? 0
		const clientY = e.clientY ?? e.detail?.y ?? e.offsetY ?? 0
		return {
			x: clientX - rect.left,
			y: clientY - rect.top
		}
	}

	return {
		x: e.offsetX ?? e.detail?.x ?? 0,
		y: e.offsetY ?? e.detail?.y ?? 0
	}
}

const drawLine = (x, y) => {
	ctx.beginPath()
	ctx.moveTo(lastX, lastY)
	ctx.lineTo(x, y)
	ctx.stroke()
	lastX = x
	lastY = y
	if (!hasSignature.value) {
		setHasSignature(true)
	}
}

const setupCanvas = (node, width, height) => {
	canvasNode = node
	ctx = canvasNode.getContext('2d')

	const dpr = uni.getSystemInfoSync().pixelRatio || 1
	canvasWidth = width
	canvasHeight = height
	canvasNode.width = canvasWidth * dpr
	canvasNode.height = canvasHeight * dpr
	ctx.scale(dpr, dpr)

	ctx.fillStyle = '#fff'
	ctx.fillRect(0, 0, canvasWidth, canvasHeight)
	ctx.strokeStyle = '#000'
	ctx.lineWidth = 2
	ctx.lineCap = 'round'
	ctx.lineJoin = 'round'

	setHasSignature(false)
}

// #ifdef H5
const h5HostRef = ref(null)
let h5Canvas = null
let h5ResizeObserver = null

function resolveHostEl() {
	const host = h5HostRef.value
	return host?.$el || host || null
}

function h5PointFromEvent(e) {
	const rect = h5Canvas.getBoundingClientRect()
	return { x: e.clientX - rect.left, y: e.clientY - rect.top }
}

function h5SizeCanvas() {
	const host = resolveHostEl()
	if (!host || !h5Canvas) return
	const rect = host.getBoundingClientRect()
	const width = Math.round(rect.width)
	const height = Math.round(rect.height)
	if (!width || !height) return
	if (width === canvasWidth && height === canvasHeight && ctx) return
	// 尺寸变化（弹层动画结束、横竖屏切换）会清空画布：已签内容按旧图重绘
	const snapshot = hasSignature.value && canvasWidth ? h5Canvas.toDataURL('image/png') : ''
	const dpr = Math.min(window.devicePixelRatio || 1, 3)
	canvasWidth = width
	canvasHeight = height
	h5Canvas.width = Math.round(width * dpr)
	h5Canvas.height = Math.round(height * dpr)
	ctx = h5Canvas.getContext('2d')
	ctx.setTransform(dpr, 0, 0, dpr, 0, 0)
	ctx.fillStyle = '#fff'
	ctx.fillRect(0, 0, width, height)
	ctx.strokeStyle = '#000'
	ctx.lineWidth = 2.5
	ctx.lineCap = 'round'
	ctx.lineJoin = 'round'
	if (snapshot) {
		const img = new Image()
		img.onload = () => ctx && ctx.drawImage(img, 0, 0, width, height)
		img.src = snapshot
	}
}

function h5OnPointerDown(e) {
	if (!ctx) h5SizeCanvas()
	if (!ctx) return
	e.preventDefault()
	try { h5Canvas.setPointerCapture(e.pointerId) } catch (err) { /* 老浏览器 */ }
	isDrawing = true
	const p = h5PointFromEvent(e)
	lastX = p.x
	lastY = p.y
	// 点一下也留个点
	ctx.beginPath()
	ctx.arc(p.x, p.y, ctx.lineWidth / 2, 0, Math.PI * 2)
	ctx.fillStyle = '#000'
	ctx.fill()
	ctx.fillStyle = '#fff'
}

function h5OnPointerMove(e) {
	if (!isDrawing || !ctx) return
	e.preventDefault()
	const events = typeof e.getCoalescedEvents === 'function' ? e.getCoalescedEvents() : null
	const list = events && events.length ? events : [e]
	list.forEach((ev) => {
		const p = h5PointFromEvent(ev)
		drawLine(p.x, p.y)
	})
}

function h5OnPointerUp(e) {
	if (!isDrawing) return
	isDrawing = false
	try { h5Canvas.releasePointerCapture(e.pointerId) } catch (err) { /* ignore */ }
}

function h5Init() {
	const host = resolveHostEl()
	if (!host) return
	if (!h5Canvas) {
		h5Canvas = document.createElement('canvas')
		h5Canvas.className = 'signature-pad__h5canvas'
		// touch-action:none 阻止滚动/双指缩放抢走手势；不支持 Pointer Events 的老 iOS（<13）退回 touch 事件
		h5Canvas.style.cssText = 'display:block;width:100%;height:100%;touch-action:none;-webkit-user-select:none;user-select:none;'
		if (window.PointerEvent) {
			h5Canvas.addEventListener('pointerdown', h5OnPointerDown)
			h5Canvas.addEventListener('pointermove', h5OnPointerMove)
			h5Canvas.addEventListener('pointerup', h5OnPointerUp)
			h5Canvas.addEventListener('pointercancel', h5OnPointerUp)
		} else {
			const wrap = (fn) => (ev) => {
				const t = ev.touches?.[0] || ev.changedTouches?.[0]
				if (!t) return
				ev.preventDefault()
				fn({ clientX: t.clientX, clientY: t.clientY, pointerId: 0, preventDefault() {} })
			}
			h5Canvas.addEventListener('touchstart', wrap(h5OnPointerDown), { passive: false })
			h5Canvas.addEventListener('touchmove', wrap(h5OnPointerMove), { passive: false })
			h5Canvas.addEventListener('touchend', () => { isDrawing = false })
		}
		host.appendChild(h5Canvas)
		canvasNode = h5Canvas
		if (typeof ResizeObserver !== 'undefined') {
			h5ResizeObserver = new ResizeObserver(() => h5SizeCanvas())
			h5ResizeObserver.observe(host)
		}
	}
	canvasWidth = 0
	canvasHeight = 0
	ctx = null
	h5SizeCanvas()
	setHasSignature(false)
}

onBeforeUnmount(() => {
	if (h5ResizeObserver) h5ResizeObserver.disconnect()
	h5ResizeObserver = null
	h5Canvas = null
	ctx = null
})
// #endif

const init = () => {
	// #ifdef H5
	h5Init()
	return
	// #endif
	if (!componentInstance) return

	const query = uni.createSelectorQuery().in(componentInstance)
	query.select('#signaturePadCanvas')
		.fields({ node: true, size: true })
		.exec((res) => {
			if (res[0]?.node && res[0].width && res[0].height) {
				setupCanvas(res[0].node, res[0].width, res[0].height)
				return
			}

			// H5 兜底：部分环境下 fields({ node: true }) 拿不到节点
			// #ifdef H5
			const el = document.getElementById('signaturePadCanvas')
			if (el) {
				const rect = el.getBoundingClientRect()
				const width = rect.width || el.clientWidth || 300
				const height = rect.height || el.clientHeight || 200
				setupCanvas(el, width, height)
			}
			// #endif
		})
}

const setHasSignature = (value) => {
	hasSignature.value = value
	emit('change', value)
}

const onTouchStart = (e) => {
	if (!ctx) return
	isDrawing = true
	const { x, y } = getPoint(e)
	lastX = x
	lastY = y
}

const onTouchMove = (e) => {
	if (!isDrawing || !ctx) return
	const { x, y } = getPoint(e)
	drawLine(x, y)
}

const onTouchEnd = () => {
	isDrawing = false
}

const onMouseDown = (e) => {
	if (!ctx) return
	isDrawing = true
	const { x, y } = getPoint(e)
	lastX = x
	lastY = y
}

const onMouseMove = (e) => {
	if (!isDrawing || !ctx) return
	const { x, y } = getPoint(e)
	drawLine(x, y)
}

const onMouseUp = () => {
	isDrawing = false
}

const clear = () => {
	if (!ctx || !canvasNode) return
	ctx.clearRect(0, 0, canvasWidth, canvasHeight)
	ctx.fillStyle = '#fff'
	ctx.fillRect(0, 0, canvasWidth, canvasHeight)
	ctx.strokeStyle = '#000'
	setHasSignature(false)
}

const exportBase64 = () => {
	return new Promise((resolve, reject) => {
		if (!hasSignature.value) {
			reject(new Error('请先签署您的姓名'))
			return
		}
		if (!canvasNode) {
			reject(new Error('签名板未就绪'))
			return
		}

		if (typeof canvasNode.toDataURL === 'function') {
			resolve(canvasNode.toDataURL('image/png'))
			return
		}

		uni.canvasToTempFilePath({
			canvas: canvasNode,
			success: (res) => {
				// #ifdef MP
				uni.getFileSystemManager().readFile({
					filePath: res.tempFilePath,
					encoding: 'base64',
					success: (fileRes) => {
						resolve(`data:image/png;base64,${fileRes.data}`)
					},
					fail: reject
				})
				// #endif
				// #ifndef MP
				resolve(res.tempFilePath)
				// #endif
			},
			fail: reject
		})
	})
}

const confirm = () => exportBase64()

defineExpose({
	init,
	clear,
	confirm,
	hasSignature
})
</script>

<style scoped>
.signature-pad {
	width: 100%;
	height: 100%;
}

.signature-pad__host {
	width: 100%;
	height: 100%;
}

.signature-pad__canvas {
	width: 100%;
	height: 100%;
	display: block;
}
</style>
