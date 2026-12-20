<template>
  <HsPage title="排查管理" description="岗位排查任务日历与执行打卡，发现隐患可跳转隐患上报">
    <template #actions>
      <el-button v-can="'task.config'" type="primary" @click="cfgVisible = true">配置清单</el-button>
      <el-button v-can="'task.exec'" @click="openExecFirst">执行打卡</el-button>
    </template>

    <el-row :gutter="16">
      <el-col :span="6">
        <el-card shadow="never">
          <div class="stat-label">本月任务总数</div>
          <el-statistic :value="stats.total" />
        </el-card>
      </el-col>
      <el-col :span="6">
        <el-card shadow="never">
          <div class="stat-label">已完成</div>
          <el-statistic :value="stats.done" />
        </el-card>
      </el-col>
      <el-col :span="6">
        <el-card shadow="never">
          <div class="stat-label">漏检提醒（待执行 / 执行中）</div>
          <el-statistic :value="stats.todo" :value-style="stats.todo > 0 ? { color: 'var(--el-color-danger)' } : {}" />
        </el-card>
      </el-col>
      <el-col :span="6">
        <el-card shadow="never">
          <div class="stat-label">完成率</div>
          <el-progress :percentage="stats.rate" />
        </el-card>
      </el-col>
    </el-row>

    <el-card shadow="never" class="mt">
      <div class="cal-head">
        <el-date-picker v-model="month" type="month" value-format="YYYY-MM" :clearable="false" placeholder="选择月份" />
        <span class="cal-tip">点击任务可查看详情并打卡</span>
      </div>
      <div class="cal-grid">
        <div v-for="w in weekdays" :key="w" class="cal-week">{{ w }}</div>
        <div v-for="(cell, i) in cells" :key="i" class="cal-cell" :class="{ dim: !cell.date }">
          <div class="cal-day">{{ cell.day ?? '' }}</div>
          <div class="cal-tags">
            <el-tag
              v-for="t in cell.tasks"
              :key="t.id"
              size="small"
              :type="tagType('inspection_task', 'status', t.status)"
              class="cal-tag"
              @click="openDetail(t)"
            >{{ t.item }}</el-tag>
          </div>
        </div>
      </div>
    </el-card>

    <el-card shadow="never" class="mt">
      <el-form inline @submit.prevent>
        <el-form-item label="状态">
          <el-select v-model="filters.status" placeholder="全部" clearable style="width: 140px">
            <el-option v-for="o in statusOptions" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="频次">
          <el-select v-model="filters.freq" placeholder="全部" clearable style="width: 140px">
            <el-option v-for="o in freqOptions" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="计划日期">
          <el-date-picker v-model="filters.plan_date" type="date" value-format="YYYY-MM-DD" placeholder="选择日期" />
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="doSearch">查询</el-button>
          <el-button @click="resetSearch">重置</el-button>
        </el-form-item>
      </el-form>
      <HsTable :fetch="fetch" :params="applied" ref="table">
        <el-table-column prop="no" label="任务号" min-width="130">
          <template #default="{ row }">
            <el-link type="primary" @click="openDetail(row)">{{ row.no }}</el-link>
          </template>
        </el-table-column>
        <el-table-column prop="post" label="岗位" min-width="110" />
        <el-table-column prop="item" label="排查项目" min-width="160" />
        <el-table-column label="频次" width="90">
          <template #default="{ row }">
            <el-tag size="small" :type="tagType('inspection_task', 'freq', row.freq)">{{ label('inspection_task', 'freq', row.freq) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="plan_date" label="计划日期" width="110" />
        <el-table-column label="执行人" width="100">
          <template #default="{ row }">{{ userName(row.executor) }}</template>
        </el-table-column>
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag size="small" :type="tagType('inspection_task', 'status', row.status)">{{ label('inspection_task', 'status', row.status) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="150" fixed="right">
          <template #default="{ row }">
            <el-button v-if="row.status !== 'done'" v-can="'task.exec'" link type="primary" @click="openExec(row)">执行打卡</el-button>
            <el-button link @click="openDetail(row)">详情</el-button>
          </template>
        </el-table-column>
      </HsTable>
    </el-card>

    <el-drawer v-model="drawer" title="排查任务详情" size="420px">
      <el-descriptions v-if="detail" :column="1" border>
        <el-descriptions-item label="任务号">{{ detail.no }}</el-descriptions-item>
        <el-descriptions-item label="岗位">{{ detail.post }}</el-descriptions-item>
        <el-descriptions-item label="排查项目">{{ detail.item }}</el-descriptions-item>
        <el-descriptions-item label="频次">{{ label('inspection_task', 'freq', detail.freq) }}</el-descriptions-item>
        <el-descriptions-item label="计划日期">{{ detail.plan_date }}</el-descriptions-item>
        <el-descriptions-item label="执行人">{{ userName(detail.executor) }}</el-descriptions-item>
        <el-descriptions-item label="状态">
          <el-tag size="small" :type="tagType('inspection_task', 'status', detail.status)">{{ label('inspection_task', 'status', detail.status) }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="扫码打卡时间">{{ detail.punch ? fmtDateTime(detail.punch) : '未打卡' }}</el-descriptions-item>
        <el-descriptions-item label="发现隐患">{{ detail.found_hazard ? '是' : '否' }}</el-descriptions-item>
      </el-descriptions>
      <template #footer>
        <el-button v-if="detail && detail.status !== 'done'" v-can="'task.exec'" type="primary" @click="openExec(detail)">执行打卡</el-button>
        <el-button @click="drawer = false">关闭</el-button>
      </template>
    </el-drawer>

    <el-dialog v-model="execVisible" title="执行打卡" width="420px">
      <template v-if="exec">
        <el-descriptions :column="1" border size="small">
          <el-descriptions-item label="任务号">{{ exec.no }}</el-descriptions-item>
          <el-descriptions-item label="排查项目">{{ exec.item }}</el-descriptions-item>
          <el-descriptions-item label="计划日期">{{ exec.plan_date }}</el-descriptions-item>
        </el-descriptions>
        <div class="qr-box">
          <div class="qr-inner">
            <span class="qr-title">设备二维码</span>
            <span class="qr-tip">对准岗位设备二维码完成扫码打卡</span>
          </div>
        </div>
      </template>
      <template #footer>
        <el-button @click="photo"><IconCamera /> 水印拍照</el-button>
        <el-button type="warning" @click="reportHazard">发现隐患上报</el-button>
        <el-button type="primary" @click="punch">扫码打卡完成</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="cfgVisible" title="配置排查清单与频次" width="520px">
      <el-form ref="cfgFormRef" :model="cfgForm" :rules="cfgRules" label-width="120px">
        <el-divider content-position="left">清单信息</el-divider>
        <el-form-item label="岗位" prop="post">
          <el-input v-model="cfgForm.post" placeholder="如：冲压操作工" />
        </el-form-item>
        <el-form-item label="排查项目" prop="item">
          <el-input v-model="cfgForm.item" placeholder="如：冲压机防护装置点检" />
        </el-form-item>
        <el-divider content-position="left">频次与安排</el-divider>
        <el-form-item label="频次" prop="freq">
          <el-select v-model="cfgForm.freq" style="width: 100%">
            <el-option v-for="o in freqOptions" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="计划日期" prop="plan_date">
          <el-date-picker v-model="cfgForm.plan_date" type="date" value-format="YYYY-MM-DD" style="width: 100%" />
        </el-form-item>
        <el-form-item label="执行人" prop="executor">
          <UserPicker v-model="cfgForm.executor" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="cfgVisible = false">取消</el-button>
        <el-button type="primary" @click="saveCfg">保存</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>

<script setup lang="ts">
import { ref, reactive, computed } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import type { FormInstance } from 'element-plus'
import { rows, label, tagType, userName, pageOf, insert, update, options } from '@/proto/data'
import type { Row } from '@/proto/data'
import { useHsStore, fmtDate, fmtDateTime } from '@/hs'

const store = useHsStore()
const router = useRouter()
const table = ref<{ reload: () => void } | null>(null)

const month = ref('2026-01')
const statusOptions = options('inspection_task', 'status')
const freqOptions = options('inspection_task', 'freq')

const myTasks = computed<Row[]>(() => {
  const all = rows('inspection_task')
  if (store.can('task.config')) return all
  const uid = store.user?.user_id
  return all.filter((t) => t.executor === uid)
})

const stats = computed(() => {
  const list = myTasks.value
  const total = list.length
  const done = list.filter((t) => t.status === 'done').length
  const todo = list.filter((t) => t.status !== 'done').length
  const rate = total > 0 ? Math.round((done / total) * 100) : 0
  return { total, done, todo, rate }
})

const weekdays = ['一', '二', '三', '四', '五', '六', '日']
interface Cell { day: number | null; date: string | null; tasks: Row[] }
const tasksByDate = computed<Record<string, Row[]>>(() => {
  const map: Record<string, Row[]> = {}
  for (const t of myTasks.value) {
    const d = String(t.plan_date ?? '')
    if (!d) continue
    if (!map[d]) map[d] = []
    map[d].push(t)
  }
  return map
})
const cells = computed<Cell[]>(() => {
  const parts = month.value.split('-')
  const y = Number(parts[0])
  const mo = Number(parts[1])
  const first = new Date(Date.UTC(y, mo - 1, 1))
  const offset = (first.getUTCDay() + 6) % 7
  const dim = new Date(Date.UTC(y, mo, 0)).getUTCDate()
  const list: Cell[] = []
  for (let i = 0; i < offset; i++) list.push({ day: null, date: null, tasks: [] })
  for (let d = 1; d <= dim; d++) {
    const ds = `${month.value}-${String(d).padStart(2, '0')}`
    list.push({ day: d, date: ds, tasks: tasksByDate.value[ds] ?? [] })
  }
  while (list.length % 7 !== 0) list.push({ day: null, date: null, tasks: [] })
  return list
})

const filters = reactive({ status: '', freq: '', plan_date: '' })
const applied = ref<Record<string, unknown>>({})
const doSearch = () => {
  const q: Record<string, unknown> = {}
  if (filters.status) q.status = filters.status
  if (filters.freq) q.freq = filters.freq
  if (filters.plan_date) q.plan_date = filters.plan_date
  applied.value = q
}
const resetSearch = () => {
  filters.status = ''
  filters.freq = ''
  filters.plan_date = ''
  applied.value = {}
}
const fetch = async (q: Record<string, unknown>) => pageOf(myTasks.value, q)

const drawer = ref(false)
const detail = ref<Row | null>(null)
const openDetail = (t: Row) => {
  detail.value = t
  drawer.value = true
}

const execVisible = ref(false)
const exec = ref<Row | null>(null)
const openExec = (t: Row) => {
  exec.value = t
  drawer.value = false
  execVisible.value = true
}
const openExecFirst = () => {
  const t = myTasks.value.find((x) => x.status === 'todo')
  if (!t) {
    ElMessage.info('暂无待执行任务')
    return
  }
  openExec(t)
}
const photo = () => ElMessage.success('水印照片已上传（含时间与位置水印）')
const punch = () => {
  if (!exec.value) return
  const now = new Date().toISOString().slice(0, 16).replace('T', ' ')
  update('inspection_task', exec.value.id, { status: 'done', punch: now })
  ElMessage.success('打卡成功，任务已完成')
  execVisible.value = false
  table.value?.reload()
}
const reportHazard = () => {
  execVisible.value = false
  ElMessage.info('请在上报页关联本次排查任务')
  router.push('/hazards')
}

const cfgVisible = ref(false)
const cfgFormRef = ref<FormInstance | null>(null)
const cfgForm = reactive({
  post: '',
  item: '',
  freq: 'daily',
  plan_date: fmtDate(new Date().toISOString()),
  executor: store.user?.user_id ?? null,
})
const cfgRules = {
  post: [{ required: true, message: '请输入岗位', trigger: 'blur' }],
  item: [{ required: true, message: '请输入排查项目', trigger: 'blur' }],
  plan_date: [{ required: true, message: '请选择计划日期', trigger: 'change' }],
}
const saveCfg = () => {
  cfgFormRef.value?.validate((ok) => {
    if (!ok) return
    const count = rows('inspection_task').length
    const no = `PC-${new Date().getFullYear()}-${String(2000 + count).padStart(4, '0')}`
    insert('inspection_task', { ...cfgForm, no, status: 'todo', punch: null, found_hazard: false })
    ElMessage.success('排查清单已配置并生成任务')
    cfgVisible.value = false
    table.value?.reload()
  })
}
</script>

<style scoped>
.mt {
  margin-top: 16px;
}
.stat-label {
  font-size: 13px;
  color: var(--el-text-color-secondary);
  margin-bottom: 8px;
}
.cal-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 12px;
}
.cal-tip {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.cal-grid {
  display: grid;
  grid-template-columns: repeat(7, 1fr);
  border-top: 1px solid var(--el-border-color);
  border-left: 1px solid var(--el-border-color);
}
.cal-week {
  text-align: center;
  padding: 6px 0;
  background: var(--el-fill-color-light);
  color: var(--el-text-color-secondary);
  font-size: 13px;
  border-right: 1px solid var(--el-border-color);
  border-bottom: 1px solid var(--el-border-color);
}
.cal-cell {
  min-height: 78px;
  padding: 6px;
  border-right: 1px solid var(--el-border-color);
  border-bottom: 1px solid var(--el-border-color);
}
.cal-cell.dim {
  background: var(--el-fill-color-lighter);
}
.cal-day {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  margin-bottom: 4px;
}
.cal-tags {
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.cal-tag {
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  cursor: pointer;
}
.qr-box {
  margin-top: 16px;
  display: flex;
  justify-content: center;
  padding: 24px 0;
  border: 1px dashed var(--el-border-color);
  background: var(--el-fill-color-lighter);
}
.qr-inner {
  text-align: center;
}
.qr-title {
  display: block;
  font-size: 16px;
  color: var(--el-text-color-primary);
  margin-bottom: 6px;
}
.qr-tip {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>
