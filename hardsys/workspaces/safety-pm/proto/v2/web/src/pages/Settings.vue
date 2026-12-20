<template>
  <HsPage title='基础设置' description='系统管理员专属配置中心；风险点清单维护同时对安全管理员开放'>
    <template #actions>
      <el-tag :type='permTagType'>{{ permLabel }}</el-tag>
    </template>

    <div class='layout'>
      <el-menu :default-active='tab' class='side-menu' @select='(k: string) => (tab = k)'>
        <el-menu-item index='org'>组织与人员</el-menu-item>
        <el-menu-item index='area'>区域/部位字典</el-menu-item>
        <el-menu-item index='dict'>分类/等级字典</el-menu-item>
        <el-menu-item index='rules'>整改时限规则</el-menu-item>
        <el-menu-item index='remind'>提醒与升级规则</el-menu-item>
        <el-menu-item index='roles'>角色权限</el-menu-item>
        <el-menu-item index='risk'>风险点清单</el-menu-item>
      </el-menu>

      <div class='content'>
        <template v-if='tab === "org"'>
          <el-row :gutter='16'>
            <el-col :span='12'>
              <el-card shadow='never'>
                <template #header>
                  <div class='card-h'><span>组织架构（公司-部门-车间）</span>
                    <span v-if='canEdit'>
                      <el-button size='small' type='primary' @click='addNode(orgTree, orgRef)'>新增节点</el-button>
                      <el-button size='small' @click='renameNode(orgRef)'>重命名</el-button>
                      <el-button size='small' @click='delSel(orgTree, orgRef)'>删除节点</el-button>
                    </span>
                  </div>
                </template>
                <el-tree ref='orgRef' :data='orgTree' node-key='label' default-expand-all :props='treeProps' highlight-current />
              </el-card>
            </el-col>
            <el-col :span='12'>
              <el-card shadow='never'>
                <template #header>
                  <div class='card-h'><span>部门人员（平台组织仅1部门1人，需在此补齐）</span>
                    <el-button v-if='canEdit' size='small' type='primary' @click='openUser()'>新增人员</el-button>
                  </div>
                </template>
                <el-table :data='orgUsers' size='small'>
                  <el-table-column prop='name' label='姓名' width='80' />
                  <el-table-column prop='dept' label='部门' min-width='110' />
                  <el-table-column prop='role' label='角色' min-width='120' />
                  <el-table-column prop='phone' label='联系电话' width='120' />
                  <el-table-column v-if='canEdit' label='操作' width='110' fixed='right'>
                    <template #default='{ row, $index }'>
                      <el-button link type='primary' size='small' @click='openUser(row, $index)'>编辑</el-button>
                      <el-button link type='danger' size='small' @click='delUser($index)'>删除</el-button>
                    </template>
                  </el-table-column>
                </el-table>
              </el-card>
            </el-col>
          </el-row>
          <div class='foot-bar' v-if='canEdit'><el-button type='primary' @click='saveOrg'>保存组织与人员</el-button></div>
        </template>

        <template v-if='tab === "area"'>
          <el-card shadow='never'>
            <template #header>
              <div class='card-h'><span>厂区-车间-装置-点位 四级树</span>
                <span v-if='canEdit'>
                  <el-button size='small' type='primary' @click='addNode(areaTree, areaRef)'>新增节点</el-button>
                  <el-button size='small' @click='renameNode(areaRef)'>重命名</el-button>
                  <el-button size='small' @click='delSel(areaTree, areaRef)'>删除节点</el-button>
                </span>
              </div>
            </template>
            <el-tree ref='areaRef' :data='areaTree' node-key='label' default-expand-all :props='treeProps' highlight-current />
          </el-card>
          <div class='foot-bar' v-if='canEdit'><el-button type='primary' @click='saveArea'>保存区域字典</el-button></div>
        </template>

        <template v-if='tab === "dict"'>
          <el-card shadow='never'>
            <template #header>
              <div class='card-h'>
                <el-radio-group v-model='caliber' size='small'>
                  <el-radio-button value='hhh'>人机环管</el-radio-button>
                  <el-radio-button value='accident'>事故类别</el-radio-button>
                </el-radio-group>
                <el-button v-if='canEdit' size='small' type='primary' @click='addDict'>新增分类</el-button>
              </div>
            </template>
            <el-alert type='info' :closable='false' title='隐患等级固定两档：一般 / 重大，不可增删' style='margin-bottom: 16px' />
            <div class='dict-tags'>
              <el-tag v-for='t in dicts[caliber]' :key='t' :closable='canEdit' @close='delDict(t)'>{{ t }}</el-tag>
            </div>
          </el-card>
          <div class='foot-bar' v-if='canEdit'><el-button type='primary' @click='saveDict'>保存分类字典</el-button></div>
        </template>

        <template v-if='tab === "rules"'>
          <el-card shadow='never'>
            <template #header>
              <div class='card-h'><span>等级 + 分类 → 默认整改天数（受理时可单据覆盖）</span></div>
            </template>
            <el-table :data='ruleRows' size='small'>
              <el-table-column prop='level' label='隐患等级' width='120'>
                <template #default='{ row }'><el-tag :type="row.level === '重大' ? 'danger' : 'warning'">{{ row.level }}</el-tag></template>
              </el-table-column>
              <el-table-column prop='category' label='隐患分类' />
              <el-table-column label='默认整改天数' width='220'>
                <template #default='{ row }'>
                  <el-input-number v-model='row.days' :min='1' :max='90' size='small' :disabled='!canEdit' />
                </template>
              </el-table-column>
            </el-table>
          </el-card>
          <div class='foot-bar' v-if='canEdit'><el-button type='primary' @click='saveRules'>保存规则</el-button></div>
        </template>

        <template v-if='tab === "remind"'>
          <el-card shadow='never'>
            <template #header>
              <div class='card-h'><span>到期提醒与超期升级</span></div>
            </template>
            <el-form label-width='140px'>
              <el-form-item label='到期前提醒天数'>
                <el-input-number v-model='remind.beforeDays' :min='1' :max='30' :disabled='!canEdit' />
                <span class='tip'>天（到期前 N 天向整改责任人推送提醒）</span>
              </el-form-item>
            </el-form>
            <el-divider content-position='left'>超期升级层级</el-divider>
            <el-table :data='escalations' size='small'>
              <el-table-column prop='level' label='隐患等级' width='120' />
              <el-table-column prop='notify' label='升级通知层级' />
            </el-table>
          </el-card>
          <div class='foot-bar' v-if='canEdit'><el-button type='primary' @click='saveRemind'>保存规则</el-button></div>
        </template>

        <template v-if='tab === "roles"'>
          <el-card shadow='never'>
            <template #header>
              <div class='card-h'><span>角色-权限点勾选矩阵</span></div>
            </template>
            <el-table :data='roleRows' size='small'>
              <el-table-column prop='role' label='角色' width='180' />
              <el-table-column prop='level' label='级别' width='110' />
              <el-table-column v-for='p in permCols' :key='p' :label='p' min-width='110' align='center'>
                <template #default='{ row }'>
                  <el-checkbox v-model='row.grants[p]' :disabled='!canEdit' />
                </template>
              </el-table-column>
            </el-table>
          </el-card>
          <div class='foot-bar' v-if='canEdit'><el-button type='primary' @click='saveRoles'>保存矩阵</el-button></div>
        </template>

        <template v-if='tab === "risk"'>
          <RiskPoints v-if='canRisk' :editable='canRisk' />
          <el-card v-else shadow='never'><el-empty description='风险点清单维护对安全管理员开放，暂无权限查看' /></el-card>
        </template>
      </div>
    </div>

    <el-dialog v-model='userDialog' :title='userEditingIndex > -1 ? "编辑人员" : "新增人员"' width='460px'>
      <el-form ref='userFormRef' :model='userForm' :rules='userRules' label-width='100px'>
        <el-form-item label='所属部门' prop='dept'><DeptPicker v-model='userForm.dept' /></el-form-item>
        <el-form-item label='人员' prop='user'><UserPicker v-model='userForm.user' /></el-form-item>
        <el-form-item label='岗位角色'><el-input v-model='userForm.role' placeholder='如：车间安全员' /></el-form-item>
      </el-form>
      <template #footer>
        <el-button @click='userDialog = false'>取消</el-button>
        <el-button type='primary' @click='saveUser'>确定</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>

<script setup lang='ts'>
import { ref, computed, reactive } from 'vue'
import { useHsStore } from '@/hs'
import { ElMessage, ElMessageBox } from 'element-plus'
import RiskPoints from './Settings/RiskPoints.vue'

const store = useHsStore()
const canEdit = computed(() => store.user?.level === 'super_admin')
const canRisk = computed(() => canEdit.value || store.can('risk.manage'))
const permLabel = computed(() =>
  canEdit.value ? '超级管理员：可修改全部配置' : canRisk.value ? '安全管理员：可维护风险点清单' : '当前视角：只读')
const permTagType = computed(() => (canEdit.value ? 'success' : canRisk.value ? 'warning' : 'info') as 'success' | 'warning' | 'info')
const tab = ref('org')
const treeProps = { children: 'children', label: 'label' }

type TNode = { label: string; children?: TNode[] }
const orgTree = ref<TNode[]>([
  { label: '津点云化工有限公司', children: [
    { label: '安全环保部', children: [{ label: '一车间' }, { label: '二车间' }] },
    { label: '生产技术部', children: [{ label: '中央控制室' }] },
  ] },
])
const areaTree = ref<TNode[]>([
  { label: '主厂区', children: [
    { label: '一车间', children: [{ label: '反应装置', children: [{ label: '反应釜R101' }, { label: '储罐V201' }] }] },
  ] },
  { label: '仓储区', children: [
    { label: '危化品仓库', children: [{ label: '库房装置', children: [{ label: '堆垛点位' }] }] },
  ] },
])
type TreeRef = { getCurrentNode?: () => unknown } | undefined
const orgRef = ref<TreeRef>(undefined)
const areaRef = ref<TreeRef>(undefined)

function addNode(tree: TNode[], treeRef: TreeRef) {
  if (!canEdit.value) return
  ElMessageBox.prompt('节点名称', '新增节点', { inputPattern: /\S+/, inputErrorMessage: '请输入名称' })
    .then(({ value }) => {
      if (!value) return
      const parent = treeRef?.getCurrentNode?.() as TNode | undefined
      const node: TNode = { label: value, children: [] }
      if (parent) { parent.children = parent.children || []; parent.children.push(node) } else tree.push(node)
      ElMessage.success('已新增节点：' + value)
    }).catch(() => {})
}
function renameNode(treeRef: TreeRef) {
  if (!canEdit.value) return
  const node = treeRef?.getCurrentNode?.() as TNode | undefined
  if (!node) { ElMessage.warning('请先选中要重命名的节点'); return }
  ElMessageBox.prompt('新名称', '重命名节点', { inputValue: node.label, inputPattern: /\S+/, inputErrorMessage: '请输入名称' })
    .then(({ value }) => {
      if (!value) return
      node.label = value
      ElMessage.success('已重命名为：' + value)
    }).catch(() => {})
}
function delSel(tree: TNode[], treeRef: TreeRef) {
  if (!canEdit.value) return
  const node = treeRef?.getCurrentNode?.() as TNode | undefined
  if (!node) { ElMessage.warning('请先选中要删除的节点'); return }
  ElMessageBox.confirm(`确认删除节点「${node.label}」？`, '提示', { type: 'warning' })
    .then(() => {
      const walk = (list: TNode[]): boolean => {
        const i = list.findIndex(n => n.label === node.label)
        if (i > -1) { list.splice(i, 1); return true }
        return list.some(n => (n.children ? walk(n.children) : false))
      }
      walk(tree)
      ElMessage.success('节点已删除')
    }).catch(() => {})
}

const orgUsers = ref([
  { name: '李娜', dept: '生产技术部', role: '系统管理员', phone: '139****1002' },
  { name: '张伟', dept: '安全环保部', role: '安全管理员', phone: '138****1001' },
  { name: '吴芳', dept: '安全环保部', role: '隐患整改专员', phone: '137****1003' },
  { name: '王强', dept: '安全环保部/一车间', role: '一车间安全员', phone: '136****1004' },
  { name: '赵敏', dept: '安全环保部/二车间', role: '二车间安全员', phone: '135****1005' },
  { name: '刘洋', dept: '生产技术部/中央控制室', role: '主操作工', phone: '134****1006' },
  { name: '陈静', dept: '生产技术部', role: '设备管理员', phone: '133****1007' },
  { name: '周凯', dept: '仓储部', role: '仓库管理员', phone: '132****1008' },
])
const userDialog = ref(false)
const userFormRef = ref()
const userEditingIndex = ref(-1)
const userForm = reactive({ dept: '', user: '', role: '' })
const userRules = {
  dept: [{ required: true, message: '请选择部门', trigger: 'change' }],
  user: [{ required: true, message: '请选择人员', trigger: 'change' }],
}
function openUser(row?: { name: string; dept: string; role: string }, index = -1) {
  userEditingIndex.value = row ? index : -1
  userForm.dept = row?.dept ?? ''
  userForm.user = row?.name ?? ''
  userForm.role = row?.role ?? ''
  userDialog.value = true
}
function saveUser() {
  userFormRef.value?.validate((ok: boolean) => {
    if (!ok) return
    const item = { name: userForm.user, dept: userForm.dept, role: userForm.role || '普通用户', phone: '—' }
    if (userEditingIndex.value > -1) orgUsers.value.splice(userEditingIndex.value, 1, item)
    else orgUsers.value.push(item)
    userDialog.value = false
    ElMessage.success(userEditingIndex.value > -1 ? '人员信息已更新' : '人员已加入组织')
  })
}
function delUser(i: number) {
  ElMessageBox.confirm('确认移除该人员？', '提示', { type: 'warning' })
    .then(() => { orgUsers.value.splice(i, 1); ElMessage.success('已移除') }).catch(() => {})
}
function saveOrg() { ElMessage.success('组织与人员配置已保存') }

const caliber = ref<'hhh' | 'accident'>('hhh')
const dicts = reactive<Record<string, string[]>>({
  hhh: ['人的不安全行为', '机的不安全状态', '环境不良', '管理缺陷'],
  accident: ['物体打击', '高处坠落', '机械伤害', '触电', '火灾', '其他'],
})
function addDict() {
  ElMessageBox.prompt('分类名称', '新增分类', { inputPattern: /\S+/, inputErrorMessage: '请输入名称' })
    .then(({ value }) => {
      if (!value) return
      dicts[caliber.value].push(value)
      ElMessage.success('已新增分类：' + value)
    }).catch(() => {})
}
function delDict(t: string) {
  dicts[caliber.value] = dicts[caliber.value].filter(x => x !== t)
  ElMessage.success('已删除：' + t)
}
function saveDict() { ElMessage.success('分类字典已保存') }

const ruleRows = ref([
  { level: '一般', category: '人的不安全行为', days: 7 },
  { level: '一般', category: '机的不安全状态', days: 10 },
  { level: '一般', category: '环境不良', days: 7 },
  { level: '一般', category: '管理缺陷', days: 15 },
  { level: '重大', category: '人的不安全行为', days: 3 },
  { level: '重大', category: '机的不安全状态', days: 5 },
  { level: '重大', category: '环境不良', days: 5 },
  { level: '重大', category: '管理缺陷', days: 5 },
])
function saveRules() { ElMessage.success('整改时限规则已保存（受理时可单据覆盖）') }

const remind = reactive({ beforeDays: 3 })
const escalations = ref([
  { level: '一般', notify: '安全环保部' },
  { level: '重大', notify: '分管领导 → 主要负责人' },
])
function saveRemind() { ElMessage.success('提醒与升级规则已保存') }

const permCols = ['hazard.view', 'hazard.report', 'hazard.accept', 'risk.manage', 'workticket.approve', 'settings.manage']
const roleRows = ref<{ role: string; level: string; grants: Record<string, boolean> }[]>([
  { role: '安全管理员', level: '管理员', grants: { 'hazard.view': true, 'hazard.report': true, 'hazard.accept': true, 'risk.manage': true, 'workticket.approve': false, 'settings.manage': true } },
  { role: '主要负责人/分管领导', level: '管理员', grants: { 'hazard.view': true, 'hazard.report': false, 'hazard.accept': false, 'risk.manage': false, 'workticket.approve': false, 'settings.manage': false } },
  { role: '系统管理员', level: '超级管理员', grants: { 'hazard.view': true, 'hazard.report': false, 'hazard.accept': false, 'risk.manage': true, 'workticket.approve': false, 'settings.manage': true } },
  { role: '整改责任人', level: '员工', grants: { 'hazard.view': true, 'hazard.report': false, 'hazard.accept': false, 'risk.manage': false, 'workticket.approve': false, 'settings.manage': false } },
  { role: '全员上报人', level: '员工', grants: { 'hazard.view': true, 'hazard.report': true, 'hazard.accept': false, 'risk.manage': false, 'workticket.approve': false, 'settings.manage': false } },
])
function saveRoles() { ElMessage.success('角色权限矩阵已保存') }
function saveArea() { ElMessage.success('区域/部位字典已保存') }
</script>

<style scoped>
.layout { display: flex; align-items: flex-start; gap: 16px; }
.side-menu {
  width: 200px;
  flex-shrink: 0;
  border-right: 1px solid var(--el-border-color-light);
}
.side-menu :deep(.el-menu-item) { height: 44px; line-height: 44px; }
.side-menu :deep(.el-menu-item:hover) { background: var(--el-fill-color-light); }
.side-menu :deep(.el-menu-item.is-active) {
  background: var(--el-color-primary-light-9);
  color: var(--el-color-primary);
  border-right: 2px solid var(--el-color-primary);
}
.content { flex: 1; min-width: 0; }
.card-h { display: flex; align-items: center; justify-content: space-between; }
.dict-tags { display: flex; flex-wrap: wrap; gap: 8px; }
.tip { margin-left: 8px; color: var(--el-text-color-secondary); font-size: 12px; }
.foot-bar { margin-top: 16px; }
</style>
