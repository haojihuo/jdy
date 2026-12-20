/** 附件/图片上传字段：PersistedFileItem 解析、校验、提交归一（对齐 PC persisted-file.ts） */

export function isUploadFieldType(type) {
	return type === 'attachment' || type === 'image_upload'
}

function clampInt(value, min, max, fallback) {
	const n = Number(value)
	if (!Number.isFinite(n)) return fallback
	return Math.min(max, Math.max(min, Math.round(n)))
}

/** 归一 specialSettings（兼容 API snake_case / JSON 字符串） */
export function normalizeSpecialSettingsObject(raw) {
	let ss = raw
	if (typeof ss === 'string') {
		try {
			ss = JSON.parse(ss)
		} catch (e) {
			ss = {}
		}
	}
	if (!ss || typeof ss !== 'object') return {}

	const out = { ...ss }
	if (out.max_count != null && out.maxCount == null) out.maxCount = out.max_count
	if (out.max_size_mb != null && out.maxSizeMB == null) out.maxSizeMB = out.max_size_mb
	if (out.max_size != null && out.maxSizeMB == null) out.maxSizeMB = out.max_size
	if (out.allowed_types != null && out.allowedTypes == null) out.allowedTypes = out.allowed_types
	if (out.button_text != null && out.buttonText == null) out.buttonText = out.button_text
	if (out.display_mode != null && out.displayMode == null) out.displayMode = out.display_mode
	return out
}

export function resolveFieldSpecialSettings(field) {
	const ss = normalizeSpecialSettingsObject(
		field?.specialSettings ?? field?.special_settings
	)
	return Object.keys(ss).length ? ss : normalizeSpecialSettingsObject(field?.options?.specialSettings)
}

export function resolveImageDisplayMode(field) {
	const ss = resolveFieldSpecialSettings(field)
	const raw = ss.displayMode ?? field?.displayMode ?? field?.display_mode
	const text = String(raw ?? 'card').trim().toLowerCase()
	if (text === 'list' || text === '列表') return 'list'
	return 'card'
}

export function getAttachmentSpecialSettings(field) {
	const ss = resolveFieldSpecialSettings(field)
	const isImage = field?.type === 'image_upload'
	return {
		buttonText: typeof ss.buttonText === 'string' && ss.buttonText.trim()
			? ss.buttonText.trim()
			: (isImage ? '上传图片' : '上传附件'),
		placeholder: typeof ss.placeholder === 'string' && ss.placeholder.trim()
			? ss.placeholder.trim()
			: (isImage ? '上传图片' : '上传附件'),
		maxCount: clampInt(ss.maxCount, 1, 99, 9),
		maxSizeMB: clampInt(ss.maxSizeMB, 1, 1024, isImage ? 10 : 20),
		allowedTypes: typeof ss.allowedTypes === 'string' && ss.allowedTypes.trim()
			? ss.allowedTypes.trim()
			: (isImage ? '.jpg,.jpeg,.png,.gif,.webp' : '.pdf,.doc,.docx,.xls,.xlsx,.zip'),
		displayMode: isImage ? resolveImageDisplayMode(field) : 'list'
	}
}

export function createFileUid() {
	return `f_${Date.now()}_${Math.random().toString(36).slice(2, 10)}`
}

export function normalizePersistedFileItem(raw) {
	if (!raw || typeof raw !== 'object') return null
	const name = String(raw.name || '').trim()
	if (!name) return null
	const uid = raw.uid != null ? String(raw.uid) : createFileUid()
	const item = {
		name,
		size: Number(raw.size) || 0,
		type: String(raw.type || ''),
		uid
	}
	if (raw.id != null && raw.id !== '') item.id = Number(raw.id) || raw.id
	if (raw.url) item.url = String(raw.url)
	if (raw.status) item.status = raw.status
	return item
}

/** 解析 model 值为 PersistedFileItem[] */
export function parseFileListValue(value) {
	if (!value) return []
	if (Array.isArray(value)) {
		return value.map(normalizePersistedFileItem).filter(Boolean)
	}
	if (typeof value === 'string') {
		try {
			const parsed = JSON.parse(value)
			return parseFileListValue(parsed)
		} catch (e) {
			return []
		}
	}
	return []
}

export function normalizeFileSubmitValue(raw) {
	return parseFileListValue(raw)
		.filter((item) => item.status !== 'uploading' && item.status !== 'fail')
		.map((item) => {
			const next = {
				name: item.name,
				size: item.size,
				type: item.type,
				uid: item.uid
			}
			if (item.id != null && item.id !== '') next.id = item.id
			if (item.url) next.url = item.url
			return next
		})
}

/** 列表里还有没传完的文件 */
export function hasUploadingFile(value) {
	return Array.isArray(value) && value.some((item) => item && typeof item === 'object' && item.status === 'uploading')
}

export function isEmptyFileList(value) {
	return parseFileListValue(value).length === 0
}

/** allowedTypes: ".pdf,.doc" → 扩展名集合 */
export function parseAllowedExtensions(allowedTypes) {
	return String(allowedTypes || '')
		.split(',')
		.map((part) => part.trim().toLowerCase())
		.filter(Boolean)
		.map((part) => (part.startsWith('.') ? part : `.${part}`))
}

export function isExtensionAllowed(fileName, allowedTypes) {
	const exts = parseAllowedExtensions(allowedTypes)
	if (!exts.length) return true
	const lower = String(fileName || '').toLowerCase()
	return exts.some((ext) => lower.endsWith(ext))
}

export function formatMaxSizeHint(maxSizeMB) {
	return `单文件不超过 ${maxSizeMB}MB`
}

/** 对齐 PC formatRuntimeUploadDefaultTip */
export function formatRuntimeUploadDefaultTip(maxCount, maxSizeMB, unit = '个') {
	const fileWord = unit === '张' ? '张' : '文件'
	return `最多 ${maxCount} ${unit}，单${fileWord}不超过 ${maxSizeMB} MB`
}

/** 对齐 PC resolveRuntimeUploadTipText */
export function resolveUploadFieldTipText(settings, isImage) {
	const unit = isImage ? '张' : '个'
	const defaultLabel = isImage ? '上传图片' : '上传附件'
	const placeholder = typeof settings?.placeholder === 'string' ? settings.placeholder.trim() : ''
	if (placeholder && placeholder !== defaultLabel) {
		return placeholder
	}
	return formatRuntimeUploadDefaultTip(settings.maxCount, settings.maxSizeMB, unit)
}

export function runtimeUploadFileSizeExceededMessage(maxSizeMB) {
	return `文件大小不能超过 ${maxSizeMB} MB`
}

export function runtimeUploadMaxCountExceededMessage(maxCount, unit = '个') {
	const fileWord = unit === '张' ? '张' : '文件'
	return `最多上传 ${maxCount} ${fileWord}`
}

/**
 * 上传前校验（对齐 PC validateRuntimeUploadBeforeAdd + 扩展名校验）
 * @returns {{ allowed: true } | { allowed: false, message: string }}
 */
export function validateUploadFileBeforeAdd(input = {}) {
	const fileName = String(input.fileName || '').trim()
	const fileSize = Number(input.fileSize)
	const currentCount = Number(input.currentCount) || 0
	const maxCount = Number(input.maxCount) || 9
	const maxSizeMB = Number(input.maxSizeMB) || 20
	const allowedTypes = input.allowedTypes

	if (currentCount >= maxCount) {
		return {
			allowed: false,
			message: runtimeUploadMaxCountExceededMessage(maxCount, input.unit || '个')
		}
	}
	if (!fileName) {
		return { allowed: false, message: '文件名无效' }
	}
	if (!isExtensionAllowed(fileName, allowedTypes)) {
		return { allowed: false, message: '文件格式不允许' }
	}
	if (!Number.isFinite(fileSize) || fileSize <= 0) {
		return { allowed: false, message: '无法读取文件大小' }
	}
	const maxBytes = maxSizeMB * 1024 * 1024
	if (fileSize > maxBytes) {
		return { allowed: false, message: runtimeUploadFileSizeExceededMessage(maxSizeMB) }
	}
	return { allowed: true }
}

/**
 * 批量上传前严格校验：数量或任一文件不通过则整批不上传
 * @returns {{ ok: boolean, message: string, accepted: Array }}
 */
export function validateUploadBatchBeforeUpload(temps, settings, startCount = 0) {
	const unit = settings?.isImage ? '张' : '个'
	const remain = settings.maxCount - startCount
	const picked = Array.isArray(temps) ? temps : []

	if (!picked.length) {
		return { ok: false, message: '未选择文件', accepted: [] }
	}
	if (remain <= 0) {
		return {
			ok: false,
			message: runtimeUploadMaxCountExceededMessage(settings.maxCount, unit),
			accepted: []
		}
	}
	if (picked.length > remain) {
		return {
			ok: false,
			message: `最多还能上传 ${remain} ${unit}，当前选了 ${picked.length} ${unit}`,
			accepted: []
		}
	}

	for (let i = 0; i < picked.length; i += 1) {
		const temp = picked[i]
		const result = validateUploadFileBeforeAdd({
			fileName: temp.name,
			fileSize: temp.size,
			currentCount: startCount + i,
			maxCount: settings.maxCount,
			maxSizeMB: settings.maxSizeMB,
			allowedTypes: settings.allowedTypes,
			unit
		})
		if (!result.allowed) {
			return {
				ok: false,
				message: `「${temp.name || '文件'}」${result.message}`,
				accepted: []
			}
		}
	}

	return { ok: true, message: '', accepted: picked }
}

/** @deprecated 使用 validateUploadBatchBeforeUpload 严格整批校验 */
export function filterValidatedUploadCandidates(temps, settings, startCount = 0) {
	const batch = validateUploadBatchBeforeUpload(temps, settings, startCount)
	if (!batch.ok) {
		return { accepted: [], rejected: [{ name: '文件', message: batch.message }] }
	}
	return { accepted: batch.accepted, rejected: [] }
}

export function showUploadValidationError(message) {
	const text = String(message || '无法上传').trim()
	if (!text) return
	uni.showModal({
		title: '无法上传',
		content: text,
		showCancel: false
	})
}

export function showUploadValidationToasts(rejected = []) {
	if (!rejected.length) return
	if (rejected.length === 1) {
		showUploadValidationError(`「${rejected[0].name}」${rejected[0].message}`)
		return
	}
	showUploadValidationError(`${rejected.length} 个文件未加入：${rejected[0].message}`)
}

/** chooseImage extension 参数：".jpg,.png" → ["jpg","png"] */
export function allowedTypesToChooseImageExtensions(allowedTypes) {
	return parseAllowedExtensions(allowedTypes).map((ext) => ext.replace(/^\./, ''))
}
