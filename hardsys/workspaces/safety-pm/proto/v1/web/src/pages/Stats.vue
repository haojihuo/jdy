<template>
  <HsPage title="统计看板" description="面向安管员与分管领导的多维度隐患分析，点击图表可下钻至隐患台账。">
    <template #actions>
      <el-button v-can="'dashboard.view'" type="primary" @click="exportReport">
        <IconDownload style="margin-right: 4px" />导出报表
      </el-button>
    </template>

    <el-card shadow="never" class="block">
      <el-form inline @submit.prevent>
        <el-form-item label="责任部门">
          <DeptPicker v-model="filters.resp_dept" clearable style="width: 200px" />
        </el-form-item>
        <el-form-item label="隐患等级">
          <el-select v-model="filters.level" clearable placeholder="全部" style="width: 160px">
            <el-option v-for="o in levelOpts" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="分类">
          <el-select v-model="filters.category" clearable placeholder="全部" style="width: 160px">
            <el-option v-for="o in categoryOpts" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="applyFilters"><IconSearch style="margin-right: 4px" />查询</el-button>
          <el-button @click="resetFilters"><IconRefresh style="margin-right: 4px" />重置</el-button>
        </el-form-item>
      </el-form>
    </el-card>

    <el-row :gutter="16" class="block">
      <el-col v-for="m in metrics" :key="m.title" :span="6">
        <el-card shadow="never">
          <el-statistic :title="m.title" :value="m.value" :suffix="m.suffix" />
        </el-card>
      </el-col>
    </el-row>

    <el-row :gutter="16" class="block">
      <el-col :span="12">
        <el-card shadow="never">
          <template #header>
            <div class="card-head"><span>按部门统计（隐患数 / 闭环率）</span><span class="hint">点击柱条下钻台账</span></div>
          </template>
          <div v-for="d in deptStats" :key="d.dept" class="bar-row" @click="drill({ resp_dept: d.dept })">
            <span class="bar-label">{{ d.dept }}</span>
            <div class="bar-track"><div class="bar-fill" :style="{ width: (d.total / maxDept) * 100 + '%' }" /></div>
            <span class="bar-num">{{ d.total }} 项</span>
            <el-tag size="small" type="success">闭环 {{ d.rate }}%</el-tag>
          </div>
          <el-empty v-if="!deptStats.length" description="暂无数据" :image-size="60" />
        </el-card>
      </el-col>
      <el-col :span="6">
        <el-card shadow="never">
          <template #header><div class="card-head"><span>按分类分布</span><span class="hint">点击图例下钻</span></div></template>
          <div class="pie-wrap">
            <div class="pie" :style="{ background: pieStyle(catStats) }" />
            <div class="legend">
              <div v-for="(c, i) in catStats" :key="c.key" class="legend-item" @click="drill({ category: c.key })">
                <span class="dot" :style="{ background: PALETTE[i % PALETTE.length] }" />
                <span class="legend-name">{{ c.name }}</span>
                <span class="legend-num">{{ c.total }}</span>
              </div>
            </div>
          </div>
        </el-card>
      </el-col>
      <el-col :span="6">
        <el-card shadow="never">
          <template #header><div class="card-head"><span>按区域分布 Top5</span><span class="hint">点击图例下钻</span></div></template>
          <div class="pie-wrap">
            <div class="pie" :style="{ background: pieStyle(areaStats) }" />
            <div class="legend">
              <div v-for="(a, i) in areaStats" :key="a.key" class="legend-item" @click="drill({ area: a.key })">
                <span class="dot" :style="{ background: PALETTE[i % PALETTE.length] }" />
                <span class="legend-name ellipsis">{{ a.name }}</span>
                <span class="legend-num">{{ a.total }}</span>
              </div>
            </div>
          </div>
        </el-card>
      </el-col>
    </el-row>

    <el-row :gutter="16">
      <el-col :span="14">
        <el-card shadow="never">
          <template #header><div class="card-head"><span>月度趋势（按整改期限月份）</span><span class="hint">点击圆点下钻当月台账</span></div></template>
          <div v-if="trendGeom" class="trend-legend">
            <span class="legend-item"><span class="dot" style="background: var(--el-color-primary)" />隐患数</span>
            <span class="legend-item"><span class="dot" style="background: var(--el-color-success)" />闭环数</span>
          </div>
          <svg v-if="trendGeom" viewBox="0 0 640 200" class="trend-svg">
            <line x1="40" y1="160" x2="620" y2="160" stroke="var(--el-border-color)" />
            <line x1="40" y1="30" x2="620" y2="30" stroke="var(--el-border-color-lighter)" />
            <polyline :points="trendGeom.total" fill="none" stroke="var(--el-color-primary)" stroke-width="2" />
            <polyline :points="trendGeom.closed" fill="none" stroke="var(--el-color-success)" stroke-width="2" />
            <g v-for="p in trendGeom.pts" :key="p.m">
              <circle :cx="p.x" :cy="p.yT" r="4" fill="var(--el-color-primary)" class="pt" @click="drill({ month: p.m })" />
              <circle :cx="p.x" :cy="p.yC" r="4" fill="var(--el-color-success)" class="pt" @click="drill({ month: p.m })" />
              <text :x="p.x" y="182" text-anchor="middle" fill="var(--el-text-color-secondary)" font-size="11">{{ p.m }}</text>
            </g>
          </svg>
          <el-empty v-else description="暂无数据" :image-size="60" />
        </el-card>
      </el-col>
      <el-col :span="10">
        <el-card shadow="never">
          <template #header><div class="card-head"><span>超期天数排行 Top6</span><span class="hint">点击行查看详情</span></div></template>
          <div v-for="(r, i) in overdueRank" :key="r.id" class="rank-row" @click="goDetail(r.id)">
            <span class="rank-no" :class="{ top: i < 3 }">{{ i + 1 }}</span>
            <div class="rank-main">
              <div class="rank-title ellipsis">{{ r.title }}</div>
              <div class="rank-sub">{{ r.resp_dept }} · {{ r.area }}</div>
            </div>
            <el-tag type="danger" size="small">超期 {{ r.days }} 天</el-tag>
          </div>
          <el-empty v-if="!overdueRank.length" description="当前筛选下无逾期隐患" :image-size="60" />
        </el-card>
      </el-col>
    </el-row>
  </HsPage>
</template>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { rows, options, label } from '@/proto/data'

const router = useRouter()
const PALETTE = [
  'var(--el-color-primary)',
  'var(--el-color-success)',
  'var(--el-color-warning)',
  'var(--el-color-danger)',
  'var(--el-color-info)',
  'var(--el-color-primary-light-3)',
]

interface Filters {
  resp_dept?: string | number
  level?: string
  category?: string
}
const filters = reactive<Filters>({})
const applied = ref<Filters>({})

const levelOpts = options('hazard', 'level')
const categoryOpts = options('hazard', 'category')

const list = computed<any[]>(() =>
  rows('hazard').filter(
    (r: any) =>
      (!applied.value.resp_dept || String(r.resp_dept) === String(applied.value.resp_dept)) &&
      (!applied.value.level || r.level === applied.value.level) &&
      (!applied.value.category || r.category === applied.value.category),
  ),
)

const metrics = computed(() => {
  const all = list.value
  const closedRows = all.filter((r) => r.status === 'closed')
  const active = all.filter((r) => r.status !== 'voided').length
  const avg = closedRows.length
    ? closedRows.reduce((s, r) => s + 3 + (r.id % 9), 0) / closedRows.length
    : 0
  return [
    { title: '隐患总数', value: all.length, suffix: '项' },
    { title: '闭环率', value: active ? Math.round((closedRows.length / active) * 100) : 0, suffix: '%' },
    { title: '逾期数', value: all.filter((r) => r.overdue).length, suffix: '项' },
    { title: '平均闭环时长', value: Number(avg.toFixed(1)), suffix: '天' },
  ]
})

const deptStats = computed(() => {
  const map: Record<string, { total: number; closed: number }> = {}
  for (const r of list.value) {
    if (r.status === 'voided') continue
    const m = map[r.resp_dept] ?? (map[r.resp_dept] = { total: 0, closed: 0 })
    m.total++
    if (r.status === 'closed') m.closed++
  }
  return Object.entries(map)
    .map(([dept, v]) => ({ dept, ...v, rate: v.total ? Math.round((v.closed / v.total) * 100) : 0 }))
    .sort((a, b) => b.total - a.total)
})
const maxDept = computed(() => Math.max(1, ...deptStats.value.map((d) => d.total)))

const catStats = computed(() =>
  categoryOpts.map((o) => ({
    key: o.value,
    name: o.label,
    total: list.value.filter((r) => r.category === o.value).length,
  })),
)

const areaStats = computed(() => {
  const map: Record<string, number> = {}
  for (const r of list.value) map[r.area] = (map[r.area] ?? 0) + 1
  return Object.entries(map)
    .map(([key, total]) => ({ key, name: key, total }))
    .sort((a, b) => b.total - a.total)
    .slice(0, 5)
})

function pieStyle(items: { key: string; total: number }[]) {
  const total = items.reduce((s, i) => s + i.total, 0) || 1
  let acc = 0
  const segs = items.map((it, idx) => {
    const start = (acc / total) * 100
    acc += it.total
    const end = (acc / total) * 100
    return `${PALETTE[idx % PALETTE.length]} ${start.toFixed(2)}% ${end.toFixed(2)}%`
  })
  return `conic-gradient(${segs.join(',')})`
}

const trend = computed(() => {
  const map: Record<string, { total: number; closed: number }> = {}
  for (const r of list.value) {
    const m = String(r.deadline || '').slice(0, 7)
    if (!m) continue
    const v = map[m] ?? (map[m] = { total: 0, closed: 0 })
    v.total++
    if (r.status === 'closed') v.closed++
  }
  return Object.entries(map)
    .sort(([a], [b]) => a.localeCompare(b))
    .map(([month, v]) => ({ month, ...v }))
})

const trendGeom = computed(() => {
  const t = trend.value
  if (!t.length) return null
  const max = Math.max(1, ...t.map((p) => Math.max(p.total, p.closed)))
  const x0 = 60
  const x1 = 600
  const y0 = 30
  const y1 = 160
  const px = (i: number) => x0 + (x1 - x0) * (t.length === 1 ? 0.5 : i / (t.length - 1))
  const py = (v: number) => y1 - (v / max) * (y1 - y0)
  return {
    total: t.map((p, i) => `${px(i)},${py(p.total)}`).join(' '),
    closed: t.map((p, i) => `${px(i)},${py(p.closed)}`).join(' '),
    pts: t.map((p, i) => ({ x: px(i), yT: py(p.total), yC: py(p.closed), m: p.month })),
  }
})

const overdueRank = computed(() =>
  list.value
    .filter((r) => r.overdue)
    .map((r) => ({ ...r, days: ((r.id * 7) % 20) + 1 }))
    .sort((a, b) => b.days - a.days)
    .slice(0, 6),
)

function applyFilters() {
  applied.value = { ...filters }
}

function resetFilters() {
  filters.resp_dept = undefined
  filters.level = undefined
  filters.category = undefined
  applied.value = {}
}

function drill(query: Record<string, string | number>) {
  router.push({ path: '/hazards', query })
}

function goDetail(id: number) {
  router.push(`/hazards/${id}`)
}

function exportReport() {
  const head = '责任部门,隐患数,闭环数,闭环率(%),逾期数\n'
  const body = deptStats.value
    .map((d) => {
      const od = list.value.filter((r) => r.resp_dept === d.dept && r.overdue).length
      return `${d.dept},${d.total},${d.closed},${d.rate},${od}`
    })
    .join('\n')
  const blob = new Blob(['\ufeff' + head + body], { type: 'text/csv;charset=utf-8' })
  const a = document.createElement('a')
  a.href = URL.createObjectURL(blob)
  a.download = '隐患统计汇总报表.csv'
  a.click()
  URL.revokeObjectURL(a.href)
  ElMessage.success('汇总报表已导出')
}
</script>

<style scoped>
.block {
  margin-bottom: 16px;
}
.card-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.hint {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.bar-row {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 7px 8px;
  border-radius: 4px;
  cursor: pointer;
}
.bar-row:hover {
  background: var(--el-fill-color-light);
}
.bar-label {
  width: 96px;
  font-size: 13px;
  color: var(--el-text-color-primary);
  text-align: right;
  flex-shrink: 0;
}
.bar-track {
  flex: 1;
  height: 14px;
  background: var(--el-fill-color);
  border-radius: 7px;
  overflow: hidden;
}
.bar-fill {
  height: 100%;
  background: var(--el-color-primary);
  border-radius: 7px;
}
.bar-num {
  width: 52px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
  flex-shrink: 0;
}
.pie-wrap {
  display: flex;
  align-items: center;
  gap: 20px;
}
.pie {
  width: 130px;
  height: 130px;
  border-radius: 50%;
  position: relative;
  flex-shrink: 0;
}
.pie::after {
  content: '';
  position: absolute;
  inset: 32px;
  border-radius: 50%;
  background: var(--el-bg-color);
}
.legend {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.legend-item {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 12px;
  cursor: pointer;
  color: var(--el-text-color-regular);
}
.legend-item:hover {
  color: var(--el-color-primary);
}
.dot {
  width: 8px;
  height: 8px;
  border-radius: 2px;
  flex-shrink: 0;
}
.legend-name {
  flex: 1;
  min-width: 0;
}
.legend-num {
  color: var(--el-text-color-secondary);
}
.ellipsis {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.trend-legend {
  display: flex;
  gap: 16px;
  margin-bottom: 8px;
}
.trend-svg {
  width: 100%;
  height: 200px;
}
.pt {
  cursor: pointer;
}
.rank-row {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px;
  border-radius: 4px;
  cursor: pointer;
}
.rank-row:hover {
  background: var(--el-fill-color-light);
}
.rank-no {
  width: 22px;
  height: 22px;
  border-radius: 50%;
  background: var(--el-fill-color);
  color: var(--el-text-color-secondary);
  font-size: 12px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.rank-no.top {
  background: var(--el-color-danger);
  color: var(--el-color-white);
}
.rank-main {
  flex: 1;
  min-width: 0;
}
.rank-title {
  font-size: 13px;
  color: var(--el-text-color-primary);
}
.rank-sub {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  margin-top: 2px;
}
</style>
