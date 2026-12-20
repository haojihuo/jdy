/** 表单运行态常量（对齐 PC FormRuntime） */

export const RUNTIME_V2_TYPES = new Set([
	'input_text', 'textarea', 'number', 'date_time', 'date_range', 'divider',
	'rich_text', 'serial_number',
	'radio', 'checkbox', 'select', 'multi_select',
	'member_picker', 'member_multi', 'department_picker', 'department_multi',
	'attachment', 'image_upload',
	'query', 'select_data',
	'tabs', 'subform'
])

export const RUNTIME_OPTION_FALLBACK_COLORS = ['#f56c6c', '#e6a23c', '#67c23a']

/** 不参与必填校验 */
export const SKIP_VALIDATE_TYPES = new Set(['divider', 'query', 'serial_number', 'tabs', 'subform'])

/** 不进入 root_values / subform_values */
export const SKIP_PAYLOAD_TYPES = new Set(['divider', 'query', 'serial_number', 'tabs'])
