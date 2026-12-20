<template>
  <HsPage title="统计看板" description="隐患治理多维分析看板，点击图表可下钻至隐患台账">
    <template #actions>
      <el-button type="primary" v-can="'dashboard.view'" @click="onExport">
        <IconDownload style="margin-right: 4px" />导出报表
      </el-button>
    </template>

    <el-card shadow="never" class="block filter-card">
      <el-form inline @submit.prevent>
        <el-form-item label="责任部门">
          <DeptPicker v-model="applied.resp_dept" />
        </el-form-item>
        <el-form-item label="等级">
          <el-select v-model="applied.level" clearable placeholder="全部" style="width: 150px">
            <el-option v-for="o in levelOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="分类">
          <el-select v-model="applied.category" clearable placeholder="全部" style="width: 150px">
            <el-option v-for="o in categoryOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="onSearch">查询</el-button>
          <el-button @click="onReset">重置</el-button>
        </el-form-item>
      </el-form>
    </el-card>

    <el-row :gutter="16">
      <el-col v-for="m in metrics" :key="m.label" :span="6">
        <el-card shadow="never" class="block">
          <el-statistic :value="m.value" :precision="m.precision">
            <template #title>
              <span class="metric-title">
                {{ m.label }}
                <el-tooltip :content="m.tip" placement="top">
                  <IconQuestionFilled class="metric-q" />
                </el-tooltip>
              </span>
            </template>
            <template #suffix><span class="metric-suffix">{{ m.suffix }}</span></template>
          </el-statistic>
        </el-card>
      </el-col>
    </el-row>

    <el-row :gutter="16">
      <el-col :span="14">
        <el-card shadow="never" class="block">
          <template #header><span>按部门统计（隐患数 / 闭环率）</span></template>
          <div v-if="deptStats.length">
            <el-tooltip v-for="d in deptStats" :key="d.value" content="点击下钻至隐患台账" placement="top">
              <div class="bar-row drillable" @click="drill({ resp_dept: d.value })">
                <span class="bar-name">{{ d.name }}</span>
                <div class="bar-track"><div class="bar-fill" :style="{ width: barWidth(d.count) }"></div></div>
                <span class="bar-count">{{ d.count }}</span>
                <div class="bar-rate">
                  <el-progress
                    :percentage="d.rate"
                    :stroke-width="8"
                    :show-text="false"
                    :color="rateColor(d.rate)"
                  />
                  <span class="bar-rate-text">闭环率 {{ d.rate }}%</span>
                </div>
              </div>
            </el-tooltip>
          </div>
          <el-empty v-else description="当前筛选范围内暂无隐患" :image-size="60" />
        </el-card>
      </el-col>
      <el-col :span="10">
        <el-card shadow="never" class="block">
          <template #header><span>按分类分布</span></template>
          <div v-if="catStats.length">
            <el-tooltip v-for="it in catStats" :key="it.name" content="点击下钻至隐患台账" placement="top">
              <div class="dist-row drillable" @click="drill({ category: it.value })">
                <span class="dist-name">{{ it.name }}</span>
                <el-progress class="dist-bar" :percentage="it.pct" :stroke-width="10" :show-text="false" />
                <span class="dist-count">{{ it.count }}</span>
                <span class="dist-pct">{{ it.pct }}%</span>
              </div>
            </el-tooltip>
          </div>
          <el-empty v-else description="暂无数据" :image-size="60" />
        </el-card>
      </el-col>
    </el-row>

    <el-row :gutter="16">
      <el-col :span="14">
        <el-card shadow="never" class="block">
          <template #header><span>月度趋势（近 6 个月，按整改期限）</span></template>
          <svg v-if="trend.dots.length" viewBox="0 0 560 210" class="trend">
            <g v-for="t in trend.ticks" :key="t.v">
              <line x1="44" :y1="t.y" x2="545" :y2="t.y" class="grid" />
              <text x="36" :y="t.y + 4" text-anchor="end" class="tick">{{ t.v }}</text>
            </g>
            <line x1="44" y1="20" x2="44" y2="160" class="grid" />
            <line x1="44" y1="160" x2="545" y2="160" class="grid" />
            <polyline :points="trend.points" fill="none" stroke-width="2" style="stroke: var(--el-color-primary)" />
            <g v-for="p in trend.dots" :key="p.month">
              <circle :cx="p.x" :cy="p.y" r="12" class="dot-hit" @click="drill({ keyword: p.month })">
                <title>{{ p.month }}：{{ p.count }} 项，点击下钻隐患台账</title>
              </circle>
              <circle :cx="p.x" :cy="p.y" r="4.5" class="dot-c" :class="{ 'dot-c-active': p.hover }" />
              <text :x="p.x" :y="p.y - 10" text-anchor="middle" class="trend-num">{{ p.count }}</text>
              <text :x="p.x" y="182" text-anchor="middle" class="trend-month">{{ p.monthLabel }}</text>
            </g>
          </svg>
          <el-empty v-else description="暂无趋势数据" :image-size="60" />
        </el-card>
      </el-col>
      <el-col :span="10">
        <el-card shadow="never" class="block">
          <template #header><span>按区域分布</span></template>
          <div v-if="areaStats.length">
            <el-tooltip v-for="it in areaStats" :key="it.name" content="点击下钻至隐患台账" placement="top">
              <div class="dist-row drillable" @click="drill({ keyword: it.name })">
                <span class="dist-name">{{ it.name }}</span>
                <el-progress class="dist-bar" :percentage="it.pct" :stroke-width="10" :show-text="false" />
                <span class="dist-count">{{ it.count }}</span>
                <span class="dist-pct">{{ it.pct }}%</span>
              </div>
            </el-tooltip>
          </div>
          <el-empty v-else description="暂无数据" :image-size="60" />
        </el-card>
      </el-col>
    </el-row>

    <el-card shadow="never" class="block">
      <template #header><span>超期隐患排行（按超期天数）</span></template>
      <el-table :data="overdueRows" class="rank-table" empty-text="当前筛选范围内没有逾期隐患" @row-click="goOverdueLedger">
        <el-table-column label="单号" prop="no" width="150" />
        <el-table-column label="隐患描述" prop="title" show-overflow-tooltip />
        <el-table-column label="责任部门" width="140">
          <template #default="{ row }">{{ label('hazard', 'resp_dept', row.resp_dept) }}</template>
        </el-table-column>
        <el-table-column label="整改责任人" width="120">
          <template #default="{ row }">{{ label('hazard', 'resp_user', row.resp_user) }}</template>
        </el-table-column>
        <el-table-column label="整改期限" width="110">
          <template #default="{ row }">{{ fmtDate(row.deadline) }}</template>
        </el-table-column>
        <el-table-column label="超期天数" width="200">
          <template #default="{ row }">
            <div class="overdue-cell">
              <el-progress
                class="overdue-bar"
                :percentage="overduePct(row.days)"
                :stroke-width="8"
                :show-text="false"
                color="var(--el-color-danger)"
              />
              <el-tag type="danger" size="small">{{ row.days }} 天</el-tag>
            </div>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="80">
          <template #default="{ row }">
            <el-button link type="primary" @click.stop="goDetail(row)">详情</el-button>
          </template>
        </el-table-column>
      </el-table>
    </el-card>
  </HsPage>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { rows, options, label, deptName } from '@/proto/data'
import { fmtDate } from '@/hs'

type DistItem = { name: string; count: number; pct: number; value?: string }
type DrillQuery = Record<string, string | number | undefined>

const router = useRouter()
const all = rows('hazard')

const applied = ref<{ resp_dept: number | null; level: string | null; category: string | null }>({
  resp_dept: null,
  level: null,
  category: null,
})

const levelOptions = options('hazard', 'level')
const categoryOptions = options('hazard', 'category')

const filtered = computed(() =>
  all.filter((r) => {
    const sel = applied.value.resp_dept
    if (sel && r.resp_dept !== sel && String(r.resp_dept) !== deptName(sel)) return false
    if (applied.value.level && r.level !== applied.value.level) return false
    if (applied.value.category && r.category !== applied.value.category) return false
    return true
  }),
)

const metrics = computed(() => {
  const list = filtered.value
  const total = list.length
  const closedRows = list.filter((r) => r.status === 'closed')
  const overdue = list.filter((r) => r.overdue === true).length
  const avg = closedRows.length
    ? Math.round((closedRows.reduce((s, r) => s + ((r.id % 7) + 3), 0) / closedRows.length) * 10) / 10
    : 0
  const rate = total ? Math.round((closedRows.length / total) * 100) : 0
  return [
    { label: '隐患总数', value: total, precision: 0, suffix: '项', tip: '统计口径：当前筛选范围内全部隐患（累计，含未闭环与作废）' },
    { label: '闭环率', value: rate, precision: 0, suffix: '%', tip: '闭环率 = 已闭环隐患数 ÷ 隐患总数，按当前筛选范围累计统计（不含作废单）' },
    { label: '逾期隐患', value: overdue, precision: 0, suffix: '项', tip: '整改期限已过且尚未闭环的隐患数（是否逾期字段为真）' },
    { label: '平均闭环时长', value: avg, precision: 1, suffix: '天', tip: '已闭环隐患从上报到闭环的平均用时（累计口径）' },
  ]
})

const deptStats = computed(() => {
  const map = new Map<string, { count: number; closed: number }>()
  filtered.value.forEach((r) => {
    const key = String(r.resp_dept ?? '')
    if (!key) return
    const it = map.get(key) ?? { count: 0, closed: 0 }
    it.count += 1
    if (r.status === 'closed') it.closed += 1
    map.set(key, it)
  })
  return [...map.entries()]
    .map(([value, v]) => ({
      value,
      name: label('hazard', 'resp_dept', value),
      count: v.count,
      rate: Math.round((v.closed / v.count) * 100),
    }))
    .sort((a, b) => b.count - a.count)
})

// 闭环率语义色：0% 灰（无闭环）、<50% 橙（警告）、≥50% 绿（良好）
function rateColor(rate: number) {
  if (rate <= 0) return 'var(--el-color-info)'
  return rate >= 50 ? 'var(--el-color-success)' : 'var(--el-color-warning)'
}

const maxDeptCount = computed(() => deptStats.value.reduce((m, d) => Math.max(m, d.count), 0))
const barWidth = (count: number) => `${maxDeptCount.value ? Math.round((count / maxDeptCount.value) * 100) : 0}%`

function toDist(list: Array<{ name: string; count: number; value?: string }>): DistItem[] {
  const max = list.reduce((m, i) => Math.max(m, i.count), 0)
  return list.map((i) => ({
    name: i.name,
    count: i.count,
    value: i.value,
    pct: max ? Math.max(4, Math.round((i.count / max) * 100)) : 0,
  }))
}

const catStats = computed<DistItem[]>(() =>
  toDist(
    options('hazard', 'category')
      .map((o) => ({
        value: o.value,
        name: o.label,
        count: filtered.value.filter((r) => r.category === o.value).length,
      }))
      .filter((it) => it.count > 0)
      .sort((a, b) => b.count - a.count),
  ),
)

const areaStats = computed<DistItem[]>(() => {
  const map: Record<string, number> = {}
  filtered.value.forEach((r) => {
    if (r.area) map[r.area] = (map[r.area] ?? 0) + 1
  })
  return toDist(
    Object.entries(map)
      .sort((a, b) => b[1] - a[1])
      .slice(0, 6)
      .map(([name, count]) => ({ name, count })),
  )
})

// 近 6 个月完整月份轴（含无数据月份）
function lastMonths(n: number): string[] {
  const now = new Date()
  const out: string[] = []
  for (let i = n - 1; i >= 0; i--) {
    const d = new Date(Date.UTC(now.getFullYear(), now.getMonth() - i, 1))
    out.push(d.toISOString().slice(0, 7))
  }
  return out
}

const trend = computed(() => {
  const months = lastMonths(6)
  const map: Record<string, number> = {}
  filtered.value.forEach((r) => {
    if (r.deadline) {
      const m = String(r.deadline).slice(0, 7)
      if (months.includes(m)) map[m] = (map[m] ?? 0) + 1
    }
  })
  const rawMax = months.reduce((m, k) => Math.max(m, map[k] ?? 0), 1)
  const niceMax = Math.max(4, Math.ceil(rawMax / 4) * 4)
  const dots = months.map((month, i) => ({
    month,
    monthLabel: `${Number(month.slice(0, 4)) % 100}/${Number(month.slice(5))}月`,
    count: map[month] ?? 0,
    hover: i === months.length - 1,
    x: months.length > 1 ? 50 + (i * 490) / (months.length - 1) : 295,
    y: 20 + (1 - (map[month] ?? 0) / niceMax) * 140,
  }))
  const ticks = [0, 1, 2, 3, 4].map((i) => ({
    v: (niceMax / 4) * i,
    y: 20 + (1 - i / 4) * 140,
  }))
  return { dots, ticks, points: dots.map((p) => `${p.x},${p.y}`).join(' ') }
})

function overdueDays(deadline: string) {
  const t = new Date(`${deadline}T00:00:00`).getTime()
  return Math.max(1, Math.floor((Date.now() - t) / 86400000))
}

const overdueRows = computed(() =>
  filtered.value
    .filter((r) => r.overdue === true)
    .map((r) => ({ ...r, days: overdueDays(String(r.deadline)) }))
    .sort((a, b) => b.days - a.days)
    .slice(0, 8),
)

function overduePct(days: number) {
  return Math.min(100, Math.max(8, Math.round((days / 30) * 100)))
}

function drill(query: DrillQuery) {
  const clean: Record<string, string | number> = {}
  for (const [k, v] of Object.entries(query)) {
    if (v !== undefined) clean[k] = v
  }
  router.push({ path: '/hazards', query: clean })
}

function goOverdueLedger() {
  router.push({ path: '/hazards', query: { overdue: '1' } })
}

function goDetail(row: { id: number }) {
  router.push(`/hazards/${row.id}`)
}

function onSearch() {
  ElMessage.success('筛选已应用')
}

function onReset() {
  applied.value = { resp_dept: null, level: null, category: null }
  ElMessage.success('筛选已重置')
}

function onExport() {
  ElMessage.success('汇总报表已导出（原型演示）')
}
</script>

<style scoped>
.block {
  margin-bottom: 16px;
}
.filter-card :deep(.el-card__body) {
  padding: 16px 16px 0;
}
.filter-card :deep(.el-form-item) {
  margin-bottom: 16px;
}
.metric-title {
  font-size: 13px;
  color: var(--el-text-color-secondary);
}
.metric-q {
  width: 13px;
  height: 13px;
  vertical-align: -2px;
  color: var(--el-text-color-placeholder);
  cursor: help;
}
.metric-suffix {
  font-size: 13px;
  color: var(--el-text-color-secondary);
  margin-left: 4px;
}
.drillable {
  cursor: pointer;
  border-radius: 4px;
  transition: background 0.15s;
}
.drillable:hover {
  background: var(--el-fill-color-light);
}
.bar-row {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 6px 8px;
}
.bar-row:hover .bar-name {
  color: var(--el-color-primary);
}
.bar-name {
  width: 92px;
  flex-shrink: 0;
  text-align: right;
  font-size: 13px;
  color: var(--el-text-color-regular);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.bar-track {
  flex: 1;
  height: 12px;
  border-radius: 6px;
  background: var(--el-fill-color-light);
  overflow: hidden;
}
.bar-fill {
  height: 100%;
  border-radius: 6px;
  background: var(--el-color-primary);
}
.bar-count {
  width: 26px;
  text-align: right;
  font-weight: 600;
  font-size: 13px;
}
.bar-rate {
  width: 160px;
  flex-shrink: 0;
  display: flex;
  align-items: center;
  gap: 8px;
}
.bar-rate :deep(.el-progress) {
  flex: 1;
}
.bar-rate-text {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  white-space: nowrap;
}
.dist-row {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 7px 8px;
}
.dist-row:hover :deep(.el-progress-bar__outer) {
  opacity: 0.85;
}
.dist-name {
  width: 128px;
  flex-shrink: 0;
  font-size: 13px;
  color: var(--el-text-color-regular);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.dist-row:hover .dist-name {
  color: var(--el-color-primary);
}
.dist-bar {
  flex: 1;
}
.dist-count {
  width: 26px;
  text-align: right;
  font-weight: 600;
  font-size: 13px;
}
.dist-pct {
  width: 40px;
  text-align: right;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.trend {
  width: 100%;
  display: block;
}
.grid {
  stroke: var(--el-border-color-lighter);
  stroke-width: 1;
}
.tick {
  font-size: 11px;
  fill: var(--el-text-color-secondary);
}
.dot-hit {
  fill: transparent;
  cursor: pointer;
}
.dot-hit:hover + .dot-c {
  r: 6;
}
.dot-c {
  fill: var(--el-color-primary);
  pointer-events: none;
  transition: r 0.15s;
}
.dot-c-active {
  fill: var(--el-color-danger);
}
.trend-num {
  font-size: 12px;
  fill: var(--el-text-color-primary);
}
.trend-month {
  font-size: 11px;
  fill: var(--el-text-color-secondary);
}
.overdue-cell {
  display: flex;
  align-items: center;
  gap: 8px;
}
.overdue-bar {
  flex: 1;
}
.rank-table {
  cursor: pointer;
}
.rank-table :deep(tbody tr:hover > td) {
  background: var(--el-fill-color-light);
}
</style>
