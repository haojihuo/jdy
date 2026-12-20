<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';
import { ElButton, ElMessage, ElRadioButton, ElRadioGroup, ElTable, ElTableColumn, ElTag } from 'element-plus';
import type { CostAlert, CostCards } from '@/service/api/cost-accounting';
import { costApi } from '@/service/api/cost-accounting';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { pct, yuan } from './format';

defineOptions({ name: 'CostAlertsTab' });

const loading = ref(false);
const status = ref<'open' | 'done' | 'all'>('open');
const items = ref<CostAlert[]>([]);
const reports = ref<{ month: string; generated_at: string; overview: CostCards | null }[]>([]);

const KIND: Record<string, string> = {
  action_margin: '动作毛利不够',
  company_loss: '企业亏本',
  company_high_cost: '企业用得多',
  unpriced: '没有单价',
  source_down: '数据断了',
  rate_change: '单价变了',
  monthly_report: '月报',
};
const LEVEL: Record<string, 'danger' | 'warning' | 'info'> = { danger: 'danger', warn: 'warning', info: 'info' };

async function load() {
  loading.value = true;
  try {
    const [a, r] = await Promise.all([costApi.alerts({ status: status.value }), costApi.reports()]);
    items.value = a.items;
    reports.value = r.items;
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '加载预警失败'));
  } finally {
    loading.value = false;
  }
}

async function done(a: CostAlert) {
  try {
    await costApi.doneAlert(a.id);
    ElMessage.success('已标记处理');
    await load();
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '操作失败'));
  }
}

watch(status, load);
onMounted(load);
</script>

<template>
  <div v-loading="loading">
    <p class="tip">
      每 10 分钟同步一次就自动检查一次：动作收入不到成本 3 倍、收费企业亏本、模型没有单价、数据源断了、单价改了以后哪些动作要调价。
      情况好转会自动关掉；你点了「已处理」的不会再自己打开。每月 1 号凌晨自动出上月月报。
    </p>
    <div class="toolbar">
      <ElRadioGroup v-model="status" size="small">
        <ElRadioButton value="open">没处理的</ElRadioButton>
        <ElRadioButton value="done">已处理</ElRadioButton>
        <ElRadioButton value="all">全部</ElRadioButton>
      </ElRadioGroup>
    </div>
    <ElTable :data="items" size="small" border>
      <ElTableColumn label="级别" width="70">
        <template #default="{ row }">
          <ElTag :type="LEVEL[row.level] ?? 'info'" size="small">{{ row.level === 'danger' ? '严重' : row.level === 'warn' ? '注意' : '提示' }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="类型" width="110">
        <template #default="{ row }">{{ KIND[row.kind] ?? row.kind }}</template>
      </ElTableColumn>
      <ElTableColumn prop="month" label="月份" width="80" />
      <ElTableColumn label="内容" min-width="360">
        <template #default="{ row }">
          <div><b>{{ row.title }}</b></div>
          <div class="muted" style="white-space: pre-wrap">{{ row.message }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn prop="updated_at" label="更新" width="150" />
      <ElTableColumn label="" width="90">
        <template #default="{ row }">
          <ElButton v-if="row.status === 'open'" link type="primary" size="small" @click="done(row)">已处理</ElButton>
          <span v-else class="muted">已处理</span>
        </template>
      </ElTableColumn>
    </ElTable>

    <div class="section-title">月报</div>
    <ElTable :data="reports" size="small" border style="max-width: 900px">
      <ElTableColumn prop="month" label="月份" width="90" />
      <ElTableColumn label="点数收入" width="110" align="right">
        <template #default="{ row }">{{ yuan(row.overview?.revenue_yuan) }}</template>
      </ElTableColumn>
      <ElTableColumn label="真实成本" width="110" align="right">
        <template #default="{ row }">{{ yuan(row.overview?.charging_cost_yuan, 4) }}</template>
      </ElTableColumn>
      <ElTableColumn label="毛利率" width="90" align="right">
        <template #default="{ row }">{{ pct(row.overview?.margin_rate) }}</template>
      </ElTableColumn>
      <ElTableColumn label="全口径利润" width="110" align="right">
        <template #default="{ row }">{{ yuan(row.overview?.all_in_profit_yuan) }}</template>
      </ElTableColumn>
      <ElTableColumn prop="generated_at" label="生成时间" min-width="150" />
    </ElTable>
  </div>
</template>

<style scoped src="./shared.css"></style>
