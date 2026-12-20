<template>
  <el-card shadow='never'>
    <template #header>
      <div class='card-h'>
        <span>风险点清单（支撑隐患定级关联）</span>
        <span>
          <el-input v-model='kw' placeholder='搜索风险点 / 区域' size='small' clearable style='width: 200px; margin-right: 8px' />
          <el-button v-if='editable' size='small' type='primary' @click='openEdit()'>新增风险点</el-button>
        </span>
      </div>
    </template>
    <HsTable ref='table' :fetch='fetch' :params='applied'>
      <el-table-column label='风险点名称' min-width='140'>
        <template #default='{ row }'><el-link type='primary' @click='detail = row'>{{ row.name }}</el-link></template>
      </el-table-column>
      <el-table-column prop='area' label='所在区域' min-width='110' />
      <el-table-column prop='activity' label='作业活动' min-width='110' />
      <el-table-column prop='risk_desc' label='风险描述' min-width='160' show-overflow-tooltip />
      <el-table-column prop='basis' label='判定依据' min-width='140' show-overflow-tooltip />
      <el-table-column label='风险等级' width='100'>
        <template #default='{ row }'>
          <el-tag :type="tagType('hazard', 'level', row.risk_level)">{{ label('hazard', 'level', row.risk_level) }}</el-tag>
        </template>
      </el-table-column>
      <el-table-column prop='control_measure' label='管控措施' min-width='160' show-overflow-tooltip />
      <el-table-column v-if='editable' label='操作' width='120' fixed='right'>
        <template #default='{ row }'>
          <el-button link type='primary' size='small' @click='openEdit(row)'>编辑</el-button>
          <el-button link type='danger' size='small' @click='del(row)'>删除</el-button>
        </template>
      </el-table-column>
    </HsTable>
  </el-card>

  <el-drawer v-model='detailOpen' title='风险点详情' size='420px'>
    <el-descriptions v-if='detail' :column='1' border>
      <el-descriptions-item label='风险点名称'>{{ detail.name }}</el-descriptions-item>
      <el-descriptions-item label='所在区域'>{{ detail.area }}</el-descriptions-item>
      <el-descriptions-item label='作业活动'>{{ detail.activity }}</el-descriptions-item>
      <el-descriptions-item label='风险描述'>{{ detail.risk_desc }}</el-descriptions-item>
      <el-descriptions-item label='可能后果'>{{ detail.consequence }}</el-descriptions-item>
      <el-descriptions-item label='判定依据'>{{ detail.basis }}</el-descriptions-item>
      <el-descriptions-item label='风险等级'>
        <el-tag :type="tagType('hazard', 'level', detail.risk_level)">{{ label('hazard', 'level', detail.risk_level) }}</el-tag>
      </el-descriptions-item>
      <el-descriptions-item label='管控措施'>{{ detail.control_measure }}</el-descriptions-item>
    </el-descriptions>
  </el-drawer>

  <el-dialog v-model='dialog' :title='editing ? "编辑风险点" : "新增风险点"' width='560px'>
    <el-form ref='formRef' :model='form' :rules='rules' label-width='110px'>
      <el-form-item label='风险点名称' prop='name'><el-input v-model='form.name' placeholder='如：反应釜R101动火作业' /></el-form-item>
      <el-form-item label='所在区域' prop='area'><el-input v-model='form.area' placeholder='如：主厂区/一车间' /></el-form-item>
      <el-form-item label='作业活动'><el-input v-model='form.activity' placeholder='如：动火作业' /></el-form-item>
      <el-form-item label='风险等级' prop='risk_level'>
        <el-select v-model='form.risk_level' style='width: 100%'>
          <el-option v-for='o in levelOptions' :key='o.value' :value='o.value' :label='o.label' />
        </el-select>
      </el-form-item>
      <el-form-item label='风险描述'><el-input v-model='form.risk_desc' type='textarea' :rows='2' /></el-form-item>
      <el-form-item label='可能后果'><el-input v-model='form.consequence' type='textarea' :rows='2' /></el-form-item>
      <el-form-item label='判定依据'><el-input v-model='form.basis' type='textarea' :rows='2' /></el-form-item>
      <el-form-item label='管控措施'><el-input v-model='form.control_measure' type='textarea' :rows='2' /></el-form-item>
    </el-form>
    <template #footer>
      <el-button @click='dialog = false'>取消</el-button>
      <el-button type='primary' @click='save'>确定</el-button>
    </template>
  </el-dialog>
</template>

<script setup lang='ts'>
import { ref, reactive, computed, watch } from 'vue'
import { rows, pageOf, insert, update, remove, options, label, tagType } from '@/proto/data'
import { ElMessage, ElMessageBox } from 'element-plus'

type RP = { id: number; name: string; area: string; activity: string; risk_desc: string; consequence: string; basis: string; risk_level: string; control_measure: string }

defineProps<{ editable: boolean }>()

const table = ref()
const kw = ref('')
const applied = computed(() => ({ kw: kw.value }))
const levelOptions = options('hazard', 'level')
const fetch = (q: Record<string, unknown>) => {
  let list = rows('risk_point') as unknown as RP[]
  const kwv = String(q.kw ?? '').trim()
  if (kwv) list = list.filter(r => r.name.includes(kwv) || r.area.includes(kwv))
  return Promise.resolve(pageOf(list, q))
}
watch(kw, () => table.value?.reload())

const detail = ref<RP | null>(null)
const detailOpen = computed({
  get: () => !!detail.value,
  set: (v: boolean) => { if (!v) detail.value = null },
})

const dialog = ref(false)
const editing = ref<RP | null>(null)
const formRef = ref()
const empty = (): RP => ({ id: 0, name: '', area: '', activity: '', risk_desc: '', consequence: '', basis: '', risk_level: '', control_measure: '' })
const form = reactive<RP>(empty())
const rules = {
  name: [{ required: true, message: '请输入风险点名称', trigger: 'blur' }],
  area: [{ required: true, message: '请输入所在区域', trigger: 'blur' }],
  risk_level: [{ required: true, message: '请选择风险等级', trigger: 'change' }],
}
function openEdit(row?: RP) {
  editing.value = row ?? null
  Object.assign(form, empty(), row ?? {})
  dialog.value = true
}
function save() {
  formRef.value?.validate((ok: boolean) => {
    if (!ok) return
    if (editing.value) update('risk_point', editing.value.id, { ...form })
    else insert('risk_point', { ...form })
    dialog.value = false
    ElMessage.success(editing.value ? '风险点已更新' : '风险点已新增')
    table.value?.reload()
  })
}
function del(row: RP) {
  ElMessageBox.confirm(`确认删除风险点「${row.name}」？`, '提示', { type: 'warning' })
    .then(() => {
      remove('risk_point', row.id)
      ElMessage.success('风险点已删除')
      table.value?.reload()
    }).catch(() => {})
}
</script>

<style scoped>
.card-h { display: flex; align-items: center; justify-content: space-between; }
</style>
