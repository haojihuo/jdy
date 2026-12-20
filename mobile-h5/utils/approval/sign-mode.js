/** 加签方式文案（对齐 PC sign-mode.ts） */
export const ADD_SIGN_MODE_LABELS = {
	before: '前加签',
	after: '后加签',
	parallel: '新增负责人'
}

export function getAddSignModeLabel(mode) {
	return ADD_SIGN_MODE_LABELS[String(mode || '')] || ''
}
