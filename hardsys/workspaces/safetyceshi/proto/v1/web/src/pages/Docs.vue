<template>
  <HsPage title="制度文档与法规库" description="制度文档版本控制与查阅权限；法规库适用性标记，有更新时提醒跟踪人维护">
    <template #actions>
      <el-button v-can="'doc.mgmt'" type="primary" @click="openUpload()">
        <IconPlus style="margin-right: 4px" />上传制度
      </el-button>
      <el-button v-can="'doc.mgmt'" @click="openMark">标记适用性</el-button>
    </template>

    <el-card shadow="never">
      <el-form inline @submit.prevent>
        <el-form-item label="类别">
          <el-select v-model="filterForm.category" placeholder="全部" clearable style="width: 140px">
            <el-option v-for="o in categoryOptions" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="适用本厂">
          <el-select v-model="filterForm.applies" placeholder="全部" clearable style="width: 120px">
            <el-option value="true" label="适用" />
            <el-option value="false" label="不适用" />
          </el-select>
        </el-form-item>
        <el-form-item label="有更新">
          <el-select v-model="filterForm.has_update" placeholder="全部" clearable style="width: 120px">
            <el-option value="true" label="有更新" />
            <el-option value="false" label="无更新" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="applyFilter">查询</el-button>
          <el-button @click="resetFilter">重置</el-button>
        </el-form-item>
      </el-form>

      <HsTable ref="table" :fetch="fetch" :params="applied">
        <el-table-column label="名称" min-width="260">
          <template #default="{ row }">
            <el-link type="primary" :underline="false" @click="openDetail(row)">{{ row.name }}</el-link>
          </template>
        </el-table-column>
        <el-table-column prop="doc_no" label="文号" width="170" />
        <el-table-column label="生效日期" width="110">
          <template #default="{ row }">{{ fmtDate(row.effect_date) }}</template>
        </el-table-column>
        <el-table-column label="类别" width="90">
          <template #default="{ row }">
            <el-tag :type="data.tagType(entity, 'category', row.category)" effect="light">
              {{ data.label(entity, 'category', row.category) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="适用本厂" width="100">
          <template #default="{ row }">
            <el-tag :type="row.applies ? 'success' : 'info'" effect="light">
              {{ row.applies ? '适用' : '不适用' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="有更新" width="100">
          <template #default="{ row }">
            <el-tag :type="row.has_update ? 'warning' : 'info'" effect="light">
              {{ row.has_update ? '有更新' : '无更新' }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="跟踪人" width="110">
          <template #default="{ row }">{{ ownerName(row.owner) }}</template>
        </el-table-column>
        <el-table-column label="操作" width="150" fixed="right">
          <template #default="{ row }">
            <el-button v-can="'doc.mgmt'" link type="primary" @click="openUpload(row)">修订</el-button>
            <el-button v-can="'doc.mgmt'" link type="primary" @click="markOne(row)">标记适用性</el-button>
          </template>
        </el-table-column>
      </HsTable>
    </el-card>

    <el-drawer v-model="detailVisible" :title="detailRow?.name || '详情'" size="420px">
      <el-descriptions v-if="detailRow" :column="1" border>
        <el-descriptions-item label="名称">{{ detailRow.name }}</el-descriptions-item>
        <el-descriptions-item label="文号">{{ detailRow.doc_no || '—' }}</el-descriptions-item>
        <el-descriptions-item label="生效日期">{{ fmtDate(detailRow.effect_date) }}</el-descriptions-item>
        <el-descriptions-item label="类别">{{ data.label(entity, 'category', detailRow.category) }}</el-descriptions-item>
        <el-descriptions-item label="适用本厂">{{ detailRow.applies ? '适用' : '不适用' }}</el-descriptions-item>
        <el-descriptions-item label="有更新">{{ detailRow.has_update ? '有更新，请跟踪人及时维护' : '无更新' }}</el-descriptions-item>
        <el-descriptions-item label="跟踪人">{{ ownerName(detailRow.owner) }}</el-descriptions-item>
      </el-descriptions>
    </el-drawer>

    <el-dialog v-model="uploadVisible" :title="editingId ? '修订制度文档' : '上传制度'" width="560px">
      <el-form ref="uploadFormRef" :model="uploadForm" :rules="uploadRules" label-width="120px">
        <el-form-item label="名称" prop="name">
          <el-input v-model="uploadForm.name" placeholder="请输入制度/法规全称" />
        </el-form-item>
        <el-form-item label="文号" prop="doc_no">
          <el-input v-model="uploadForm.doc_no" placeholder="如：主席令第88号" />
        </el-form-item>
        <el-form-item label="生效日期" prop="effect_date">
          <el-date-picker v-model="uploadForm.effect_date" type="date" value-format="YYYY-MM-DD" style="width: 100%" />
        </el-form-item>
        <el-form-item label="类别" prop="category">
          <el-select v-model="uploadForm.category" style="width: 100%">
            <el-option v-for="o in categoryOptions" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="适用本厂">
          <el-switch v-model="uploadForm.applies" active-text="适用" inactive-text="不适用" />
        </el-form-item>
        <el-form-item label="有更新">
          <el-switch v-model="uploadForm.has_update" active-text="有" inactive-text="无" />
        </el-form-item>
        <el-form-item label="跟踪人" prop="owner">
          <UserPicker v-model="uploadForm.owner" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="uploadVisible = false">取消</el-button>
        <el-button type="primary" @click="submitUpload">保存</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="markVisible" title="标记适用性" width="480px">
      <el-form :model="markForm" label-width="120px">
        <el-form-item label="法规/制度" required>
          <el-select v-model="markForm.id" placeholder="请选择文档" style="width: 100%">
            <el-option v-for="r in allRows" :key="r.id" :value="r.id" :label="r.name" />
          </el-select>
        </el-form-item>
        <el-form-item label="适用本厂">
          <el-switch v-model="markForm.applies" active-text="适用" inactive-text="不适用" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="markVisible = false">取消</el-button>
        <el-button type="primary" @click="submitMark">确定</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>

<script setup lang="ts">
import { reactive, ref, computed } from 'vue'
import { ElMessage } from 'element-plus'
import type { FormInstance, FormRules } from 'element-plus'
import * as data from '@/proto/data'
import type { Row } from '@/proto/data'
import { fmtDate } from '@/hs'

const entity = 'regulation'

type FilterForm = { category: string; applies: string; has_update: string }
const filterForm = reactive<FilterForm>({ category: '', applies: '', has_update: '' })
const applied = reactive<Record<string, unknown>>({})

const table = ref<{ reload: () => void } | null>(null)
const allRows = ref<Row[]>(data.rows(entity))

const categoryOptions = data.options(entity, 'category')

const fetch = (q: Record<string, unknown>) => data.pageOf(data.rows(entity), q)

function applyFilter() {
  Object.keys(applied).forEach((k) => delete applied[k])
  if (filterForm.category) applied.category = filterForm.category
  if (filterForm.applies !== '') applied.applies = filterForm.applies === 'true'
  if (filterForm.has_update !== '') applied.has_update = filterForm.has_update === 'true'
  table.value?.reload()
}

function resetFilter() {
  filterForm.category = ''
  filterForm.applies = ''
  filterForm.has_update = ''
  applyFilter()
}

function ownerName(v: unknown): string {
  if (typeof v === 'number') return data.userName(v)
  if (typeof v === 'string' && v) return v
  return '—'
}

// 详情抽屉
const detailVisible = ref(false)
const detailRow = ref<Row | null>(null)
function openDetail(row: Row) {
  detailRow.value = row
  detailVisible.value = true
}

// 上传 / 修订
const uploadVisible = ref(false)
const editingId = ref<number | null>(null)
const uploadFormRef = ref<FormInstance | null>(null)
const uploadForm = reactive({
  name: '',
  doc_no: '',
  effect_date: '',
  category: '',
  applies: true,
  has_update: false,
  owner: null as number | null,
})
const uploadRules: FormRules = {
  name: [{ required: true, message: '请输入名称', trigger: 'blur' }],
  doc_no: [{ required: true, message: '请输入文号', trigger: 'blur' }],
  effect_date: [{ required: true, message: '请选择生效日期', trigger: 'change' }],
  category: [{ required: true, message: '请选择类别', trigger: 'change' }],
}

function openUpload(row?: Row) {
  editingId.value = row ? row.id : null
  uploadForm.name = row?.name ?? ''
  uploadForm.doc_no = row?.doc_no ?? ''
  uploadForm.effect_date = row?.effect_date ?? ''
  uploadForm.category = row?.category ?? ''
  uploadForm.applies = row ? !!row.applies : true
  uploadForm.has_update = row ? !!row.has_update : false
  uploadForm.owner = typeof row?.owner === 'number' ? (row.owner as number) : null
  uploadVisible.value = true
}

function submitUpload() {
  uploadFormRef.value?.validate((ok) => {
    if (!ok) return
    const payload = { ...uploadForm }
    if (editingId.value) {
      data.update(entity, editingId.value, payload)
      ElMessage.success('修订已保存')
    } else {
      data.insert(entity, payload)
      ElMessage.success('上传成功')
    }
    uploadVisible.value = false
    allRows.value = data.rows(entity)
    table.value?.reload()
  })
}

// 标记适用性
const markVisible = ref(false)
const markForm = reactive({ id: null as number | null, applies: true })

function openMark() {
  if (!allRows.value.length) {
    ElMessage.info('暂无可标记的文档')
    return
  }
  markForm.id = null
  markForm.applies = true
  markVisible.value = true
}

function markOne(row: Row) {
  markForm.id = row.id
  markForm.applies = !!row.applies
  markVisible.value = true
}

function submitMark() {
  if (!markForm.id) {
    ElMessage.warning('请先选择文档')
    return
  }
  data.update(entity, markForm.id, { applies: markForm.applies })
  ElMessage.success(markForm.applies ? '已标记为适用本厂' : '已标记为不适用')
  markVisible.value = false
  allRows.value = data.rows(entity)
  table.value?.reload()
}
</script>
