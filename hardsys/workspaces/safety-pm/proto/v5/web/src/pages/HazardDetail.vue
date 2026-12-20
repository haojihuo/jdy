<script setup lang="ts">
import { ref, computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage, ElMessageBox } from 'element-plus'
import { rows, update, label, tagType, userName, deptName, options } from '@/proto/data'
import { useHsStore, fmtDate } from '@/hs'

const route = useRoute()
const router = useRouter()
const store = useHsStore()

const list = rows('hazard')
const id = Number(route.params.id) || list[0]?.id
const row = computed(() => list.find(r => r.id === id) || list[0])

// 风险点四色判定依据与管控措施（原型内置）
const riskBase: Record<string, { basis: string; ctrl: string }> = {
  '配电室电气火灾': { basis: '涉及变配电设备，故障电流可能引燃绝缘层，判定为一般风险（蓝）', ctrl: '每日巡检配电柜温度，配齐灭火器材，年度电气检测' },
  '起重作业物体打击': { basis: '行车吊运频繁、下方有人行通道，判定为重大风险（红）', ctrl: '吊运前点检限位，划警戒区，持证操作，专人指挥' },
  '危化品泄漏中毒': { basis: '危化品储存量大、通风依赖单台风机，判定为重大风险（红）', ctrl: '双人收发、强制通风联锁、泄漏应急柜、季度演练' }
}
const riskColor: Record<string, string> = { major_risk: 'danger', larger_risk: 'warning', general_risk: 'info', low_risk: 'primary' }

// 全流程时间轴（按状态推导，含退回/延期留痕）
const trace = computed(() => {
  const r = row.value; if (!r) return []
  const arr: { t: string; txt: string; done: boolean }[] = [
    { t: '上报', txt: `${userName(r.reporter)} 通过${label('hazard', 'source', r.source)}提交隐患`, done: true },
    { t: '受理', txt: '安管员受理定级，指派责任部门与责任人', done: r.status !== 'pending' }
  ]
  if (r.status === 'rectifying' || r.status === 'reviewing' || r.status === 'closed')
    arr.push({ t: '整改提交', txt: `${userName(r.resp_user)} 提交整改结果与整改后照片`, done: true })
  if (r.status === 'reviewing' || r.status === 'closed')
    arr.push({ t: '复查', txt: '复查人核验整改现场，确认措施落实', done: r.status === 'closed' })
  if (r.status === 'closed') arr.push({ t: '闭环', txt: '复查通过，隐患单闭环归档', done: true })
  if (r.overdue) arr.push({ t: '延期留痕', txt: '整改期限临近，已发起延期申请留痕', done: true })
  return arr
})

const dialog = ref('')
const dialogVisible = computed({
  get: () => dialog.value !== '',
  set: (v: boolean) => { if (!v) dialog.value = '' }
})
const form = ref<Record<string, unknown>>({})

function open(name: string, data: Record<string, unknown> = {}) {
  form.value = data
  dialog.value = name
}

function finish(msg: string, status?: string) {
  if (row.value) update('hazard', row.value.id, status ? { status } : {})
  ElMessage.success(msg)
  dialog.value = ''
}

interface AcceptForm { level: string; risk_point: string; resp_user: number | null; deadline: string }
const acceptForm = ref<AcceptForm>({ level: 'general', risk_point: '', resp_user: null, deadline: '' })
const acceptFormRef = ref()
const acceptRules = {
  level: [{ required: true, message: '请选择隐患等级', trigger: 'change' }],
  risk_point: [{ required: true, message: '请填写关联风险点', trigger: 'blur' }],
  resp_user: [{ required: true, message: '请指派整改责任人', trigger: 'change' }],
  deadline: [{ required: true, message: '请选择整改期限', trigger: 'change' }]
}

function openAccept() {
  const r = row.value; if (!r) return
  // 整改时限规则预填：重大隐患 15 天，一般隐患 30 天（可覆盖）
  const days = (r.level || 'general') === 'major' ? 15 : 30
  const base = r.deadline || new Date(Date.now() + days * 86400000).toISOString().slice(0, 10)
  acceptForm.value = { level: r.level || 'general', risk_point: r.risk_point || '', resp_user: (r.resp_user as number) ?? null, deadline: base }
  dialog.value = 'accept'
}

const acceptRiskLevel = computed(() => row.value?.risk_level || 'general_risk')

function submitAccept() {
  acceptFormRef.value?.validate((ok: boolean) => {
    if (!ok || !row.value) return
    update('hazard', row.value.id, { ...acceptForm.value, status: 'rectifying' })
    ElMessage.success('已受理并指派整改责任人')
    dialog.value = ''
  })
}

function submitVoid() {
  const reason = form.value.reason as string
  if (!reason) { ElMessage.warning('请填写作废原因'); return }
  finish(`隐患已作废（FL-05）：${reason}`, 'voided')
}

function submitRectify() {
  const desc = form.value.desc as string
  if (!desc) { ElMessage.warning('请填写整改说明'); return }
  finish('整改已提交，等待复查', 'reviewing')
}

function reviewPass() {
  ElMessageBox.confirm('确认复查通过并闭环该隐患？', '复查确认', { type: 'warning' })
    .then(() => finish('复查通过，隐患已闭环', 'closed'))
    .catch(() => {})
}

function reviewReject() { finish('已退回整改中，请责任人重新整改', 'rectifying') }

function submitDelay() {
  const days = form.value.days
  if (!days) { ElMessage.warning('请填写延期天数'); return }
  finish(`延期申请已提交留痕（${days} 天）`)
}

function delayApprove() {
  ElMessageBox.confirm('同意该延期申请？', '延期审批', { type: 'warning' }).then(() => finish('延期审批通过')).catch(() => {})
}

function planApprove() {
  ElMessageBox.confirm('同意整改方案？', '方案审批').then(() => finish('整改方案审批通过')).catch(() => {})
}

function supervise() {
  ElMessageBox.confirm('对该隐患挂牌督办？', '挂牌督办').then(() => finish('已挂牌督办，将推送分管领导')).catch(() => {})
}

function goBack() { router.push('/hazards') }
</script>

<template>
  <HsPage :title="row ? row.no + ' 隐患详情' : '隐患详情'" description="单条隐患的全生命周期跟踪" plain>
    <template #actions>
      <el-button @click="goBack">返回台账</el-button>
      <el-button v-if="row?.status === 'pending'" v-can="'hazard.accept'" type="primary" @click="openAccept">受理定级指派</el-button>
      <el-button v-if="row?.status === 'pending'" v-can="'hazard.void'" type="danger" @click="open('void')">作废</el-button>
      <el-button v-if="row?.status === 'rectifying'" v-can="'hazard.rectify'" type="primary" @click="open('rectify')">整改提交</el-button>
      <el-button v-if="row?.status === 'reviewing'" v-can="'hazard.review'" type="primary" @click="reviewPass">复查通过</el-button>
      <el-button v-if="row?.status === 'reviewing'" v-can="'hazard.review'" @click="reviewReject">复查退回</el-button>
      <el-button v-if="row?.status === 'rectifying'" v-can="'hazard.delay_apply'" @click="open('delay')">延期申请</el-button>
      <el-button v-if="row?.overdue" v-can="'hazard.delay_approve'" @click="delayApprove">延期审批</el-button>
      <el-button v-if="row?.level === 'major'" v-can="'hazard.plan_approve'" type="primary" @click="planApprove">方案审批</el-button>
      <el-button v-if="row?.level === 'major'" v-can="'hazard.supervise'" @click="supervise">挂牌督办</el-button>
    </template>

    <el-row v-if="row" :gutter="16">
      <el-col :span="16">
        <el-card shadow="never">
          <template #header><b>基本信息</b></template>
          <el-descriptions :column="2" border>
            <el-descriptions-item label="单号">{{ row.no }}</el-descriptions-item>
            <el-descriptions-item label="状态"><el-tag :type="tagType('hazard','status',row.status)">{{ label('hazard','status',row.status) }}</el-tag></el-descriptions-item>
            <el-descriptions-item label="隐患描述" :span="2">{{ row.title }}</el-descriptions-item>
            <el-descriptions-item label="区域部位">{{ row.area }}</el-descriptions-item>
            <el-descriptions-item label="来源"><el-tag :type="tagType('hazard','source',row.source)" effect="plain">{{ label('hazard','source',row.source) }}</el-tag></el-descriptions-item>
            <el-descriptions-item label="分类"><el-tag :type="tagType('hazard','category',row.category)" effect="plain">{{ label('hazard','category',row.category) }}</el-tag></el-descriptions-item>
            <el-descriptions-item label="隐患等级"><el-tag :type="tagType('hazard','level',row.level)">{{ label('hazard','level',row.level) }}</el-tag></el-descriptions-item>
            <el-descriptions-item label="关联风险点">
              <el-tooltip placement="top">
                <template #content>
                  <div style="max-width:280px">判定依据：{{ riskBase[row.risk_point]?.basis || '—' }}<br/>管控措施：{{ riskBase[row.risk_point]?.ctrl || '—' }}</div>
                </template>
                <el-tag :type="(riskColor[row.risk_level] || 'info') as any">{{ label('hazard','risk_level',row.risk_level) }}</el-tag>
              </el-tooltip>
              <span style="margin-left:8px">{{ row.risk_point }}</span>
            </el-descriptions-item>
            <el-descriptions-item label="上报人">{{ userName(row.reporter) }}</el-descriptions-item>
            <el-descriptions-item label="责任部门">{{ deptName(row.resp_dept) }}</el-descriptions-item>
            <el-descriptions-item label="整改责任人">{{ userName(row.resp_user) }}</el-descriptions-item>
            <el-descriptions-item label="整改期限">{{ fmtDate(row.deadline) }}</el-descriptions-item>
            <el-descriptions-item label="是否逾期"><el-tag :type="row.overdue ? 'danger' : 'success'" effect="plain">{{ row.overdue ? '已逾期' : '未逾期' }}</el-tag></el-descriptions-item>
          </el-descriptions>
        </el-card>
      </el-col>
      <el-col :span="8">
        <el-card shadow="never">
          <template #header><b>整改前后对比</b></template>
          <div style="display:flex;gap:12px">
            <div style="flex:1">
              <el-tag type="danger" effect="plain" size="small">整改前</el-tag>
              <div style="margin-top:8px;padding:36px 8px;text-align:center;border:1px dashed var(--el-border-color);border-radius:4px;color:var(--el-text-color-secondary);font-size:12px">{{ row.photos }}<br/>（现场照片）</div>
            </div>
            <div style="flex:1">
              <el-tag type="success" effect="plain" size="small">整改后</el-tag>
              <div style="margin-top:8px;padding:36px 8px;text-align:center;border:1px dashed var(--el-border-color);border-radius:4px;color:var(--el-text-color-secondary);font-size:12px">{{ row.status === 'closed' || row.status === 'reviewing' ? 'IMG_AFTER_001.jpg（现场照片）' : '待整改提交后上传' }}</div>
            </div>
          </div>
        </el-card>
      </el-col>
    </el-row>

    <el-card shadow="never" style="margin-top:16px">
      <template #header><b>全流程时间轴</b></template>
      <el-timeline>
        <el-timeline-item v-for="(s, i) in trace" :key="i" :type="s.done ? 'primary' : 'info'" :hollow="!s.done">
          <b>{{ s.t }}</b>
          <div style="color:var(--el-text-color-secondary);font-size:13px">{{ s.txt }}</div>
        </el-timeline-item>
      </el-timeline>
    </el-card>

    <el-dialog v-model="dialogVisible" :title="dialog === 'accept' ? '受理定级指派' : dialog === 'void' ? '作废隐患' : dialog === 'rectify' ? '整改提交' : '延期申请'" width="520px" @closed="dialog = ''">
      <el-form v-if="dialog === 'accept'" ref="acceptFormRef" :model="acceptForm" :rules="acceptRules" label-width="120px">
        <el-form-item label="隐患等级" prop="level">
          <el-select v-model="acceptForm.level" style="width:100%">
            <el-option v-for="o in options('hazard','level')" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="关联风险点" prop="risk_point">
          <el-input v-model="acceptForm.risk_point" placeholder="输入风险点名称" />
        </el-form-item>
        <el-form-item label="风险等级">
          <el-tag :type="(riskColor[acceptRiskLevel] || 'info') as any">{{ label('hazard','risk_level',acceptRiskLevel) }}</el-tag>
          <span style="margin-left:8px;color:var(--el-text-color-secondary);font-size:12px">关联风险点自动带出</span>
        </el-form-item>
        <el-form-item label="整改责任人" prop="resp_user">
          <UserPicker v-model="acceptForm.resp_user" />
        </el-form-item>
        <el-form-item label="整改期限" prop="deadline">
          <el-date-picker v-model="acceptForm.deadline" type="date" value-format="YYYY-MM-DD" style="width:100%" placeholder="按整改时限规则预填，可覆盖" />
        </el-form-item>
      </el-form>
      <el-form v-else-if="dialog === 'void'" label-width="120px">
        <el-form-item label="作废原因" required>
          <el-input v-model="form.reason" type="textarea" :rows="3" placeholder="判非隐患 / 重复上报等（FL-05）" />
        </el-form-item>
      </el-form>
      <el-form v-else-if="dialog === 'rectify'" label-width="120px">
        <el-form-item label="整改说明" required>
          <el-input v-model="form.desc" type="textarea" :rows="3" placeholder="填写整改措施与完成情况" />
        </el-form-item>
        <el-form-item label="整改后照片">
          <el-input v-model="form.photo" placeholder="IMG_AFTER_001.jpg" />
        </el-form-item>
      </el-form>
      <el-form v-else label-width="120px">
        <el-form-item label="延期天数" required>
          <el-input-number v-model="form.days as number" :min="1" :max="90" />
        </el-form-item>
        <el-form-item label="延期原因">
          <el-input v-model="form.reason" type="textarea" :rows="2" placeholder="填写延期原因，留痕备查" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="dialog = ''">取消</el-button>
        <el-button v-if="dialog === 'accept'" type="primary" @click="submitAccept">确定受理</el-button>
        <el-button v-else-if="dialog === 'void'" type="danger" @click="submitVoid">确认作废</el-button>
        <el-button v-else-if="dialog === 'rectify'" type="primary" @click="submitRectify">提交整改</el-button>
        <el-button v-else type="primary" @click="submitDelay">提交申请</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>
