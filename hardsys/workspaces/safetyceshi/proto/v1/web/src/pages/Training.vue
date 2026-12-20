<script setup lang="ts">
import { ref, reactive, computed } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import type { FormInstance, FormRules } from 'element-plus'
import { rows, pageOf, options, label, tagType, userName, insert, update } from '@/proto/data'
import type { Row } from '@/proto/data'
import { fmtDate } from '@/hs'

const table = ref<{ reload: () => void } | null>(null)
const applied = reactive<Record<string, unknown>>({ type: undefined, status: undefined })

const fetch = async (q: Record<string, unknown>) => {
  const r = await pageOf(rows('training'), q)
  return { items: r.items, total: r.total }
}

const typeOptions = options('training', 'type')
const statusOptions = options('training', 'status')

// 学时红线：岗前≥24 / 初训≥32 / 年度再训≥12
const MIN_HOURS: Record<string, number> = { pre: 24, first: 32, refresher: 12 }

const redlineRows = computed(() =>
  rows('training').filter((r) => {
    const min = MIN_HOURS[String(r.type)]
    return min != null && Number(r.hours || 0) < min
  })
)

const specialRows = computed(() => rows('training').filter((r) => r.type === 'special'))

const isRedline = (row: Row) => {
  const min = MIN_HOURS[String(row.type)]
  return min != null && Number(row.hours || 0) < min
}

const fmtTrainer = (v: unknown): string => {
  if (typeof v === 'number') return userName(v)
  if (typeof v === 'string' && v) return v
  return '—'
}

const typeLabel = (v: unknown) => label('training', 'type', v)

const resetFilters = () => {
  applied.type = undefined
  applied.status = undefined
  table.value?.reload()
}

// ---------- 详情抽屉 ----------
const drawerVisible = ref(false)
const detail = ref<Row | null>(null)
const openDetail = (row: Row) => {
  detail.value = row
  drawerVisible.value = true
}

// ---------- 行操作：签到 / 归档 ----------
const doSign = (row: Row) => {
  if (!['planned', 'notified'].includes(String(row.status))) {
    ElMessage.warning('该计划当前状态不支持签到')
    return
  }
  ElMessageBox.confirm(`确认为「${row.plan_name}」完成签到？`, '签到确认', {
    confirmButtonText: '确认签到',
    cancelButtonText: '取消',
    type: 'warning'
  })
    .then(() => {
      update('training', row.id, { status: 'signed' })
      ElMessage.success('签到完成，状态已更新为「已签到」')
      table.value?.reload()
    })
    .catch(() => {})
}

const doArchive = (row: Row) => {
  if (String(row.status) !== 'examined') {
    ElMessage.warning('考试通过后才能归档')
    return
  }
  ElMessageBox.confirm(`确将「${row.plan_name}」归档？归档后培训档案转入证书档案。`, '归档确认', {
    confirmButtonText: '确认归档',
    cancelButtonText: '取消',
    type: 'warning'
  })
    .then(() => {
      update('training', row.id, { status: 'archived' })
      ElMessage.success('归档成功')
      table.value?.reload()
    })
    .catch(() => {})
}

// ---------- 新建 / 编辑计划 ----------
const formVisible = ref(false)
const editing = ref<Row | null>(null)
const formRef = ref<FormInstance | null>(null)
const form = reactive({
  plan_name: '',
  type: '',
  train_date: '',
  hours: 24,
  trainer: null as number | null
})

const rules: FormRules = {
  plan_name: [{ required: true, message: '请输入计划名称', trigger: 'blur' }],
  type: [{ required: true, message: '请选择培训类型', trigger: 'change' }],
  train_date: [{ required: true, message: '请选择培训日期', trigger: 'change' }],
  hours: [
    { required: true, message: '请输入学时', trigger: 'blur' },
    {
      validator: (_rule, value, callback) => {
        const min = MIN_HOURS[form.type]
        if (min && Number(value) < min) {
          callback(new Error(`学时红线校验：${typeLabel(form.type)}不得少于 ${min} 学时`))
        } else {
          callback()
        }
      },
      trigger: 'blur'
    }
  ]
}

const openForm = (row?: Row) => {
  editing.value = row ?? null
  if (row) {
    form.plan_name = String(row.plan_name ?? '')
    form.type = String(row.type ?? '')
    form.train_date = String(row.train_date ?? '')
    form.hours = Number(row.hours ?? 0)
    form.trainer = typeof row.trainer === 'number' ? row.trainer : null
  } else {
    form.plan_name = ''
    form.type = ''
    form.train_date = ''
    form.hours = 24
    form.trainer = null
  }
  formVisible.value = true
}

const submitForm = () => {
  formRef.value?.validate((valid) => {
    if (!valid) return
    const data = {
      plan_name: form.plan_name,
      type: form.type,
      train_date: form.train_date,
      hours: Number(form.hours),
      trainer: form.trainer
    }
    if (editing.value) {
      update('training', editing.value.id, data)
      ElMessage.success('培训计划已更新')
    } else {
      insert('training', { ...data, signed: 0, avg_score: 0, status: 'planned' })
      ElMessage.success('培训计划已创建，状态为「已计划」')
    }
    formVisible.value = false
    table.value?.reload()
  })
}
</script>

<template>
  <HsPage
    title="培训管理"
    description="全员查看自己的培训与学时；安全员按 计划 → 通知 → 签到 → 考试 → 归档 流程管理"
  >
    <template #actions>
      <el-button v-can="'train.mgmt'" type="primary" @click="openForm()">新建计划</el-button>
    </template>

    <el-alert
      v-if="redlineRows.length"
      type="warning"
      show-icon
      :closable="false"
      style="margin-bottom: 12px"
      :title="`学时红线预警：${redlineRows.length} 个计划未达标（岗前≥24 / 初训≥32 / 年度再训≥12）：${redlineRows.map((r) => r.plan_name).join('、')}`"
    />
    <el-alert
      v-if="specialRows.length"
      type="info"
      show-icon
      :closable="false"
      style="margin-bottom: 12px"
      :title="`换证到期预警：${specialRows.length} 个特种作业复训计划在档，请关注证书有效期并及时安排复训`"
    />

    <el-card shadow="never">
      <el-form inline @submit.prevent>
        <el-form-item label="培训类型">
          <el-select v-model="applied.type" placeholder="全部类型" clearable style="width: 160px">
            <el-option v-for="o in typeOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="状态">
          <el-select v-model="applied.status" placeholder="全部状态" clearable style="width: 160px">
            <el-option v-for="o in statusOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button @click="resetFilters">重置</el-button>
        </el-form-item>
      </el-form>

      <HsTable ref="table" :fetch="fetch" :params="applied">
        <el-table-column prop="plan_name" label="计划名称" min-width="220">
          <template #default="{ row }">
            <el-button link type="primary" @click="openDetail(row)">{{ row.plan_name }}</el-button>
          </template>
        </el-table-column>
        <el-table-column label="培训类型" width="110">
          <template #default="{ row }">
            <el-tag :type="tagType('training', 'type', row.type)">{{ label('training', 'type', row.type) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="培训日期" width="120">
          <template #default="{ row }">{{ fmtDate(row.train_date) }}</template>
        </el-table-column>
        <el-table-column label="学时" width="130">
          <template #default="{ row }">
            <span>{{ row.hours }}</span>
            <el-tag v-if="isRedline(row)" type="danger" size="small" style="margin-left: 6px">未达红线</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="授课人" width="110">
          <template #default="{ row }">{{ fmtTrainer(row.trainer) }}</template>
        </el-table-column>
        <el-table-column prop="signed" label="签到人数" width="100" />
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag :type="tagType('training', 'status', row.status)">{{ label('training', 'status', row.status) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="200" fixed="right">
          <template #default="{ row }">
            <el-button v-can="'hazard.report'" link type="primary" @click="doSign(row)">签到</el-button>
            <el-button v-can="'train.mgmt'" link type="primary" @click="doArchive(row)">归档</el-button>
            <el-button v-can="'train.mgmt'" link type="primary" @click="openForm(row)">编辑</el-button>
          </template>
        </el-table-column>
      </HsTable>
    </el-card>

    <el-drawer v-model="drawerVisible" title="培训计划详情" size="420px">
      <el-descriptions v-if="detail" :column="1" border>
        <el-descriptions-item label="计划名称">{{ detail.plan_name }}</el-descriptions-item>
        <el-descriptions-item label="培训类型">
          <el-tag :type="tagType('training', 'type', detail.type)">{{ label('training', 'type', detail.type) }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="培训日期">{{ fmtDate(detail.train_date) }}</el-descriptions-item>
        <el-descriptions-item label="学时">
          {{ detail.hours }} 学时
          <el-tag v-if="isRedline(detail)" type="danger" size="small" style="margin-left: 6px">未达红线</el-tag>
          <el-tag v-else type="success" size="small" style="margin-left: 6px">达标</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="授课人">{{ fmtTrainer(detail.trainer) }}</el-descriptions-item>
        <el-descriptions-item label="签到人数">{{ detail.signed ?? 0 }} 人</el-descriptions-item>
        <el-descriptions-item label="平均成绩">{{ detail.avg_score ?? 0 }} 分</el-descriptions-item>
        <el-descriptions-item label="状态">
          <el-tag :type="tagType('training', 'status', detail.status)">{{ label('training', 'status', detail.status) }}</el-tag>
        </el-descriptions-item>
      </el-descriptions>
    </el-drawer>

    <el-dialog
      v-model="formVisible"
      :title="editing ? '编辑培训计划' : '新建培训计划'"
      width="520px"
    >
      <el-form ref="formRef" :model="form" :rules="rules" label-width="120px">
        <el-form-item label="计划名称" prop="plan_name">
          <el-input v-model="form.plan_name" placeholder="请输入计划名称" />
        </el-form-item>
        <el-form-item label="培训类型" prop="type">
          <el-select v-model="form.type" placeholder="请选择培训类型" style="width: 100%">
            <el-option v-for="o in typeOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="培训日期" prop="train_date">
          <el-date-picker
            v-model="form.train_date"
            type="date"
            value-format="YYYY-MM-DD"
            placeholder="请选择培训日期"
            style="width: 100%"
          />
        </el-form-item>
        <el-form-item label="学时" prop="hours">
          <el-input-number v-model="form.hours" :min="0" :max="200" />
          <div v-if="MIN_HOURS[form.type]" style="color: var(--el-text-color-secondary); font-size: 12px; line-height: 20px">
            红线校验：{{ typeLabel(form.type) }}不得少于 {{ MIN_HOURS[form.type] }} 学时
          </div>
        </el-form-item>
        <el-form-item label="授课人" prop="trainer">
          <UserPicker v-model="form.trainer" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="formVisible = false">取消</el-button>
        <el-button type="primary" @click="submitForm">保存</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>
