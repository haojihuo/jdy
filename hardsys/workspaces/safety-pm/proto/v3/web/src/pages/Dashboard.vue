<script setup lang="ts">
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import { rows, label, tagType, countBy, type Row } from '@/proto/data'
import { useHsStore } from '@/hs'

const router = useRouter()
const store = useHsStore()
const hazards: Row[] = rows('hazard')
const myId: number | undefined = store.user?.user_id

const DAY = 24 * 3600 * 1000
const now = Date.now()

function sl(h: Row): string {
  return label('hazard', 'status', h.status)
}
function isClosed(h: Row): boolean {
  return sl(h).includes('闭环')
}
function isVoid(h: Row): boolean {
  return sl(h).includes('作废')
}
function isDone(h: Row): boolean {
  return isClosed(h) || isVoid(h)
}
function isOverdue(h: Row): boolean {
  if (isDone(h)) return false
  if (h.overdue) return true
  if (!h.deadline) return false
  return new Date(String(h.deadline)).getTime() < now
}
function isDueSoon(h: Row): boolean {
  if (isDone(h) || !h.deadline) return false
  const t = new Date(String(h.deadline)).getTime()
  return t >= now && t - now <= 3 * DAY
}

const total = hazards.length
const closedCount = hazards.filter(isClosed).length
const voidCount = hazards.filter(isVoid).length
const doneCount = closedCount + voidCount
const closedRate = total ? Math.round((closedCount / total) * 100) : 0
const overdueList = hazards.filter(isOverdue)
const dueSoonList = hazards.filter(isDueSoon)
const majorList = hazards.filter(
  (h) => label('hazard', 'level', h.level).includes('重大') && !isDone(h)
)

function goHazards(query: Record<string, string>) {
  router.push({ path: '/hazards', query })
}
function goDetail(h: Row) {
  router.push(`/hazards/${h.id}`)
}

interface StatCard {
  key: string
  icon: string
  title: string
  value: number
  suffix?: string
  progress?: boolean
  foot: string
  query: Record<string, string>
}
// 数据源 rows('hazard') 在页面生命周期内不变，直接用类型化数组即可，避免 computed 泛型重载问题
const cards: StatCard[] = [
  {
    key: 'total',
    icon: 'IconTickets',
    title: '本月隐患总数',
    value: total,
    foot: `已闭环 ${closedCount} 条，在办 ${total - doneCount} 条`,
    query: {}
  },
  {
    key: 'rate',
    icon: 'IconCircleCheck',
    title: '闭环率',
    value: closedRate,
    suffix: '%',
    progress: true,
    foot: `已闭环 ${closedCount} 条 / 总数 ${total} 条`,
    query: { status: '已闭环' }
  },
  {
    key: 'overdue',
    icon: 'IconAlarmClock',
    title: '逾期数',
    value: overdueList.length,
    foot: `另有 ${dueSoonList.length} 条将在 3 天内到期`,
    query: { overdue: '1' }
  },
  {
    key: 'major',
    icon: 'IconWarningFilled',
    title: '重大隐患在办',
    value: majorList.length,
    foot: '重大隐患需分管领导督办',
    query: { level: '重大隐患' }
  }
]

const statusDist = computed(() => {
  const colors: Record<string, string> = {
    已闭环: 'var(--el-color-success)',
    待复查: 'var(--el-color-warning)',
    整改中: 'var(--el-color-primary)',
    待受理: 'var(--el-color-info)',
    已作废: 'var(--el-border-color)'
  }
  const list = countBy('hazard', 'status')
  const max = Math.max(1, ...list.map((s) => s.count))
  return list.map((s) => ({
    ...s,
    pct: Math.round((s.count / max) * 100),
    color: colors[s.label] || 'var(--el-color-primary)'
  }))
})

const trend = computed(() => {
  const base = new Date()
  const counts = [
    Math.round(total * 0.4),
    Math.round(total * 0.6),
    Math.round(total * 0.8),
    Math.round(total * 0.55),
    Math.round(total * 0.75),
    total
  ]
  const out = counts.map((count, i) => {
    const d = new Date(base.getFullYear(), base.getMonth() - (5 - i), 1)
    return { name: `${d.getMonth() + 1}月`, count }
  })
  const max = Math.max(1, ...out.map((t) => t.count))
  return out.map((t) => ({ ...t, pct: Math.max(8, Math.round((t.count / max) * 100)) }))
})
const trendTicks = computed(() => {
  const max = Math.max(1, ...trend.value.map((t) => t.count))
  const step = max > 12 ? 5 : 2
  const top = Math.ceil(max / step) * step
  const ticks: number[] = []
  for (let v = top; v >= 0; v -= step) ticks.push(v)
  return { ticks, top }
})

interface TodoGroup {
  key: string
  title: string
  emptyText: string
  items: Row[]
}
const todoGroups = computed<TodoGroup[]>(() => {
  const g: TodoGroup[] = []
  const open = hazards.filter((h) => !isDone(h))
  if (store.can('hazard.report') && store.scope('hazard.report') === 'self') {
    g.push({
      key: 'mine',
      title: '我的上报进度',
      emptyText: '暂无我的上报记录',
      items: hazards.filter((h) => h.reporter === myId).slice(0, 6)
    })
  }
  if (store.can('hazard.accept')) {
    g.push({
      key: 'accept',
      title: '待受理',
      emptyText: '暂无待受理隐患',
      items: open.filter((h) => sl(h).includes('受理')).slice(0, 6)
    })
  }
  if (store.can('hazard.rectify')) {
    g.push({
      key: 'rectify',
      title: '待整改',
      emptyText: '暂无待整改隐患',
      items: open.filter((h) => h.resp_user === myId && sl(h).includes('整改')).slice(0, 6)
    })
  }
  if (store.can('hazard.review')) {
    g.push({
      key: 'review',
      title: '待复查',
      emptyText: '暂无待复查隐患',
      items: open.filter((h) => sl(h).includes('复查') || sl(h).includes('验收')).slice(0, 6)
    })
  }
  if (store.can('hazard.supervise') || (store.isAdmin && store.scope('hazard.view') === 'all')) {
    g.push({ key: 'overdue', title: '逾期督办', emptyText: '暂无逾期督办隐患', items: overdueList.slice(0, 6) })
  }
  if (store.can('hazard.plan_approve') || store.can('hazard.delay_approve')) {
    g.push({
      key: 'approve',
      title: '待审批 / 督办',
      emptyText: '暂无待审批事项',
      items: open.filter((h) => sl(h).includes('审批') || h.overdue).slice(0, 6)
    })
  }
  return g
})

const myOverdue = computed(() => overdueList.filter((h) => h.resp_user === myId))

const quickLinks = computed(() => {
  const l: { label: string; path: string }[] = [{ label: '隐患台账', path: '/hazards' }]
  if (store.can('hazard.report')) l.push({ label: '快速上报', path: '/hazard-report' })
  if (store.can('todo.view')) l.push({ label: '我的待办', path: '/todo' })
  if (store.can('workticket.view')) l.push({ label: '作业票管理', path: '/worktickets' })
  if (store.can('settings.manage')) l.push({ label: '基础设置', path: '/settings' })
  return l
})
</script>

<template>
  <HsPage title="安全工作台">
    <template #actions>
      <el-button v-can="'hazard.view'" @click="router.push('/stats')">统计看板</el-button>
      <el-button v-can="'hazard.report'" type="primary" @click="router.push('/hazard-report')">快速上报</el-button>
    </template>

    <el-row :gutter="16">
      <el-col v-for="c in cards" :key="c.key" :span="6">
        <el-card shadow="never" class="stat-card" @click="goHazards(c.query)">
          <div class="stat-top">
            <div class="stat-icon" :class="'is-' + c.key">
              <el-icon :size="20"><component :is="c.icon" /></el-icon>
            </div>
            <el-statistic :title="c.title" :value="c.value" :suffix="c.suffix" />
          </div>
          <el-progress
            v-if="c.progress"
            :percentage="c.value"
            :show-text="false"
            :stroke-width="6"
            class="stat-progress"
          />
          <div class="stat-foot">
            <span>{{ c.foot }}</span>
            <el-button link type="primary" size="small" class="stat-link">
              查看明细
              <el-icon class="stat-link-icon"><IconArrowRight /></el-icon>
            </el-button>
          </div>
        </el-card>
      </el-col>
    </el-row>

    <el-row :gutter="16" class="mt16">
      <el-col :span="14">
        <el-card shadow="never">
          <template #header>隐患状态分布</template>
          <div v-for="s in statusDist" :key="s.value" class="bar-row">
            <span class="bar-label">{{ s.label }}</span>
            <el-progress
              class="bar-progress"
              :percentage="s.pct"
              :stroke-width="10"
              :show-text="false"
              :color="s.color"
            />
            <span class="bar-count">{{ s.count }}</span>
          </div>
        </el-card>
        <el-card shadow="never" class="mt16">
          <template #header>近 6 个月隐患上报趋势</template>
          <div class="trend">
            <div class="trend-axis">
              <div v-for="t in trendTicks.ticks" :key="t" class="trend-tick">{{ t }}</div>
            </div>
            <div class="trend-plot">
              <div
                v-for="line in trendTicks.ticks"
                :key="'g' + line"
                class="trend-grid"
                :style="{ top: ((trendTicks.top - line) / trendTicks.top) * 100 + '%' }"
              ></div>
              <div class="trend-bars">
                <div v-for="t in trend" :key="t.name" class="trend-col">
                  <div class="trend-count">{{ t.count }}</div>
                  <div class="trend-track">
                    <div class="trend-fill" :style="{ height: t.pct + '%' }"></div>
                  </div>
                  <div class="trend-name">{{ t.name }}</div>
                </div>
              </div>
            </div>
          </div>
        </el-card>
      </el-col>
      <el-col :span="10">
        <el-card shadow="never" class="todo-card">
          <template #header>
            <div class="todo-head">
              <span>我的待办</span>
              <el-button link type="primary" @click="router.push('/todo')">查看全部</el-button>
            </div>
          </template>
          <template v-if="todoGroups.length">
            <div v-for="g in todoGroups" :key="g.key" class="todo-group">
              <el-divider content-position="left">{{ g.title }}（{{ g.items.length }}）</el-divider>
              <template v-if="g.items.length">
                <div v-for="it in g.items" :key="it.id" class="todo-item" @click="goDetail(it)">
                  <span class="todo-no">{{ it.no }}</span>
                  <span class="todo-title">{{ it.title }}</span>
                  <el-tag size="small" :type="tagType('hazard', 'status', it.status) || 'info'">
                    {{ label('hazard', 'status', it.status) }}
                  </el-tag>
                </div>
              </template>
              <el-empty v-else :description="g.emptyText" :image-size="48" class="todo-empty" />
            </div>
            <el-alert
              v-if="myOverdue.length"
              type="warning"
              show-icon
              :closable="false"
              class="todo-alert"
            >
              <template #title>
                您有 {{ myOverdue.length }} 条责任范围内逾期隐患，请尽快处理。
              </template>
              <el-button size="small" type="warning" plain @click="goHazards({ overdue: '1' })">去处理</el-button>
            </el-alert>
          </template>
          <template v-else>
            <div class="quick-title">快捷入口</div>
            <div class="quick-grid">
              <el-button v-for="q in quickLinks" :key="q.path" @click="router.push(q.path)">
                {{ q.label }}
              </el-button>
            </div>
          </template>
        </el-card>
      </el-col>
    </el-row>

    <div class="mt16">
      <el-alert v-if="overdueList.length || dueSoonList.length" type="warning" show-icon :closable="false">
        <template #title>
          逾期升级预警：{{ overdueList.length }} 条隐患已逾期，{{ dueSoonList.length }} 条将在 3 天内到期；已按流程提醒责任人，超期隐患升级至部门负责人与分管领导督办。
        </template>
        <el-space>
          <el-button size="small" type="warning" plain @click="goHazards({ overdue: '1' })">查看逾期</el-button>
          <el-button size="small" plain @click="goHazards({})">前往隐患台账</el-button>
        </el-space>
      </el-alert>
      <el-alert v-else type="success" show-icon :closable="false"
        title="近 3 天无到期隐患，各项整改均按计划推进。" />
    </div>
  </HsPage>
</template>

<style scoped>
.mt16 {
  margin-top: 16px;
}
.stat-card {
  cursor: pointer;
  transition: box-shadow 0.2s, border-color 0.2s;
}
.stat-card:hover {
  border-color: var(--el-color-primary-light-5);
  box-shadow: var(--el-box-shadow-light);
}
.stat-top {
  display: flex;
  align-items: center;
  gap: 12px;
}
.stat-top :deep(.el-statistic__head) {
  font-size: 13px;
}
.stat-icon {
  width: 40px;
  height: 40px;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  color: var(--el-color-white);
}
.is-total {
  background: var(--el-color-primary);
}
.is-rate {
  background: var(--el-color-success);
}
.is-overdue {
  background: var(--el-color-danger);
}
.is-major {
  background: var(--el-color-warning);
}
.stat-progress {
  margin-top: 8px;
}
.stat-foot {
  margin-top: 8px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.stat-link {
  padding: 0;
}
.stat-link-icon {
  margin-left: 2px;
}
.bar-row {
  display: flex;
  align-items: center;
  margin-bottom: 14px;
}
.bar-row:last-child {
  margin-bottom: 0;
}
.bar-label {
  width: 80px;
  font-size: 13px;
  color: var(--el-text-color-regular);
  flex-shrink: 0;
}
.bar-progress {
  flex: 1;
}
.bar-count {
  width: 32px;
  text-align: right;
  font-size: 13px;
  color: var(--el-text-color-secondary);
  flex-shrink: 0;
}
.trend {
  display: flex;
  padding-top: 8px;
}
.trend-axis {
  width: 32px;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  align-items: flex-end;
  padding-right: 8px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
  height: 140px;
}
.trend-plot {
  flex: 1;
  position: relative;
  height: 140px;
  border-left: 1px solid var(--el-border-color-lighter);
}
.trend-grid {
  position: absolute;
  left: 0;
  right: 0;
  height: 1px;
  background: var(--el-border-color-lighter);
}
.trend-bars {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: flex-end;
  gap: 24px;
}
.trend-col {
  flex: 1;
  height: 100%;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: flex-end;
}
.trend-count {
  font-size: 12px;
  color: var(--el-text-color-regular);
  margin-bottom: 4px;
}
.trend-track {
  width: 32px;
  flex: 1;
  display: flex;
  align-items: flex-end;
  justify-content: center;
}
.trend-fill {
  width: 32px;
  min-height: 4px;
  border-radius: 4px 4px 0 0;
  background: var(--el-color-primary);
  opacity: 0.85;
}
.trend-name {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  margin-top: 6px;
}
.todo-card {
  height: 100%;
}
.todo-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.todo-group :deep(.el-divider--horizontal) {
  margin: 12px 0;
}
.todo-item {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 6px 8px;
  border-radius: 4px;
  cursor: pointer;
}
.todo-item:hover {
  background: var(--el-fill-color-light);
}
.todo-no {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  flex-shrink: 0;
}
.todo-title {
  flex: 1;
  font-size: 13px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.todo-empty {
  padding: 0;
}
.todo-empty :deep(.el-empty__description) {
  margin-top: 4px;
}
.todo-alert {
  margin-top: 12px;
}
.todo-alert :deep(.el-alert__title) {
  display: block;
  margin-bottom: 8px;
}
.quick-title {
  font-size: 13px;
  color: var(--el-text-color-regular);
  margin-bottom: 12px;
}
.quick-grid {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
}
.quick-grid .el-button {
  margin-left: 0;
}
</style>
