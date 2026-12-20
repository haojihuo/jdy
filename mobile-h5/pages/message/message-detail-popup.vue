<template>
	<view
		v-if="visible"
		class="detail-popup-mask"
		@touchmove.stop.prevent
		@click.self="handleClose"
	>
		<view class="detail-popup-panel" @click.stop>
			<view class="detail-popup-header">
				<text class="detail-popup-title">{{ dialogTitle }}</text>
				<view class="detail-popup-close" @click="handleClose">
					<text class="detail-popup-close-icon">×</text>
				</view>
			</view>

			<scroll-view scroll-y class="detail-popup-scroll" :show-scrollbar="false">
				<view class="detail-popup-scroll-inner">
					<view v-if="showLevelTag || showPendingTag" class="detail-popup-tags">
						<view
							v-if="showLevelTag"
							class="detail-tag"
							:class="'detail-tag--' + priorityMap[message.priority].type"
						>
							<text class="detail-tag-text">{{ priorityMap[message.priority].text }}</text>
						</view>
						<view v-if="showPendingTag" class="detail-tag detail-tag--pending">
							<text class="detail-tag-text">待确认</text>
						</view>
					</view>

					<text v-if="message" class="detail-meta-line">{{ message.source }} · {{ detailSendTime }}</text>

					<view v-if="detailCoverUrl" class="detail-cover">
						<view class="detail-cover-box">
							<app-image
								class="detail-cover-image"
								:src="detailCoverUrl"
								mode="widthFix"
								:preview="true"
							/>
						</view>
					</view>

					<view class="detail-content-box">
						<text class="detail-content-text">{{ message?.content || '' }}</text>
					</view>

					<view v-if="showProcessRequirement" class="detail-action-hint">
						<text class="detail-action-hint-label">处理要求</text>
						<text class="detail-action-hint-value">{{ processRequirementText }}</text>
					</view>

					<view v-if="message?.needConfirm" class="detail-confirm-note">
						<text class="detail-confirm-note-text">确认后将标记为已确认，刷新后仍保留。</text>
					</view>
				</view>
			</scroll-view>

			<view
				v-if="showFooterActions"
				class="detail-popup-footer"
				:class="{
					'detail-popup-footer--dual': showJumpBtn && showConfirmBtn,
					'detail-popup-footer--single': showKnowBtn || showJumpBtn !== showConfirmBtn
				}"
			>
				<button
					v-if="showJumpBtn"
					class="detail-popup-btn"
					:class="jumpBtnPrimary ? 'detail-popup-btn--primary' : 'detail-popup-btn--default'"
					type="default"
					hover-class="detail-popup-btn--hover"
					@click="handleJump"
				>
					去处理
				</button>
				<button
					v-if="showConfirmBtn"
					class="detail-popup-btn"
					:class="confirmBtnPrimary ? 'detail-popup-btn--primary' : 'detail-popup-btn--default'"
					type="default"
					hover-class="detail-popup-btn--hover"
					@click="handleConfirm"
				>
					确认已读
				</button>
				<button
					v-if="showKnowBtn"
					class="detail-popup-btn detail-popup-btn--primary detail-popup-btn--block"
					type="default"
					hover-class="detail-popup-btn--hover-primary"
					@click="handleClose"
				>
					我知道了
				</button>
			</view>
		</view>
	</view>
</template>

<script setup>
import { computed, watch, onUnmounted } from 'vue'
import { onHide, onShow } from '@dcloudio/uni-app'
import { createScrollHold } from '@/utils/ui/page-scroll-lock.js'
import { priorityMap, isMessagePendingConfirm, resolveMessageCoverUrl } from '@/utils/message/message-data.js'
import {
	resolveProcessRequirementText,
	shouldShowProcessRequirement
} from '@/utils/message/my-message-map.js'
import { formatMessageDetailSendTime } from '@/utils/message/send-time.js'
import { resolvePcWebUrl } from '@/utils/core/pc-web-url.js'
import { isSameSiteUrl } from '@/utils/core/safe-url.js'
import { resolveProcessTarget } from '@/utils/message/process-target.js'
import { resolveMessageProcessUrl } from '@/utils/message/message-data.js'

const props = defineProps({
	visible: {
		type: Boolean,
		default: false
	},
	message: {
		type: Object,
		default: null
	}
})

const emit = defineEmits(['update:visible', 'close', 'confirm'])
const scrollHold = createScrollHold()
let popupAlive = true

watch(
	() => props.visible,
	(open) => {
		if (open) scrollHold.hold()
		else scrollHold.release()
	}
)

onHide(() => {
	scrollHold.release()
})

onShow(() => {
	if (!popupAlive || !props.visible) return
	scrollHold.hold()
})

onUnmounted(() => {
	popupAlive = false
	scrollHold.release()
})

const dialogTitle = computed(() => {
	const title = String(props.message?.title || '').trim()
	return title || '消息详情'
})

const detailSendTime = computed(() => {
	const raw = props.message?.sendTime || props.message?.time || ''
	return formatMessageDetailSendTime(raw)
})

const detailCoverUrl = computed(() => resolveMessageCoverUrl(props.message?.coverImage))

const processRequirementText = computed(() => resolveProcessRequirementText(props.message || {}))

const showProcessRequirement = computed(() => shouldShowProcessRequirement(props.message || {}))

const showLevelTag = computed(() => {
	const level = props.message?.priority
	return level && level !== 'normal' && priorityMap[level]
})

const showPendingTag = computed(() => isMessagePendingConfirm(props.message))

const showConfirmBtn = computed(() => isMessagePendingConfirm(props.message))

const showJumpBtn = computed(() => {
	const url = String(props.message?.actionUrl || props.message?.processUrl || '').trim()
	return !!url
})

const jumpBtnPrimary = computed(() => showJumpBtn.value)

const confirmBtnPrimary = computed(() => showConfirmBtn.value && !showJumpBtn.value)

const showKnowBtn = computed(() => !showConfirmBtn.value && !showJumpBtn.value)

const showFooterActions = computed(() => showKnowBtn.value || showConfirmBtn.value || showJumpBtn.value)

const handleClose = () => {
	emit('update:visible', false)
	emit('close')
}

const handleConfirm = () => {
	emit('confirm', props.message)
	emit('update:visible', false)
	emit('close')
}

/** 手机上对应的页面；没有返回 '' */
const phoneTarget = computed(() => {
	const msg = props.message || {}
	if (msg.processParams?.systemId && msg.processParams?.columnId) return resolveMessageProcessUrl(msg)
	return resolveProcessTarget(msg.actionUrl || msg.processUrl || '', { isSameSite: isSameSiteUrl })
})

const TAB_PAGES = ['/pages/home/index', '/pages/work/index']

const openOnPhone = (target) => {
	const fail = () => uni.showToast({ title: '没打开，请到对应的列表里找', icon: 'none' })
	if (TAB_PAGES.includes(target.split('?')[0])) {
		uni.reLaunch({ url: target, fail })
		return
	}
	uni.navigateTo({ url: target, fail })
}

const handleJump = () => {
	const target = phoneTarget.value
	const url = resolvePcWebUrl(String(props.message?.actionUrl || props.message?.processUrl || '').trim())
	handleClose()
	setTimeout(() => {
		if (target) {
			openOnPhone(target)
			return
		}
		uni.showModal({
			title: '这件事要在电脑上处理',
			content: url
				? '手机上没有对应的页面。点「复制链接」，发到电脑浏览器里打开就能处理。'
				: '手机上没有对应的页面，请在电脑上登录后，到消息中心打开这条消息。',
			confirmText: url ? '复制链接' : '知道了',
			cancelText: '先不处理',
			showCancel: !!url,
			success: (res) => {
				if (res.confirm && url) {
					uni.setClipboardData({
						data: url,
						success: () => {
							uni.showToast({ title: '链接已复制', icon: 'none' })
						}
					})
				}
			}
		})
	}, 200)
}
</script>

<style scoped>
.detail-popup-mask {
	position: fixed;
	top: 0;
	left: 0;
	right: 0;
	bottom: 0;
	background: rgba(0, 0, 0, 0.5);
	z-index: 2000;
	display: flex;
	align-items: center;
	justify-content: center;
	padding: 40rpx;
	box-sizing: border-box;
}

.detail-popup-panel {
	width: 100%;
	max-height: 86vh;
	background: #fff;
	border-radius: 24rpx;
	display: flex;
	flex-direction: column;
	overflow: hidden;
}

.detail-popup-header {
	display: flex;
	align-items: flex-start;
	padding: 32rpx 32rpx 20rpx;
	border-bottom: 1px solid #f2f3f5;
}

.detail-popup-title {
	flex: 1;
	min-width: 0;
	font-size: 34rpx;
	font-weight: 600;
	color: #323233;
	line-height: 1.5;
	padding-right: 16rpx;
}

.detail-popup-close {
	flex-shrink: 0;
	width: 48rpx;
	height: 48rpx;
	display: flex;
	align-items: center;
	justify-content: center;
}

.detail-popup-close-icon {
	font-size: 40rpx;
	color: #969799;
	line-height: 1;
}

.detail-popup-scroll {
	flex: 1;
	min-height: 0;
	width: 100%;
	max-height: calc(86vh - 280rpx);
	box-sizing: border-box;
}

.detail-popup-scroll-inner {
	padding: 24rpx 32rpx 32rpx;
	box-sizing: border-box;
}

.detail-popup-tags {
	display: flex;
	flex-wrap: wrap;
	gap: 12rpx;
	margin-bottom: 16rpx;
}

.detail-tag {
	padding: 6rpx 16rpx;
	border-radius: 8rpx;
}

.detail-tag--urgent {
	background: #ffebee;
}

.detail-tag--urgent .detail-tag-text {
	color: #ee0a24;
}

.detail-tag--important {
	background: #fff7e8;
}

.detail-tag--important .detail-tag-text {
	color: #ed6a0c;
}

.detail-tag--pending {
	background: #fff7e8;
}

.detail-tag--pending .detail-tag-text {
	color: #ed6a0c;
}

.detail-tag-text {
	font-size: 22rpx;
	line-height: 1.4;
}

.detail-meta-line {
	display: block;
	font-size: 24rpx;
	color: #969799;
	line-height: 1.5;
	margin-bottom: 24rpx;
}

.detail-cover {
	margin-bottom: 24rpx;
}

.detail-cover-box {
	background: #f7f8fa;
	border-radius: 16rpx;
	overflow: hidden;
	padding: 16rpx;
	box-sizing: border-box;
}

.detail-cover-image {
	width: 100%;
	display: block;
	border-radius: 12rpx;
}

.detail-content-box {
	background: #f7f8fa;
	border-radius: 16rpx;
	padding: 24rpx;
	margin-bottom: 24rpx;
}

.detail-content-text {
	display: block;
	font-size: 28rpx;
	color: #646566;
	line-height: 1.8;
	white-space: pre-wrap;
	word-break: break-word;
}

.detail-action-hint {
	margin-bottom: 16rpx;
	padding: 20rpx 24rpx;
	background: #f7f8fa;
	border-radius: 12rpx;
}

.detail-action-hint-label {
	display: block;
	font-size: 24rpx;
	color: #969799;
	margin-bottom: 8rpx;
}

.detail-action-hint-value {
	display: block;
	font-size: 28rpx;
	color: #323233;
	line-height: 1.5;
}

.detail-confirm-note {
	padding: 16rpx 20rpx;
	background: #f7f8fa;
	border-radius: 12rpx;
}

.detail-confirm-note-text {
	display: block;
	font-size: 24rpx;
	color: #969799;
	line-height: 1.6;
	word-break: break-word;
}

.detail-popup-footer {
	flex-shrink: 0;
	display: flex;
	align-items: stretch;
	gap: 20rpx;
	padding: 8rpx 32rpx calc(20rpx + env(safe-area-inset-bottom));
	background: #fff;
}

.detail-popup-footer--dual .detail-popup-btn,
.detail-popup-footer--single .detail-popup-btn {
	flex: 1;
	min-width: 0;
}

.detail-popup-btn {
	display: flex;
	align-items: center;
	justify-content: center;
	height: 88rpx;
	margin: 0;
	padding: 0 28rpx;
	font-size: 30rpx;
	line-height: 1.25;
	border-radius: 16rpx;
	box-sizing: border-box;
}

.detail-popup-btn::after {
	border: none;
}

.detail-popup-btn--primary {
	color: #fff;
	font-weight: 500;
	background: linear-gradient(180deg, #3d9cff 0%, #1989fa 100%);
	box-shadow: 0 8rpx 20rpx rgba(25, 137, 250, 0.28);
}

.detail-popup-btn--default {
	color: #323233;
	font-weight: 400;
	background: #fff;
	border: 1px solid #dcdee0;
	box-shadow: none;
}

.detail-popup-btn--block {
	width: 100%;
	flex: 1;
}

.detail-popup-btn--hover {
	opacity: 0.92;
}

.detail-popup-btn--hover-primary {
	opacity: 0.94;
}
</style>
