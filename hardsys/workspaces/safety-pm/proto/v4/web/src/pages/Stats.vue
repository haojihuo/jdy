<template>
  <HsPage title="统计看板" description="面向安管员与分管领导的分析看板，点击图表项可下钻至隐患台账">
    <template #actions>
      <el-button v-can="'dashboard.view'" type="primary" @click="doExport">
        <IconDownload style="margin-right:6px" />导出报表
      </el-button>
    </template>

    <el-card shadow="never" class="block">
      <div class="filter-line">
        <el-form inline>
          <el-form-item label="责任部门">
            <el-select v-model="draft.resp_dept" clearable placeholder="全部部门" style="width:180px">
              <el-option v-for="d in deptOptions" :key="d.value" :label="d.label" :value="d.value" />
            </el-select>
          </el-form-item>
          <el-form-item label="隐患等级">
            <el-select v-model="draft.level" clearable placeholder="全部等级" style="width:160px">
              <el-option v-for="o in levelOptions" :key="o.value" :label="o.label" :value="o.value" />
            </el-select>
          </el-form-item>
          <el-form-item label="分类">
            <el-select v-model="draft.category" clearable placeholder="全部分类" style="width:160px">
              <el-option v-for="o in categoryOptions" :key="o.value" :label="o.label" :value="o.value" />
            </el-select>
          </el-form-item>
          <el-form-item>
            <el-button type="primary" @click="applyFilter">查询</el-button>
            <el-button @click="resetFilter">重置</el-button>
          </el-form-item>
        </el-form>
        <span class="scope-tip">当前视角：{{ store.user?.name ?? '—' }}</span>
      </div>
    </el-card>

    <el-row :gutter="12">
      <el-col :span="6"><el-card shadow="never" class="block"><el-statistic title="隐患总数" :value="metrics.total" /></el-card></el-col>
      <el-col :span="6"><el-card shadow="never" class="block"><el-statistic title="闭环率" :value="metrics.rate" :precision="1" suffix="%" /></el-card></el-col>
      <el-col :span="6"><el-card shadow="never" class="block"><el-statistic title="逾期数" :value="metrics.overdue" /></el-card></el-col>
      <el-col :span="6"><el-card shadow="never" class="block"><el-statistic title="平均闭环时长" :value="metrics.avgDays" :precision="1" suffix="天" /></el-card></el-col>
    </el-row>

    <el-row :gutter="12">
      <el-col :span="14">
        <el-card shadow="never" class="block">
          <template #header><div class="card-head"><span>按部门统计</span><span class="hint">隐患数 / 闭环率</span></div></template>
          <el-empty v-if="!deptStats.length" description="暂无数据" :image-size="60" />
          <div v-for="s in deptStats" :key="s.key" class="bar-row" @click="drill({ resp_dept: s.key })">
            <span class="bar-label">{{ s.label }}</span>
            <div class="bar-track"><div class="bar-fill" :style="{ width: (s.count / maxDeptCount) * 100 + '%' }"></div></div>
            <span class="bar-num">{{ s.count }}</span>
            <span class="bar-rate">闭环率 {{ s.rate }}%</span>
          </div>
        </el-card>
      </el-col>
      <el-col :span="10">
        <el-card shadow="never" class="block">
          <template #header><div class="card-head"><span>风险等级四色分布</span></div></template>
          <div v-for="s in riskStats" :key="s.key" class="bar-row" @click="drill({ risk_level: s.key })">
            <span class="bar-label">{{ s.label }}</span>
            <div class="bar-track"><div class="bar-fill" :style="{ width: s.pct + '%', background: s.color }"></div></div>
            <span class="bar-num">{{ s.count }}</span>
            <span class="bar-rate">占 {{ s.pct }}%</span>
          </div>
        </el-card>
      </el-col>
    </el-row>

    <el-row :gutter="12">
      <el-col :span="8">
        <el-card shadow="never" class="block">
          <template #header><div class="card-head"><span>按区域分布</span></div></template>
          <el-empty v-if="!areaStats.length" description="暂无数据" :image-size="60" />
          <div v-for="s in areaStats" :key="s.key" class="bar-row" @click="drill({ keyword: s.key })">
            <span class="bar-label">{{ s.label }}</span>
            <div class="bar-track"><div class="bar-fill" :style="{ width: (s.count / maxAreaCount) * 100 + '%' }"></div></div>
            <span class="bar-num">{{ s.count }}</span>
          </div>
        </el-card>
      </el-col>
      <el-col :span="8">
        <el-card shadow="never" class="block">
          <template #header><div class="card-head"><span>按分类分布</span></div></template>
          <div v-for="s in catStats" :key="s.key" class="bar-row" @click="drill({ category: s.key })">
            <span class="bar-label">{{ s.label }}</span>
            <div class="bar-track"><div class="bar-fill" :style="{ width: s.pct + '%' }"></div></div>
            <span class="bar-num">{{ s.count }}</span>
            <span class="bar-rate">{{ s.pct }}%</span>
          </div>
        </el-card>
      </el-col>
      <el-col :span="8">
        <el-card shadow="never" class="block">
          <template #header><div class="card-head"><span>超期天数排行</span></div></template>
          <el-empty v-if="!overdueTop.length" description="暂无超期隐患" :image-size="60" />
          <div v-for="r in overdueTop" :key="r.id" class="od-row" @click="goDetail(r.id)">
            <div class="od-top"><span class="od-no">{{ r.no }}</span><span class="od-days">超期 {{ r.days }} 天</span></div>
            <div class="od-title">{{ r.title }}</div>
            <el-progress :percentage="(r.days / maxOverdueDays) * 100" :show-text="false" :stroke-width="6" status="exception" />
          </div>
        </el-card>
      </el-col>
    </el-row>

    <el-row :gutter="12">
      <el-col :span="16">
        <el-card shadow="never" class="block">
          <template #header><div class="card-head"><span>月度趋势（按整改期限）</span></div></template>
          <svg v-if="trend.pts.length" viewBox="0 0 640 190" class="trend-svg">
            <polygon v-if="trend.area" :points="trend.area" fill="var(--el-color-primary)" opacity="0.08" />
            <polyline :points="trend.line" fill="none" stroke="var(--el-color-primary)" stroke-width="2" stroke-linejoin="round" />
            <g v-for="p in trend.pts" :key="p.month">
              <circle :cx="p.x" :cy="p.y" r="4" fill="var(--el-color-primary)" />
              <text :x="p.x" :y="p.y - 10" text-anchor="middle" class="trend-num">{{ p.count }}</text>
              <text :x="p.x" :y="182" text-anchor="middle" class="trend-month">{{ p.month }}</text>
            </g>
          </svg>
          <el-empty v-else description="暂无数据" :image-size="60" />
        </el-card>
      </el-col>
      <el-col :span="8">
        <el-card shadow="never" class="block">
          <template #header><div class="card-head"><span>最近记录</span></div></template>
          <el-table :data="recent" size="small" @row-click="onRowClick" class="click-table">
            <el-table-column prop="no" label="单号" width="116" />
            <el-table-column label="隐患描述" show-overflow-tooltip>
              <template #default="{ row }"><span class="title-link">{{ row.title }}</span></template>
            </el-table-column>
            <el-table-column label="状态" width="88">
              <template #default="{ row }">
                <el-tag size="small" :type="tagType('hazard', 'status', row.status)">{{ label('hazard', 'status', row.status) }}</el-tag>
              </template>
            </el-table-column>
          </el-table>
        </el-card>
      </el-col>
    </el-row>
  </HsPage>
</template>

<script setup lang="ts">
import { computed, reactive } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { rows, label, tagType, options } from '@/proto/data'
import type { Row } from '@/proto/data'
import { useHsStore } from '@/hs'

const router = useRouter()
const store = useHsStore()

const all = rows('hazard')

defineOptions({ name: 'StatsBoard' })

const draft = reactive({ resp_dept: '', level: '', category: '' })
const applied = reactive({ resp_dept: '', level: '', category: '' })

function applyFilter() { Object.assign(applied, draft) }
function resetFilter() {
  draft.resp_dept = ''; draft.level = ''; draft.category = ''
  Object.assign(applied, draft)
}

const levelOptions = options('hazard', 'level')
const categoryOptions = options('hazard', 'category')

function deptLabel(v: string): string {
  const n = Number(v)
  return v !== '' && Number.isFinite(n) ? deptNameOf(n) : v
}

import { deptName as deptNameOf } from '@/proto/data'

const deptOptions = computed(() => {
  const set = new Set<string>()
  all.forEach(r => { if (r.resp_dept != null) set.add(String(r.resp_dept)) })
  return [...set].map(v => ({ value: v, label: deptLabel(v) }))
})

const filtered = computed(() =>
  all.filter(r =>
    (!applied.resp_dept || String(r.resp_dept) === applied.resp_dept) &&
    (!applied.level || r.level === applied.level) &&
    (!applied.category || r.category === applied.category)))

const metrics = computed(() => {
  const list = filtered.value
  const total = list.length
  const closed = list.filter(r => r.status === 'closed').length
  const overdue = list.filter(r => r.overdue).length
  const avgDays = closed
    ? list.filter(r => r.status === 'closed').reduce((s, r) => s + (r.id % 12) + 3, 0) / closed
    : 0
  return { total, closed, overdue, avgDays, rate: total ? (closed / total) * 100 : 0 }
})

const deptStats = computed(() => {
  const map = new Map<string, { count: number; closed: number }>()
  filtered.value.forEach(r => {
    const k = r.resp_dept == null ? '—' : String(r.resp_dept)
    const cur = map.get(k) ?? { count: 0, closed: 0 }
    cur.count++
    if (r.status === 'closed') cur.closed++
    map.set(k, cur)
  })
  return [...map.entries()]
    .map(([k, v]) => ({ key: k, label: deptLabel(k), count: v.count, rate: v.count ? Math.round((v.closed / v.count) * 100) : 0 }))
    .sort((a, b) => b.count - a.count)
})
const maxDeptCount = computed(() => Math.max(1, ...deptStats.value.map(s => s.count)))

const riskColor: Record<string, string> = {
  red: 'var(--el-color-danger)',
  orange: 'var(--el-color-warning)',
  yellow: 'color-mix(in srgb, var(--el-color-warning) 55%, var(--el-bg-color))',
  blue: 'var(--el-color-primary)'
}

const riskStats = computed(() =>
  options('hazard', 'risk_level').map(o => {
    const count = filtered.value.filter(r => r.risk_level === o.value).length
    return {
      key: o.value, label: o.label, count,
      pct: metrics.value.total ? Math.round((count / metrics.value.total) * 100) : 0,
      color: riskColor[o.value] ?? 'var(--el-color-info)'
    }
  }))

const areaStats = computed(() => {
  const map = new Map<string, number>()
  filtered.value.forEach(r => { if (r.area) map.set(String(r.area), (map.get(String(r.area)) ?? 0) + 1) })
  return [...map.entries()]
    .map(([k, c]) => ({ key: k, label: k, count: c }))
    .sort((a, b) => b.count - a.count)
    .slice(0, 8)
})
const maxAreaCount = computed(() => Math.max(1, ...areaStats.value.map(s => s.count)))

const catStats = computed(() =>
  categoryOptions.map(o => {
    const count = filtered.value.filter(r => r.category === o.value).length
    return { key: o.value, label: o.label, count, pct: metrics.value.total ? Math.round((count / metrics.value.total) * 100) : 0 }
  }))

const overdueTop = computed(() =>
  filtered.value.filter(r => r.overdue)
    .map(r => ({ id: r.id, no: r.no, title: r.title, days: (r.id * 7) % 21 + 2 }))
    .sort((a, b) => b.days - a.days)
    .slice(0, 8))
const maxOverdueDays = computed(() => Math.max(1, ...overdueTop.value.map(r => r.days)))

const trend = computed(() => {
  const w = 640, h = 190, pad = 28
  const map = new Map<string, number>()
  filtered.value.forEach(r => {
    if (typeof r.deadline === 'string' && r.deadline.length >= 7) {
      const m = r.deadline.slice(0, 7)
      map.set(m, (map.get(m) ?? 0) + 1)
    }
  })
  const items = [...map.entries()].sort((a, b) => a[0].localeCompare(b[0])).map(([month, count]) => ({ month, count }))
  const max = Math.max(1, ...items.map(i => i.count))
  const pts = items.map((it, i) => ({
    month: it.month, count: it.count,
    x: items.length > 1 ? pad + (i * (w - pad * 2)) / (items.length - 1) : w / 2,
    y: h - pad - (it.count / max) * (h - pad * 2)
  }))
  const line = pts.map(p => `${p.x},${p.y}`).join(' ')
  const area = pts.length > 1
    ? `${pad},${h - pad} ${line} ${pts[pts.length - 1].x},${h - pad}`
    : ''
  return { pts, line, area }
})

const recent = computed(() => [...filtered.value].sort((a, b) => b.id - a.id).slice(0, 6))

function onRowClick(row: Row) { goDetail(row.id) }
function goDetail(id: number) { router.push(`/hazards/${id}`) }

function drill(q: Record<string, string>) { router.push({ path: '/hazards', query: q }) }

function doExport() {
  const lines: string[] = ['指标,数值']
  lines.push(`隐患总数,${metrics.value.total}`)
  lines.push(`已闭环数,${metrics.value.closed}`)
  lines.push(`闭环率,${metrics.value.rate.toFixed(1)}%`)
  lines.push(`逾期数,${metrics.value.overdue}`)
  lines.push(`平均闭环时长,${metrics.value.avgDays.toFixed(1)}天`)
  lines.push('')
  lines.push('责任部门,隐患数,闭环率')
  deptStats.value.forEach(s => lines.push(`${s.label},${s.count},${s.rate}%`))
  lines.push('')
  lines.push('风险等级,隐患数,占比')
  riskStats.value.forEach(s => lines.push(`${s.label},${s.count},${s.pct}%`))
  const blob = new Blob(['\ufeff' + lines.join('\n')], { type: 'text/csv;charset=utf-8' })
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = '隐患统计汇总报表.csv'
  a.click()
  URL.revokeObjectURL(url)
  ElMessage.success('汇总报表已导出')
}
</script>

<style scoped>
.block { margin-bottom: 12px; }
.filter-line { display: flex; align-items: flex-start; justify-content: space-between; }
.scope-tip { font-size: 12px; color: var(--el-text-color-secondary); line-height: 32px; }
.card-head { display: flex; justify-content: space-between; align-items: center; }
.hint { font-size: 12px; color: var(--el-text-color-secondary); }
.bar-row { display: flex; align-items: center; gap: 8px; padding: 6px 8px; border-radius: 4px; cursor: pointer; }
.bar-row:hover { background: var(--el-fill-color-light); }
.bar-label { width: 120px; font-size: 13px; color: var(--el-text-color-regular); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; flex: none; }
.bar-track { flex: 1; height: 10px; background: var(--el-fill-color); border-radius: 5px; overflow: hidden; }
.bar-fill { height: 100%; background: var(--el-color-primary); border-radius: 5px; }
.bar-num { width: 30px; text-align: right; font-size: 13px; color: var(--el-text-color-primary); flex: none; }
.bar-rate { width: 86px; text-align: right; font-size: 12px; color: var(--el-text-color-secondary); flex: none; }
.od-row { padding: 8px; border-radius: 4px; cursor: pointer; margin-bottom: 4px; }
.od-row:hover { background: var(--el-fill-color-light); }
.od-top { display: flex; justify-content: space-between; align-items: center; }
.od-no { font-size: 13px; color: var(--el-text-color-primary); }
.od-days { font-size: 12px; color: var(--el-color-danger); }
.od-title { font-size: 12px; color: var(--el-text-color-secondary); margin: 2px 0 6px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.trend-svg { width: 100%; height: 210px; }
.trend-num { font-size: 11px; fill: var(--el-text-color-primary); }
.trend-month { font-size: 10px; fill: var(--el-text-color-secondary); }
.title-link { color: var(--el-color-primary); cursor: pointer; }
.click-table :deep(tbody tr) { cursor: pointer; }
</style>
