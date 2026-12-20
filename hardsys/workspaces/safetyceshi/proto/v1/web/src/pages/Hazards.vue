<script setup lang="ts">
import { reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import type { FormInstance, FormRules } from 'element-plus'
import type { Row } from '@/proto/data'
import { rows, pageOf, insert, update, options, label, tagType, userName, deptName } from '@/proto/data'
import { useHsStore } from '@/hs'

const store = useHsStore()
const table = ref<{ reload: () => void } | null>(null)

const fetch = (q: Record<string, unknown>) => pageOf(rows('hazard'), q)

const statusOpts = options('hazard', 'status')
const levelOpts = options('hazard', 'level')
const sourceOpts = options('hazard', 'source')

const draft = reactive<Record<string, unknown>>({ status: '', level: '', source: '' })
const applied = reactive<Record<string, unknown>>({})
const draftDept = ref<number | null>(null)

function applyFilters() {
  applied.status = draft.status || undefined
  applied.level = draft.level || undefined
  applied.source = draft.source || undefined
  applied.dept = draftDept.value ?? undefined
  table.value?.reload()
}
function resetFilters() {
  draft.status = ''
  draft.level = ''
  draft.source = ''
  draftDept.value = null
  applyFilters()
}

/* 详情抽屉 */
const drawer = ref(false)
const current = ref<Row | null>(null)
function openDetail(row: Row) {
  current.value = row
  drawer.value = true
}

/* 上报隐患 */
const reportVisible = ref(false)
const reportForm = ref<FormInstance | null>(null)
const report = reactive<Record<string, unknown>>({
  title: '', source: 'snap', category: 'man', dept: null, owner: null, level: 'general', deadline: '', photo: ''
})
const reportRules: FormRules = {
  title: [{ required: true, message: '请填写隐患描述', trigger: 'blur' }],
  source: [{ required: true, message: '请选择来源', trigger: 'change' }],
  dept: [{ required: true, message: '请选择责任部门', trigger: 'change' }],
  level: [{ required: true, message: '请选择等级', trigger: 'change' }]
}
function openReport() {
  report.title = ''
  report.source = 'snap'
  report.category = 'man'
  report.dept = store.user?.primary_dept_id ?? null
  report.owner = store.user?.user_id ?? null
  report.level = 'general'
  report.deadline = ''
  report.photo = ''
  reportVisible.value = true
}
async function submitReport() {
  const ok = await reportForm.value?.validate().then(() => true).catch(() => false)
  if (!ok) return
  const no = `YH-2026-${String(rows('hazard').length + 1).padStart(4, '0')}`
  insert('hazard', {
    no, title: report.title, source: report.source, category: report.category,
    dept: report.dept, owner: report.owner, level: report.level,
    deadline: report.deadline || '', photo: report.photo || '-',
    five_places: '-', status: 'open'
  })
  reportVisible.value = false
  ElMessage.success(`隐患 ${no} 上报成功，待安全员定级`)
  table.value?.reload()
}

/* 定级 */
const levelVisible = ref(false)
const levelForm = ref<FormInstance | null>(null)
const levelRow = ref<Row | null>(null)
const levelData = reactive<Record<string, unknown>>({ level: 'general', owner: null, deadline: '', five_places: '' })
const levelRules: FormRules = {
  level: [{ required: true, message: '请选择隐患等级', trigger: 'change' }],
  owner: [{ required: true, message: '请指定整改责任人', trigger: 'change' }],
  deadline: [{ required: true, message: '请选择整改时限', trigger: 'change' }]
}
function openLevel(row: Row) {
  levelRow.value = row
  levelData.level = 'general'
  levelData.owner = null
  levelData.deadline = ''
  levelData.five_places = ''
  levelVisible.value = true
}
async function submitLevel() {
  const ok = await levelForm.value?.validate().then(() => true).catch(() => false)
  if (!ok || !levelRow.value) return
  update('hazard', levelRow.value.id, {
    level: levelData.level, owner: levelData.owner, deadline: levelData.deadline,
    five_places: levelData.five_places || '-', status: 'rectifying'
  })
  levelVisible.value = false
  ElMessage.success(`隐患 ${levelRow.value.no} 定级完成，已派单整改`)
  table.value?.reload()
}

/* 验收 */
const verifyVisible = ref(false)
const verifyForm = ref<FormInstance | null>(null)
const verifyRow = ref<Row | null>(null)
const verifyData = reactive<Record<string, unknown>>({ result: 'pass', remark: '', deadline: '' })
const verifyRules: FormRules = {
  result: [{ required: true, message: '请选择验收结论', trigger: 'change' }],
  remark: [{ required: true, message: '请填写验收意见', trigger: 'blur' }]
}
function openVerify(row: Row) {
  verifyRow.value = row
  verifyData.result = 'pass'
  verifyData.remark = ''
  verifyData.deadline = ''
  verifyVisible.value = true
}
async function submitVerify() {
  const ok = await verifyForm.value?.validate().then(() => true).catch(() => false)
  if (!ok || !verifyRow.value) return
  if (verifyData.result === 'pass') {
    update('hazard', verifyRow.value.id, { status: 'closed' })
    ElMessage.success(`隐患 ${verifyRow.value.no} 复拍验收通过，已闭环`)
  } else {
    if (!verifyData.deadline) {
      ElMessage.warning('退回整改须重新约定整改时限')
      return
    }
    update('hazard', verifyRow.value.id, { status: 'open', deadline: verifyData.deadline })
    ElMessage.success(`隐患 ${verifyRow.value.no} 验收不通过，已退回并重新计期`)
  }
  verifyVisible.value = false
  table.value?.reload()
}

/* 作废留痕 */
async function voidHazard(row: Row) {
  const { value } = await ElMessageBox.prompt(`作废隐患「${row.title}」，请填写作废原因（留痕）`, '作废隐患', {
    confirmButtonText: '确认作废', cancelButtonText: '取消',
    inputPlaceholder: '例如：重复上报',
    inputValidator: (v: string) => (v && v.trim() ? true : '作废原因不能为空')
  })
  update('hazard', row.id, { status: 'voided', five_places: `作废留痕：${value.trim()}` })
  ElMessage.success(`隐患 ${row.no} 已作废并留痕`)
  table.value?.reload()
}

/* 导出 */
function exportList() {
  ElMessage.success('已按当前筛选条件导出隐患台账（Excel）')
}
</script>

<template>
  <HsPage title="隐患管理" description="全员上报、安全员定级、复拍验收，闭环留痕">
    <template #actions>
      <el-button v-can="'hazard.level'" @click="exportList">导出</el-button>
      <el-button v-can="'hazard.report'" type="primary" @click="openReport">上报隐患</el-button>
    </template>

    <el-card shadow="never">
      <el-form inline @submit.prevent>
        <el-form-item label="状态">
          <el-select v-model="draft.status" placeholder="全部状态" clearable style="width: 150px">
            <el-option v-for="o in statusOpts" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="等级">
          <el-select v-model="draft.level" placeholder="全部等级" clearable style="width: 130px">
            <el-option v-for="o in levelOpts" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="来源">
          <el-select v-model="draft.source" placeholder="全部来源" clearable style="width: 130px">
            <el-option v-for="o in sourceOpts" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="责任部门">
          <DeptPicker v-model="draftDept" style="width: 180px" />
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="applyFilters">查询</el-button>
          <el-button @click="resetFilters">重置</el-button>
        </el-form-item>
      </el-form>
    </el-card>

    <el-card shadow="never">
      <HsTable ref="table" :fetch="fetch" :params="applied">
        <el-table-column prop="no" label="单号" width="140" />
        <el-table-column label="隐患描述" min-width="220">
          <template #default="{ row }">
            <el-link type="primary" :underline="false" @click="openDetail(row)">{{ row.title }}</el-link>
          </template>
        </el-table-column>
        <el-table-column label="来源" width="100">
          <template #default="{ row }">
            <el-tag :type="tagType('hazard', 'source', row.source)">{{ label('hazard', 'source', row.source) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="等级" width="90">
          <template #default="{ row }">
            <el-tag :type="tagType('hazard', 'level', row.level)">{{ label('hazard', 'level', row.level) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="责任部门" width="120">
          <template #default="{ row }">{{ deptName(row.dept) }}</template>
        </el-table-column>
        <el-table-column label="整改责任人" width="110">
          <template #default="{ row }">{{ userName(row.owner) }}</template>
        </el-table-column>
        <el-table-column prop="deadline" label="整改时限" width="120" />
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag :type="tagType('hazard', 'status', row.status)">{{ label('hazard', 'status', row.status) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="200" fixed="right">
          <template #default="{ row }">
            <el-button v-if="row.status === 'open'" v-can="'hazard.level'" link type="primary" @click="openLevel(row)">定级</el-button>
            <el-button v-if="row.status === 'pending_check'" v-can="'hazard.verify'" link type="primary" @click="openVerify(row)">验收</el-button>
            <el-button v-if="row.status !== 'closed' && row.status !== 'voided'" v-can="'hazard.level'" link type="danger" @click="voidHazard(row)">作废</el-button>
            <el-button link @click="openDetail(row)">详情</el-button>
          </template>
        </el-table-column>
      </HsTable>
    </el-card>

    <el-drawer v-model="drawer" :title="current ? current.no : '隐患详情'" size="440px">
      <template v-if="current">
        <el-descriptions :column="1" border>
          <el-descriptions-item label="隐患描述">{{ current.title }}</el-descriptions-item>
          <el-descriptions-item label="状态">
            <el-tag :type="tagType('hazard', 'status', current.status)">{{ label('hazard', 'status', current.status) }}</el-tag>
          </el-descriptions-item>
          <el-descriptions-item label="等级">
            <el-tag :type="tagType('hazard', 'level', current.level)">{{ label('hazard', 'level', current.level) }}</el-tag>
          </el-descriptions-item>
          <el-descriptions-item label="来源">{{ label('hazard', 'source', current.source) }}</el-descriptions-item>
          <el-descriptions-item label="分类">{{ label('hazard', 'category', current.category) }}</el-descriptions-item>
          <el-descriptions-item label="责任部门">{{ deptName(current.dept) }}</el-descriptions-item>
          <el-descriptions-item label="整改责任人">{{ userName(current.owner) }}</el-descriptions-item>
          <el-descriptions-item label="整改时限">{{ current.deadline || '-' }}</el-descriptions-item>
          <el-descriptions-item label="水印照片">{{ current.photo || '-' }}</el-descriptions-item>
          <el-descriptions-item label="五到位跟踪">{{ current.five_places || '-' }}</el-descriptions-item>
        </el-descriptions>
      </template>
    </el-drawer>

    <el-dialog v-model="reportVisible" title="上报隐患" width="560px">
      <el-form ref="reportForm" :model="report" :rules="reportRules" label-width="120px">
        <el-form-item label="隐患描述" prop="title">
          <el-input v-model="report.title" type="textarea" :rows="3" placeholder="请描述隐患情况" />
        </el-form-item>
        <el-form-item label="来源" prop="source">
          <el-radio-group v-model="report.source">
            <el-radio v-for="o in sourceOpts" :key="o.value" :value="o.value">{{ o.label }}</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="分类">
          <el-select v-model="report.category" style="width: 200px">
            <el-option v-for="o in options('hazard', 'category')" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="责任部门" prop="dept">
          <DeptPicker v-model="report.dept as number | null" />
        </el-form-item>
        <el-form-item label="整改责任人">
          <UserPicker v-model="report.owner as number | null" />
        </el-form-item>
        <el-form-item label="等级" prop="level">
          <el-radio-group v-model="report.level">
            <el-radio v-for="o in levelOpts" :key="o.value" :value="o.value">{{ o.label }}</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="建议整改时限">
          <el-date-picker v-model="report.deadline" type="date" value-format="YYYY-MM-DD" style="width: 200px" />
        </el-form-item>
        <el-form-item label="水印照片">
          <el-input v-model="report.photo" placeholder="拍照上传（原型填文件名即可）" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="reportVisible = false">取消</el-button>
        <el-button type="primary" @click="submitReport">提交上报</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="levelVisible" :title="`隐患定级 - ${levelRow?.no ?? ''}`" width="560px">
      <el-form ref="levelForm" :model="levelData" :rules="levelRules" label-width="120px">
        <el-form-item label="隐患等级" prop="level">
          <el-radio-group v-model="levelData.level">
            <el-radio v-for="o in levelOpts" :key="o.value" :value="o.value">{{ o.label }}</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="整改责任人" prop="owner">
          <UserPicker v-model="levelData.owner as number | null" />
        </el-form-item>
        <el-form-item label="整改时限" prop="deadline">
          <el-date-picker v-model="levelData.deadline" type="date" value-format="YYYY-MM-DD" style="width: 200px" />
        </el-form-item>
        <el-form-item label="五到位">
          <el-input v-model="levelData.five_places" placeholder="措施、责任、资金、时限、预案" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="levelVisible = false">取消</el-button>
        <el-button type="primary" @click="submitLevel">确认定级并派单</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="verifyVisible" :title="`复拍验收 - ${verifyRow?.no ?? ''}`" width="560px">
      <el-form ref="verifyForm" :model="verifyData" :rules="verifyRules" label-width="120px">
        <el-form-item label="验收结论" prop="result">
          <el-radio-group v-model="verifyData.result">
            <el-radio value="pass">验收通过，闭环</el-radio>
            <el-radio value="reject">不通过，退回整改</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item v-if="verifyData.result === 'reject'" label="新整改时限" required>
          <el-date-picker v-model="verifyData.deadline" type="date" value-format="YYYY-MM-DD" style="width: 200px" />
        </el-form-item>
        <el-form-item label="验收意见" prop="remark">
          <el-input v-model="verifyData.remark" type="textarea" :rows="3" placeholder="请填写复拍验收意见" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="verifyVisible = false">取消</el-button>
        <el-button type="primary" @click="submitVerify">提交验收结论</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>
