<template>
  <HsPage title="责任制与考核" description="维护全员安全生产责任制台账与奖惩记录，公示状态同步移动端可查">
    <template #actions>
      <el-button v-can="'report.export'" @click="exportList">导出台账</el-button>
    </template>

    <el-card shadow="never">
      <el-form inline @submit.prevent>
        <el-form-item label="部门">
          <el-select v-model="filterForm.dept" placeholder="全部部门" clearable style="width: 200px">
            <el-option v-for="d in deptList" :key="d.id" :label="d.name" :value="d.id" />
          </el-select>
        </el-form-item>
        <el-form-item label="公示状态">
          <el-select v-model="filterForm.status" placeholder="全部状态" clearable style="width: 160px">
            <el-option v-for="o in statusOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="applyFilters">查询</el-button>
          <el-button @click="resetFilters">重置</el-button>
        </el-form-item>
      </el-form>

      <HsTable ref="table" :fetch="fetch" :params="applied">
        <el-table-column label="岗位" min-width="140">
          <template #default="{ row }">
            <el-link type="primary" :underline="false" @click="openDetail(row)">{{ row.post }}</el-link>
          </template>
        </el-table-column>
        <el-table-column label="责任人" width="110">
          <template #default="{ row }">{{ userName(row.person) }}</template>
        </el-table-column>
        <el-table-column label="部门" width="140">
          <template #default="{ row }">{{ deptName(row.dept) }}</template>
        </el-table-column>
        <el-table-column prop="standard" label="考核标准" min-width="180" show-overflow-tooltip />
        <el-table-column label="考核得分" width="100" align="center">
          <template #default="{ row }">
            <span :style="{ color: row.score >= 90 ? 'var(--el-color-success)' : 'var(--el-color-warning)', fontWeight: 600 }">{{ row.score }}</span>
          </template>
        </el-table-column>
        <el-table-column prop="reward" label="奖惩记录" min-width="160" show-overflow-tooltip />
        <el-table-column label="公示状态" width="110" align="center">
          <template #default="{ row }">
            <el-tag :type="tagType('duty', 'status', row.status)">{{ label('duty', 'status', row.status) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="200" fixed="right">
          <template #default="{ row }">
            <el-button v-can="'duty.mgmt'" type="primary" link @click="openEdit(row)">维护责任制</el-button>
            <el-button v-can="'duty.mgmt'" link @click="openScore(row)">录入考核</el-button>
            <el-button v-can="'audit.view'" link @click="openDetail(row)">查看</el-button>
          </template>
        </el-table-column>
      </HsTable>
    </el-card>

    <el-drawer v-model="detailVisible" title="责任制详情" size="480px">
      <template v-if="current">
        <el-descriptions :column="1" border>
          <el-descriptions-item label="岗位">{{ current.post }}</el-descriptions-item>
          <el-descriptions-item label="责任人">{{ userName(current.person) }}</el-descriptions-item>
          <el-descriptions-item label="部门">{{ deptName(current.dept) }}</el-descriptions-item>
          <el-descriptions-item label="安全职责摘要">{{ current.duty_text || '-' }}</el-descriptions-item>
          <el-descriptions-item label="考核标准">{{ current.standard || '-' }}</el-descriptions-item>
          <el-descriptions-item label="考核得分">{{ current.score }}</el-descriptions-item>
          <el-descriptions-item label="奖惩记录">{{ current.reward || '-' }}</el-descriptions-item>
          <el-descriptions-item label="公示状态">
            <el-tag :type="tagType('duty', 'status', current.status)">{{ label('duty', 'status', current.status) }}</el-tag>
          </el-descriptions-item>
        </el-descriptions>
        <el-alert style="margin-top: 16px" type="info" :closable="false"
          title="公示状态记录已同步移动端，员工可在手机端查看本岗位安全职责与考核结果。" />
      </template>
    </el-drawer>

    <el-dialog v-model="editVisible" title="维护责任制" width="560px">
      <el-form ref="editFormRef" :model="editForm" :rules="editRules" label-width="120px">
        <el-form-item label="岗位" prop="post">
          <el-input v-model="editForm.post" placeholder="请输入岗位名称" />
        </el-form-item>
        <el-form-item label="责任人" prop="person">
          <UserPicker v-model="editForm.person" />
        </el-form-item>
        <el-form-item label="部门" prop="dept">
          <DeptPicker v-model="editForm.dept" />
        </el-form-item>
        <el-form-item label="安全职责摘要" prop="duty_text">
          <el-input v-model="editForm.duty_text" type="textarea" :rows="3" placeholder="请输入安全职责摘要" />
        </el-form-item>
        <el-form-item label="考核标准" prop="standard">
          <el-input v-model="editForm.standard" type="textarea" :rows="2" placeholder="如：季度专项排查≥4次" />
        </el-form-item>
        <el-form-item label="公示状态" prop="status">
          <el-radio-group v-model="editForm.status">
            <el-radio v-for="o in statusOptions" :key="o.value" :value="o.value">{{ o.label }}</el-radio>
          </el-radio-group>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="editVisible = false">取消</el-button>
        <el-button type="primary" @click="submitEdit">保存</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="scoreVisible" title="录入考核" width="480px">
      <el-form ref="scoreFormRef" :model="scoreForm" :rules="scoreRules" label-width="120px">
        <el-form-item label="责任人">
          <el-text>{{ current ? userName(current.person) : '-' }}（{{ current ? current.post : '' }}）</el-text>
        </el-form-item>
        <el-form-item label="考核得分" prop="score">
          <el-input-number v-model="scoreForm.score" :min="0" :max="100" />
        </el-form-item>
        <el-form-item label="奖惩记录" prop="reward">
          <el-input v-model="scoreForm.reward" type="textarea" :rows="2" placeholder="如：季度奖励500元，无则填 -" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="scoreVisible = false">取消</el-button>
        <el-button type="primary" @click="submitScore">提交考核</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>

<script setup lang="ts">
import { ref, reactive } from 'vue'
import { ElMessage, type FormInstance, type FormRules } from 'element-plus'
import {
  rows, pageOf, options, label, tagType, userName, deptName, update, depts,
  type Row,
} from '@/proto/data'

const deptList: { id: number; name: string }[] = []
function walk(list: { id: number; name: string; children?: unknown[] }[]) {
  for (const d of list) {
    deptList.push({ id: d.id, name: d.name })
    if (d.children) walk(d.children as { id: number; name: string; children?: unknown[] }[])
  }
}
walk(depts)

const statusOptions = options('duty', 'status')

const filterForm = reactive<{ dept: number | null; status: string }>({ dept: null, status: '' })
const applied = ref<Record<string, unknown>>({})

const fetch = async (q: Record<string, unknown>) => pageOf(rows('duty'), q)

const table = ref<{ reload: () => void } | null>(null)

function applyFilters() {
  const q: Record<string, unknown> = {}
  if (filterForm.dept != null) q.dept = filterForm.dept
  if (filterForm.status) q.status = filterForm.status
  applied.value = q
}

function resetFilters() {
  filterForm.dept = null
  filterForm.status = ''
  applyFilters()
}

applyFilters()

const current = ref<Row | null>(null)
const detailVisible = ref(false)

function openDetail(row: Row) {
  current.value = row
  detailVisible.value = true
}

const editVisible = ref(false)
const editFormRef = ref<FormInstance | null>(null)
const editForm = reactive<{ id: number | null; post: string; person: number | null; dept: number | null; duty_text: string; standard: string; status: string }>({
  id: null, post: '', person: null, dept: null, duty_text: '', standard: '', status: 'public',
})

const editRules: FormRules = {
  post: [{ required: true, message: '请输入岗位名称', trigger: 'blur' }],
  person: [{ required: true, message: '请选择责任人', trigger: 'change' }],
  dept: [{ required: true, message: '请选择部门', trigger: 'change' }],
  standard: [{ required: true, message: '请输入考核标准', trigger: 'blur' }],
  status: [{ required: true, message: '请选择公示状态', trigger: 'change' }],
}

function openEdit(row: Row) {
  editForm.id = row.id
  editForm.post = row.post
  editForm.person = row.person ?? null
  editForm.dept = row.dept ?? null
  editForm.duty_text = row.duty_text ?? ''
  editForm.standard = row.standard ?? ''
  editForm.status = row.status ?? 'public'
  editVisible.value = true
}

async function submitEdit() {
  if (!editFormRef.value) return
  await editFormRef.value.validate()
  if (editForm.id == null) return
  update('duty', editForm.id, {
    post: editForm.post,
    person: editForm.person,
    dept: editForm.dept,
    duty_text: editForm.duty_text,
    standard: editForm.standard,
    status: editForm.status,
  })
  ElMessage.success('责任制已维护并更新公示状态')
  editVisible.value = false
  table.value?.reload()
}

const scoreVisible = ref(false)
const scoreFormRef = ref<FormInstance | null>(null)
const scoreForm = reactive<{ score: number; reward: string }>({ score: 90, reward: '' })

const scoreRules: FormRules = {
  score: [{ required: true, message: '请输入考核得分', trigger: 'change' }],
  reward: [{ required: true, message: '请填写奖惩记录，无则填 -', trigger: 'blur' }],
}

function openScore(row: Row) {
  current.value = row
  scoreForm.score = row.score ?? 90
  scoreForm.reward = row.reward ?? ''
  scoreVisible.value = true
}

async function submitScore() {
  if (!scoreFormRef.value) return
  await scoreFormRef.value.validate()
  if (!current.value) return
  update('duty', current.value.id, { score: scoreForm.score, reward: scoreForm.reward })
  ElMessage.success(`已录入考核得分 ${scoreForm.score} 分`)
  scoreVisible.value = false
  table.value?.reload()
}

function exportList() {
  ElMessage.success('责任制台账导出任务已生成，可在统计报表-导出记录中下载')
}
</script>
