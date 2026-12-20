<script setup lang='ts'>
import { ref } from 'vue'
import { ElMessage } from 'element-plus'
import { useHsStore } from '@/hs'
import { ask, confirmBox } from './util'

const store = useHsStore()
const isSuper = (store.user as any)?.level === 'super_admin'

interface Node { id: number; name: string; type: string; members: string[]; children: Node[] }
let uid = 100
const mk = (name: string, type: string): Node => ({ id: uid++, name, type, members: [], children: [] })
const tree = ref<Node[]>([
  { id: 1, name: '津点云科技有限公司', type: '公司', members: ['王系统（系统管理员）'], children: [
    { id: 2, name: '安全环保部', type: '部门', members: ['张安全（安全管理员）'], children: [] },
  ] },
])
const treeProps = { label: 'name', children: 'children' }
const selected = ref<Node | null>(null)
const childType = (t: string) => (t === '公司' ? '部门' : t === '部门' ? '车间' : '')

function pick(n: any) { selected.value = n as Node }

async function addCompany() {
  const res = await ask('新增公司', '请输入公司名称')
  if (!res) return
  tree.value.push(mk(res.value.trim(), '公司'))
  ElMessage.success('已新增公司')
}
async function addChild() {
  const n = selected.value
  if (!n) return ElMessage.warning('请先选择组织节点')
  const t = childType(n.type)
  if (!t) return ElMessage.warning('车间下不可再新增下级')
  const res = await ask('新增下级组织', `在「${n.name}」下新增${t}，请输入名称`)
  if (!res) return
  n.children.push(mk(res.value.trim(), t))
  ElMessage.success('已新增')
}
async function rename() {
  const n = selected.value
  if (!n) return
  const res = await ask('重命名', '请输入新的组织名称', n.name)
  if (!res) return
  n.name = res.value.trim()
  ElMessage.success('已保存')
}
async function delNode() {
  const n = selected.value
  if (!n) return
  if (n.children.length || n.members.length) return ElMessage.warning('请先清空下级组织与成员')
  if (!(await confirmBox(`确认删除组织「${n.name}」？`))) return
  const walk = (list: Node[]) => {
    const i = list.findIndex(x => x.id === n.id)
    if (i >= 0) list.splice(i, 1)
    else list.forEach(x => walk(x.children))
  }
  walk(tree.value)
  selected.value = null
  ElMessage.success('已删除')
}
async function addMember() {
  const n = selected.value
  if (!n) return
  const res = await ask('新增成员', `为「${n.name}」新增成员，格式：姓名（角色）`)
  if (!res) return
  n.members.push(res.value.trim())
  ElMessage.success('已新增成员')
}
async function rmMember(i: number) {
  const n = selected.value!
  if (!(await confirmBox(`确认移除成员「${n.members[i]}」？`))) return
  n.members.splice(i, 1)
  ElMessage.success('已移除')
}
</script>

<template>
  <el-row :gutter='16'>
    <el-col :span='10'>
      <el-card>
        <template #header>
          <div class='head'>
            <span>公司 - 部门 - 车间</span>
            <el-button v-if='isSuper' size='small' type='primary' @click='addCompany'>新增公司</el-button>
          </div>
        </template>
        <el-tree :data='tree' node-key='id' default-expand-all highlight-current :props='treeProps' @node-click='pick'>
          <template #default='{ data }'>
            <span class='node'>
              <el-tag size='small' :type="data.type === '公司' ? 'warning' : data.type === '部门' ? 'primary' : 'info'">{{ data.type }}</el-tag>
              {{ data.name }}
            </span>
          </template>
        </el-tree>
      </el-card>
    </el-col>
    <el-col :span='14'>
      <el-card>
        <template #header>
          <div class='head'>
            <span>{{ selected ? selected.name : '节点详情' }}</span>
            <div v-if='selected && isSuper'>
              <el-button size='small' @click='addChild'>新增下级</el-button>
              <el-button size='small' @click='rename'>重命名</el-button>
              <el-button size='small' type='danger' @click='delNode'>删除</el-button>
            </div>
          </div>
        </template>
        <template v-if='selected'>
          <div class='muted'>组织类型：{{ selected.type }}</div>
          <el-divider content-position='left'>成员（{{ selected.members.length }}）</el-divider>
          <div class='members'>
            <el-tag v-for='(m, i) in selected.members' :key='m + i' :closable='isSuper' @close='rmMember(i)'>{{ m }}</el-tag>
            <el-button v-if='isSuper' link type='primary' @click='addMember'>+ 新增成员</el-button>
          </div>
          <div v-if='!selected.members.length' class='muted'>暂无成员。平台组织仅 1 部门 1 人，请在此补齐组织与人员。</div>
        </template>
        <el-empty v-else description='请在左侧选择组织节点' />
      </el-card>
    </el-col>
  </el-row>
</template>

<style scoped>
.head { display: flex; justify-content: space-between; align-items: center; }
.node { display: flex; align-items: center; gap: 6px; }
.members { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.muted { color: var(--el-text-color-secondary); font-size: 13px; }
</style>
