<template>
	<view class="upload-field">
		<view
			v-if="tipText && isCardMode"
			class="upload-field__tip"
		>{{ tipText }}</view>

		<view
			v-if="isCardMode"
			class="upload-field__cards"
		>
			<view
				v-for="item in fileList"
				:key="item.uid"
				class="upload-field__card"
			>
				<image
					v-if="item.url"
					class="upload-field__card-img"
					:src="item.url"
					mode="aspectFill"
					@click="previewImage(item)"
				/>
				<view v-else class="upload-field__card-placeholder">{{ item.status === 'uploading' ? '…' : '!' }}</view>
				<text
					v-if="!readonly && item.status !== 'uploading'"
					class="upload-field__card-remove"
					@click.stop="removeFile(item.uid)"
				>×</text>
			</view>
			<view
				v-if="!readonly && canAddMore"
				class="upload-field__card upload-field__card--add"
				@click="pickFiles"
			>
				<text class="upload-field__add-icon">+</text>
				<text class="upload-field__add-text">{{ settings.buttonText }}</text>
			</view>
		</view>

		<view v-else-if="isListMode" class="upload-field__image-list">
			<view
				v-if="!readonly && canAddMore"
				class="upload-field__btn"
				@click="pickFiles"
			>
				<text>{{ settings.buttonText }}</text>
			</view>
			<view v-if="tipText" class="upload-field__tip upload-field__tip--inline">{{ tipText }}</view>
			<view
				v-for="item in fileList"
				:key="item.uid"
				class="upload-field__image-row"
			>
				<image
					v-if="item.url"
					class="upload-field__image-thumb"
					:src="item.url"
					mode="aspectFill"
					@click="previewImage(item)"
				/>
				<view v-else class="upload-field__image-thumb upload-field__image-thumb--placeholder">
					{{ item.status === 'uploading' ? '…' : '!' }}
				</view>
				<text class="upload-field__file-name" @click="previewImage(item)">{{ item.name }}</text>
				<view class="upload-field__file-status upload-field__file-status--actions">
					<text v-if="item.status === 'uploading'" class="upload-field__file-loading">上传中{{ uploadPercent[item.uid] === undefined ? '…' : ` ${uploadPercent[item.uid]}%` }}</text>
					<template v-else-if="!readonly">
						<view class="upload-field__file-success" aria-label="上传成功">
							<text class="upload-field__check-icon">✓</text>
						</view>
						<view
							class="upload-field__file-delete upload-field__file-delete--visible"
							aria-label="删除"
							@click.stop="removeFile(item.uid)"
						>
							<text class="upload-field__delete-icon">×</text>
						</view>
					</template>
				</view>
			</view>
		</view>

		<view v-else class="upload-field__list">
			<view
				v-if="!readonly && canAddMore"
				class="upload-field__btn"
				@click="pickFiles"
			>
				<text>{{ settings.buttonText }}</text>
			</view>
			<view v-if="tipText" class="upload-field__tip upload-field__tip--inline">{{ tipText }}</view>
			<view
				v-for="item in fileList"
				:key="item.uid"
				class="upload-field__file-item upload-field__file-item--attachment"
			>
				<view class="upload-field__file-main">
					<view class="upload-field__file-icon" aria-hidden="true"></view>
					<text
						class="upload-field__file-name upload-field__file-name--link"
						@click="openFile(item)"
					>{{ item.name }}</text>
				</view>
				<view class="upload-field__file-status upload-field__file-status--actions">
					<text v-if="item.status === 'uploading'" class="upload-field__file-loading">上传中{{ uploadPercent[item.uid] === undefined ? '…' : ` ${uploadPercent[item.uid]}%` }}</text>
					<template v-else-if="!readonly">
						<view class="upload-field__file-success" aria-label="上传成功">
							<text class="upload-field__check-icon">✓</text>
						</view>
						<view
							class="upload-field__file-delete upload-field__file-delete--visible"
							aria-label="删除"
							@click.stop="removeFile(item.uid)"
						>
							<text class="upload-field__delete-icon">×</text>
						</view>
					</template>
				</view>
			</view>
		</view>

		<view v-if="readonly && !fileList.length" class="upload-field__empty">—</view>
	</view>
</template>

<script setup>
import { computed, inject, ref } from 'vue'
import { uploadOssFile } from '@/api/oss.js'
import {
	createFileUid,
	getAttachmentSpecialSettings,
	resolveUploadFieldTipText,
	validateUploadBatchBeforeUpload,
	validateUploadFileBeforeAdd,
	showUploadValidationError,
	allowedTypesToChooseImageExtensions,
	parseFileListValue
} from '@/utils/field/upload-field.js'
// #ifdef H5
import { buildInputAccept, openH5FilePicker, OSS_SERVER_MAX_MB } from '@/utils/field/h5-file-picker.js'
import { safeOpen, safeUrl } from '@/utils/core/safe-url.js'
// #endif

const props = defineProps({
	field: {
		type: Object,
		required: true
	},
	modelValue: {
		type: [Array, String, null],
		default: () => []
	},
	readonly: {
		type: Boolean,
		default: false
	},
	/** 字段所在的数据（主表或子表的一行）。上传途中切走标签页会卸载本组件，事件发不出去，完成后要直接写回这里 */
	record: {
		type: Object,
		default: null
	}
})

const emit = defineEmits(['update:modelValue'])

const runtimeUploadScope = inject('runtimeUploadScope', () => ({ systemId: '', columnId: '' }))

const settings = computed(() => {
	const raw = getAttachmentSpecialSettings(props.field)
	// #ifdef H5
	// 不超过平台单文件硬上限；企业套餐更低时由服务端在开始上传时拒绝
	if (raw.maxSizeMB > OSS_SERVER_MAX_MB) return { ...raw, maxSizeMB: OSS_SERVER_MAX_MB }
	// #endif
	return raw
})
// 大文件分片上传的进度（按 uid）；不写进 modelValue，避免混进提交数据
const uploadPercent = ref({})
const isImage = computed(() => props.field.type === 'image_upload')
const isListMode = computed(() => isImage.value && settings.value.displayMode === 'list')
const isCardMode = computed(() => isImage.value && settings.value.displayMode === 'card')
const fileList = computed(() => parseFileListValue(props.modelValue))
const canAddMore = computed(() => fileList.value.length < settings.value.maxCount)
const tipText = computed(() => {
	if (props.readonly) return ''
	return resolveUploadFieldTipText(settings.value, isImage.value)
})

function emitList(next) {
	emit('update:modelValue', next)
}

function removeFile(uid) {
	emitList(fileList.value.filter((item) => item.uid !== uid))
}

// 附件地址来自表单数据（可能是别人填的）：只放行 http(s) / 同源相对路径，新窗口不带 opener（XS / RS P1-H2）
function openFile(item) {
	if (item.url) {
		// #ifdef H5
		safeOpen(item.url)
		// #endif
	}
}

function previewImage(item) {
	let url = (item && item.url) || ''
	// #ifdef H5
	url = safeUrl(url, { allowBlob: true })
	// #endif
	if (!url) return
	uni.previewImage({ urls: [url] })
}

function resolveUploadBizId() {
	const scope = typeof runtimeUploadScope === 'function' ? runtimeUploadScope() : runtimeUploadScope
	const tag = isImage.value ? 'image' : 'attachment'
	const parts = [scope?.systemId, scope?.columnId, tag]
		.map((part) => (part === null || part === undefined ? '' : String(part).trim()))
		.filter(Boolean)
	return parts.join('-') || tag
}

function buildValidationSettings() {
	return {
		...settings.value,
		isImage: isImage.value
	}
}

async function uploadOne(temp, store) {
	const currentList = store.read()
	const check = validateUploadFileBeforeAdd({
		fileName: temp.name,
		fileSize: temp.size,
		currentCount: currentList.length,
		maxCount: settings.value.maxCount,
		maxSizeMB: settings.value.maxSizeMB,
		allowedTypes: settings.value.allowedTypes,
		unit: isImage.value ? '张' : '个'
	})
	if (!check.allowed) {
		showUploadValidationError(`「${temp.name}」${check.message}`)
		return
	}

	const uid = createFileUid()
	const pending = {
		name: temp.name,
		size: temp.size,
		type: temp.type || '',
		uid,
		status: 'uploading'
	}
	store.write([...currentList, pending])
	try {
		const res = await uploadOssFile(temp.file || temp.path, {
			fileName: temp.name,
			bizId: resolveUploadBizId(),
			// 传完还要等服务端拼好，先停在 99%
			onProgress: (percent) => {
				uploadPercent.value = { ...uploadPercent.value, [uid]: Math.min(percent, 99) }
			}
		})
		// 以此刻的列表为准：途中被删掉的文件不再加回来
		store.write(store.read().map((item) => (item.uid === uid ? { ...item, id: res.id, url: res.url, status: 'success' } : item)))
	} catch (e) {
		store.write(store.read().filter((item) => item.uid !== uid))
		uni.showToast({ title: e?.message || '上传失败', icon: 'none' })
	}
}

/** 始终读写当前数据，不拿开始上传时的旧列表去覆盖 */
function createListStore() {
	const { record, field } = props
	if (!record) {
		let list = [...fileList.value]
		return {
			read: () => list,
			write: (next) => {
				list = next
				emitList(next)
			}
		}
	}
	return {
		read: () => parseFileListValue(record[field.id]),
		write: (next) => {
			record[field.id] = next
		}
	}
}

async function handlePickedFiles(temps) {
	const store = createListStore()
	const batch = validateUploadBatchBeforeUpload(temps, buildValidationSettings(), store.read().length)
	if (!batch.ok) {
		showUploadValidationError(batch.message)
		return
	}

	for (const temp of batch.accepted) {
		await uploadOne(temp, store)
	}
}

function pickFilesViaNativeInput(acceptTypes, multiple = true) {
	// #ifdef H5
	openH5FilePicker({
		accept: buildInputAccept(acceptTypes, isImage.value),
		multiple
	}).then((temps) => {
		if (temps.length) handlePickedFiles(temps)
	})
	// #endif
}

function pickFiles() {
	if (props.readonly || !canAddMore.value) return
	if (isImage.value) {
		// #ifdef H5
		// H5 不用 chooseImage：其 count 会在回调前截断，无法做超量整批拦截
		pickFilesViaNativeInput(settings.value.allowedTypes, true)
		return
		// #endif
		const imageExtensions = allowedTypesToChooseImageExtensions(settings.value.allowedTypes)
		uni.chooseImage({
			count: settings.value.maxCount - fileList.value.length,
			sizeType: ['original', 'compressed'],
			sourceType: ['album', 'camera'],
			extension: imageExtensions.length ? imageExtensions : undefined,
			success(res) {
				const paths = res.tempFilePaths || []
				const files = res.tempFiles || []
				const temps = paths.map((path, index) => {
					const meta = files[index] || {}
					const name = meta.name || path.split('/').pop() || `image_${index + 1}.jpg`
					return {
						path,
						file: meta.file || null,
						name,
						size: meta.size || 0,
						type: meta.type || 'image/jpeg'
					}
				})
				handlePickedFiles(temps)
			}
		})
		return
	}
	// #ifdef H5
	pickFilesViaNativeInput(settings.value.allowedTypes, true)
	// #endif
	// #ifndef H5
	uni.chooseMessageFile({
		count: settings.value.maxCount - fileList.value.length,
		type: 'file',
		success(res) {
			const temps = (res.tempFiles || []).map((item) => ({
				path: item.path,
				name: item.name,
				size: item.size,
				type: item.type || ''
			}))
			handlePickedFiles(temps)
		}
	})
	// #endif
}
</script>

<style scoped lang="scss">
.upload-field {
	width: 100%;
	box-sizing: border-box;
}

.upload-field__tip {
	margin-bottom: 12rpx;
	font-size: 24rpx;
	color: #909399;
	line-height: 1.45;
}

.upload-field__tip--inline {
	margin-top: 0;
	margin-bottom: 8rpx;
}

.upload-field__btn {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	min-height: 64rpx;
	padding: 0 32rpx;
	margin-bottom: 12rpx;
	border-radius: 8rpx;
	background: #409eff;
	color: #fff;
	font-size: 28rpx;
	box-sizing: border-box;
}

.upload-field__image-list {
	width: 100%;
}

.upload-field__image-row {
	display: flex;
	align-items: center;
	gap: 16rpx;
	min-height: 88rpx;
	padding: 12rpx 0;
	border-bottom: 1rpx solid #f3f4f6;
	box-sizing: border-box;
}

.upload-field__image-row:last-child {
	border-bottom: none;
}

.upload-field__image-thumb {
	flex-shrink: 0;
	width: 72rpx;
	height: 72rpx;
	border-radius: 8rpx;
	background: #f3f4f6;
}

.upload-field__image-thumb--placeholder {
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 28rpx;
	color: #94a3b8;
}

.upload-field__image-row .upload-field__file-name {
	flex: 1;
	min-width: 0;
	font-size: 28rpx;
	color: #303133;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

/* #ifdef H5 */
.upload-field__image-row:hover .upload-field__file-success {
	display: none;
}

.upload-field__image-row:hover .upload-field__file-delete {
	display: flex;
}
/* #endif */

/* #ifndef H5 */
.upload-field__image-row:active .upload-field__file-success {
	display: none;
}

.upload-field__image-row:active .upload-field__file-delete {
	display: flex;
}
/* #endif */

.upload-field__file-item {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 16rpx;
	min-height: 72rpx;
	padding: 16rpx 20rpx;
	margin-top: 12rpx;
	border-radius: 8rpx;
	background: #f5f7fa;
	box-sizing: border-box;
}

.upload-field__file-main {
	display: flex;
	align-items: center;
	flex: 1;
	min-width: 0;
	gap: 12rpx;
}

.upload-field__file-icon {
	flex-shrink: 0;
	width: 28rpx;
	height: 34rpx;
	border: 2rpx solid #909399;
	border-radius: 4rpx;
	position: relative;
	box-sizing: border-box;
	background: #fff;
}

.upload-field__file-icon::before {
	content: '';
	position: absolute;
	top: -2rpx;
	right: -2rpx;
	width: 10rpx;
	height: 10rpx;
	background: #f5f7fa;
	border-left: 2rpx solid #909399;
	border-bottom: 2rpx solid #909399;
	box-sizing: border-box;
}

.upload-field__file-name {
	flex: 1;
	min-width: 0;
	font-size: 28rpx;
	color: #303133;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.upload-field__file-name--link {
	color: #409eff;
}

.upload-field__file-status {
	flex-shrink: 0;
	display: flex;
	align-items: center;
	justify-content: center;
	min-width: 40rpx;
	min-height: 40rpx;
}

.upload-field__file-loading {
	font-size: 24rpx;
	color: #909399;
}

.upload-field__file-success,
.upload-field__file-delete {
	display: flex;
	align-items: center;
	justify-content: center;
	width: 36rpx;
	height: 36rpx;
	border-radius: 50%;
}

.upload-field__file-success {
	background: #67c23a;
}

.upload-field__check-icon {
	font-size: 22rpx;
	line-height: 1;
	color: #fff;
	font-weight: 700;
}

.upload-field__file-delete {
	display: none;
	background: #f56c6c;
}

.upload-field__file-delete--visible {
	display: flex;
}

.upload-field__file-status--actions {
	gap: 12rpx;
}

.upload-field__delete-icon {
	font-size: 28rpx;
	line-height: 1;
	color: #fff;
	font-weight: 700;
}

/* 附件：删除常显（对齐 PC el-upload 文本列表）；图片 list 仍用悬停切换 */
.upload-field__cards {
	display: flex;
	flex-wrap: wrap;
	gap: 16rpx;
}

.upload-field__card {
	position: relative;
	width: 160rpx;
	height: 160rpx;
	border-radius: 12rpx;
	overflow: hidden;
	background: #f3f4f6;
	box-sizing: border-box;
}

.upload-field__card--add {
	display: flex;
	flex-direction: column;
	align-items: center;
	justify-content: center;
	border: 1rpx dashed #b8c4e6;
	background: #fff;
}

.upload-field__card-img {
	width: 100%;
	height: 100%;
}

.upload-field__card-placeholder {
	width: 100%;
	height: 100%;
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 32rpx;
	color: #94a3b8;
}

.upload-field__card-remove {
	position: absolute;
	top: 4rpx;
	right: 8rpx;
	width: 36rpx;
	height: 36rpx;
	line-height: 36rpx;
	text-align: center;
	border-radius: 50%;
	background: rgba(0, 0, 0, 0.45);
	color: #fff;
	font-size: 28rpx;
}

.upload-field__add-icon {
	font-size: 40rpx;
	color: #1989fa;
	line-height: 1;
}

.upload-field__add-text {
	margin-top: 8rpx;
	font-size: 22rpx;
	color: #1989fa;
	text-align: center;
	padding: 0 8rpx;
}

.upload-field__empty {
	min-height: 80rpx;
	line-height: 80rpx;
	font-size: 28rpx;
	color: #6b7280;
}
</style>
