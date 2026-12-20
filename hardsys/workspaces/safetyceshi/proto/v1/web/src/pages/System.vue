<script setup lang="ts">
import { ref, reactive, computed } from 'vue'
import { ElMessage } from 'element-plus'
import { useHsStore, fmtDateTime } from '@/hs'
import { rows, userName, deptName, users as protoUsers, depts } from '@/proto/data'

const store = useHsStore()

interface RoleItem { key: string; name: string; level: 'super_admin' | 'admin' | 'employee'; desc: string }
const roleList: RoleItem[] = [
  { key: 'safety_admin', name: '安全管理员', level: 'admin', desc: '全公司安全业务管理与配置' },
  { key: 'dept_head', name: '车间/部门负责人', level: 'admin', desc: '本部门隐患核实、作业票签批' },
  { key: 'worker', name: '岗位员工/班组长', level: 'employee', desc: '隐患上报、任务执行、作业申请' },
  { key: 'equip_admin', name: '设备管理员', level: 'admin', desc: '本部门设备维护管理' },
  { key: 'verifier', name: '验收人', level: 'admin', desc: '隐患整改验收' },
  { key: 'director', name: '主要负责人（厂长）', level: 'super_admin', desc: '全局监督与重大事项决策' },
]

const levelName: Record<string, string> = { super_admin: '超级管理员', admin: '管理员', employee: '普通用户' }

interface UserRow { user_id: number; name: string; dept: string; role: string }
const userRows = ref<UserRow[]>(
  protoUsers.map((u, i) => ({
    user_id: u.user_id,
    name: u.display_name,
    dept: deptName(u.primary_dept_id),
    role: roleList[i % roleList.length].key,
  })),
)

const userKeyword = ref('')
const filteredUsers = computed(() => {
  const k = userKeyword.value.trim()
  if (!k) return userRows.value
  return userRows.value.filter((u) => u.name.includes(k) || u.dept.includes(k))
})
const roleName = (key: string) => roleList.find((r) => r.key === key)?.name ?? '未分配'

const roleDialog = ref(false)
const roleFormRef = ref()
const roleForm = reactive<{ user_id: number; name: string; role: string }>({ user_id: 0, name: '', role: '' })
const roleRules = { role: [{ required: true, message: '请选择角色', trigger: 'change' }] }

function openRole(row: UserRow) {
  roleForm.user_id = row.user_id
  roleForm.name = row.name
  roleForm.role = row.role
  roleDialog.value = true
}
function saveRole() {
  roleFormRef.value?.validate((ok: boolean) => {
    if (!ok) return
    const row = userRows.value.find((u) => u.user_id === roleForm.user_id)
    if (row) row.role = roleForm.role
    roleDialog.value = false
    ElMessage.success(`已将 ${roleForm.name} 的角色更新为「${roleName(roleForm.role)}」`)
  })
}

const deptTreeProps = { label: 'name', children: 'children' }
const deptDialog = ref(false)
const deptFormRef = ref()
const deptForm = reactive<{ parent: number | null; name: string }>({ parent: null, name: '' })
const deptRules = {
  name: [{ required: true, message: '请输入部门名称', trigger: 'blur' }],
  parent: [{ required: true, message: '请选择上级部门', trigger: 'change' }],
}
function openDept() {
  deptForm.parent = null
  deptForm.name = ''
  deptDialog.value = true
}
function saveDept() {
  deptFormRef.value?.validate((ok: boolean) => {
    if (!ok) return
    deptDialog.value = false
    ElMessage.success(`部门「${deptForm.name}」已创建（原型演示，未持久化）`)
  })
}

const ruleFormRef = ref()
const ruleForm = reactive({
  generalLimit: 7,
  majorLimit: 30,
  remindDays: 3,
  redMin: 18,
  orangeMin: 12,
  yellowMin: 6,
})
const numRule = (name: string) => [{ required: true, message: `请填写${name}`, trigger: 'change' }]
const ruleRules = {
  generalLimit: numRule('一般隐患时限'),
  majorLimit: numRule('重大隐患时限'),
  remindDays: numRule('升级提醒天数'),
  redMin: numRule('红色阈值'),
  orangeMin: numRule('橙色阈值'),
  yellowMin: numRule('黄色阈值'),
}
function saveRules() {
  ruleFormRef.value?.validate((ok: boolean) => {
    if (!ok) return
    if (ruleForm.majorLimit <= ruleForm.generalLimit) {
      ElMessage.warning('重大隐患时限应大于一般隐患时限')
      return
    }
    if (!(ruleForm.redMin > ruleForm.orangeMin && ruleForm.orangeMin > ruleForm.yellowMin)) {
      ElMessage.warning('四色阈值需满足 红 > 橙 > 黄')
      return
    }
    ElMessage.success('规则阈值已保存并生效')
  })
}

interface LogRow { time: string; operator: number | null; module: string; action: string; target: string; result: string }
const logs: LogRow[] = [
  ...rows('hazard').map((h) => ({
    time: String(h.deadline ?? ''), operator: h.owner as number | null, module: '隐患管理',
    action: '修改隐患状态', target: h.no, result: '成功',
  })),
  ...rows('permit').map((p) => ({
    time: String(p.start_time ?? ''), operator: p.signer as number | null, module: '作业票',
    action: '审批签发作业票', target: p.no, result: '成功',
  })),
  ...rows('equipment').map((e) => ({
    time: String(e.last_maint ?? ''), operator: e.keeper as number | null, module: '设备管理',
    action: '维护保养登记', target: e.code, result: '成功',
  })),
].filter((l) => l.time).sort((a, b) => (a.time < b.time ? 1 : -1))

const logKeyword = ref('')
const filteredLogs = computed(() => {
  const k = logKeyword.value.trim()
  if (!k) return logs
  return logs.filter((l) => l.target.includes(k) || l.action.includes(k) || l.module.includes(k) || userName(l.operator).includes(k))
})

const logDrawer = ref(false)
const currentLog = ref<LogRow | null>(null)
function openLog(row: LogRow) {
  currentLog.value = row
  logDrawer.value = true
}

const canConfig = computed(() => store.can('sys.config'))
const canAudit = computed(() => store.can('audit.view'))
const tabs = computed(() => {
  const list: { name: string; label: string }[] = []
  if (canConfig.value) {
    list.push({ name: 'user', label: '用户与角色' }, { name: 'dept', label: '部门管理' }, { name: 'rule', label: '规则阈值' })
  }
  if (canAudit.value) list.push({ name: 'audit', label: '审计日志' })
  return list
})
const activeTab = ref('user')
</script>

<template>
  <HsPage title="系统管理" description="配置用户角色、部门与规则阈值；敏感操作写入审计日志，全程留痕可查">
    <template #actions>
      <el-tag v-if="store.user" type="info">当前身份：{{ store.user.name }} · {{ levelName[store.user.level] }}</el-tag>
    </template>

    <el-card shadow="never">
      <el-tabs v-model="activeTab">
        <el-tab-pane v-if="canConfig" label="用户与角色" name="user">
          <el-alert type="info" :closable="false" show-icon style="margin-bottom: 12px"
            title="角色决定功能权限，数据范围由角色数据域（全部 / 本部门 / 本人）决定" />
          <el-space wrap style="margin-bottom: 12px">
            <el-tag v-for="r in roleList" :key="r.key" effect="plain">{{ r.name }}（{{ levelName[r.level] }}）</el-tag>
          </el-space>
          <el-form inline>
            <el-form-item label="关键词">
              <el-input v-model="userKeyword" placeholder="姓名 / 部门" clearable style="width: 220px" />
            </el-form-item>
          </el-form>
          <el-table :data="filteredUsers" border stripe>
            <el-table-column prop="user_id" label="工号" width="90" />
            <el-table-column prop="name" label="姓名" min-width="100" />
            <el-table-column prop="dept" label="所属部门" min-width="140" />
            <el-table-column label="角色" min-width="160">
              <template #default="{ row }">
                <el-tag :type="row.role === 'director' ? 'danger' : row.role === 'worker' ? 'info' : 'primary'">
                  {{ roleName(row.role) }}
                </el-tag>
              </template>
            </el-table-column>
            <el-table-column label="操作" width="110" fixed="right">
              <template #default="{ row }">
                <el-button link type="primary" @click="openRole(row)">编辑角色</el-button>
              </template>
            </el-table-column>
          </el-table>
        </el-tab-pane>

        <el-tab-pane v-if="canConfig" label="部门管理" name="dept">
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px">
            <span style="color: var(--el-text-color-secondary)">维护组织架构，数据权限按部门树逐级收敛</span>
            <el-button type="primary" @click="openDept"><IconPlus /> 新增部门</el-button>
          </div>
          <el-tree :data="depts" :props="deptTreeProps" default-expand-all />
        </el-tab-pane>

        <el-tab-pane v-if="canConfig" label="规则阈值" name="rule">
          <el-form ref="ruleFormRef" :model="ruleForm" :rules="ruleRules" label-width="120px" style="max-width: 520px">
            <el-divider content-position="left">隐患整改时限</el-divider>
            <el-form-item label="一般隐患时限" prop="generalLimit">
              <el-input-number v-model="ruleForm.generalLimit" :min="1" :max="90" /> 天
            </el-form-item>
            <el-form-item label="重大隐患时限" prop="majorLimit">
              <el-input-number v-model="ruleForm.majorLimit" :min="1" :max="365" /> 天
            </el-form-item>
            <el-divider content-position="left">升级提醒</el-divider>
            <el-form-item label="临期提醒" prop="remindDays">
              <el-input-number v-model="ruleForm.remindDays" :min="1" :max="30" /> 天（到期前自动提醒责任人）
            </el-form-item>
            <el-divider content-position="left">风险四色阈值（D 值）</el-divider>
            <el-form-item label="红色阈值 ≥" prop="redMin">
              <el-input-number v-model="ruleForm.redMin" :min="1" :max="100" />
            </el-form-item>
            <el-form-item label="橙色阈值 ≥" prop="orangeMin">
              <el-input-number v-model="ruleForm.orangeMin" :min="1" :max="100" />
            </el-form-item>
            <el-form-item label="黄色阈值 ≥" prop="yellowMin">
              <el-input-number v-model="ruleForm.yellowMin" :min="1" :max="100" />
            </el-form-item>
            <el-form-item>
              <el-button type="primary" @click="saveRules">保存配置</el-button>
              <el-button @click="ruleFormRef?.resetFields()">重置</el-button>
            </el-form-item>
          </el-form>
        </el-tab-pane>

        <el-tab-pane v-if="canAudit" label="审计日志" name="audit">
          <el-form inline>
            <el-form-item label="关键词">
              <el-input v-model="logKeyword" placeholder="单号 / 操作 / 模块 / 操作人" clearable style="width: 260px" />
            </el-form-item>
          </el-form>
          <el-table :data="filteredLogs" border stripe @row-click="openLog">
            <el-table-column label="操作时间" width="170">
              <template #default="{ row }">{{ fmtDateTime(row.time) }}</template>
            </el-table-column>
            <el-table-column label="操作人" width="110">
              <template #default="{ row }">{{ userName(row.operator) }}</template>
            </el-table-column>
            <el-table-column prop="module" label="模块" width="110" />
            <el-table-column prop="action" label="操作" min-width="140" />
            <el-table-column prop="target" label="业务单号" width="130" />
            <el-table-column label="结果" width="90">
              <template #default="{ row }">
                <el-tag type="success">{{ row.result }}</el-tag>
              </template>
            </el-table-column>
          </el-table>
        </el-tab-pane>
      </el-tabs>
    </el-card>

    <el-dialog v-model="roleDialog" title="编辑角色" width="440px">
      <el-form ref="roleFormRef" :model="roleForm" :rules="roleRules" label-width="100px">
        <el-form-item label="用户">{{ roleForm.name }}</el-form-item>
        <el-form-item label="角色" prop="role">
          <el-select v-model="roleForm.role" placeholder="请选择角色" style="width: 100%">
            <el-option v-for="r in roleList" :key="r.key" :label="r.name" :value="r.key" />
          </el-select>
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="roleDialog = false">取消</el-button>
        <el-button type="primary" @click="saveRole">保存</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="deptDialog" title="新增部门" width="440px">
      <el-form ref="deptFormRef" :model="deptForm" :rules="deptRules" label-width="100px">
        <el-form-item label="上级部门" prop="parent">
          <DeptPicker v-model="deptForm.parent" />
        </el-form-item>
        <el-form-item label="部门名称" prop="name">
          <el-input v-model="deptForm.name" placeholder="请输入部门名称" />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="deptDialog = false">取消</el-button>
        <el-button type="primary" @click="saveDept">创建</el-button>
      </template>
    </el-dialog>

    <el-drawer v-model="logDrawer" title="操作留痕详情" size="380px">
      <el-descriptions v-if="currentLog" :column="1" border>
        <el-descriptions-item label="操作时间">{{ fmtDateTime(currentLog.time) }}</el-descriptions-item>
        <el-descriptions-item label="操作人">{{ userName(currentLog.operator) }}</el-descriptions-item>
        <el-descriptions-item label="所属模块">{{ currentLog.module }}</el-descriptions-item>
        <el-descriptions-item label="操作内容">{{ currentLog.action }}</el-descriptions-item>
        <el-descriptions-item label="业务单号">{{ currentLog.target }}</el-descriptions-item>
        <el-descriptions-item label="执行结果">{{ currentLog.result }}</el-descriptions-item>
      </el-descriptions>
    </el-drawer>
  </HsPage>
</template>
