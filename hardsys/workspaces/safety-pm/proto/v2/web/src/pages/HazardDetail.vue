<template>
  <HsPage title="隐患详情" :description="`${row.no} · 状态：${statusLabel}`">
    <template #actions>
      <el-button @click="router.push('/hazards')">返回台账</el-button>
      <el-button
        v-for="a in actions"
        :key="a.key"
        v-can="a.perm"
        :type="a.type"
        @click="onAction(a.key)"
      >{{ a.label }}</el-button>
    </template>

    <el-alert
      v-if="row.level === 'major' && !['closed', 'voided'].includes(row.status)"
      class="blk"
      type="warning"
      show-icon
      :closable="false"
      title="重大隐患：须完成治理方案审批并挂牌督办后方可闭环"
    />

    <el-card shadow="never" class="blk">
      <template #header><span class="card-title">隐患基本信息</span></template>
      <el-descriptions :column="3" border>
        <el-descriptions-item label="单号">{{ row.no }}</el-descriptions-item>
        <el-descriptions-item label="状态">
          <el-tag :type="tagType('hazard', 'status', row.status)">{{ statusLabel }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="等级">
          <el-tag :type="tagType('hazard', 'level', row.level)">{{ levelLabel }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="来源">
          <el-tag :type="tagType('hazard', 'source', row.source)">{{ srcLabel }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="分类">
          <el-tag :type="tagType('hazard', 'category', row.category)">{{ catLabel }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="区域部位">{{ row.area }}</el-descriptions-item>
        <el-descriptions-item label="隐患描述" :span="3">{{ row.title }}</el-descriptions-item>
        <el-descriptions-item label="上报人">{{ u(row.reporter) }}</el-descriptions-item>
        <el-descriptions-item label="责任部门">{{ d(row.resp_dept) || '待指派' }}</el-descriptions-item>
        <el-descriptions-item label="整改责任人">{{ u(row.resp_user) || '待指派' }}</el-descriptions-item>
        <el-descriptions-item label="整改期限">{{ row.deadline || '待定' }}</el-descriptions-item>
        <el-descriptions-item label="是否逾期">
          <el-tag :type="row.overdue ? 'danger' : 'success'" size="small">{{ row.overdue ? '已逾期' : '未逾期' }}</el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="关联风险点">{{ row.risk_point }}</el-descriptions-item>
        <el-descriptions-item v-if="row.rectify_note" label="整改说明" :span="3">{{ row.rectify_note }}</el-descriptions-item>
        <el-descriptions-item v-if="row.void_reason" label="作废原因" :span="3">{{ row.void_reason }}</el-descriptions-item>
      </el-descriptions>
    </el-card>

    <el-card shadow="never" class="blk">
      <template #header><span class="card-title">整改前后照片对比</span></template>
      <el-row :gutter="16">
        <el-col :span="12">
          <div class="photo-panel">
            <div class="photo-head">整改前</div>
            <div class="photo-box">
              <el-icon class="photo-icon"><IconPicture /></el-icon>
              <div class="photo-name">{{ row.photos || '暂无照片' }}</div>
            </div>
          </div>
        </el-col>
        <el-col :span="12">
          <div class="photo-panel">
            <div class="photo-head">整改后</div>
            <div class="photo-box">
              <el-icon class="photo-icon"><IconPicture /></el-icon>
              <div class="photo-name">{{ afterPhoto || '待整改提交后归档' }}</div>
            </div>
          </div>
        </el-col>
      </el-row>
    </el-card>

    <el-card shadow="never" class="blk">
      <template #header><span class="card-title">全流程时间轴（操作审计留痕，含退回轮次与延期记录）</span></template>
      <el-timeline>
        <el-timeline-item
          v-for="(l, i) in logs"
          :key="i"
          :timestamp="l.at"
          :color="colorOf(l.action)"
          placement="top"
        >
          <div class="tl-title">{{ l.action }}</div>
          <div class="tl-meta">操作人：{{ l.operator }}</div>
          <div v-if="l.remark" class="tl-meta">{{ l.remark }}</div>
        </el-timeline-item>
      </el-timeline>
    </el-card>

    <ActionDialog v-model="dlgVisible" :action="curAction" :hazard="row" @confirm="onConfirm" />
  </HsPage>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ElMessage } from 'element-plus'
import ActionDialog from './HazardDetail/ActionDialog.vue'
import { rows, insert, update, label, tagType, userName, deptName } from '@/proto/data'
import { useHsStore, fmtDateTime } from '@/hs'

type Rec = Record<string, any>
const route = useRoute()
const router = useRouter()
const store = useHsStore()

const all = rows('hazard') as unknown as Rec[]
const idNum = Number(route.params.id)
const row = ref<Rec>(all.find((h) => h.id === idNum) ?? all[0])

const statusLabel = computed(() => label('hazard', 'status', row.value.status))
const levelLabel = computed(() => label('hazard', 'level', row.value.level))
const srcLabel = computed(() => label('hazard', 'source', row.value.source))
const catLabel = computed(() => label('hazard', 'category', row.value.category))
const u = (v: unknown) => (typeof v === 'number' ? userName(v) || '' : (v as string) || '')
const d = (v: unknown) => (typeof v === 'number' ? deptName(v) || '' : (v as string) || '')

const afterPhoto = computed(() => {
  if (['reviewing', 'closed'].includes(row.value.status) && row.value.rectify_photo) return row.value.rectify_photo
  return ''
})

const logs = ref<Rec[]>([])
function loadLogs() {
  const no = row.value.no
  let list: Rec[] = []
  try {
    list = ((rows('audit_log') as unknown as Rec[]) || []).filter((e) => e && e.biz_no === no)
  } catch {
    list = []
  }
  if (!list.length) list = deriveLogs(row.value)
  logs.value = list
}
function deriveLogs(r: Rec): Rec[] {
  const days = r.level === 'major' ? 60 : 15
  const base = new Date(r.deadline || Date.now()).getTime() - days * 864e5
  const at = (n: number) => fmtDateTime(new Date(base + n * 864e5).toISOString())
  const s = r.status
  const list: Rec[] = [
    { action: '隐患上报', at: at(0), operator: u(r.reporter), remark: `来源：${srcLabel.value}；${r.title}` }
  ]
  if (s !== 'pending')
    list.push({ action: '受理定级指派', at: at(1), operator: '安全管理员', remark: `定级：${levelLabel.value}；责任部门：${d(r.resp_dept)}；期限：${r.deadline}` })
  if (['reviewing', 'closed'].includes(s))
    list.push({ action: '整改提交', at: at(Math.min(days - 3, 10)), operator: u(r.resp_user), remark: '整改完成，提交复查' })
  if (s === 'closed')
    list.push({ action: '复查通过·闭环', at: at(days - 1), operator: '安全管理员', remark: '复查合格，隐患闭环' })
  if (s === 'voided')
    list.push({ action: '作废', at: at(2), operator: '安全管理员', remark: r.void_reason || '重复上报，作废处理' })
  return list
}
function colorOf(action: string) {
  if (action.includes('退回') || action.includes('作废') || action.includes('驳回')) return 'var(--el-color-danger)'
  if (action.includes('闭环') || action.includes('通过') || action.includes('同意')) return 'var(--el-color-success)'
  if (action.includes('延期')) return 'var(--el-color-warning)'
  return 'var(--el-color-primary)'
}

const actions = computed(() => {
  const r = row.value
  const s = r.status
  const out: { key: string; label: string; type: 'primary' | 'danger' | 'default'; perm: string }[] = []
  if (s === 'pending') {
    out.push({ key: 'accept', label: '受理定级指派', type: 'primary', perm: 'hazard.accept' })
    out.push({ key: 'void', label: '作废', type: 'danger', perm: 'hazard.void' })
  }
  if (s === 'rectifying') {
    out.push({ key: 'rectify', label: '整改提交', type: 'primary', perm: 'hazard.rectify' })
    if (r.delay_status !== 'pending') out.push({ key: 'delay_apply', label: '延期申请', type: 'default', perm: 'hazard.delay_apply' })
    else out.push({ key: 'delay_approve', label: '延期审批', type: 'default', perm: 'hazard.delay_approve' })
  }
  if (s === 'reviewing') {
    out.push({ key: 'review_pass', label: '复查通过', type: 'primary', perm: 'hazard.review' })
    out.push({ key: 'review_reject', label: '复查退回', type: 'default', perm: 'hazard.review' })
  }
  if (r.level === 'major' && ['pending', 'rectifying'].includes(s)) {
    if (!r.plan_status) out.push({ key: 'plan_approve', label: '方案审批', type: 'primary', perm: 'hazard.plan_approve' })
    if (!r.supervised) out.push({ key: 'supervise', label: '挂牌督办', type: 'default', perm: 'hazard.supervise' })
  }
  return out
})

const dlgVisible = ref(false)
const curAction = ref('')
function onAction(k: string) {
  if (k === 'delay_apply') {
    const dl = new Date(row.value.deadline).getTime()
    if (!isNaN(dl) && Math.ceil((dl - Date.now()) / 864e5) > 10) {
      ElMessage.warning('整改期限届满10日前方可申请延期')
      return
    }
  }
  curAction.value = k
  dlgVisible.value = true
}

const TITLES: Rec = {
  accept: '受理定级指派', void: '作废', rectify: '整改提交', review_pass: '复查通过·闭环',
  review_reject: '复查退回', delay_apply: '延期申请', delay_approve: '延期审批',
  plan_approve: '方案审批', supervise: '挂牌督办'
}
function addDays(base: string, n: number) {
  const t = base ? new Date(base).getTime() : Date.now()
  return new Date(t + n * 864e5).toISOString().slice(0, 10)
}
function remarkOf(k: string, data: Rec) {
  const p: string[] = []
  if (k === 'accept') p.push(`定级：${label('hazard', 'level', data.level)}`, `责任部门：${data.resp_dept}`, `责任人：${data.resp_user}`, `期限：${data.deadline}`)
  if (k === 'void') p.push(data.reason)
  if (k === 'rectify') p.push(data.note, data.photo ? `整改后照片：${data.photo}` : '')
  if (k === 'review_pass' || k === 'plan_approve') p.push(data.comment)
  if (k === 'review_reject') p.push(data.comment, '退回整改中，重新整改')
  if (k === 'delay_apply') p.push(`申请延期${data.days}天；原因：${data.reason}`)
  if (k === 'delay_approve') p.push(data.result === 'approve' ? `同意延期至 ${addDays(row.value.deadline, row.value.delay_days || 7)}` : '驳回延期申请', data.comment)
  if (k === 'supervise') p.push(data.comment)
  return p.filter(Boolean).join('；')
}
function onConfirm(data: Rec) {
  const h = row.value
  const k = curAction.value
  const patch: Rec = {}
  if (k === 'accept') {
    patch.level = data.level
    patch.resp_dept = data.resp_dept
    patch.resp_user = data.resp_user
    patch.deadline = data.deadline
    patch.status = 'rectifying'
  } else if (k === 'void') {
    patch.status = 'voided'
    patch.void_reason = data.reason
  } else if (k === 'rectify') {
    patch.status = 'reviewing'
    patch.rectify_note = data.note
    patch.rectify_photo = data.photo
  } else if (k === 'review_pass') {
    patch.status = 'closed'
  } else if (k === 'review_reject') {
    patch.status = 'rectifying'
  } else if (k === 'delay_apply') {
    patch.delay_status = 'pending'
    patch.delay_days = data.days
  } else if (k === 'delay_approve') {
    if (data.result === 'approve') {
      patch.delay_status = 'approved'
      patch.deadline = addDays(h.deadline, h.delay_days || 7)
    } else {
      patch.delay_status = 'rejected'
    }
  } else if (k === 'plan_approve') {
    patch.plan_status = 'approved'
  } else if (k === 'supervise') {
    patch.supervised = true
  }
  update('hazard', h.id, patch)
  insert('audit_log', {
    biz_no: h.no,
    action: TITLES[k] || k,
    operator: (store.user as Rec)?.name || '当前用户',
    at: fmtDateTime(new Date().toISOString()),
    remark: remarkOf(k, data)
  })
  ElMessage.success(`操作成功：${TITLES[k] || k}`)
  dlgVisible.value = false
  row.value = (rows('hazard') as unknown as Rec[]).find((x) => x.id === h.id) ?? h
  loadLogs()
}
loadLogs()
</script>

<style scoped>
.blk {
  margin-bottom: 16px;
}
.card-title {
  font-weight: 600;
}
.photo-panel {
  border: 1px solid var(--el-border-color);
  border-radius: 4px;
  overflow: hidden;
}
.photo-head {
  padding: 8px 12px;
  border-bottom: 1px solid var(--el-border-color);
  font-size: 13px;
  font-weight: 600;
}
.photo-box {
  height: 180px;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 8px;
  background: var(--el-fill-color-lighter);
}
.photo-icon {
  font-size: 40px;
  color: var(--el-text-color-secondary);
}
.photo-name {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.tl-title {
  font-size: 14px;
  font-weight: 600;
}
.tl-meta {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  margin-top: 2px;
}
</style>
