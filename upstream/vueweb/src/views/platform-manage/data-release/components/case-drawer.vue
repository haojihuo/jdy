<script setup lang="ts">
import { ref, watch } from 'vue';
import { ElAlert, ElButton, ElDescriptions, ElDescriptionsItem, ElDrawer, ElSkeleton, ElTable, ElTableColumn } from 'element-plus';
import { fetchCase } from '@/service/api/data-release';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { type CaseDetail, type CaseRow, DASH, channelText, companyText, dataText, eventText, holdText, leftText, nextText, noticeKindText, noticeStatus, statusText, timeText } from '../data-release-model';

/** 一家企业的详情：现状、经过、通知 */
const props = defineProps<{ row: CaseRow | null }>();
const visible = defineModel<boolean>({ required: true });
const data = ref<CaseDetail | null>(null);
const error = ref('');
let seq = 0;

async function load() {
  if (!props.row) return;
  const mine = ++seq;
  data.value = null;
  error.value = '';
  try {
    const r = await fetchCase(props.row.id);
    if (mine === seq) data.value = r;
  } catch (e) {
    if (mine === seq) error.value = jdy2ErrorMessage(e, '详情没有加载出来');
  }
}
watch(visible, (open) => {
  if (open) void load();
});
</script>

<template>
  <ElDrawer v-model="visible" :title="row ? companyText(row) : ''" size="min(680px, 100vw)" append-to-body>
    <ElAlert v-if="error" type="error" :closable="false" :title="error"><ElButton size="small" @click="load">重新加载</ElButton></ElAlert>
    <ElSkeleton v-else-if="!data" :rows="6" animated />
    <template v-else>
      <ElDescriptions :column="1" border size="small">
        <ElDescriptionsItem label="阶段">{{ statusText(data.status) }}{{ data.manual_required ? '，要人工处理' : '' }}</ElDescriptionsItem>
        <ElDescriptionsItem label="原版本和到期日">{{ data.edition ?? DASH }}，{{ data.expired_on ?? DASH }}</ElDescriptionsItem>
        <ElDescriptionsItem v-if="data.frozen_on" label="停用日期">{{ data.frozen_on }}</ElDescriptionsItem>
        <ElDescriptionsItem label="下一步">{{ nextText(data.next_action) }} {{ data.next_on ?? '' }}（{{ leftText(data) }}）</ElDescriptionsItem>
        <ElDescriptionsItem label="数据量">{{ dataText(data) }}</ElDescriptionsItem>
        <ElDescriptionsItem label="挡住原因">{{ data.holds.map(holdText).join('；') || DASH }}{{ data.paused ? `；已暂停${data.paused_reason ? `：${data.paused_reason}` : ''}` : '' }}</ElDescriptionsItem>
      </ElDescriptions>
      <h4>经过</h4>
      <ElTable :data="data.events" size="small" empty-text="还没有记录">
        <ElTableColumn label="时间" width="140"><template #default="{ row: e }">{{ timeText(e.at) }}</template></ElTableColumn>
        <ElTableColumn label="做了什么" min-width="120"><template #default="{ row: e }">{{ eventText(e.action) }}</template></ElTableColumn>
        <ElTableColumn label="阶段变化" min-width="140"><template #default="{ row: e }">{{ statusText(e.from) }} → {{ statusText(e.to) }}</template></ElTableColumn>
        <ElTableColumn label="谁" width="90"><template #default="{ row: e }">{{ e.actor === 'system' ? '系统' : (e.actor ?? DASH) }}</template></ElTableColumn>
      </ElTable>
      <h4>通知</h4>
      <ElTable :data="data.notices" size="small" empty-text="还没有发过通知">
        <ElTableColumn label="时间" width="140"><template #default="{ row: n }">{{ timeText(n.at) }}</template></ElTableColumn>
        <ElTableColumn label="内容" min-width="120"><template #default="{ row: n }">{{ noticeKindText(n.kind) }}</template></ElTableColumn>
        <ElTableColumn label="方式" width="80"><template #default="{ row: n }">{{ channelText(n.channel) }}</template></ElTableColumn>
        <ElTableColumn label="结果" min-width="130"><template #default="{ row: n }">{{ noticeStatus(n.status).text }} {{ n.error }}</template></ElTableColumn>
      </ElTable>
    </template>
  </ElDrawer>
</template>

<style scoped>
h4 {
  margin: 18px 0 8px;
  font-size: 14px;
  font-weight: 600;
}
</style>
