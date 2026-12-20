<template>
  <HsPage title="统计报表" description="排查完成率、隐患闭环率、超期率与事故趋势汇总，支持明细下钻与导出打印">
    <template #actions>
      <el-space>
        <el-button v-can="'report.export'" @click="exportReport('excel')">
          <IconDownload /> 导出 Excel
        </el-button>
        <el-button v-can="'report.export'" @click="exportReport('pdf')">
          <IconDocument /> 导出 PDF
        </el-button>
        <el-button v-can="'report.export'" @click="printReport">
          <IconPrinter /> 打印
        </el-button>
      </el-space>
    </template>

    <el-row :gutter="16">
      <el-col v-for="m in metrics" :key="m.title" :span="6">
        <el-card shadow="never" class="stat-card" @click="m.drill?.()">
          <el-statistic :title="m.title" :value="m.value" :suffix="m.suffix" :value-style="{ color: m.color }" />
          <div class="card-sub">{{ m.sub }}</div>
        </el-card>
      </el-col>
    </el-row>

    <el-row :gutter="16" class="block">
      <el-col :span="12">
        <el-card shadow="never">
          <template #header>隐患状态分布（点击条形下钻明细）</template>
          <div v-for="d in hazardDist" :key="d.value" class="bar-row bar-row--link" @click="drillByStatus(d.label)">
            <span class="bar-label">{{ d.label }}</span>
            <el-progress class="bar-main" :percentage="pct(d.count, hazardTotal)" :stroke-width="10" :format="() => d.count + ' 条'" />
          </div>
        </el-card>
      </el-col>
      <el-col :span="12">
        <el-card shadow="never">
          <template #header>排查任务状态分布（点击条形下钻明细）</template>
          <div v-for="d in inspDist" :key="d.value" class="bar-row bar-row--link" @click="drillTaskStatus(d.label)">
            <span class="bar-label">{{ d.label }}</span>
            <el-progress class="bar-main" :percentage="pct(d.count, inspTotal)" :stroke-width="10" :format="() => d.count + ' 项'" />
          </div>
        </el-card>
      </el-col>
    </el-row>

    <el-row :gutter="16" class="block">
      <el-col :span="12">
        <el-card shadow="never">
          <template #header>
            <div class="card-head">
              <span>事故数趋势（{{ periodLabel }}，点击条形下钻明细）</span>
              <el-radio-group v-model="period" size="small">
                <el-radio-button value="month">月度</el-radio-button>
                <el-radio-button value="quarter">季度</el-radio-button>
                <el-radio-button value="year">年度</el-radio-button>
              </el-radio-group>
            </div>
          </template>
          <div v-for="t in trend" :key="t.label" class="bar-row bar-row--link" @click="drillTrend(t)">
            <span class="bar-label">{{ t.label }}</span>
            <el-progress class="bar-main" :percentage="Math.round(t.count / maxTrend * 100)" :stroke-width="10" :format="() => t.count + ' 起'" />
          </div>
        </el-card>
      </el-col>
      <el-col :span="12">
        <el-card shadow="never">
          <template #header>危险作业票办理情况</template>
          <div v-for="d in permitDist" :key="d.value" class="bar-row">
            <span class="bar-label">{{ d.label }}</span>
            <el-progress class="bar-main" :percentage="pct(d.count, permitDist.reduce((s, x) => s + x.count, 0))" :stroke-width="10" :format="() => d.count + ' 份'" />
          </div>
        </el-card>
      </el-col>
    </el-row>

    <el-row class="block">
      <el-col :span="24">
        <el-card shadow="never">
          <template #header>
            <div class="card-head">
              <span>{{ year }} 年季度统计表（含负责人签字栏）</span>
              <span class="header-note">闭环率 = 已闭环 / 隐患总数，签字后存档备查</span>
            </div>
          </template>
          <el-table :data="quarterStats" size="small">
            <el-table-column prop="period" label="统计周期" width="130" />
            <el-table-column prop="tasks" label="排查任务数" width="100" align="center" />
            <el-table-column prop="total" label="隐患总数" width="90" align="center" />
            <el-table-column prop="closed" label="已闭环" width="80" align="center" />
            <el-table-column label="闭环率" min-width="150">
              <template #default="{ row }">
                <el-progress :percentage="row.rate" :stroke-width="8" />
              </template>
            </el-table-column>
            <el-table-column label="超期隐患" width="90" align="center">
              <template #default="{ row }">
                <span :class="{ 'num-danger': row.overdue > 0 }">{{ row.overdue }}</span>
              </template>
            </el-table-column>
            <el-table-column prop="acc" label="事故数" width="80" align="center" />
            <el-table-column label="负责人签字" min-width="140">
              <template #default="{ row }">
                <span v-if="signed[row.q]" class="signed">{{ signed[row.q].name }}</span>
                <el-button v-else v-can="'report.export'" link type="primary" @click="sign(row)">签字确认</el-button>
              </template>
            </el-table-column>
            <el-table-column label="签字日期" width="120">
              <template #default="{ row }">{{ signed[row.q]?.date || '—' }}</template>
            </el-table-column>
          </el-table>
        </el-card>
      </el-col>
    </el-row>

    <el-row class="block">
      <el-col :span="24">
        <el-card shadow="never">
          <template #header>
            <div class="card-head">
              <span>最近隐患记录</span>
              <el-button link type="primary" @click="goHazards">前往隐患管理<IconArrowRight /></el-button>
            </div>
          </template>
          <el-table :data="recentHazards" size="small">
            <el-table-column prop="no" label="隐患编号" width="140" />
            <el-table-column prop="title" label="隐患描述" min-width="200" show-overflow-tooltip />
            <el-table-column label="级别" width="90">
              <template #default="{ row }">
                <el-tag size="small" :type="tagType('hazard', 'level', row.level)">{{ label('hazard', 'level', row.level) }}</el-tag>
              </template>
            </el-table-column>
            <el-table-column label="责任部门" width="130">
              <template #default="{ row }">{{ deptName(row.dept) }}</template>
            </el-table-column>
            <el-table-column label="责任人" width="100">
              <template #default="{ row }">{{ userName(row.owner) }}</template>
            </el-table-column>
            <el-table-column label="整改期限" width="120">
              <template #default="{ row }">{{ fmtDate(row.deadline) }}</template>
            </el-table-column>
            <el-table-column label="状态" width="100">
              <template #default="{ row }">
                <el-tag size="small" :type="tagType('hazard', 'status', row.status)">{{ label('hazard', 'status', row.status) }}</el-tag>
              </template>
            </el-table-column>
          </el-table>
        </el-card>
      </el-col>
    </el-row>

    <el-drawer v-model="drawer" :title="drawerTitle" size="60%">
      <el-table v-if="drawerKind === 'hazard'" :data="drawerList" size="small">
        <el-table-column prop="no" label="隐患编号" width="140" />
        <el-table-column prop="title" label="隐患描述" min-width="200" show-overflow-tooltip />
        <el-table-column label="级别" width="90">
          <template #default="{ row }">
            <el-tag size="small" :type="tagType('hazard', 'level', row.level)">{{ label('hazard', 'level', row.level) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="责任部门" width="130">
          <template #default="{ row }">{{ deptName(row.dept) }}</template>
        </el-table-column>
        <el-table-column label="责任人" width="100">
          <template #default="{ row }">{{ userName(row.owner) }}</template>
        </el-table-column>
        <el-table-column label="整改期限" width="120">
          <template #default="{ row }">{{ fmtDate(row.deadline) }}</template>
        </el-table-column>
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag size="small" :type="tagType('hazard', 'status', row.status)">{{ label('hazard', 'status', row.status) }}</el-tag>
          </template>
        </el-table-column>
      </el-table>
      <el-table v-else-if="drawerKind === 'task'" :data="drawerList" size="small">
        <el-table-column prop="no" label="任务编号" width="140" />
        <el-table-column prop="item" label="排查内容" min-width="200" show-overflow-tooltip />
        <el-table-column prop="post" label="岗位" width="110" />
        <el-table-column label="执行人" width="100">
          <template #default="{ row }">{{ userName(row.executor) }}</template>
        </el-table-column>
        <el-table-column label="计划日期" width="120">
          <template #default="{ row }">{{ fmtDate(row.plan_date) }}</template>
        </el-table-column>
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag size="small" :type="tagType('inspection_task', 'status', row.status)">{{ label('inspection_task', 'status', row.status) }}</el-tag>
          </template>
        </el-table-column>
      </el-table>
      <el-table v-else :data="drawerList" size="small">
        <el-table-column prop="no" label="事故编号" width="140" />
        <el-table-column label="发生时间" width="160">
          <template #default="{ row }">{{ fmtDateTime(row.time) }}</template>
        </el-table-column>
        <el-table-column prop="location" label="地点" width="120" />
        <el-table-column prop="brief" label="经过简述" min-width="200" show-overflow-tooltip />
        <el-table-column prop="injured" label="伤亡情况" width="100" />
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag size="small" :type="tagType('accident', 'status', row.status)">{{ label('accident', 'status', row.status) }}</el-tag>
          </template>
        </el-table-column>
      </el-table>
    </el-drawer>
  </HsPage>
</template>

<script setup lang="ts">
import { ref, computed } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { rows, label, tagType, userName, deptName, countBy } from '@/proto/data'
import type { Row } from '@/proto/data'
import { useHsStore, fmtDate, fmtDateTime } from '@/hs'

const router = useRouter()
const store = useHsStore()

const today = new Date().toISOString().slice(0, 10)
const year = today.slice(0, 4)

const hazards = rows('hazard')
const inspTasks = rows('inspection_task')
const accidents = rows('accident')

const isClosed = (r: Row) => label('hazard', 'status', r.status) === '已闭环' || r.status === 'closed'
const isDone = (r: Row) => label('inspection_task', 'status', r.status).includes('完成') || ['done', 'finished'].includes(String(r.status))

const hazardTotal = hazards.length
const closedTotal = hazards.filter(isClosed).length
const overdueList = hazards.filter(r => !!r.deadline && r.deadline < today && !isClosed(r))
const overdueTotal = overdueList.length
const overdueRate = hazardTotal ? Math.round(overdueTotal / hazardTotal * 100) : 0
const closureRate = hazardTotal ? Math.round(closedTotal / hazardTotal * 100) : 0

const inspTotal = inspTasks.length
const inspDone = inspTasks.filter(isDone).length
const inspRate = inspTotal ? Math.round(inspDone / inspTotal * 100) : 0

const accYear = accidents.filter(a => typeof a.time === 'string' && a.time.slice(0, 4) === year).length

function inQuarter(s: unknown, q: number) {
  if (typeof s !== 'string' || s.slice(0, 4) !== year) return false
  const m = Number(s.slice(5, 7))
  return m >= (q - 1) * 3 + 1 && m <= q * 3
}

interface QuarterStat { q: number; period: string; tasks: number; total: number; closed: number; overdue: number; acc: number; rate: number }
const quarterStats: QuarterStat[] = [1, 2, 3, 4].map(q => {
  const total = hazards.filter(h => inQuarter(h.deadline, q)).length
  const closed = hazards.filter(h => inQuarter(h.deadline, q) && isClosed(h)).length
  return {
    q,
    period: `${year} 年第 ${q} 季度`,
    tasks: inspTasks.filter(t => inQuarter(t.plan_date, q)).length,
    total,
    closed,
    overdue: overdueList.filter(h => inQuarter(h.deadline, q)).length,
    acc: accidents.filter(a => inQuarter(a.time, q)).length,
    rate: total ? Math.round(closed / total * 100) : 0
  }
})

const hazardDist = countBy('hazard', 'status')
const inspDist = countBy('inspection_task', 'status')
const permitDist = countBy('permit', 'status')
const pct = (count: number, total: number) => (total ? Math.round(count / total * 100) : 0)

// ===== 事故趋势：月度 / 季度 / 年度切换，各期合计与本年度事故数一致 =====
type PeriodKey = 'month' | 'quarter' | 'year'
const period = ref<PeriodKey>('month')
const periodLabel = computed(() => ({ month: `${year} 年逐月`, quarter: `${year} 年逐季`, year: '近 3 年' })[period.value])

interface TrendItem { label: string; count: number; match: (a: Row) => boolean }
const trend = computed<TrendItem[]>(() => {
  if (period.value === 'month') {
    return Array.from({ length: 12 }, (_, i) => {
      const mm = String(i + 1).padStart(2, '0')
      return {
        label: `${i + 1}月`,
        count: accidents.filter(a => typeof a.time === 'string' && a.time.slice(0, 7) === `${year}-${mm}`).length,
        match: (a: Row) => typeof a.time === 'string' && a.time.slice(0, 7) === `${year}-${mm}`
      }
    })
  }
  if (period.value === 'quarter') {
    return [1, 2, 3, 4].map(q => ({
      label: `第 ${q} 季度`,
      count: accidents.filter(a => inQuarter(a.time, q)).length,
      match: (a: Row) => inQuarter(a.time, q)
    }))
  }
  return [Number(year) - 2, Number(year) - 1, Number(year)].map(y => ({
    label: `${y} 年`,
    count: accidents.filter(a => typeof a.time === 'string' && a.time.slice(0, 4) === String(y)).length,
    match: (a: Row) => typeof a.time === 'string' && a.time.slice(0, 4) === String(y)
  }))
})
const maxTrend = computed(() => Math.max(1, ...trend.value.map(t => t.count)))

// ===== 下钻抽屉 =====
const drawer = ref(false)
const drawerTitle = ref('')
const drawerKind = ref<'hazard' | 'task' | 'accident'>('hazard')
const drawerList = ref<Row[]>([])
function openDrawer(title: string, list: Row[], kind: 'hazard' | 'task' | 'accident' = 'hazard') {
  drawerTitle.value = title
  drawerKind.value = kind
  drawerList.value = list
  drawer.value = true
}
function drillByStatus(lbl: string) {
  openDrawer(`隐患明细 · ${lbl}`, hazards.filter(r => label('hazard', 'status', r.status) === lbl))
}
function drillTaskStatus(lbl: string) {
  openDrawer(`排查任务明细 · ${lbl}`, inspTasks.filter(r => label('inspection_task', 'status', r.status) === lbl), 'task')
}
function drillTrend(t: TrendItem) {
  openDrawer(`事故明细 · ${periodLabel.value} ${t.label}`, accidents.filter(t.match), 'accident')
}

const metrics: { title: string; value: number; suffix: string; sub: string; color: string; drill?: () => void }[] = [
  { title: '排查任务完成率', value: inspRate, suffix: '%', sub: `已完成 ${inspDone} / 共 ${inspTotal} 项`, color: 'var(--el-color-primary)', drill: () => openDrawer('排查任务明细（全部）', inspTasks, 'task') },
  { title: '隐患闭环率', value: closureRate, suffix: '%', sub: `已闭环 ${closedTotal} / 共 ${hazardTotal} 条`, color: 'var(--el-color-success)', drill: () => openDrawer('隐患明细 · 已闭环', hazards.filter(isClosed)) },
  { title: '超期未闭环隐患', value: overdueTotal, suffix: ' 条', sub: `超期率 ${overdueRate}%`, color: 'var(--el-color-danger)', drill: () => openDrawer('隐患明细 · 超期未闭环', overdueList) },
  { title: '本年度事故数', value: accYear, suffix: ' 起', sub: `${year} 年已登记事故记录`, color: 'var(--el-color-warning)', drill: () => openDrawer(`事故明细 · ${year} 年`, accidents.filter(a => typeof a.time === 'string' && a.time.slice(0, 4) === year), 'accident') }
]

const recentHazards = [...hazards].sort((a, b) => b.id - a.id).slice(0, 5)

const signed = ref<Record<number, { name: string; date: string }>>({})
function sign(row: QuarterStat) {
  ElMessageBox.confirm(`确认以本人名义对「${row.period}」统计结果签字确认？签字后将存档备查。`, '负责人签字', {
    confirmButtonText: '确认签字',
    cancelButtonText: '取消',
    type: 'warning'
  })
    .then(() => {
      signed.value[row.q] = { name: userName(store.user?.user_id), date: today }
      ElMessage.success('签字确认完成')
    })
    .catch(() => {})
}

function exportReport(kind: 'excel' | 'pdf') {
  ElMessage.success(kind === 'excel' ? 'Excel 报表导出任务已生成，文件开始下载' : 'PDF 报表导出任务已生成，文件开始下载')
}
function printReport() {
  ElMessage.success('正在调起打印，请选择打印机')
  window.print()
}
function goHazards() {
  router.push('/hazards')
}
</script>

<style scoped>
.block {
  margin-top: 16px;
}
.card-sub {
  margin-top: 8px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.stat-card {
  cursor: pointer;
}
.stat-card:hover {
  border-color: var(--el-color-primary);
}
.bar-row {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 12px;
  border-radius: 4px;
}
.bar-row:last-child {
  margin-bottom: 0;
}
.bar-row--link {
  cursor: pointer;
  padding: 2px 6px;
  margin-left: -6px;
  margin-right: -6px;
}
.bar-row--link:hover {
  background: var(--el-fill-color-light);
}
.bar-row--link:hover .bar-label {
  color: var(--el-color-primary);
}
.bar-label {
  width: 72px;
  flex-shrink: 0;
  text-align: right;
  font-size: 13px;
  color: var(--el-text-color-regular);
}
.bar-main {
  flex: 1;
}
.card-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
}
.header-note {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.num-danger {
  color: var(--el-color-danger);
  font-weight: 600;
}
.signed {
  color: var(--el-color-success);
  font-weight: 600;
}
</style>
