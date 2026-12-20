<template>
  <HsPage title="我的待办" description="按当前登录人过滤的个人任务中心：待整改、待复查、待审批与我的上报">
    <template #actions>
      <el-button @click="goLedger"><IconTickets /> 隐患台账</el-button>
    </template>

    <el-card shadow="never">
      <el-tabs v-model="tab">
        <el-tab-pane name="rectify"><template #label>待整改（{{ counts.rectify }}）</template></el-tab-pane>
        <el-tab-pane name="review"><template #label>待复查（{{ counts.review }}）</template></el-tab-pane>
        <el-tab-pane name="approve"><template #label>待审批（{{ counts.approve }}）</template></el-tab-pane>
        <el-tab-pane name="mine"><template #label>我的上报（{{ counts.mine }}）</template></el-tab-pane>
      </el-tabs>

      <el-form inline class="filter-bar">
        <el-form-item label="状态">
          <el-select v-model="applied.status" clearable placeholder="全部状态" style="width: 180px" @change="reload">
            <el-option v-for="o in statusOptions" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item>
          <el-button @click="resetFilter">重置</el-button>
        </el-form-item>
      </el-form>

      <HsTable ref="table" :fetch="fetch" :params="applied">
        <el-table-column prop="no" label="单号" width="150">
          <template #default="{ row }">
            <el-link type="primary" @click="openDetail(row)">{{ row.no }}</el-link>
          </template>
        </el-table-column>
        <el-table-column label="隐患描述" min-width="240">
          <template #default="{ row }">{{ row.title }}</template>
        </el-table-column>
        <el-table-column label="风险等级" width="110" align="center">
          <template #default="{ row }">
            <el-tooltip :content="label('hazard', 'risk_level', row.risk_level)" placement="top">
              <span class="risk-cell">
                <span class="risk-dot" :style="{ background: riskColor[row.risk_level] || 'var(--el-color-info)' }" />
                <span>{{ riskShort(row.risk_level) }}</span>
              </span>
            </el-tooltip>
          </template>
        </el-table-column>
        <el-table-column label="整改责任人" width="110">
          <template #default="{ row }">{{ userName(row.resp_user) }}</template>
        </el-table-column>
        <el-table-column label="整改期限" width="110">
          <template #default="{ row }">{{ fmtDate(row.deadline) }}</template>
        </el-table-column>
        <el-table-column label="剩余天数" width="100">
          <template #default="{ row }">
            <span :class="{ 'remain-overdue': isOverdue(row), 'remain-soon': !isOverdue(row) && remainDays(row) <= 3 }">{{ remainText(row) }}</span>
          </template>
        </el-table-column>
        <el-table-column label="逾期" width="90">
          <template #default="{ row }">
            <el-tag v-if="isOverdue(row)" type="danger" size="small">已逾期</el-tag>
            <el-tag v-else type="success" size="small">未逾期</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="状态" width="100">
          <template #default="{ row }">
            <el-tag :type="tagType('hazard', 'status', row.status)">{{ label('hazard', 'status', row.status) }}</el-tag>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="140" fixed="right">
          <template #default="{ row }">
            <el-button v-if="tab === 'rectify'" v-can="'hazard.rectify'" type="primary" link @click="openRectify(row)">整改提交</el-button>
            <el-button v-if="tab === 'review'" v-can="'hazard.review'" type="success" link @click="openReview(row, 'pass')">复查通过</el-button>
            <el-button v-if="tab === 'review'" v-can="'hazard.review'" type="danger" link @click="openReview(row, 'return')">退回</el-button>
            <el-button v-if="tab === 'approve'" v-can="'hazard.delay_approve'" type="primary" link @click="openApprove(row)">审批</el-button>
            <el-button v-if="tab === 'mine'" link @click="openDetail(row)">查看进度</el-button>
          </template>
        </el-table-column>
      </HsTable>
    </el-card>

    <el-card shadow="never" class="recent-card">
      <template #header>
        <div class="card-header">
          <span>最近与我相关的任务</span>
          <el-button link type="primary" @click="goLedger">查看全部<IconArrowRight /></el-button>
        </div>
      </template>
      <el-empty v-if="recentList.length === 0" description="暂无相关任务" :image-size="60" />
      <div v-else class="recent-list">
        <div v-for="r in recentList" :key="r.id" class="recent-item" @click="openDetail(r)">
          <span class="risk-dot" :style="{ background: riskColor[r.risk_level] || 'var(--el-color-info)' }" />
          <span class="recent-no">{{ r.no }}</span>
          <span class="recent-title">{{ r.title }}</span>
          <span class="recent-deadline" :class="{ 'remain-overdue': isOverdue(r) }">{{ fmtDate(r.deadline) }}</span>
          <el-tag :type="tagType('hazard', 'status', r.status)" size="small">{{ label('hazard', 'status', r.status) }}</el-tag>
        </div>
      </div>
    </el-card>

    <el-dialog v-model="rectifyVisible" :title="'整改提交 - ' + (current?.no || '')" width="520px">
      <el-alert v-if="current" :title="'整改期限：' + fmtDate(current.deadline) + '，请上传整改后照片并填写说明'" type="info" show-icon :closable="false" style="margin-bottom: 12px" />
      <el-form ref="rectifyFormRef" :model="rectifyForm" :rules="rectifyRules" label-width="90px">
        <el-form-item label="整改说明" prop="note">
          <el-input v-model="rectifyForm.note" type="textarea" :rows="3" placeholder="填写整改措施与完成情况" />
        </el-form-item>
        <el-form-item label="整改照片" prop="photos">
          <el-upload v-model:file-list="rectifyForm.photos" :auto-upload="false" accept="image/*" list-type="picture-card" :limit="4">
            <IconPlus />
          </el-upload>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="rectifyVisible = false">取消</el-button>
        <el-button type="primary" @click="submitRectify">提交复查</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="reviewVisible" :title="'复查/退回 - ' + (current?.no || '')" width="480px">
      <el-form ref="reviewFormRef" :model="reviewForm" :rules="reviewRules" label-width="90px">
        <el-form-item label="复查结论" prop="result">
          <el-radio-group v-model="reviewForm.result">
            <el-radio value="pass">复查通过</el-radio>
            <el-radio value="return">退回整改</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="复查意见" prop="opinion">
          <el-input v-model="reviewForm.opinion" type="textarea" :rows="3" placeholder="填写复查意见" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="reviewVisible = false">取消</el-button>
        <el-button type="primary" @click="submitReview">确认</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="approveVisible" :title="'延期审批 - ' + (current?.no || '')" width="480px">
      <el-alert :title="approveIsDelay ? '延期申请：重大隐患须在治理期限届满10日前提交（FL-04），延期次数受限，由分管领导审批' : '重大隐患治理方案审批：由分管领导审批'" type="warning" show-icon :closable="false" style="margin-bottom: 12px" />
      <el-form ref="approveFormRef" :model="approveForm" :rules="approveRules" label-width="90px">
        <el-form-item label="审批结论" prop="result">
          <el-radio-group v-model="approveForm.result">
            <el-radio value="approve">通过</el-radio>
            <el-radio value="reject">驳回</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="审批意见" prop="opinion">
          <el-input v-model="approveForm.opinion" type="textarea" :rows="3" placeholder="填写审批意见" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="approveVisible = false">取消</el-button>
        <el-button type="primary" @click="submitApprove">确认</el-button>
      </template>
    </el-dialog>

    <el-drawer v-model="detailVisible" :title="current?.no || '隐患详情'" size="480px">
      <template v-if="current">
        <el-steps :active="stepActive" finish-status="success" align-center style="margin-bottom: 16px">
          <el-step title="待受理" /><el-step title="整改中" /><el-step title="待复查" /><el-step title="已闭环" />
        </el-steps>
        <el-descriptions :column="1" border>
          <el-descriptions-item label="隐患描述">{{ current.title }}</el-descriptions-item>
          <el-descriptions-item label="来源">{{ label('hazard', 'source', current.source) }}</el-descriptions-item>
          <el-descriptions-item label="分类">{{ label('hazard', 'category', current.category) }}</el-descriptions-item>
          <el-descriptions-item label="隐患等级">{{ label('hazard', 'level', current.level) }}</el-descriptions-item>
          <el-descriptions-item label="风险等级">
            <span class="risk-dot" :style="{ background: riskColor[current.risk_level] || 'var(--el-color-info)' }" />
            {{ label('hazard', 'risk_level', current.risk_level) }}
          </el-descriptions-item>
          <el-descriptions-item label="状态">{{ label('hazard', 'status', current.status) }}</el-descriptions-item>
          <el-descriptions-item label="上报人">{{ userName(current.reporter) }}</el-descriptions-item>
          <el-descriptions-item label="责任部门">{{ deptName(current.resp_dept) }}</el-descriptions-item>
          <el-descriptions-item label="整改责任人">{{ userName(current.resp_user) }}</el-descriptions-item>
          <el-descriptions-item label="整改期限">{{ fmtDate(current.deadline) }}（{{ remainText(current) }}）</el-descriptions-item>
          <el-descriptions-item label="关联风险点">{{ current.risk_point || '—' }}</el-descriptions-item>
          <el-descriptions-item v-if="current.rectify_note" label="整改说明">{{ current.rectify_note }}</el-descriptions-item>
        </el-descriptions>
      </template>
    </el-drawer>
  </HsPage>
</template>

<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import type { FormInstance, FormRules, UploadUserFile } from 'element-plus'
import { rows, pageOf, label, tagType, userName, deptName, options, update } from '@/proto/data'
import type { Row } from '@/proto/data'
import { useHsStore, fmtDate } from '@/hs'

const router = useRouter()
const store = useHsStore()

type TabKey = 'rectify' | 'review' | 'approve' | 'mine'
const applied = reactive<Record<string, unknown>>({ status: '' })
const table = ref<{ reload: () => void } | null>(null)
const tick = ref(0)
const statusOptions = options('hazard', 'status')

const riskColor: Record<string, string> = {
  red: 'var(--el-color-danger)',
  orange: 'var(--el-color-warning)',
  yellow: 'var(--el-color-warning-light-3)',
  blue: 'var(--el-color-primary)',
}
const riskShortMap: Record<string, string> = { red: '重大', orange: '较大', yellow: '一般', blue: '低' }
function riskShort(v: unknown) {
  return riskShortMap[String(v)] || '—'
}

const isMe = (v: unknown) => v === store.user?.user_id || v === store.user?.name

function tabList(name: TabKey) {
  tick.value
  const all = rows('hazard')
  if (name === 'rectify') return all.filter((r) => r.status === 'rectifying' && isMe(r.resp_user))
  if (name === 'review') return all.filter((r) => r.status === 'reviewing' && (isMe(r.reporter) || isMe(r.resp_user)))
  if (name === 'approve') return all.filter((r) => (String(r.no).startsWith('YQ-') || r.level === 'major') && r.status === 'rectifying')
  return all.filter((r) => isMe(r.reporter))
}

function pickInitialTab(): TabKey {
  const order: TabKey[] = ['rectify', 'review', 'approve', 'mine']
  return order.find((k) => tabList(k).length > 0) || 'rectify'
}
const tab = ref<TabKey>(pickInitialTab())

const fetch = async (q: Record<string, unknown>) => {
  let list = tabList(tab.value)
  if (applied.status) list = list.filter((r) => r.status === applied.status)
  list = [...list].sort((a, b) => String(a.deadline).localeCompare(String(b.deadline)))
  const p = await pageOf(list, { page: q.page, page_size: q.page_size })
  return { items: p.items, total: p.total }
}

const counts = computed(() => ({
  rectify: tabList('rectify').length,
  review: tabList('review').length,
  approve: tabList('approve').length,
  mine: tabList('mine').length,
}))

const recentList = computed(() => {
  tick.value
  return rows('hazard')
    .filter((r) => isMe(r.reporter) || isMe(r.resp_user))
    .sort((a, b) => Number(b.id) - Number(a.id))
    .slice(0, 5)
})

const today = new Date(new Date().toISOString().slice(0, 10) + 'T00:00:00')
function remainDays(r: Row) {
  const d = new Date(String(r.deadline) + 'T00:00:00')
  return Math.ceil((d.getTime() - today.getTime()) / 86400000)
}
function isOverdue(r: Row) {
  return !!r.overdue || remainDays(r) < 0
}
function remainText(r: Row) {
  if (isOverdue(r)) return '已逾期'
  const n = remainDays(r)
  return n === 0 ? '今日到期' : `剩余 ${n} 天`
}

function reload() {
  table.value?.reload()
}
function resetFilter() {
  applied.status = ''
  reload()
}
watch(tab, () => reload())
function goLedger() {
  router.push('/hazards')
}

const current = ref<Row | null>(null)
const detailVisible = ref(false)
function openDetail(row: Row) {
  current.value = row
  detailVisible.value = true
}
const stepActive = computed(() => {
  const map: Record<string, number> = { pending: 0, rectifying: 1, reviewing: 2, closed: 3 }
  return map[String(current.value?.status)] ?? 0
})

const rectifyVisible = ref(false)
const rectifyFormRef = ref<FormInstance | null>(null)
const rectifyForm = reactive({ note: '', photos: [] as UploadUserFile[] })
const rectifyRules: FormRules = {
  note: [{ required: true, message: '请填写整改说明', trigger: 'blur' }],
  photos: [{ type: 'array', required: true, message: '请上传整改后照片', trigger: 'change' }],
}
function openRectify(row: Row) {
  current.value = row
  rectifyForm.note = ''
  rectifyForm.photos = []
  rectifyVisible.value = true
}
function submitRectify() {
  rectifyFormRef.value?.validate((ok) => {
    if (!ok || !current.value) return
    update('hazard', current.value.id, {
      status: 'reviewing',
      rectify_note: rectifyForm.note,
      rectify_photos: rectifyForm.photos.map((f) => f.name),
      rectify_at: new Date().toISOString(),
    })
    ElMessage.success('整改已提交，等待复查')
    rectifyVisible.value = false
    tick.value++
    reload()
  })
}

const reviewVisible = ref(false)
const reviewFormRef = ref<FormInstance | null>(null)
const reviewForm = reactive({ result: 'pass', opinion: '' })
const reviewRules: FormRules = {
  result: [{ required: true, message: '请选择复查结论', trigger: 'change' }],
  opinion: [{ required: true, message: '请填写复查意见', trigger: 'blur' }],
}
function openReview(row: Row, result: 'pass' | 'return') {
  current.value = row
  reviewForm.result = result
  reviewForm.opinion = ''
  reviewVisible.value = true
}
function submitReview() {
  reviewFormRef.value?.validate((ok) => {
    if (!ok || !current.value) return
    if (reviewForm.result === 'pass') {
      update('hazard', current.value.id, { status: 'closed', review_opinion: reviewForm.opinion, review_at: new Date().toISOString() })
      ElMessage.success('复查通过，隐患已闭环')
    } else {
      update('hazard', current.value.id, { status: 'rectifying', review_opinion: reviewForm.opinion, review_at: new Date().toISOString() })
      ElMessage.warning('已退回整改责任人重新整改')
    }
    reviewVisible.value = false
    tick.value++
    reload()
  })
}

const approveVisible = ref(false)
const approveFormRef = ref<FormInstance | null>(null)
const approveForm = reactive({ result: 'approve', opinion: '' })
const approveRules: FormRules = {
  result: [{ required: true, message: '请选择审批结论', trigger: 'change' }],
  opinion: [{ required: true, message: '请填写审批意见', trigger: 'blur' }],
}
const approveIsDelay = computed(() => String(current.value?.no || '').startsWith('YQ-'))
function openApprove(row: Row) {
  current.value = row
  approveForm.result = 'approve'
  approveForm.opinion = ''
  approveVisible.value = true
}
function submitApprove() {
  approveFormRef.value?.validate((ok) => {
    if (!ok || !current.value) return
    if (approveForm.result === 'approve') {
      update('hazard', current.value.id, { status: 'rectifying', approve_result: 'approved', approve_opinion: approveForm.opinion, approve_at: new Date().toISOString() })
      ElMessage.success('审批通过')
    } else {
      update('hazard', current.value.id, { approve_result: 'rejected', approve_opinion: approveForm.opinion, approve_at: new Date().toISOString() })
      ElMessage.warning('已驳回该申请')
    }
    approveVisible.value = false
    tick.value++
    reload()
  })
}
</script>

<style scoped>
.filter-bar {
  margin-top: 4px;
}
.risk-cell {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  cursor: default;
}
.risk-dot {
  display: inline-block;
  width: 8px;
  height: 8px;
  border-radius: 50%;
  flex-shrink: 0;
}
.remain-overdue {
  color: var(--el-color-danger);
  font-weight: 600;
}
.remain-soon {
  color: var(--el-color-warning);
}
.recent-card {
  margin-top: 16px;
}
.card-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
}
.recent-list {
  display: flex;
  flex-direction: column;
}
.recent-item {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 0;
  border-bottom: 1px solid var(--el-border-color-lighter);
  cursor: pointer;
}
.recent-item:last-child {
  border-bottom: none;
}
.recent-no {
  width: 130px;
  color: var(--el-color-primary);
  font-size: 13px;
}
.recent-title {
  flex: 1;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.recent-deadline {
  font-size: 13px;
  color: var(--el-text-color-secondary);
}
</style>
