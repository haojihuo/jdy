<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { ElMessage, ElMessageBox } from 'element-plus'
import { useHsStore } from '@/hs'
import { insert, label, options, pageOf, remove, tagType, update, users } from '@/proto/data'
import type { Row } from '@/proto/data'

const store = useHsStore()
const canManage = computed(() => store.can('settings.manage'))

const tab = ref('org')
const tabs = [
  { key: 'org', label: '组织与人员' },
  { key: 'area', label: '区域/部位字典' },
  { key: 'dict', label: '分类/等级字典' },
  { key: 'deadline', label: '整改时限规则' },
  { key: 'remind', label: '提醒与升级规则' },
  { key: 'perm', label: '角色权限' },
  { key: 'risk', label: '风险点清单' },
]

// —— 通用单字段编辑弹窗（组织 / 区域 / 字典等配置项）——
const editDlg = reactive({ visible: false, title: '', name: '' })
const editFormRef = ref()
const editRules = { name: [{ required: true, message: '请输入名称', trigger: 'blur' }] }
function openEdit(title: string, name = '') {
  editDlg.title = title
  editDlg.name = name
  editDlg.visible = true
}
function saveEdit() {
  editFormRef.value?.validate((ok: boolean) => {
    if (!ok) return
    editDlg.visible = false
    ElMessage.success(`已保存「${editDlg.name}」`)
  })
}
function delItem(name: string) {
  ElMessageBox.confirm(`确认删除「${name}」？`, '删除确认', { type: 'warning' })
    .then(() => ElMessage.success('已删除'))
    .catch(() => ElMessage.info('已取消'))
}

// —— 组织与人员 ——
const posList = ['安全科长', '车间主任', '安全员', '班组长', '操作工']
const posOf = (id: number) => posList[id % posList.length]
const phoneOf = (id: number) => `138****${String(1000 + id).slice(-4)}`

// —— 区域/部位字典 ——
const areaTree = reactive([
  {
    label: '第一厂区',
    children: [
      {
        label: '一号车间',
        children: [
          { label: '反应装置', children: [{ label: '反应釜R101点位' }, { label: '蒸馏塔T102点位' }] },
          { label: '灌装区', children: [{ label: '灌装线点位' }] },
        ],
      },
      { label: '原料仓库', children: [{ label: '危化品库点位' }] },
    ],
  },
  {
    label: '第二厂区',
    children: [{ label: '二号车间', children: [{ label: '配电室点位' }, { label: '空压机房点位' }] }],
  },
])
const treeProps = { label: 'label', children: 'children' }

// —— 分类/等级字典 ——
const dictKind = ref('hbcm')
const hbcmList = [
  { name: '人的不安全行为', demo: '未佩戴劳保用品、违章作业' },
  { name: '物的不安全状态', demo: '防护缺失、设备带病运行' },
  { name: '环境不良', demo: '照明不足、通风不良、地面湿滑' },
  { name: '管理缺陷', demo: '制度缺失、培训不到位、检查缺项' },
]
const accList = ['物体打击', '车辆伤害', '机械伤害', '触电', '高处坠落', '火灾', '中毒和窒息', '其他伤害']
const levelList = [
  { name: '一般隐患', demo: '危害和整改难度较小，发现后能够立即整改排除' },
  { name: '重大隐患', demo: '危害和整改难度较大，需全部或局部停产停业整改排除' },
]

// —— 整改时限规则 ——
const defaultDeadline = [
  { level: '重大隐患', category: '消防', days: 7 },
  { level: '重大隐患', category: '危险化学品', days: 7 },
  { level: '一般隐患', category: '消防', days: 15 },
  { level: '一般隐患', category: '危险化学品', days: 15 },
  { level: '一般隐患', category: '现场管理', days: 7 },
  { level: '一般隐患', category: '其他', days: 30 },
]
const deadlineRules = reactive(defaultDeadline.map((r) => ({ ...r })))
function resetDeadline() {
  deadlineRules.splice(0, deadlineRules.length, ...defaultDeadline.map((r) => ({ ...r })))
  ElMessage.success('已恢复默认时限')
}

// —— 提醒与升级规则 ——
const defaultRemind = [
  { name: '到期提醒', offset: 3, action: '到期前提醒整改责任人' },
  { name: '超期提醒', offset: 0, action: '超期当天提醒责任部门负责人' },
  { name: '一级升级', offset: 3, action: '超期后升级至分管领导' },
  { name: '二级升级', offset: 7, action: '超期后升级至主要负责人' },
]
const remindRules = reactive(defaultRemind.map((r) => ({ ...r })))
function resetRemind() {
  remindRules.splice(0, remindRules.length, ...defaultRemind.map((r) => ({ ...r })))
  ElMessage.success('已恢复默认提醒规则')
}

// —— 角色权限矩阵 ——
const permPoints = [
  { key: 'hazard.view', name: '隐患查看' },
  { key: 'hazard.report', name: '隐患上报' },
  { key: 'hazard.accept', name: '隐患受理' },
  { key: 'hazard.rectify', name: '整改提交' },
  { key: 'hazard.review', name: '整改复查' },
  { key: 'hazard.delay_approve', name: '延期审批' },
  { key: 'hazard.plan_approve', name: '方案审批' },
  { key: 'risk.manage', name: '风险点维护' },
  { key: 'workticket.approve', name: '作业票审批' },
  { key: 'settings.manage', name: '基础设置' },
]
const roleDefs = [
  { key: 'sys_admin', name: '系统管理员', perms: ['hazard.view', 'dashboard.view', 'workticket.view', 'settings.manage', 'risk.manage'] },
  { key: 'safety_admin', name: '安全管理员', perms: ['hazard.view', 'hazard.report', 'hazard.accept', 'hazard.rectify', 'hazard.review', 'hazard.delay_approve', 'risk.manage', 'settings.manage'] },
  { key: 'leader', name: '主要负责人', perms: ['hazard.view', 'hazard.plan_approve', 'hazard.delay_approve'] },
  { key: 'rectifier', name: '整改责任人', perms: ['hazard.view', 'hazard.rectify', 'hazard.delay_apply'] },
  { key: 'reporter', name: '全员上报人', perms: ['hazard.report', 'hazard.view'] },
]
const matrix = reactive<Record<string, string[]>>({})
roleDefs.forEach((r) => (matrix[r.key] = [...r.perms]))
const hasPerm = (role: string, p: string) => (matrix[role] || []).includes(p)
function togglePerm(role: string, p: string, val: boolean) {
  const list = matrix[role] || (matrix[role] = [])
  if (val && !list.includes(p)) list.push(p)
  if (!val) matrix[role] = list.filter((x) => x !== p)
  ElMessage.success('权限矩阵已保存')
}

// —— 风险点清单（安全员可维护，权限 risk.manage）——
const riskParams = ref<Record<string, unknown>>({})
const riskTable = ref<{ reload: () => void } | null>(null)
const riskFilters = reactive({ keyword: '', risk_level: '' })
const riskLevelOptions = options('risk_point', 'risk_level')
function searchRisk() {
  const q: Record<string, unknown> = {}
  if (riskFilters.keyword) q.keyword = riskFilters.keyword
  if (riskFilters.risk_level) q.risk_level = riskFilters.risk_level
  riskParams.value = q
  riskTable.value?.reload()
}
function resetRisk() {
  riskFilters.keyword = ''
  riskFilters.risk_level = ''
  searchRisk()
}
const fetchRisk = (q: Record<string, unknown>) => pageOf<Row>('risk_point', q)

const riskDlg = reactive({ visible: false, id: 0 })
const riskForm = reactive<Record<string, unknown>>({ name: '', area: '', activity: '', basis: '', risk_level: '', control_measure: '' })
const riskFormRef = ref()
const riskRules = {
  name: [{ required: true, message: '请输入风险点名称', trigger: 'blur' }],
  area: [{ required: true, message: '请选择所属区域', trigger: 'change' }],
  risk_level: [{ required: true, message: '请选择风险等级', trigger: 'change' }],
}
function openRisk(row?: Row) {
  riskDlg.id = row ? row.id : 0
  Object.assign(riskForm, {
    name: row ? row.name : '',
    area: row ? row.area : '',
    activity: row ? row.activity : '',
    basis: row ? row.basis : '',
    risk_level: row ? row.risk_level : '',
    control_measure: row ? row.control_measure : '',
  })
  riskDlg.visible = true
}
function saveRisk() {
  riskFormRef.value?.validate((ok: boolean) => {
    if (!ok) return
    if (riskDlg.id) {
      update('risk_point', riskDlg.id, { ...riskForm })
      ElMessage.success('风险点已更新')
    } else {
      insert('risk_point', { ...riskForm })
      ElMessage.success('风险点已新增')
    }
    riskDlg.visible = false
    riskTable.value?.reload()
  })
}
function delRisk(row: Row) {
  ElMessageBox.confirm(`确认删除风险点「${row.name}」？`, '删除确认', { type: 'warning' })
    .then(() => {
      remove('risk_point', row.id)
      ElMessage.success('已删除')
      riskTable.value?.reload()
    })
    .catch(() => ElMessage.info('已取消'))
}

const detail = ref<Row | null>(null)
</script>

<template>
  <HsPage title="基础设置" description="系统管理员专属配置中心：组织、字典、规则、权限与风险点清单维护">
    <div class="layout">
      <el-menu class="side" :default-active="tab" @select="(k: string) => (tab = k)">
        <el-menu-item v-for="t in tabs" :key="t.key" :index="t.key">{{ t.label }}</el-menu-item>
      </el-menu>

      <div class="main">
        <!-- 组织与人员 -->
        <el-card v-if="tab === 'org'" shadow="never">
          <div class="bar">
            <span class="card-title">组织与人员（公司-部门-车间）</span>
            <el-space>
              <el-button v-can="'settings.manage'" @click="openEdit('新增部门')">新增部门</el-button>
              <el-button v-can="'settings.manage'" type="primary" @click="openEdit('新增人员')">新增人员</el-button>
            </el-space>
          </div>
          <el-row :gutter="16">
            <el-col :span="9">
              <div class="sub-title">部门树</div>
              <el-tree :data="$any" :props="treeProps" default-expand-all />
            </el-col>
            <el-col :span="15">
              <div class="sub-title">人员清单（含岗位 / 电话）</div>
              <el-table :data="users" size="small">
                <el-table-column label="姓名" width="100">
                  <template #default="{ row }">{{ row.display_name }}</template>
                </el-table-column>
                <el-table-column label="所属部门">
                  <template #default="{ row }">{{ row.primary_dept_id }}</template>
                </el-table-column>
                <el-table-column label="岗位" width="110">
                  <template #default="{ row }">{{ posOf(row.user_id) }}</template>
                </el-table-column>
                <el-table-column label="联系电话" width="130">
                  <template #default="{ row }">{{ phoneOf(row.user_id) }}</template>
                </el-table-column>
                <el-table-column label="操作" width="130">
                  <template #default="{ row }">
                    <el-button v-can="'settings.manage'" link type="primary" @click="openEdit('编辑人员', row.display_name)">编辑</el-button>
                    <el-button v-can="'settings.manage'" link type="danger" @click="delItem(row.display_name)">删除</el-button>
                  </template>
                </el-table-column>
              </el-table>
            </el-col>
          </el-row>
        </el-card>

        <!-- 区域/部位字典 -->
        <el-card v-if="tab === 'area'" shadow="never">
          <div class="bar">
            <span class="card-title">区域/部位字典（厂区 → 车间 → 装置 → 点位）</span>
            <el-button v-can="'settings.manage'" type="primary" @click="openEdit('新增区域/点位')">新增节点</el-button>
          </div>
          <el-tree :data="areaTree" :props="treeProps" default-expand-all>
            <template #default="{ data }">
              <span class="tree-node">
                <span>{{ data.label }}</span>
                <span v-if="canManage" class="tree-ops">
                  <el-button link type="primary" size="small" @click="openEdit('编辑节点', data.label)">编辑</el-button>
                  <el-button link type="danger" size="small" @click="delItem(data.label)">删除</el-button>
                </span>
              </span>
            </template>
          </el-tree>
        </el-card>

        <!-- 分类/等级字典 -->
        <el-card v-if="tab === 'dict'" shadow="never">
          <div class="bar">
            <el-radio-group v-model="dictKind">
              <el-radio-button value="hbcm">人机环管</el-radio-button>
              <el-radio-button value="acc">事故类别</el-radio-button>
            </el-radio-group>
            <el-button v-can="'settings.manage'" type="primary" @click="openEdit('新增分类')">新增分类</el-button>
          </div>
          <el-table v-if="dictKind === 'hbcm'" :data="hbcmList" size="small">
            <el-table-column type="index" label="序号" width="70" />
            <el-table-column prop="name" label="分类名称" width="180" />
            <el-table-column prop="demo" label="典型示例" />
          </el-table>
          <el-table v-else :data="accList.map((n, i) => ({ i: i + 1, n }))" size="small">
            <el-table-column prop="i" label="序号" width="70" />
            <el-table-column prop="n" label="事故类别" />
          </el-table>
          <el-divider content-position="left">隐患等级（固定口径，不可增删）</el-divider>
          <el-table :data="levelList" size="small">
            <el-table-column prop="name" label="等级" width="140" />
            <el-table-column prop="demo" label="判定说明" />
          </el-table>
        </el-card>

        <!-- 整改时限规则 -->
        <el-card v-if="tab === 'deadline'" shadow="never">
          <div class="bar">
            <span class="card-title">整改时限规则（等级 + 分类 → 默认天数，受理时可按单覆盖）</span>
            <el-button v-can="'settings.manage'" @click="resetDeadline">恢复默认</el-button>
          </div>
          <el-table :data="deadlineRules" size="small">
            <el-table-column prop="level" label="隐患等级" width="140" />
            <el-table-column prop="category" label="隐患分类" width="160" />
            <el-table-column label="默认整改天数">
              <template #default="{ row }">
                <el-input-number v-model="row.days" :min="1" :max="90" size="small" :disabled="!canManage" />
              </template>
            </el-table-column>
          </el-table>
        </el-card>

        <!-- 提醒与升级规则 -->
        <el-card v-if="tab === 'remind'" shadow="never">
          <div class="bar">
            <span class="card-title">提醒与升级规则（到期前 N 天提醒、超期升级层级）</span>
            <el-button v-can="'settings.manage'" @click="resetRemind">恢复默认</el-button>
          </div>
          <el-table :data="remindRules" size="small">
            <el-table-column prop="name" label="规则" width="140" />
            <el-table-column label="天数（N）" width="150">
              <template #default="{ row }">
                <el-input-number v-model="row.offset" :min="0" :max="30" size="small" :disabled="!canManage" />
              </template>
            </el-table-column>
            <el-table-column prop="action" label="触发动作" />
          </el-table>
        </el-card>

        <!-- 角色权限 -->
        <el-card v-if="tab === 'perm'" shadow="never">
          <div class="bar">
            <span class="card-title">角色-权限点勾选矩阵</span>
          </div>
          <el-table :data="permPoints" size="small" border>
            <el-table-column prop="name" label="权限点" width="160" />
            <el-table-column v-for="r in roleDefs" :key="r.key" :label="r.name" align="center" min-width="90">
              <template #default="{ row }">
                <el-checkbox
                  :model-value="hasPerm(r.key, row.key)"
                  :disabled="!canManage"
                  @change="(v: any) => togglePerm(r.key, row.key, !!v)"
                />
              </template>
            </el-table-column>
          </el-table>
        </el-card>

        <!-- 风险点清单 -->
        <el-card v-if="tab === 'risk'" shadow="never">
          <div class="bar">
            <span class="card-title">风险点清单（四色等级，与隐患台账风险等级联动）</span>
            <el-button v-can="'risk.manage'" type="primary" @click="openRisk()">新增风险点</el-button>
          </div>
          <el-form inline class="filter">
            <el-form-item label="关键词">
              <el-input v-model="riskFilters.keyword" placeholder="名称 / 作业活动" clearable @keyup.enter="searchRisk" />
            </el-form-item>
            <el-form-item label="风险等级">
              <el-select v-model="riskFilters.risk_level" placeholder="全部" clearable style="width: 140px">
                <el-option v-for="o in riskLevelOptions" :key="o.value" :value="o.value" :label="o.label" />
              </el-select>
            </el-form-item>
            <el-form-item>
              <el-button type="primary" @click="searchRisk">查询</el-button>
              <el-button @click="resetRisk">重置</el-button>
            </el-form-item>
          </el-form>
          <HsTable :fetch="fetchRisk" :params="riskParams" ref="riskTable">
            <el-table-column label="风险点名称">
              <template #default="{ row }">
                <el-link type="primary" @click="detail = row">{{ row.name }}</el-link>
              </template>
            </el-table-column>
            <el-table-column prop="area" label="所属区域" show-overflow-tooltip />
            <el-table-column prop="activity" label="作业活动" show-overflow-tooltip />
            <el-table-column prop="basis" label="判定依据" show-overflow-tooltip />
            <el-table-column label="风险等级" width="100">
              <template #default="{ row }">
                <el-tag :type="tagType('risk_point', 'risk_level', row.risk_level) || 'info'">
                  {{ label('risk_point', 'risk_level', row.risk_level) }}
                </el-tag>
              </template>
            </el-table-column>
            <el-table-column label="操作" width="150">
              <template #default="{ row }">
                <el-button v-can="'risk.manage'" link type="primary" @click="openRisk(row)">编辑</el-button>
                <el-button v-can="'risk.manage'" link type="danger" @click="delRisk(row)">删除</el-button>
              </template>
            </el-table-column>
          </HsTable>
        </el-card>
      </div>
    </div>

    <!-- 通用编辑弹窗 -->
    <el-dialog v-model="editDlg.visible" :title="editDlg.title" width="420px">
      <el-form ref="editFormRef" :model="editDlg" :rules="editRules" label-width="90px">
        <el-form-item label="名称" prop="name">
          <el-input v-model="editDlg.name" placeholder="请输入名称" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="editDlg.visible = false">取消</el-button>
        <el-button type="primary" @click="saveEdit">保存</el-button>
      </template>
    </el-dialog>

    <!-- 风险点新增/编辑弹窗 -->
    <el-dialog v-model="riskDlg.visible" :title="riskDlg.id ? '编辑风险点' : '新增风险点'" width="560px">
      <el-form ref="riskFormRef" :model="riskForm" :rules="riskRules" label-width="100px">
        <el-form-item label="风险点名称" prop="name">
          <el-input v-model="riskForm.name" placeholder="如：反应釜R101" />
        </el-form-item>
        <el-form-item label="所属区域" prop="area">
          <el-input v-model="riskForm.area" placeholder="如：第一厂区/一号车间" />
        </el-form-item>
        <el-form-item label="作业活动">
          <el-input v-model="riskForm.activity" placeholder="如：投料反应" />
        </el-form-item>
        <el-form-item label="判定依据">
          <el-input v-model="riskForm.basis" type="textarea" :rows="2" />
        </el-form-item>
        <el-form-item label="风险等级" prop="risk_level">
          <el-radio-group v-model="riskForm.risk_level">
            <el-radio-button v-for="o in riskLevelOptions" :key="o.value" :value="o.value">{{ o.label }}</el-radio-button>
          </el-radio-group>
        </el-form-item>
        <el-form-item label="管控措施">
          <el-input v-model="riskForm.control_measure" type="textarea" :rows="3" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="riskDlg.visible = false">取消</el-button>
        <el-button type="primary" @click="saveRisk">保存</el-button>
      </template>
    </el-dialog>

    <!-- 风险点详情抽屉 -->
    <el-drawer v-model="detail" title="风险点详情" size="420px">
      <el-descriptions v-if="detail" :column="1" border>
        <el-descriptions-item label="风险点名称">{{ detail.name }}</el-descriptions-item>
        <el-descriptions-item label="所属区域">{{ detail.area }}</el-descriptions-item>
        <el-descriptions-item label="作业活动">{{ detail.activity }}</el-descriptions-item>
        <el-descriptions-item label="风险等级">
          <el-tag :type="tagType('risk_point', 'risk_level', detail.risk_level) || 'info'">
            {{ label('risk_point', 'risk_level', detail.risk_level) }}
          </el-tag>
        </el-descriptions-item>
        <el-descriptions-item label="判定依据">{{ detail.basis }}</el-descriptions-item>
        <el-descriptions-item label="管控措施">{{ detail.control_measure }}</el-descriptions-item>
      </el-descriptions>
    </el-drawer>
  </HsPage>
</template>

<style scoped>
.layout {
  display: flex;
  gap: 16px;
  align-items: flex-start;
}
.side {
  width: 180px;
  flex-shrink: 0;
}
.main {
  flex: 1;
  min-width: 0;
}
.bar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 12px;
}
.card-title {
  font-weight: 600;
}
.sub-title {
  margin: 8px 0;
  color: var(--el-text-color-secondary);
  font-size: 13px;
}
.tree-node {
  flex: 1;
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding-right: 8px;
}
.tree-ops {
  flex-shrink: 0;
}
.filter {
  margin-bottom: 4px;
}
</style>
