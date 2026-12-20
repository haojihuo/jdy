<template>
  <div>
    <div class="tab-head">
      <div>
        <h4>风险点清单</h4>
        <p>风险点用于隐患定级关联（判定依据 / 风险等级 / 管控措施），安全员也可维护。</p>
      </div>
      <el-space>
        <el-input
          v-model="kw"
          placeholder="搜索名称 / 作业活动"
          clearable
          style="width: 220px"
          @keyup.enter="search"
          @clear="search"
        >
          <template #prefix><IconSearch /></template>
        </el-input>
        <el-button v-can="'risk.manage'" type="primary" @click="openCreate">
          <IconPlus style="margin-right: 4px" />维护风险点
        </el-button>
      </el-space>
    </div>

    <HsTable :fetch="fetch" :params="applied" ref="table">
      <el-table-column label="风险点名称" min-width="160">
        <template #default="{ row }">
          <el-link type="primary" @click="openDetail(row)">{{ row.name }}</el-link>
        </template>
      </el-table-column>
      <el-table-column label="所属区域" width="130">
        <template #default="{ row }">{{ label('risk_point', 'area', row.area) }}</template>
      </el-table-column>
      <el-table-column prop="activity" label="作业活动" min-width="120" show-overflow-tooltip />
      <el-table-column label="风险等级" width="100">
        <template #default="{ row }">
          <el-tag size="small" :type="tagType('risk_point', 'risk_level', row.risk_level)">
            {{ label('risk_point', 'risk_level', row.risk_level) }}
          </el-tag>
        </template>
      </el-table-column>
      <el-table-column prop="basis" label="判定依据" min-width="150" show-overflow-tooltip />
      <el-table-column prop="control_measure" label="管控措施" min-width="150" show-overflow-tooltip />
      <el-table-column v-if="store.can('risk.manage')" label="操作" width="130" fixed="right">
        <template #default="{ row }">
          <el-button link type="primary" size="small" @click="openEdit(row)">编辑</el-button>
          <el-popconfirm :title="`确定删除风险点「${row.name}」？删除后隐患定级关联将失效。`" width="260" @confirm="onDelete(row)">
            <template #reference>
              <el-button link type="danger" size="small">删除</el-button>
            </template>
          </el-popconfirm>
        </template>
      </el-table-column>
    </HsTable>

    <el-dialog v-model="dialog.visible" :title="form.id ? '编辑风险点' : '新增风险点'" width="560px">
      <el-form ref="formRef" :model="form" :rules="rules" label-width="100px">
        <el-form-item label="风险点名称" prop="name"><el-input v-model="form.name" placeholder="请输入风险点名称" /></el-form-item>
        <el-form-item label="所属区域" prop="area">
          <el-select v-model="form.area" style="width: 100%" placeholder="请选择区域">
            <el-option v-for="o in areaOpts" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="作业活动" prop="activity"><el-input v-model="form.activity" placeholder="如：动火作业 / 受限空间作业" /></el-form-item>
        <el-form-item label="风险等级" prop="risk_level">
          <el-select v-model="form.risk_level" style="width: 100%" placeholder="请选择风险等级">
            <el-option v-for="o in levelOpts" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="风险描述"><el-input v-model="form.risk_desc" type="textarea" :rows="2" /></el-form-item>
        <el-form-item label="可能后果"><el-input v-model="form.consequence" type="textarea" :rows="2" /></el-form-item>
        <el-form-item label="判定依据"><el-input v-model="form.basis" type="textarea" :rows="2" placeholder="如：依据 GB/T 13861 判定" /></el-form-item>
        <el-form-item label="管控措施"><el-input v-model="form.control_measure" type="textarea" :rows="2" /></el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialog.visible = false">取消</el-button>
        <el-button type="primary" @click="onSubmit">保存</el-button>
      </template>
    </el-dialog>

    <el-drawer v-model="detail.visible" title="风险点详情" size="420px">
      <el-descriptions v-if="detail.row" :column="1" border>
        <el-descriptions-item label="风险点名称">{{ detail.row.name }}</el-descriptions-item>
        <el-descriptions-item label="所属区域">{{ label('risk_point', 'area', detail.row.area) }}</el-descriptions-item>
        <el-descriptions-item label="作业活动">{{ detail.row.activity }}</el-descriptions-item>
        <el-descriptions-item label="风险等级">
          <el-tag size="small" :type="tagType('risk_point', 'risk_level', detail.row.risk_level)">
            {{ label('risk_point', 'risk_level', detail.row.risk_level) }}
          </el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="风险描述">{{ detail.row.risk_desc || '—' }}</el-descriptions-item>
        <el-descriptions-item label="可能后果">{{ detail.row.consequence || '—' }}</el-descriptions-item>
        <el-descriptions-item label="判定依据">{{ detail.row.basis || '—' }}</el-descriptions-item>
        <el-descriptions-item label="管控措施">{{ detail.row.control_measure || '—' }}</el-descriptions-item>
      </el-descriptions>
    </el-drawer>
  </div>
</template>

<script setup lang="ts">
import { ref, reactive } from 'vue'
import { ElMessage } from 'element-plus'
import type { FormInstance, FormRules } from 'element-plus'
import { useHsStore } from '@/hs'
import { rows, pageOf, options, label, tagType, insert, update, remove } from '@/proto/data'
import type { Row } from '@/proto/data'

const store = useHsStore()
const table = ref<{ reload: () => void } | null>(null)
const kw = ref('')
const applied = ref<Record<string, unknown>>({})

const fetch = (q: Record<string, unknown>) => pageOf(rows('risk_point'), q)

function search() {
  applied.value = { keyword: kw.value }
  table.value?.reload()
}

const areaOpts = options('risk_point', 'area')
const levelOpts = options('risk_point', 'risk_level')

const formRef = ref<FormInstance>()
const dialog = reactive({ visible: false })
const form = reactive({
  id: 0, name: '', area: '', activity: '', risk_level: '',
  risk_desc: '', consequence: '', basis: '', control_measure: '',
})
const rules: FormRules = {
  name: [{ required: true, message: '请输入风险点名称', trigger: 'blur' }],
  area: [{ required: true, message: '请选择所属区域', trigger: 'change' }],
  activity: [{ required: true, message: '请输入作业活动', trigger: 'blur' }],
  risk_level: [{ required: true, message: '请选择风险等级', trigger: 'change' }],
}

function resetForm() {
  form.id = 0
  form.name = ''
  form.area = ''
  form.activity = ''
  form.risk_level = ''
  form.risk_desc = ''
  form.consequence = ''
  form.basis = ''
  form.control_measure = ''
}

function openCreate() {
  resetForm()
  dialog.visible = true
}
function openEdit(row: Row) {
  resetForm()
  form.id = row.id
  form.name = String(row.name ?? '')
  form.area = String(row.area ?? '')
  form.activity = String(row.activity ?? '')
  form.risk_level = String(row.risk_level ?? '')
  form.risk_desc = String(row.risk_desc ?? '')
  form.consequence = String(row.consequence ?? '')
  form.basis = String(row.basis ?? '')
  form.control_measure = String(row.control_measure ?? '')
  dialog.visible = true
}

function onSubmit() {
  formRef.value?.validate((ok) => {
    if (!ok) return
    const data = {
      name: form.name, area: form.area, activity: form.activity, risk_level: form.risk_level,
      risk_desc: form.risk_desc, consequence: form.consequence, basis: form.basis,
      control_measure: form.control_measure,
    }
    if (form.id) {
      update('risk_point', form.id, data)
      ElMessage.success('风险点已更新')
    } else {
      insert('risk_point', data)
      ElMessage.success('风险点已新增')
    }
    dialog.visible = false
    table.value?.reload()
  })
}

function onDelete(row: Row) {
  remove('risk_point', row.id)
  ElMessage.success('已删除')
  table.value?.reload()
}

const detail = reactive<{ visible: boolean; row: Row | null }>({ visible: false, row: null })
function openDetail(row: Row) {
  detail.row = row
  detail.visible = true
}
</script>

<style scoped>
.tab-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  margin-bottom: 16px;
}
.tab-head h4 {
  margin: 0 0 4px;
  font-size: 15px;
}
.tab-head p {
  margin: 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>
