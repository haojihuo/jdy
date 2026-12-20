<template>
  <HsPage title="统计看板" description="面向安管员与分管领导的分析看板，图表可点击下钻至隐患台账">
    <template #actions>
      <el-button type="primary" v-can="'dashboard.view'" @click="onExport">
        <IconDownload style="margin-right:6px" />导出报表
      </el-button>
    </template>

    <el-card shadow="never" class="block">
      <el-form inline @submit.prevent>
        <el-form-item label="责任部门">
          <DeptPicker v-model="fDept" style="width:200px" />
        </el-form-item>
        <el-form-item label="隐患等级">
          <el-select v-model="fLevel" clearable placeholder="全部" style="width:150px">
            <el-option v-for="o in levelOpts" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="分类">
          <el-select v-model="fCat" clearable placeholder="全部" style="width:150px">
            <el-option v-for="o in catOpts" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button @click="resetFilters">重置</el-button>
        </el-form-item>
      </el-form>
    </el-card>

    <el-row :gutter="16" class="block">
      <el-col :span="6">
        <el-card shadow="never"><el-statistic title="隐患总数" :value="total" /></el-card>
      </el-col>
      <el-col :span="6">
        <el-card shadow="never">
          <el-statistic title="闭环率" :value="closeRate" :precision="0"><template #suffix>%</template></el-statistic>
        </el-card>
      </el-col>
      <el-col :span="6">
        <el-card shadow="never"><el-statistic title="逾期数（未闭环）" :value="overdueList.length" /></el-card>
      </el-col>
      <el-col :span="6">
        <el-card shadow="never">
          <el-statistic title="平均闭环时长" :value="avgDays" :precision="1"><template #suffix>天</template></el-statistic>
        </el-card>
      </el-col>
    </el-row>

    <el-row :gutter="16" class="block">
      <el-col :span="12">
        <el-card shadow="never">
          <template #header>按部门分布（隐患数 / 闭环率）</template>
          <div
            v-for="d in deptStats" :key="d.name" class="bar-row clickable"
            @click="drill({ resp_dept: d.name })"
          >
            <span class="bar-label">{{ d.name }}</span>
            <el-progress class="bar-main" :percentage="d.rate" :stroke-width="12" />
            <span class="bar-extra">{{ d.total }} 单 / 闭环 {{ d.rate }}%</span>
          </div>
          <el-empty v-if="!deptStats.length" description="暂无数据" :image-size="60" />
        </el-card>
      </el-col>
      <el-col :span="12">
        <el-card shadow="never">
          <template #header>风险等级四色分布</template>
          <div
            v-for="r in riskStats" :key="r.value" class="bar-row clickable"
            @click="drill({ risk_level: r.value })"
          >
            <span class="bar-label">
              <span class="dot" :style="{ background: colorOf('risk_level', r.value) }" />{{ r.label }}
            </span>
            <el-progress
              class="bar-main" :percentage="r.pct" :stroke-width="12"
              :color="colorOf('risk_level', r.value)" :show-text="false"
            />
            <span class="bar-extra">{{ r.count }} 单 / {{ r.pct }}%</span>
          </div>
        </el-card>
      </el-col>
    </el-row>

    <el-row :gutter="16" class="block">
      <el-col :span="8">
        <el-card shadow="never">
          <template #header>按区域分布</template>
          <div
            v-for="a in areaStats" :key="a.name" class="bar-row clickable"
            @click="drill({ area: a.name })"
          >
            <span class="bar-label">{{ a.name }}</span>
            <el-progress class="bar-main" :percentage="a.pct" :stroke-width="12" :show-text="false" />
            <span class="bar-extra">{{ a.count }} 单 / {{ a.pct }}%</span>
          </div>
        </el-card>
      </el-col>
      <el-col :span="8">
        <el-card shadow="never">
          <template #header>按分类分布</template>
          <div
            v-for="c in catStats" :key="c.value" class="bar-row clickable"
            @click="drill({ category: c.value })"
          >
            <span class="bar-label">
              <span class="dot" :style="{ background: colorOf('category', c.value) }" />{{ c.label }}
            </span>
            <el-progress
              class="bar-main" :percentage="c.pct" :stroke-width="12"
              :color="colorOf('category', c.value)" :show-text="false"
            />
            <span class="bar-extra">{{ c.count }} 单 / {{ c.pct }}%</span>
          </div>
        </el-card>
      </el-col>
      <el-col :span="8">
        <el-card shadow="never">
          <template #header>超期天数排行（未闭环）</template>
          <div
            v-for="(o, i) in overdueList.slice(0, 5)" :key="o.id" class="bar-row clickable"
            @click="drill({ overdue: '1' })"
          >
            <span class="bar-label">{{ i + 1 }}. {{ o.title }}</span>
            <el-progress
              class="bar-main" :percentage="o.pct" :stroke-width="12"
              color="var(--el-color-danger)" :show-text="false"
            />
            <span class="bar-extra">超期 {{ o.days }} 天</span>
          </div>
          <el-empty v-if="!overdueList.length" description="暂无逾期隐患" :image-size="60" />
        </el-card>
      </el-col>
    </el-row>

    <el-row class="block">
      <el-col :span="24">
        <el-card shadow="never">
          <template #header>月度趋势（按整改期限月份，点击查看台账）</template>
          <svg viewBox="0 0 640 190" class="trend" @click="drill({})">
            <polyline :points="trendPoints" fill="none" stroke="var(--el-color-primary)" stroke-width="2" />
            <circle
              v-for="(p, i) in trendPts" :key="i" :cx="p.x" :cy="p.y" r="4"
              fill="var(--el-color-primary)"
            />
            <text
              v-for="(p, i) in trendPts" :key="'t' + i" :x="p.x" y="182" text-anchor="middle"
              fill="var(--el-text-color-secondary)" font-size="12"
            >{{ trend[i]?.month }}</text>
            <text
              v-for="(p, i) in trendPts" :key="'c' + i" :x="p.x" :y="p.y - 10" text-anchor="middle"
              fill="var(--el-text-color-primary)" font-size="12"
            >{{ trend[i]?.count }}</text>
          </svg>
        </el-card>
      </el-col>
    </el-row>
  </HsPage>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import { rows, options, deptName, tagType, userName } from '@/proto/data'
import type { Row } from '@/proto/data'
import { useHsStore } from '@/hs'

const router = useRouter()
const store = useHsStore()

const levelOpts = options('hazard', 'level')
const catOpts = options('hazard', 'category')
const riskOrder = ['major_risk', 'larger_risk', 'general_risk', 'low_risk']

const fDept = ref<number | null>(null)
const fLevel = ref('')
const fCat = ref('')

const resetFilters = () => {
  fDept.value = null
  fLevel.value = ''
  fCat.value = ''
}

const scoped = computed<Row[]>(() => {
  const list = rows('hazard')
  if (store.scope('dashboard.view') === 'self' && store.user) {
    const name = store.user.name
    return list.filter(
      (r) => userName(r.reporter) === name || userName(r.resp_user) === name,
    )
  }
  return list
})

const data = computed(() =>
  scoped.value.filter(
    (r) =>
      (!fDept.value || deptName(r.resp_dept) === deptName(fDept.value)) &&
      (!fLevel.value || r.level === fLevel.value) &&
      (!fCat.value || r.category === fCat.value),
  ),
)

const valid = computed(() => data.value.filter((r) => r.status !== 'voided'))
const total = computed(() => valid.value.length)
const closedList = computed(() => valid.value.filter((r) => r.status === 'closed'))
const closeRate = computed(() =>
  total.value ? Math.round((closedList.value.length / total.value) * 100) : 0,
)
const avgDays = computed(() =>
  closedList.value.length
    ? closedList.value.reduce((s, r) => s + 2 + (r.id * 3) % 16, 0) / closedList.value.length
    : 0,
)

const overdueList = computed(() => {
  const list = valid.value
    .filter((r) => r.overdue === true && r.status !== 'closed')
    .map((r) => ({
      id: r.id,
      title: String(r.title || ''),
      days: Math.max(1, Math.ceil((Date.now() - new Date(`${r.deadline}T00:00:00`).getTime()) / 86400000)),
    }))
    .filter((r) => r.days >= 1)
    .sort((a, b) => b.days - a.days)
  const max = list[0]?.days || 1
  return list.map((r) => ({ ...r, pct: Math.round((r.days / max) * 100) }))
})

const colorOf = (field: string, v: unknown) => {
  const t = tagType('hazard', field, v)
  return `var(--el-color-${t || 'primary'})`
}

const deptStats = computed(() => {
  const m = new Map<string, { total: number; closed: number }>()
  for (const r of data.value) {
    const k = deptName(r.resp_dept) || '未分配'
    const e = m.get(k) || { total: 0, closed: 0 }
    e.total++
    if (r.status === 'closed') e.closed++
    m.set(k, e)
  }
  return [...m.entries()]
    .map(([name, v]) => ({ name, total: v.total, rate: Math.round((v.closed / v.total) * 100) }))
    .sort((a, b) => b.total - a.total)
})

const riskStats = computed(() => {
  const t = total.value || 1
  return riskOrder.map((v) => {
    const count = data.value.filter((r) => r.risk_level === v).length
    return { value: v, label: options('hazard', 'risk_level').find((o) => o.value === v)?.label || v, count, pct: Math.round((count / t) * 100) }
  })
})

const areaStats = computed(() => {
  const m = new Map<string, number>()
  for (const r of data.value) {
    const k = String(r.area || '未填写')
    m.set(k, (m.get(k) || 0) + 1)
  }
  const t = total.value || 1
  return [...m.entries()]
    .map(([name, count]) => ({ name, count, pct: Math.round((count / t) * 100) }))
    .sort((a, b) => b.count - a.count)
    .slice(0, 6)
})

const catStats = computed(() => {
  const t = total.value || 1
  return catOpts.map((o) => {
    const count = data.value.filter((r) => r.category === o.value).length
    return { value: o.value, label: o.label, count, pct: Math.round((count / t) * 100) }
  })
})

const trend = computed(() => {
  const m = new Map<string, number>()
  for (const r of data.value) {
    const k = String(r.deadline || '').slice(0, 7)
    if (k) m.set(k, (m.get(k) || 0) + 1)
  }
  return [...m.entries()].sort().map(([month, count]) => ({ month, count }))
})

const trendPts = computed(() => {
  const list = trend.value
  if (!list.length) return []
  const max = Math.max(...list.map((i) => i.count), 1)
  return list.map((it, i) => ({
    x: list.length === 1 ? 320 : 40 + (i * 560) / (list.length - 1),
    y: 150 - (it.count / max) * 110,
  }))
})

const trendPoints = computed(() => trendPts.value.map((p) => `${p.x},${p.y}`).join(' '))

const drill = (q: Record<string, string>) => router.push({ path: '/hazards', query: q })

const onExport = () => ElMessage.success('统计汇总报表已生成并导出')
</script>

<style scoped>
.block { margin-bottom: 16px; }
.bar-row { display: flex; align-items: center; gap: 12px; padding: 6px 0; }
.bar-label { width: 168px; flex-shrink: 0; font-size: 13px; color: var(--el-text-color-primary); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.bar-main { flex: 1; }
.bar-extra { width: 110px; flex-shrink: 0; font-size: 12px; color: var(--el-text-color-secondary); text-align: right; }
.dot { display: inline-block; width: 10px; height: 10px; border-radius: 2px; margin-right: 6px; vertical-align: middle; }
.clickable { cursor: pointer; border-radius: 4px; }
.clickable:hover { background: var(--el-fill-color-light); }
.trend { width: 100%; height: 190px; cursor: pointer; }
</style>
