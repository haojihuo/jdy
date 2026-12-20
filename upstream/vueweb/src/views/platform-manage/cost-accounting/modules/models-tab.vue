<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { ElMessage, ElTable, ElTableColumn, ElTag } from 'element-plus';
import type { ECOption } from '@/hooks/common/echarts';
import type { CostModelRow, CostServiceRow } from '@/service/api/cost-accounting';
import { costApi } from '@/service/api/cost-accounting';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import CostChart from './cost-chart.vue';
import { num, pct, times, tokens, yuan } from './format';

defineOptions({ name: 'CostModelsTab' });

const props = defineProps<{ month: string }>();
const loading = ref(false);
const rows = ref<CostModelRow[]>([]);
const services = ref<CostServiceRow[]>([]);

async function load() {
  loading.value = true;
  try {
    const [m, s] = await Promise.all([costApi.models({ month: props.month }), costApi.services({ month: props.month })]);
    rows.value = m.items;
    services.value = s.items;
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '加载模型失败'));
  } finally {
    loading.value = false;
  }
}

watch(() => props.month, load);
onMounted(load);

const pie = computed<ECOption>(() => ({
  tooltip: { trigger: 'item', formatter: '{b}：¥{c}（{d}%）' },
  series: [{ type: 'pie', radius: ['40%', '70%'], data: rows.value.filter((r) => r.cost_yuan > 0).map((r) => ({ name: r.model, value: r.cost_yuan })) }],
}));
</script>

<template>
  <div v-loading="loading">
    <p class="tip">
      每个模型本月被调了多少次、用了多少词元、花了多少钱。「命中缓存」的输入便宜很多（DeepSeek 只要 2%），命中率越高越省。
      「分到的收入」是把每次动作扣的点数按各模型成本占比拆过来的，用来看哪个模型最不划算。单价标「估算」的要找人核实。
    </p>
    <div class="grid2">
      <CostChart :option="pie" height="240px" />
      <div>
        <div class="section-title">按服务</div>
        <ElTable :data="services" size="small" border>
          <ElTableColumn prop="service" label="服务" min-width="120" />
          <ElTableColumn label="动作次数" width="90" align="right">
            <template #default="{ row }">{{ num(row.runs) }}</template>
          </ElTableColumn>
          <ElTableColumn label="成本" width="100" align="right">
            <template #default="{ row }">{{ yuan(row.cost_yuan, 4) }}</template>
          </ElTableColumn>
          <ElTableColumn label="点数收入" width="100" align="right">
            <template #default="{ row }">{{ yuan(row.revenue_yuan) }}</template>
          </ElTableColumn>
        </ElTable>
      </div>
    </div>
    <div class="section-title">按模型</div>
    <ElTable :data="rows" size="small" border>
      <ElTableColumn label="模型" min-width="180" fixed>
        <template #default="{ row }">
          {{ row.model }}
          <ElTag v-if="!row.priced" type="danger" size="small">没有单价</ElTag>
          <ElTag v-else-if="row.is_estimate" type="warning" size="small">估算</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="调用" width="80" align="right">
        <template #default="{ row }">{{ num(row.calls) }}</template>
      </ElTableColumn>
      <ElTableColumn label="其中高峰" width="80" align="right">
        <template #default="{ row }">{{ num(row.peak_calls) }}</template>
      </ElTableColumn>
      <ElTableColumn label="输入 / 命中 / 输出（词元）" min-width="190">
        <template #default="{ row }">{{ tokens(row.tokens_in) }} / {{ tokens(row.tokens_hit) }} / {{ tokens(row.tokens_out) }}</template>
      </ElTableColumn>
      <ElTableColumn label="命中率" width="80" align="right">
        <template #default="{ row }">{{ pct(row.hit_rate) }}</template>
      </ElTableColumn>
      <ElTableColumn label="成本" width="100" align="right">
        <template #default="{ row }">{{ yuan(row.cost_yuan, 4) }}</template>
      </ElTableColumn>
      <ElTableColumn label="每次" width="90" align="right">
        <template #default="{ row }">{{ yuan(row.avg_call_yuan, 4) }}</template>
      </ElTableColumn>
      <ElTableColumn label="分到的收入" width="100" align="right">
        <template #default="{ row }">{{ yuan(row.revenue_yuan) }}</template>
      </ElTableColumn>
      <ElTableColumn label="倍数" width="80" align="right">
        <template #default="{ row }">{{ times(row.multiple) }}</template>
      </ElTableColumn>
      <ElTableColumn label="主要用在" min-width="200">
        <template #default="{ row }">
          <span class="muted">{{ row.actions.map((a: { name: string; calls: number }) => `${a.name} ${a.calls}`).join('、') }}</span>
        </template>
      </ElTableColumn>
    </ElTable>
  </div>
</template>

<style scoped src="./shared.css"></style>
