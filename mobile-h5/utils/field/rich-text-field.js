/** 富文本字段：占位、语义空值判断（对齐 PC isRuntimeRichTextSemanticallyEmpty） */

/**
 * 各端富文本编辑能力（编译期确定）
 * @returns {{ mode: string, tip: string, features: string[] }}
 */
export function getRichTextPlatformCapability() {
	// #ifdef H5
	return {
		mode: 'wangeditor',
		tip: '',
		features: [
			'与 PC 同款工具栏',
			'正文/加粗/斜体/下划线/颜色',
			'字号/字体/行高',
			'列表/对齐/缩进',
			'链接/图片/视频/表格/代码块',
			'撤销/重做/全屏'
		]
	}
	// #endif

	// #ifdef MP-WEIXIN
	return {
		mode: 'native-editor',
		tip: '微信小程序暂不支持 PC 同款富文本工具栏，当前仅支持文字编辑与插入图片；完整排版请在 PC 端填写。',
		features: ['文字输入', '插入图片（OSS）']
	}
	// #endif

	// #ifdef APP-PLUS
	return {
		mode: 'native-editor',
		tip: 'App 端暂不支持 PC 同款富文本工具栏，当前仅支持文字编辑与插入图片；完整排版请在 PC 端填写。',
		features: ['文字输入', '插入图片（OSS）']
	}
	// #endif

	// #ifndef H5 || MP-WEIXIN || APP-PLUS
	return {
		mode: 'textarea-fallback',
		tip: '当前运行环境不支持富文本可视化编辑，请使用 PC 端填写；如需在此提交，可直接输入 HTML 内容。',
		features: ['HTML 文本输入']
	}
	// #endif
}

export function getRichTextSpecialSettings(field) {
	const ss = field?.specialSettings || {}
	let minHeight = Number(ss.minHeight)
	if (!Number.isFinite(minHeight) || minHeight < 160) minHeight = 240
	if (minHeight > 1200) minHeight = 1200
	const placeholderRaw = ss.placeholder ?? field?.placeholder
	return {
		minHeight,
		placeholder: typeof placeholderRaw === 'string' && placeholderRaw.trim()
			? placeholderRaw.trim()
			: '请输入内容'
	}
}

/** 去 HTML 标签后判空 */
export function stripRichTextHtml(html) {
	return String(html || '')
		.replace(/<style[\s\S]*?<\/style>/gi, '')
		.replace(/<script[\s\S]*?<\/script>/gi, '')
		.replace(/<[^>]+>/g, '')
		.replace(/&nbsp;/gi, ' ')
		.replace(/\u200b/g, '')
		.trim()
}

export function isRichTextSemanticallyEmpty(value) {
	return stripRichTextHtml(value) === ''
}
