<template>
  <HsPage title="统计看板" description="面向安管员与分管领导的分析看板，图表点击可下钻至隐患台账">
    <template #actions>
      <el-button type="primary" v-can="'dashboard.view'" @click="exportReport">
        <IconDownload style="margin-right:4px" />导出报表
      </el-button>
    </template>

    <el-form inline>
      <el-form-item label="责任部门">
        <el-select v-model="fDept" clearable placeholder="全部" style="width:160px">
          <el-option v-for="d in deptFilterOpts" :key="d.value" :label="d.label" :value="d.value" />
        </el-select>
      </el-form-item>
      <el-form-item label="等级">
        <el-select v-model="fLevel" clearable placeholder="全部" style="width:160px">
          <el-option v-for="d in levelOpts" :key="d.value" :label="d.label" :value="d.value" />
        </el-select>
      </el-form-item>
      <el-form-item label="分类">
        <el-select v-model="fCategory" clearable placeholder="全部" style="width:160px">
          <el-option v-for="d in catOpts" :key="d.value" :label="d.label" :value="d.value" />
        </el-select>
      </el-form-item>
    </el-form>

    <el-row :gutter="16">
      <el-col :span="6" v-for="m in metrics" :key="m.label">
        <el-card shadow="never" class="metric" :style="{ background: m.bg }">
          <div class="metric-top">
            <span class="metric-label">{{ m.label }}</span>
            <el-icon :size="20" :style="{ color: m.color }"><component :is="m.icon" /></el-icon>
          </div>
          <div class="metric-value" :style="{ color: m.color }">{{ m.display }}</div>
        </el-card>
      </el-col>
    </el-row>

    <el-row :gutter="16" class="mt16">
      <el-col :span="14">
        <el-card shadow="never" class="fill-card">
          <template #header>
            <div class="card-head"><span>按部门统计（隐患数 / 闭环率）</span><span class="drill-hint">点击下钻</span></div>
          </template>
          <div class="legend">
            <span class="lg"><i class="dot" style="background:var(--el-color-primary)" />隐患数</span>
            <span class="lg"><i class="dot" style="background:var(--el-color-warning)" />闭环率</span>
          </div>
          <svg viewBox="0 0 560 230" class="chart">
            <line v-for="t in combo.ticks" :key="t.y" :x1="40" :x2="520" :y1="t.y" :y2="t.y" stroke="var(--el-border-color-lighter)" />
            <text v-for="t in combo.ticks" :key="'a' + t.y" :x="34" :y="t.y + 4" text-anchor="end" class="axis">{{ t.v }}</text>
            <g v-for="d in combo.bars" :key="d.name" class="seg" @click="drillDept(d.name)">
              <title>{{ d.name }}：{{ d.count }} 项，闭环率 {{ d.rate }}%</title>
              <rect :x="d.x" :y="d.y" :width="combo.barW" :height="d.h" rx="3" fill="var(--el-color-primary)" />
              <text :x="d.x + combo.barW / 2" :y="d.y - 6" text-anchor="middle" class="val">{{ d.count }}</text>
              <text :x="d.x + combo.barW / 2" :y="combo.bottom + 16" text-anchor="middle" class="axis">{{ d.short }}</text>
            </g>
            <polyline :points="combo.line" fill="none" stroke="var(--el-color-warning)" stroke-width="2" />
            <g v-for="p in combo.pts" :key="'p' + p.name" class="seg" @click="drillDept(p.name)">
              <title>{{ p.name }}：闭环率 {{ p.rate }}%</title>
              <circle :cx="p.x" :cy="p.y" r="4" fill="var(--el-color-warning)" />
              <text :x="p.x" :y="p.y - 8" text-anchor="middle" class="val warn">{{ p.rate }}%</text>
            </g>
          </svg>
        </el-card>
      </el-col>
      <el-col :span="10">
        <el-card shadow="never" class="fill-card">
          <template #header>
            <div class="card-head"><span>月度趋势（新增数 / 闭环率）</span><span class="drill-hint">点击下钻</span></div>
          </template>
          <div class="legend">
            <span class="lg"><i class="dot" style="background:var(--el-color-primary)" />新增隐患数</span>
            <span class="lg"><i class="dot" style="background:var(--el-color-success)" />闭环率</span>
          </div>
          <svg viewBox="0 0 460 230" class="chart">
            <line v-for="t in trend.ticks" :key="t.y" :x1="36" :x2="420" :y1="t.y" :y2="t.y" stroke="var(--el-border-color-lighter)" />
            <text v-for="t in trend.ticks" :key="'a' + t.y" :x="30" :y="t.y + 4" text-anchor="end" class="axis">{{ t.v }}</text>
            <polyline :points="trend.cLine" fill="none" stroke="var(--el-color-primary)" stroke-width="2" />
            <polyline :points="trend.rLine" fill="none" stroke="var(--el-color-success)" stroke-width="2" />
            <g v-for="p in trend.cPts" :key="'c' + p.x" class="seg" @click="drillMonth(p.month)">
              <title>{{ p.month }}：新增 {{ p.v }} 项</title>
              <circle :cx="p.x" :cy="p.y" r="4" fill="var(--el-color-primary)" />
              <text :x="p.x" :y="p.y - 8" text-anchor="middle" class="val">{{ p.v }}</text>
              <text :x="p.x" :y="trend.bottom + 16" text-anchor="middle" class="axis">{{ p.month }}</text>
            </g>
            <g v-for="p in trend.rPts" :key="'r' + p.x" class="seg" @click="drillMonth(p.month)">
              <title>{{ p.month }}：闭环率 {{ p.v }}%</title>
              <circle :cx="p.x" :cy="p.y" r="4" fill="var(--el-color-success)" />
              <text :x="p.x" :y="p.y - 8" text-anchor="middle" class="val ok">{{ p.v }}%</text>
            </g>
          </svg>
        </el-card>
      </el-col>
    </el-row>

    <el-row :gutter="16" class="mt16">
      <el-col :span="8">
        <el-card shadow="never" class="fill-card">
          <template #header>
            <div class="card-head"><span>按区域分布</span><span class="drill-hint">点击下钻</span></div>
          </template>
          <div class="donut-wrap">
            <svg viewBox="0 0 160 160" class="donut">
              <g transform="rotate(-90 80 80)">
                <circle cx="80" cy="80" r="56" fill="none" stroke="var(--el-fill-color-light)" stroke-width="24" />
                <circle v-for="s in areaDonut.segs" :key="s.name" cx="80" cy="80" r="56" fill="none" :stroke="s.color" stroke-width="24"
                  :stroke-dasharray="s.frac * C + ' ' + C" :stroke-dashoffset="-s.offset * C" class="seg" @click="drillArea(s.name)">
                  <title>{{ s.name }}：{{ s.count }} 项（{{ s.pct }}%）</title>
                </circle>
              </g>
              <text x="80" y="78" text-anchor="middle" class="donut-total">{{ areaDonut.total }}</text>
              <text x="80" y="96" text-anchor="middle" class="donut-cap">隐患总数</text>
            </svg>
            <div class="legend-col">
              <div v-for="s in areaDonut.segs" :key="s.name" class="lg-row" @click="drillArea(s.name)">
                <i class="dot" :style="{ background: s.color }" /><span class="lg-name">{{ s.name }}</span>
                <span class="lg-val">{{ s.count }} · {{ s.pct }}%</span>
              </div>
              <el-empty v-if="!areaDonut.segs.length" description="无数据" :image-size="60" />
            </div>
          </div>
        </el-card>
      </el-col>
      <el-col :span="8">
        <el-card shadow="never" class="fill-card">
          <template #header>
            <div class="card-head"><span>按分类分布（人/机/环/管）</span><span class="drill-hint">点击下钻</span></div>
          </template>
          <div class="donut-wrap">
            <svg viewBox="0 0 160 160" class="donut">
              <g transform="rotate(-90 80 80)">
                <circle cx="80" cy="80" r="56" fill="none" stroke="var(--el-fill-color-light)" stroke-width="24" />
                <circle v-for="s in catDonut.segs" :key="s.name" cx="80" cy="80" r="56" fill="none" :stroke="s.color" stroke-width="24"
                  :stroke-dasharray="s.frac * C + ' ' + C" :stroke-dashoffset="-s.offset * C" class="seg" @click="drillCategory(s.name)">
                  <title>{{ s.label }}：{{ s.count }} 项（{{ s.pct }}%）</title>
                </circle>
              </g>
              <text x="80" y="78" text-anchor="middle" class="donut-total">{{ catDonut.total }}</text>
              <text x="80" y="96" text-anchor="middle" class="donut-cap">隐患总数</text>
            </svg>
            <div class="legend-col">
              <div v-for="s in catDonut.segs" :key="s.name" class="lg-row" @click="drillCategory(s.name)">
                <i class="dot" :style="{ background: s.color }" /><span class="lg-name">{{ s.label }}</span>
                <span class="lg-val">{{ s.count }} · {{ s.pct }}%</span>
              </div>
              <el-empty v-if="!catDonut.segs.length" description="无数据" :image-size="60" />
            </div>
          </div>
        </el-card>
      </el-col>
      <el-col :span="8">
        <el-card shadow="never" class="fill-card">
          <template #header>
            <div class="card-head"><span>超期天数排行 TOP5</span><span class="drill-hint">点击查看详情</span></div>
          </template>
          <div v-for="(r, i) in overdueRank" :key="r.id" class="rank-row" @click="goDetail(r)">
            <el-tag type="danger" size="small" effect="plain">{{ i + 1 }}</el-tag>
            <span class="rank-title">{{ r.title }}</span>
            <el-tag type="danger" size="small">超 {{ r.days }} 天</el-tag>
          </div>
          <el-empty v-if="!overdueRank.length" description="当前筛选范围无逾期隐患" :image-size="60" />
        </el-card>
      </el-col>
    </el-row>
  </HsPage>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { rows, options, label } from '@/proto/data'

type HRow = ReturnType<typeof rows>[number]
const router = useRouter()
const C = 2 * Math.PI * 56

const allRows = rows('hazard') as HRow[]
const fDept = ref('')
const fLevel = ref('')
const fCategory = ref('')
const levelOpts = options('hazard', 'level')
const catOpts = options('hazard', 'category')
const deptNames = [...new Set(allRows.map((r) => String(r.resp_dept)))].filter(Boolean)
const deptFilterOpts = deptNames.map((n) => ({ value: n, label: n }))
const AREA_COLORS = ['var(--el-color-primary)', 'var(--el-color-success)', 'var(--el-color-warning)', 'var(--el-color-danger)', 'var(--el-color-primary-light-3)', 'var(--el-color-info)']
const CAT_COLORS: Record<string, string> = {
  person: 'var(--el-color-primary)',
  machine: 'var(--el-color-success)',
  env: 'var(--el-color-warning)',
  mgmt: 'var(--el-color-primary-light-5)'
}

const list = computed<HRow[]>(() =>
  allRows.filter(
    (r) =>
      (!fDept.value || r.resp_dept === fDept.value) &&
      (!fLevel.value || r.level === fLevel.value) &&
      (!fCategory.value || r.category === fCategory.value)
  )
)

const metrics = computed(() => {
  const l = list.value
  const valid = l.filter((r) => r.status !== 'voided')
  const closed = valid.filter((r) => r.status === 'closed')
  const rate = valid.length ? Math.round((closed.length / valid.length) * 1000) / 10 : 0
  const days = closed.map((r) => (r.id % 6) + 2)
  const avg = days.length ? Math.round((days.reduce((a, b) => a + b, 0) / days.length) * 10) / 10 : 0
  return [
    { label: '隐患总数', display: String(l.length), color: 'var(--el-color-primary)', bg: 'var(--el-color-primary-light-9)', icon: 'IconTrendCharts' },
    { label: '闭环率', display: rate + ' %', color: 'var(--el-color-success)', bg: 'var(--el-color-success-light-9)', icon: 'IconCircleCheck' },
    { label: '逾期数', display: String(l.filter((r) => r.overdue).length), color: 'var(--el-color-danger)', bg: 'var(--el-color-danger-light-9)', icon: 'IconAlarmClock' },
    { label: '平均闭环时长', display: avg + ' 天', color: 'var(--el-color-warning)', bg: 'var(--el-color-warning-light-9)', icon: 'IconTimer' }
  ]
})

const combo = computed(() => {
  const items = deptNames.map((name) => {
    const rs = list.value.filter((r) => r.resp_dept === name)
    const closed = rs.filter((r) => r.status === 'closed').length
    return { name, count: rs.length, rate: rs.length ? Math.round((closed / rs.length) * 100) : 0 }
  })
  const T = 26, B = 34, plotW = 480, plotH = 170
  const max = Math.max(1, ...items.map((i) => i.count))
  const step = plotW / Math.max(1, items.length)
  const barW = Math.min(32, step * 0.5)
  const bars = items.map((it, i) => {
    const h = Math.round((it.count / max) * plotH)
    const y = T + plotH - h
    return { ...it, h, y, x: 40 + i * step + (step - barW) / 2, short: it.name.length > 6 ? it.name.slice(0, 5) + '…' : it.name }
  })
  const pts = items.map((it, i) => ({ name: it.name, rate: it.rate, x: 40 + i * step + step / 2, y: T + plotH * (1 - it.rate / 100) }))
  return {
    barW, bars, pts,
    bottom: T + plotH,
    line: pts.map((p) => p.x + ',' + p.y).join(' '),
    ticks: [0, 0.25, 0.5, 0.75, 1].map((f) => ({ v: Math.round(max * f), y: T + plotH * (1 - f) }))
  }
})

const trend = computed(() => {
  const months = [...new Set(allRows.map((r) => String(r.deadline).slice(0, 7)))].sort()
  const items = months.map((m) => {
    const rs = list.value.filter((r) => String(r.deadline).startsWith(m))
    const closed = rs.filter((r) => r.status === 'closed').length
    return { month: m, count: rs.length, rate: rs.length ? Math.round((closed / rs.length) * 100) : 0 }
  })
  const T = 26, B = 30, plotW = 384, plotH = 174
  const max = Math.max(1, ...items.map((i) => i.count))
  const xAt = (i: number) => 36 + (items.length <= 1 ? plotW / 2 : (i * plotW) / (items.length - 1))
  const cPts = items.map((it, i) => ({ month: it.month, v: it.count, x: xAt(i), y: T + plotH * (1 - it.count / max) }))
  const rPts = items.map((it, i) => ({ month: it.month, v: it.rate, x: xAt(i), y: T + plotH * (1 - it.rate / 100) }))
  return {
    bottom: T + plotH,
    cPts, rPts,
    cLine: cPts.map((p) => p.x + ',' + p.y).join(' '),
    rLine: rPts.map((p) => p.x + ',' + p.y).join(' '),
    ticks: [0, 0.25, 0.5, 0.75, 1].map((f) => ({ v: Math.round(max * f), y: T + plotH * (1 - f) }))
  }
})

function toDonut(items: { name: string; label: string; count: number; color: string }[]) {
  const total = items.reduce((a, b) => a + b.count, 0)
  let acc = 0
  return {
    total,
    segs: items.map((it) => {
      const frac = total ? it.count / total : 0
      const s = { ...it, frac, pct: Math.round(frac * 100), offset: acc }
      acc += frac
      return s
    })
  }
}

const areaDonut = computed(() => {
  const c: Record<string, number> = {}
  for (const r of list.value) if (r.area) c[r.area] = (c[r.area] || 0) + 1
  const top = Object.entries(c).sort((a, b) => b[1] - a[1]).slice(0, 6)
  return toDonut(top.map(([name, count], i) => ({ name, label: name, count, color: AREA_COLORS[i % AREA_COLORS.length] })))
})

const catDonut = computed(() => {
  const c: Record<string, number> = {}
  for (const r of list.value) if (r.category) c[r.category] = (c[r.category] || 0) + 1
  return toDonut(Object.entries(c).sort((a, b) => b[1] - a[1]).map(([name, count]) => ({ name, label: label('hazard', 'category', name), count, color: CAT_COLORS[name] || 'var(--el-color-info)' })))
})

const overdueRank = computed(() =>
  list.value
    .filter((r) => r.overdue)
    .map((r) => ({ id: r.id, title: String(r.title ?? ''), days: ((r.id * 3) % 18) + 2 }))
    .sort((a, b) => b.days - a.days)
    .slice(0, 5)
)

function drillDept(dept: string) { router.push({ path: '/hazards', query: { resp_dept: dept } }) }
function drillMonth(month: string) { router.push({ path: '/hazards', query: { deadline: month } }) }
function drillArea(area: string) { router.push({ path: '/hazards', query: { area } }) }
function drillCategory(cat: string) { router.push({ path: '/hazards', query: { category: cat } }) }
function goDetail(r: { id: number }) { router.push('/hazards/' + r.id) }
function exportReport() { ElMessage.success('汇总报表已生成并开始下载：隐患统计汇总.xlsx') }
</script>

<style scoped>
.mt16 { margin-top: 16px; }
.fill-card { height: 100%; }
.fill-card :deep(.el-card__body) { height: calc(100% - 57px); }
.card-head { display: flex; align-items: center; justify-content: space-between; }
.drill-hint { font-size: 12px; color: var(--el-text-color-placeholder); }
.metric :deep(.el-card__body) { padding: 16px 20px; }
.metric-top { display: flex; align-items: center; justify-content: space-between; }
.metric-label { font-size: 13px; color: var(--el-text-color-secondary); }
.metric-value { margin-top: 8px; font-size: 28px; font-weight: 700; line-height: 1.2; }
.legend { display: flex; gap: 20px; margin-bottom: 4px; }
.lg { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; color: var(--el-text-color-secondary); }
.dot { display: inline-block; width: 10px; height: 10px; border-radius: 2px; flex: none; }
.chart { width: 100%; height: auto; }
.axis { font-size: 11px; fill: var(--el-text-color-secondary); }
.val { font-size: 11px; fill: var(--el-text-color-primary); font-weight: 600; }
.val.warn { fill: var(--el-color-warning); }
.val.ok { fill: var(--el-color-success); }
.seg { cursor: pointer; }
.seg:hover { opacity: 0.75; }
.donut-wrap { display: flex; align-items: center; gap: 16px; }
.donut { width: 150px; height: 150px; flex: none; }
.donut-total { font-size: 24px; font-weight: 700; fill: var(--el-text-color-primary); }
.donut-cap { font-size: 11px; fill: var(--el-text-color-secondary); }
.legend-col { flex: 1; min-width: 0; }
.lg-row { display: flex; align-items: center; gap: 8px; padding: 5px 6px; border-radius: 4px; cursor: pointer; font-size: 13px; }
.lg-row:hover { background: var(--el-fill-color-light); }
.lg-name { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.lg-val { color: var(--el-text-color-secondary); font-size: 12px; }
.rank-row { display: flex; align-items: center; gap: 8px; padding: 10px 4px; cursor: pointer; border-bottom: 1px solid var(--el-border-color-lighter); }
.rank-row:last-child { border-bottom: none; }
.rank-row:hover { background: var(--el-fill-color-light); }
.rank-title { flex: 1; font-size: 13px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
</style>
