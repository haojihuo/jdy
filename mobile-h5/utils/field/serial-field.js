/** 流水号字段：规则读取与展示文案（对齐 PC serial-display.ts） */

export function getSerialSpecialSettings(field) {
	const ss = field?.specialSettings || {}
	const rules = Array.isArray(ss.rules) ? ss.rules : []
	return {
		rules: rules.length ? rules : [createDefaultCounterRule()]
	}
}

export function createDefaultCounterRule() {
	return {
		id: `counter_${Date.now()}`,
		type: 'counter',
		digits: 5,
		fixedDigits: true,
		resetCycle: 'none',
		initialValue: 1
	}
}

export function getSerialDisplayText(value) {
	const text = String(value ?? '').trim()
	return text || '按规则自动生成'
}
