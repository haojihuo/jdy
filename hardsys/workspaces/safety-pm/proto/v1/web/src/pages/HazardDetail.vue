<template>
  <HsPage title="隐患详情" description="单条隐患的全生命周期处置视图，操作全程留痕，不支持物理删除">
    <template #actions>
      <el-button @click="router.push('/hazards')"><IconBack />返回隐患台账</el-button>
    </template>

    <el-empty v-if="!h" description="未找到该隐患记录">
      <el-button type="primary" @click="router.push('/hazards')">返回隐患台账</el-button>
    </el-empty>

    <el-row v-else :gutter="16">
      <el-col :span="17">
        <el-card shadow="never" class="blk">
          <template #header>隐患基本信息</template>
          <el-descriptions :column="3" border>
            <el-descriptions-item label="单号">{{ h.no }}</el-descriptions-item>
            <el-descriptions-item label="状态"><el-tag :type="tagType('hazard','status',h.status)">{{ label('hazard','status',h.status) }}</el-tag></el-descriptions-item>
            <el-descriptions-item label="等级"><el-tag :type="tagType('hazard','level',h.level)">{{ label('hazard','level',h.level) }}</el-tag></el-descriptions-item>
            <el-descriptions-item label="来源">{{ label('hazard','source',h.source) }}</el-descriptions-item>
            <el-descriptions-item label="分类">{{ label('hazard','category',h.category) }}</el-descriptions-item>
            <el-descriptions-item label="是否逾期"><el-tag :type="h.overdue ? 'danger' : 'success'" size="small">{{ h.overdue ? '已逾期' : '未逾期' }}</el-tag></el-descriptions-item>
            <el-descriptions-item label="隐患描述" :span="3">{{ h.title }}</el-descriptions-item>
            <el-descriptions-item label="区域部位">{{ h.area }}</el-descriptions-item>
            <el-descriptions-item label="关联风险点">{{ h.risk_point }}</el-descriptions-item>
            <el-descriptions-item label="整改期限">{{ h.deadline }}</el-descriptions-item>
            <el-descriptions-item label="上报人">{{ h.reporter }}</el-descriptions-item>
            <el-descriptions-item label="责任部门">{{ h.resp_dept || '待指派' }}</el-descriptions-item>
            <el-descriptions-item label="整改责任人">{{ h.resp_user || '待指派' }}</el-descriptions-item>
          </el-descriptions>
        </el-card>

        <el-card shadow="never" class="blk">
          <template #header>整改前后照片对比</template>
          <el-row :gutter="16">
            <el-col :span="12">
              <div class="photo-box">
                <span class="photo-tag">整改前</span>
                <IconPicture class="photo-icon" />
                <div class="photo-name">{{ h.photos || '暂无现场照片' }}</div>
              </div>
            </el-col>
            <el-col :span="12">
              <div class="photo-box">
                <span class="photo-tag after">整改后</span>
                <IconPicture class="photo-icon" />
                <div class="photo-name">{{ afterPhoto || '整改提交后归档上传' }}</div>
              </div>
            </el-col>
          </el-row>
        </el-card>

        <el-card shadow="never" class="blk">
          <template #header>全流程处置时间轴（操作审计留痕）</template>
          <el-timeline>
            <el-timeline-item v-for="(e, i) in events" :key="i" :timestamp="e.time" placement="top" :type="i === events.length - 1 ? 'primary' : 'info'">
              <div class="ev-title">{{ e.title }}</div>
              <div class="ev-desc">{{ e.operator }} · {{ e.desc }}</div>
            </el-timeline-item>
          </el-timeline>
        </el-card>
      </el-col>

      <el-col :span="7">
        <el-card shadow="never" class="blk">
          <template #header>处置进度</template>
          <el-steps :active="stepActive" align-center finish-status="success">
            <el-step title="上报" /><el-step title="受理" /><el-step title="整改" /><el-step title="复查" /><el-step title="闭环" />
          </el-steps>
          <div class="meta-lines">
            <div class="meta-line"><span>当前状态</span><el-tag :type="tagType('hazard','status',h.status)" size="small">{{ label('hazard','status',h.status) }}</el-tag></div>
            <div class="meta-line"><span>整改期限</span><span>{{ h.deadline }}</span></div>
            <div class="meta-line"><span>剩余时限</span><el-tag :type="daysLeft < 0 ? 'danger' : daysLeft <= 3 ? 'warning' : 'success'" size="small">{{ daysLeftText }}</el-tag></div>
            <div class="meta-line" v-if="delayPending"><span>延期申请</span><el-tag type="warning" size="small">待审批</el-tag></div>
            <div class="meta-line" v-if="supervisedFlag"><span>挂牌督办</span><el-tag type="danger" size="small">已挂牌</el-tag></div>
          </div>
        </el-card>

        <el-card shadow="never" class="blk">
          <template #header>可执行操作</template>
          <div class="op-list">
            <el-button v-for="a in visibleActions" :key="a.key" :type="a.type" class="op-btn" @click="a.fn()">{{ a.label }}</el-button>
            <el-empty v-if="!visibleActions.length" description="当前状态或角色下暂无可执行操作" :image-size="60" />
          </div>
        </el-card>
      </el-col>
    </el-row>

    <el-dialog v-model="acceptVisible" title="受理定级指派" width="540px">
      <el-form ref="acceptRef" :model="acceptForm" :rules="acceptRules" label-width="120px">
        <el-form-item label="隐患定级" prop="level">
          <el-radio-group v-model="acceptForm.level" @change="prefillDeadline">
            <el-radio value="general">一般隐患</el-radio>
            <el-radio value="major">重大隐患</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="责任部门" prop="resp_dept"><DeptPicker v-model="acceptForm.resp_dept" /></el-form-item>
        <el-form-item label="整改责任人" prop="resp_user"><UserPicker v-model="acceptForm.resp_user" /></el-form-item>
        <el-form-item label="整改期限" prop="deadline"><el-date-picker v-model="acceptForm.deadline" type="date" value-format="YYYY-MM-DD" style="width:100%" /></el-form-item>
        <el-alert type="info" :closable="false" title="期限规则：一般隐患 7 日内、重大隐患 30 日内完成整改，已按规则预填，可手工覆盖" />
      </el-form>
      <template #footer>
        <el-button @click="acceptVisible = false">取 消</el-button>
        <el-button type="primary" @click="submitAccept">确认受理</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="voidVisible" title="作废隐患" width="480px">
      <el-form ref="voidRef" :model="voidForm" :rules="voidRules" label-width="120px">
        <el-form-item label="作废原因" prop="reason">
          <el-input v-model="voidForm.reason" type="textarea" :rows="3" placeholder="作废原因必填，将全程留痕（FL-05）" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="voidVisible = false">取 消</el-button>
        <el-button type="danger" @click="submitVoid">确认作废</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="rectifyVisible" title="整改提交" width="480px">
      <el-form ref="rectifyRef" :model="rectifyForm" :rules="rectifyRules" label-width="120px">
        <el-form-item label="整改说明" prop="desc">
          <el-input v-model="rectifyForm.desc" type="textarea" :rows="3" placeholder="请描述整改措施与完成情况，提交后进入待复查" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="rectifyVisible = false">取 消</el-button>
        <el-button type="primary" @click="submitRectify">提交整改</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="rejectVisible" title="复查退回" width="480px">
      <el-form ref="rejectRef" :model="rejectForm" :rules="rejectRules" label-width="120px">
        <el-form-item label="退回原因" prop="reason">
          <el-input v-model="rejectForm.reason" type="textarea" :rows="3" placeholder="退回后隐患回到整改中，请填写具体原因" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="rejectVisible = false">取 消</el-button>
        <el-button type="warning" @click="submitReject">确认退回</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="delayVisible" title="延期申请" width="480px">
      <el-form ref="delayRef" :model="delayForm" :rules="delayRules" label-width="120px">
        <el-form-item label="申请延期至" prop="until"><el-date-picker v-model="delayForm.until" type="date" value-format="YYYY-MM-DD" style="width:100%" /></el-form-item>
        <el-form-item label="延期原因" prop="reason"><el-input v-model="delayForm.reason" type="textarea" :rows="3" placeholder="届满 10 日前可申请，原因必填" /></el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="delayVisible = false">取 消</el-button>
        <el-button type="primary" @click="submitDelay">提交申请</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="delayApproveVisible" title="延期审批" width="480px">
      <el-form ref="daRef" :model="daForm" :rules="daRules" label-width="120px">
        <el-form-item label="审批结论" prop="outcome">
          <el-radio-group v-model="daForm.outcome">
            <el-radio value="approve">同意延期至 {{ delayUntil || '申请日期' }}</el-radio>
            <el-radio value="reject">驳回，按原期限整改</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="审批意见" prop="opinion"><el-input v-model="daForm.opinion" type="textarea" :rows="3" /></el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="delayApproveVisible = false">取 消</el-button>
        <el-button type="primary" @click="submitDelayApprove">提交审批</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>

<script setup lang="ts">
import { ref, reactive, computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox, type FormInstance, type FormRules } from 'element-plus'
import { useHsStore, fmtDateTime } from '@/hs'
import { rows, label, tagType, update } from '@/proto/data'

const route = useRoute()
const router = useRouter()
const store = useHsStore()
const hid = Number(route.params.id)
const me = computed(() => (store.user as any)?.name ?? '当前用户')

const h = ref<any>(null)
const events = ref<{ time: string; title: string; operator: string; desc: string }[]>([])
const delayPending = ref(false)
const delayUntil = ref('')
const planApproved = ref(false)
const supervisedFlag = ref(false)
const rectified = ref(false)

function loadAudit(): any[] {
  try { return (rows('audit_log') as any[]) ?? [] } catch { return [] }
}
function addDays(d: Date, n: number) { const x = new Date(d); x.setDate(x.getDate() + n); return x }
function fmtDate(d: Date) { return d.toISOString().slice(0, 10) }

function seedEvents(rec: any) {
  const logs = loadAudit().filter((l: any) => l && l.entity === 'hazard' && String(l.entity_id ?? l.ref_id) === String(rec.id))
  if (logs.length) {
    events.value = logs.map((l: any) => ({
      time: fmtDateTime(String(l.time ?? l.created_at ?? '')),
      title: l.action ?? l.title ?? '操作',
      operator: l.operator ?? l.user ?? '-',
      desc: l.detail ?? l.remark ?? ''
    }))
    return
  }
  const span = rec.level === 'major' ? 30 : 7
  const t0 = addDays(new Date(rec.deadline), -(span + 2))
  const chain = [{ title: '隐患上报', desc: '来源：' + label('hazard', 'source', rec.source) + '，现场照片已附' }]
  if (rec.status !== 'pending') chain.push({ title: '受理定级指派', desc: '定级【' + label('hazard', 'level', rec.level) + '】，指派 ' + rec.resp_dept + '·' + rec.resp_user })
  if (['reviewing', 'closed'].includes(rec.status)) chain.push({ title: '整改提交', desc: '整改说明与整改后照片已提交复查' })
  if (rec.status === 'closed') chain.push({ title: '复查通过', desc: '复查合格，隐患闭环归档' })
  if (rec.status === 'voided') chain.push({ title: '隐患作废', desc: '非真实隐患，已作废留痕（FL-05）' })
  events.value = chain.map((c, i) => ({ time: fmtDateTime(addDays(t0, i * 2).toISOString()), title: c.title, operator: '系统流水', desc: c.desc }))
}

function load() {
  const rec = (rows('hazard') as any[]).find(r => r.id === hid) ?? null
  h.value = rec
  if (rec) {
    seedEvents(rec)
    supervisedFlag.value = !!rec.supervised
    rectified.value = ['reviewing', 'closed'].includes(rec.status)
  }
}
load()

function pushEvent(title: string, desc: string) {
  events.value.push({ time: fmtDateTime(new Date().toISOString()), title, operator: me.value, desc })
}
function persist(patch: Record<string, any>) {
  update('hazard', hid, patch)
  h.value = (rows('hazard') as any[]).find(r => r.id === hid) ?? h.value
}

const daysLeft = computed(() => {
  if (!h.value?.deadline) return 0
  return Math.ceil((new Date(h.value.deadline).getTime() - Date.now()) / 86400000)
})
const daysLeftText = computed(() => daysLeft.value >= 0 ? `剩余 ${daysLeft.value} 天` : `已逾期 ${-daysLeft.value} 天`)
const stepActive = computed(() => ({ pending: 1, rectifying: 2, reviewing: 3, closed: 4, voided: 1 } as any)[h.value?.status] ?? 1)
const afterPhoto = computed(() => (rectified.value && h.value) ? `整改后_${h.value.no}.jpg` : '')

const acceptVisible = ref(false)
const acceptRef = ref<FormInstance>()
const acceptForm = reactive({ level: 'general', resp_dept: '', resp_user: '', deadline: '' })
const acceptRules: FormRules = {
  level: [{ required: true, message: '请选择隐患定级', trigger: 'change' }],
  resp_dept: [{ required: true, message: '请选择责任部门', trigger: 'change' }],
  resp_user: [{ required: true, message: '请选择整改责任人', trigger: 'change' }],
  deadline: [{ required: true, message: '请选择整改期限', trigger: 'change' }]
}
function prefillDeadline(level: string) { acceptForm.deadline = fmtDate(addDays(new Date(), level === 'major' ? 30 : 7)) }
function openAccept() {
  acceptForm.level = h.value?.level && h.value.level !== 'pending' ? h.value.level : 'general'
  acceptForm.resp_dept = h.value?.resp_dept ?? ''
  acceptForm.resp_user = ''
  prefillDeadline(acceptForm.level)
  acceptVisible.value = true
}
function submitAccept() {
  acceptRef.value?.validate(ok => {
    if (!ok) return
    persist({ status: 'rectifying', level: acceptForm.level, resp_dept: acceptForm.resp_dept, resp_user: acceptForm.resp_user, deadline: acceptForm.deadline, overdue: false })
    pushEvent('受理定级指派', `定级【${label('hazard', 'level', acceptForm.level)}】，指派 ${acceptForm.resp_dept}·${acceptForm.resp_user}，期限 ${acceptForm.deadline}`)
    acceptVisible.value = false
    ElMessage.success('已受理并完成定级指派')
  })
}

const voidVisible = ref(false)
const voidRef = ref<FormInstance>()
const voidForm = reactive({ reason: '' })
const voidRules: FormRules = {
  reason: [{ required: true, message: '作废原因必填', trigger: 'blur' }, { min: 5, message: '请填写不少于 5 个字的作废原因', trigger: 'blur' }]
}
function openVoid() { voidForm.reason = ''; voidVisible.value = true }
function submitVoid() {
  voidRef.value?.validate(ok => {
    if (!ok) return
    persist({ status: 'voided' })
    pushEvent('隐患作废（FL-05 留痕）', `作废原因：${voidForm.reason}`)
    voidVisible.value = false
    ElMessage.success('隐患已作废，原因已留痕')
  })
}

const rectifyVisible = ref(false)
const rectifyRef = ref<FormInstance>()
const rectifyForm = reactive({ desc: '' })
const rectifyRules: FormRules = { desc: [{ required: true, message: '请填写整改说明', trigger: 'blur' }] }
function openRectify() { rectifyForm.desc = ''; rectifyVisible.value = true }
function submitRectify() {
  rectifyRef.value?.validate(ok => {
    if (!ok) return
    persist({ status: 'reviewing' })
    rectified.value = true
    pushEvent('整改提交', `整改说明：${rectifyForm.desc}；整改后照片已提交，等待复查`)
    rectifyVisible.value = false
    ElMessage.success('整改已提交，进入待复查')
  })
}

function reviewPass() {
  ElMessageBox.confirm('确认复查通过并将该隐患闭环归档？', '复查确认', { confirmButtonText: '确认通过', cancelButtonText: '取消', type: 'success' })
    .then(() => {
      persist({ status: 'closed', overdue: false })
      pushEvent('复查通过', '复查合格，隐患闭环归档')
      ElMessage.success('复查通过，隐患已闭环')
    }).catch(() => undefined)
}

const rejectVisible = ref(false)
const rejectRef = ref<FormInstance>()
const rejectForm = reactive({ reason: '' })
const rejectRules: FormRules = { reason: [{ required: true, message: '请填写退回原因', trigger: 'blur' }] }
function openReject() { rejectForm.reason = ''; rejectVisible.value = true }
function submitReject() {
  rejectRef.value?.validate(ok => {
    if (!ok) return
    persist({ status: 'rectifying' })
    pushEvent('复查退回', `退回原因：${rejectForm.reason}；隐患退回整改中，请限期重新整改`)
    rejectVisible.value = false
    ElMessage.warning('已退回至整改中，等待重新提交')
  })
}

const delayVisible = ref(false)
const delayRef = ref<FormInstance>()
const delayForm = reactive({ until: '', reason: '' })
const delayRules: FormRules = {
  until: [{ required: true, message: '请选择延期后日期', trigger: 'change' }],
  reason: [{ required: true, message: '请填写延期原因', trigger: 'blur' }]
}
function openDelay() {
  delayForm.until = fmtDate(addDays(new Date(h.value.deadline), 7))
  delayForm.reason = ''
  delayVisible.value = true
}
function submitDelay() {
  delayRef.value?.validate(ok => {
    if (!ok) return
    delayUntil.value = delayForm.until
    delayPending.value = true
    pushEvent('延期申请', `申请延期至 ${delayForm.until}，原因：${delayForm.reason}，待审批`)
    delayVisible.value = false
    ElMessage.success('延期申请已提交，等待审批')
  })
}

const delayApproveVisible = ref(false)
const daRef = ref<FormInstance>()
const daForm = reactive({ outcome: 'approve', opinion: '' })
const daRules: FormRules = { opinion: [{ required: true, message: '请填写审批意见', trigger: 'blur' }] }
function openDelayApprove() { daForm.outcome = 'approve'; daForm.opinion = ''; delayApproveVisible.value = true }
function submitDelayApprove() {
  daRef.value?.validate(ok => {
    if (!ok) return
    if (daForm.outcome === 'approve') {
      persist({ deadline: delayUntil.value || h.value.deadline, overdue: false })
      pushEvent('延期审批通过', `整改期限调整至 ${delayUntil.value}。审批意见：${daForm.opinion}`)
      ElMessage.success('延期申请已通过，整改期限已更新')
    } else {
      pushEvent('延期审批驳回', `审批意见：${daForm.opinion}，须按原期限完成整改`)
      ElMessage.warning('延期申请已驳回，须按原期限整改')
    }
    delayPending.value = false
    delayApproveVisible.value = false
  })
}

function planApprove() {
  ElMessageBox.confirm('确认审批通过该重大隐患的整改方案？', '方案审批', { confirmButtonText: '审批通过', cancelButtonText: '取消', type: 'warning' })
    .then(() => {
      planApproved.value = true
      pushEvent('方案审批', '重大隐患整改方案审批通过，进入整改实施阶段')
      ElMessage.success('整改方案已审批通过')
    }).catch(() => undefined)
}
function supervise() {
  ElMessageBox.confirm('确认对该重大隐患实施挂牌督办？', '挂牌督办', { confirmButtonText: '确认挂牌', cancelButtonText: '取消', type: 'warning' })
    .then(() => {
      supervisedFlag.value = true
      persist({ supervised: true })
      pushEvent('挂牌督办', '已列入挂牌督办清单，跟踪督办直至销号')
      ElMessage.success('已对该隐患挂牌督办')
    }).catch(() => undefined)
}

const visibleActions = computed(() => {
  const r = h.value
  if (!r) return []
  const list: { key: string; label: string; type: 'primary' | 'danger' | 'warning' | 'default'; fn: () => void }[] = []
  if (r.status === 'pending' && store.can('hazard.accept')) list.push({ key: 'accept', label: '受理定级指派', type: 'primary', fn: openAccept })
  if (r.status === 'pending' && store.can('hazard.void')) list.push({ key: 'void', label: '作废', type: 'danger', fn: openVoid })
  if (r.status === 'rectifying' && store.can('hazard.rectify')) list.push({ key: 'rectify', label: '整改提交', type: 'primary', fn: openRectify })
  if (r.status === 'rectifying' && daysLeft.value <= 10 && !delayPending.value && store.can('hazard.delay_apply')) list.push({ key: 'delay_apply', label: '延期申请', type: 'default', fn: openDelay })
  if (delayPending.value && store.can('hazard.delay_approve')) list.push({ key: 'delay_approve', label: '延期审批', type: 'default', fn: openDelayApprove })
  if (r.status === 'reviewing' && store.can('hazard.review')) {
    list.push({ key: 'review_pass', label: '复查通过', type: 'primary', fn: reviewPass })
    list.push({ key: 'review_reject', label: '复查退回', type: 'warning', fn: openReject })
  }
  if (r.level === 'major' && r.status === 'rectifying' && !planApproved.value && store.can('hazard.plan_approve')) list.push({ key: 'plan_approve', label: '方案审批', type: 'primary', fn: planApprove })
  if (r.level === 'major' && !supervisedFlag.value && r.status !== 'voided' && store.can('hazard.supervise')) list.push({ key: 'supervise', label: '挂牌督办', type: 'default', fn: supervise })
  return list
})
</script>

<style scoped>
.blk { margin-bottom: 16px; }
.photo-box {
  position: relative;
  min-height: 180px;
  border: 1px dashed var(--el-border-color);
  border-radius: 6px;
  background: var(--el-fill-color-light);
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 8px;
}
.photo-tag {
  position: absolute;
  top: 8px;
  left: 8px;
  padding: 2px 10px;
  border-radius: 4px;
  font-size: 12px;
  color: var(--el-color-danger);
  border: 1px solid var(--el-color-danger-light-5);
  background: var(--el-color-danger-light-9);
}
.photo-tag.after {
  color: var(--el-color-success);
  border-color: var(--el-color-success-light-5);
  background: var(--el-color-success-light-9);
}
.photo-icon { font-size: 40px; color: var(--el-text-color-placeholder); }
.photo-name { font-size: 12px; color: var(--el-text-color-secondary); padding: 0 12px; text-align: center; }
.ev-title { font-weight: 600; }
.ev-desc { font-size: 12px; color: var(--el-text-color-secondary); margin-top: 4px; }
.meta-lines { margin-top: 16px; }
.meta-line {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 8px 0;
  border-bottom: 1px solid var(--el-border-color-lighter);
  font-size: 13px;
}
.meta-line:last-child { border-bottom: none; }
.meta-line > span:first-child { color: var(--el-text-color-secondary); }
.op-list { display: flex; flex-direction: column; }
.op-btn { width: 100%; margin: 0 0 10px; }
.op-btn:last-child { margin-bottom: 0; }
</style>
