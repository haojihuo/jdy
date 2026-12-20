<template>
  <HsPage title="我的待办" description="按当前登录人过滤的个人任务中心，按整改期限升序排列，逾期单据红色标记">
    <el-card shadow="never">
      <el-tabs v-model="activeTab" @tab-change="onTabChange">
        <el-tab-pane v-for="t in tabs" :key="t.key" :name="t.key">
          <template #label>
            <span>{{ t.label }}</span>
            <el-badge class="tab-badge" :value="counts[t.key] || 0" type="danger" :hidden="!counts[t.key]" />
          </template>
        </el-tab-pane>
      </el-tabs>

      <el-form inline :model="filterForm" @submit.prevent>
        <el-form-item label="状态">
          <el-select v-model="filterForm.status" clearable placeholder="全部状态" style="width: 160px">
            <el-option v-for="o in statusOptions" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="onSearch">查询</el-button>
          <el-button @click="onReset">重置</el-button>
        </el-form-item>
      </el-form>

      <HsTable ref="table" :fetch="query" :params="applied">
        <el-table-column prop="no" label="单号" width="140" />
        <el-table-column label="隐患描述" min-width="240">
          <template #default="{ row }">
            <el-link type="primary" :underline="false" @click="openDetail(row)">{{ row.title }}</el-link>
          </template>
        </el-table-column>
        <el-table-column label="整改责任人" width="110">
          <template #default="{ row }">{{ userName(row.resp_user) }}</template>
        </el-table-column>
        <el-table-column prop="deadline" label="整改期限" width="110" sortable />
        <el-table-column label="剩余天数" width="170">
          <template #default="{ row }">
            <template v-if="isOverdue(row)">
              <el-tag type="danger" effect="dark" size="small">已逾期</el-tag>
              <span class="overdue-text">{{ overdueDays(row) }} 天</span>
            </template>
            <span v-else :class="{ urgent: remainDays(row) <= 3 }">剩余 {{ remainDays(row) }} 天</span>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="110">
          <template #default="{ row }">
            <el-tag v-if="activeTab === 'approve'" type="warning">{{ isDelay(row) ? '延期申请' : '治理方案审批' }}</el-tag>
            <el-tag v-else :type="tagType('hazard', 'status', row.status)">{{ label('hazard', 'status', row.status) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="180" fixed="right">
          <template #default="{ row }">
            <el-button v-if="activeTab === 'accept'" v-can="'hazard.accept'" type="primary" link @click="acceptRow(row)">受理</el-button>
            <el-button v-if="activeTab === 'rectify'" v-can="'hazard.rectify'" type="primary" text bg @click="openRectify(row)">整改提交</el-button>
            <template v-if="activeTab === 'review'">
              <el-button v-can="'hazard.review'" type="primary" link @click="openReview(row, 'pass')">复查通过</el-button>
              <el-button v-can="'hazard.review'" type="danger" plain @click="openReview(row, 'return')">退回</el-button>
            </template>
            <el-button v-if="activeTab === 'approve'" v-can="'hazard.delay_approve'" type="primary" link @click="openApprove(row)">审批</el-button>
            <el-button v-if="activeTab === 'mine'" type="primary" link @click="openDetail(row)">查看进度</el-button>
          </template>
        </el-table-column>
      </HsTable>
    </el-card>

    <el-dialog v-model="rectifyVisible" :title="'整改提交 - ' + rectForm.no" width="540px">
      <el-form ref="rectFormRef" :model="rectForm" :rules="rectRules" label-width="120px">
        <el-form-item label="隐患描述">{{ rectForm.title }}</el-form-item>
        <el-form-item label="整改说明" prop="desc">
          <el-input v-model="rectForm.desc" type="textarea" :rows="3" placeholder="请填写整改措施与完成情况" />
        </el-form-item>
        <el-form-item label="整改后照片" prop="files">
          <el-upload v-model:file-list="rectForm.files" :auto-upload="false" list-type="picture-card" :limit="4">
            <IconPlus />
          </el-upload>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="rectifyVisible = false">取消</el-button>
        <el-button type="primary" @click="submitRectify">提交复查</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="reviewVisible" :title="'复查 - ' + reviewForm.no" width="480px">
      <el-form ref="reviewFormRef" :model="reviewForm" :rules="reviewRules" label-width="120px">
        <el-form-item label="复查结论" prop="result">
          <el-radio-group v-model="reviewForm.result">
            <el-radio value="pass">复查通过</el-radio>
            <el-radio value="return">退回整改</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="复查意见" prop="opinion">
          <el-input v-model="reviewForm.opinion" type="textarea" :rows="3" placeholder="请填写复查意见" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="reviewVisible = false">取消</el-button>
        <el-button type="primary" @click="submitReview">确认</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="approveVisible" :title="'延期审批 - ' + approveForm.no" width="520px">
      <el-alert
        v-if="approveForm.major"
        type="warning"
        :closable="false"
        show-icon
        title="重大隐患治理延期须在期限届满 10 日前提交，延期次数受限（原则上不超过一次），请结合治理进度审慎审批。"
        style="margin-bottom: 16px"
      />
      <el-form ref="approveFormRef" :model="approveForm" :rules="approveRules" label-width="120px">
        <el-form-item :label="approveForm.major ? '治理方案' : '延期申请'">{{ approveForm.title }}</el-form-item>
        <el-form-item label="审批结论" prop="result">
          <el-radio-group v-model="approveForm.result">
            <el-radio value="agree">同意</el-radio>
            <el-radio value="reject">不同意</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="审批意见" prop="opinion">
          <el-input v-model="approveForm.opinion" type="textarea" :rows="3" placeholder="请填写审批意见" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="approveVisible = false">取消</el-button>
        <el-button type="primary" @click="submitApprove">确认审批</el-button>
      </template>
    </el-dialog>

    <el-drawer v-model="detailVisible" :title="detailRow?.no" size="480px">
      <el-descriptions v-if="detailRow" :column="1" border>
        <el-descriptions-item label="单号">{{ detailRow.no }}</el-descriptions-item>
        <el-descriptions-item label="隐患描述">{{ detailRow.title }}</el-descriptions-item>
        <el-descriptions-item label="区域部位">{{ detailRow.area }}</el-descriptions-item>
        <el-descriptions-item label="来源">
          <el-tag :type="tagType('hazard', 'source', detailRow.source)">{{ label('hazard', 'source', detailRow.source) }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="分类">{{ label('hazard', 'category', detailRow.category) }}</el-descriptions-item>
        <el-descriptions-item label="等级">
          <el-tag :type="tagType('hazard', 'level', detailRow.level)">{{ label('hazard', 'level', detailRow.level) }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="状态">
          <el-tag :type="tagType('hazard', 'status', detailRow.status)">{{ label('hazard', 'status', detailRow.status) }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="上报人">{{ userName(detailRow.reporter) }}</el-descriptions-item>
        <el-descriptions-item label="责任部门">{{ deptName(detailRow.resp_dept) }}</el-descriptions-item>
        <el-descriptions-item label="整改责任人">{{ userName(detailRow.resp_user) }}</el-descriptions-item>
        <el-descriptions-item label="整改期限">
          {{ detailRow.deadline }}
          <el-tag v-if="isOverdue(detailRow)" type="danger" size="small" style="margin-left: 8px">已逾期</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="关联风险点">{{ detailRow.risk_point }}</el-descriptions-item>
        <el-descriptions-item label="现场照片">{{ detailRow.photos }}</el-descriptions-item>
      </el-descriptions>
    </el-drawer>
  </HsPage>
</template>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { ElMessage } from 'element-plus'
import type { FormInstance, FormRules, UploadUserFile } from 'element-plus'
import { useHsStore } from '@/hs'
import { rows, pageOf, options, label, tagType, userName, deptName, update, type Row } from '@/proto/data'

const store = useHsStore()
const table = ref<{ reload: () => void } | null>(null)
const refreshKey = ref(0)

const tabs = [
  { key: 'accept', label: '待受理' },
  { key: 'rectify', label: '待整改' },
  { key: 'review', label: '待复查' },
  { key: 'approve', label: '待审批' },
  { key: 'mine', label: '我的上报' },
]
const statusOptions = options('hazard', 'status')

function isDelay(r: Row): boolean {
  return String(r.no).startsWith('YQ-')
}
function isApprovalRow(r: Row): boolean {
  return isDelay(r) || r.level === 'major'
}

function countFor(key: string): number {
  void refreshKey.value
  const all = rows('hazard')
  const uid = store.user?.user_id
  if (key === 'accept') return all.filter((r) => r.status === 'pending' && !isApprovalRow(r)).length
  if (key === 'rectify') return all.filter((r) => r.status === 'rectifying' && !isDelay(r) && Number(r.resp_user) === uid).length
  if (key === 'review') return all.filter((r) => r.status === 'reviewing').length
  if (key === 'approve') return all.filter((r) => r.status === 'pending' && isApprovalRow(r)).length
  return all.filter((r) => Number(r.reporter) === uid).length
}

const counts = computed<Record<string, number>>(() => {
  const result: Record<string, number> = {}
  for (const t of tabs) result[t.key] = countFor(t.key)
  return result
})

// 进入页面时默认激活角标数量最多的页签，避免落在空页签上
function initTab(): string {
  let best = tabs[0].key
  let bestN = -1
  for (const t of tabs) {
    const n = countFor(t.key)
    if (n > bestN) {
      bestN = n
      best = t.key
    }
  }
  return best
}
const activeTab = ref(initTab())

const filterForm = reactive({ status: '' })
const applied = reactive<Record<string, unknown>>({ tab: activeTab.value, status: '' })

function dayDiff(deadline: string): number {
  const end = new Date(deadline + 'T23:59:59').getTime()
  return Math.ceil((end - Date.now()) / 86400000)
}
function isOverdue(r: Row): boolean {
  return !!r.overdue || dayDiff(String(r.deadline)) < 0
}
function overdueDays(r: Row): number {
  return Math.abs(Math.min(dayDiff(String(r.deadline)), 0))
}
function remainDays(r: Row): number {
  return Math.max(dayDiff(String(r.deadline)), 0)
}

async function query(q: Record<string, unknown>) {
  const all = rows('hazard')
  const uid = store.user?.user_id
  const tab = String(q.tab ?? 'rectify')
  let list: Row[] = []
  if (tab === 'accept') {
    list = all.filter((r) => r.status === 'pending' && !isApprovalRow(r))
  } else if (tab === 'rectify') {
    list = all.filter((r) => r.status === 'rectifying' && !isDelay(r) && Number(r.resp_user) === uid)
  } else if (tab === 'review') {
    list = all.filter((r) => r.status === 'reviewing')
  } else if (tab === 'approve') {
    list = all.filter((r) => r.status === 'pending' && isApprovalRow(r))
  } else {
    list = all.filter((r) => Number(r.reporter) === uid)
  }
  if (q.status) list = list.filter((r) => r.status === q.status)
  list = [...list].sort((a, b) => String(a.deadline).localeCompare(String(b.deadline)))
  return pageOf(list, { page: q.page, page_size: q.page_size })
}

function onTabChange(name: string | number) {
  activeTab.value = String(name)
  filterForm.status = ''
  applied.tab = activeTab.value
  applied.status = ''
  table.value?.reload()
}
function onSearch() {
  applied.status = filterForm.status
  table.value?.reload()
}
function onReset() {
  filterForm.status = ''
  applied.status = ''
  table.value?.reload()
}
function refresh() {
  refreshKey.value++
  table.value?.reload()
}

const detailVisible = ref(false)
const detailRow = ref<Row | null>(null)
function openDetail(r: Row) {
  detailRow.value = r
  detailVisible.value = true
}

function acceptRow(r: Row) {
  update('hazard', r.id, { status: 'rectifying' })
  ElMessage.success('已受理，转入整改流程')
  refresh()
}

const rectifyVisible = ref(false)
const rectFormRef = ref<FormInstance | null>(null)
const rectForm = reactive<{ id: number; no: string; title: string; desc: string; files: UploadUserFile[] }>({
  id: 0, no: '', title: '', desc: '', files: [],
})
const rectRules: FormRules = {
  desc: [{ required: true, message: '请填写整改说明', trigger: 'blur' }],
  files: [{
    validator: (_r, _v, cb) => (rectForm.files.length ? cb() : cb(new Error('请上传整改后照片'))),
    trigger: 'change',
  }],
}
function openRectify(r: Row) {
  rectForm.id = r.id
  rectForm.no = String(r.no)
  rectForm.title = String(r.title)
  rectForm.desc = ''
  rectForm.files = []
  rectifyVisible.value = true
}
function submitRectify() {
  rectFormRef.value?.validate((ok) => {
    if (!ok) return
    update('hazard', rectForm.id, {
      status: 'reviewing',
      photos: rectForm.files.map((f) => f.name).join(','),
    })
    rectifyVisible.value = false
    ElMessage.success('整改已提交，等待复查')
    refresh()
  })
}

const reviewVisible = ref(false)
const reviewFormRef = ref<FormInstance | null>(null)
const reviewForm = reactive<{ id: number; no: string; result: string; opinion: string }>({
  id: 0, no: '', result: 'pass', opinion: '',
})
const reviewRules: FormRules = {
  result: [{ required: true, message: '请选择复查结论', trigger: 'change' }],
  opinion: [{ required: true, message: '请填写复查意见', trigger: 'blur' }],
}
function openReview(r: Row, result: string) {
  reviewForm.id = r.id
  reviewForm.no = String(r.no)
  reviewForm.result = result
  reviewForm.opinion = ''
  reviewVisible.value = true
}
function submitReview() {
  reviewFormRef.value?.validate((ok) => {
    if (!ok) return
    update('hazard', reviewForm.id, { status: reviewForm.result === 'pass' ? 'closed' : 'rectifying' })
    reviewVisible.value = false
    ElMessage.success(reviewForm.result === 'pass' ? '复查通过，隐患已闭环' : '已退回整改责任人')
    refresh()
  })
}

const approveVisible = ref(false)
const approveFormRef = ref<FormInstance | null>(null)
const approveForm = reactive<{ id: number; no: string; title: string; major: boolean; result: string; opinion: string }>({
  id: 0, no: '', title: '', major: false, result: 'agree', opinion: '',
})
const approveRules: FormRules = {
  result: [{ required: true, message: '请选择审批结论', trigger: 'change' }],
  opinion: [{ required: true, message: '请填写审批意见', trigger: 'blur' }],
}
function openApprove(r: Row) {
  approveForm.id = r.id
  approveForm.no = String(r.no)
  approveForm.title = String(r.title)
  approveForm.major = isApprovalRow(r)
  approveForm.result = 'agree'
  approveForm.opinion = ''
  approveVisible.value = true
}
function submitApprove() {
  approveFormRef.value?.validate((ok) => {
    if (!ok) return
    if (approveForm.result === 'agree') {
      update('hazard', approveForm.id, { status: approveForm.no.startsWith('YQ-') ? 'closed' : 'rectifying' })
      ElMessage.success('审批通过')
    } else {
      update('hazard', approveForm.id, { status: 'voided' })
      ElMessage.success('已退回该申请')
    }
    approveVisible.value = false
    refresh()
  })
}
</script>

<style scoped>
.tab-badge {
  margin-left: 6px;
  vertical-align: middle;
}
.urgent {
  color: var(--el-color-warning);
  font-weight: 600;
}
.overdue-text {
  color: var(--el-color-danger);
  font-weight: 600;
  margin-left: 6px;
}
</style>
