<template>
  <HsPage title="安全工作台" description="隐患全流程概览与个人待办，内容随角色变化">
    <template #actions>
      <el-button type="primary" v-can="'hazard.report'" @click="quickReport">
        <IconPlus style="margin-right: 4px" />快速上报
      </el-button>
    </template>

    <el-row :gutter="16" class="metric-row">
      <el-col v-for="c in cards" :key="c.key" :span="6">
        <el-card shadow="hover" class="metric-card" @click="c.go">
          <div class="metric-label">{{ c.label }}</div>
          <el-statistic :value="c.value" :suffix="c.suffix" />
          <div class="metric-hint">{{ c.hint }} →</div>
        </el-card>
      </el-col>
    </el-row>

    <el-row :gutter="16">
      <el-col :span="14">
        <el-card shadow="never" class="block-card">
          <template #header><span class="card-title">隐患状态分布</span></template>
          <div class="donut-wrap">
            <svg class="donut" viewBox="0 0 160 160" width="160" height="160">
              <circle cx="80" cy="80" r="56" fill="none" :stroke="'var(--el-fill-color-light)'" stroke-width="22" />
              <g transform="rotate(-90 80 80)">
                <circle
                  v-for="s in segs"
                  :key="s.key"
                  cx="80"
                  cy="80"
                  r="56"
                  fill="none"
                  :stroke="stColor(s.key)"
                  stroke-width="22"
                  :stroke-dasharray="`${s.len} ${donutC - s.len}`"
                  :stroke-dashoffset="s.off"
                  class="donut-seg"
                >
                  <title>{{ s.key }}：{{ s.value }} 单（{{ pct(s.value) }}%）</title>
                </circle>
              </g>
              <text x="80" y="76" text-anchor="middle" class="donut-num">{{ distTotal }}</text>
              <text x="80" y="94" text-anchor="middle" class="donut-label">隐患总数</text>
            </svg>
            <div class="legend">
              <div v-for="s in segs" :key="s.key" class="legend-row" @click="goStatus(s.key)">
                <span class="legend-dot" :style="{ background: stColor(s.key) }"></span>
                <span class="legend-name">{{ s.key }}</span>
                <span class="legend-num">{{ s.value }} 单 / {{ pct(s.value) }}%</span>
              </div>
            </div>
          </div>
        </el-card>

        <el-card shadow="never" class="block-card">
          <template #header><span class="card-title">近 6 个月隐患上报趋势</span></template>
          <svg class="trend-svg" viewBox="0 0 560 210" @click="router.push('/stats')">
            <g v-for="i in 4" :key="'g' + i">
              <line
                :x1="padL" :x2="560 - padR"
                :y1="padT + ((i - 1) * (210 - padT - padB)) / 3"
                :y2="padT + ((i - 1) * (210 - padT - padB)) / 3"
                stroke="var(--el-border-color-lighter)"
              />
              <text
                :x="padL - 8" :y="padT + ((i - 1) * (210 - padT - padB)) / 3 + 4"
                text-anchor="end" class="axis-text"
              >{{ Math.round(yMax - ((i - 1) * yMax) / 3) }}</text>
            </g>
            <path :d="areaPath" fill="var(--el-color-primary)" fill-opacity="0.08" />
            <polyline :points="linePoints" fill="none" stroke="var(--el-color-primary)" stroke-width="2" />
            <g v-for="(p, i) in trendPoints" :key="'p' + i">
              <circle :cx="p.x" :cy="p.y" r="4" fill="var(--el-bg-color)" stroke="var(--el-color-primary)" stroke-width="2" class="trend-dot">
                <title>{{ p.label }}：{{ p.value }} 单</title>
              </circle>
              <text :x="p.x" :y="p.y - 10" text-anchor="middle" class="axis-text">{{ p.value }}</text>
              <text :x="p.x" :y="210 - 8" text-anchor="middle" class="axis-text">{{ p.label }}</text>
            </g>
          </svg>
        </el-card>
      </el-col>

      <el-col :span="10">
        <el-card shadow="never" class="block-card todo-card">
          <template #header>
            <div class="card-head">
              <span class="card-title">我的待办</span>
              <el-button link type="primary" @click="router.push('/todo')">查看全部</el-button>
            </div>
          </template>
          <template v-if="todos.length">
            <div
              v-for="t in todos"
              :key="t.key"
              class="todo-item"
              :class="{ active: t.key === activeKey }"
              @click="activeKey = t.key"
            >
              <div class="todo-main">
                <div class="todo-title">
                  {{ t.title }}
                  <span class="todo-count" :class="{ zero: t.count === 0 }">{{ t.count }}</span>
                </div>
                <div class="todo-desc">{{ t.desc }}</div>
              </div>
              <IconArrowRight class="todo-arrow" />
            </div>
            <el-divider class="todo-divider" />
            <div class="todo-sub-title">{{ active ? active.title : '' }}工单</div>
            <el-table v-if="active && active.list.length" :data="active.list.slice(0, 4)" size="small">
              <el-table-column prop="no" label="编号" width="104" />
              <el-table-column prop="title" label="隐患描述" show-overflow-tooltip />
              <el-table-column prop="area" label="位置" width="84" />
              <el-table-column label="截止" width="94">
                <template #default="{ row }">{{ fmtDateTime(row.deadline) }}</template>
              </el-table-column>
              <el-table-column label="操作" width="84">
                <template #default="{ row }">
                  <el-button link type="primary" size="small" @click="goDetail(row)">{{ active.action }}</el-button>
                </template>
              </el-table-column>
            </el-table>
            <el-empty v-else description="暂无相关工单" :image-size="60" />
          </template>
          <el-empty v-else description="当前角色暂无待办事项" :image-size="80" />
        </el-card>
      </el-col>
    </el-row>

    <el-alert v-if="overdueList.length" type="error" :closable="false" class="banner">
      <template #title>逾期升级预警（FL-03）：{{ overdueList.length }} 单隐患已逾期未闭环</template>
      <div class="banner-body">
        <span>
          逾期 24 小时未闭环将自动升级推送至分管领导督办：{{
            overdueList.slice(0, 3).map((h) => String(h.no)).join('、')
          }}{{ overdueList.length > 3 ? ' 等' : '' }}
        </span>
        <el-button size="small" type="danger" plain @click="router.push({ path: '/hazards', query: { overdue: '1' } })">
          查看逾期隐患
        </el-button>
      </div>
    </el-alert>
    <el-alert v-else type="success" :closable="false" class="banner" title="暂无逾期隐患，闭环管理运行正常" />
  </HsPage>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import { rows } from '@/proto/data'
import { useHsStore, fmtDateTime } from '@/hs'

const router = useRouter()
const store = useHsStore()

type H = Record<string, unknown>
const hazardRows = (): H[] => rows('hazard') as H[]

const STATUS_ZH: Record<string, string> = {
  pending: '待受理',
  rectifying: '待整改',
  reviewing: '待复查',
  closed: '已闭环',
  voided: '已作废',
}
const zh = (s: unknown) => STATUS_ZH[String(s)] ?? String(s)

const cards = computed(() => {
  const hs = hazardRows()
  const total = hs.length
  const closed = hs.filter((h) => String(h.status) === 'closed').length
  const overdue = hs.filter((h) => Boolean(h.overdue)).length
  const major = hs.filter((h) => String(h.level) === '重大' && String(h.status) !== 'closed').length
  const rate = total ? Math.round((closed * 100) / total) : 0
  return [
    { key: 'total', label: '本月隐患总数', value: total, suffix: '', hint: '点击进入隐患台账', go: () => router.push('/hazards') },
    { key: 'rate', label: '闭环率', value: rate, suffix: '%', hint: `已闭环 ${closed} 单`, go: () => router.push({ path: '/hazards', query: { status: '已闭环' } }) },
    { key: 'overdue', label: '逾期未闭环', value: overdue, suffix: '', hint: overdue ? '点击查看逾期清单' : '暂无逾期', go: () => router.push({ path: '/hazards', query: { overdue: '1' } }) },
    { key: 'major', label: '重大隐患在办', value: major, suffix: '', hint: '挂牌督办中', go: () => router.push({ path: '/hazards', query: { level: '重大' } }) },
  ]
})

const statusDist = computed<Record<string, number>>(() => {
  const dist: Record<string, number> = {}
  for (const h of hazardRows()) {
    const k = zh(h.status)
    dist[k] = (dist[k] ?? 0) + 1
  }
  return dist
})

const distTotal = computed(() => Object.values(statusDist.value).reduce((a, b) => a + b, 0))
const pct = (v: number) => (distTotal.value ? Math.round((v * 100) / distTotal.value) : 0)

const R = 56
const donutC = 2 * Math.PI * R
const segs = computed(() => {
  const entries = Object.entries(statusDist.value)
  const total = entries.reduce((a, [, v]) => a + v, 0) || 1
  let acc = 0
  return entries.map(([key, value]) => {
    const len = (value / total) * donutC
    const seg = { key, value, len, off: -acc }
    acc += len
    return seg
  })
})

const stColor = (s: string) => {
  if (s === '已闭环') return 'var(--el-color-success)'
  if (s === '已作废') return 'var(--el-color-info)'
  if (s === '待复查') return 'var(--el-color-warning)'
  if (s === '待整改') return 'var(--el-color-primary-light-3)'
  return 'var(--el-color-primary)'
}

const goStatus = (s: string) => router.push({ path: '/hazards', query: { status: s } })

const padL = 40
const padR = 12
const padT = 14
const padB = 26

const trend = computed(() => {
  const total = hazardRows().length
  const now = new Date()
  const base = [0.5, 0.7, 0.6, 0.9, 0.75, 1]
  const values = base.map((r, i) => (i === base.length - 1 ? total : Math.max(4, Math.round(total * r))))
  return values.map((v, i) => {
    const d = new Date(now.getFullYear(), now.getMonth() - (5 - i), 1)
    return { label: `${d.getMonth() + 1}月`, value: v }
  })
})

const yMax = computed(() => Math.max(...trend.value.map((t) => t.value), 1))
const trendPoints = computed(() => {
  const n = trend.value.length
  const step = (560 - padL - padR) / Math.max(n - 1, 1)
  return trend.value.map((t, i) => ({
    ...t,
    x: padL + i * step,
    y: padT + (1 - t.value / yMax.value) * (210 - padT - padB),
  }))
})
const linePoints = computed(() => trendPoints.value.map((p) => `${p.x},${p.y}`).join(' '))
const areaPath = computed(() => {
  const pts = trendPoints.value
  if (!pts.length) return ''
  const bottom = 210 - padB
  return `M ${pts[0].x} ${bottom} L ${pts.map((p) => `${p.x} ${p.y}`).join(' L ')} L ${pts[pts.length - 1].x} ${bottom} Z`
})

interface TodoItem {
  key: string
  title: string
  count: number
  desc: string
  action: string
  query: Record<string, string>
  list: H[]
}

const todos = computed<TodoItem[]>(() => {
  const hs = hazardRows()
  const me = store.user as { id?: number; name?: string } | undefined
  const mine = (v: unknown) => [me?.id, me?.name].map((x) => String(x)).includes(String(v))
  const out: TodoItem[] = []
  if (store.can('hazard.accept')) {
    const list = hs.filter((h) => String(h.status) === 'pending')
    out.push({ key: 'accept', title: '待受理', count: list.length, desc: '新上报隐患等待受理并指定责任人', action: '去受理', query: { status: '待受理' }, list })
  }
  if (store.can('hazard.rectify')) {
    const list = hs.filter((h) => String(h.status) === 'rectifying' && mine(h.resp_user))
    out.push({ key: 'rectify', title: '待整改', count: list.length, desc: '我是责任人的整改任务', action: '去整改', query: { resp: 'me', status: '待整改' }, list })
  }
  if (store.can('hazard.review')) {
    const list = hs.filter((h) => String(h.status) === 'reviewing')
    out.push({ key: 'review', title: '待复查', count: list.length, desc: '整改完成待复查确认闭环', action: '去复查', query: { status: '待复查' }, list })
  }
  if (store.can('hazard.plan_approve') || store.can('hazard.supervise')) {
    const list = hs.filter((h) => String(h.level) === '重大' && String(h.status) !== 'closed')
    out.push({ key: 'supervise', title: '待审批 / 督办', count: list.length, desc: '重大隐患治理方案审批与督办', action: '去督办', query: { level: '重大' }, list })
  }
  if (store.can('hazard.report')) {
    const list = hs.filter((h) => mine(h.reporter))
    out.push({ key: 'mine', title: '我的上报进度', count: list.length, desc: '我上报的隐患处理进展', action: '查看进度', query: { reporter: 'me' }, list })
  }
  return out
})

const activeKey = ref('')
const active = computed(() => todos.value.find((t) => t.key === activeKey.value) ?? todos.value[0])

const levelTag = (lv: unknown) => {
  const s = String(lv)
  if (s.includes('重大')) return 'danger'
  if (s.includes('一般')) return 'warning'
  return 'info'
}

const goDetail = (h: H) => router.push(`/hazards/${h.id}`)

const overdueList = computed(() => hazardRows().filter((h) => Boolean(h.overdue)))

const quickReport = () => router.push('/hazard-report')
</script>

<style scoped>
.metric-row {
  margin-bottom: 16px;
}
.metric-card {
  cursor: pointer;
  transition: border-color 0.2s, box-shadow 0.2s;
}
.metric-card:hover {
  border-color: var(--el-color-primary);
  box-shadow: var(--el-box-shadow-light);
}
.metric-label {
  color: var(--el-text-color-secondary);
  font-size: 13px;
  margin-bottom: 8px;
}
.metric-hint {
  margin-top: 8px;
  font-size: 12px;
  color: var(--el-color-primary);
}
.block-card {
  margin-bottom: 16px;
}
.card-title {
  font-weight: 600;
}
.card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
}
.donut-wrap {
  display: flex;
  align-items: center;
  gap: 32px;
  padding: 4px 8px;
}
.donut-seg {
  cursor: pointer;
}
.donut-num {
  font-size: 24px;
  font-weight: 600;
  fill: var(--el-text-color-primary);
}
.donut-label {
  font-size: 12px;
  fill: var(--el-text-color-secondary);
}
.legend {
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.legend-row {
  display: flex;
  align-items: center;
  gap: 8px;
  cursor: pointer;
  font-size: 13px;
}
.legend-row:hover .legend-name {
  color: var(--el-color-primary);
}
.legend-dot {
  width: 10px;
  height: 10px;
  border-radius: 50%;
  flex-shrink: 0;
}
.legend-name {
  color: var(--el-text-color-regular);
}
.legend-num {
  margin-left: auto;
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
.trend-svg {
  width: 100%;
  height: auto;
  cursor: pointer;
}
.axis-text {
  font-size: 11px;
  fill: var(--el-text-color-secondary);
}
.trend-dot {
  cursor: pointer;
}
.todo-card {
  min-height: 100%;
}
.todo-item {
  display: flex;
  flex-direction: row;
  align-items: center;
  gap: 12px;
  padding: 12px 8px;
  border-radius: 6px;
  cursor: pointer;
}
.todo-item:hover {
  background: var(--el-fill-color-light);
}
.todo-item.active {
  background: var(--el-color-primary-light-9);
}
.todo-main {
  flex: 1;
  min-width: 0;
}
.todo-title {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 14px;
  color: var(--el-text-color-primary);
}
.todo-item:hover .todo-title,
.todo-item.active .todo-title {
  color: var(--el-color-primary);
}
.todo-count {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 20px;
  height: 20px;
  padding: 0 6px;
  border-radius: 10px;
  font-size: 12px;
  background: var(--el-color-danger);
  color: var(--el-color-white);
}
.todo-count.zero {
  background: var(--el-fill-color);
  color: var(--el-text-color-secondary);
}
.todo-desc {
  margin-top: 4px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.todo-arrow {
  font-size: 14px;
  color: var(--el-text-color-placeholder);
  flex-shrink: 0;
}
.todo-divider {
  margin: 8px 0 12px;
}
.todo-sub-title {
  font-size: 13px;
  font-weight: 600;
  color: var(--el-text-color-regular);
  margin-bottom: 8px;
}
.banner {
  margin: 8px 0 16px;
}
.banner-body {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px 12px;
}
</style>
