<script setup lang="ts">
import { ref, reactive, computed } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import type { FormInstance } from 'element-plus'
import { rows, insert, update, remove, options, label, tagType } from '@/proto/data'

interface Node { id: number; name: string; type: string; leader: string; post?: string; phone: string; children?: Node[] }
interface DRule { level: string; category: string; days: number; overridable: boolean }

const active = ref('org')
const tabs = [
  { key: 'org', label: '组织与人员', icon: 'IconOfficeBuilding' },
  { key: 'area', label: '区域/部位字典', icon: 'IconMapLocation' },
  { key: 'cat', label: '分类/等级字典', icon: 'IconCollection' },
  { key: 'deadline', label: '整改时限规则', icon: 'IconTimer' },
  { key: 'remind', label: '提醒与升级规则', icon: 'IconBell' },
  { key: 'role', label: '角色权限', icon: 'IconLock' },
  { key: 'risk', label: '风险点清单', icon: 'IconWarning' }
]

/* ---------- 组织与区域树 ---------- */
let nextId = 100
const orgRows = ref<Node[]>([
  { id: 1, name: '华瑞化工有限公司', type: '公司', leader: '张建国', post: '总经理', phone: '13800000001', children: [
    { id: 2, name: '安全环保部', type: '部门', leader: '李国强', post: '部长', phone: '13800000002', children: [
      { id: 21, name: '一车间', type: '车间', leader: '王海燕', post: '车间主任', phone: '13800000021' },
      { id: 22, name: '刘芳', type: '人员', leader: '', post: '安全专员', phone: '13800000022' },
      { id: 23, name: '赵鹏', type: '人员', leader: '', post: '环保专员', phone: '13800000023' }
    ] },
    { id: 3, name: '生产运行部', type: '部门', leader: '陈志远', post: '部长', phone: '13800000003', children: [
      { id: 31, name: '一车间', type: '车间', leader: '王海燕', post: '车间主任', phone: '13800000031' },
      { id: 32, name: '二车间', type: '车间', leader: '周建军', post: '车间主任', phone: '13800000032' },
      { id: 33, name: '孙丽', type: '人员', leader: '', post: '生产调度员', phone: '13800000033' }
    ] },
    { id: 4, name: '设备工程部', type: '部门', leader: '吴国栋', post: '部长', phone: '13800000004', children: [
      { id: 41, name: '机修车间', type: '车间', leader: '郑涛', post: '车间主任', phone: '13800000041' },
      { id: 42, name: '马小峰', type: '人员', leader: '', post: '设备工程师', phone: '13800000042' }
    ] },
    { id: 5, name: '综合管理部', type: '部门', leader: '何丽萍', post: '部长', phone: '13800000005', children: [
      { id: 51, name: '林晓燕', type: '人员', leader: '', post: '人事专员', phone: '13800000051' }
    ] }
  ] }
])
const areaRows = ref<Node[]>([
  { id: 11, name: '南厂区', type: '厂区', leader: '刘志明', phone: '13900000001', children: [
    { id: 12, name: '一车间', type: '车间', leader: '王海燕', phone: '13900000002', children: [
      { id: 13, name: '反应装置', type: '装置', leader: '赵敏', phone: '13900000003', children: [
        { id: 14, name: '反应釜R101点位', type: '点位', leader: '赵敏', phone: '13900000004' },
        { id: 15, name: '反应釜R102点位', type: '点位', leader: '赵敏', phone: '13900000005' }
      ] },
      { id: 16, name: '蒸馏装置', type: '装置', leader: '高翔', phone: '13900000006', children: [
        { id: 17, name: '精馏塔T201点位', type: '点位', leader: '高翔', phone: '13900000007' }
      ] }
    ] },
    { id: 18, name: '仓储车间', type: '车间', leader: '钱进', phone: '13900000008', children: [
      { id: 19, name: '危化品仓库', type: '装置', leader: '钱进', phone: '13900000009', children: [
        { id: 20, name: '库区堆放点位', type: '点位', leader: '钱进', phone: '13900000010' }
      ] }
    ] },
    { id: 24, name: '污水处理装置', type: '装置', leader: '孙浩', phone: '13900000011', children: [
      { id: 25, name: '曝气池点位', type: '点位', leader: '孙浩', phone: '13900000012' }
    ] }
  ] },
  { id: 26, name: '北厂区', type: '厂区', leader: '李红梅', phone: '13900000013', children: [
    { id: 27, name: '二车间', type: '车间', leader: '周建军', phone: '13900000014', children: [
      { id: 28, name: '合成装置', type: '装置', leader: '杜鹏', phone: '13900000015', children: [
        { id: 29, name: '合成釜S301点位', type: '点位', leader: '杜鹏', phone: '13900000016' }
      ] }
    ] },
    { id: 30, name: '动力车间', type: '车间', leader: '冯刚', phone: '13900000017', children: [
      { id: 34, name: '配电室点位', type: '点位', leader: '冯刚', phone: '13900000018' }
    ] }
  ] }
])
const keyword = ref('')
const expanded = ref(true)

function matchNode(n: Node, kw: string) {
  return n.name.includes(kw) || (n.leader || '').includes(kw) || (n.phone || '').includes(kw) || (n.post || '').includes(kw)
}
function filterTree(list: Node[], kw: string): Node[] {
  const out: Node[] = []
  for (const n of list) {
    const kids = n.children ? filterTree(n.children, kw) : undefined
    if (matchNode(n, kw)) out.push(kids && kids.length ? { ...n, children: kids } : { ...n })
    else if (kids && kids.length) out.push({ ...n, children: kids })
  }
  return out
}
const displayRows = computed<Node[]>(() => {
  const list = active.value === 'org' ? orgRows.value : areaRows.value
  return keyword.value ? filterTree(list, keyword.value.trim()) : list
})

const nodeDlg = ref(false)
const nodeTarget = ref('org')
const nodeFormRef = ref<FormInstance>()
const nodeForm = ref<Node & { parent: number }>({ id: 0, parent: 0, name: '', type: '', leader: '', post: '', phone: '' })
const nodeRules = { name: [{ required: true, message: '请输入名称', trigger: 'blur' }], type: [{ required: true, message: '请选择层级类型', trigger: 'change' }] }
const typeOpts = computed(() => (nodeTarget.value === 'org' ? ['公司', '部门', '车间', '人员'] : ['厂区', '车间', '装置', '点位']))

function findNode(list: Node[], id: number): Node | undefined {
  for (const n of list) {
    if (n.id === id) return n
    if (n.children) { const r = findNode(n.children, id); if (r) return r }
  }
}
function removeNode(list: Node[], id: number): boolean {
  const i = list.findIndex(n => n.id === id)
  if (i > -1) { list.splice(i, 1); return true }
  return list.some(n => (n.children ? removeNode(n.children, id) : false))
}
function openNode(target: string, row?: Node, parent = 0) {
  nodeTarget.value = target
  nodeForm.value = row ? { ...row, parent: 0 } : { id: 0, parent, name: '', type: '', leader: '', post: '', phone: '' }
  nodeDlg.value = true
}
function saveNode() {
  nodeFormRef.value?.validate((valid) => {
    if (!valid) return
    const list = nodeTarget.value === 'org' ? orgRows.value : areaRows.value
    if (nodeForm.value.id) {
      const n = findNode(list, nodeForm.value.id)
      if (n) Object.assign(n, nodeForm.value)
    } else {
      const node: Node = { id: nextId++, name: nodeForm.value.name, type: nodeForm.value.type, leader: nodeForm.value.leader, phone: nodeForm.value.phone }
      if (nodeTarget.value === 'org') node.post = nodeForm.value.post
      if (nodeForm.value.parent) { const p = findNode(list, nodeForm.value.parent); if (p) (p.children ||= []).push(node) } else list.push(node)
    }
    ElMessage.success('已保存')
    nodeDlg.value = false
  })
}
function delNode(target: string, row: Node) {
  if (row.children?.length) { ElMessage.warning('请先删除下级节点'); return }
  ElMessageBox.confirm(`确认删除「${row.name}」？`, '提示', { type: 'warning' }).then(() => {
    removeNode(target === 'org' ? orgRows.value : areaRows.value, row.id)
    ElMessage.success('已删除')
  })
}

/* ---------- 分类/等级字典 ---------- */
const caliber = ref('rm')
const catDicts = reactive<Record<string, { name: string; level: string }[]>>({
  rm: [
    { name: '人的不安全行为', level: '一般' },
    { name: '物的不安全状态', level: '一般' },
    { name: '环境不良', level: '一般' },
    { name: '管理缺陷', level: '重大' }
  ],
  acc: [
    { name: '物体打击', level: '一般' },
    { name: '高处坠落', level: '重大' },
    { name: '机械伤害', level: '一般' },
    { name: '中毒窒息', level: '重大' },
    { name: '火灾爆炸', level: '重大' }
  ]
})
const catRows = computed(() => catDicts[caliber.value])
function addCat() {
  ElMessageBox.prompt('请输入分类名称', '新增分类').then(({ value }) => {
    if (value) { catDicts[caliber.value].push({ name: value, level: '一般' }); ElMessage.success('已新增，等级默认为一般') }
  })
}
function delCat(row: { name: string }) {
  ElMessageBox.confirm(`确认删除「${row.name}」？`, '提示', { type: 'warning' }).then(() => {
    const list = catDicts[caliber.value]
    list.splice(list.indexOf(row as any), 1)
    ElMessage.success('已删除')
  })
}

/* ---------- 整改时限规则 ---------- */
const deadlineRules = ref<DRule[]>([
  { level: '一般隐患', category: '人的不安全行为', days: 7, overridable: true },
  { level: '一般隐患', category: '物的不安全状态', days: 15, overridable: true },
  { level: '一般隐患', category: '管理缺陷', days: 30, overridable: false },
  { level: '重大隐患', category: '全部类别', days: 3, overridable: false }
])
const ruleDlg = ref(false)
const ruleIdx = ref(0)
const ruleForm = ref<DRule>({ level: '', category: '', days: 7, overridable: true })
function openRule(i: number) { ruleIdx.value = i; ruleForm.value = { ...deadlineRules.value[i] }; ruleDlg.value = true }
function saveRule() {
  Object.assign(deadlineRules.value[ruleIdx.value], ruleForm.value)
  ElMessage.success('时限规则已保存，受理隐患时可按此默认天数')
  ruleDlg.value = false
}

/* ---------- 提醒与升级规则 ---------- */
const remindRules = ref([
  { event: '整改到期提醒', days: 3, action: '站内提醒整改责任人' },
  { event: '整改超期升级', days: 0, action: '升级推送至部门负责人' },
  { event: '超期持续升级', days: 3, action: '升级推送至分管领导' }
])
function saveRemind() { ElMessage.success('提醒与升级规则已保存') }

/* ---------- 角色权限矩阵 ---------- */
const permPoints = [
  { key: 'hazard.report', name: '隐患上报' },
  { key: 'hazard.accept', name: '隐患受理' },
  { key: 'hazard.rectify', name: '整改反馈' },
  { key: 'hazard.review', name: '整改验收' },
  { key: 'risk.manage', name: '风险点维护' },
  { key: 'settings.manage', name: '基础设置' }
]
const roleRows = ref([
  { role: '安全管理员', perms: ['hazard.report', 'hazard.accept', 'hazard.rectify', 'hazard.review', 'risk.manage'] },
  { role: '主要负责人/分管领导', perms: ['hazard.review'] },
  { role: '整改责任人', perms: ['hazard.rectify'] },
  { role: '系统管理员', perms: ['settings.manage', 'risk.manage'] }
])
function togglePerm(row: { role: string; perms: string[] }, key: string) {
  const i = row.perms.indexOf(key)
  if (i > -1) row.perms.splice(i, 1)
  else row.perms.push(key)
  ElMessage.success(`「${row.role}」权限已保存`)
}

/* ---------- 风险点清单 ---------- */
const riskList = ref(rows('risk_point'))
const riskDlg = ref(false)
const riskFormRef = ref<FormInstance>()
const riskForm = ref<Record<string, any>>({})
const riskLevelOpts = options('risk_point', 'risk_level')
const riskRules = {
  name: [{ required: true, message: '请输入风险点名称', trigger: 'blur' }],
  area: [{ required: true, message: '请输入所在区域', trigger: 'blur' }],
  risk_level: [{ required: true, message: '请选择风险等级', trigger: 'change' }]
}
function openRisk(row?: Record<string, any>) {
  riskForm.value = row ? { ...row } : { name: '', area: '', activity: '', risk_desc: '', consequence: '', basis: '', risk_level: '', control_measure: '' }
  riskDlg.value = true
}
function saveRisk() {
  riskFormRef.value?.validate((valid) => {
    if (!valid) return
    if (riskForm.value.id) update('risk_point', riskForm.value.id, riskForm.value)
    else insert('risk_point', riskForm.value)
    ElMessage.success('风险点已保存，可与隐患台账定级联动')
    riskDlg.value = false
    riskList.value = rows('risk_point')
  })
}
function delRisk(row: Record<string, any>) {
  ElMessageBox.confirm(`确认删除风险点「${row.name}」？`, '提示', { type: 'warning' }).then(() => {
    remove('risk_point', row.id)
    riskList.value = rows('risk_point')
    ElMessage.success('已删除')
  })
}
</script>

<template>
  <HsPage title="基础设置" description="系统管理员专属配置中心：组织人员、字典、规则、权限与风险点维护">
    <el-row :gutter="16">
      <el-col :span="4">
        <el-card shadow="never" :body-style="{ padding: '0' }">
          <el-menu class="side-menu" :default-active="active" @select="(k: string) => (active = k)">
            <el-menu-item v-for="t in tabs" :key="t.key" :index="t.key">
              <el-icon><component :is="t.icon" /></el-icon>
              <span>{{ t.label }}</span>
            </el-menu-item>
          </el-menu>
        </el-card>
      </el-col>
      <el-col :span="20">
        <el-card shadow="never">
          <!-- 组织与人员 / 区域部位 -->
          <template v-if="active === 'org' || active === 'area'">
            <div class="bar">
              <span class="hint">{{ active === 'org' ? '维护公司-部门-车间-人员结构；平台组织初始仅 1 个部门 1 名人员，请在此补齐岗位与联系电话。' : '厂区-车间-装置-点位四级结构，供隐患上报与风险点维护选择区域/部位。' }}</span>
              <el-space>
                <el-input v-model="keyword" placeholder="搜索名称/负责人/电话" clearable style="width: 220px">
                  <template #prefix><IconSearch /></template>
                </el-input>
                <el-button link type="primary" @click="expanded = !expanded">{{ expanded ? '收起' : '展开' }}</el-button>
                <el-button v-can="'settings.manage'" size="small" type="primary" @click="openNode(active, undefined, 0)"><IconPlus />新增</el-button>
              </el-space>
            </div>
            <el-table
              :key="`${active}-${expanded}-${keyword}`"
              :data="displayRows"
              row-key="id"
              border
              max-height="540"
              :default-expand-all="expanded || !!keyword"
            >
              <el-table-column prop="name" label="名称" min-width="200" />
              <el-table-column prop="type" label="层级" width="90" />
              <el-table-column prop="leader" label="负责人" width="110">
                <template #default="{ row }">{{ row.leader || '—' }}</template>
              </el-table-column>
              <el-table-column v-if="active === 'org'" prop="post" label="岗位" width="120">
                <template #default="{ row }">{{ row.post || '—' }}</template>
              </el-table-column>
              <el-table-column prop="phone" label="联系电话" width="140" />
              <el-table-column label="操作" width="210">
                <template #default="{ row }">
                  <el-button v-can="'settings.manage'" link type="primary" @click="openNode(active, row)">编辑</el-button>
                  <el-button v-can="'settings.manage'" link type="primary" @click="openNode(active, undefined, row.id)">新增下级</el-button>
                  <el-button v-can="'settings.manage'" link type="danger" @click="delNode(active, row)">删除</el-button>
                </template>
              </el-table-column>
            </el-table>
          </template>

          <!-- 分类/等级字典 -->
          <template v-else-if="active === 'cat'">
            <div class="bar">
              <el-radio-group v-model="caliber" size="small">
                <el-radio-button value="rm">人机环管</el-radio-button>
                <el-radio-button value="acc">事故类别</el-radio-button>
              </el-radio-group>
              <el-button v-can="'settings.manage'" size="small" type="primary" @click="addCat"><IconPlus />新增分类</el-button>
            </div>
            <el-table :data="catRows" border>
              <el-table-column prop="name" label="分类名称" />
              <el-table-column label="隐患等级" width="140">
                <template #default="{ row }"><el-tag :type="row.level === '重大' ? 'danger' : 'warning'">{{ row.level }}</el-tag></template>
              </el-table-column>
              <el-table-column label="操作" width="90">
                <template #default="{ row }"><el-button v-can="'settings.manage'" link type="danger" @click="delCat(row)">删除</el-button></template>
              </el-table-column>
            </el-table>
          </template>

          <!-- 整改时限规则 -->
          <template v-else-if="active === 'deadline'">
            <div class="bar"><span class="hint">隐患等级 + 分类对应默认整改天数，隐患受理时可按规则覆盖。</span></div>
            <el-table :data="deadlineRules" border>
              <el-table-column label="隐患等级" width="140">
                <template #default="{ row }"><el-tag :type="row.level === '重大隐患' ? 'danger' : 'warning'">{{ row.level }}</el-tag></template>
              </el-table-column>
              <el-table-column prop="category" label="隐患分类" />
              <el-table-column label="默认整改天数" width="140"><template #default="{ row }">{{ row.days }} 天</template></el-table-column>
              <el-table-column label="受理时可覆盖" width="130">
                <template #default="{ row }"><el-tag :type="row.overridable ? 'success' : 'info'">{{ row.overridable ? '允许' : '不允许' }}</el-tag></template>
              </el-table-column>
              <el-table-column label="操作" width="90">
                <template #default="{ $index }"><el-button v-can="'settings.manage'" link type="primary" @click="openRule($index)">编辑</el-button></template>
              </el-table-column>
            </el-table>
          </template>

          <!-- 提醒与升级规则 -->
          <template v-else-if="active === 'remind'">
            <div class="bar"><span class="hint">到期前 N 天自动提醒，超期后按层级逐级升级推送。</span></div>
            <el-table :data="remindRules" border>
              <el-table-column prop="event" label="触发事件" width="180" />
              <el-table-column label="提前/超过天数" width="180">
                <template #default="{ $index }"><el-input-number v-model="remindRules[$index].days" :min="0" :max="30" size="small" /></template>
              </el-table-column>
              <el-table-column prop="action" label="处理动作" />
              <el-table-column label="操作" width="90">
                <template #default><el-button v-can="'settings.manage'" link type="primary" @click="saveRemind">保存</el-button></template>
              </el-table-column>
            </el-table>
          </template>

          <!-- 角色权限 -->
          <template v-else-if="active === 'role'">
            <div class="bar"><span class="hint">勾选角色拥有的权限点，保存后立即生效。</span></div>
            <el-table :data="roleRows" border>
              <el-table-column prop="role" label="角色" width="180" fixed />
              <el-table-column v-for="p in permPoints" :key="p.key" :label="p.name" align="center" width="110">
                <template #default="{ row }">
                  <el-checkbox v-can="'settings.manage'" :model-value="row.perms.includes(p.key)" @change="togglePerm(row, p.key)" />
                </template>
              </el-table-column>
            </el-table>
          </template>

          <!-- 风险点清单 -->
          <template v-else>
            <div class="bar">
              <span class="hint">风险点与隐患台账定级联动，支撑隐患定级关联；安全员也可维护。</span>
              <el-button v-can="'risk.manage'" size="small" type="primary" @click="openRisk()"><IconPlus />维护风险点</el-button>
            </div>
            <el-table :data="riskList" border max-height="540">
              <el-table-column prop="name" label="风险点名称" min-width="150" />
              <el-table-column prop="area" label="所在区域" width="110" />
              <el-table-column prop="activity" label="作业活动" width="110" />
              <el-table-column prop="basis" label="判定依据" min-width="140" show-overflow-tooltip />
              <el-table-column label="风险等级" width="100">
                <template #default="{ row }">
                  <el-tag :type="tagType('risk_point', 'risk_level', row.risk_level)">{{ label('risk_point', 'risk_level', row.risk_level) }}</el-tag>
                </template>
              </el-table-column>
              <el-table-column prop="control_measure" label="管控措施" min-width="160" show-overflow-tooltip />
              <el-table-column label="操作" width="130" fixed="right">
                <template #default="{ row }">
                  <el-button v-can="'risk.manage'" link type="primary" @click="openRisk(row)">编辑</el-button>
                  <el-button v-can="'risk.manage'" link type="danger" @click="delRisk(row)">删除</el-button>
                </template>
              </el-table-column>
            </el-table>
          </template>
        </el-card>
      </el-col>
    </el-row>

    <!-- 组织/区域节点弹窗 -->
    <el-dialog v-model="nodeDlg" :title="nodeForm.id ? '编辑节点' : '新增节点'" width="480px">
      <el-form ref="nodeFormRef" :model="nodeForm" :rules="nodeRules" label-width="100px">
        <el-form-item label="名称" prop="name"><el-input v-model="nodeForm.name" placeholder="请输入名称" /></el-form-item>
        <el-form-item label="层级类型" prop="type">
          <el-select v-model="nodeForm.type" style="width: 100%">
            <el-option v-for="t in typeOpts" :key="t" :value="t" :label="t" />
          </el-select>
        </el-form-item>
        <el-form-item label="负责人"><el-input v-model="nodeForm.leader" /></el-form-item>
        <el-form-item v-if="nodeTarget === 'org'" label="岗位"><el-input v-model="nodeForm.post" /></el-form-item>
        <el-form-item label="联系电话"><el-input v-model="nodeForm.phone" /></el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="nodeDlg = false">取消</el-button>
        <el-button type="primary" @click="saveNode">保存</el-button>
      </template>
    </el-dialog>

    <!-- 时限规则弹窗 -->
    <el-dialog v-model="ruleDlg" title="编辑整改时限规则" width="440px">
      <el-form label-width="110px">
        <el-form-item label="隐患等级"><el-input v-model="ruleForm.level" disabled /></el-form-item>
        <el-form-item label="隐患分类"><el-input v-model="ruleForm.category" disabled /></el-form-item>
        <el-form-item label="默认天数"><el-input-number v-model="ruleForm.days" :min="1" :max="365" /> 天</el-form-item>
        <el-form-item label="受理时可覆盖"><el-switch v-model="ruleForm.overridable" /></el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="ruleDlg = false">取消</el-button>
        <el-button type="primary" @click="saveRule">保存</el-button>
      </template>
    </el-dialog>

    <!-- 风险点弹窗 -->
    <el-dialog v-model="riskDlg" :title="riskForm.id ? '编辑风险点' : '维护风险点'" width="560px">
      <el-form ref="riskFormRef" :model="riskForm" :rules="riskRules" label-width="100px">
        <el-form-item label="风险点名称" prop="name"><el-input v-model="riskForm.name" /></el-form-item>
        <el-form-item label="所在区域" prop="area"><el-input v-model="riskForm.area" placeholder="如：南厂区/一车间" /></el-form-item>
        <el-form-item label="作业活动"><el-input v-model="riskForm.activity" /></el-form-item>
        <el-form-item label="判定依据"><el-input v-model="riskForm.basis" type="textarea" :rows="2" /></el-form-item>
        <el-form-item label="风险等级" prop="risk_level">
          <el-select v-model="riskForm.risk_level" style="width: 100%">
            <el-option v-for="o in riskLevelOpts" :key="o.value" :value="o.value" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="风险描述"><el-input v-model="riskForm.risk_desc" type="textarea" :rows="2" /></el-form-item>
        <el-form-item label="可能后果"><el-input v-model="riskForm.consequence" type="textarea" :rows="2" /></el-form-item>
        <el-form-item label="管控措施"><el-input v-model="riskForm.control_measure" type="textarea" :rows="2" /></el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="riskDlg = false">取消</el-button>
        <el-button type="primary" @click="saveRisk">保存</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>

<style scoped>
.bar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 12px;
}
.hint {
  color: var(--el-text-color-secondary);
  font-size: 13px;
}
.side-menu {
  border-right: none;
  padding: 6px;
}
.side-menu :deep(.el-menu-item) {
  border-radius: 6px;
  margin-bottom: 2px;
  height: 42px;
  line-height: 42px;
}
.side-menu :deep(.el-menu-item.is-active) {
  background: var(--el-color-primary-light-9);
  color: var(--el-color-primary);
}
</style>
