<script setup lang="ts">
import { ref, watch } from 'vue';
import { ElTable, ElTableColumn } from 'element-plus';
import { fetchCase } from '@/service/api/data-release';
import { type BatchRow, type CaseRow, UNKNOWN, companyText, dataText, holdText, noticeSummary, statusText } from '../data-release-model';

/** 一批名单里每家企业的现状：数据量、通知、有没有被挡住。逐家现查，查不到就写没查到 */
const props = defineProps<{ items: BatchRow['items'] }>();
const rows = ref<{ name: string; info: CaseRow | null; state: 'loading' | 'ok' | 'fail' }[]>([]);
let seq = 0;

watch(
  () => props.items.map((i) => i.case_id).join(','),
  async () => {
    const mine = ++seq;
    const items = [...props.items];
    rows.value = items.map((i) => ({ name: companyText(i), info: null, state: 'loading' }));
    const got = await Promise.all(items.map((i) => (i.case_id === null ? null : fetchCase(i.case_id).catch(() => null))));
    if (mine === seq) rows.value = items.map((i, k) => ({ name: companyText(i), info: got[k], state: got[k] ? 'ok' : 'fail' }));
  },
  { immediate: true },
);
const text = (r: (typeof rows.value)[number], f: (c: CaseRow) => string) => (r.info ? f(r.info) : r.state === 'loading' ? '正在查…' : UNKNOWN);
</script>

<template>
  <ElTable :data="rows" size="small" border empty-text="名单是空的" max-height="280">
    <ElTableColumn label="企业" min-width="150" prop="name" />
    <ElTableColumn label="阶段" width="80"><template #default="{ row }">{{ text(row, (c) => statusText(c.status)) }}</template></ElTableColumn>
    <ElTableColumn label="数据量" width="130"><template #default="{ row }">{{ text(row, dataText) }}</template></ElTableColumn>
    <ElTableColumn label="通知和挡住原因" min-width="150">
      <template #default="{ row }">{{ text(row, (c) => [noticeSummary(c.notice).text, ...c.holds.map(holdText)].join('；')) }}</template>
    </ElTableColumn>
  </ElTable>
</template>
