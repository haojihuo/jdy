<template>
  <HsPage
    title="风险管控"
    description="全员查看风险点库（四色筛选）；安全员新建/编辑 JHA/SCL+LEC/LS 表单，发布后生成岗位分级管控清单"
  >
    <template #actions>
      <el-button v-can="'risk.edit'" @click="onPublish">发布清单</el-button>
      <el-button v-can="'risk.edit'" type="primary" @click="openEdit()">新建风险点</el-button>
    </template>

    <el-row :gutter="16">
      <el-col :xs="24" :lg="18">
        <el-card shadow="never">
          <el-form inline @submit.prevent>
            <el-form-item label="所在区域">
              <el-select v-model="query.area" clearable placeholder="全部区域" style="width: 160px">
                <el-option v-for="o in areaOpts" :key="o.value" :label="o.label" :value="o.value" />
              </el-select>
            </el-form-item>
            <el-form-item label="四色等级">
              <el-select v-model="query.level" clearable placeholder="全部等级" style="width: 140px">
                <el-option v-for="o in levelOpts" :key="o.value" :label="o.label" :value="o.value" />
              </el-select>
            </el-form-item>
            <el-form-item label="因素类别">
              <el-select v-model="query.factor" clearable placeholder="全部因素" style="width: 140px">
                <el-option v-for="o in factorOpts" :key="o.value" :label="o.label" :value="o.value" />
              </el-select>
            </el-form-item>
            <el-form-item>
              <el-button type="primary" @click="search">查询</el-button>
              <el-button @click="reset">重置</el-button>
            </el-form-item>
          </el-form>

          <HsTable ref="table" :fetch="fetch" :params="applied">
            <el-table-column prop="code" label="编号" width="100">
              <template #default="{ row }">
                <el-link type="primary" @click="openDetail(row)">{{ row.code }}</el-link>
              </template>
            </el-table-column>
            <el-table-column prop="name" label="风险点名称" min-width="190">
              <template #default="{ row }">
                <el-link @click="openDetail(row)">{{ row.name }}</el-link>
              </template>
            </el-table-column>
            <el-table-column label="所在区域" min-width="110">
              <template #default="{ row }">{{ label('risk_point', 'area', row.area) }}</template>
            </el-table-column>
            <el-table-column label="因素类别" width="90" align="center">
              <template #default="{ row }">
                <el-tag size="small" effect="plain" :type="tagType('risk_point', 'factor', row.factor)">
                  {{ label('risk_point', 'factor', row.factor) }}
                </el-tag>
              </template>
            </el-table-column>
            <el-table-column prop="d_value" label="D值" width="80" align="right" />
            <el-table-column label="四色等级" width="100" align="center">
              <template #default="{ row }">
                <el-tag size="small" :type="tagType('risk_point', 'level', row.level)">
                  {{ label('risk_point', 'level', row.level) }}
                </el-tag>
              </template>
            </el-table-column>
            <el-table-column label="管控责任人" width="110">
              <template #default="{ row }">{{ label('risk_point', 'owner', row.owner) }}</template>
            </el-table-column>
            <el-table-column label="操作" width="120" fixed="right">
              <template #default="{ row }">
                <template v-if="store.can('risk.edit')">
                  <el-button link type="primary" @click="openEdit(row)">编辑</el-button>
                  <el-button link type="danger" @click="onDelete(row)">删除</el-button>
                </template>
                <span v-else style="color: var(--el-text-color-secondary)">—</span>
              </template>
            </el-table-column>
          </HsTable>
        </el-card>
      </el-col>

      <el-col :xs="24" :lg="6">
        <el-card shadow="never" header="四色风险分布（总图）">
          <div v-for="d in dist" :key="d.value" class="bar-row">
            <span class="bar-label">{{ d.label }}</span>
            <el-progress
              class="bar-main"
              :percentage="total ? Math.round((d.count / total) * 100) : 0"
              :color="levelColor[d.value] || 'var(--el-color-info)'"
              :stroke-width="12"
            />
            <span class="bar-count">{{ d.count }}</span>
          </div>
          <div class="bar-total">共 {{ total }} 个风险点，按 D 值自动分级</div>
        </el-card>

        <el-card shadow="never" header="部门分布详图" style="margin-top: 16px">
          <el-table :data="deptStats" size="small">
            <el-table-column prop="dept" label="部门" min-width="90" show-overflow-tooltip />
            <el-table-column v-for="lv in LEVELS" :key="lv" align="center" width="46">
              <template #header>
                <el-tag size="small" effect="plain" :type="tagType('risk_point', 'level', lv)">{{ levelShort[lv] }}</el-tag>
              </template>
              <template #default="{ row }">{{ row[lv] }}</template>
            </el-table-column>
          </el-table>
        </el-card>
      </el-col>
    </el-row>

    <el-drawer v-model="drawer" title="风险点详情" size="420px">
      <el-descriptions v-if="current" :column="1" border>
        <el-descriptions-item label="编号">{{ current.code }}</el-descriptions-item>
        <el-descriptions-item label="风险点名称">{{ current.name }}</el-descriptions-item>
        <el-descriptions-item label="所在区域">{{ label('risk_point', 'area', current.area) }}</el-descriptions-item>
        <el-descriptions-item label="事故类型">{{ current.accident_type || '—' }}</el-descriptions-item>
        <el-descriptions-item label="因素类别">{{ label('risk_point', 'factor', current.factor) }}</el-descriptions-item>
        <el-descriptions-item label="评价方法">{{ label('risk_point', 'method', current.method) }}</el-descriptions-item>
        <el-descriptions-item label="D值">{{ current.d_value }}</el-descriptions-item>
        <el-descriptions-item label="四色等级">
          <el-tag :type="tagType('risk_point', 'level', current.level)">{{ label('risk_point', 'level', current.level) }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="管控责任人">{{ label('risk_point', 'owner', current.owner) }}</el-descriptions-item>
      </el-descriptions>
      <template v-if="current && store.can('risk.edit')" #footer>
        <el-button type="primary" @click="openEdit(current)">编辑</el-button>
      </template>
    </el-drawer>

    <el-dialog v-model="dialog" :title="editing != null ? '编辑风险点' : '新建风险点'" width="560px">
      <el-form ref="formRef" :model="form" :rules="rules" label-width="120px">
        <el-form-item label="编号" prop="code">
          <el-input v-model="form.code" placeholder="如 FX-013" />
        </el-form-item>
        <el-form-item label="风险点名称" prop="name">
          <el-input v-model="form.name" placeholder="请输入风险点名称" />
        </el-form-item>
        <el-form-item label="所在区域" prop="area">
          <DeptPicker v-model="form.area" />
        </el-form-item>
        <el-form-item label="事故类型">
          <el-input v-model="form.accident_type" placeholder="如 机械伤害、触电" />
        </el-form-item>
        <el-form-item label="因素类别" prop="factor">
          <el-select v-model="form.factor" style="width: 100%">
            <el-option v-for="o in factorOpts" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item label="评价方法" prop="method">
          <el-select v-model="form.method" style="width: 100%" @change="onMethodChange">
            <el-option v-for="o in methodOpts" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item v-if="form.method === 'LEC'" label="LEC 参数">
          <el-space>
            <el-input-number v-model="form.L" :min="1" :max="10" controls-position="right" placeholder="L" style="width: 100px" />
            <el-input-number v-model="form.E" :min="1" :max="10" controls-position="right" placeholder="E" style="width: 100px" />
            <el-input-number v-model="form.C" :min="1" :max="100" controls-position="right" placeholder="C" style="width: 110px" />
          </el-space>
        </el-form-item>
        <el-form-item v-else-if="form.method === 'LS'" label="LS 参数">
          <el-space>
            <el-input-number v-model="form.L" :min="1" :max="10" controls-position="right" placeholder="L" style="width: 100px" />
            <el-input-number v-model="form.S" :min="1" :max="10" controls-position="right" placeholder="S" style="width: 100px" />
          </el-space>
        </el-form-item>
        <el-form-item v-else-if="form.method" label="D值">
          <el-input-number v-model="form.d_value" :min="1" controls-position="right" style="width: 160px" />
        </el-form-item>
        <el-form-item label="等级（自动）">
          <el-tag v-if="levelFromD" :type="tagType('risk_point', 'level', levelFromD)">
            {{ label('risk_point', 'level', levelFromD) }}
          </el-tag>
          <span v-else style="color: var(--el-text-color-secondary)">填写评价参数后自动分级</span>
        </el-form-item>
        <el-form-item label="管控责任人" prop="owner">
          <UserPicker v-model="form.owner" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialog = false">取消</el-button>
        <el-button type="primary" @click="submit">保存</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import type { FormInstance, FormRules } from 'element-plus'
import { useHsStore } from '@/hs'
import {
  rows, options, label, tagType, pageOf, insert, update, remove, countBy,
  type Row,
} from '@/proto/data'

const store = useHsStore()

const table = ref<{ reload: () => void } | null>(null)
const query = reactive<Record<string, string>>({ area: '', level: '', factor: '' })
const applied = ref<Record<string, unknown>>({})
const fetch = (q: Record<string, unknown>) => pageOf<Row>(rows('risk_point'), q)

const areaOpts = options('risk_point', 'area')
const levelOpts = options('risk_point', 'level')
const factorOpts = options('risk_point', 'factor')
const methodOpts = options('risk_point', 'method')

const search = () => {
  applied.value = Object.fromEntries(Object.entries(query).filter(([, v]) => v !== ''))
}
const reset = () => {
  query.area = ''
  query.level = ''
  query.factor = ''
  applied.value = {}
}

const allRows = computed(() => rows('risk_point'))
const total = computed(() => allRows.value.length)
const dist = computed(() => countBy('risk_point', 'level'))
const LEVELS = ['red', 'orange', 'yellow', 'blue'] as const
const levelColor: Record<string, string> = {
  red: 'var(--el-color-danger)',
  orange: 'var(--el-color-warning)',
  yellow: 'var(--el-color-warning-light-3)',
  blue: 'var(--el-color-primary)',
}
const levelShort: Record<string, string> = { red: '红', orange: '橙', yellow: '黄', blue: '蓝' }

const deptStats = computed(() => {
  const map = new Map<string, Record<string, number>>()
  for (const r of allRows.value) {
    const area = label('risk_point', 'area', r.area)
    const m = map.get(area) ?? { red: 0, orange: 0, yellow: 0, blue: 0 }
    m[String(r.level)] = (m[String(r.level)] ?? 0) + 1
    map.set(area, m)
  }
  return [...map.entries()].map(([dept, m]) => ({ dept, ...m }))
})

const drawer = ref(false)
const current = ref<Row | null>(null)
const openDetail = (row: Row) => {
  current.value = row
  drawer.value = true
}

const dialog = ref(false)
const editing = ref<number | null>(null)
const formRef = ref<FormInstance | null>(null)
const form = reactive({
  code: '',
  name: '',
  area: null as number | null,
  accident_type: '',
  factor: '',
  method: '',
  L: null as number | null,
  E: null as number | null,
  C: null as number | null,
  S: null as number | null,
  d_value: null as number | null,
  owner: null as number | null,
})

const rules: FormRules = {
  code: [{ required: true, message: '请输入编号', trigger: 'blur' }],
  name: [{ required: true, message: '请输入风险点名称', trigger: 'blur' }],
  area: [{ required: true, message: '请选择所在区域', trigger: 'change' }],
  factor: [{ required: true, message: '请选择因素类别', trigger: 'change' }],
  method: [{ required: true, message: '请选择评价方法', trigger: 'change' }],
  owner: [{ required: true, message: '请选择管控责任人', trigger: 'change' }],
}

const dValue = computed<number | null>(() => {
  if (form.method === 'LEC') {
    return form.L != null && form.E != null && form.C != null ? form.L * form.E * form.C : null
  }
  if (form.method === 'LS') {
    return form.L != null && form.S != null ? form.L * form.S : null
  }
  return form.d_value
})
const levelFromD = computed(() => {
  const d = dValue.value
  if (d == null) return ''
  if (d >= 320) return 'red'
  if (d >= 160) return 'orange'
  if (d >= 70) return 'yellow'
  return 'blue'
})
const onMethodChange = () => {
  form.L = null
  form.E = null
  form.C = null
  form.S = null
  form.d_value = null
}

const openEdit = (row?: Row) => {
  drawer.value = false
  editing.value = row ? row.id : null
  Object.assign(form, {
    code: row?.code ?? '',
    name: row?.name ?? '',
    area: (row?.area ?? null) as number | null,
    accident_type: row?.accident_type ?? '',
    factor: row?.factor ?? '',
    method: row?.method ?? '',
    L: null,
    E: null,
    C: null,
    S: null,
    d_value: row?.d_value ?? null,
    owner: (row?.owner ?? null) as number | null,
  })
  dialog.value = true
}

const submit = () => {
  formRef.value?.validate((ok) => {
    if (!ok) return
    if (dValue.value == null) {
      ElMessage.warning('请完善评价参数后再保存')
      return
    }
    const data = {
      code: form.code,
      name: form.name,
      area: form.area,
      accident_type: form.accident_type,
      factor: form.factor,
      method: form.method,
      d_value: dValue.value,
      level: levelFromD.value,
      owner: form.owner,
    }
    if (editing.value != null) {
      update('risk_point', editing.value, data)
      ElMessage.success('风险点已更新')
    } else {
      insert('risk_point', data)
      ElMessage.success('风险点已新建')
    }
    dialog.value = false
    table.value?.reload()
  })
}

const onDelete = (row: Row) => {
  ElMessageBox.confirm(`确定删除风险点「${row.name}」吗？`, '删除确认', { type: 'warning' })
    .then(() => {
      remove('risk_point', row.id)
      ElMessage.success('已删除')
      table.value?.reload()
    })
    .catch(() => {})
}

const onPublish = () => {
  ElMessageBox.confirm(
    `将按四色等级为 ${total.value} 个风险点生成岗位分级管控清单，发布后各岗位可见对应管控措施。是否发布？`,
    '发布清单',
    { type: 'warning', confirmButtonText: '发布', cancelButtonText: '取消' },
  )
    .then(() => {
      ElMessage.success('岗位分级管控清单已发布')
    })
    .catch(() => {})
}
</script>

<style scoped>
.bar-row {
  display: flex;
  align-items: center;
  margin-bottom: 12px;
}
.bar-row:last-of-type {
  margin-bottom: 0;
}
.bar-label {
  width: 64px;
  flex-shrink: 0;
  color: var(--el-text-color-regular);
  font-size: 13px;
}
.bar-main {
  flex: 1;
}
.bar-count {
  width: 28px;
  text-align: right;
  flex-shrink: 0;
  color: var(--el-text-color-secondary);
  font-size: 13px;
}
.bar-total {
  margin-top: 12px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
</style>
