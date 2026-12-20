<script setup lang="ts">
import { ref, onMounted, computed } from 'vue';
import { api, platform, type DeptNode } from '@/hs';

interface Overview {
  total: number;
  open: number;
  closed: number;
  overdue: number;
  close_rate: number;
  by_status: Array<{ status: string; text: string; n: number }>;
  by_level: Array<{ level: string; text: string; n: number }>;
  by_dept: Array<{ dept_id: number | null; total: number; open: number; closed: number }>;
  trend: Record<string, number>;
  scope: 'self' | 'dept' | 'all';
}

const data = ref<Overview | null>(null);
const loading = ref(false);
const deptNames = ref<Record<number, string>>({});

function flatten(nodes: DeptNode[], out: Record<number, string>): void {
  for (const n of nodes) {
    out[n.id] = n.name;
    if (n.children) flatten(n.children, out);
  }
}

async function load(): Promise<void> {
  loading.value = true;
  try {
    const [o, d] = await Promise.all([api.get<Overview>('api/stats/overview'), platform.depts().catch(() => ({ items: [] as DeptNode[] }))]);
    data.value = o;
    const names: Record<number, string> = {};
    flatten(d.items, names);
    deptNames.value = names;
  } finally {
    loading.value = false;
  }
}
onMounted(load);

const trendDays = computed(() => {
  const out: Array<{ d: string; n: number }> = [];
  const t = data.value?.trend ?? {};
  for (let i = 29; i >= 0; i--) {
    const d = new Date(Date.now() - i * 86400000).toISOString().slice(0, 10);
    out.push({ d, n: t[d] ?? 0 });
  }
  return out;
});
const trendMax = computed(() => Math.max(1, ...trendDays.value.map((x) => x.n)));
const levelColor: Record<string, string> = { low: '#909399', medium: '#e6a23c', high: '#f56c6c' };
const statusColor: Record<string, string> = { reported: '#e6a23c', rectifying: '#409eff', rectified: '#409eff', reviewed: '#67c23a', rejected: '#f56c6c' };
</script>

<template>
  <HsPage title="统计" :description="data?.scope === 'all' ? '全企业' : '本部门'" plain>
    <template #actions><el-button :loading="loading" @click="load">刷新</el-button></template>
    <div v-loading="loading">
      <el-row :gutter="12">
        <el-col v-for="c in [
          { label: '隐患总数', value: data?.total ?? 0, color: '#2f6bff' },
          { label: '未闭环', value: data?.open ?? 0, color: '#e6a23c' },
          { label: '已逾期', value: data?.overdue ?? 0, color: '#f56c6c' },
          { label: '闭环率', value: `${data?.close_rate ?? 0}%`, color: '#67c23a' },
        ]" :key="c.label" :xs="12" :md="6">
          <el-card shadow="never" class="kpi">
            <div class="kpi__label">{{ c.label }}</div>
            <div class="kpi__value" :style="{ color: c.color }">{{ c.value }}</div>
          </el-card>
        </el-col>
      </el-row>

      <el-row :gutter="12" style="margin-top: 12px">
        <el-col :xs="24" :md="12">
          <el-card shadow="never" header="按状态">
            <div v-for="s in data?.by_status ?? []" :key="s.status" class="bar">
              <span class="bar__label">{{ s.text }}</span>
              <el-progress :percentage="data?.total ? Math.round((s.n / data.total) * 100) : 0" :color="statusColor[s.status]" :stroke-width="14" :format="() => String(s.n)" />
            </div>
          </el-card>
        </el-col>
        <el-col :xs="24" :md="12">
          <el-card shadow="never" header="按等级">
            <div v-for="l in data?.by_level ?? []" :key="l.level" class="bar">
              <span class="bar__label">{{ l.text }}</span>
              <el-progress :percentage="data?.total ? Math.round((l.n / data.total) * 100) : 0" :color="levelColor[l.level]" :stroke-width="14" :format="() => String(l.n)" />
            </div>
          </el-card>
        </el-col>
      </el-row>

      <el-card shadow="never" header="近 30 天上报" style="margin-top: 12px">
        <div class="trend">
          <div v-for="x in trendDays" :key="x.d" class="trend__col" :title="`${x.d}：${x.n}`">
            <div class="trend__bar" :style="{ height: `${(x.n / trendMax) * 100}%` }" />
          </div>
        </div>
        <div class="hs-muted" style="display: flex; justify-content: space-between; font-size: 12px"><span>{{ trendDays[0]?.d }}</span><span>{{ trendDays[29]?.d }}</span></div>
      </el-card>

      <el-card shadow="never" header="按部门" style="margin-top: 12px">
        <el-table :data="data?.by_dept ?? []" size="small" stripe>
          <el-table-column label="部门" min-width="160"><template #default="{ row }">{{ row.dept_id ? deptNames[row.dept_id] ?? `部门 ${row.dept_id}` : '未填部门' }}</template></el-table-column>
          <el-table-column prop="total" label="总数" width="90" align="right" />
          <el-table-column prop="open" label="未闭环" width="90" align="right" />
          <el-table-column prop="closed" label="已闭环" width="90" align="right" />
          <el-table-column label="闭环率" width="200">
            <template #default="{ row }"><el-progress :percentage="row.total ? Math.round((row.closed / row.total) * 100) : 0" :stroke-width="10" /></template>
          </el-table-column>
        </el-table>
      </el-card>
    </div>
  </HsPage>
</template>

<style scoped>
.kpi { text-align: center; }
.kpi__label { color: var(--el-text-color-secondary); font-size: 13px; }
.kpi__value { font-size: 30px; font-weight: 600; margin-top: 4px; }
.bar { display: flex; align-items: center; gap: 10px; margin: 8px 0; }
.bar__label { width: 84px; flex: none; font-size: 13px; }
.bar :deep(.el-progress) { flex: 1; }
.trend { display: flex; align-items: flex-end; gap: 3px; height: 90px; padding-top: 6px; }
.trend__col { flex: 1; height: 100%; display: flex; align-items: flex-end; }
.trend__bar { width: 100%; background: var(--el-color-primary-light-3); border-radius: 2px 2px 0 0; min-height: 2px; }
</style>
