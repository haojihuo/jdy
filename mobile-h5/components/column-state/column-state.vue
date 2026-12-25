<template>
	<slot v-if="mode === 'old'" />
	<page-state v-else-if="mode === 'new'" :state="state" @act="act" @source="openSource" />
</template>

<script setup>
/**
 * 一个栏目打开后没东西看时用。开了新首页就换成说得清楚的空页面，没开就照旧显示插槽里原来的样子。
 * kind 不写时按 message 这句话认是没权限、没加载出来还是系统关了。
 */
import { ref, watch } from 'vue'
import PageState from '@/components/page-state/page-state.vue'
import { fetchMobileSources } from '@/api/mobile-home.js'
import { describeState, kindOfMessage } from '@/utils/app/page-state.js'
import { backToProductHome, isProductHomeOn } from '@/utils/app/product-home.js'
import { openColumn } from '@/utils/app/open-column.js'
import { toOpenNode } from '@/utils/app/product-home-core.js'

const props = defineProps({
	systemId: { type: [String, Number], default: '' },
	columnId: { type: [String, Number], default: '' },
	kind: { type: String, default: '' },
	message: { type: String, default: '' },
	/** auto / scoped 等要的补充：{ name, scope, canCreate, sources, sourceHidden } */
	info: { type: Object, default: () => ({}) }
})
const emit = defineEmits(['retry', 'create'])
const mode = ref('')
const state = ref(null)
let seq = 0

watch(() => [props.systemId, props.columnId, props.kind, props.message, props.info], async () => {
	const mine = ++seq
	const kind = props.kind || kindOfMessage(props.message)
	// 系统关了、删了，和开没开新首页无关，一律说清楚
	if (kind !== 'closed' && kind !== 'deleted' && !(await isProductHomeOn(props.systemId))) {
		if (mine === seq) mode.value = 'old'
		return
	}
	if (mine !== seq) return
	state.value = describeState(kind, { ...props.info, message: props.message })
	mode.value = 'new'
	if (kind !== 'stat') return
	const from = await fetchMobileSources(props.systemId, props.columnId).catch(() => null)
	if (mine === seq && from) state.value = describeState(kind, { ...props.info, sources: from.sources || [], sourceHidden: from.source_hidden === true })
}, { immediate: true })

const openSource = (s) => openColumn(toOpenNode({ ...s, id: s.column_id, node_type: s.node_type || 'form' }), s.system_id)

function act(key) {
	if (key === 'retry' || key === 'create') emit(key)
	else if (key === 'desk') uni.reLaunch({ url: '/pages/work/index' })
	else backToProductHome(props.systemId)
}
</script>
