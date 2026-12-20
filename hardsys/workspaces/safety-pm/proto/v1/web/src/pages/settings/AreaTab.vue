<script setup lang='ts'>
import { ref } from 'vue'
import { ElMessage } from 'element-plus'
import { useHsStore } from '@/hs'
import { ask, confirmBox } from './util'

const store = useHsStore()
const isSuper = (store.user as any)?.level === 'super_admin'

interface Node { id: number; name: string; level: string; children: Node[] }
let uid = 200
const mk = (name: string, level: string): Node => ({ id: uid++, name, level, children: [] })
const levels = ['厂区', '车间', '装置', '点位']
const tree = ref<Node[]>([
  { id: 1, name: '津点云示范厂区', level: '厂区', children: [
    { id: 2, name: '联合车间', level: '车间', children: [
      { id: 3, name: '反应装置区', level: '装置', children: [
        { id: 4, name: '反应釜R-101点位', level: '点位', children: [] },
      ] },
    ] },
  ] },
])
const treeProps = { label: 'name', children: 'children' }
const selected = ref<Node | null>(null)
const childLevel = (l: string) => levels[levels.indexOf(l) + 1] || ''
const tagOf = (l: string) => ({ 厂区: 'danger', 车间: 'warning', 装置: 'primary', 点位: 'info' }[l] as any)

function pick(n: any) { selected.value = n as Node }

async function addRoot() {
  const res = await ask('新增厂区', '请输入厂区名称')
  if (!res) return
  tree.value.push(mk(res.value.trim(), '厂区'))
  ElMessage.success('已新增厂区')
}
async function addChild() {
  const n = selected.value
  if (!n) return ElMessage.warning('请先选择节点')
  const t = childLevel(n.level)
  if (!t) return ElMessage.warning('点位为最末级，不可再新增下级')
  const res = await ask('新增下级', `在「${n.name}」下新增${t}，请输入名称`)
  if (!res) return
  n.children.push(mk(res.value.trim(), t))
  ElMessage.success('已新增')
}
async function rename() {
  const n = selected.value
  if (!n) return
  const res = await ask('重命名', '请输入新名称', n.name)
  if (!res) return
  n.name = res.value.trim()
  ElMessage.success('已保存')
}
async function delNode() {
  const n = selected.value
  if (!n) return
  if (n.children.length) return ElMessage.warning('请先删除下级节点')
  if (!(await confirmBox(`确认删除「${n.name}」？`))) return
  const walk = (list: Node[]) => {
    const i = list.findIndex(x => x.id === n.id)
    if (i >= 0) list.splice(i, 1)
    else list.forEach(x => walk(x.children))
  }
  walk(tree.value)
  selected.value = null
  ElMessage.success('已删除')
}
</script>

<template>
  <el-card>
    <template #header>
      <div class='head'>
        <span>区域/部位四级字典：厂区 - 车间 - 装置 - 点位</span>
        <el-button v-if='isSuper' size='small' type='primary' @click='addRoot'>新增厂区</el-button>
      </div>
    </template>
    <el-tree :data='tree' node-key='id' default-expand-all highlight-current :props='treeProps' @node-click='pick'>
      <template #default='{ data }'>
        <span class='node'>
          <el-tag size='small' :type='tagOf(data.level)'>{{ data.level }}</el-tag>
          {{ data.name }}
        </span>
      </template>
    </el-tree>
    <el-divider content-position='left'>选中节点操作</el-divider>
    <template v-if='selected'>
      <div class='muted'>当前节点：{{ selected.level }} / {{ selected.name }}</div>
      <div v-if='isSuper' style='margin-top:12px'>
        <el-button size='small' @click='addChild'>新增下级</el-button>
        <el-button size='small' @click='rename'>重命名</el-button>
        <el-button size='small' type='danger' @click='delNode'>删除</el-button>
      </div>
      <div v-else class='muted' style='margin-top:12px'>只读，增删改仅系统管理员可操作。</div>
    </template>
    <el-empty v-else description='请在上方选择区域节点' />
  </el-card>
</template>

<style scoped>
.head { display: flex; justify-content: space-between; align-items: center; }
.node { display: flex; align-items: center; gap: 6px; }
.muted { color: var(--el-text-color-secondary); font-size: 13px; }
</style>
