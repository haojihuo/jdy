<template>
	<view>
		<home-row v-for="r in shown" :key="r.id" :title="r.title" :desc="r.desc" :tag="r.tag" @tap="open(r)" />
	</view>
</template>

<script setup>
/** 我填过的单子：先出表名和时间，标题、审批状态取到再补上 */
import { computed, ref, watch } from 'vue'
import HomeRow from '@/components/home-row/home-row.vue'
import { buildRuntimeFormUrl } from '@/api/form.js'
import { buildUniappPageUrl } from '@/utils/core/entry-url.js'
import { fillTitles, flowStates } from '@/utils/app/record-titles.js'
import { formatRowTime, rowStatus } from '@/utils/app/form-list.js'

const props = defineProps({
	systemId: { type: [String, Number], required: true },
	rows: { type: Array, required: true },
	columns: { type: Array, required: true }
})
const titles = ref({})
const flows = ref({})
let seq = 0

const shown = computed(() => props.rows.map((row) => {
	const column = props.columns.find((c) => String(c.id) === String(row.column_id))
	const flow = flows.value[row.record_id]
	const title = titles.value[row.record_id]
	const time = formatRowTime(row.created_at)
	return {
		id: row.record_id,
		title: title || column?.name || '一张单子',
		desc: title ? `${column?.name || ''} · ${time}` : time,
		tag: rowStatus(row, flow) || { text: '已提交', tone: 'gray' },
		row, column, flow
	}
}))

watch(() => props.rows, async (rows) => {
	const mine = ++seq
	if (!rows.length) return
	fillTitles(props.systemId, rows, (id, text) => {
		if (mine === seq) titles.value = { ...titles.value, [id]: text }
	})
	const got = await flowStates(props.systemId, rows.map((r) => r.record_id))
	if (mine === seq) flows.value = got
}, { immediate: true })

/** 有审批的看审批进度，没有的看单子本身 */
function open({ row, column, flow }) {
	const url = flow?.instance_id
		? buildUniappPageUrl('/pages/approval/detail', { approvalType: 2, mode: 'initiated', instanceId: flow.instance_id, systemId: props.systemId, columnId: row.column_id, recordId: row.record_id })
		: buildRuntimeFormUrl({
			systemId: props.systemId, columnId: row.column_id, recordId: row.record_id, mode: 'view', kind: 'form',
			title: column?.name || '', formType: column?.node_type === 'flow_form' ? 'flow' : 'normal', source: 'list'
		})
	if (url) uni.navigateTo({ url })
}
</script>
