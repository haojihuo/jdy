<template>
  <HsPage title="基础设置" description="系统管理员专属配置中心，组织、字典、规则与权限统一维护">
    <template #actions>
      <el-button v-if="isSuperAdmin && (tab === 'org' || tab === 'deadline')" type="primary" @click="onAdd">
        <IconPlus style="margin-right: 4px" />新增
      </el-button>
    </template>

    <el-card shadow="never" :body-style="{ padding: '0' }">
      <div class="settings-layout">
        <el-menu class="settings-menu" :default-active="tab" @select="(k: string) => (tab = k)">
          <el-menu-item index="org"><el-icon><IconOfficeBuilding /></el-icon>组织与人员</el-menu-item>
          <el-menu-item index="area"><el-icon><IconLocation /></el-icon>区域/部位字典</el-menu-item>
          <el-menu-item index="dict"><el-icon><IconCollection /></el-icon>分类/等级字典</el-menu-item>
          <el-menu-item index="deadline"><el-icon><IconTimer /></el-icon>整改时限规则</el-menu-item>
          <el-menu-item index="remind"><el-icon><IconBell /></el-icon>提醒与升级规则</el-menu-item>
          <el-menu-item index="roles"><el-icon><IconUserFilled /></el-icon>角色权限</el-menu-item>
          <el-menu-item index="risk"><el-icon><IconWarning /></el-icon>风险点清单</el-menu-item>
        </el-menu>

        <div class="settings-body">
          <OrgTab v-if="tab === 'org'" ref="orgTab" />

          <template v-else-if="tab === 'area'">
            <div class="tab-head">
              <div>
                <h4>区域/部位字典</h4>
                <p>厂区-车间-装置-点位四级树，隐患上报与作业票 Location 选择来源于此。</p>
              </div>
              <el-tag v-if="!isSuperAdmin" type="info" size="small">只读：仅系统管理员可维护</el-tag>
            </div>
            <el-tree :data="areaTree" default-expand-all :props="{ label: 'label', children: 'children' }" />
          </template>

          <template v-else-if="tab === 'dict'">
            <div class="tab-head">
              <div>
                <h4>分类/等级字典</h4>
                <p>隐患分类提供两套口径，可切换统计与台账的分组维度。</p>
              </div>
              <el-space>
                <el-tag v-if="!isSuperAdmin" type="info" size="small">只读：仅系统管理员可维护</el-tag>
                <el-radio-group v-model="dictMode">
                  <el-radio-button value="ren">人机环管</el-radio-button>
                  <el-radio-button value="accident">事故类别</el-radio-button>
                </el-radio-group>
              </el-space>
            </div>
            <div v-if="dictMode === 'ren'" class="dict-grid">
              <div v-for="d in renCats" :key="d.tag" class="dict-item">
                <el-tag size="large" type="primary">{{ d.tag }}</el-tag>
                <span>{{ d.desc }}</span>
              </div>
            </div>
            <div v-else class="dict-grid">
              <div v-for="d in accidentCats" :key="d.name" class="dict-item">
                <el-tag size="large">{{ d.name }}</el-tag>
                <span>{{ d.desc }}</span>
              </div>
            </div>
            <el-divider content-position="left">等级口径（固定，不可配置）</el-divider>
            <el-space>
              <el-tag type="warning" size="large">一般隐患</el-tag>
              <el-tag type="danger" size="large">重大隐患</el-tag>
            </el-space>
          </template>

          <template v-else-if="tab === 'deadline'">
            <div class="tab-head">
              <div>
                <h4>整改时限规则</h4>
                <p>按隐患等级 + 分类给出默认整改天数，隐患受理时可在此基础上覆盖。</p>
              </div>
              <el-tag v-if="!isSuperAdmin" type="info" size="small">只读：仅系统管理员可维护</el-tag>
            </div>
            <el-table :data="deadlineRules" border>
              <el-table-column label="隐患等级" width="120">
                <template #default="{ row }"><el-tag size="small" :type="row.level === '重大' ? 'danger' : 'warning'">{{ row.level }}</el-tag></template>
              </el-table-column>
              <el-table-column prop="category" label="隐患分类" width="140" />
              <el-table-column label="默认整改天数" width="140">
                <template #default="{ row }">{{ row.days }} 天</template>
              </el-table-column>
              <el-table-column label="说明">
                <template #default="{ row }">{{ row.level }}{{ row.category }}隐患默认 {{ row.days }} 天内完成整改，受理时可覆盖</template>
              </el-table-column>
              <el-table-column v-if="isSuperAdmin" label="操作" width="140" fixed="right">
                <template #default="{ row, $index }">
                  <el-button link type="primary" size="small" @click="openDeadlineDialog(row, $index)">编辑</el-button>
                  <el-popconfirm title="确定删除该时限规则？" @confirm="removeDeadline($index)">
                    <template #reference>
                      <el-button link type="danger" size="small">删除</el-button>
                    </template>
                  </el-popconfirm>
                </template>
              </el-table-column>
            </el-table>
          </template>

          <template v-else-if="tab === 'remind'">
            <div class="tab-head">
              <div>
                <h4>提醒与升级规则</h4>
                <p>到期前提醒责任人，超期后按层级逐级升级。</p>
              </div>
              <el-tag v-if="!isSuperAdmin" type="info" size="small">只读：仅系统管理员可维护</el-tag>
            </div>
            <el-table :data="remindRules" border>
              <el-table-column label="节点" width="120">
                <template #default="{ row }"><el-tag size="small" :type="row.node === '到期提醒' ? 'info' : 'danger'">{{ row.node }}</el-tag></template>
              </el-table-column>
              <el-table-column prop="days" label="触发条件" width="160" />
              <el-table-column prop="action" label="系统动作" />
            </el-table>
          </template>

          <template v-else-if="tab === 'roles'">
            <div class="tab-head">
              <div>
                <h4>角色权限</h4>
                <p>角色-权限点勾选矩阵，勾选后立即生效（仅系统管理员可修改）。</p>
              </div>
              <el-tag v-if="!isSuperAdmin" type="info" size="small">只读：仅系统管理员可修改</el-tag>
            </div>
            <el-table :data="permList" border>
              <el-table-column prop="name" label="权限点" width="140" fixed />
              <el-table-column v-for="r in roles" :key="r.key" :label="r.name" min-width="120" align="center">
                <template #default="{ row }">
                  <el-checkbox
                    :model-value="rolePerms[r.key].includes(row.key)"
                    :disabled="!isSuperAdmin"
                    @change="onPermChange(r, row)"
                  />
                </template>
              </el-table-column>
            </el-table>
          </template>

          <RiskPoints v-else-if="tab === 'risk'" />
        </div>
      </div>
    </el-card>

    <el-dialog v-model="deadlineDialog.visible" :title="deadlineDialog.index >= 0 ? '编辑时限规则' : '新增时限规则'" width="440px">
      <el-form ref="dFormRef" :model="dForm" :rules="dRules" label-width="110px">
        <el-form-item label="隐患等级" prop="level">
          <el-select v-model="dForm.level" style="width: 100%">
            <el-option label="一般" value="一般" />
            <el-option label="重大" value="重大" />
          </el-select>
        </el-form-item>
        <el-form-item label="隐患分类" prop="category">
          <el-select v-model="dForm.category" style="width: 100%">
            <el-option v-for="c in ['现场类', '设备类', '管理类']" :key="c" :label="c" :value="c" />
          </el-select>
        </el-form-item>
        <el-form-item label="默认整改天数" prop="days">
          <el-input-number v-model="dForm.days" :min="1" :max="365" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="deadlineDialog.visible = false">取消</el-button>
        <el-button type="primary" @click="onDeadlineSubmit">保存</el-button>
      </template>
    </el-dialog>
  </HsPage>
</template>

<script setup lang="ts">
import { ref, reactive, computed } from 'vue'
import { ElMessage } from 'element-plus'
import type { FormInstance, FormRules } from 'element-plus'
import { useHsStore } from '@/hs'
import OrgTab from './settings/OrgTab.vue'
import RiskPoints from './settings/RiskPoints.vue'

const store = useHsStore()
const isSuperAdmin = computed(() => store.user?.level === 'super_admin')
const tab = ref('org')
const orgTab = ref<{ openMemberDialog: () => void } | null>(null)

function onAdd() {
  if (tab.value === 'org') orgTab.value?.openMemberDialog()
  else if (tab.value === 'deadline') openDeadlineDialog()
}

// ---------- 区域/部位字典 ----------
const areaTree = [
  {
    label: '津南厂区',
    children: [
      { label: '聚合车间', children: [{ label: '聚合装置', children: [{ label: '反应釜 R-101' }, { label: '蒸馏塔 T-201' }] }] },
      { label: '成品车间', children: [{ label: '灌装装置', children: [{ label: '灌装线 L-01' }, { label: '危废暂存间' }] }] },
    ],
  },
  {
    label: '北塘厂区',
    children: [{ label: '仓储车间', children: [{ label: '罐区装置', children: [{ label: '储罐 V-301' }, { label: '装卸栈台' }] }] }],
  },
]

// ---------- 分类/等级字典 ----------
const dictMode = ref('ren')
const renCats = [
  { tag: '人', desc: '违章指挥、违章作业、监护缺失等人员行为类' },
  { tag: '机', desc: '设备设施缺陷、防护失效等设备类' },
  { tag: '环', desc: '作业环境不良、警示标识缺失等环境类' },
  { tag: '管', desc: '制度缺失、培训不到位等管理类' },
]
const accidentCats = [
  { name: '物体打击', desc: '失控物体惯性力造成的人身伤害' },
  { name: '机械伤害', desc: '机械设备运动部件造成的伤害' },
  { name: '触电', desc: '人体接触带电体造成的伤害' },
  { name: '火灾', desc: '燃烧失控造成的灾害事故' },
  { name: '高处坠落', desc: '高处作业中坠落造成的伤害' },
  { name: '中毒和窒息', desc: '有毒介质泄漏或缺氧造成的伤害' },
  { name: '化学品灼烫', desc: '腐蚀性介质接触造成的灼伤' },
  { name: '起重伤害', desc: '起重作业中发生的挤压、坠物伤害' },
]

// ---------- 整改时限规则 ----------
type DeadlineRule = { level: string; category: string; days: number }
const deadlineRules = ref<DeadlineRule[]>([
  { level: '一般', category: '现场类', days: 3 },
  { level: '一般', category: '设备类', days: 5 },
  { level: '一般', category: '管理类', days: 7 },
  { level: '重大', category: '现场类', days: 7 },
  { level: '重大', category: '设备类', days: 10 },
  { level: '重大', category: '管理类', days: 15 },
])
const deadlineDialog = reactive({ visible: false, index: -1 })
const dFormRef = ref<FormInstance>()
const dForm = reactive({ level: '一般', category: '现场类', days: 3 })
const dRules: FormRules = {
  level: [{ required: true, message: '请选择隐患等级', trigger: 'change' }],
  category: [{ required: true, message: '请选择隐患分类', trigger: 'change' }],
  days: [{ required: true, message: '请填写整改天数', trigger: 'change' }],
}
function openDeadlineDialog(row?: DeadlineRule, index?: number) {
  deadlineDialog.index = index ?? -1
  dForm.level = row?.level ?? '一般'
  dForm.category = row?.category ?? '现场类'
  dForm.days = row?.days ?? 3
  deadlineDialog.visible = true
}
function onDeadlineSubmit() {
  dFormRef.value?.validate((ok) => {
    if (!ok) return
    if (deadlineDialog.index >= 0) {
      const target = deadlineRules.value[deadlineDialog.index]
      if (target) {
        target.level = dForm.level
        target.category = dForm.category
        target.days = dForm.days
      }
      ElMessage.success('时限规则已更新')
    } else {
      deadlineRules.value.push({ ...dForm })
      ElMessage.success('时限规则已新增')
    }
    deadlineDialog.visible = false
  })
}
function removeDeadline(index: number) {
  deadlineRules.value.splice(index, 1)
  ElMessage.success('已删除')
}

// ---------- 提醒与升级规则 ----------
const remindRules = [
  { node: '到期提醒', days: '到期前 3 天', action: '站内信 + 短信提醒整改责任人' },
  { node: '到期提醒', days: '到期前 1 天', action: '同步提醒责任部门负责人' },
  { node: '超期升级', days: '超期 1 天', action: '升级至责任部门负责人' },
  { node: '超期升级', days: '超期 3 天', action: '升级至分管领导' },
  { node: '超期升级', days: '超期 7 天', action: '升级至主要负责人' },
]

// ---------- 角色权限 ----------
const roles = [
  { key: 'sys_admin', name: '系统管理员' },
  { key: 'safety_admin', name: '安全管理员' },
  { key: 'leader', name: '主要负责人' },
  { key: 'rectifier', name: '整改责任人' },
  { key: 'reporter', name: '全员上报人' },
]
const permList = [
  { key: 'hazard.view', name: '隐患查看' },
  { key: 'hazard.report', name: '隐患上报' },
  { key: 'hazard.accept', name: '隐患受理' },
  { key: 'hazard.rectify', name: '隐患整改' },
  { key: 'hazard.review', name: '整改验收' },
  { key: 'hazard.delay_approve', name: '延期审批' },
  { key: 'hazard.export', name: '台账导出' },
  { key: 'workticket.apply', name: '作业票申请' },
  { key: 'workticket.approve', name: '作业票审批' },
  { key: 'risk.manage', name: '风险点维护' },
  { key: 'settings.manage', name: '系统设置' },
]
const rolePerms = reactive<Record<string, string[]>>({
  sys_admin: ['hazard.view', 'risk.manage', 'settings.manage'],
  safety_admin: ['hazard.view', 'hazard.report', 'hazard.accept', 'hazard.rectify', 'hazard.review', 'hazard.delay_approve', 'hazard.export', 'risk.manage'],
  leader: ['hazard.view', 'hazard.delay_approve'],
  rectifier: ['hazard.view', 'hazard.rectify', 'workticket.apply'],
  reporter: ['hazard.view', 'hazard.report', 'workticket.apply'],
})
function onPermChange(role: { key: string; name: string }, perm: { key: string }) {
  const list = rolePerms[role.key]
  const i = list.indexOf(perm.key)
  if (i >= 0) list.splice(i, 1)
  else list.push(perm.key)
  ElMessage.success(`已更新「${role.name}」的权限配置`)
}
</script>

<style scoped>
.settings-layout {
  display: flex;
  align-items: stretch;
}
.settings-menu {
  width: 200px;
  flex-shrink: 0;
  border-right: 1px solid var(--el-border-color);
}
.settings-menu :deep(.el-menu-item) {
  height: 44px;
  line-height: 44px;
}
.settings-menu :deep(.el-menu-item.is-active) {
  background-color: var(--el-color-primary-light-9);
  color: var(--el-color-primary);
}
.settings-body {
  flex: 1;
  min-width: 0;
  align-self: flex-start;
  padding: 16px 20px;
}
.tab-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  margin-bottom: 16px;
}
.tab-head h4 {
  margin: 0 0 4px;
  font-size: 15px;
}
.tab-head p {
  margin: 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.dict-grid {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
}
.dict-item {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 12px;
  border: 1px solid var(--el-border-color);
  border-radius: 4px;
  font-size: 13px;
  color: var(--el-text-color-regular);
}
</style>
