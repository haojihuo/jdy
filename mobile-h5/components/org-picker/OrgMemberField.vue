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
				:removable="!readonly"
				@remove="clearOne(item.id)"
			/>
		</view>
		<view v-else class="org-field__readonly-empty">—</view>

		<OrgPickerOverlay :visible="pickerVisible">
			<MemberPickerPanel
				:multiple="isMultiple"
				:settings="settings"
				:form-model="formModel"
				:fields="fields"
				:initial="parsedValue"
				@confirm="onPickerConfirm"
				@cancel="pickerVisible = false"
			/>
		</OrgPickerOverlay>
	</view>
</template>

<script setup>
import { computed, ref, watch, onMounted } from 'vue'
import OrgAvatarTag from './OrgAvatarTag.vue'
import MemberPickerPanel from './MemberPickerPanel.vue'
import OrgPickerOverlay from './OrgPickerOverlay.vue'
import {
	buildMemberScopePool,
	getMemberSpecialSettings,
	isMemberMultiple,
	parseMemberValue,
	pruneMemberValueByScope,
	resolveLinkedDepartmentValue,
	shouldSkipMemberScopeValuePrune
} from '@/utils/field/org-field.js'
import {
	fetchAllMembersCached,
	fetchCurrentMemberCached,
	fetchDeptTreeCached,
	getCurrentMemberIdentityIds
} from '@/utils/org/org-service.js'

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

const settings = computed(() => getMemberSpecialSettings(props.field))
const isMultiple = computed(() => isMemberMultiple(props.field))

const parsedValue = computed(() => parseMemberValue(props.modelValue, isMultiple.value))

const hasValue = computed(() => {
	if (isMultiple.value) return parsedValue.value.length > 0
	return !!parsedValue.value
})

const displayList = computed(() => {
	if (isMultiple.value) return parsedValue.value
	return parsedValue.value ? [parsedValue.value] : []
})

const linkedDeptValue = computed(() => {
	if (settings.value.scope !== 'by_department_field') return null
	return resolveLinkedDepartmentValue(props.formModel, settings.value.relatedDepartmentFieldId)
})

/** 对齐 PC scopedCandidates */
const scopedCandidates = ref([])
const poolLoading = ref(false)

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
	if (settings.value.scope === 'by_department_field' && !linkedDeptValue.value) {
		uni.showToast({ title: '请先选择关联部门', icon: 'none' })
		return
	}
	pickerVisible.value = true
}

function onPickerConfirm(val) {
	emitValue(val)
	pickerVisible.value = false
}

async function loadScopedCandidates() {
	poolLoading.value = true
	try {
		const all = await fetchAllMembersCached()
		await fetchCurrentMemberCached({ members: all })
		const tree = await fetchDeptTreeCached()
		scopedCandidates.value = buildMemberScopePool(
			all,
			settings.value,
			props.formModel,
			props.fields,
			getCurrentMemberIdentityIds(),
			tree
		)
	} catch (e) {
		scopedCandidates.value = []
	} finally {
		poolLoading.value = false
	}
}

/** 对齐 PC watch(scopedCandidates)：不在候选池内则清值；只读跳过 */
function pruneSelectionIfNeeded() {
	if (props.readonly || poolLoading.value || !hasValue.value) return
	if (shouldSkipMemberScopeValuePrune(settings.value)) return

	const pruned = pruneMemberValueByScope(
		props.modelValue,
		isMultiple.value,
		scopedCandidates.value
	)
	if (JSON.stringify(pruned) !== JSON.stringify(parsedValue.value)) {
		emitValue(pruned)
	}
}

/**
 * 对齐 PC loadCandidatePool：单选 + defaultCurrentAccount + 空值时先填当前账号
 * （不校验 scope / allowSelf；后续由 scopedCandidates watch 兜底）
 */
async function applyDefaultAccount() {
	if (isMultiple.value || hasValue.value || !settings.value.defaultCurrentAccount) return
	try {
		const member = await fetchCurrentMemberCached()
		if (member) {
			const { _primaryDeptId, _primaryDeptName, _userId, ...val } = member
			emitValue(val)
		}
	} catch (e) {
		// ignore
	}
}

watch(
	() => [
		scopedCandidates.value,
		poolLoading.value,
		settings.value.scope,
		settings.value.allowSelf,
		props.readonly,
		props.modelValue
	],
	() => {
		pruneSelectionIfNeeded()
	}
)

watch(linkedDeptValue, async (next, prev) => {
	if (settings.value.scope !== 'by_department_field') return
	if (JSON.stringify(next) === JSON.stringify(prev)) return
	await loadScopedCandidates()
	if (!hasValue.value) return
	emitValue(isMultiple.value ? [] : null)
})

onMounted(async () => {
	if (props.applyDefault) await applyDefaultAccount()
	await loadScopedCandidates()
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
