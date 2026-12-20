/** 对齐 PC rich-text-editor-config.ts */

export function buildRichTextEditorConfig(input = {}) {
	const readOnly = Boolean(input.readonly)
	const config = {
		placeholder: input.placeholder || '',
		readOnly
	}

	if (readOnly) return config

	const menuConf = {}

	if (input.imageUploadHandler) {
		const handler = input.imageUploadHandler
		menuConf.uploadImage = {
			async customUpload(file, insertFn) {
				const userInsert = (url, alt, href) => {
					insertFn(url, alt ?? file.name, href ?? url)
				}
				await handler(file, userInsert)
			}
		}
	}

	if (input.videoUploadHandler) {
		const handler = input.videoUploadHandler
		menuConf.uploadVideo = {
			async customUpload(file, insertFn) {
				const userInsert = (url, poster) => {
					insertFn(url, poster ?? '')
				}
				await handler(file, userInsert)
			}
		}
	}

	if (Object.keys(menuConf).length > 0) {
		config.MENU_CONF = menuConf
	}

	return config
}

export function normalizeRichTextEditorHtml(html) {
	const raw = String(html ?? '').trim()
	if (!raw || raw === '<p><br></p>' || raw === '<p></p>') return ''
	return raw
}
