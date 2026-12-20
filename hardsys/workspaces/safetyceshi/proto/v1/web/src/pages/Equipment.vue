<script setup lang="ts">
import { reactive, ref, computed } from 'vue'
import type { FormInstance } from 'element-plus'
import { ElMessage } from 'element-plus'
import { rows, pageOf, label, tagType, userName, deptName, options, update } from '@/proto/data'
import type { Row } from '@/proto/data'
import { fmtDate } from '@/hs'

const table = ref<{ reload: () => void } | null>(null)
const todayStr = new Date().toISOString().slice(0, 10)
const todayMs = new Date(todayStr + 'T00:00:00').getTime()
const PAGE_SIZE = 10
const total = ref(0)

const applied = reactive<Record<string, unknown>>({
  keyword: '',
  dept: '',
  is_special: '',
  status: '',
  page: 1,
  page_size: PAGE_SIZE
})

const fetch = async (q: Record<string, unknown>) => {
  const clean: Record<string, unknown> = {}
  for (const [k, v] of Object.entries(q)) {
    if (v !== '' && v !== null && v !== undefined) clean[k] = v
  }
  const res = await pageOf(rows('equipment'), clean)
  total.value = res.total
  return res
}

const deptOptions = computed(() => {
  const opt = options('equipment', 'dept')
  if (opt.length) return opt
  const seen: string[] = []
  for (const r of rows('equipment')) {
    if (typeof r.dept === 'string' && !seen.includes(r.dept)) seen.push(r.dept)
  }
  return seen.map((d) => ({ value: d, label: d, type: '' }))
})
const statusOptions = options('equipment', 'status')
const specialOptions = [
  { value: true, label: '是' },
  { value: false, label: '否' }
]

function search() {
  applied.page = 1
  table.value?.reload()
}
function reset() {
  applied.keyword = ''
  applied.dept = ''
  applied.is_special = ''
  applied.status = ''
  applied.page = 1
  table.value?.reload()
}
function onPage(p: number) {
  applied.page = p
  table.value?.reload()
}

/** 到期状态：已逾期 / 即将到期（7 天内）/ 正常 */
type DueState = 'overdue' | 'soon' | 'ok' | null
function dueState(row: Row): DueState {
  if (row.status === 'idle' || !row.next_maint) return null
  const due = new Date(String(row.next_maint) + 'T00:00:00').getTime()
  if (Number.isNaN(due)) return null
  const diffDays = Math.floor((due - todayMs) / 86400000)
  if (diffDays < 0) return 'overdue'
  if (diffDays <= 7) return 'soon'
  return 'ok'
}
function isOverdue(row: Row) {
  return dueState(row) === 'overdue'
}
function fmtRef(field: 'dept' | 'keeper', v: unknown) {
  if (v === null || v === undefined || v === '') return '—'
  if (typeof v === 'number') return field === 'dept' ? deptName(v) : userName(v)
  return String(v)
}
function nextDate(cycle: string, from: string) {
  const d = new Date(from + 'T00:00:00')
  if (cycle === 'day') d.setDate(d.getDate() + 1)
  else if (cycle === 'week') d.setDate(d.getDate() + 7)
  else d.setMonth(d.getMonth() + 1)
  return d.toISOString().slice(0, 10)
}

const SPECIAL_CHECKS = [
  { title: '日管控（每日）', key: 'day', items: ['运行参数与异响检查', '安全防护装置有效性', '急停装置测试'] },
  { title: '周排查（每周）', key: 'week', items: ['传动与制动机构检查', '电气线路外观检查', '吊钩/钢丝绳等附件检查'] },
  { title: '月调度（每月）', key: 'month', items: ['整机性能测试', '安全阀/限位器校验', '维保记录归档核对'] }
]

/* ---------- 详情抽屉 ---------- */
const detailVisible = ref(false)
const detailRow = ref<Row | null>(null)
const detailChecks = computed(() =>
  detailRow.value?.is_special
    ? SPECIAL_CHECKS
    : [{ title: '日常点检', key: 'day', items: ['设备外观与运行状态检查', '润滑与紧固件检查'] }]
)
function openDetail(row: Row) {
  detailRow.value = row
  detailVisible.value = true
}

/* ---------- 维保登记 ---------- */
const maintFormRef = ref<FormInstance>()
const maintVisible = ref(false)
const maintLocked = ref(false)
const maintForm = reactive({
  equipId: null as number | null,
  date: todayStr,
  content: '',
  keeper: null as number | null
})
const maintRules = {
  equipId: [{ required: true, message: '请选择设备', trigger: 'change' }],
  date: [{ required: true, message: '请选择维保日期', trigger: 'change' }],
  content: [{ required: true, message: '请填写维保内容', trigger: 'blur' }]
}
const equipOptions = computed(() =>
  rows('equipment').map((r) => ({ value: r.id, label: `${r.code} ${r.name}` }))
)
function openMaint(row: Row | null) {
  maintLocked.value = !!row
  maintForm.equipId = row ? row.id : null
  maintForm.date = todayStr
  maintForm.content = ''
  maintForm.keeper = null
  maintVisible.value = true
}
function submitMaint() {
  maintFormRef.value?.validate((ok) => {
    if (!ok || maintForm.equipId === null) return
    const equip = rows('equipment').find((r) => r.id === maintForm.equipId)
    if (!equip) return
    update('equipment', equip.id, {
      last_maint: maintForm.date,
      next_maint: nextDate(equip.maint_cycle, maintForm.date),
      keeper: maintForm.keeper ?? equip.keeper
    })
    ElMessage.success(`设备 ${equip.code} 维保登记已保存`)
    maintVisible.value = false
    table.value?.reload()
  })
}

/* ---------- 维保记录（普通设备） ---------- */
const recordVisible = ref(false)
const recordRow = ref<Row | null>(null)
function openRecord(row: Row) {
  recordRow.value = row
  recordVisible.value = true
}

/* ---------- 日周月检查（仅特种设备） ---------- */
const checkVisible = ref(false)
const checkRow = ref<Row | null>(null)
const checkForm = reactive<Record<string, string[]>>({})
function openCheck(row: Row) {
  checkRow.value = row
  for (const s of SPECIAL_CHECKS) checkForm[s.key] = []
  checkVisible.value = true
}
function submitCheck() {
  if (!checkRow.value) return
  ElMessage.success(`设备 ${checkRow.value.code} 日周月检查记录已提交`)
  checkVisible.value = false
}
</script>

<template>
  <HsPage
    title="设备管理"
    description="维护设备设施台账与维保计划记录；特种设备按日管控/周排查/月调度执行检查，到期自动高亮提醒"
  >
    <template #actions>
      <el-button v-can="'equip.maint'" type="primary" @click="openMaint(null)">维保登记</el-button>
    </template>

    <el-card shadow="never">
      <el-form inline @submit.prevent>
        <el-form-item label="关键词">
          <el-input
            v-model="applied.keyword"
            placeholder="设备编号 / 名称"
            clearable
            style="width: 180px"
            @keyup.enter="search"
            @clear="search"
          />
        </el-form-item>
        <el-form-item label="使用部门">
          <el-select v-model="applied.dept" placeholder="全部" clearable style="width: 140px" @change="search">
            <el-option v-for="o in deptOptions" :key="String(o.value)" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="特种设备">
          <el-select v-model="applied.is_special" placeholder="全部" clearable style="width: 110px" @change="search">
            <el-option v-for="o in specialOptions" :key="String(o.value)" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="状态">
          <el-select v-model="applied.status" placeholder="全部" clearable style="width: 130px" @change="search">
            <el-option v-for="o in statusOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="search">查询</el-button>
          <el-button @click="reset">重置</el-button>
        </el-form-item>
      </el-form>

      <HsTable :fetch="fetch" :params="applied" ref="table">
        <el-table-column prop="code" label="设备编号" width="110" />
        <el-table-column prop="name" label="设备名称" min-width="140">
          <template #default="{ row }">
            <el-link type="primary" :underline="false" @click="openDetail(row)">{{ row.name }}</el-link>
          </template>
        </el-table-column>
        <el-table-column label="使用部门" width="110">
          <template #default="{ row }">{{ fmtRef('dept', row.dept) }}</template>
        </el-table-column>
        <el-table-column label="特种设备" width="90" align="center">
          <template #default="{ row }">
            <el-tag :type="row.is_special ? 'danger' : 'info'" size="small">
              {{ row.is_special ? '特种' : '普通' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="维保周期" width="80" align="center">
          <template #default="{ row }">
            <el-tag :type="tagType('equipment', 'maint_cycle', row.maint_cycle)" size="small" effect="plain">
              {{ label('equipment', 'maint_cycle', row.maint_cycle) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="上次维保" width="110">
          <template #default="{ row }">{{ fmtDate(row.last_maint) }}</template>
        </el-table-column>
        <el-table-column label="下次维保" min-width="170">
          <template #default="{ row }">
            <span>{{ fmtDate(row.next_maint) }}</span>
            <el-tag v-if="dueState(row) === 'overdue'" type="danger" size="small" style="margin-left: 6px">已逾期</el-tag>
            <el-tag v-else-if="dueState(row) === 'soon'" type="warning" size="small" style="margin-left: 6px">即将到期</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="90" align="center">
          <template #default="{ row }">
            <el-tag :type="tagType('equipment', 'status', row.status)" size="small">
              {{ label('equipment', 'status', row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="170" fixed="right">
          <template #default="{ row }">
            <div class="op-row">
              <el-button v-can="'equip.maint'" type="primary" text @click="openMaint(row)">维保登记</el-button>
              <el-button v-if="row.is_special" v-can="'equip.maint'" text @click="openCheck(row)">日周月检查</el-button>
              <el-button v-else text @click="openRecord(row)">维保记录</el-button>
            </div>
          </template>
        </el-table-column>
      </HsTable>

      <div class="table-footer">
        <el-pagination
          background
          layout="total, prev, pager, next"
          :total="total"
          :page-size="PAGE_SIZE"
          :current-page="Number(applied.page) || 1"
          @current-change="onPage"
        />
      </div>
    </el-card>

    <!-- 设备详情抽屉 -->
    <el-drawer v-model="detailVisible" title="设备详情" size="480px">
      <template v-if="detailRow">
        <el-alert
          v-if="dueState(detailRow) === 'overdue'"
          type="warning"
          show-icon
          :closable="false"
          title="该设备维保已逾期，请尽快安排维保"
          style="margin-bottom: 16px"
        />
        <el-alert
          v-else-if="dueState(detailRow) === 'soon'"
          type="info"
          show-icon
          :closable="false"
          title="该设备维保即将到期（7 日内），请提前安排"
          style="margin-bottom: 16px"
        />
        <el-descriptions :column="1" border>
          <el-descriptions-item label="设备编号">{{ detailRow.code }}</el-descriptions-item>
          <el-descriptions-item label="设备名称">{{ detailRow.name }}</el-descriptions-item>
          <el-descriptions-item label="使用部门">{{ fmtRef('dept', detailRow.dept) }}</el-descriptions-item>
          <el-descriptions-item label="特种设备">{{ detailRow.is_special ? '特种' : '普通' }}</el-descriptions-item>
          <el-descriptions-item label="维保周期">{{ label('equipment', 'maint_cycle', detailRow.maint_cycle) }}</el-descriptions-item>
          <el-descriptions-item label="上次维保">{{ fmtDate(detailRow.last_maint) }}</el-descriptions-item>
          <el-descriptions-item label="下次维保">
            <span>{{ fmtDate(detailRow.next_maint) }}</span>
            <el-tag v-if="dueState(detailRow) === 'overdue'" type="danger" size="small" style="margin-left: 6px">已逾期</el-tag>
            <el-tag v-else-if="dueState(detailRow) === 'soon'" type="warning" size="small" style="margin-left: 6px">即将到期</el-tag>
          </el-descriptions-item>
          <el-descriptions-item label="保管人">{{ fmtRef('keeper', detailRow.keeper) }}</el-descriptions-item>
          <el-descriptions-item label="状态">{{ label('equipment', 'status', detailRow.status) }}</el-descriptions-item>
        </el-descriptions>
        <el-divider content-position="left">检查项</el-divider>
        <div v-for="s in detailChecks" :key="s.key" style="margin-bottom: 12px">
          <div style="font-weight: 600; margin-bottom: 4px">{{ s.title }}</div>
          <ul style="margin: 0; padding-left: 20px">
            <li v-for="it in s.items" :key="it" style="color: var(--el-text-color-regular)">{{ it }}</li>
          </ul>
        </div>
      </template>
    </el-drawer>

    <!-- 维保记录对话框（普通设备） -->
    <el-dialog
      v-model="recordVisible"
      :title="`维保记录 - ${recordRow?.code ?? ''} ${recordRow?.name ?? ''}`"
      width="480px"
    >
      <el-descriptions v-if="recordRow" :column="1" border>
        <el-descriptions-item label="维保周期">{{ label('equipment', 'maint_cycle', recordRow.maint_cycle) }}</el-descriptions-item>
        <el-descriptions-item label="上次维保">{{ fmtDate(recordRow.last_maint) }}</el-descriptions-item>
        <el-descriptions-item label="下次维保">{{ fmtDate(recordRow.next_maint) }}</el-descriptions-item>
        <el-descriptions-item label="保管人">{{ fmtRef('keeper', recordRow.keeper) }}</el-descriptions-item>
        <el-descriptions-item label="状态">{{ label('equipment', 'status', recordRow.status) }}</el-descriptions-item>
      </el-descriptions>
      <div style="margin-top: 12px; color: var(--el-text-color-secondary); font-size: 13px">
        完整维保历史可在统计报表中导出查看；如需补录本次维保，请点击「维保登记」。
      </div>
      <template #footer>
        <el-button @click="recordVisible = false">关闭</el-button>
        <el-button v-can="'equip.maint'" type="primary" @click="recordVisible = false; openMaint(recordRow)">维保登记</el-button>
      </template>
    </el-dialog>

    <!-- 维保登记对话框 -->
    <el-dialog v-model="maintVisible" title="维保登记" width="520px" destroy-on-close>
      <el-form ref="maintFormRef" :model="maintForm" :rules="maintRules" label-width="120px">
        <el-form-item label="设备" prop="equipId">
          <el-select v-model="maintForm.equipId" placeholder="请选择设备" :disabled="maintLocked" style="width: 100%">
            <el-option v-for="o in equipOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="维保日期" prop="date">
          <el-date-picker v-model="maintForm.date" type="date" value-format="YYYY-MM-DD" style="width: 100%" />
        </el-form-item>
        <el-form-item label="维保内容" prop="content">
          <el-input v-model="maintForm.content" type="textarea" :rows="3" placeholder="填写本次维保执行内容与结论" />
        </el-form-item>
        <el-form-item label="维保人">
          <UserPicker v-model="maintForm.keeper" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="maintVisible = false">取消</el-button>
        <el-button type="primary" @click="submitMaint">提交登记</el-button>
      </template>
    </el-dialog>

    <!-- 日周月检查对话框（仅特种设备） -->
    <el-dialog
      v-model="checkVisible"
      :title="`日周月检查 - ${checkRow?.code ?? ''} ${checkRow?.name ?? ''}`"
      width="640px"
      destroy-on-close
    >
      <el-alert
        v-if="checkRow && dueState(checkRow) === 'overdue'"
        type="warning"
        show-icon
        :closable="false"
        title="该设备维保已逾期，请结合本次检查确认整改安排"
        style="margin-bottom: 8px"
      />
      <div v-for="s in SPECIAL_CHECKS" :key="s.key">
        <el-divider content-position="left">{{ s.title }}</el-divider>
        <el-checkbox-group v-model="checkForm[s.key]">
          <el-checkbox v-for="it in s.items" :key="it" :value="it">{{ it }}</el-checkbox>
        </el-checkbox-group>
      </div>
      <template #footer>
        <el-button @click="checkVisible = false">取消</el-button>
        <el-button type="primary" @click="submitCheck">提交检查</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>

<style scoped>
.op-row {
  display: flex;
  align-items: center;
  gap: 8px;
  white-space: nowrap;
}
.op-row .el-button + .el-button {
  margin-left: 0;
}
.table-footer {
  display: flex;
  justify-content: flex-end;
  padding-top: 12px;
}
</style>
