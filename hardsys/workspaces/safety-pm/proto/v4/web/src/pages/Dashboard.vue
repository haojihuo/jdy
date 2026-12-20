<template>
  <HsPage
    title="安全工作台"
    description="登录后首页看板，内容随角色变化；点击指标卡可下钻至隐患台账并预置筛选条件。"
  >
    <template #actions>
      <el-button v-can="'hazard.report'" type="primary" @click="router.push('/hazard-report')">
        <IconPlus style="margin-right: 6px" />快速上报
      </el-button>
    </template>

    <el-row :gutter="16">
      <el-col v-for="m in metrics" :key="m.title" :span="6">
        <el-card shadow="hover" class="metric-card" @click="goHazards(m.query)">
          <el-statistic :title="m.title" :value="m.value">
            <template v-if="m.suffix" #suffix>{{ m.suffix }}</template>
          </el-statistic>
          <div class="metric-hint" :class="{ danger: m.danger }">{{ m.hint }}</div>
        </el-card>
      </el-col>
    </el-row>

    <el-row :gutter="16" class="mt16">
      <el-col :span="16">
        <StatCharts />
      </el-col>

      <el-col :span="8">
        <el-card header="我的待办">
          <div v-for="sec in todoSections" :key="sec.title" class="todo-sec">
            <div class="todo-sec-head">
              <span class="todo-sec-title">{{ sec.title }}</span>
              <el-link type="primary" :underline="false" @click="router.push('/todo')">全部</el-link>
            </div>
            <div v-for="it in sec.items" :key="it.kind + it.row.id" class="todo-item" @click="goItem(it)">
              <el-tag :type="itemTagType(it)" size="small">{{ itemTagText(it) }}</el-tag>
              <div class="todo-main">
                <div class="todo-title">{{ it.row.no }}{{ it.kind === 'hazard' ? ' · ' + it.row.title : '' }}</div>
                <div class="todo-meta">{{ itemMeta(it) }}</div>
              </div>
              <el-link type="primary" :underline="false" @click.stop="goItem(it)">去处理</el-link>
            </div>
          </div>
          <el-empty v-if="todoSections.length === 0" description="暂无待办事项" :image-size="60" />
        </el-card>
      </el-col>
    </el-row>

    <el-alert
      class="mt16"
      :type="overdueCount > 0 ? 'error' : expiringSoon.length > 0 ? 'warning' : 'success'"
      show-icon
      :closable="false"
    >
      <template #title>{{ bannerTitle }}</template>
      <div class="banner-body">
        <span>{{ bannerDesc }}</span>
        <el-space>
          <el-button size="small" @click="router.push('/todo')">前往待办</el-button>
          <el-button size="small" type="danger" plain @click="goHazards({ overdue: '1' })">立即处理</el-button>
        </el-space>
      </div>
    </el-alert>
  </HsPage>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import { rows, label, tagType, userName } from '@/proto/data'
import type { Row } from '@/proto/data'
import { useHsStore, fmtDate } from '@/hs'
import StatCharts from './dashboard/StatCharts.vue'

const router = useRouter()
const store = useHsStore()

const list = computed(() => rows('hazard'))

const stLabel = (h: Row) => label('hazard', 'status', h.status)
const wkTypeLabel = (t: Row) => label('workticket', 'type', t.type)

const closedCount = computed(() => list.value.filter((h) => stLabel(h).includes('闭环')).length)
const overdueCount = computed(() => list.value.filter((h) => !!h.overdue).length)
const majorActive = computed(
  () =>
    list.value.filter(
      (h) => label('hazard', 'level', h.level).includes('重大') && !stLabel(h).includes('闭环')
    ).length
)
const closeRate = computed(() => {
  const t = list.value.length
  return t === 0 ? 0 : Math.round((closedCount.value / t) * 100)
})

interface Metric {
  title: string
  value: number
  suffix?: string
  hint: string
  danger?: boolean
  query: Record<string, string>
}

const metrics = computed((): Metric[] => [
  { title: '本月隐患总数', value: list.value.length, hint: '点击查看隐患台账', query: {} },
  {
    title: '闭环率',
    value: closeRate.value,
    suffix: '%',
    hint: `已闭环 ${closedCount.value} 条 / 共 ${list.value.length} 条`,
    query: { tab: 'rate' }
  },
  {
    title: '逾期数',
    value: overdueCount.value,
    danger: overdueCount.value > 0,
    hint: overdueCount.value > 0 ? '已触发 FL-03 升级提醒' : '暂无逾期隐患',
    query: { overdue: '1' }
  },
  {
    title: '重大隐患在办数',
    value: majorActive.value,
    danger: majorActive.value > 0,
    hint: majorActive.value > 0 ? '重大风险 · 请优先处置' : '当前无重大隐患在办',
    query: { level: 'major' }
  }
])

interface TodoItem {
  kind: 'hazard' | 'ticket'
  row: Row
}
interface TodoSec {
  title: string
  items: TodoItem[]
}

const uid = computed(() => store.user?.user_id ?? null)
const isClosed = (h: Row) => stLabel(h).includes('闭环')
const openList = computed(() => list.value.filter((h) => !isClosed(h)))
const take = (arr: Row[]): TodoItem[] =>
  arr.slice(0, 4).map((row) => ({ kind: 'hazard' as const, row }))

const todoSections = computed<TodoSec[]>(() => {
  const secs: TodoSec[] = []
  const id = uid.value
  if (id != null) {
    const mine = openList.value.filter((h) => h.reporter === id)
    if (mine.length > 0) secs.push({ title: '我的上报进度', items: take(mine) })
  }
  if (id != null && store.can('hazard.rectify')) {
    const rect = openList.value.filter((h) => h.resp_user === id && stLabel(h).includes('整改'))
    if (rect.length > 0) secs.push({ title: '待整改', items: take(rect) })
  }
  if (store.can('hazard.review')) {
    const rev = openList.value.filter((h) => stLabel(h).includes('复查'))
    if (rev.length > 0) secs.push({ title: '待复查', items: take(rev) })
  }
  if (store.can('hazard.accept')) {
    const acc = openList.value.filter(
      (h) => !stLabel(h).includes('整改') && !stLabel(h).includes('复查')
    )
    if (acc.length > 0) secs.push({ title: '待受理', items: take(acc) })
  }
  if (store.can('hazard.plan_approve') || store.can('hazard.supervise')) {
    const sup = openList.value.filter((h) => label('hazard', 'level', h.level).includes('重大'))
    if (sup.length > 0) secs.push({ title: '待审批 / 督办', items: take(sup) })
  }
  if (store.can('workticket.approve')) {
    const tks = rows('workticket')
      .filter((t) => {
        const lb = label('workticket', 'status', t.status)
        return lb.includes('待') || lb.includes('审批')
      })
      .slice(0, 4)
      .map((row) => ({ kind: 'ticket' as const, row }))
    if (tks.length > 0) secs.push({ title: '作业票待审批', items: tks })
  }
  return secs
})

type TagType = 'success' | 'warning' | 'danger' | 'info' | 'primary'
const itemTagType = (it: TodoItem): TagType =>
  it.kind === 'hazard'
    ? tagType('hazard', 'status', it.row.status) || 'info'
    : tagType('workticket', 'type', it.row.type) || 'info'
const itemTagText = (it: TodoItem) => (it.kind === 'hazard' ? stLabel(it.row) : wkTypeLabel(it.row))
const itemMeta = (it: TodoItem) => {
  if (it.kind === 'ticket') return `地点 ${it.row.location || '—'} · 点击处理审批`
  return `责任人 ${userName(it.row.resp_user)} · 截止 ${fmtDate(it.row.deadline)}`
}
function goItem(it: TodoItem) {
  if (it.kind === 'ticket') router.push('/worktickets')
  else router.push(`/hazards/${it.row.id}`)
}

const expiringSoon = computed(() => {
  const now = Date.now()
  const days = 7 * 24 * 3600 * 1000
  return list.value.filter((h) => {
    if (!h.deadline || stLabel(h).includes('闭环')) return false
    const t = new Date(h.deadline).getTime()
    return !Number.isNaN(t) && t - now > 0 && t - now <= days
  })
})

const worstOverdue = computed(() => {
  let worst: Row | null = null
  let maxD = 0
  for (const h of list.value) {
    if (!h.overdue || !h.deadline) continue
    const t = new Date(h.deadline).getTime()
    if (Number.isNaN(t)) continue
    const d = Math.floor((Date.now() - t) / 86400000)
    if (d > maxD) {
      maxD = d
      worst = h
    }
  }
  return worst ? { row: worst, days: Math.max(1, maxD) } : null
})

const bannerTitle = computed(() => {
  const w = worstOverdue.value
  if (w) return `逾期升级预警：${w.row.no}已超期${w.days}天，已按FL-03升级至部门负责人/分管领导`
  if (expiringSoon.value.length > 0) return '到期提醒（FL-03）'
  return '逾期升级监测'
})
const bannerDesc = computed(() => {
  const w = worstOverdue.value
  if (w) {
    const more = overdueCount.value > 1 ? `等 ${overdueCount.value} 条隐患已逾期，` : ''
    const exp =
      expiringSoon.value.length > 0
        ? `另有 ${expiringSoon.value.length} 条隐患将在 7 天内到期，已提醒责任人跟进整改。`
        : ''
    return `${more}系统已按 FL-03 规则升级推送至部门负责人与分管领导。${exp}`
  }
  if (expiringSoon.value.length > 0)
    return `当前无逾期隐患；${expiringSoon.value.length} 条隐患将在 7 天内到期，已按 FL-03 规则提醒责任人跟进整改。`
  return '当前无逾期隐患，也未触发到期前提醒。'
})

function goHazards(query: Record<string, string>) {
  router.push({ path: '/hazards', query })
}
</script>

<style scoped>
.mt16 {
  margin-top: 16px;
}
.metric-card {
  cursor: pointer;
}
.metric-hint {
  margin-top: 8px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.metric-hint.danger {
  color: var(--el-color-danger);
  font-weight: 600;
}
.todo-sec + .todo-sec {
  margin-top: 14px;
}
.todo-sec-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 6px;
}
.todo-sec-title {
  font-size: 13px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}
.todo-item {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 4px;
  border-bottom: 1px solid var(--el-border-color-lighter);
  cursor: pointer;
}
.todo-item:hover {
  background: var(--el-fill-color-light);
}
.todo-main {
  flex: 1;
  min-width: 0;
}
.todo-title {
  font-size: 13px;
  color: var(--el-text-color-primary);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.todo-meta {
  margin-top: 2px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.banner-body {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  flex-wrap: wrap;
}
</style>
