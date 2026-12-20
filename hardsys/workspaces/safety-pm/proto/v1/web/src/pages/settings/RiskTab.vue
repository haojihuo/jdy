<script setup lang='ts'>
import { ref, reactive, computed } from 'vue'
import { ElMessage } from 'element-plus'
import { pageOf, insert, update, remove, rows } from '@/proto/data'
import { useHsStore } from '@/hs'
import { confirmBox } from './util'

const store = useHsStore()
const canEdit = store.can('risk.manage')
const table = ref<any>()
const applied = reactive({ keyword: '', risk_level: '' })

const fetch = (p: { page: number; page_size: number }) =>
  pageOf('risk_point', { ...p, keyword: applied.keyword || undefined, risk_level: applied.risk_level || undefined })

const allRows = () => rows('risk_point') as unknown as Record<string, any>[]

const levels = ['一般', '较大', '重大']
const tagType = (l: string) => (l === '重大' ? 'danger' : l === '较大' ? 'warning' : 'info')

const dialog = ref(false)
const editing = ref(false)
const origin = ref('')
const editId = ref<number | null>(null)
const formRef = ref<any>()
const title = computed(() => (editing.value ? '编辑风险点' : '新增风险点'))
const blank = { name: '', area: '', activity: '', risk_desc: '', consequence: '', basis: '', risk_level: '一般', control_measure: '' }
const form = reactive({ ...blank })
const formRules = {
  name: [{ required: true, message: '请输入风险点名称', trigger: 'blur' }],
  area: [{ required: true, message: '请输入所属区域', trigger: 'blur' }],
  risk_level: [{ required: true, message: '请选择风险等级', trigger: 'change' }],
}

function openAdd() {
  editing.value = false
  origin.value = ''
  editId.value = null
  Object.assign(form, blank)
  dialog.value = true
}
function openEdit(row: Record<string, any>) {
  editing.value = true
  origin.value = row.name
  editId.value = typeof row.id === 'number' ? row.id : typeof row._id === 'number' ? row._id : null
  Object.assign(form, blank, row)
  dialog.value = true
}
async function submit() {
  await formRef.value.validate()
  if (editing.value) {
    let id = editId.value
    if (id == null) id = allRows().findIndex(r => r.name === origin.value)
    update('risk_point', id ?? 0, { ...form })
    ElMessage.success('风险点已保存')
  } else {
    insert('risk_point', { ...form })
    ElMessage.success('新增风险点成功')
  }
  dialog.value = false
  table.value?.reload()
}
async function del(row: Record<string, any>) {
  if (!(await confirmBox(`确认删除风险点「${row.name}」？删除后隐患定级将无法再关联。`))) return
  const targets = allRows().filter(r => r.name === row.name)
  remove('risk_point', targets as any)
  ElMessage.success('已删除')
  table.value?.reload()
}
function search() {
  table.value?.reload()
}
function reset() {
  applied.keyword = ''
  applied.risk_level = ''
  table.value?.reload()
}
</script>

<template>
  <el-card>
    <template #header>
      <div class='head'>
        <span>风险点清单（支撑隐患定级关联）</span>
        <el-button v-if='canEdit' type='primary' @click='openAdd'>新增风险点</el-button>
      </div>
    </template>
    <el-form inline class='filter'>
      <el-form-item label='关键词'>
        <el-input v-model='applied.keyword' placeholder='名称 / 区域 / 作业活动' clearable style='width:200px' @keyup.enter='search' />
      </el-form-item>
      <el-form-item label='风险等级'>
        <el-select v-model='applied.risk_level' clearable placeholder='全部' style='width:140px'>
          <el-option v-for='l in levels' :key='l' :label='l' :value='l' />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-button type='primary' @click='search'>查询</el-button>
        <el-button @click='reset'>重置</el-button>
      </el-form-item>
    </el-form>
    <HsTable :fetch='fetch' :params='applied' ref='table'>
      <el-table-column prop='name' label='风险点名称' min-width='140' show-overflow-tooltip />
      <el-table-column prop='area' label='所属区域' min-width='120' show-overflow-tooltip />
      <el-table-column prop='activity' label='作业活动' min-width='120' show-overflow-tooltip />
      <el-table-column prop='risk_desc' label='风险描述' min-width='160' show-overflow-tooltip />
      <el-table-column prop='consequence' label='可能后果' min-width='140' show-overflow-tooltip />
      <el-table-column prop='basis' label='判定依据' min-width='140' show-overflow-tooltip />
      <el-table-column prop='risk_level' label='风险等级' width='100' align='center'>
        <template #default='{ row }'>
          <el-tag :type='tagType(row.risk_level)'>{{ row.risk_level }}</el-tag>
        </template>
      </el-table-column>
      <el-table-column prop='control_measure' label='管控措施' min-width='160' show-overflow-tooltip />
      <el-table-column v-if='canEdit' label='操作' width='130' fixed='right'>
        <template #default='{ row }'>
          <el-button link type='primary' @click='openEdit(row)'>编辑</el-button>
          <el-button link type='danger' @click='del(row)'>删除</el-button>
        </template>
      </el-table-column>
    </HsTable>
  </el-card>

  <el-dialog v-model='dialog' :title='title' width='560px'>
    <el-form ref='formRef' :model='form' :rules='formRules' label-width='100px'>
      <el-form-item label='风险点名称' prop='name'><el-input v-model='form.name' /></el-form-item>
      <el-form-item label='所属区域' prop='area'><el-input v-model='form.area' placeholder='如：联合车间 / 反应装置区' /></el-form-item>
      <el-form-item label='作业活动' prop='activity'><el-input v-model='form.activity' /></el-form-item>
      <el-form-item label='风险描述' prop='risk_desc'><el-input v-model='form.risk_desc' type='textarea' :rows='2' /></el-form-item>
      <el-form-item label='可能后果' prop='consequence'><el-input v-model='form.consequence' type='textarea' :rows='2' /></el-form-item>
      <el-form-item label='判定依据' prop='basis'><el-input v-model='form.basis' placeholder='如：GB/T 13861、LEC 法判定' /></el-form-item>
      <el-form-item label='风险等级' prop='risk_level'>
        <el-radio-group v-model='form.risk_level'>
          <el-radio-button v-for='l in levels' :key='l' :value='l'>{{ l }}</el-radio-button>
        </el-radio-group>
      </el-form-item>
      <el-form-item label='管控措施' prop='control_measure'><el-input v-model='form.control_measure' type='textarea' :rows='2' /></el-form-item>
    </el-form>
    <template #footer>
      <el-button @click='dialog = false'>取消</el-button>
      <el-button type='primary' @click='submit'>保存</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.head { display: flex; justify-content: space-between; align-items: center; }
.filter { margin-bottom: 4px; }
</style>
