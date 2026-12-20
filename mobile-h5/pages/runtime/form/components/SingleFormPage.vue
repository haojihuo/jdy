<template>
	<view class="single-form-page">
		<RuntimeWidget
			:fields="runtimeFields"
			:form-data="formData"
			:editable="editable"
			:form-mode="formMode"
			:empty-text="emptyText"
		/>
	</view>
</template>

<script setup>
import RuntimeWidget from './RuntimeWidget.vue'

defineProps({
	runtimeFields: {
		type: Array,
		default: () => []
	},
	formData: {
		type: Object,
		required: true
	},
	editable: {
		type: Boolean,
		default: true
	},
	formMode: {
		type: String,
		default: 'create'
	},
	emptyText: {
		type: String,
		default: '暂无表单字段'
	}
})
</script>

<style scoped>
.single-form-page {
	box-sizing: border-box;
	background: transparent;
}
</style>
