<template>
	<view class="org-field" :class="{ 'org-field--readonly': readonly }">
		<view
			v-if="!hasValue && !readonly"
			class="org-field__trigger"
			@click="openPicker"
		>
			<text class="org-field__plus">+</text>
			<text class="org-field__trigger-text">{{ settings.buttonText }}</text>
		</view>
		<view
			v-else-if="hasValue"
			class="org-field__values"
			:class="{ 'org-field__values--clickable': !readonly }"
			@click="!readonly && openPicker()"
		>
			<OrgAvatarTag
				v-for="item in displayList"
				:key="item.id"
				:item="item"
				:readonly="readonly"
				:removable="!readonly && !isMultiple"
				@remove="clearOne(item.id)"
			/>
		</view>
		<view v-else class="org-field__readonly-empty">—</view>

		<OrgPickerOverlay :visible="pickerVisible">
			<DeptPickerPanel
				:multiple="isMultiple"
				:settings="settings"
				:initial="parsedValue"
				@confirm="onPickerConfirm"
				@cancel="pickerVisible = false"
			/>
		</OrgPickerOverlay>
	</view>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import OrgAvatarTag from './OrgAvatarTag.vue'
import DeptPickerPanel from './DeptPickerPanel.vue'
import OrgPickerOverlay from './OrgPickerOverlay.vue'
import {
	filterDeptTreeByScope,
	getDeptSpecialSettings,
	isDeptMultiple,
	parseDeptValue,
	pruneDeptValueByScope
} from '@/utils/field/org-field.js'
import { fetchCurrentMemberCached, fetchDeptTreeCached, getPrimaryDeptFromCurrentMember } from '@/utils/org/org-service.js'

const props = defineProps({
	field: {
		type: Object,
		required: true
	},
	modelValue: {
		type: [Object, Array, String, null],
		default: null
	},
	formModel: {
		type: Object,
		default: () => ({})
	},
	fields: {
		type: Array,
		default: () => []
	},
	readonly: {
		type: Boolean,
		default: false
	},
	/** 空值时要不要填「默认当前账号 / 部门」；编辑、查看已有数据时不填 */
	applyDefault: {
		type: Boolean,
		default: true
	}
})

const emit = defineEmits(['update:modelValue'])

const pickerVisible = ref(false)

const settings = computed(() => getDeptSpecialSettings(props.field))
const isMultiple = computed(() => isDeptMultiple(props.field))

const parsedValue = computed(() => parseDeptValue(props.modelValue, isMultiple.value))

const hasValue = computed(() => {
	if (isMultiple.value) return parsedValue.value.length > 0
	return !!parsedValue.value
})

const displayList = computed(() => {
	if (isMultiple.value) return parsedValue.value
	return parsedValue.value ? [parsedValue.value] : []
})

function emitValue(next) {
	emit('update:modelValue', next)
}

function clearOne(id) {
	if (!isMultiple.value) {
		emitValue(null)
		return
	}
	emitValue(parsedValue.value.filter((item) => String(item.id) !== String(id)))
}

function openPicker() {
	if (props.readonly) return
	pickerVisible.value = true
}

function onPickerConfirm(val) {
	emitValue(val)
	pickerVisible.value = false
}

async function syncSelectionWithScope() {
	if (props.readonly || !hasValue.value) return
	try {
		await fetchCurrentMemberCached()
		const primaryDeptId = getPrimaryDeptFromCurrentMember()?.id || ''
		const rawTree = await fetchDeptTreeCached()
		const scopedTree = filterDeptTreeByScope(rawTree, settings.value.scope, primaryDeptId)
		const pruned = pruneDeptValueByScope(
			props.modelValue,
			isMultiple.value,
			scopedTree,
			settings.value.allowSelectParent
		)
		if (JSON.stringify(pruned) !== JSON.stringify(parsedValue.value)) {
			emitValue(pruned)
		}
	} catch {
		// ignore
	}
}

async function applyDefaultDepartment() {
	if (hasValue.value || !settings.value.defaultCurrentDepartment) return
	try {
		await fetchCurrentMemberCached()
		const dept = getPrimaryDeptFromCurrentMember()
		if (dept?.id) {
			emitValue(isMultiple.value ? [dept] : dept)
		}
	} catch {
		// 默认值失败不阻断表单
	}
}

onMounted(async () => {
	if (props.applyDefault) await applyDefaultDepartment()
	if (!props.readonly && hasValue.value) {
		await syncSelectionWithScope()
	}
})
</script>

<style scoped lang="scss">
.org-field {
	width: 100%;
	box-sizing: border-box;
}

.org-field__trigger {
	display: flex;
	align-items: center;
	min-height: 80rpx;
	padding: 0 24rpx;
	border: 1rpx dashed #b8c4e6;
	border-radius: 16rpx;
	background: #fff;
	box-sizing: border-box;
}

.org-field__trigger-text {
	font-size: 28rpx;
	color: #1989fa;
}

.org-field__plus {
	margin-right: 8rpx;
	font-size: 32rpx;
	color: #1989fa;
	line-height: 1;
}

.org-field__values {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	min-height: 80rpx;
	padding: 12rpx 16rpx;
	border: 1rpx solid #e5e7eb;
	border-radius: 16rpx;
	background: #fff;
	box-sizing: border-box;
}

.org-field__values--clickable {
	cursor: pointer;
}

.org-field--readonly .org-field__values {
	background: #f3f4f6;
	border: none;
}

.org-field__readonly-empty {
	min-height: 80rpx;
	line-height: 80rpx;
	font-size: 28rpx;
	color: #6b7280;
}

</style>
