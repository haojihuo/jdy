<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import type { FormInstance, FormRules } from 'element-plus'
import { deptName, label, rows, tagType, update, userName } from '@/proto/data'
import type { Row } from '@/proto/data'
import { fmtDate, useHsStore } from '@/hs'

const route = useRoute()
const router = useRouter()
const store = useHsStore()

const row = ref<Row | null>(null)
function load() {
  const list = rows('hazard')
  const id = Number(route.params.id)
  row.value = list.find((r) => r.id === id) ?? list[0] ?? null
}
onMounted(load)
watch(() => route.params.id, load)

const st = computed(() => String(row.value?.status ?? ''))
const isMajor = computed(() => row.value?.level === 'major')

function addDays(n: number) {
  return new Date(Date.now() + n * 86400000).toISOString().slice(0, 10)
}

/* ---------- 受理定级指派 ---------- */
const acceptVisible = ref(false)
const acceptRef = ref<FormInstance>()
const acceptForm = reactive({ level: 'general', resp_dept: null as number | null, resp_user: null as number | null, deadline: '', remark: '' })
const acceptRules: FormRules = {
  level: [{ required: true, message: '请选择隐患等级', trigger: 'change' }],
  resp_dept: [{ required: true, message: '请选择责任部门', trigger: 'change' }],
  resp_user: [{ required: true, message: '请指派整改责任人', trigger: 'change' }],
  deadline: [{ required: true, message: '请填写整改期限', trigger: 'change' }]
}
function openAccept() {
  const r = row.value!
  acceptForm.level = String(r.level ?? 'general')
  acceptForm.resp_dept = typeof r.resp_dept === 'number' ? r.resp_dept : null
  acceptForm.resp_user = typeof r.resp_user === 'number' ? r.resp_user : null
  // 期限按整改时限规则预填：重大隐患 30 日、一般隐患 15 日，可覆盖
  acceptForm.deadline = addDays(r.level === 'major' ? 30 : 15)
  acceptVisible.value = true
}
async function submitAccept() {
  await acceptRef.value?.validate()
  const r = row.value!
  update('hazard', r.id, { level: acceptForm.level, resp_dept: acceptForm.resp_dept, resp_user: acceptForm.resp_user, deadline: acceptForm.deadline, accept_remark: acceptForm.remark, status: 'rectifying' })
  ElMessage.success('已受理并完成定级指派')
  acceptVisible.value = false
  load()
}

/* ---------- 作废（FL-05） ---------- */
const voidVisible = ref(false)
const voidRef = ref<FormInstance>()
const voidForm = reactive({ reason: '' })
const voidRules: FormRules = { reason: [{ required: true, message: '请填写作废原因', trigger: 'blur' }] }
async function submitVoid() {
  await voidRef.value?.validate()
  update('hazard', row.value!.id, { status: 'voided', void_reason: voidForm.reason })
  ElMessage.success('记录已作废（保留痕迹，不物理删除）')
  voidVisible.value = false
  load()
}

/* ---------- 整改提交 ---------- */
const rectifyVisible = ref(false)
const rectifyRef = ref<FormInstance>()
const rectifyForm = reactive({ desc: '' })
const rectifyRules: FormRules = { desc: [{ required: true, message: '请填写整改情况说明', trigger: 'blur' }] }
async function submitRectify() {
  await rectifyRef.value?.validate()
  update('hazard', row.value!.id, { status: 'reviewing', rectify_desc: rectifyForm.desc })
  ElMessage.success('整改情况已提交，等待复查')
  rectifyVisible.value = false
  load()
}

/* ---------- 复查（FL-01） ---------- */
const reviewVisible = ref(false)
const reviewMode = ref<'pass' | 'reject'>('pass')
const reviewRef = ref<FormInstance>()
const reviewForm = reactive({ opinion: '' })
const reviewRules: FormRules = { opinion: [{ required: true, message: '请填写复查意见', trigger: 'blur' }] }
function openReview(mode: 'pass' | 'reject') {
  reviewMode.value = mode
  reviewForm.opinion = ''
  reviewVisible.value = true
}
async function submitReview() {
  await reviewRef.value?.validate()
  const r = row.value!
  if (reviewMode.value === 'pass') {
    update('hazard', r.id, { status: 'closed', review_opinion: reviewForm.opinion })
    ElMessage.success('复查通过，隐患已闭环')
  } else {
    update('hazard', r.id, { status: 'rectifying', review_opinion: reviewForm.opinion, reject_rounds: Number(r.reject_rounds ?? 0) + 1 })
    ElMessage.warning('已退回整改中，请责任人重新整改后提交')
  }
  reviewVisible.value = false
  load()
}

/* ---------- 延期申请 / 审批 ---------- */
const delayVisible = ref(false)
const delayMode = ref<'apply' | 'approve'>('apply')
const delayRef = ref<FormInstance>()
const delayForm = reactive({ new_deadline: '', reason: '' })
const delayRules: FormRules = {
  new_deadline: [{ required: true, message: '请选择新的整改期限', trigger: 'change' }],
  reason: [{ required: true, message: '请填写理由', trigger: 'blur' }]
}
function openDelay(mode: 'apply' | 'approve') {
  delayMode.value = mode
  delayForm.new_deadline = addDays(10)
  delayForm.reason = ''
  delayVisible.value = true
}
async function submitDelay() {
  await delayRef.value?.validate()
  const r = row.value!
  if (delayMode.value === 'apply') {
    update('hazard', r.id, { delay_requested: true, delay_new_deadline: delayForm.new_deadline, delay_reason: delayForm.reason })
    ElMessage.success('延期申请已提交，待审批')
  } else {
    update('hazard', r.id, { delay_requested: false, delay_approved: true, deadline: delayForm.new_deadline, delay_opinion: delayForm.reason })
    ElMessage.success('延期申请已批准，整改期限已更新')
  }
  delayVisible.value = false
  load()
}

/* ---------- 方案审批（FL-02 五到位） ---------- */
const planVisible = ref(false)
const planRef = ref<FormInstance>()
const PLAN_ITEMS = [
  { key: 'org', text: '整改组织和责任到位' },
  { key: 'measure', text: '整改措施和方案到位' },
  { key: 'fund', text: '整改资金到位' },
  { key: 'time', text: '整改时限要求到位' },
  { key: 'plan', text: '应急预案到位' }
]
const planForm = reactive<Record<string, boolean>>({ org: false, measure: false, fund: false, time: false, plan: false })
const planValidator = (_r: unknown, _v: unknown, cb: (e?: Error) => void) =>
  PLAN_ITEMS.every((i) => planForm[i.key]) ? cb() : cb(new Error('五到位必须全部确认'))
const planRules: FormRules = { check: [{ required: true, validator: planValidator, trigger: 'change' }] }
async function submitPlan() {
  await planRef.value?.validate()
  update('hazard', row.value!.id, { plan_approved: true })
  ElMessage.success('整改方案审批通过（五到位确认完成）')
  planVisible.value = false
  load()
}

function supervise() {
  const r = row.value!
  ElMessageBox.confirm(`确认对隐患 ${r.no} 实施挂牌督办？督办后将在台账中醒目标记并跟踪整改进展。`, '挂牌督办', { type: 'warning', confirmButtonText: '确认挂牌', cancelButtonText: '取消' })
    .then(() => {
      update('hazard', r.id, { supervised: true })
      ElMessage.success('已挂牌督办')
      load()
    })
    .catch(() => undefined)
}

/* ---------- 流程时间轴 ---------- */
interface Step { title: string; time: string; content: string; type: 'primary' | 'success' | 'warning' | 'info' | 'danger'; hollow?: boolean }
const steps = computed<Step[]>(() => {
  const r = row.value
  if (!r) return []
  const base = Date.parse(String(r.deadline)) || Date.now()
  const t = (off: number, hh: string) => `${new Date(base - off * 86400000).toISOString().slice(0, 10)} ${hh}`
  const s = st.value
  const list: Step[] = []
  list.push({ title: '隐患上报', time: t(21, '10:05'), content: `${userName(r.reporter)} 通过「${label('hazard', 'source', r.source)}」上报 · ${r.area}`, type: 'primary' })
  if (s === 'pending') list.push({ title: '受理定级', time: '—', content: '待安管员受理定级并指派责任人', type: 'info', hollow: true })
  else list.push({ title: '受理定级', time: t(19, '14:20'), content: `定级为「${label('hazard', 'level', r.level)}」 · 责任部门 ${deptName(r.resp_dept)} · 整改责任人 ${userName(r.resp_user)}`, type: 'success' })
  if (Number(r.reject_rounds ?? 0) > 0) list.push({ title: '复查退回', time: t(3, '16:40'), content: `复查未通过退回整改（第 ${r.reject_rounds} 轮），意见：${r.review_opinion ?? '整改不彻底，请补充整改后再提交'}`, type: 'warning' })
  if (r.delay_requested) list.push({ title: '延期申请', time: t(2, '11:00'), content: `责任人申请延期至 ${fmtDate(String(r.delay_new_deadline || r.deadline))}，理由：${r.delay_reason ?? '—'}（待审批）`, type: 'warning' })
  if (s === 'rectifying') list.push({ title: '整改提交', time: '—', content: `整改中，期限 ${fmtDate(String(r.deadline))}${r.overdue ? ' · 已逾期' : ''}`, type: 'warning', hollow: true })
  else if (s === 'reviewing' || s === 'closed') list.push({ title: '整改提交', time: t(4, '15:12'), content: `${userName(r.resp_user)} 已提交整改情况说明${s === 'reviewing' ? '，待复查' : ''}`, type: 'success' })
  if (s === 'pending' || s === 'rectifying') list.push({ title: '复查', time: '—', content: '待整改提交后进入复查环节', type: 'info', hollow: true })
  else if (s === 'reviewing') list.push({ title: '复查', time: '—', content: '复查人正在复核整改结果', type: 'warning', hollow: true })
  else if (s === 'closed') list.push({ title: '复查通过 · 闭环', time: t(0, '10:00'), content: '复查通过，隐患闭环归档', type: 'success' })
  if (s === 'voided') list.push({ title: '作废', time: t(1, '09:00'), content: `判定${r.void_reason ?? '—'}，记录作废（保留痕迹，不物理删除）`, type: 'danger' })
  return list
})
</script>

<template>
  <HsPage title="隐患详情" :description="row ? `单号 ${row.no}` : '单条隐患的全生命周期跟踪与处置'">
    <template #actions>
      <el-button @click="router.push('/hazards')">返回台账</el-button>
    </template>

    <template v-if="row">
      <el-row :gutter="16">
        <el-col :span="15">
          <el-card shadow="never">
            <template #header>
              <el-space>
                <span>隐患基本信息</span>
                <el-tag :type="tagType('hazard', 'level', row.level)">{{ label('hazard', 'level', row.level) }}</el-tag>
                <el-tag :type="tagType('hazard', 'status', row.status)">{{ label('hazard', 'status', row.status) }}</el-tag>
                <el-tag v-if="row.plan_approved" type="success" effect="plain">方案已审批</el-tag>
                <el-tag v-if="row.supervised" type="danger" effect="plain">已挂牌督办</el-tag>
              </el-space>
            </template>
            <el-descriptions :column="3" border>
              <el-descriptions-item label="单号"><b>{{ row.no }}</b></el-descriptions-item>
              <el-descriptions-item label="来源">{{ label('hazard', 'source', row.source) }}</el-descriptions-item>
              <el-descriptions-item label="分类">{{ label('hazard', 'category', row.category) }}</el-descriptions-item>
              <el-descriptions-item label="区域部位">{{ row.area }}</el-descriptions-item>
              <el-descriptions-item label="上报人">{{ userName(row.reporter) }}</el-descriptions-item>
              <el-descriptions-item label="责任部门">{{ deptName(row.resp_dept) }}</el-descriptions-item>
              <el-descriptions-item label="整改责任人">{{ userName(row.resp_user) }}</el-descriptions-item>
              <el-descriptions-item label="整改期限">{{ fmtDate(String(row.deadline ?? '')) }}</el-descriptions-item>
              <el-descriptions-item label="是否逾期">
                <el-tag :type="row.overdue ? 'danger' : 'success'" size="small">{{ row.overdue ? '已逾期' : '未逾期' }}</el-tag>
              </el-descriptions-item>
              <el-descriptions-item label="关联风险点" :span="3">{{ row.risk_point }}</el-descriptions-item>
              <el-descriptions-item label="隐患描述" :span="3">{{ row.title }}</el-descriptions-item>
            </el-descriptions>
          </el-card>
        </el-col>
        <el-col :span="9">
          <el-card shadow="never">
            <template #header>整改前后照片对比</template>
            <el-space style="display: flex; width: 100%" fill>
              <div style="flex: 1; text-align: center">
                <div style="border: 1px dashed var(--el-border-color); background: var(--el-fill-color-light); padding: 32px 8px">
                  <IconPicture style="font-size: 28px; color: var(--el-text-color-secondary)" />
                  <div style="margin-top: 8px; color: var(--el-text-color-secondary); font-size: 12px">{{ row.photos || 'IMG_现场.jpg' }}</div>
                </div>
                <div style="margin-top: 8px; color: var(--el-text-color-secondary)">整改前</div>
              </div>
              <div style="flex: 1; text-align: center">
                <div style="border: 1px dashed var(--el-border-color); background: var(--el-fill-color-light); padding: 32px 8px">
                  <IconPicture style="font-size: 28px; color: var(--el-text-color-secondary)" />
                  <div style="margin-top: 8px; color: var(--el-text-color-secondary); font-size: 12px">
                    {{ st === 'reviewing' || st === 'closed' ? `IMG_整改后_${row.no}.jpg` : '待整改提交后上传' }}
                  </div>
                </div>
                <div style="margin-top: 8px; color: var(--el-text-color-secondary)">整改后</div>
              </div>
            </el-space>
          </el-card>
        </el-col>
      </el-row>

      <el-card shadow="never" style="margin-top: 16px">
        <template #header>处理流程（操作审计日志留痕）</template>
        <el-timeline>
          <el-timeline-item v-for="(s, i) in steps" :key="i" :timestamp="s.time" :type="s.type" :hollow="s.hollow">
            <div style="font-weight: 600">{{ s.title }}</div>
            <div style="color: var(--el-text-color-secondary); font-size: 13px">{{ s.content }}</div>
          </el-timeline-item>
        </el-timeline>
      </el-card>

      <el-card shadow="never" style="margin-top: 16px">
        <template #header>操作</template>
        <el-space wrap>
          <template v-if="st === 'pending'">
            <el-button v-can="'hazard.accept'" type="primary" @click="openAccept">受理定级指派</el-button>
            <el-button v-can="'hazard.void'" type="danger" @click="voidVisible = true">作废</el-button>
          </template>
          <template v-if="st === 'rectifying'">
            <el-button v-can="'hazard.rectify'" type="primary" @click="rectifyVisible = true">整改提交</el-button>
            <el-button v-can="'hazard.delay_apply'" @click="openDelay('apply')">延期申请</el-button>
            <el-button v-can="'hazard.delay_approve'" @click="openDelay('approve')">延期审批</el-button>
          </template>
          <template v-if="st === 'reviewing'">
            <el-button v-can="'hazard.review'" type="primary" @click="openReview('pass')">复查通过</el-button>
            <el-button v-can="'hazard.review'" @click="openReview('reject')">复查退回</el-button>
          </template>
          <template v-if="isMajor && st !== 'closed' && st !== 'voided'">
            <el-button v-can="'hazard.plan_approve'" type="primary" @click="planVisible = true">方案审批</el-button>
            <el-button v-can="'hazard.supervise'" @click="supervise">挂牌督办</el-button>
          </template>
          <span v-if="!store.can('hazard.accept') && !store.can('hazard.rectify') && !store.can('hazard.review') && !store.can('hazard.plan_approve')" style="color: var(--el-text-color-secondary)">当前角色在此状态下无可执行操作</span>
        </el-space>
      </el-card>
    </template>

    <!-- 受理定级指派 -->
    <el-dialog v-model="acceptVisible" title="受理定级指派" width="520px">
      <el-form ref="acceptRef" :model="acceptForm" :rules="acceptRules" label-width="120px">
        <el-form-item label="隐患等级" prop="level">
          <el-select v-model="acceptForm.level" style="width: 100%">
            <el-option v-for="o in [{ value: 'general', label: '一般隐患' }, { value: 'major', label: '重大隐患' }]" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="责任部门" prop="resp_dept"><DeptPicker v-model="acceptForm.resp_dept" /></el-form-item>
        <el-form-item label="整改责任人" prop="resp_user"><UserPicker v-model="acceptForm.resp_user" /></el-form-item>
        <el-form-item label="整改期限" prop="deadline">
          <el-date-picker v-model="acceptForm.deadline" type="date" value-format="YYYY-MM-DD" style="width: 100%" />
          <div style="color: var(--el-text-color-secondary); font-size: 12px">按整改时限规则预填（重大 30 日 / 一般 15 日），可覆盖</div>
        </el-form-item>
        <el-form-item label="受理备注"><el-input v-model="acceptForm.remark" type="textarea" :rows="2" /></el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="acceptVisible = false">取消</el-button>
        <el-button type="primary" @click="submitAccept">确认受理</el-button>
      </template>
    </el-dialog>

    <!-- 作废 -->
    <el-dialog v-model="voidVisible" title="作废隐患" width="480px">
      <el-alert type="warning" :closable="false" show-icon title="FL-05：判定为非隐患或重复上报时作废该记录，仅作废留痕，不物理删除" style="margin-bottom: 12px" />
      <el-form ref="voidRef" :model="voidForm" :rules="voidRules" label-width="120px">
        <el-form-item label="作废原因" prop="reason"><el-input v-model="voidForm.reason" type="textarea" :rows="3" placeholder="必填，如：与 YH-2026-0002 重复上报 / 经核实非安全隐患" /></el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="voidVisible = false">取消</el-button>
        <el-button type="danger" @click="submitVoid">确认作废</el-button>
      </template>
    </el-dialog>

    <!-- 整改提交 -->
    <el-dialog v-model="rectifyVisible" title="整改提交" width="480px">
      <el-form ref="rectifyRef" :model="rectifyForm" :rules="rectifyRules" label-width="120px">
        <el-form-item label="整改情况说明" prop="desc"><el-input v-model="rectifyForm.desc" type="textarea" :rows="3" placeholder="请描述整改措施、完成情况及佐证" /></el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="rectifyVisible = false">取消</el-button>
        <el-button type="primary" @click="submitRectify">提交整改</el-button>
      </template>
    </el-dialog>

    <!-- 复查 -->
    <el-dialog v-model="reviewVisible" :title="reviewMode === 'pass' ? '复查通过' : '复查退回（FL-01）'" width="480px">
      <el-form ref="reviewRef" :model="reviewForm" :rules="reviewRules" label-width="120px">
        <el-form-item label="复查意见" prop="opinion"><el-input v-model="reviewForm.opinion" type="textarea" :rows="3" :placeholder="reviewMode === 'pass' ? '整改到位，同意闭环' : '请写明退回原因，退回后进入整改中重新整改'" /></el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="reviewVisible = false">取消</el-button>
        <el-button :type="reviewMode === 'pass' ? 'primary' : 'warning'" @click="submitReview">确认</el-button>
      </template>
    </el-dialog>

    <!-- 延期 -->
    <el-dialog v-model="delayVisible" :title="delayMode === 'apply' ? '延期申请' : '延期审批'" width="480px">
      <el-form ref="delayRef" :model="delayForm" :rules="delayRules" label-width="120px">
        <el-form-item label="新整改期限" prop="new_deadline"><el-date-picker v-model="delayForm.new_deadline" type="date" value-format="YYYY-MM-DD" style="width: 100%" /></el-form-item>
        <el-form-item :label="delayMode === 'apply' ? '延期理由' : '审批意见'" prop="reason"><el-input v-model="delayForm.reason" type="textarea" :rows="3" /></el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="delayVisible = false">取消</el-button>
        <el-button type="primary" @click="submitDelay">{{ delayMode === 'apply' ? '提交申请' : '批准延期' }}</el-button>
      </template>
    </el-dialog>

    <!-- 方案审批（五到位） -->
    <el-dialog v-model="planVisible" title="重大隐患整改方案审批（FL-02）" width="520px">
      <el-form ref="planRef" label-width="120px">
        <el-form-item label="五到位确认" required>
          <el-checkbox-group>
            <div v-for="i in PLAN_ITEMS" :key="i.key"><el-checkbox v-model="planForm[i.key]" :label="i.text" /></div>
          </el-checkbox-group>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="planVisible = false">取消</el-button>
        <el-button type="primary" @click="submitPlan">审批通过</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>
