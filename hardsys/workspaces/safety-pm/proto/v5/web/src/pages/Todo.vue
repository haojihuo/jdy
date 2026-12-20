<template>
  <HsPage title="我的待办" description="按当前登录人过滤的个人任务中心：待整改、待复查、待审批与我的上报进度，按整改期限升序排列。">
    <el-form inline class="filter-bar" @submit.prevent>
      <el-form-item label="状态">
        <el-select v-model="statusFilter" clearable placeholder="全部状态" style="width: 160px" @change="reloadAll">
          <el-option v-for="o in statusOptions" :key="o.value" :label="o.label" :value="o.value" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-button @click="reloadAll"><IconRefresh /> 刷新</el-button>
      </el-form-item>
    </el-form>

    <el-tabs v-model="tab">
      <el-tab-pane name="rectify">
        <template #label><span>待整改<el-tag size="small" round class="tab-badge">{{ counts.rectify }}</el-tag></span></template>
        <TodoTable ref="tRectify" tab="rectify" :fetch="fetchRectify" :params="params" @detail="openDetail" @act="openAct" />
      </el-tab-pane>
      <el-tab-pane name="review">
        <template #label><span>待复查<el-tag size="small" round class="tab-badge">{{ counts.review }}</el-tag></span></template>
        <TodoTable ref="tReview" tab="review" :fetch="fetchReview" :params="params" @detail="openDetail" @act="openAct" />
      </el-tab-pane>
      <el-tab-pane name="approve">
        <template #label><span>待审批<el-tag size="small" round class="tab-badge">{{ counts.approve }}</el-tag></span></template>
        <TodoTable ref="tApprove" tab="approve" :fetch="fetchApprove" :params="params" @detail="openDetail" @act="openAct" />
      </el-tab-pane>
      <el-tab-pane name="mine">
        <template #label><span>我的上报<el-tag size="small" round class="tab-badge">{{ counts.mine }}</el-tag></span></template>
        <TodoTable ref="tMine" tab="mine" :fetch="fetchMine" :params="params" @detail="openDetail" @act="openAct" />
      </el-tab-pane>
    </el-tabs>

    <el-drawer v-model="detailVisible" :title="current ? current.no : '隐患详情'" size="480px">
      <el-descriptions v-if="current" :column="1" border>
        <el-descriptions-item label="隐患描述">{{ current.title }}</el-descriptions-item>
        <el-descriptions-item label="区域部位">{{ current.area }}</el-descriptions-item>
        <el-descriptions-item label="来源">
          <el-tag size="small" :type="tagType('hazard', 'source', current.source)">{{ label('hazard', 'source', current.source) }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="分类">{{ label('hazard', 'category', current.category) }}</el-descriptions-item>
        <el-descriptions-item label="隐患等级">
          <el-tag size="small" :type="tagType('hazard', 'level', current.level)">{{ label('hazard', 'level', current.level) }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="风险等级">
          {{ label('hazard', 'risk_level', current.risk_level) }}
        </el-descriptions-item>
        <el-descriptions-item label="状态">
          <el-tag size="small" :type="tagType('hazard', 'status', current.status)">{{ label('hazard', 'status', current.status) }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="上报人">{{ userName(current.reporter) }}</el-descriptions-item>
        <el-descriptions-item label="责任部门">{{ deptName(current.resp_dept) }}</el-descriptions-item>
        <el-descriptions-item label="整改责任人">{{ userName(current.resp_user) }}</el-descriptions-item>
        <el-descriptions-item label="整改期限">{{ fmtDate(current.deadline) }}</el-descriptions-item>
        <el-descriptions-item label="是否逾期">{{ current.overdue ? '是' : '否' }}</el-descriptions-item>
        <el-descriptions-item label="关联风险点">{{ current.risk_point }}</el-descriptions-item>
        <el-descriptions-item label="现场照片">{{ current.photos }}</el-descriptions-item>
      </el-descriptions>
    </el-drawer>

    <el-dialog v-model="actVisible" :title="actTitle" width="520px">
      <el-form ref="formRef" :model="form" :rules="rules" label-width="120px">
        <el-form-item label="单号"><span>{{ current?.no }}</span></el-form-item>
        <template v-if="actKind === 'rectify'">
          <el-form-item label="整改说明" prop="note">
            <el-input v-model="form.note" type="textarea" :rows="3" placeholder="请填写整改措施与完成情况" />
          </el-form-item>
          <el-form-item label="整改后照片" prop="photos">
            <el-input v-model="form.photos" placeholder="模拟上传：填写照片文件名，多个用逗号分隔" />
          </el-form-item>
        </template>
        <template v-else-if="actKind === 'review'">
          <el-form-item label="复查结果" prop="result">
            <el-radio-group v-model="form.result">
              <el-radio value="pass">通过并闭环</el-radio>
              <el-radio value="reject">退回整改</el-radio>
            </el-radio-group>
          </el-form-item>
          <el-form-item label="复查意见" prop="note">
            <el-input v-model="form.note" type="textarea" :rows="3" placeholder="请填写复查意见" />
          </el-form-item>
        </template>
        <template v-else>
          <el-form-item label="申请类型"><el-tag size="small">{{ approveType }}</el-tag></el-form-item>
          <el-form-item label="审批结论" prop="result">
            <el-radio-group v-model="form.result">
              <el-radio value="pass">同意</el-radio>
              <el-radio value="reject">驳回</el-radio>
            </el-radio-group>
          </el-form-item>
          <el-form-item label="审批意见" prop="note">
            <el-input v-model="form.note" type="textarea" :rows="3" placeholder="重大隐患延期由分管领导审批，FL-04 届满10日前提交、次数受限" />
          </el-form-item>
        </template>
      </el-form>
      <template #footer>
        <el-button @click="actVisible = false">取消</el-button>
        <el-button type="primary" @click="submitAct">提交</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { ElMessage } from 'element-plus'
import type { FormInstance } from 'element-plus'
import { rows, pageOf, options, label, tagType, userName, deptName, update } from '@/proto/data'
import type { Row } from '@/proto/data'
import { useHsStore, fmtDate } from '@/hs'
import TodoTable from './todo/TodoTable.vue'

const store = useHsStore()
const tab = ref('rectify')
const statusFilter = ref('')
const ver = ref(0)

const statusOptions = options('hazard', 'status')

const params = computed<Record<string, unknown>>(() => {
  const p: Record<string, unknown> = {}
  if (statusFilter.value) p.status = statusFilter.value
  return p
})

const matchUser = (v: unknown) => v === store.user?.user_id || v === store.user?.name
const reviewAll = computed(() => store.isAdmin || store.scope('hazard.review') === 'all')
const approveAll = computed(() => store.isAdmin || store.scope('hazard.delay_approve') === 'all' || store.scope('hazard.plan_approve') === 'all')

function applyBase(list: Row[]): Row[] {
  const out = statusFilter.value ? list.filter(r => r.status === statusFilter.value) : list.slice()
  return out.sort((a, b) => String(a.deadline ?? '').localeCompare(String(b.deadline ?? '')))
}
function makeFetch(list: Row[]) {
  return (q: Record<string, unknown>) => pageOf(applyBase(list), { page: q.page, page_size: q.page_size })
}

const isApproveRow = (r: Row) => {
  const no = String(r.no ?? '')
  const active = r.status !== 'closed' && r.status !== 'voided'
  return active && (no.startsWith('YQ-') || (r.level === 'major' && r.status === 'rectifying'))
}

const fetchRectify = (q: Record<string, unknown>) => makeFetch(rows('hazard').filter(r => r.status === 'rectifying' && matchUser(r.resp_user)))(q)
const fetchReview = (q: Record<string, unknown>) => makeFetch(rows('hazard').filter(r => r.status === 'reviewing' && (reviewAll.value || matchUser(r.reporter))))(q)
const fetchApprove = (q: Record<string, unknown>) => makeFetch(rows('hazard').filter(r => (approveAll.value || matchUser(r.resp_user)) && isApproveRow(r)))(q)
const fetchMine = (q: Record<string, unknown>) => makeFetch(rows('hazard').filter(r => matchUser(r.reporter)))(q)

const counts = computed(() => {
  ver.value
  const all = rows('hazard')
  return {
    rectify: all.filter(r => r.status === 'rectifying' && matchUser(r.resp_user)).length,
    review: all.filter(r => r.status === 'reviewing' && (reviewAll.value || matchUser(r.reporter))).length,
    approve: all.filter(r => (approveAll.value || matchUser(r.resp_user)) && isApproveRow(r)).length,
    mine: all.filter(r => matchUser(r.reporter)).length
  }
})

const tRectify = ref<{ reload: () => void } | null>(null)
const tReview = ref<{ reload: () => void } | null>(null)
const tApprove = ref<{ reload: () => void } | null>(null)
const tMine = ref<{ reload: () => void } | null>(null)
function reloadAll() {
  tRectify.value?.reload()
  tReview.value?.reload()
  tApprove.value?.reload()
  tMine.value?.reload()
}

const detailVisible = ref(false)
const current = ref<Row | null>(null)
function openDetail(row: Row) {
  current.value = row
  detailVisible.value = true
}

type ActKind = 'rectify' | 'review' | 'approve'
const actVisible = ref(false)
const actKind = ref<ActKind>('rectify')
const formRef = ref<FormInstance | null>(null)
const form = ref({ note: '', photos: '', result: 'pass' })
const actTitle = computed(() => (actKind.value === 'rectify' ? '整改提交' : actKind.value === 'review' ? '复查 / 退回' : '延期 / 方案审批'))
const approveType = computed(() => (current.value && String(current.value.no ?? '').startsWith('YQ-') ? '延期申请' : '重大隐患治理方案'))
const rules = {
  note: [{ required: true, message: '请填写相关说明', trigger: 'blur' }],
  photos: [{ required: true, message: '请填写整改后照片', trigger: 'blur' }],
  result: [{ required: true, message: '请选择结论', trigger: 'change' }]
}

function openAct(row: Row, kind: ActKind) {
  current.value = row
  actKind.value = kind
  form.value = { note: '', photos: '', result: 'pass' }
  actVisible.value = true
}

async function submitAct() {
  const row = current.value
  if (!row) return
  const ok = await formRef.value?.validate().then(() => true).catch(() => false)
  if (!ok) return
  if (actKind.value === 'rectify') {
    update('hazard', row.id, { status: 'reviewing', rectify_note: form.value.note, rectify_photos: form.value.photos })
    ElMessage.success('整改提交成功，已进入待复查')
  } else if (actKind.value === 'review') {
    const pass = form.value.result === 'pass'
    update('hazard', row.id, { status: pass ? 'closed' : 'rectifying', review_note: form.value.note })
    ElMessage.success(pass ? '复查通过，隐患已闭环' : '已退回整改责任人继续整改')
  } else {
    const pass = form.value.result === 'pass'
    const patch: Record<string, unknown> = { approve_note: form.value.note, approve_result: pass ? 'approved' : 'rejected' }
    if (pass && String(row.no ?? '').startsWith('YQ-')) {
      const d = new Date(String(row.deadline ?? ''))
      if (!isNaN(d.getTime())) {
        d.setDate(d.getDate() + 15)
        patch.deadline = d.toISOString().slice(0, 10)
      }
    }
    update('hazard', row.id, patch)
    ElMessage.success(pass ? '审批同意，已更新整改期限' : '已驳回该申请')
  }
  actVisible.value = false
  ver.value++
  reloadAll()
}
</script>

<style scoped>
.filter-bar {
  margin-bottom: 4px;
}
.tab-badge {
  margin-left: 6px;
}
</style>
