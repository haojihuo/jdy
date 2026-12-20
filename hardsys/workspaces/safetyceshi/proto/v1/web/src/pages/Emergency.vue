<template>
  <HsPage title="应急管理" description="预案库、演练排期与评估改进、应急物资台账管理">
    <template #actions>
      <el-button type="primary" v-can="'emergency.mgmt'" @click="openCreate">
        <IconPlus style="margin-right:4px" />新增预案
      </el-button>
    </template>

    <el-card shadow="never">
      <el-form inline>
        <el-form-item label="关键字">
          <el-input v-model="filters.keyword" placeholder="预案名称 / 场景" clearable style="width:200px" @keyup.enter="apply" @clear="apply" />
        </el-form-item>
        <el-form-item label="演练状态">
          <el-select v-model="filters.drill_status" placeholder="全部" clearable style="width:160px" @change="apply">
            <el-option v-for="o in statusOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="apply">查询</el-button>
          <el-button @click="reset">重置</el-button>
        </el-form-item>
      </el-form>

      <HsTable :fetch="loadPlans" :params="applied" ref="table">
        <el-table-column prop="name" label="名称" min-width="180">
          <template #default="{ row }">
            <el-link type="primary" :underline="false" @click="openDetail(row)">{{ row.name }}</el-link>
          </template>
        </el-table-column>
        <el-table-column prop="version" label="版本" width="90" />
        <el-table-column prop="scene" label="适用场景" min-width="140" show-overflow-tooltip />
        <el-table-column prop="drill_date" label="最近演练" width="110">
          <template #default="{ row }">{{ row.drill_date || '—' }}</template>
        </el-table-column>
        <el-table-column prop="drill_status" label="演练状态" width="100">
          <template #default="{ row }">
            <el-tag :type="tagType('emergency_plan', 'drill_status', row.drill_status)">
              {{ label('emergency_plan', 'drill_status', row.drill_status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column prop="supplies_ok" label="物资完好" width="100">
          <template #default="{ row }">
            <el-tag :type="row.supplies_ok ? 'success' : 'danger'">{{ row.supplies_ok ? '完好' : '欠缺' }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="190" fixed="right">
          <template #default="{ row }">
            <el-button v-can="'emergency.mgmt'" type="primary" link @click="openEdit(row)">编辑预案</el-button>
            <el-button v-can="'emergency.mgmt'" link @click="openDrill(row)">登记演练</el-button>
          </template>
        </el-table-column>
      </HsTable>
    </el-card>

    <!-- 详情抽屉 -->
    <el-drawer v-model="detailVisible" title="预案详情" size="420px">
      <el-descriptions :column="1" border v-if="current">
        <el-descriptions-item label="名称">{{ current.name }}</el-descriptions-item>
        <el-descriptions-item label="版本">{{ current.version }}</el-descriptions-item>
        <el-descriptions-item label="适用场景">{{ current.scene }}</el-descriptions-item>
        <el-descriptions-item label="发布日期">{{ current.publish_date || '—' }}</el-descriptions-item>
        <el-descriptions-item label="最近演练">{{ current.drill_date || '—' }}</el-descriptions-item>
        <el-descriptions-item label="演练状态">
          <el-tag :type="tagType('emergency_plan', 'drill_status', current.drill_status)">
            {{ label('emergency_plan', 'drill_status', current.drill_status) }}
          </el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="评估人">{{ evaluatorName(current.evaluator) }}</el-descriptions-item>
        <el-descriptions-item label="物资完好">
          <el-tag :type="current.supplies_ok ? 'success' : 'danger'">{{ current.supplies_ok ? '完好' : '欠缺' }}</el-tag>
        </el-descriptions-item>
      </el-descriptions>
    </el-drawer>

    <!-- 新增/编辑预案 -->
    <el-dialog v-model="editVisible" :title="editing?.id ? '编辑预案' : '新增预案'" width="560px" destroy-on-close>
      <el-form ref="editFormRef" :model="editForm" :rules="editRules" label-width="120px">
        <el-form-item label="名称" prop="name">
          <el-input v-model="editForm.name" placeholder="如：火灾专项应急预案" />
        </el-form-item>
        <el-form-item label="版本" prop="version">
          <el-input v-model="editForm.version" placeholder="如：V1.0" style="width:180px" />
        </el-form-item>
        <el-form-item label="适用场景" prop="scene">
          <el-input v-model="editForm.scene" placeholder="如：仓储部火灾" />
        </el-form-item>
        <el-form-item label="发布日期" prop="publish_date">
          <el-date-picker v-model="editForm.publish_date" type="date" value-format="YYYY-MM-DD" style="width:180px" />
        </el-form-item>
        <el-form-item label="物资完好" prop="supplies_ok">
          <el-switch v-model="editForm.supplies_ok" active-text="完好" inactive-text="欠缺" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="editVisible = false">取消</el-button>
        <el-button type="primary" @click="submitEdit">保存</el-button>
      </template>
    </el-dialog>

    <!-- 登记演练 -->
    <el-dialog v-model="drillVisible" title="登记演练" width="520px" destroy-on-close>
      <el-alert type="info" :closable="false" show-icon style="margin-bottom:16px"
        title="法定频次：综合/专项预案每年至少演练 1 次，现场处置方案每半年至少 1 次" />
      <el-form ref="drillFormRef" :model="drillForm" :rules="drillRules" label-width="120px">
        <el-form-item label="预案">
          <span>{{ drillTarget?.name }}（{{ drillTarget?.version }}）</span>
        </el-form-item>
        <el-form-item label="演练日期" prop="drill_date">
          <el-date-picker v-model="drillForm.drill_date" type="date" value-format="YYYY-MM-DD" style="width:180px" />
        </el-form-item>
        <el-form-item label="演练状态" prop="drill_status">
          <el-select v-model="drillForm.drill_status" style="width:180px">
            <el-option v-for="o in drillStepOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="评估人" prop="evaluator">
          <UserPicker v-model="drillForm.evaluator" style="width:240px" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="drillVisible = false">取消</el-button>
        <el-button type="primary" @click="submitDrill">登记</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>

<script setup lang="ts">
import { reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import type { FormInstance, FormRules } from 'element-plus'
import { rows, pageOf, label, tagType, userName, insert, update, options, type Row } from '@/proto/data'

const statusOptions = options('emergency_plan', 'drill_status')
const drillStepOptions = statusOptions.filter((o) => o.value !== 'planned')

const filters = reactive<{ keyword: string; drill_status: string }>({ keyword: '', drill_status: '' })
const applied = ref<Record<string, unknown>>({})
const table = ref<{ reload: () => void } | null>(null)

async function loadPlans(q: Record<string, unknown>) {
  return pageOf(rows('emergency_plan'), q)
}

function apply() {
  applied.value = { ...filters }
}

function reset() {
  filters.keyword = ''
  filters.drill_status = ''
  apply()
}

/* 详情 */
const detailVisible = ref(false)
const current = ref<Row | null>(null)

function openDetail(row: Row) {
  current.value = row
  detailVisible.value = true
}

function evaluatorName(v: unknown) {
  const id = typeof v === 'number' ? v : Number(v)
  return id ? userName(id) : '—'
}

/* 新增 / 编辑预案 */
const editVisible = ref(false)
const editFormRef = ref<FormInstance | null>(null)
const editing = ref<Row | null>(null)
const editForm = reactive({
  name: '',
  version: '',
  scene: '',
  publish_date: '',
  supplies_ok: true,
})

const editRules: FormRules = {
  name: [{ required: true, message: '请输入预案名称', trigger: 'blur' }],
  version: [{ required: true, message: '请输入版本号', trigger: 'blur' }],
  scene: [{ required: true, message: '请输入适用场景', trigger: 'blur' }],
}

function openCreate() {
  editing.value = null
  Object.assign(editForm, { name: '', version: 'V1.0', scene: '', publish_date: '', supplies_ok: true })
  editVisible.value = true
}

function openEdit(row: Row) {
  editing.value = row
  Object.assign(editForm, {
    name: row.name,
    version: row.version,
    scene: row.scene,
    publish_date: row.publish_date || '',
    supplies_ok: !!row.supplies_ok,
  })
  editVisible.value = true
}

async function submitEdit() {
  const valid = await editFormRef.value?.validate().catch(() => false)
  if (!valid) return
  if (editing.value) {
    update('emergency_plan', editing.value.id, { ...editForm })
    ElMessage.success('预案已更新')
  } else {
    insert('emergency_plan', { ...editForm, drill_status: 'planned', drill_date: '', evaluator: null })
    ElMessage.success('预案已新增')
  }
  editVisible.value = false
  table.value?.reload()
}

/* 登记演练 */
const drillVisible = ref(false)
const drillFormRef = ref<FormInstance | null>(null)
const drillTarget = ref<Row | null>(null)
const drillForm = reactive<{ drill_date: string; drill_status: string; evaluator: number | null }>({
  drill_date: '',
  drill_status: 'drilled',
  evaluator: null,
})

const drillRules: FormRules = {
  drill_date: [{ required: true, message: '请选择演练日期', trigger: 'change' }],
  drill_status: [{ required: true, message: '请选择演练状态', trigger: 'change' }],
  evaluator: [{ required: true, message: '请选择评估人', trigger: 'change' }],
}

function openDrill(row: Row) {
  drillTarget.value = row
  drillForm.drill_date = new Date().toISOString().slice(0, 10)
  drillForm.drill_status = row.drill_status === 'planned' ? 'drilled' : String(row.drill_status)
  drillForm.evaluator = typeof row.evaluator === 'number' ? row.evaluator : null
  drillVisible.value = true
}

async function submitDrill() {
  const valid = await drillFormRef.value?.validate().catch(() => false)
  if (!valid) return
  if (drillTarget.value) {
    update('emergency_plan', drillTarget.value.id, { ...drillForm })
    ElMessage.success('演练记录已登记')
  }
  drillVisible.value = false
  table.value?.reload()
}
</script>
