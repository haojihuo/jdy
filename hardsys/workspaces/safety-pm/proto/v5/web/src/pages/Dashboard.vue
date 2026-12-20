<template>
  <HsPage title="安全工作台" description="登录后首页看板，内容随角色变化，点击卡片可下钻隐患台账">
    <template #actions>
      <el-button v-can="'hazard.report'" type="primary" @click="router.push('/hazard-report')">
        <IconPlus style="margin-right:6px" />快速上报
      </el-button>
    </template>

    <!-- 顶部指标卡 -->
    <el-row :gutter="16">
      <el-col v-for="m in metrics" :key="m.title" :span="6">
        <el-card shadow="hover" class="metric-card" @click="goHazards(m.query)">
          <div class="metric-title">{{ m.title }}</div>
          <div class="metric-value">
            {{ m.value }}<span v-if="m.suffix" class="metric-suffix">{{ m.suffix }}</span>
          </div>
          <div class="metric-desc" :class="{ 'metric-danger': m.danger }">{{ m.desc }}</div>
          <div v-if="m.riskFlag" class="risk-flag">
            <span class="dot dot-r" /><span class="dot dot-o" /><span class="dot dot-y" /><span class="dot dot-b" />
            <span>红色预警 · 关联重大风险点</span>
          </div>
        </el-card>
      </el-col>
    </el-row>

    <!-- 中部：分布图 + 我的待办 -->
    <el-row :gutter="16" class="mt16">
      <el-col :span="16">
        <el-card shadow="never">
          <template #header>隐患分布</template>
          <el-row :gutter="24">
            <el-col :span="10">
              <div class="ring-wrap">
                <div class="ring" :style="ringStyle">
                  <div class="ring-hole">
                    <div class="ring-total">{{ statusTotal }}</div>
                    <div class="ring-label">隐患总数</div>
                  </div>
                </div>
              </div>
              <div class="legend">
                <span v-for="(s, i) in statusDist" :key="s.value" class="legend-item">
                  <span class="dot" :style="{ background: palette[i % palette.length] }" />{{ s.label }} {{ s.count }}
                </span>
              </div>
            </el-col>
            <el-col :span="14">
              <div class="bar-title">风险等级分布（四色标识与台账一致）</div>
              <div v-for="r in riskDist" :key="r.value" class="bar-row">
                <span class="bar-name">{{ r.label }}</span>
                <div class="bar-track">
                  <div class="bar-fill" :style="{ width: barWidth(r.count), background: riskColor(r.label) }" />
                </div>
                <span class="bar-count">{{ r.count }}</span>
              </div>
              <el-button link type="primary" class="bar-more" @click="goHazards({})">查看隐患台账 →</el-button>
            </el-col>
          </el-row>
        </el-card>

        <el-card shadow="never" class="mt16">
          <template #header>近6个月隐患趋势</template>
          <svg viewBox="0 0 560 150" class="trend-svg">
            <polyline :points="trendPts" fill="none" stroke="var(--el-color-primary)" stroke-width="2" />
            <g v-for="(t, i) in trend" :key="t.key">
              <circle :cx="40 + i * 96" :cy="t.y" r="3.5" fill="var(--el-color-primary)" />
              <text :x="40 + i * 96" :y="t.y - 10" text-anchor="middle" class="trend-text">{{ t.count }}</text>
              <text :x="40 + i * 96" y="146" text-anchor="middle" class="trend-text">{{ t.label }}</text>
            </g>
          </svg>
        </el-card>
      </el-col>

      <el-col :span="8">
        <el-card shadow="never">
          <template #header>
            <div class="todo-header">
              <span>我的待办</span>
              <el-tag size="small" type="info">{{ store.user?.name || '未登录' }}</el-tag>
            </div>
          </template>
          <template v-if="todos.length">
            <div v-for="t in todos" :key="t.title" class="todo-item" @click="goTodo(t)">
              <span>{{ t.title }}</span>
              <el-badge :value="t.count" :type="t.count > 0 ? 'danger' : 'info'" class="todo-badge" />
              <IconArrowRight class="todo-arrow" />
            </div>
          </template>
          <el-empty v-else description="当前角色暂无待办事项" :image-size="60" />
          <el-button link type="primary" @click="router.push('/todo')">进入我的待办 →</el-button>
        </el-card>
      </el-col>
    </el-row>

    <!-- 底部：逾期升级预警横幅 FL-03 -->
    <el-card shadow="never" class="mt16 warn-card">
      <div class="warn-row">
        <el-tag type="danger" effect="dark">逾期升级</el-tag>
        <span class="warn-text">
          FL-03 · 超期未闭环 {{ overList.length }} 条，已按流程升级至部门负责人 / 分管领导
        </span>
        <el-button link type="danger" @click="goHazards({ overdue: '1' })">立即督办</el-button>
      </div>
      <el-divider style="margin:10px 0" />
      <div class="warn-row">
        <el-tag type="warning" effect="light">到期提醒</el-tag>
        <span class="warn-text">
          3日内到期 {{ dueSoon.length }} 条，已提前提醒责任人：{{ dueNames || '暂无' }}
        </span>
        <el-button link type="warning" @click="goHazards({})">去跟进</el-button>
      </div>
    </el-card>
  </HsPage>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import { rows, countBy, label, userName, type Row } from '@/proto/data'
import { useHsStore } from '@/hs'

const router = useRouter()
const store = useHsStore()
const me = store.user?.user_id

const all = rows('hazard')

const isClosed = (r: Row) => {
  const l = label('hazard', 'status', r.status)
  return l.includes('闭环') || l.includes('关闭')
}
const monthKey = (v: unknown) => (v ? String(v).slice(0, 7) : '')
const now = new Date()
const curMonth = now.toISOString().slice(0, 7)

const closedCount = all.filter(isClosed).length
const overList = all.filter((r) => Boolean(r.overdue) && !isClosed(r))
const majorOpen = all.filter((r) => label('hazard', 'level', r.level).includes('重大') && !isClosed(r))
const thisMonth = all.filter((r) => monthKey(r.deadline) === curMonth)
const closeRate = all.length ? Math.round((closedCount / all.length) * 100) : 0

const metrics = computed(() => [
  { title: '本月隐患总数', value: thisMonth.length, suffix: '', desc: '统计汇总视图实时数据', query: {}, danger: false, riskFlag: false },
  { title: '闭环率', value: closeRate, suffix: '%', desc: `已闭环 ${closedCount} / 总数 ${all.length}`, query: {}, danger: false, riskFlag: false },
  { title: '逾期数', value: overList.length, suffix: '', desc: '超期未闭环，已升级领导', query: { overdue: '1' }, danger: overList.length > 0, riskFlag: false },
  { title: '重大隐患在办', value: majorOpen.length, suffix: '', desc: '需重点督办，限期限时整改', query: { level: '重大' }, danger: majorOpen.length > 0, riskFlag: true },
])

const goHazards = (query: Record<string, unknown>) => router.push({ path: '/hazards', query })

// 状态环形图
const palette = [
  'var(--el-color-primary)',
  'var(--el-color-success)',
  'var(--el-color-warning)',
  'var(--el-color-danger)',
  'var(--el-color-info)',
  'var(--el-color-primary-light-3)',
]
const statusDist = countBy('hazard', 'status')
const statusTotal = statusDist.reduce((s, x) => s + x.count, 0)
const ringStyle = computed(() => {
  if (!statusTotal) return { background: 'var(--el-fill-color-light)' }
  let acc = 0
  const stops = statusDist.map((s, i) => {
    const start = (acc / statusTotal) * 360
    acc += s.count
    return `${palette[i % palette.length]} ${start}deg ${(acc / statusTotal) * 360}deg`
  })
  return { background: `conic-gradient(${stops.join(',')})` }
})

// 风险等级四色条形
const riskColor = (lb: string) => {
  if (lb.includes('重大')) return 'var(--el-color-danger)'
  if (lb.includes('较大')) return 'var(--el-color-warning)'
  if (lb.includes('一般')) return 'var(--el-color-warning-light-3)'
  return 'var(--el-color-primary)'
}
const riskDist = countBy('hazard', 'risk_level')
const riskMax = Math.max(...riskDist.map((r) => r.count), 1)
const barWidth = (c: number) => `${Math.max((c / riskMax) * 100, 4)}%`

// 近6个月趋势（按到期月统计）
const trend = Array.from({ length: 6 }, (_, i) => {
  const d = new Date(now.getFullYear(), now.getMonth() - 5 + i, 1)
  const key = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
  const count = all.filter((r) => monthKey(r.deadline) === key).length
  return { key, label: `${d.getMonth() + 1}月`, count, y: 0 }
})
const trendMax = Math.max(...trend.map((t) => t.count), 1)
trend.forEach((t, i) => {
  t.y = 120 - (t.count / trendMax) * 90
  void i
})
const trendPts = trend.map((t, i) => `${40 + i * 96},${t.y}`).join(' ')

// 我的待办（按角色）
const openBy = (kw: string, onlyMine = false) =>
  all.filter(
    (r) =>
      !isClosed(r) &&
      label('hazard', 'status', r.status).includes(kw) &&
      (!onlyMine || r.resp_user === me || r.reporter === me),
  )
const todos = computed(() => {
  const list: { title: string; count: number; path: string }[] = []
  if (store.can('hazard.accept')) list.push({ title: '待受理隐患', count: openBy('受理').length, path: '/hazards' })
  if (store.can('hazard.rectify')) list.push({ title: '待我整改', count: openBy('整改', true).length, path: '/todo' })
  if (store.can('hazard.review')) list.push({ title: '待我复查', count: openBy('复查', true).length, path: '/todo' })
  if (store.can('hazard.delay_approve') || store.can('hazard.plan_approve')) {
    const pending = rows('delay_request').filter((d) => label('delay_request', 'status', d.status).includes('待'))
    list.push({ title: '待我审批（延期 / 方案）', count: pending.length, path: '/todo' })
  }
  if (store.can('hazard.supervise')) list.push({ title: '逾期督办', count: overList.length, path: '/hazards' })
  if (store.can('hazard.report') && !store.isAdmin.value) {
    list.push({ title: '我的上报进度', count: all.filter((r) => r.reporter === me).length, path: '/hazards' })
  }
  return list
})
const goTodo = (t: { title: string; path: string }) => router.push(t.path)

// FL-03 逾期升级预警
const dayDiff = (d: unknown) =>
  d ? Math.ceil((new Date(String(d)).getTime() - now.getTime()) / 86400000) : 999
const dueSoon = all.filter((r) => !isClosed(r) && dayDiff(r.deadline) >= 0 && dayDiff(r.deadline) <= 3)
const dueNames = dueSoon
  .slice(0, 3)
  .map((r) => userName(r.resp_user))
  .join('、') + (dueSoon.length > 3 ? ' 等' : '')
</script>

<style scoped>
.mt16 { margin-top: 16px; }
.metric-card { cursor: pointer; }
.metric-title { color: var(--el-text-color-secondary); font-size: 13px; }
.metric-value { font-size: 30px; font-weight: 600; color: var(--el-text-color-primary); margin: 6px 0 4px; }
.metric-suffix { font-size: 14px; margin-left: 2px; color: var(--el-text-color-secondary); }
.metric-desc { font-size: 12px; color: var(--el-text-color-secondary); }
.metric-danger { color: var(--el-color-danger); font-weight: 600; }
.risk-flag { margin-top: 8px; font-size: 12px; color: var(--el-color-danger); display: flex; align-items: center; gap: 4px; }
.dot { display: inline-block; width: 8px; height: 8px; border-radius: 50%; }
.dot-r { background: var(--el-color-danger); }
.dot-o { background: var(--el-color-warning); }
.dot-y { background: var(--el-color-warning-light-3); }
.dot-b { background: var(--el-color-primary); }
.ring-wrap { display: flex; justify-content: center; }
.ring { width: 150px; height: 150px; border-radius: 50%; position: relative; }
.ring-hole {
  position: absolute; inset: 28px; background: var(--el-bg-color);
  border-radius: 50%; display: flex; flex-direction: column; align-items: center; justify-content: center;
}
.ring-total { font-size: 22px; font-weight: 600; }
.ring-label { font-size: 12px; color: var(--el-text-color-secondary); }
.legend { margin-top: 12px; display: flex; flex-wrap: wrap; gap: 8px 14px; font-size: 12px; color: var(--el-text-color-regular); justify-content: center; }
.legend-item { display: inline-flex; align-items: center; gap: 4px; }
.bar-title { font-size: 13px; color: var(--el-text-color-secondary); margin-bottom: 12px; }
.bar-row { display: flex; align-items: center; gap: 10px; margin-bottom: 12px; }
.bar-name { width: 64px; font-size: 13px; color: var(--el-text-color-regular); text-align: right; }
.bar-track { flex: 1; height: 12px; border-radius: 6px; background: var(--el-fill-color-light); overflow: hidden; }
.bar-fill { height: 100%; border-radius: 6px; }
.bar-count { width: 24px; font-size: 13px; color: var(--el-text-color-primary); }
.bar-more { margin-top: 4px; }
.trend-svg { width: 100%; height: 150px; }
.trend-text { font-size: 11px; fill: var(--el-text-color-secondary); }
.todo-header { display: flex; justify-content: space-between; align-items: center; }
.todo-item {
  display: flex; align-items: center; gap: 8px; padding: 10px 4px;
  border-bottom: 1px solid var(--el-border-color-lighter); cursor: pointer;
}
.todo-item:hover { color: var(--el-color-primary); }
.todo-item span:first-child { flex: 1; }
.todo-arrow { color: var(--el-text-color-placeholder); }
.warn-card { border-left: 3px solid var(--el-color-danger); }
.warn-row { display: flex; align-items: center; gap: 10px; }
.warn-text { flex: 1; font-size: 13px; color: var(--el-text-color-regular); }
</style>
