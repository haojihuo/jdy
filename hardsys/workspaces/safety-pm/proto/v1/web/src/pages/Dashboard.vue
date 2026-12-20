<template>
  <HsPage title="安全工作台" description="安全管理总览看板，内容随当前角色权限变化，点击指标卡可下钻至隐患台账">
    <template #actions>
      <el-button type="primary" v-can="'hazard.report'" @click="onQuickReport">
        <IconPlus style="margin-right: 6px" />快速上报
      </el-button>
      <el-button v-can="'hazard.view'" @click="go({ path: '/hazards' })">
        <IconTickets style="margin-right: 6px" />隐患台账
      </el-button>
    </template>

    <!-- 顶部指标卡 -->
    <el-row :gutter="16">
      <el-col :span="6" v-for="c in cards" :key="c.title">
        <el-card shadow="hover" class="metric-card" @click="go(c.to)">
          <div class="metric-head">
            <span class="metric-title">{{ c.title }}</span>
            <component :is="c.icon" class="metric-icon" />
          </div>
          <el-statistic :value="c.value" :precision="0">
            <template v-if="c.suffix" #suffix>{{ c.suffix }}</template>
          </el-statistic>
          <div class="metric-desc">{{ c.desc }}</div>
        </el-card>
      </el-col>
    </el-row>

    <el-row :gutter="16" class="mt16">
      <!-- 中部左侧：状态分布 + 趋势 -->
      <el-col :span="16">
        <el-card shadow="never">
          <template #header>
            <div class="card-head">
              <span>隐患状态分布</span>
              <el-button link type="primary" @click="go({ path: '/hazards' })">查看台账</el-button>
            </div>
          </template>
          <div v-for="s in statusDist" :key="s.key" class="dist-row">
            <span class="dist-name">{{ s.name }}</span>
            <el-progress class="dist-bar" :percentage="s.percent" :stroke-width="10" :show-text="false" />
            <span class="dist-count">{{ s.value }} 条</span>
          </div>
          <el-empty v-if="!statusDist.length" description="暂无数据" :image-size="60" />
        </el-card>

        <el-card shadow="never" class="mt16">
          <template #header>
            <div class="card-head">
              <span>近6个月隐患趋势</span>
              <el-button link type="primary" @click="go('/stats')">统计看板</el-button>
            </div>
          </template>
          <div class="trend">
            <div v-for="m in trend" :key="m.key" class="trend-col">
              <div class="trend-bar-wrap">
                <div class="trend-bar" :style="{ height: (m.count / maxTrend) * 120 + 'px' }" />
              </div>
              <div class="trend-count">{{ m.count }}</div>
              <div class="trend-name">{{ m.name }}</div>
            </div>
          </div>
        </el-card>
      </el-col>

      <!-- 中部右侧：我的待办 -->
      <el-col :span="8">
        <el-card shadow="never" class="todo-card">
          <template #header>
            <div class="card-head">
              <span><IconBell style="vertical-align: -2px; margin-right: 4px" />我的待办</span>
              <el-button link type="primary" @click="go('/todo')">全部待办</el-button>
            </div>
          </template>
          <div v-for="sec in todoSections" :key="sec.title" class="todo-sec">
            <div class="todo-sec-title">
              <span>{{ sec.title }}</span>
              <el-tag size="small" type="info">{{ sec.items.length }}</el-tag>
            </div>
            <div
              v-for="h in sec.items.slice(0, 4)"
              :key="h.no"
              class="todo-item"
              @click="go({ path: '/hazards', query: { keyword: h.no } })"
            >
              <span class="todo-no">{{ h.no }}</span>
              <span class="todo-title">{{ h.title }}</span>
              <el-tag :type="tagType('hazard', 'status', h.status)" size="small">{{ sl(h) }}</el-tag>
            </div>
            <div v-if="!sec.items.length" class="todo-empty">暂无待处理事项</div>
          </div>
          <el-empty v-if="!todoSections.length" description="当前角色暂无待办事项" :image-size="60" />
        </el-card>
      </el-col>
    </el-row>

    <!-- 底部：逾期升级预警横幅 FL-03 -->
    <el-alert v-if="overdueOpen.length" type="error" show-icon :closable="false" class="mt16">
      <template #title>
        逾期升级预警（FL-03）：当前有 {{ overdueOpen.length }} 条隐患已逾期未闭环，达到升级条件将自动推送上级责任人督办
      </template>
      <div class="alert-body">
        <span>逾期单号：{{ overdueOpen.slice(0, 3).map((h) => h.no).join('、') }}{{ overdueOpen.length > 3 ? ' 等' : '' }}</span>
        <el-button size="small" type="danger" plain @click="go({ path: '/hazards', query: { overdue: '1' } })">查看逾期隐患</el-button>
      </div>
    </el-alert>
    <el-alert v-else type="success" show-icon :closable="false" class="mt16" title="当前无逾期隐患，各项整改均按期推进中" />
  </HsPage>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useRouter, type RouteLocationRaw } from 'vue-router'
import { ElMessage } from 'element-plus'
import { rows, countBy, label, tagType } from '@/proto/data'
import { useHsStore } from '@/hs'

const router = useRouter()
const store = useHsStore()

interface HazardRow {
  no: string
  title: string
  level: string
  status: string
  reporter: string
  resp_user: string
  deadline: string
  overdue: boolean | string | number
  [k: string]: unknown
}

const hazards = rows('hazard') as unknown as HazardRow[]

function toEntries(raw: unknown): { key: string; value: number }[] {
  if (Array.isArray(raw)) {
    return (raw as Record<string, unknown>[]).map((i) => ({
      key: String(i.key ?? i.name ?? i.label ?? ''),
      value: Number(i.value ?? i.count ?? 0),
    }))
  }
  if (raw && typeof raw === 'object') {
    return Object.entries(raw as Record<string, unknown>).map(([k, v]) => ({ key: k, value: Number(v) }))
  }
  return []
}

const sl = (h: HazardRow) => String(label('hazard', 'status', h.status))
const isClosed = (h: HazardRow) => String(h.status) === 'closed' || sl(h).includes('闭环') || sl(h).includes('关闭')
const isMajor = (h: HazardRow) => String(h.level) === 'major' || String(label('hazard', 'level', h.level)).includes('重大')

const closedCount = computed(() => hazards.filter(isClosed).length)
const overdueOpen = computed(() => hazards.filter((h) => !!h.overdue && !isClosed(h)))
const majorOpen = computed(() => hazards.filter((h) => isMajor(h) && !isClosed(h)))

const cards = computed(() => [
  {
    title: '本月隐患总数',
    value: hazards.length,
    icon: 'IconTickets',
    desc: '点击下钻隐患台账',
    to: { path: '/hazards' } as RouteLocationRaw,
  },
  {
    title: '闭环率',
    value: hazards.length ? Math.round((closedCount.value / hazards.length) * 100) : 0,
    suffix: '%',
    icon: 'IconCircleCheck',
    desc: '点击查看全部隐患',
    to: { path: '/hazards' } as RouteLocationRaw,
  },
  {
    title: '逾期数',
    value: overdueOpen.value.length,
    icon: 'IconTimer',
    desc: '点击查看逾期隐患',
    to: { path: '/hazards', query: { overdue: '1' } } as RouteLocationRaw,
  },
  {
    title: '重大隐患在办数',
    value: majorOpen.value.length,
    icon: 'IconWarning',
    desc: '点击查看重大隐患',
    to: { path: '/hazards', query: { level: 'major' } } as RouteLocationRaw,
  },
])

const statusDist = computed(() => {
  const entries = toEntries(countBy('hazard', 'status'))
  const total = entries.reduce((s, i) => s + i.value, 0) || 1
  return entries.map((i) => ({
    ...i,
    name: String(label('hazard', 'status', i.key)),
    percent: Math.round((i.value / total) * 100),
  }))
})

const trend = computed(() => {
  const now = new Date()
  const months: { key: string; name: string; count: number }[] = []
  for (let i = 5; i >= 0; i--) {
    const d = new Date(now.getFullYear(), now.getMonth() - i, 1)
    months.push({ key: `${d.getFullYear()}-${d.getMonth() + 1}`, name: `${d.getMonth() + 1}月`, count: 0 })
  }
  for (const h of hazards) {
    if (!h.deadline) continue
    const d = new Date(h.deadline)
    if (isNaN(d.getTime())) continue
    const m = months.find((x) => x.key === `${d.getFullYear()}-${d.getMonth() + 1}`)
    if (m) m.count++
  }
  return months
})
const maxTrend = computed(() => Math.max(1, ...trend.value.map((m) => m.count)))

const uid = computed(() => (store.user as { id?: string } | undefined)?.id)
const matchKw = (h: HazardRow, kws: string[]) => kws.some((k) => sl(h).includes(k) || String(h.status).includes(k))

const todoSections = computed(() => {
  const list: { title: string; items: HazardRow[] }[] = []
  if (store.can('hazard.accept')) {
    list.push({ title: '待受理', items: hazards.filter((h) => matchKw(h, ['受理', 'submitted'])) })
  }
  if (store.can('hazard.rectify')) {
    list.push({
      title: '待整改（我负责的）',
      items: hazards.filter((h) => h.resp_user === uid.value && matchKw(h, ['整改', 'rectify']) && !isClosed(h)),
    })
  }
  if (store.can('hazard.review')) {
    list.push({ title: '待复查', items: hazards.filter((h) => matchKw(h, ['复查', 'review']) && !isClosed(h)) })
  }
  if (store.can('hazard.supervise') || store.can('hazard.plan_approve')) {
    list.push({ title: '待审批 / 督办', items: hazards.filter((h) => matchKw(h, ['审批', 'approve', '督办']) && !isClosed(h)) })
  }
  if (!list.length && store.can('hazard.report')) {
    list.push({ title: '我的上报进度', items: hazards.filter((h) => h.reporter === uid.value) })
  }
  return list
})

const go = (to: RouteLocationRaw) => {
  router.push(to)
}

const onQuickReport = () => {
  ElMessage.success('正在打开隐患快速上报表单')
  router.push('/hazard-report')
}
</script>

<style scoped>
.mt16 {
  margin-top: 16px;
}
.metric-card {
  cursor: pointer;
}
.metric-card:hover {
  border-color: var(--el-color-primary);
}
.metric-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 8px;
}
.metric-title {
  font-size: 13px;
  color: var(--el-text-color-secondary);
}
.metric-icon {
  font-size: 20px;
  color: var(--el-color-primary);
}
.metric-desc {
  margin-top: 8px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.card-head {
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.dist-row {
  display: flex;
  align-items: center;
  margin-bottom: 12px;
}
.dist-name {
  width: 96px;
  flex-shrink: 0;
  font-size: 13px;
  color: var(--el-text-color-regular);
}
.dist-bar {
  flex: 1;
}
.dist-count {
  width: 56px;
  text-align: right;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.trend {
  display: flex;
  align-items: flex-end;
  gap: 24px;
  padding: 8px 8px 0;
}
.trend-col {
  flex: 1;
  text-align: center;
}
.trend-bar-wrap {
  height: 130px;
  display: flex;
  align-items: flex-end;
  justify-content: center;
}
.trend-bar {
  width: 36px;
  min-height: 4px;
  background: var(--el-color-primary);
  border-radius: 4px 4px 0 0;
  opacity: 0.85;
}
.trend-count {
  margin-top: 6px;
  font-size: 13px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}
.trend-name {
  margin-top: 2px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.todo-sec {
  margin-bottom: 14px;
}
.todo-sec-title {
  display: flex;
  justify-content: space-between;
  align-items: center;
  font-size: 13px;
  font-weight: 600;
  margin-bottom: 8px;
}
.todo-item {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 6px 8px;
  border-radius: 4px;
  cursor: pointer;
  font-size: 13px;
}
.todo-item:hover {
  background: var(--el-fill-color-light);
}
.todo-no {
  flex-shrink: 0;
  color: var(--el-text-color-secondary);
}
.todo-title {
  flex: 1;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.todo-empty {
  padding: 4px 8px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.alert-body {
  display: flex;
  justify-content: space-between;
  align-items: center;
}
</style>
