import { uploadOssFile } from '@/api/oss.js'
import { createFileUid, getAttachmentSpecialSettings, validateUploadFileBeforeAdd } from '@/utils/field/upload-field.js'
import { buildInputAccept, openH5FilePicker, OSS_SERVER_MAX_MB } from '@/utils/field/h5-file-picker.js'

/** 重拍：选一张（拍照或相册），按这个字段的上传限制传好，返回能直接放进字段的一项；没选返回 null，不合规、传失败抛错 */
export async function pickAndUpload(field, scope, onStart) {
	const settings = getAttachmentSpecialSettings(field)
	const [picked] = await openH5FilePicker({ accept: buildInputAccept(settings.allowedTypes, true) })
	if (!picked) return null
	const check = validateUploadFileBeforeAdd({
		fileName: picked.name,
		fileSize: picked.size,
		currentCount: 0,
		maxCount: 1,
		maxSizeMB: Math.min(settings.maxSizeMB, OSS_SERVER_MAX_MB),
		allowedTypes: settings.allowedTypes,
		unit: '张'
	})
	if (!check.allowed) throw new Error(check.message)
	onStart()
	const res = await uploadOssFile(picked.file, { fileName: picked.name, bizId: [scope.systemId, scope.columnId, 'image'].filter(Boolean).join('-') })
	return { name: picked.name, size: picked.size, type: picked.type, uid: createFileUid(), id: res.id, url: res.url, status: 'success' }
}
