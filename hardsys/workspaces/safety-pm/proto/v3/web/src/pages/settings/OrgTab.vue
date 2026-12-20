<template>
  <div class="org-wrap">
    <el-card shadow="never" :body-style="{ padding: '0' }">
      <template #header>
        <div class="card-head">
          <div>
            <h4>组织架构</h4>
            <p>公司-部门-车间三级组织树，隐患与作业票的责任部门来源于此。</p>
          </div>
          <el-space>
            <el-tag v-if="!isSuperAdmin" type="info" size="small">只读：仅系统管理员可维护</el-tag>
            <el-button v-if="isSuperAdmin" type="primary" size="small" @click="openOrgDialog()">
              <IconPlus style="margin-right: 4px" />新增组织
            </el-button>
          </el-space>
        </div>
      </template>
      <el-table :data="orgTree" row-key="id" border default-expand-all :tree-props="{ children: 'children' }">
        <el-table-column prop="name" label="名称" min-width="200" />
        <el-table-column label="类型" width="90">
          <template #default="{ row }"><el-tag size="small" :type="orgTypeTag(row.type)">{{ orgTypeLabel(row.type) }}</el-tag></template>
        </el-table-column>
        <el-table-column prop="post" label="岗位" width="130">
          <template #default="{ row }">{{ row.post || '—' }}</template>
        </el-table-column>
        <el-table-column prop="phone" label="联系电话" width="150">
          <template #default="{ row }">{{ row.phone || '—' }}</template>
        </el-table-column>
        <el-table-column label="负责人" width="120">
          <template #default="{ row }">{{ userName(row.leader) || '—' }}</template>
        </el-table-column>
        <el-table-column v-if="isSuperAdmin" label="操作" width="190" fixed="right">
          <template #default="{ row }">
            <template v-if="row.type !== 'company'">
              <el-button link type="primary" size="small" @click="openOrgDialog(row)">编辑</el-button>
              <el-button v-if="row.type !== 'workshop'" link type="primary" size="small" @click="openChildDialog(row)">新增下级</el-button>
              <el-popconfirm :title="`确定删除「${row.name}」？其下级组织一并移除。`" width="240" @confirm="removeOrg(row)">
                <template #reference>
                  <el-button link type="danger" size="small">删除</el-button>
                </template>
              </el-popconfirm>
            </template>
          </template>
        </el-table-column>
      </el-table>
    </el-card>

    <el-card shadow="never" :body-style="{ padding: '0' }" class="member-card">
      <template #header>
        <div class="card-head">
          <div>
            <h4>人员台账</h4>
            <p>平台初始仅 1 部门 1 人，请在此补齐人员岗位与联系方式。</p>
          </div>
          <el-button v-if="isSuperAdmin" type="primary" size="small" @click="openMemberDialog()">
            <IconPlus style="margin-right: 4px" />新增人员
          </el-button>
        </div>
      </template>
      <el-table :data="members" border>
        <el-table-column prop="name" label="姓名" width="120" />
        <el-table-column label="所属部门" min-width="150">
          <template #default="{ row }">{{ deptName(row.deptId) || row.deptLabel || '—' }}</template>
        </el-table-column>
        <el-table-column prop="post" label="岗位" width="140">
          <template #default="{ row }">{{ row.post || '—' }}</template>
        </el-table-column>
        <el-table-column prop="phone" label="联系电话" width="150">
          <template #default="{ row }">{{ row.phone || '—' }}</template>
        </el-table-column>
        <el-table-column label="直属负责人" width="120">
          <template #default="{ row }">{{ userName(row.leader) || '—' }}</template>
        </el-table-column>
        <el-table-column v-if="isSuperAdmin" label="操作" width="140" fixed="right">
          <template #default="{ row, $index }">
            <el-button link type="primary" size="small" @click="openMemberDialog(row, $index)">编辑</el-button>
            <el-popconfirm :title="`确定删除人员「${row.name}」？`" @confirm="removeMember($index)">
              <template #reference>
                <el-button link type="danger" size="small">删除</el-button>
              </template>
            </el-popconfirm>
          </template>
        </el-table-column>
      </el-table>
    </el-card>

    <el-dialog v-model="orgDialog.visible" :title="orgDialog.id ? '编辑组织' : '新增部门/车间'" width="520px">
      <el-form ref="orgFormRef" :model="orgForm" :rules="orgRules" label-width="100px">
        <el-form-item v-if="!orgDialog.id" label="上级组织">
          <el-select v-model="orgForm.parentId" style="width: 100%">
            <el-option v-for="o in parentOptions" :key="o.id" :value="o.id" :label="o.label" />
          </el-select>
        </el-form-item>
        <el-form-item label="名称" prop="name"><el-input v-model="orgForm.name" placeholder="请输入名称" /></el-form-item>
        <el-form-item label="类型" prop="type">
          <el-select v-model="orgForm.type" style="width: 100%">
            <el-option label="部门" value="dept" />
            <el-option label="车间" value="workshop" />
          </el-select>
        </el-form-item>
        <el-form-item label="岗位"><el-input v-model="orgForm.post" /></el-form-item>
        <el-form-item label="联系电话"><el-input v-model="orgForm.phone" /></el-form-item>
        <el-form-item label="负责人"><UserPicker v-model="orgForm.leader" /></el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="orgDialog.visible = false">取消</el-button>
        <el-button type="primary" @click="onOrgSubmit">保存</el-button>
      </template>
    </el-dialog>

    <el-dialog v-model="memberDialog.visible" :title="memberDialog.index >= 0 ? '编辑人员' : '新增人员'" width="520px">
      <el-form ref="memberFormRef" :model="memberForm" :rules="memberRules" label-width="100px">
        <el-form-item label="姓名" prop="name"><el-input v-model="memberForm.name" placeholder="请输入姓名" /></el-form-item>
        <el-form-item label="所属部门" prop="deptId"><DeptPicker v-model="memberForm.deptId" /></el-form-item>
        <el-form-item label="岗位"><el-input v-model="memberForm.post" /></el-form-item>
        <el-form-item label="联系电话"><el-input v-model="memberForm.phone" /></el-form-item>
        <el-form-item label="直属负责人"><UserPicker v-model="memberForm.leader" /></el-form-item>
      </el-form>
      <template #footer>
        <el-button @click="memberDialog.visible = false">取消</el-button>
        <el-button type="primary" @click="onMemberSubmit">保存</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup lang="ts">
import { ref, reactive, computed } from 'vue'
import { ElMessage } from 'element-plus'
import type { FormInstance, FormRules } from 'element-plus'
import { useHsStore } from '@/hs'
import { userName, deptName, depts } from '@/proto/data'

const store = useHsStore()
const isSuperAdmin = computed(() => store.user?.level === 'super_admin')

// ---------- 组织树 ----------
type OrgNode = { id: number; name: string; type: string; post?: string; phone?: string; leader?: number | null; children?: OrgNode[] }
const orgTree = ref<OrgNode[]>([
  {
    id: 1, name: '津点云化工集团', type: 'company',
    children: [
      {
        id: 11, name: '安全环保部', type: 'dept', post: '安全监管', phone: '021-66001101', leader: 1,
        children: [{ id: 111, name: '一车间安全组', type: 'workshop', post: '现场巡检', phone: '021-66001102', leader: 2 }],
      },
      {
        id: 12, name: '生产技术部', type: 'dept', post: '工艺管理', phone: '021-66001103', leader: 3,
        children: [
          { id: 121, name: '聚合车间', type: 'workshop', post: '生产运行', phone: '021-66001104', leader: 4 },
          { id: 122, name: '成品车间', type: 'workshop', post: '仓储包装', phone: '021-66001105', leader: 5 },
        ],
      },
    ],
  },
])
const orgTypeMap: Record<string, { label: string; tag: 'danger' | 'primary' | 'success' }> = {
  company: { label: '公司', tag: 'danger' },
  dept: { label: '部门', tag: 'primary' },
  workshop: { label: '车间', tag: 'success' },
}
const orgTypeLabel = (t: string) => orgTypeMap[t]?.label ?? t
const orgTypeTag = (t: string) => orgTypeMap[t]?.tag ?? 'info'

function findNode(list: OrgNode[], id: number): OrgNode | undefined {
  for (const n of list) {
    if (n.id === id) return n
    const f = findNode(n.children ?? [], id)
    if (f) return f
  }
  return undefined
}
function removeNode(list: OrgNode[], id: number): boolean {
  const i = list.findIndex((n) => n.id === id)
  if (i >= 0) {
    list.splice(i, 1)
    return true
  }
  return list.some((n) => removeNode(n.children ?? [], id))
}

const parentOptions = computed(() => {
  const out: { id: number; label: string }[] = []
  const walk = (list: OrgNode[], prefix: string) => {
    for (const n of list) {
      const lb = prefix ? `${prefix} / ${n.name}` : n.name
      if (n.type !== 'workshop') out.push({ id: n.id, label: lb })
      if (n.children?.length) walk(n.children, lb)
    }
  }
  walk(orgTree.value, '')
  return out
})

const orgFormRef = ref<FormInstance>()
const orgDialog = reactive({ visible: false, id: 0 })
const orgForm = reactive({ parentId: 0, name: '', type: 'dept', post: '', phone: '', leader: null as number | null })
const orgRules: FormRules = {
  name: [{ required: true, message: '请输入名称', trigger: 'blur' }],
  type: [{ required: true, message: '请选择类型', trigger: 'change' }],
}
let orgSeq = 200

function openOrgDialog(row?: OrgNode) {
  orgDialog.id = row?.id ?? 0
  orgForm.parentId = parentOptions.value[0]?.id ?? 1
  orgForm.name = row?.name ?? ''
  orgForm.type = row?.type === 'workshop' ? 'workshop' : 'dept'
  orgForm.post = row?.post ?? ''
  orgForm.phone = row?.phone ?? ''
  orgForm.leader = row?.leader ?? null
  orgDialog.visible = true
}
function openChildDialog(row: OrgNode) {
  orgDialog.id = 0
  orgForm.parentId = row.id
  orgForm.name = ''
  orgForm.type = row.type === 'company' ? 'dept' : 'workshop'
  orgForm.post = ''
  orgForm.phone = ''
  orgForm.leader = null
  orgDialog.visible = true
}
function onOrgSubmit() {
  orgFormRef.value?.validate((ok) => {
    if (!ok) return
    if (orgDialog.id) {
      const node = findNode(orgTree.value, orgDialog.id)
      if (!node) return
      node.name = orgForm.name
      node.type = orgForm.type
      node.post = orgForm.post
      node.phone = orgForm.phone
      node.leader = orgForm.leader
      ElMessage.success('组织信息已更新')
    } else {
      const parent = findNode(orgTree.value, orgForm.parentId)
      if (!parent) {
        ElMessage.warning('请选择上级组织')
        return
      }
      if (!parent.children) parent.children = []
      parent.children.push({ id: orgSeq++, name: orgForm.name, type: orgForm.type, post: orgForm.post, phone: orgForm.phone, leader: orgForm.leader })
      ElMessage.success('新增组织成功')
    }
    orgDialog.visible = false
  })
}
function removeOrg(row: OrgNode) {
  removeNode(orgTree.value, row.id)
  ElMessage.success('已删除')
}

// ---------- 人员台账 ----------
type DeptT = { id: number; name: string; children?: DeptT[] }
function findDeptId(name: string, list: DeptT[] = depts as DeptT[]): number | null {
  for (const d of list) {
    if (d.name === name) return d.id
    if (d.children?.length) {
      const f = findDeptId(name, d.children)
      if (f) return f
    }
  }
  return null
}
// 部门字典查不到时按组织树兜底映射，保证与组织架构隶属关系一致
function deptIdOf(name: string): number | null {
  const direct = findDeptId(name)
  if (direct !== null) return direct
  const fallback = depts as DeptT[]
  for (const key of Object.keys(deptFallbackMap)) {
    if (name.includes(key)) return deptFallbackMap[key] ?? null
  }
  return fallback[0]?.id ?? null
}
const deptFallbackMap: Record<string, number | null> = {
  安全环保部: 11,
  一车间安全组: 111,
  生产技术部: 12,
  聚合车间: 121,
  成品车间: 122,
}

type Member = { id: number; name: string; deptId: number | null; deptLabel: string; post: string; phone: string; leader: number | null }
const seedMembers: { name: string; deptName: string; post: string; phone: string; leader: number | null }[] = [
  { name: '张伟', deptName: '安全环保部', post: '安全总监', phone: '13800000001', leader: null },
  { name: '孙艳', deptName: '一车间安全组', post: '安全员', phone: '13800000002', leader: 1 },
  { name: '王建国', deptName: '生产技术部', post: '设备主管', phone: '13800000003', leader: null },
  { name: '陈晓芳', deptName: '聚合车间', post: '车间主任', phone: '13800000004', leader: 3 },
  { name: '李静', deptName: '成品车间', post: '仓管员', phone: '13800000005', leader: 3 },
]
const members = ref<Member[]>(seedMembers.map((m, i) => ({
  id: i + 1,
  name: m.name,
  deptId: deptIdOf(m.deptName),
  deptLabel: m.deptName,
  post: m.post,
  phone: m.phone,
  leader: m.leader,
})))
const memberFormRef = ref<FormInstance>()
const memberDialog = reactive({ visible: false, index: -1 })
const memberForm = reactive({ name: '', deptId: null as number | null, deptLabel: '', post: '', phone: '', leader: null as number | null })
const memberRules: FormRules = {
  name: [{ required: true, message: '请输入姓名', trigger: 'blur' }],
  deptId: [{ required: true, message: '请选择所属部门', trigger: 'change' }],
}
let memberSeq = 100

function openMemberDialog(row?: Member, index?: number) {
  memberDialog.index = index ?? -1
  memberForm.name = row?.name ?? ''
  memberForm.deptId = row?.deptId ?? null
  memberForm.deptLabel = row?.deptLabel ?? ''
  memberForm.post = row?.post ?? ''
  memberForm.phone = row?.phone ?? ''
  memberForm.leader = row?.leader ?? null
  memberDialog.visible = true
}
defineExpose({ openMemberDialog })

function onMemberSubmit() {
  memberFormRef.value?.validate((ok) => {
    if (!ok) return
    const data = {
      name: memberForm.name,
      deptId: memberForm.deptId,
      deptLabel: memberForm.deptLabel || deptName(memberForm.deptId) || '',
      post: memberForm.post,
      phone: memberForm.phone,
      leader: memberForm.leader,
    }
    if (memberDialog.index >= 0) {
      const target = members.value[memberDialog.index]
      if (target) Object.assign(target, data)
      ElMessage.success('人员信息已更新')
    } else {
      members.value.push({ id: memberSeq++, ...data })
      ElMessage.success('新增人员成功')
    }
    memberDialog.visible = false
  })
}
function removeMember(index: number) {
  members.value.splice(index, 1)
  ElMessage.success('已删除')
}
</script>

<style scoped>
.org-wrap {
  display: flex;
  flex-direction: column;
  gap: 16px;
}
.card-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
}
.card-head h4 {
  margin: 0 0 4px;
  font-size: 15px;
}
.card-head p {
  margin: 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>
