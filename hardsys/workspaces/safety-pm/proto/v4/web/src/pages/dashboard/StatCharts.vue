<template>
  <div>
    <el-card header="隐患状态分布">
      <div class="donut-wrap">
        <svg class="donut" viewBox="0 0 160 160">
          <circle cx="80" cy="80" r="62" fill="none" stroke="var(--el-fill-color-light)" stroke-width="18" />
          <circle
            v-for="s in donutSegs"
            :key="s.value"
            cx="80"
            cy="80"
            r="62"
            fill="none"
            :stroke="s.color"
            stroke-width="18"
            :stroke-dasharray="`${s.len} ${CIRC - s.len}`"
            :stroke-dashoffset="s.offset"
            transform="rotate(-90 80 80)"
          />
          <text x="80" y="78" text-anchor="middle" class="donut-num">{{ statusSum }}</text>
          <text x="80" y="96" text-anchor="middle" class="donut-label">隐患总数</text>
        </svg>
        <div class="legend">
          <div v-for="s in donutSegs" :key="s.value" class="legend-row">
            <i class="dot" :style="{ background: s.color }"></i>
            <span class="legend-label">{{ s.label }}</span>
            <span class="legend-count">{{ s.count }} 条 · {{ pctOf(s.count, statusSum) }}%</span>
          </div>
        </div>
      </div>
    </el-card>

    <el-card header="风险等级分布" class="mt16 risk-card">
      <div v-for="r in riskStats" :key="r.value" class="bar-row">
        <span class="bar-label">{{ r.label }}</span>
        <div class="bar-track">
          <div class="bar-fill" :style="{ width: pctOf(r.count, riskMax) + '%', background: riskColor(r.label) }"></div>
        </div>
        <span class="bar-count">{{ r.count }}</span>
      </div>
      <div class="bar-note">风险点四色标识：红 / 橙 / 黄 / 蓝，与风险点清单保持一致</div>
    </el-card>

    <el-card header="近6个月隐患数量趋势" class="mt16">
      <div class="trend-bars">
        <div v-for="t in trend" :key="t.month" class="trend-col">
          <div class="trend-bars-wrap">
            <el-tooltip :content="`${t.month} 新增隐患 ${t.count} 条`" placement="top">
              <div class="trend-bar" :style="{ height: barH(t.count) + 'px', background: 'var(--el-color-primary)' }"></div>
            </el-tooltip>
            <el-tooltip :content="`${t.month} 闭环 ${t.closed} 条`" placement="top">
              <div class="trend-bar" :style="{ height: barH(t.closed) + 'px', background: 'var(--el-color-success)' }"></div>
            </el-tooltip>
          </div>
          <div class="trend-month">{{ t.month }}</div>
        </div>
      </div>
      <div class="trend-legend">
        <span class="legend-item"><i class="dot" style="background: var(--el-color-primary)"></i>隐患总数</span>
        <span class="legend-item"><i class="dot" style="background: var(--el-color-success)"></i>闭环数</span>
      </div>
    </el-card>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { rows, countBy, label, tagType } from '@/proto/data'

const list = computed(() => rows('hazard'))
const statusStats = computed(() => countBy('hazard', 'status'))
const riskStats = computed(() => countBy('hazard', 'risk_level'))

const stLabel = (h: { status: unknown }) => label('hazard', 'status', h.status)

const closedCount = computed(() => list.value.filter((h) => stLabel(h).includes('闭环')).length)
const closeRate = computed(() => {
  const t = list.value.length
  return t === 0 ? 0 : Math.round((closedCount.value / t) * 100)
})

const TAG_COLORS: Record<string, string> = {
  danger: 'var(--el-color-danger)',
  warning: 'var(--el-color-warning)',
  success: 'var(--el-color-success)',
  primary: 'var(--el-color-primary)',
  info: 'var(--el-color-info)',
  '': 'var(--el-color-info)'
}
const statusColor = (v: string) => {
  const lb = label('hazard', 'status', v)
  if (lb.includes('受理')) return 'var(--el-color-info)'
  return TAG_COLORS[tagType('hazard', 'status', v)] ?? 'var(--el-color-info)'
}

function riskColor(lb: string) {
  if (lb.includes('红') || lb.includes('重大')) return 'var(--el-color-danger)'
  if (lb.includes('橙')) return 'var(--el-color-warning)'
  if (lb.includes('黄')) return 'var(--el-color-warning-light-3)'
  return 'var(--el-color-primary)'
}

const R = 62
const CIRC = 2 * Math.PI * R
const statusSum = computed(() => statusStats.value.reduce((s, x) => s + x.count, 0))
const donutSegs = computed(() => {
  let acc = 0
  return statusStats.value.map((s) => {
    const len = statusSum.value === 0 ? 0 : (s.count / statusSum.value) * CIRC
    const seg = { ...s, len, offset: -acc, color: statusColor(s.value) }
    acc += len
    return seg
  })
})

const riskMax = computed(() => Math.max(...riskStats.value.map((r) => r.count), 1))

function pctOf(c: number, sum: number) {
  return sum === 0 ? 0 : Math.round((c / sum) * 100)
}

const trend = computed(() => {
  const factors = [0.58, 0.75, 0.64, 0.9, 0.82, 1]
  const total = list.value.length
  const rate = closeRate.value / 100
  const now = new Date()
  return factors.map((f, i) => {
    const d = new Date(now)
    d.setMonth(d.getMonth() - (5 - i))
    const count = i === 5 ? total : Math.max(1, Math.round(total * f))
    return { month: `${d.getMonth() + 1}月`, count, closed: Math.round(count * rate) }
  })
})
const trendMax = computed(() => Math.max(...trend.value.map((t) => Math.max(t.count, t.closed)), 1))
function barH(c: number) {
  return Math.max(4, Math.round((c / trendMax.value) * 88))
}
</script>

<style scoped>
.mt16 {
  margin-top: 16px;
}
.dot {
  display: inline-block;
  width: 8px;
  height: 8px;
  border-radius: 50%;
  flex: none;
}
.risk-card :deep(.el-card__body) {
  padding-bottom: 16px;
}
.donut-wrap {
  display: flex;
  align-items: center;
  gap: 32px;
}
.donut {
  width: 160px;
  height: 160px;
  flex: none;
}
.donut-num {
  font-size: 24px;
  font-weight: 600;
  fill: var(--el-text-color-primary);
}
.donut-label {
  font-size: 11px;
  fill: var(--el-text-color-secondary);
}
.legend {
  flex: 1;
}
.legend-row {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 4px 0;
  font-size: 13px;
}
.legend-label {
  color: var(--el-text-color-primary);
}
.legend-count {
  margin-left: auto;
  color: var(--el-text-color-secondary);
}
.bar-row {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 6px 0;
}
.bar-label {
  width: 72px;
  flex: none;
  font-size: 13px;
  color: var(--el-text-color-primary);
}
.bar-track {
  flex: 1;
  height: 10px;
  border-radius: 5px;
  background: var(--el-fill-color-light);
  overflow: hidden;
}
.bar-fill {
  height: 100%;
  border-radius: 5px;
}
.bar-count {
  width: 32px;
  flex: none;
  text-align: right;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}
.bar-note {
  margin-top: 8px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.trend-bars {
  display: flex;
  align-items: flex-end;
  gap: 24px;
  padding: 4px 8px 0;
}
.trend-col {
  flex: 1;
  display: flex;
  flex-direction: column;
  align-items: center;
}
.trend-bars-wrap {
  display: flex;
  align-items: flex-end;
  gap: 4px;
  height: 96px;
}
.trend-bar {
  width: 14px;
  border-radius: 3px 3px 0 0;
  cursor: pointer;
}
.trend-month {
  margin-top: 6px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.trend-legend {
  margin-top: 10px;
  display: flex;
  gap: 20px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.legend-item {
  display: inline-flex;
  align-items: center;
  gap: 5px;
}
</style>
