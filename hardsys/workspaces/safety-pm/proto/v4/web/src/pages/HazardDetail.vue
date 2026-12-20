<script setup lang="ts">
import { ref, computed, reactive } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import type { FormInstance, FormRules } from 'element-plus'
import { rows, options, label, tagType, userName, deptName, update, type Row } from '@/proto/data'
import { useHsStore, fmtDateTime } from '@/hs'

const route = useRoute()
const router = useRouter()
const store = useHsStore()
const rid = Number(route.params.id)

const row = ref<Row | null>(rows('hazard').find(r => r.id === rid) ?? null)
const refresh = () => { row.value = rows('hazard').find(r => r.id === rid) ?? null }
const st = computed(() => row.value?.status ?? '')

const dispUser = (v: unknown) => (typeof v === 'number' ? userName(v) : typeof v === 'string' && v ? v : '—')
const dispDept = (v: unknown) => (typeof v === 'number' ? deptName(v) : typeof v === 'string' && v ? v : '—')

interface RiskMeta { level: string; basis: string; measures: string }
const RISK_META: Record<string, RiskMeta> = {
  '配电室电气火灾': { level: 'yellow', basis: '存在可燃物与电气线路，事故后果为火灾，暴露频率较高', measures: '每日巡检配电柜温升，季度红外测温，配齐灭火器材' },
  '起重作业物体打击': { level: 'red', basis: '起重作业频繁，吊物下方有人员通行，一旦失控后果严重', measures: '作业前检查限位与吊索具，划定吊装警戒区，专人指挥' },
  '危化品泄漏中毒': { level: 'red', basis: '库存储量较大，通风失效时浓度易超限，毒性高', measures: '双路通风+浓度在线监测，配齐正压式呼吸器，双人作业' },
  '高处坠落': { level: 'orange', basis: '临边高处作业频次高，坠落高度超过2米', measures: '设置临边防护栏杆与安全网，作业人员全程系挂安全带' },
  '机械伤害': { level: 'yellow', basis: '设备旋转部位多，防护装置完好率需持续保持', measures: '传动部位加装防护罩，检修执行挂牌上锁' },
  '有限空间作业中毒窒息': { level: 'orange', basis: '空间封闭、通风差，气体危害隐蔽', measures: '作业前气体检测审批，机械通风，监护人全程在位' }
}
const riskMeta = computed<RiskMeta | null>(() => (row.value?.risk_point ? RISK_META[row.value.risk_point] ?? null : null))
const pointOptions = Object.keys(RISK_META).map(k => ({ value: k, label: k }))

interface LogItem { title: string; time: string; desc: string; type: 'primary' | 'success' | 'warning' | 'danger' | 'info' }
const extraLogs = ref<LogItem[]>([])
const delayPending = ref(false)
const supervised = ref(false)
const stageTime = (hours: number) =>
  new Date(Date.UTC(2026, 0, 4, 9, 0, 0) + (row.value?.id ?? 1) * 3 * 86400000 + hours * 3600000).toISOString()
const pushLog = (title: string, desc: string, type: LogItem['type']) =>
  extraLogs.value.push({ title, desc, type, time: new Date().toISOString() })

const timeline = computed<LogItem[]>(() => {
  const r = row.value
  if (!r) return []
  const items: LogItem[] = [
    { title: '隐患上报', time: stageTime(0), desc: `来源：${label('hazard', 'source', r.source)} · 上报人：${dispUser(r.reporter)} · 部位：${r.area}`, type: 'primary' }
  ]
  if (['rectifying', 'reviewing', 'closed'].includes(r.status))
    items.push({ title: '受理定级指派', time: stageTime(6), desc: `定级：${label('hazard', 'level', r.level)} · 责任部门：${dispDept(r.resp_dept)} · 整改责任人：${dispUser(r.resp_user)}`, type: 'primary' })
  if (['reviewing', 'closed'].includes(r.status))
    items.push({ title: '整改提交', time: stageTime(54), desc: '整改责任人已提交整改措施与现场照片，等待复查', type: 'primary' })
  if (r.status === 'reviewing')
    items.push({ title: '待复查', time: stageTime(78), desc: '复查人待处理，可通过或退回整改', type: 'warning' })
  if (r.status === 'closed')
    items.push({ title: '复查通过 · 闭环', time: stageTime(78), desc: '复查人确认整改到位，隐患闭环销号', type: 'success' })
  if (r.status === 'pending')
    items.push({ title: '待受理', time: stageTime(6), desc: '等待安管员受理定级并指派责任人', type: 'warning' })
  if (r.status === 'voided')
    items.push({ title: '作废', time: stageTime(6), desc: 'FL-05 判定非隐患/重复，隐患单作废', type: 'danger' })
  return [...items, ...extraLogs.value]
})

/* 受理定级指派 */
const acceptVisible = ref(false)
const acceptRef = ref<FormInstance | null>(null)
const acceptForm = reactive({ level: 'general', risk_point: '', resp_dept: null as number | null, resp_user: null as number | null, deadline: '' })
const acceptRules: FormRules = {
  level: [{ required: true, message: '请选择隐患等级', trigger: 'change' }],
  risk_point: [{ required: true, message: '请选择关联风险点', trigger: 'change' }],
  resp_user: [{ required: true, message: '请指派整改责任人', trigger: 'change' }],
  deadline: [{ required: true, message: '请选择整改期限', trigger: 'change' }]
}
const acceptPointMeta = computed(() => RISK_META[acceptForm.risk_point] ?? null)
const openAccept = () => {
  const r = row.value!
  acceptForm.level = r.level || 'general'
  acceptForm.risk_point = r.risk_point || pointOptions[0]?.value || ''
  acceptForm.resp_dept = typeof r.resp_dept === 'number' ? r.resp_dept : null
  acceptForm.resp_user = typeof r.resp_user === 'number' ? r.resp_user : null
  const d = new Date()
  d.setDate(d.getDate() + (acceptForm.level === 'major' ? 30 : 15))
  acceptForm.deadline = d.toISOString().slice(0, 10)
  acceptVisible.value = true
}
const submitAccept = () => {
  acceptRef.value?.validate((ok) => {
    if (!ok) return
    const m = RISK_META[acceptForm.risk_point]
    update('hazard', rid, {
      status: 'rectifying', level: acceptForm.level, risk_point: acceptForm.risk_point,
      risk_level: m?.level ?? 'blue', resp_dept: acceptForm.resp_dept, resp_user: acceptForm.resp_user,
      deadline: acceptForm.deadline, overdue: false
    })
    pushLog('受理定级指派', `定级：${label('hazard', 'level', acceptForm.level)} · 风险等级：${label('hazard', 'risk_level', m?.level ?? 'blue')} · 期限：${acceptForm.deadline}`, 'primary')
    refresh()
    acceptVisible.value = false
    ElMessage.success('受理完成，已指派整改责任人')
  })
}

/* 作废 FL-05 */
const voidVisible = ref(false)
const voidRef = ref<FormInstance | null>(null)
const voidForm = reactive({ type: '', reason: '' })
const voidRules: FormRules = {
  type: [{ required: true, message: '请选择作废类型', trigger: 'change' }],
  reason: [{ required: true, message: '请填写作废原因', trigger: 'blur' }]
}
const submitVoid = () => {
  voidRef.value?.validate((ok) => {
    if (!ok) return
    update('hazard', rid, { status: 'voided' })
    pushLog('作废', `${voidForm.type}：${voidForm.reason}`, 'danger')
    refresh()
    voidVisible.value = false
    ElMessage.success('隐患单已作废')
  })
}

/* 整改提交 */
const rectVisible = ref(false)
const rectRef = ref<FormInstance | null>(null)
const rectForm = reactive({ measures: '', note: '' })
const rectRules: FormRules = { measures: [{ required: true, message: '请填写整改措施', trigger: 'blur' }] }
const submitRect = () => {
  rectRef.value?.validate((ok) => {
    if (!ok) return
    update('hazard', rid, { status: 'reviewing' })
    pushLog('整改提交', `整改措施：${rectForm.measures}${rectForm.note ? '；说明：' + rectForm.note : ''}`, 'primary')
    refresh()
    rectVisible.value = false
    ElMessage.success('整改已提交，等待复查')
  })
}

/* 复查 */
const reviewPass = () => {
  const r = row.value!
  ElMessageBox.confirm(`确认复查通过并闭环 ${r.no}？`, '复查通过', { type: 'success', confirmButtonText: '确认闭环', cancelButtonText: '取消' })
    .then(() => {
      update('hazard', rid, { status: 'closed', overdue: false })
      pushLog('复查通过 · 闭环', `复查人：${store.user?.name ?? '—'} 确认整改到位，隐患闭环销号`, 'success')
      refresh()
      ElMessage.success('隐患已闭环')
    }).catch(() => {})
}
const rejVisible = ref(false)
const rejRef = ref<FormInstance | null>(null)
const rejForm = reactive({ reason: '' })
const rejRules: FormRules = { reason: [{ required: true, message: '请填写退回原因', trigger: 'blur' }] }
const submitReject = () => {
  rejRef.value?.validate((ok) => {
    if (!ok) return
    update('hazard', rid, { status: 'rectifying' })
    pushLog('复查退回（FL-01）', `复查不通过，退回整改中。原因：${rejForm.reason}`, 'danger')
    refresh()
    rejVisible.value = false
    ElMessage.warning('已退回整改责任人，请重新整改后提交')
  })
}

/* 延期 */
const delayVisible = ref(false)
const delayRef = ref<FormInstance | null>(null)
const delayForm = reactive({ days: 7, reason: '' })
const delayRules: FormRules = { reason: [{ required: true, message: '请填写延期原因', trigger: 'blur' }] }
const canDelayApply = computed(() => ['rectifying', 'reviewing'].includes(st.value) && !delayPending.value)
const submitDelay = () => {
  delayRef.value?.validate((ok) => {
    if (!ok) return
    pushLog('发起延期申请（待审批）', `申请延期 ${delayForm.days} 天，原因：${delayForm.reason}`, 'warning')
    delayPending.value = true
    delayVisible.value = false
    ElMessage.success('延期申请已提交，等待分管领导审批')
  })
}
const approveDelay = () => {
  const r = row.value
  if (!r?.deadline) return
  ElMessageBox.confirm(`同意将该隐患整改期限延期 7 天？原期限：${r.deadline}`, '延期审批', { type: 'warning', confirmButtonText: '同意延期', cancelButtonText: '取消' })
    .then(() => {
      const nd = new Date(r.deadline + 'T00:00:00Z')
      nd.setUTCDate(nd.getUTCDate() + 7)
      update('hazard', rid, { deadline: nd.toISOString().slice(0, 10), overdue: false })
      pushLog('延期审批通过', `分管领导同意延期，整改期限调整为 ${nd.toISOString().slice(0, 10)}`, 'warning')
      delayPending.value = false
      refresh()
      ElMessage.success('已同意延期申请')
    }).catch(() => {})
}

/* 方案审批 / 挂牌督办 */
const approvePlan = () => {
  ElMessageBox.confirm('重大隐患须审批整改方案后方可施工，确认通过该整改方案？', '方案审批', { type: 'primary' as never, confirmButtonText: '审批通过', cancelButtonText: '取消' })
    .then(() => {
      pushLog('整改方案审批通过', `审批人：${store.user?.name ?? '—'}，可按方案组织整改`, 'primary')
      ElMessage.success('整改方案已审批通过')
    }).catch(() => {})
}
const supervise = () => {
  const r = row.value!
  ElMessageBox.confirm(`确认对 ${r.no} 实施挂牌督办？`, '挂牌督办', { type: 'warning', confirmButtonText: '确认挂牌', cancelButtonText: '取消' })
    .then(() => {
      supervised.value = true
      pushLog('挂牌督办', `主要负责人对该隐患实施挂牌督办，跟踪至闭环`, 'danger')
      ElMessage.success('已挂牌督办')
    }).catch(() => {})
}
</script>
<template>
  <HsPage title="隐患详情" :description="row ? `${row.no} · 隐患全生命周期跟踪` : '隐患单不存在'">
    <template #actions>
      <el-button @click="router.push('/hazards')">返回台账</el-button>
    </template>

    <el-empty v-if="!row" description="未找到该隐患单" />
    <template v-else>
      <el-row :gutter="16">
        <el-col :span="14">
          <el-card header="基本信息">
            <el-descriptions :column="2" border>
              <el-descriptions-item label="单号">{{ row.no }}</el-descriptions-item>
              <el-descriptions-item label="状态">
                <el-tag :type="tagType('hazard', 'status', row.status)">{{ label('hazard', 'status', row.status) }}</el-tag>
              </el-descriptions-item>
              <el-descriptions-item label="隐患等级">
                <el-tag :type="tagType('hazard', 'level', row.level)">{{ label('hazard', 'level', row.level) }}</el-tag>
              </el-descriptions-item>
              <el-descriptions-item label="来源">
                <el-tag :type="tagType('hazard', 'source', row.source)">{{ label('hazard', 'source', row.source) }}</el-tag>
              </el-descriptions-item>
              <el-descriptions-item label="分类">
                <el-tag :type="tagType('hazard', 'category', row.category)">{{ label('hazard', 'category', row.category) }}</el-tag>
              </el-descriptions-item>
              <el-descriptions-item label="区域部位">{{ row.area || '—' }}</el-descriptions-item>
              <el-descriptions-item label="上报人">{{ dispUser(row.reporter) }}</el-descriptions-item>
              <el-descriptions-item label="责任部门">{{ dispDept(row.resp_dept) }}</el-descriptions-item>
              <el-descriptions-item label="整改责任人">{{ dispUser(row.resp_user) }}</el-descriptions-item>
              <el-descriptions-item label="整改期限">{{ row.deadline || '待定' }}</el-descriptions-item>
              <el-descriptions-item label="是否逾期">
                <el-tag :type="row.overdue ? 'danger' : 'success'">{{ row.overdue ? '已逾期' : '未逾期' }}</el-tag>
              </el-descriptions-item>
              <el-descriptions-item label="关联风险点">
                <el-tooltip v-if="riskMeta" placement="top">
                  <template #content>
                    <div>判定依据：{{ riskMeta.basis }}</div>
                    <div>管控措施：{{ riskMeta.measures }}</div>
                  </template>
                  <el-tag :type="tagType('hazard', 'risk_level', riskMeta.level)" effect="dark" style="cursor: pointer">
                    {{ row.risk_point }} · {{ label('hazard', 'risk_level', riskMeta.level) }}
                  </el-tag>
                </el-tooltip>
                <span v-else>—</span>
              </el-descriptions-item>
              <el-descriptions-item label="隐患描述" :span="2">{{ row.title }}</el-descriptions-item>
            </el-descriptions>
          </el-card>
        </el-col>
        <el-col :span="10">
          <el-card header="整改前后照片对比">
            <div class="photo-row">
              <div class="photo-box">
                <div class="photo-label">整改前</div>
                <div class="photo-body">
                  <IconPicture class="photo-icon" />
                  <div>{{ row.photos || '无现场照片' }}</div>
                </div>
              </div>
              <div class="photo-box">
                <div class="photo-label">整改后</div>
                <div class="photo-body" :class="{ 'photo-empty': row.status !== 'closed' }">
                  <template v-if="row.status === 'closed'">
                    <IconPicture class="photo-icon" />
                    <div>{{ row.photos }}</div>
                  </template>
                  <template v-else>整改后照片待复查闭环后归档</template>
                </div>
              </div>
            </div>
          </el-card>
        </el-col>
      </el-row>

      <el-card header="全流程时间轴（操作审计留痕）" class="mt16">
        <el-timeline>
          <el-timeline-item v-for="(it, i) in timeline" :key="i" :type="it.type" :timestamp="it.time ? fmtDateTime(it.time) : ''" placement="top">
            <div class="log-title">{{ it.title }}</div>
            <div class="log-desc">{{ it.desc }}</div>
          </el-timeline-item>
        </el-timeline>
      </el-card>

      <el-card header="状态流转操作" class="mt16">
        <el-space wrap>
          <el-button v-if="st === 'pending'" v-can="'hazard.accept'" type="primary" @click="openAccept">受理定级指派</el-button>
          <el-button v-if="st === 'pending'" v-can="'hazard.void'" type="danger" @click="voidVisible = true">作废</el-button>
          <el-button v-if="st === 'rectifying'" v-can="'hazard.rectify'" type="primary" @click="rectVisible = true">整改提交</el-button>
          <el-button v-if="st === 'reviewing'" v-can="'hazard.review'" type="primary" @click="reviewPass">复查通过</el-button>
          <el-button v-if="st === 'reviewing'" v-can="'hazard.review'" @click="rejVisible = true">复查退回</el-button>
          <el-button v-if="canDelayApply" v-can="'hazard.delay_apply'" @click="delayVisible = true">延期申请</el-button>
          <el-button v-if="delayPending && ['rectifying', 'reviewing'].includes(st)" v-can="'hazard.delay_approve'" type="warning" @click="approveDelay">延期审批</el-button>
          <el-button v-if="st === 'rectifying' && row.level === 'major'" v-can="'hazard.plan_approve'" type="primary" @click="approvePlan">方案审批</el-button>
          <el-button v-if="['rectifying', 'reviewing'].includes(st)" v-can="'hazard.supervise'" :disabled="supervised" @click="supervise">挂牌督办</el-button>
        </el-space>
        <div class="hint">
          当前状态：<el-tag :type="tagType('hazard', 'status', st)">{{ label('hazard', 'status', st) }}</el-tag>
          <span class="hint-text">操作按钮按当前状态与角色权限（v-can）动态显示</span>
        </div>
      </el-card>
    </template>

    <el-dialog v-model="acceptVisible" title="受理定级指派" width="560px">
      <el-form ref="acceptRef" :model="acceptForm" :rules="acceptRules" label-width="120px">
        <el-form-item label="隐患定级" prop="level">
          <el-radio-group v-model="acceptForm.level">
            <el-radio v-for="o in options('hazard', 'level')" :key="o.value" :value="o.value">{{ o.label }}</el-radio>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="关联风险点" prop="risk_point">
          <el-select v-model="acceptForm.risk_point" style="width: 100%" placeholder="请选择风险点">
            <el-option v-for="p in pointOptions" :key="p.value" :value="p.value" :label="p.label" />
          </el-select>
          <div v-if="acceptPointMeta" class="risk-hint">
            <el-tag :type="tagType('hazard', 'risk_level', acceptPointMeta.level)" size="small">
              自动带出：{{ label('hazard', 'risk_level', acceptPointMeta.level) }}
            </el-tag>
            <div class="risk-hint-text">判定依据：{{ acceptPointMeta.basis }}；管控措施：{{ acceptPointMeta.measures }}</div>
          </div>
        </el-form-item>
        <el-form-item label="责任部门">
          <DeptPicker v-model="acceptForm.resp_dept" />
        </el-form-item>
        <el-form-item label="整改责任人" prop="resp_user">
          <UserPicker v-model="acceptForm.resp_user" />
        </el-form-item>
        <el-form-item label="整改期限" prop="deadline">
          <el-date-picker v-model="acceptForm.deadline" type="date" value-format="YYYY-MM-DD" style="width: 100%" />
          <div class="risk-hint-text">已按整改时限规则预填（一般 15 天 / 重大 30 天），可覆盖</div>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="acceptVisible = false">取消</el-button>
        <el-button type="primary" @click="submitAccept">确认受理</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="voidVisible" title="作废隐患单（FL-05）" width="480px">
      <el-form ref="voidRef" :model="voidForm" :rules="voidRules" label-width="100px">
        <el-form-item label="作废类型" prop="type">
          <el-select v-model="voidForm.type" style="width: 100%" placeholder="请选择">
            <el-option value="判非隐患" label="判非隐患" />
            <el-option value="重复上报" label="重复上报" />
          </el-select>
        </el-form-item>
        <el-form-item label="作废原因" prop="reason">
          <el-input v-model="voidForm.reason" type="textarea" :rows="3" placeholder="必填，请说明判定依据" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="voidVisible = false">取消</el-button>
        <el-button type="danger" @click="submitVoid">确认作废</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="rectVisible" title="整改提交" width="520px">
      <el-form ref="rectRef" :model="rectForm" :rules="rectRules" label-width="100px">
        <el-form-item label="整改措施" prop="measures">
          <el-input v-model="rectForm.measures" type="textarea" :rows="3" placeholder="请填写已采取的整改措施" />
        </el-form-item>
        <el-form-item label="补充说明">
          <el-input v-model="rectForm.note" type="textarea" :rows="2" placeholder="选填" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="rectVisible = false">取消</el-button>
        <el-button type="primary" @click="submitRect">提交整改</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="rejVisible" title="复查退回（FL-01）" width="480px">
      <el-form ref="rejRef" :model="rejForm" :rules="rejRules" label-width="100px">
        <el-form-item label="退回原因" prop="reason">
          <el-input v-model="rejForm.reason" type="textarea" :rows="3" placeholder="不通过将退回整改中，请说明原因" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="rejVisible = false">取消</el-button>
        <el-button type="danger" @click="submitReject">确认退回</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="delayVisible" title="延期申请" width="480px">
      <el-form ref="delayRef" :model="delayForm" :rules="delayRules" label-width="100px">
        <el-form-item label="拟延期天数">
          <el-input-number v-model="delayForm.days" :min="1" :max="60" />
        </el-form-item>
        <el-form-item label="延期原因" prop="reason">
          <el-input v-model="delayForm.reason" type="textarea" :rows="3" placeholder="必填，请说明客观原因" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="delayVisible = false">取消</el-button>
        <el-button type="primary" @click="submitDelay">提交申请</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>

<style scoped>
.mt16 { margin-top: 16px; }
.photo-row { display: flex; gap: 16px; }
.photo-box { flex: 1; min-width: 0; }
.photo-label {
  font-size: 13px;
  color: var(--el-text-color-secondary);
  margin-bottom: 8px;
}
.photo-body {
  border: 1px dashed var(--el-border-color);
  border-radius: 4px;
  padding: 24px 12px;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 8px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
  text-align: center;
}
.photo-empty { color: var(--el-text-color-placeholder); }
.photo-icon { font-size: 28px; color: var(--el-text-color-placeholder); }
.log-title { font-weight: 600; }
.log-desc {
  font-size: 13px;
  color: var(--el-text-color-secondary);
  margin-top: 4px;
}
.hint {
  margin-top: 12px;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}
.hint-text { margin-left: 12px; }
.risk-hint { margin-top: 8px; width: 100%; }
.risk-hint-text {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  margin-top: 4px;
  line-height: 1.6;
}
</style>
