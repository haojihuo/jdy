<template>
  <HsPage title="我的待办" description="按当前登录人过滤的个人任务中心：待整改、待复查、待审批与我的上报，按整改期限升序排列。">
    <template #actions>
      <el-button @click="refresh"><IconRefresh style="margin-right:4px" />刷新</el-button>
    </template>

    <el-card shadow="never">
      <el-tabs v-model="activeTab">
        <el-tab-pane v-for="t in tabList" :key="t.key" :name="t.key">
          <template #label>
            <el-badge :value="tabCounts[t.key]" :hidden="!tabCounts[t.key]" type="primary">{{ t.label }}</el-badge>
          </template>
        </el-tab-pane>
      </el-tabs>

      <el-form inline :style="{ marginBottom: '12px' }" @submit.prevent>
        <el-form-item label="状态">
          <el-select v-model="statusDraft" clearable placeholder="全部状态" style="width: 180px">
            <el-option v-for="o in statusOpts" :key="o.value" :label="o.label" :value="o.value" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button type="primary" @click="applyFilter"><IconSearch style="margin-right:4px" />查询</el-button>
          <el-button @click="resetFilter">重置</el-button>
        </el-form-item>
      </el-form>

      <HsTable ref="table" :fetch="fetch" :params="applied">
        <el-table-column prop="no" label="单号" width="150" />
        <el-table-column label="隐患描述" min-width="260" show-overflow-tooltip>
          <template #default="{ row }">
            <el-link type="primary" :underline="false" @click="openDetail(row)">{{ row.title }}</el-link>
          </template>
        </el-table-column>
        <el-table-column label="整改责任人" width="120">
          <template #default="{ row }">{{ displayName(row.resp_user) }}</template>
        </el-table-column>
        <el-table-column prop="deadline" label="整改期限" width="120" />
        <el-table-column label="剩余天数" width="120">
          <template #default="{ row }">
            <span :style="{ color: isOverdue(row) ? 'var(--el-color-danger)' : 'var(--el-text-color-regular)' }">
              {{ isOverdue(row) ? '已逾期' : `剩余 ${daysLeft(row.deadline)} 天` }}
            </span>
          </template>
        </el-table-column>
        <el-table-column label="逾期" width="80">
          <template #default="{ row }">
            <el-tag v-if="isOverdue(row)" type="danger" size="small">逾期</el-tag>
            <span v-else style="color: var(--el-text-color-secondary)">—</span>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="110">
          <template #default="{ row }">
            <el-tag :type="tagType('hazard', 'status', row.status)">{{ label('hazard', 'status', row.status) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="180" fixed="right">
          <template #default="{ row }">
            <el-button v-if="appliedTab === 'rectify'" v-can="'hazard.rectify'" type="primary" size="small" @click="openRectify(row)">整改提交</el-button>
            <el-button v-else-if="appliedTab === 'review'" v-can="'hazard.review'" size="small" @click="openReview(row)">复查/退回</el-button>
            <el-button
              v-else-if="appliedTab === 'approve'"
              v-can="isDelayRow(row) ? 'hazard.delay_approve' : 'hazard.plan_approve'"
              type="primary"
              plain
              size="small"
              @click="openApprove(row)"
            >{{ isDelayRow(row) ? '延期审批' : '方案审批' }}</el-button>
            <el-button size="small" text type="primary" @click="openDetail(row)">详情</el-button>
          </template>
        </el-table-column>
      </HsTable>
    </el-card>

    <el-dialog v-model="rectifyVisible" title="整改提交" width="540px">
      <el-alert v-if="rectifyRow" type="info" :closable="false" style="margin-bottom:16px" :title="`${rectifyRow.no} ${rectifyRow.title}`" />
      <el-form ref="rectifyFormRef" :model="rectifyForm" :rules="rectifyRules" label-width="100px">
        <el-form-item label="整改后照片" prop="photos">
          <el-upload
            :auto-upload="false"
            list-type="picture-card"
            accept="image/*"
            :file-list="rectifyFiles"
            :on-change="onPhotoChange"
            :on-remove="onPhotoRemove"
          >
            <IconPlus />
          </el-upload>
        </el-form-item>
        <el-form-item label="整改说明" prop="remark">
          <el-input v-model="rectifyForm.remark" type="textarea" :rows="4" placeholder="请描述整改措施及完成情况" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="rectifyVisible = false">取消</el-button>
        <el-button type="primary" @click="submitRectify">提交</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="reviewVisible" title="复查/退回" width="520px">
      <el-alert v-if="reviewRow" type="info" :closable="false" style="margin-bottom:16px" :title="`${reviewRow.no} ${reviewRow.title}`" />
      <el-form ref="reviewFormRef" :model="reviewForm" :rules="reviewRules" label-width="100px">
        <el-form-item label="复查结果">
          <el-radio-group v-model="reviewForm.result">
            <el-radio value="pass">复查通过</el-radio>
            <el-radio value="reject">退回整改</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="复查意见" prop="opinion">
          <el-input v-model="reviewForm.opinion" type="textarea" :rows="4" placeholder="请填写复查意见" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="reviewVisible = false">取消</el-button>
        <el-button type="primary" @click="submitReview">提交</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="approveVisible" :title="approveRow && isDelayRow(approveRow) ? '延期申请审批' : '重大隐患治理方案审批'" width="520px">
      <el-alert v-if="approveRow" type="warning" :closable="false" style="margin-bottom:16px"
        :title="`${approveRow.no} ${approveRow.title}`" :description="`整改期限：${approveRow.deadline}`" />
      <el-form ref="approveFormRef" :model="approveForm" :rules="approveRules" label-width="100px">
        <el-form-item label="审批结论">
          <el-radio-group v-model="approveForm.result">
            <el-radio value="pass">审批通过</el-radio>
            <el-radio value="reject">退回</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="审批意见" prop="opinion">
          <el-input v-model="approveForm.opinion" type="textarea" :rows="4" placeholder="请填写审批意见" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="approveVisible = false">取消</el-button>
        <el-button type="primary" @click="submitApprove">提交</el-button>
      </template>
    </el-dialog>

    <el-drawer v-model="detailVisible" title="隐患详情" size="600px">
      <template v-if="detailRow">
        <el-alert v-if="detailRow.status === 'voided'" type="error" :closable="false" title="该隐患单已作废" style="margin-bottom:16px" />
        <el-steps v-else :active="stepOf(detailRow.status)" align-center finish-status="success" style="margin-bottom:24px">
          <el-step title="待受理" />
          <el-step title="整改中" />
          <el-step title="待复查" />
          <el-step title="已闭环" />
        </el-steps>
        <el-descriptions :column="2" border>
          <el-descriptions-item label="单号">{{ detailRow.no }}</el-descriptions-item>
          <el-descriptions-item label="状态">
            <el-tag :type="tagType('hazard', 'status', detailRow.status)">{{ label('hazard', 'status', detailRow.status) }}</el-tag>
          </el-descriptions-item>
          <el-descriptions-item label="隐患描述" :span="2">{{ detailRow.title }}</el-descriptions-item>
          <el-descriptions-item label="区域部位">{{ detailRow.area }}</el-descriptions-item>
          <el-descriptions-item label="来源">{{ label('hazard', 'source', detailRow.source) }}</el-descriptions-item>
          <el-descriptions-item label="分类">{{ label('hazard', 'category', detailRow.category) }}</el-descriptions-item>
          <el-descriptions-item label="等级">
            <el-tag :type="tagType('hazard', 'level', detailRow.level)">{{ label('hazard', 'level', detailRow.level) }}</el-tag>
          </el-descriptions-item>
          <el-descriptions-item label="上报人">{{ displayName(detailRow.reporter) }}</el-descriptions-item>
          <el-descriptions-item label="责任部门">{{ deptName(detailRow.resp_dept) }}</el-descriptions-item>
          <el-descriptions-item label="整改责任人">{{ displayName(detailRow.resp_user) }}</el-descriptions-item>
          <el-descriptions-item label="整改期限">{{ detailRow.deadline }}</el-descriptions-item>
          <el-descriptions-item label="是否逾期">{{ isOverdue(detailRow) ? '是' : '否' }}</el-descriptions-item>
          <el-descriptions-item label="关联风险点" :span="2">{{ detailRow.risk_point }}</el-descriptions-item>
          <el-descriptions-item label="现场照片" :span="2">
            <template v-if="photoList.length">
              <el-tag v-for="p in photoList" :key="p" type="info" effect="plain" style="margin-right:8px">{{ p }}</el-tag>
            </template>
            <span v-else style="color: var(--el-text-color-secondary)">无</span>
          </el-descriptions-item>
        </el-descriptions>
      </template>
    </el-drawer>
  </HsPage>
</template>

<script setup lang="ts">
import { ref, reactive, computed } from 'vue'
import { ElMessage } from 'element-plus'
import { rows, update, options, label, tagType, userName, deptName } from '@/proto/data'
import { useHsStore } from '@/hs'

const store = useHsStore()
type Row = Record<string, any>
const table = ref<any>(null)
const tick = ref(0)

const me = computed<string>(() => {
  const u: any = store.user
  if (!u) return ''
  return typeof u === 'string' ? u : (u.name ?? u.id ?? '')
})
const displayName = (u: any): string => (typeof u === 'string' ? u : userName(u) || '')
const reviewerOf = (r: Row) => displayName(r.reviewer ?? r.resp_user)

const tabList = [
  { key: 'rectify', label: '待整改' },
  { key: 'review', label: '待复查' },
  { key: 'approve', label: '待审批' },
  { key: 'mine', label: '我的上报' },
]
const activeTab = ref('rectify')
const statusDraft = ref('')
const applied = computed(() => ({ tab: activeTab.value, status: statusDraft.value || undefined }))
const appliedTab = computed(() => activeTab.value)

const baseList = (tab: string): Row[] => {
  tick.value
  const all = rows('hazard') as Row[]
  if (tab === 'rectify') return all.filter(r => r.status === 'rectifying' && displayName(r.resp_user) === me.value)
  if (tab === 'review') return all.filter(r => r.status === 'reviewing' && reviewerOf(r) === me.value)
  if (tab === 'approve') return all.filter(r => String(r.no || '').startsWith('YQ-') || (r.level === 'major' && r.status === 'rectifying'))
  return all.filter(r => displayName(r.reporter) === me.value)
}

const tabCounts = computed<Record<string, number>>(() => {
  const c: Record<string, number> = {}
  tabList.forEach(t => { c[t.key] = baseList(t.key).length })
  return c
})

const statusOpts = options('hazard', 'status') as Array<{ value: string; label: string }>

const fetch = async ({ page, page_size, tab, status }: any) => {
  let list = baseList(tab || 'rectify')
  if (status) list = list.filter(r => r.status === status)
  list = [...list].sort((a, b) => String(a.deadline || '').localeCompare(String(b.deadline || '')))
  return { items: list.slice((page - 1) * page_size, page * page_size), total: list.length }
}

const daysLeft = (d: string) => Math.ceil((new Date(`${d}T23:59:59`).getTime() - Date.now()) / 86400000)
const isOverdue = (r: Row) => !!r.overdue || daysLeft(r.deadline) < 0
const isDelayRow = (r: Row) => String(r.no || '').startsWith('YQ-')

const refresh = () => { tick.value++; table.value?.reload() }
const applyFilter = () => { table.value?.reload() }
const resetFilter = () => { statusDraft.value = ''; table.value?.reload() }

const detailVisible = ref(false)
const detailRow = ref<Row | null>(null)
const openDetail = (r: Row) => { detailRow.value = r; detailVisible.value = true }
const stepOf = (s: string) => (({ pending: 0, rectifying: 1, reviewing: 2, closed: 3 } as Record<string, number>)[s] ?? 0)
const photoList = computed(() => String(detailRow.value?.photos || '').split(/[,，、;；\s]+/).filter(Boolean))

const rectifyVisible = ref(false)
const rectifyRow = ref<Row | null>(null)
const rectifyFormRef = ref()
const rectifyForm = reactive({ photos: [] as string[], remark: '' })
const rectifyFiles = ref<any[]>([])
const rectifyRules = {
  photos: [{ required: true, validator: (_r: any, _v: any, cb: (e?: Error) => void) => (rectifyForm.photos.length ? cb() : cb(new Error('请上传整改后照片'))), trigger: 'change' }],
  remark: [{ required: true, message: '请填写整改说明', trigger: 'blur' }],
}
const openRectify = (r: Row) => {
  rectifyRow.value = r
  rectifyForm.photos = []
  rectifyForm.remark = ''
  rectifyFiles.value = []
  rectifyVisible.value = true
}
const onPhotoChange = (_f: any, files: any[]) => { rectifyFiles.value = files; rectifyForm.photos = files.map(f => f.name) }
const onPhotoRemove = (_f: any, files: any[]) => { rectifyFiles.value = files; rectifyForm.photos = files.map(f => f.name) }
const submitRectify = () => {
  rectifyFormRef.value?.validate((ok: boolean) => {
    if (!ok || !rectifyRow.value) return
    update('hazard', rectifyRow.value.id, { status: 'reviewing', rectify_remark: rectifyForm.remark, rectify_photos: rectifyForm.photos.join(', ') })
    ElMessage.success('整改提交成功，已进入待复查')
    rectifyVisible.value = false
    refresh()
  })
}

const reviewVisible = ref(false)
const reviewRow = ref<Row | null>(null)
const reviewFormRef = ref()
const reviewForm = reactive({ result: 'pass', opinion: '' })
const reviewRules = { opinion: [{ required: true, message: '请填写复查意见', trigger: 'blur' }] }
const openReview = (r: Row) => { reviewRow.value = r; reviewForm.result = 'pass'; reviewForm.opinion = ''; reviewVisible.value = true }
const submitReview = () => {
  reviewFormRef.value?.validate((ok: boolean) => {
    if (!ok || !reviewRow.value) return
    const pass = reviewForm.result === 'pass'
    update('hazard', reviewRow.value.id, { status: pass ? 'closed' : 'rectifying', review_opinion: reviewForm.opinion })
    ElMessage.success(pass ? '复查通过，隐患已闭环' : '已退回整改责任人')
    reviewVisible.value = false
    refresh()
  })
}

const approveVisible = ref(false)
const approveRow = ref<Row | null>(null)
const approveFormRef = ref()
const approveForm = reactive({ result: 'pass', opinion: '' })
const approveRules = { opinion: [{ required: true, message: '请填写审批意见', trigger: 'blur' }] }
const openApprove = (r: Row) => { approveRow.value = r; approveForm.result = 'pass'; approveForm.opinion = ''; approveVisible.value = true }
const submitApprove = () => {
  approveFormRef.value?.validate((ok: boolean) => {
    if (!ok || !approveRow.value) return
    const pass = approveForm.result === 'pass'
    const r = approveRow.value
    const patch: Row = isDelayRow(r)
      ? { delay_approved: pass, delay_note: approveForm.opinion }
      : { plan_approved: pass, plan_note: approveForm.opinion }
    update('hazard', r.id, patch)
    ElMessage.success(pass ? '审批通过' : '已退回申请人，请补充材料后重新提交')
    approveVisible.value = false
    refresh()
  })
}
</script>
