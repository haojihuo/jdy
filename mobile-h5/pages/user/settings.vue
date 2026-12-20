<template>
	<scroll-view scroll-y class="page-scroll" enable-flex :style="scrollStyle">
		<view class="page" :style="pageStyle">
		<view class="profile-card">
			<view class="avatar-block" @click="onChangeAvatar">
				<view class="avatar-wrap">
					<app-image
						class="avatar-img"
						:key="avatarUrl"
						:src="avatarUrl"
						mode="aspectFill"
					/>
					<view class="avatar-camera">
						<app-image
							class="avatar-camera-icon"
							src="/static/images/settings-camera.svg"
							mode="aspectFit"
							:preview="false"
						/>
					</view>
				</view>
				<text class="avatar-tip">点击修改头像</text>
			</view>

			<view class="profile-info">
				<view class="profile-name-row">
					<text class="profile-name">{{ displayName }}</text>
					<view v-if="memberTag" class="profile-tag">
						<text class="profile-tag-text">{{ memberTag }}</text>
					</view>
				</view>

				<view class="info-row">
					<app-image
						class="info-icon"
						src="/static/images/settings-user.svg"
						mode="aspectFit"
						:preview="false"
					/>
					<text class="info-text">登录账号：{{ loginAccount }}</text>
				</view>
				<view class="info-row">
					<app-image
						class="info-icon"
						src="/static/images/settings-phone.svg"
						mode="aspectFit"
						:preview="false"
					/>
					<text class="info-text">手机号：{{ maskedPhone }}</text>
				</view>
				<view class="info-row">
					<app-image
						class="info-icon"
						src="/static/images/settings-org.svg"
						mode="aspectFit"
						:preview="false"
					/>
					<text class="info-text">所属机构：{{ organizationName }}</text>
				</view>
			</view>
		</view>

		<view class="action-card">
			<view class="action-item" @click="onChangePassword">
				<view class="action-icon action-icon--lock">
					<app-image
						class="action-icon-img"
						src="/static/images/settings-lock.svg"
						mode="aspectFit"
						:preview="false"
					/>
				</view>
				<view class="action-content">
					<text class="action-title">修改密码</text>
					<text class="action-desc">定期修改密码，保障账号安全</text>
				</view>
				<text class="action-arrow">›</text>
			</view>

			<view class="action-divider" />

			<view class="action-item" @click="onSwitchAccount">
				<view class="action-icon action-icon--switch">
					<app-image
						class="action-icon-img"
						src="/static/images/settings-switch.svg"
						mode="aspectFit"
						:preview="false"
					/>
				</view>
				<view class="action-content">
					<text class="action-title">切换账号</text>
					<text class="action-desc">退出当前账号并重新登录</text>
				</view>
				<text class="action-arrow">›</text>
			</view>
		</view>

		</view>
	</scroll-view>

	<view v-if="cropVisible" :class="isDesktopCrop ? 'crop-modal-mask' : 'crop-mask'" @touchmove.stop.prevent>
		<view :class="isDesktopCrop ? 'crop-modal' : 'crop-mobile'">
			<view v-if="isDesktopCrop" class="crop-modal-header">
				<text class="crop-modal-title">裁剪头像</text>
				<text class="crop-modal-close" @click="cancelCrop">×</text>
			</view>
			<view v-else class="crop-bar">
				<text class="crop-bar-btn" @click="cancelCrop">取消</text>
				<text class="crop-bar-title">裁剪头像</text>
				<text class="crop-bar-btn crop-bar-btn--primary" :class="{ 'crop-bar-btn--disabled': uploadingAvatar }" @click="confirmCrop">完成</text>
			</view>

			<view v-if="isDesktopCrop" class="crop-modal-body">
				<view class="crop-viewport crop-viewport--desktop" :style="cropViewportStyle">
					<view
						class="crop-canvas"
						@touchstart.stop="onCropTouchStart"
						@touchmove.stop.prevent="onCropTouchMove"
						@touchend.stop="onCropTouchEnd"
						@touchcancel.stop="onCropTouchEnd"
						@mousedown.stop="onCropMouseDown"
						@mousemove.stop.prevent="onCropMouseMove"
						@mouseup.stop="onCropMouseUp"
						@mouseleave.stop="onCropMouseUp"
						@wheel.stop.prevent="onCropWheel"
					>
						<image
							class="crop-image"
							:src="cropSrc"
							:style="cropImageStyle"
							mode="scaleToFill"
						/>
					</view>
					<view class="crop-shade crop-shade--top" :style="cropShadeTopStyle" />
					<view class="crop-shade crop-shade--bottom" :style="cropShadeBottomStyle" />
					<view class="crop-shade crop-shade--left" :style="cropShadeLeftStyle" />
					<view class="crop-shade crop-shade--right" :style="cropShadeRightStyle" />
					<view class="crop-frame crop-frame--desktop" :style="cropFrameBoxStyle" />
				</view>

				<view class="crop-desktop-tools">
					<view class="crop-hints">
						<text class="crop-hint">拖动图片调整位置，滚轮或按钮缩放</text>
						<text class="crop-hint">裁剪区域为正方形，确认后将上传 jpg 格式头像（不超过 500kb）</text>
					</view>
					<view class="crop-zoom-btns">
						<view class="crop-zoom-btn" @click="zoomCrop(-0.1)">−</view>
						<view class="crop-zoom-btn" @click="zoomCrop(0.1)">+</view>
					</view>
				</view>
			</view>

			<template v-else>
				<view class="crop-viewport crop-viewport--mobile" :style="cropViewportStyle">
					<view
						class="crop-canvas"
						@touchstart.stop="onCropTouchStart"
						@touchmove.stop.prevent="onCropTouchMove"
						@touchend.stop="onCropTouchEnd"
						@touchcancel.stop="onCropTouchEnd"
					>
						<image
							class="crop-image"
							:src="cropSrc"
							:style="cropImageStyle"
							mode="scaleToFill"
						/>
					</view>
					<view class="crop-shade crop-shade--top" :style="cropShadeTopStyle" />
					<view class="crop-shade crop-shade--bottom" :style="cropShadeBottomStyle" />
					<view class="crop-shade crop-shade--left" :style="cropShadeLeftStyle" />
					<view class="crop-shade crop-shade--right" :style="cropShadeRightStyle" />
					<view class="crop-frame-corners" :style="cropFrameBoxStyle">
						<view class="crop-corner crop-corner--tl" />
						<view class="crop-corner crop-corner--tr" />
						<view class="crop-corner crop-corner--bl" />
						<view class="crop-corner crop-corner--br" />
					</view>
				</view>

				<scroll-view scroll-y class="crop-mobile-scroll" :style="cropMobileScrollStyle">
					<text class="crop-tip-below">拖动或缩放图片，调整到合适位置</text>

					<view class="crop-preview-card">
						<text class="crop-preview-title">头像预览</text>
						<view class="crop-preview-circle">
							<image
								v-if="cropPreviewUrl"
								class="crop-preview-img"
								:src="cropPreviewUrl"
								mode="aspectFill"
							/>
						</view>
						<text class="crop-preview-sub">圆形头像效果预览</text>
					</view>

					<view v-if="cropTab === 'rotate'" class="crop-panel-section">
						<text class="crop-panel-label">旋转图片</text>
						<view class="crop-ruler">
							<text class="crop-ruler-end">-45°</text>
							<view class="crop-ruler-main">
								<view class="crop-ruler-line" />
								<view class="crop-ruler-marks">
									<view v-for="mark in cropRulerMarks" :key="mark" class="crop-ruler-mark" />
								</view>
								<view class="crop-ruler-indicator" :style="cropRotateIndicatorStyle" />
								<slider
									class="crop-ruler-slider"
									:min="-45"
									:max="45"
									:step="1"
									:value="cropRotate"
									activeColor="transparent"
									backgroundColor="transparent"
									block-color="#409eff"
									block-size="14"
									@changing="onRotateChanging"
									@change="onRotateChange"
								/>
							</view>
							<text class="crop-ruler-end">45°</text>
						</view>
					</view>

					<view v-else-if="cropTab === 'zoom'" class="crop-panel-section">
						<text class="crop-panel-label">缩放图片</text>
						<view class="crop-zoom-control">
							<view class="crop-zoom-btn-lg" @click="zoomCrop(-0.1)">−</view>
							<text class="crop-zoom-value">{{ cropZoomPercent }}%</text>
							<view class="crop-zoom-btn-lg" @click="zoomCrop(0.1)">+</view>
						</view>
					</view>
				</scroll-view>

				<view class="crop-tabs">
					<view
						class="crop-tab"
						:class="{ 'crop-tab--active': cropTab === 'rotate' }"
						@click="cropTab = 'rotate'"
					>
						<text class="crop-tab-icon">↻</text>
						<text class="crop-tab-text">旋转</text>
					</view>
					<view
						class="crop-tab"
						:class="{ 'crop-tab--active': cropTab === 'zoom' }"
						@click="cropTab = 'zoom'"
					>
						<text class="crop-tab-icon">⤢</text>
						<text class="crop-tab-text">缩放</text>
					</view>
					<view class="crop-tab" @click="resetCropTransform">
						<text class="crop-tab-icon">⟲</text>
						<text class="crop-tab-text">重置</text>
					</view>
				</view>
			</template>

			<view v-if="isDesktopCrop" class="crop-modal-footer">
				<button class="crop-footer-btn crop-footer-btn--ghost" :disabled="uploadingAvatar" @click="cancelCrop">取消</button>
				<button class="crop-footer-btn crop-footer-btn--primary" :disabled="uploadingAvatar" @click="confirmCrop">确认上传</button>
			</view>
		</view>

		<view v-if="uploadingAvatar" class="crop-upload-mask" @touchmove.stop.prevent @click.stop>
			<view class="crop-upload-box">
				<view class="crop-upload-spinner" />
				<text class="crop-upload-text">上传中…</text>
			</view>
		</view>
	</view>
</template>

<script setup>
import { computed, ref } from 'vue'
import { onLoad, onShow } from '@dcloudio/uni-app'
import { useUserStore } from '@/store/user.js'
import { useMenuStore } from '@/store/menu.js'
import { useSubscriptionStore } from '@/store/subscription.js'
import { useSystemStore } from '@/store/system.js'
import { logout } from '@/api/auth.js'
import { clearOrgServiceCache } from '@/utils/org/org-service.js'
import { redirectAfterLogout, CHANGE_PASSWORD_PATH } from '@/router/guard.js'
import { uploadAvatar } from '@/api/avatar.js'
import {
	getCachedAvatarUrl,
	chooseAvatarImage,
	getAvatarImageInfo,
	getInitialCropTransform,
	clampCropTransform,
	buildAvatarBlobFromCrop,
	appendAvatarUrlCacheBuster
} from '@/utils/ui/avatar.js'

const windowHeight = ref(0)
const windowWidth = ref(0)

const userStore = useUserStore()
const menuStore = useMenuStore()
const subscriptionStore = useSubscriptionStore()
const systemStore = useSystemStore()

const switchingAccount = ref(false)
const uploadingAvatar = ref(false)
const cropVisible = ref(false)
const cropSrc = ref('')
const cropFrame = ref(280)
const cropViewportW = ref(320)
const cropViewportH = ref(400)
const cropImgW = ref(0)
const cropImgH = ref(0)
const cropScale = ref(1)
const cropOffsetX = ref(0)
const cropOffsetY = ref(0)
const cropRotate = ref(0)
const cropTab = ref('rotate')
const cropPreviewUrl = ref('')

const cropRulerMarks = [1, 2, 3, 4, 5, 6, 7, 8, 9]

let cropTouchMode = ''
let cropTouchStartX = 0
let cropTouchStartY = 0
let cropTouchStartOffsetX = 0
let cropTouchStartOffsetY = 0
let cropTouchStartScale = 1
let cropTouchStartDistance = 0
let cropMouseDragging = false
let cropInitialSnapshot = null
let cropPreviewTimer = null

const avatarUrl = computed(() => getCachedAvatarUrl(userStore.avatarUrl))

const isDesktopCrop = computed(() => windowWidth.value >= 768)

function updateWindowHeight() {
	const info = uni.getSystemInfoSync()
	windowHeight.value = info.windowHeight || 0
	windowWidth.value = info.windowWidth || 0
}

onLoad(updateWindowHeight)

onShow(updateWindowHeight)

const scrollStyle = computed(() => {
	if (!windowHeight.value) return {}
	return { height: `${windowHeight.value}px` }
})

const pageStyle = computed(() => {
	if (!windowHeight.value) return {}
	return { minHeight: `${windowHeight.value}px` }
})

const displayName = computed(() => {
	const info = userStore.userInfo || {}
	return info.name || info.realname || info.username || info.nickname || '—'
})

const loginAccount = computed(() => {
	const info = userStore.userInfo || {}
	return info.username || info.name || info.realname || info.mobile || info.phone || '—'
})

const memberTag = computed(() => {
	const info = userStore.userInfo || {}
	return info.identity || '企业成员'
})

const organizationName = computed(() => {
	const info = userStore.userInfo || {}
	return info.companyName
		|| info.company_name
		|| userStore.companyInfo?.name
		|| userStore.companyInfo?.company_name
		|| '—'
})

function maskPhone(phone) {
	const text = String(phone || '').trim()
	if (!text) return '—'
	if (text.length < 7) return text
	return `${text.slice(0, 3)}****${text.slice(-4)}`
}

const maskedPhone = computed(() => {
	const info = userStore.userInfo || {}
	const phone = info.tel || info.mobile || info.phone || ''
	return maskPhone(phone)
})

const cropBoxLeft = computed(() => (cropViewportW.value - cropFrame.value) / 2)
const cropBoxTop = computed(() => (cropViewportH.value - cropFrame.value) / 2)

const cropViewportStyle = computed(() => ({
	width: `${cropViewportW.value}px`,
	height: `${cropViewportH.value}px`
}))

const cropFrameBoxStyle = computed(() => ({
	width: `${cropFrame.value}px`,
	height: `${cropFrame.value}px`,
	left: `${cropBoxLeft.value}px`,
	top: `${cropBoxTop.value}px`
}))

const cropShadeTopStyle = computed(() => ({
	height: `${cropBoxTop.value}px`
}))

const cropShadeBottomStyle = computed(() => ({
	top: `${cropBoxTop.value + cropFrame.value}px`,
	height: `${Math.max(0, cropViewportH.value - cropBoxTop.value - cropFrame.value)}px`
}))

const cropShadeLeftStyle = computed(() => ({
	top: `${cropBoxTop.value}px`,
	width: `${cropBoxLeft.value}px`,
	height: `${cropFrame.value}px`
}))

const cropShadeRightStyle = computed(() => ({
	top: `${cropBoxTop.value}px`,
	left: `${cropBoxLeft.value + cropFrame.value}px`,
	width: `${Math.max(0, cropViewportW.value - cropBoxLeft.value - cropFrame.value)}px`,
	height: `${cropFrame.value}px`
}))

const cropMobileScrollStyle = computed(() => {
	const headerH = 56
	const tabsH = 84
	const h = windowHeight.value - headerH - cropViewportH.value - tabsH
	return { height: `${Math.max(h, 220)}px` }
})

const cropRotateIndicatorStyle = computed(() => {
	const percent = ((cropRotate.value + 45) / 90) * 100
	return { left: `${percent}%` }
})

const cropImageStyle = computed(() => {
	const w = cropImgW.value * cropScale.value
	const h = cropImgH.value * cropScale.value
	return {
		width: `${w}px`,
		height: `${h}px`,
		left: `${cropOffsetX.value + w / 2}px`,
		top: `${cropOffsetY.value + h / 2}px`,
		transform: `translate(-50%, -50%) rotate(${cropRotate.value}deg)`
	}
})

function getCropParams() {
	return {
		imgW: cropImgW.value,
		imgH: cropImgH.value,
		scale: cropScale.value,
		offsetX: cropOffsetX.value,
		offsetY: cropOffsetY.value,
		frameSize: cropFrame.value,
		cropLeft: cropBoxLeft.value,
		cropTop: cropBoxTop.value,
		rotate: cropRotate.value,
		viewportW: cropViewportW.value,
		viewportH: cropViewportH.value
	}
}

function saveCropSnapshot() {
	cropInitialSnapshot = {
		scale: cropScale.value,
		offsetX: cropOffsetX.value,
		offsetY: cropOffsetY.value,
		rotate: 0
	}
}

function clearCropPreviewUrl() {
	if (cropPreviewUrl.value) {
		URL.revokeObjectURL(cropPreviewUrl.value)
		cropPreviewUrl.value = ''
	}
}

function scheduleCropPreview() {
	if (isDesktopCrop.value || !cropVisible.value || !cropSrc.value) return
	clearTimeout(cropPreviewTimer)
	cropPreviewTimer = setTimeout(refreshCropPreview, 180)
}

async function refreshCropPreview() {
	if (!cropSrc.value) return
	try {
		const blob = await buildAvatarBlobFromCrop(cropSrc.value, getCropParams())
		clearCropPreviewUrl()
		cropPreviewUrl.value = URL.createObjectURL(blob)
	} catch (e) {
		// 预览失败时不打断裁剪
	}
}

function applyCropTransform(scale, offsetX, offsetY) {
	const next = clampCropTransform(
		cropImgW.value,
		cropImgH.value,
		scale,
		offsetX,
		offsetY,
		cropFrame.value,
		cropBoxLeft.value,
		cropBoxTop.value
	)
	cropScale.value = next.scale
	cropOffsetX.value = next.offsetX
	cropOffsetY.value = next.offsetY
}

function initCropLayout() {
	const width = windowWidth.value || uni.getSystemInfoSync().windowWidth || 375

	if (width >= 768) {
		cropViewportW.value = 440
		cropViewportH.value = 440
		cropFrame.value = 360
		return
	}

	cropViewportW.value = width
	cropFrame.value = width - 64
	cropViewportH.value = cropFrame.value + 32
}

function resetCropTransform() {
	if (!cropInitialSnapshot) return
	cropScale.value = cropInitialSnapshot.scale
	cropOffsetX.value = cropInitialSnapshot.offsetX
	cropOffsetY.value = cropInitialSnapshot.offsetY
	cropRotate.value = 0
	cropTab.value = 'rotate'
	scheduleCropPreview()
}

function onRotateChanging(e) {
	cropRotate.value = Number(e.detail.value) || 0
	scheduleCropPreview()
}

function onRotateChange(e) {
	cropRotate.value = Number(e.detail.value) || 0
	scheduleCropPreview()
}

function getMinCropScale() {
	return Math.max(
		cropFrame.value / cropImgW.value,
		cropFrame.value / cropImgH.value
	)
}

const cropZoomPercent = computed(() => {
	const min = getMinCropScale()
	if (!min) return 100
	return Math.round((cropScale.value / min) * 100)
})

function zoomCrop(delta) {
	const minScale = getMinCropScale()
	const nextScale = clamp(cropScale.value * (1 + delta), minScale, minScale * 4)
	applyCropTransform(nextScale, cropOffsetX.value, cropOffsetY.value)
	scheduleCropPreview()
}

function onCropWheel(e) {
	if (!isDesktopCrop.value) return
	const delta = e.deltaY > 0 ? -0.08 : 0.08
	zoomCrop(delta)
}

async function openAvatarCropper(src) {
	const info = await getAvatarImageInfo(src)
	cropSrc.value = src
	cropImgW.value = info.width
	cropImgH.value = info.height
	initCropLayout()
	const initial = getInitialCropTransform(
		info.width,
		info.height,
		cropFrame.value,
		cropBoxLeft.value,
		cropBoxTop.value
	)
	cropScale.value = initial.scale
	cropOffsetX.value = initial.offsetX
	cropOffsetY.value = initial.offsetY
	cropRotate.value = 0
	cropTab.value = 'rotate'
	saveCropSnapshot()
	cropVisible.value = true
	scheduleCropPreview()
}

function cancelCrop() {
	if (uploadingAvatar.value) return
	cropVisible.value = false
	cropSrc.value = ''
	clearCropPreviewUrl()
	clearTimeout(cropPreviewTimer)
}

function getTouchPoint(touch) {
	if (!touch) return { x: 0, y: 0 }
	return {
		x: touch.clientX ?? touch.pageX ?? touch.x ?? 0,
		y: touch.clientY ?? touch.pageY ?? touch.y ?? 0
	}
}

function getTouchDistance(touches) {
	if (!touches || touches.length < 2) return 0
	const p1 = getTouchPoint(touches[0])
	const p2 = getTouchPoint(touches[1])
	const dx = p1.x - p2.x
	const dy = p1.y - p2.y
	return Math.sqrt(dx * dx + dy * dy)
}

function onCropTouchStart(e) {
	const touches = e.touches || []
	if (touches.length >= 2) {
		cropTouchMode = 'pinch'
		cropTouchStartDistance = getTouchDistance(touches)
		cropTouchStartScale = cropScale.value
		return
	}
	if (touches.length === 1) {
		const point = getTouchPoint(touches[0])
		cropTouchMode = 'pan'
		cropTouchStartX = point.x
		cropTouchStartY = point.y
		cropTouchStartOffsetX = cropOffsetX.value
		cropTouchStartOffsetY = cropOffsetY.value
	}
}

function onCropTouchMove(e) {
	const touches = e.touches || []
	if (cropTouchMode === 'pinch' && touches.length >= 2) {
		const distance = getTouchDistance(touches)
		if (!cropTouchStartDistance) return
		const minScale = getMinCropScale()
		const nextScale = clamp(
			cropTouchStartScale * (distance / cropTouchStartDistance),
			minScale,
			minScale * 4
		)
		applyCropTransform(nextScale, cropOffsetX.value, cropOffsetY.value)
		return
	}
	if (cropTouchMode === 'pan' && touches.length === 1) {
		const point = getTouchPoint(touches[0])
		const dx = point.x - cropTouchStartX
		const dy = point.y - cropTouchStartY
		applyCropTransform(
			cropScale.value,
			cropTouchStartOffsetX + dx,
			cropTouchStartOffsetY + dy
		)
	}
}

function onCropTouchEnd() {
	cropTouchMode = ''
	scheduleCropPreview()
}

function onCropMouseDown(e) {
	cropMouseDragging = true
	cropTouchStartX = e.clientX
	cropTouchStartY = e.clientY
	cropTouchStartOffsetX = cropOffsetX.value
	cropTouchStartOffsetY = cropOffsetY.value
}

function onCropMouseMove(e) {
	if (!cropMouseDragging) return
	const dx = e.clientX - cropTouchStartX
	const dy = e.clientY - cropTouchStartY
	applyCropTransform(
		cropScale.value,
		cropTouchStartOffsetX + dx,
		cropTouchStartOffsetY + dy
	)
}

function onCropMouseUp() {
	cropMouseDragging = false
}

function clamp(value, min, max) {
	return Math.min(max, Math.max(min, value))
}

async function onChangeAvatar() {
	if (uploadingAvatar.value || cropVisible.value) return
	try {
		const path = await chooseAvatarImage()
		await openAvatarCropper(path)
	} catch (e) {
		if (e?.message === 'cancel') return
		uni.showToast({ title: e?.message || '选择图片失败', icon: 'none' })
	}
}

async function confirmCrop() {
	if (uploadingAvatar.value || !cropSrc.value) return
	uploadingAvatar.value = true
	const previousAvatarUrl = userStore.avatarUrl
	let instantAvatarUrl = ''
	try {
		const blob = await buildAvatarBlobFromCrop(cropSrc.value, getCropParams())
		instantAvatarUrl = URL.createObjectURL(blob)
		userStore.setAvatarUrl(instantAvatarUrl)

		const { url, fileId } = await uploadAvatar(blob)
		userStore.setAvatarUrl(appendAvatarUrlCacheBuster(url))
		if (fileId !== undefined && fileId !== null && userStore.userInfo) {
			userStore.setUserInfo({
				...userStore.userInfo,
				avatar_file_id: fileId
			})
		}
		cropVisible.value = false
		cropSrc.value = ''
		clearCropPreviewUrl()
		uni.showToast({ title: '头像已更新', icon: 'success' })
	} catch (e) {
		userStore.setAvatarUrl(previousAvatarUrl)
		uni.showToast({ title: e?.message || '上传失败', icon: 'none' })
	} finally {
		if (instantAvatarUrl) {
			URL.revokeObjectURL(instantAvatarUrl)
		}
		uploadingAvatar.value = false
	}
}

function onChangePassword() {
	uni.navigateTo({ url: CHANGE_PASSWORD_PATH })
}

async function clearSessionAndRedirect() {
	try {
		await logout()
	} catch (e) {
		// 即使接口失败也继续清除本地状态
	}
	userStore.clearAuth()
	clearOrgServiceCache()
	menuStore.clearMenus()
	subscriptionStore.clearSubscription()
	systemStore.clearSystems()
	redirectAfterLogout()
}

function onSwitchAccount() {
	if (switchingAccount.value) return
	switchingAccount.value = true
	uni.showLoading({ title: '正在退出当前账号…', mask: true })
	clearSessionAndRedirect().finally(() => {
		uni.hideLoading()
		switchingAccount.value = false
	})
}
</script>

<style scoped>
.page-scroll {
	background: #f5f6f8;
	box-sizing: border-box;
}

.page {
	min-height: 100%;
	display: flex;
	flex-direction: column;
	background: #f5f6f8;
	padding: 24rpx;
	padding-bottom: calc(48rpx + env(safe-area-inset-bottom));
	box-sizing: border-box;
	overflow-x: hidden;
}

.profile-card,
.action-card {
	width: 100%;
	box-sizing: border-box;
	background: #fff;
	border-radius: 16rpx;
	box-shadow: 0 2rpx 12rpx rgba(0, 0, 0, 0.04);
}

.profile-card {
	display: flex;
	align-items: flex-start;
	padding: 32rpx 28rpx;
	margin-bottom: 24rpx;
	overflow: hidden;
}

.avatar-block {
	width: 168rpx;
	flex-shrink: 0;
	display: flex;
	flex-direction: column;
	align-items: center;
}

.avatar-wrap {
	position: relative;
	width: 128rpx;
	height: 128rpx;
}

.avatar-img {
	width: 128rpx;
	height: 128rpx;
	border-radius: 50%;
	background: #f5f5f5;
	display: block;
}

.avatar-camera {
	position: absolute;
	right: 0;
	bottom: 0;
	width: 36rpx;
	height: 36rpx;
	border-radius: 50%;
	background: #1989fa;
	display: flex;
	align-items: center;
	justify-content: center;
	border: 2rpx solid #fff;
}

.avatar-camera-icon {
	width: 18rpx;
	height: 18rpx;
	display: block;
}

.avatar-tip {
	margin-top: 12rpx;
	font-size: 20rpx;
	color: #969799;
	line-height: 1.4;
	text-align: center;
}

.profile-info {
	flex: 1;
	min-width: 0;
	padding-left: 20rpx;
}

.profile-name-row {
	display: flex;
	align-items: center;
	flex-wrap: wrap;
	gap: 12rpx;
	margin-bottom: 20rpx;
}

.profile-name {
	flex: 1;
	min-width: 0;
	font-size: 34rpx;
	font-weight: 600;
	color: #323233;
	line-height: 1.3;
	word-break: break-all;
}

.profile-tag {
	padding: 4rpx 14rpx;
	background: #eef4ff;
	border: 1px solid #c8dcff;
	border-radius: 20rpx;
}

.profile-tag-text {
	font-size: 22rpx;
	color: #1989fa;
	line-height: 1.4;
}

.info-row {
	display: flex;
	align-items: flex-start;
	margin-bottom: 14rpx;
}

.info-row:last-child {
	margin-bottom: 0;
}

.info-icon {
	width: 28rpx;
	height: 28rpx;
	margin-right: 10rpx;
	margin-top: 4rpx;
	flex-shrink: 0;
}

.info-text {
	flex: 1;
	min-width: 0;
	font-size: 24rpx;
	color: #646566;
	line-height: 1.5;
	word-break: break-all;
	overflow-wrap: anywhere;
}

.action-card {
	overflow: hidden;
}

.action-item {
	display: flex;
	align-items: center;
	padding: 28rpx 24rpx;
}

.action-icon {
	width: 72rpx;
	height: 72rpx;
	border-radius: 16rpx;
	display: flex;
	align-items: center;
	justify-content: center;
	flex-shrink: 0;
	margin-right: 20rpx;
}

.action-icon--lock {
	background: #eef4ff;
}

.action-icon--switch {
	background: #fff3e8;
}

.action-icon-img {
	width: 36rpx;
	height: 36rpx;
	display: block;
}

.action-content {
	flex: 1;
	min-width: 0;
}

.action-title {
	display: block;
	font-size: 30rpx;
	font-weight: 600;
	color: #323233;
	line-height: 1.4;
	margin-bottom: 6rpx;
}

.action-desc {
	display: block;
	font-size: 24rpx;
	color: #969799;
	line-height: 1.4;
}

.action-arrow {
	font-size: 36rpx;
	color: #c8c9cc;
	line-height: 1;
	margin-left: 12rpx;
}

.action-divider {
	height: 1px;
	background: #ebedf0;
	margin: 0 24rpx;
}

.crop-mask {
	position: fixed;
	left: 0;
	top: 0;
	right: 0;
	bottom: 0;
	z-index: 999;
	background: #000;
}

.crop-mobile {
	width: 100%;
	height: 100%;
	display: flex;
	flex-direction: column;
}

.crop-modal-mask {
	position: fixed;
	left: 0;
	top: 0;
	right: 0;
	bottom: 0;
	z-index: 999;
	background: rgba(0, 0, 0, 0.45);
	display: flex;
	align-items: center;
	justify-content: center;
	padding: 24px;
	box-sizing: border-box;
}

.crop-modal {
	width: 100%;
	max-width: 520px;
	background: #fff;
	border-radius: 12px;
	overflow: hidden;
	box-shadow: 0 12px 32px rgba(0, 0, 0, 0.12);
}

.crop-modal-header {
	display: flex;
	align-items: center;
	justify-content: space-between;
	padding: 16px 20px;
	border-bottom: 1px solid #ebedf0;
}

.crop-modal-title {
	font-size: 16px;
	font-weight: 600;
	color: #323233;
}

.crop-modal-close {
	font-size: 24px;
	line-height: 1;
	color: #969799;
	padding: 0 4px;
}

.crop-modal-body {
	padding: 20px;
}

.crop-viewport--mobile {
	margin: 0 auto;
	flex-shrink: 0;
}

.crop-mobile-scroll {
	flex: 1;
	width: 100%;
	min-height: 0;
}

.crop-tip-below {
	display: block;
	padding: 20rpx 32rpx 0;
	font-size: 22rpx;
	color: #969799;
	line-height: 1.5;
}

.crop-preview-card {
	margin: 24rpx 32rpx 0;
	padding: 28rpx 24rpx 32rpx;
	background: #1c1c1e;
	border-radius: 16rpx;
}

.crop-preview-title {
	display: block;
	font-size: 28rpx;
	color: #fff;
	font-weight: 600;
	margin-bottom: 24rpx;
}

.crop-preview-circle {
	width: 160rpx;
	height: 160rpx;
	border-radius: 50%;
	overflow: hidden;
	margin: 0 auto 16rpx;
	background: #2c2c2e;
}

.crop-preview-img {
	width: 100%;
	height: 100%;
	display: block;
}

.crop-preview-sub {
	display: block;
	text-align: center;
	font-size: 22rpx;
	color: #969799;
	line-height: 1.4;
}

.crop-panel-section {
	padding: 28rpx 32rpx 32rpx;
}

.crop-panel-label {
	display: block;
	font-size: 26rpx;
	color: #969799;
	margin-bottom: 24rpx;
}

.crop-ruler {
	display: flex;
	align-items: center;
	gap: 16rpx;
}

.crop-ruler-end {
	font-size: 22rpx;
	color: #969799;
	flex-shrink: 0;
}

.crop-ruler-main {
	position: relative;
	flex: 1;
	height: 56rpx;
}

.crop-ruler-line {
	position: absolute;
	left: 0;
	right: 0;
	top: 50%;
	height: 2rpx;
	background: #409eff;
	transform: translateY(-50%);
}

.crop-ruler-marks {
	position: absolute;
	left: 0;
	right: 0;
	top: 50%;
	display: flex;
	justify-content: space-between;
	padding: 0 4rpx;
	transform: translateY(-50%);
	pointer-events: none;
}

.crop-ruler-mark {
	width: 2rpx;
	height: 16rpx;
	background: rgba(255, 255, 255, 0.35);
}

.crop-ruler-indicator {
	position: absolute;
	top: 50%;
	width: 4rpx;
	height: 28rpx;
	background: #409eff;
	transform: translate(-50%, -50%);
	pointer-events: none;
	z-index: 2;
}

.crop-ruler-slider {
	position: absolute;
	left: 0;
	right: 0;
	top: 50%;
	transform: translateY(-50%);
	margin: 0;
	z-index: 3;
}

.crop-zoom-control {
	display: flex;
	align-items: center;
	justify-content: center;
	gap: 48rpx;
}

.crop-zoom-btn-lg {
	width: 88rpx;
	height: 88rpx;
	border-radius: 50%;
	border: 1px solid rgba(255, 255, 255, 0.22);
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 40rpx;
	color: #fff;
	background: rgba(255, 255, 255, 0.06);
}

.crop-zoom-value {
	min-width: 96rpx;
	text-align: center;
	font-size: 32rpx;
	color: #fff;
}

.crop-tabs {
	flex-shrink: 0;
	display: flex;
	align-items: stretch;
	justify-content: space-around;
	padding: 12rpx 0 calc(12rpx + env(safe-area-inset-bottom));
	border-top: 1px solid rgba(255, 255, 255, 0.08);
	background: #000;
}

.crop-tab {
	flex: 1;
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	gap: 8rpx;
	padding: 8rpx 0;
}

.crop-tab-icon {
	font-size: 34rpx;
	color: #969799;
	line-height: 1;
}

.crop-tab-text {
	font-size: 22rpx;
	color: #969799;
	line-height: 1.2;
}

.crop-tab--active .crop-tab-icon,
.crop-tab--active .crop-tab-text {
	color: #409eff;
}

.crop-frame-corners {
	position: absolute;
	z-index: 3;
	pointer-events: none;
	box-sizing: border-box;
}

.crop-corner {
	position: absolute;
	width: 28rpx;
	height: 28rpx;
	border-color: #fff;
	border-style: solid;
}

.crop-corner--tl {
	top: -2rpx;
	left: -2rpx;
	border-width: 4rpx 0 0 4rpx;
}

.crop-corner--tr {
	top: -2rpx;
	right: -2rpx;
	border-width: 4rpx 4rpx 0 0;
}

.crop-corner--bl {
	bottom: -2rpx;
	left: -2rpx;
	border-width: 0 0 4rpx 4rpx;
}

.crop-corner--br {
	bottom: -2rpx;
	right: -2rpx;
	border-width: 0 4rpx 4rpx 0;
}

.crop-bar {
	flex-shrink: 0;
	width: 100%;
	display: flex;
	align-items: center;
	justify-content: space-between;
	padding: calc(24rpx + env(safe-area-inset-top)) 32rpx 24rpx;
	box-sizing: border-box;
}

.crop-bar-btn {
	font-size: 28rpx;
	color: #fff;
	line-height: 1.4;
	padding: 8rpx 0;
}

.crop-bar-btn--primary {
	color: #1989fa;
}

.crop-bar-title {
	font-size: 30rpx;
	color: #fff;
	font-weight: 600;
}

.crop-viewport {
	position: relative;
	overflow: hidden;
	background: #111;
	flex-shrink: 0;
}

.crop-viewport--desktop {
	background-color: #fff;
	background-image:
		linear-gradient(45deg, #eee 25%, transparent 25%),
		linear-gradient(-45deg, #eee 25%, transparent 25%),
		linear-gradient(45deg, transparent 75%, #eee 75%),
		linear-gradient(-45deg, transparent 75%, #eee 75%);
	background-size: 16px 16px;
	background-position: 0 0, 0 8px, 8px -8px, -8px 0;
}

.crop-canvas {
	position: absolute;
	left: 0;
	top: 0;
	right: 0;
	bottom: 0;
	z-index: 1;
}

.crop-shade {
	position: absolute;
	background: rgba(0, 0, 0, 0.55);
	pointer-events: none;
	z-index: 2;
}

.crop-shade--top {
	left: 0;
	top: 0;
	right: 0;
	width: 100%;
}

.crop-shade--bottom {
	left: 0;
	right: 0;
	width: 100%;
}

.crop-shade--left {
	left: 0;
}

.crop-shade--right {
	position: absolute;
}

.crop-image {
	position: absolute;
	display: block;
}

.crop-frame {
	position: absolute;
	z-index: 3;
	pointer-events: none;
	box-sizing: border-box;
	border: 2px solid rgba(255, 255, 255, 0.92);
}

.crop-frame--desktop {
	border-color: #409eff;
}

.crop-desktop-tools {
	display: flex;
	align-items: flex-start;
	justify-content: space-between;
	gap: 16px;
	margin-top: 16px;
}

.crop-hints {
	flex: 1;
	min-width: 0;
}

.crop-hint {
	display: block;
	font-size: 12px;
	color: #969799;
	line-height: 1.6;
}

.crop-zoom-btns {
	display: flex;
	flex-direction: column;
	gap: 8px;
	flex-shrink: 0;
}

.crop-zoom-btn {
	width: 32px;
	height: 32px;
	border-radius: 50%;
	border: 1px solid #dcdfe6;
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 18px;
	color: #606266;
	background: #fff;
}

.crop-modal-footer {
	display: flex;
	justify-content: flex-end;
	gap: 12px;
	padding: 12px 20px 20px;
}

.crop-footer-btn {
	min-width: 88px;
	height: 36px;
	line-height: 36px;
	padding: 0 16px;
	margin: 0;
	font-size: 14px;
	border-radius: 6px;
}

.crop-footer-btn::after {
	border: none;
}

.crop-footer-btn--ghost {
	background: #fff;
	color: #606266;
	border: 1px solid #dcdfe6;
}

.crop-footer-btn--primary {
	background: #409eff;
	color: #fff;
	border: none;
}

.crop-upload-mask {
	position: fixed;
	left: 0;
	top: 0;
	right: 0;
	bottom: 0;
	z-index: 1000;
	background: rgba(0, 0, 0, 0.55);
	display: flex;
	align-items: center;
	justify-content: center;
}

.crop-upload-box {
	min-width: 200rpx;
	padding: 36rpx 48rpx;
	background: rgba(0, 0, 0, 0.78);
	border-radius: 16rpx;
	display: flex;
	flex-direction: column;
	align-items: center;
}

.crop-upload-spinner {
	width: 56rpx;
	height: 56rpx;
	border: 4rpx solid rgba(255, 255, 255, 0.25);
	border-top-color: #fff;
	border-radius: 50%;
	animation: crop-upload-spin 0.8s linear infinite;
}

.crop-upload-text {
	margin-top: 20rpx;
	font-size: 28rpx;
	color: #fff;
	line-height: 1.4;
}

.crop-bar-btn--disabled {
	opacity: 0.45;
}

@keyframes crop-upload-spin {
	from { transform: rotate(0deg); }
	to { transform: rotate(360deg); }
}
</style>
