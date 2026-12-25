<template>
	<view class="single-form-page">
		<RuntimeWidget
			:fields="runtimeFields"
			:form-data="formData"
			:editable="editable"
			:form-mode="formMode"
			:empty-text="emptyText"
		/>
		<!-- #ifdef H5 -->
		<ExtSheet :sheet="extHost.sheet.value" @retake="retakeFromSheet" />
		<!-- #endif -->
	</view>
</template>

<script setup>
import RuntimeWidget from './RuntimeWidget.vue'
// #ifdef H5
import { inject, onBeforeUnmount, provide, watch } from 'vue'
import ExtSheet from '@/components/extension/ExtSheet.vue'
import { createExtensionHost, EXT_HOST_KEY } from '@/utils/extension/host.js'
import { pickAndUpload } from '@/utils/extension/retake.js'
import { useSubscriptionStore } from '@/store/subscription.js'
import { useUserStore } from '@/store/user.js'
// #endif

const props = defineProps({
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
/** ext-busy：正在识别（true / false），提交按钮据此换文字 */
const emit = defineEmits(['ext-busy'])

// #ifdef H5
const uploadScope = inject('runtimeUploadScope', () => ({}))
const userStore = useUserStore()
const extHost = createExtensionHost({
	fields: () => props.runtimeFields,
	root: () => props.formData,
	scope: uploadScope,
	userName: () => userStore.userInfo?.name || '',
	typing: () => ['INPUT', 'TEXTAREA'].includes(document.activeElement?.tagName),
	toast: (title) => uni.showToast({ title, icon: 'none' })
})
provide(EXT_HOST_KEY, extHost)
// 扩展总开关跟着企业订阅来（启动时本来就会问），关着就一条扩展请求都不发。本机存的旧订阅不算，等新的
const { state: plan } = useSubscriptionStore()
const openedIn = userStore.companyId
watch(() => {
	// 表单还开着，人已经换了企业：这张表单上的按钮收起来
	if (userStore.companyId !== openedIn) return false
	return plan.fresh && plan.subscription ? plan.subscription.ext_center === true : null
}, extHost.setCenter, { immediate: true })
// 重新加载、换一条数据：上一次的结果不能填到这一次来
watch(() => props.runtimeFields, extHost.reset)
watch(extHost.busy, (busy) => emit('ext-busy', busy))
onBeforeUnmount(() => {
	extHost.reset()
	// 卸载时上面的 watch 已经停了，要自己说一声，不然外层的提交按钮一直停在「不等了，直接提交」
	emit('ext-busy', false)
})

function retakeFromSheet({ ctx, binding }) {
	extHost.retake(ctx, binding, (field, onStart) => pickAndUpload(field, uploadScope(), onStart))
}
// #endif
</script>

<style scoped>
.single-form-page {
	box-sizing: border-box;
	background: transparent;
}
</style>
