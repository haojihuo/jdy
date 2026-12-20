<template>
  <HsPage title="作业票管理" description="动火/高处/受限空间三类作业票的申请与审批列表。">
    <template #actions>
      <el-button v-can="'workticket.apply'" type="primary" @click="openApply">
        <IconPlus style="margin-right:6px" />申请作业票
      </el-button>
      <el-button @click="openColumns">
        <IconSetting style="margin-right:6px" />列表设置
      </el-button>
    </template>

    <el-form inline class="filter-bar" @submit.prevent>
      <el-form-item label="作业类型">
        <el-select v-model="filters.type" placeholder="全部类型" clearable style="width:160px">
          <el-option v-for="o in typeOptions" :key="o.value" :label="o.label" :value="o.value" />
        </el-select>
      </el-form-item>
      <el-form-item label="状态">
        <el-select v-model="filters.status" placeholder="全部状态" clearable style="width:160px">
          <el-option v-for="o in statusOptions" :key="o.value" :label="o.label" :value="o.value" />
        </el-select>
      </el-form-item>
      <el-form-item label="申请部门">
        <el-select v-model="filters.dept" placeholder="全部部门" clearable style="width:180px">
          <el-option v-for="d in deptNames" :key="d" :label="d" :value="d" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-button type="primary" @click="applyFilters">查询</el-button>
        <el-button @click="resetFilters">重置</el-button>
      </el-form-item>
    </el-form>

    <HsTable ref="tableRef" :fetch="fetch" :params="applied">
      <el-table-column v-if="show('no')" prop="no" label="票号" min-width="140">
        <template #default="{ row }">
          <el-link type="primary" @click="openDetail(row)">{{ row.no }}</el-link>
        </template>
      </el-table-column>
      <el-table-column v-if="show('type')" label="作业类型" width="110">
        <template #default="{ row }">
          <el-tag :type="typeMeta(row.type).type" :effect="typeMeta(row.type).effect">
            {{ label('workticket', 'type', row.type) }}
          </el-tag>
        </template>
      </el-table-column>
      <el-table-column v-if="show('location')" prop="location" label="作业地点" min-width="170" show-overflow-tooltip />
      <el-table-column v-if="show('applicant')" label="申请人" width="100">
        <template #default="{ row }">{{ personName(row.applicant) }}</template>
      </el-table-column>
      <el-table-column v-if="show('plan_start')" label="计划开始" width="150">
        <template #default="{ row }">{{ fmtDateTime(row.plan_start) }}</template>
      </el-table-column>
      <el-table-column v-if="show('plan_end')" label="计划结束" width="150">
        <template #default="{ row }">{{ fmtDateTime(row.plan_end) }}</template>
      </el-table-column>
      <el-table-column v-if="show('approver')" label="审批人" width="100">
        <template #default="{ row }">{{ personName(row.approver) }}</template>
      </el-table-column>
      <el-table-column v-if="show('status')" label="状态" width="100">
        <template #default="{ row }">
          <el-tag :type="statusMeta(row.status).type" :effect="statusMeta(row.status).effect">
            {{ label('workticket', 'status', row.status) }}
          </el-tag>
        </template>
      </el-table-column>
      <el-table-column label="操作" width="110" fixed="right">
        <template #default="{ row }">
          <el-button
            v-if="row.status === 'approving'"
            v-can="'workticket.approve'"
            type="primary"
            link
            @click="openApprove(row)"
          >审批</el-button>
          <el-button v-if="row.status === 'approving' && !store.can('workticket.approve')" link type="primary" @click="openDetail(row)">详情</el-button>
          <el-button v-if="row.status !== 'approving'" link type="primary" @click="openDetail(row)">详情</el-button>
        </template>
      </el-table-column>
    </HsTable>

    <el-drawer v-model="detailVisible" title="作业票详情" size="460px">
      <el-descriptions v-if="current" :column="1" border>
        <el-descriptions-item label="票号">{{ current.no }}</el-descriptions-item>
        <el-descriptions-item label="作业类型">
          <el-tag :type="typeMeta(current.type).type" :effect="typeMeta(current.type).effect">
            {{ label('workticket', 'type', current.type) }}
          </el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="作业地点">{{ current.location }}</el-descriptions-item>
        <el-descriptions-item label="申请人">{{ personName(current.applicant) }}</el-descriptions-item>
        <el-descriptions-item label="申请部门">{{ current.dept }}</el-descriptions-item>
        <el-descriptions-item label="计划起止">{{ fmtDateTime(current.plan_start) }} ~ {{ fmtDateTime(current.plan_end) }}</el-descriptions-item>
        <el-descriptions-item label="审批人">{{ personName(current.approver) }}</el-descriptions-item>
        <el-descriptions-item label="状态">
          <el-tag :type="statusMeta(current.status).type" :effect="statusMeta(current.status).effect">
            {{ label('workticket', 'status', current.status) }}
          </el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="安全措施">{{ current.measures || '—' }}</el-descriptions-item>
        <el-descriptions-item label="附件">
          <template v-if="fileNames(current.attachments).length">
            <el-tag v-for="f in fileNames(current.attachments)" :key="f" class="file-tag" type="info">{{ f }}</el-tag>
          </template>
          <span v-else>—</span>
        </el-descriptions-item>
        <el-descriptions-item v-if="current.opinion" label="审批意见">{{ current.opinion }}</el-descriptions-item>
      </el-descriptions>
    </el-drawer>

    <el-dialog v-model="applyVisible" title="申请作业票" width="560px" destroy-on-close>
      <el-form ref="applyFormRef" :model="applyForm" :rules="applyRules" label-width="120px">
        <el-form-item label="作业类型" prop="type">
          <el-select v-model="applyForm.type" placeholder="请选择作业类型" style="width:100%">
            <el-option v-for="o in typeOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="作业地点" prop="location">
          <el-input v-model="applyForm.location" placeholder="如：一号厂房·管廊焊接点" />
        </el-form-item>
        <el-form-item label="计划时间" prop="range">
          <el-date-picker
            v-model="applyForm.range"
            type="datetimerange"
            start-placeholder="计划开始"
            end-placeholder="计划结束"
            value-format="YYYY-MM-DD HH:mm"
            style="width:100%"
          />
        </el-form-item>
        <el-form-item label="安全措施" prop="measures">
          <el-input v-model="applyForm.measures" type="textarea" :rows="3" placeholder="请填写作业前需落实的安全措施" />
        </el-form-item>
        <el-form-item label="附件">
          <el-upload v-model:file-list="applyForm.files" :auto-upload="false" multiple>
            <el-button><IconPlus style="margin-right:6px" />添加附件</el-button>
          </el-upload>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="applyVisible = false">取消</el-button>
        <el-button type="primary" @click="submitApply">提交申请</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="approveVisible" title="作业票审批" width="480px" destroy-on-close>
      <el-descriptions v-if="current" :column="1" border size="small" style="margin-bottom:16px">
        <el-descriptions-item label="票号">{{ current.no }}</el-descriptions-item>
        <el-descriptions-item label="作业类型">{{ label('workticket', 'type', current.type) }}</el-descriptions-item>
        <el-descriptions-item label="申请人">{{ personName(current.applicant) }}</el-descriptions-item>
        <el-descriptions-item label="作业地点">{{ current.location }}</el-descriptions-item>
      </el-descriptions>
      <el-form label-width="120px">
        <el-form-item label="审批结论">
          <el-radio-group v-model="approveForm.verdict">
            <el-radio value="approved">批准</el-radio>
            <el-radio value="rejected">驳回</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="审批意见" required>
          <el-input v-model="approveForm.opinion" type="textarea" :rows="3" placeholder="请填写审批意见" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="approveVisible = false">取消</el-button>
        <el-button type="primary" @click="submitApprove">确认</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="columnsVisible" title="列表设置" width="420px">
      <el-checkbox-group v-model="selectedColumns">
        <el-checkbox v-for="c in columnDefs" :key="c.key" :value="c.key" :disabled="c.fixed">{{ c.label }}</el-checkbox>
      </el-checkbox-group>
      <template #footer>
        <el-button @click="resetColumns">重置</el-button>
        <el-button type="primary" @click="saveColumns">保存</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>

<script setup lang="ts">
import { ref, reactive } from 'vue'
import { ElMessage } from 'element-plus'
import {
  rows, pageOf, options, label, userName, insert, update
} from '@/proto/data'
import { useHsStore, fmtDateTime } from '@/hs'

interface WtRow {
  id: number
  no: string
  type: string
  location: string
  applicant: string | number
  dept: string
  plan_start: string
  plan_end: string
  status: string
  approver?: string | number
  measures?: string
  attachments?: unknown
  opinion?: string
  [key: string]: unknown
}

interface TagMeta { type: 'primary' | 'success' | 'info' | 'warning' | 'danger'; effect?: 'light' | 'dark' | 'plain' }

const store = useHsStore()

const typeOptions = options('workticket', 'type') as { value: string; label: string }[]
const statusOptions = options('workticket', 'status') as { value: string; label: string }[]

const allRows = () => rows('workticket') as WtRow[]
const deptNames = Array.from(new Set(allRows().map(r => r.dept))).filter(Boolean)

// 姓名：示例数据中申请人/审批人为姓名字符串，也可能是用户 id，两种都兼容，避免整列留空
const personName = (v: string | number | undefined): string => {
  if (v === undefined || v === null || v === '') return '—'
  if (typeof v === 'number') return userName(v) || '—'
  return String(v)
}

const currentUserName = (): string => {
  const u = store.user as unknown as { name?: string; id?: number } | null
  if (!u) return '当前用户'
  return u.name ?? (u.id ? (userName(u.id) || '当前用户') : '当前用户')
}

// 状态语义配色：待提交灰 / 待审批橙 / 已批准蓝 / 作业中深蓝 / 已完工绿 / 已驳回红
const statusMetaMap: Record<string, TagMeta> = {
  draft: { type: 'info' },
  approving: { type: 'warning' },
  approved: { type: 'primary' },
  working: { type: 'primary', effect: 'dark' },
  finished: { type: 'success' },
  rejected: { type: 'danger' }
}
const statusMeta = (s: string): TagMeta => statusMetaMap[s] ?? { type: 'info' }

// 类型配色：动火红 / 高处橙 / 受限空间红描边（plain），仅用 Element Plus 预设语义色
const typeMetaMap: Record<string, TagMeta> = {
  hot_work: { type: 'danger' },
  work_height: { type: 'warning' },
  confined_space: { type: 'danger', effect: 'plain' }
}
const typeMeta = (t: string): TagMeta => typeMetaMap[t] ?? { type: 'info' }

const filters = reactive({ type: '', status: '', dept: '' })
const applied = ref<Record<string, unknown>>({ ...filters })

const fetch = (q: Record<string, unknown>) => {
  let list = allRows()
  if (q.type) list = list.filter(r => r.type === q.type)
  if (q.status) list = list.filter(r => r.status === q.status)
  if (q.dept) list = list.filter(r => r.dept === q.dept)
  return Promise.resolve(pageOf(list, q))
}

const tableRef = ref<{ reload: () => void } | null>(null)

const applyFilters = () => {
  applied.value = { ...filters }
}
const resetFilters = () => {
  filters.type = ''
  filters.status = ''
  filters.dept = ''
  applyFilters()
}

const detailVisible = ref(false)
const current = ref<WtRow | null>(null)
const openDetail = (row: WtRow) => {
  current.value = row
  detailVisible.value = true
}

const fileNames = (val: unknown): string[] => {
  if (!val) return []
  if (Array.isArray(val)) return val.map(v => (typeof v === 'string' ? v : String((v as Record<string, unknown>).name ?? ''))).filter(Boolean)
  return String(val).split(/[,;，；]/).map(s => s.trim()).filter(Boolean)
}

const applyVisible = ref(false)
const applyFormRef = ref()
const applyForm = reactive({
  type: '',
  location: '',
  range: [] as string[],
  measures: '',
  files: [] as { name: string }[]
})
const applyRules = {
  type: [{ required: true, message: '请选择作业类型', trigger: 'change' }],
  location: [{ required: true, message: '请填写作业地点', trigger: 'blur' }],
  range: [{ required: true, message: '请选择计划起止时间', trigger: 'change' }],
  measures: [{ required: true, message: '请填写安全措施', trigger: 'blur' }]
}

const noPrefix: Record<string, string> = { hot_work: 'DHZ', work_height: 'GCZ', confined_space: 'SXK' }

const openApply = () => {
  applyForm.type = ''
  applyForm.location = ''
  applyForm.range = []
  applyForm.measures = ''
  applyForm.files = []
  applyVisible.value = true
}

const submitApply = () => {
  applyFormRef.value?.validate((valid: boolean) => {
    if (!valid) return
    const [start, end] = applyForm.range
    const year = String(start).slice(0, 4)
    const seq = allRows().filter(r => r.type === applyForm.type).length + 1
    const no = `${noPrefix[applyForm.type] ?? 'ZYP'}-${year}-${String(seq).padStart(3, '0')}`
    insert('workticket', {
      no,
      type: applyForm.type,
      applicant: currentUserName(),
      dept: deptNames[0] ?? '',
      location: applyForm.location,
      plan_start: start,
      plan_end: end,
      status: 'approving',
      measures: applyForm.measures,
      attachments: applyForm.files.map(f => f.name).join(',')
    })
    applyVisible.value = false
    ElMessage.success(`作业票 ${no} 已提交，等待审批`)
    tableRef.value?.reload()
  })
}

const approveVisible = ref(false)
const approveForm = reactive({ verdict: 'approved', opinion: '' })

const openApprove = (row: WtRow) => {
  current.value = row
  approveForm.verdict = 'approved'
  approveForm.opinion = ''
  approveVisible.value = true
}

const submitApprove = () => {
  if (!current.value) return
  if (!approveForm.opinion.trim()) {
    ElMessage.warning('请填写审批意见')
    return
  }
  const approved = approveForm.verdict === 'approved'
  const target = current.value
  update('workticket', target.id, {
    status: approveForm.verdict,
    approver: currentUserName(),
    opinion: approveForm.opinion
  })
  approveVisible.value = false
  ElMessage.success(approved ? `作业票 ${target.no} 已批准` : `作业票 ${target.no} 已驳回`)
  tableRef.value?.reload()
}

// 列表设置：自定义可见列
const columnDefs = [
  { key: 'no', label: '票号', fixed: true },
  { key: 'type', label: '作业类型', fixed: false },
  { key: 'location', label: '作业地点', fixed: false },
  { key: 'applicant', label: '申请人', fixed: false },
  { key: 'plan_start', label: '计划开始', fixed: false },
  { key: 'plan_end', label: '计划结束', fixed: false },
  { key: 'approver', label: '审批人', fixed: false },
  { key: 'status', label: '状态', fixed: false }
]
const allKeys = columnDefs.map(c => c.key)
const selectedColumns = ref<string[]>([...allKeys])
const columnsVisible = ref(false)
const show = (key: string) => selectedColumns.value.includes(key)
const openColumns = () => {
  columnsVisible.value = true
}
const resetColumns = () => {
  selectedColumns.value = [...allKeys]
}
const saveColumns = () => {
  if (!selectedColumns.value.length) {
    ElMessage.warning('至少保留一列')
    return
  }
  columnsVisible.value = false
  ElMessage.success('列表设置已保存')
}
</script>

<style scoped>
.filter-bar {
  margin-bottom: 4px;
}
.file-tag {
  margin-right: 8px;
}
</style>
