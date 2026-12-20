<script setup lang='ts'>
import { reactive } from 'vue'
import { ElMessage } from 'element-plus'
import { useHsStore } from '@/hs'

const store = useHsStore()
const isSuper = (store.user as any)?.level === 'super_admin'

const groups = [
  { name: '隐患管理', items: [['hazard.view', '隐患查看'], ['hazard.report', '隐患上报'], ['hazard.accept', '隐患受理'], ['hazard.rectify', '隐患整改'], ['hazard.review', '整改复查'], ['hazard.void', '隐患作废'], ['hazard.export', '台账导出'], ['hazard.delay_apply', '延期申请'], ['hazard.delay_approve', '延期审批'], ['hazard.plan_approve', '方案审批'], ['hazard.supervise', '隐患督办']] },
  { name: '作业票管理', items: [['workticket.view', '作业票查看'], ['workticket.apply', '作业票申请'], ['workticket.approve', '作业票审批']] },
  { name: '风险与系统', items: [['risk.manage', '风险点维护'], ['settings.manage', '基础设置管理'], ['todo.view', '待办查看'], ['dashboard.view', '工作台查看']] },
]
const roles = ['安全管理员', '主要负责人/分管领导', '系统管理员', '整改责任人', '全员上报人']
const rolePerms: Record<string, string[]> = {
  '安全管理员': ['hazard.view', 'hazard.report', 'hazard.accept', 'hazard.rectify', 'hazard.review', 'hazard.void', 'hazard.export', 'hazard.delay_apply', 'hazard.delay_approve', 'hazard.plan_approve', 'hazard.supervise', 'todo.view', 'dashboard.view', 'workticket.view', 'workticket.apply', 'workticket.approve', 'risk.manage', 'settings.manage'],
  '主要负责人/分管领导': ['hazard.view', 'hazard.plan_approve', 'hazard.supervise', 'hazard.delay_approve', 'dashboard.view', 'workticket.view'],
  '系统管理员': ['hazard.view', 'dashboard.view', 'workticket.view', 'settings.manage', 'risk.manage'],
  '整改责任人': ['hazard.view', 'hazard.rectify', 'hazard.delay_apply', 'todo.view'],
  '全员上报人': ['hazard.report', 'hazard.view', 'todo.view'],
}
const matrix = reactive<Record<string, boolean>>({})
roles.forEach(r => rolePerms[r].forEach(p => { matrix[`${r}|${p}`] = true }))

const rows = groups.flatMap(g => g.items.map(([k, n]) => ({ k, n, g: g.name })))
function save() {
  ElMessage.success('角色权限矩阵已保存')
}
</script>

<template>
  <el-card>
    <template #header>
      <div class='head'>
        <span>角色 - 权限点勾选矩阵</span>
        <el-button v-if='isSuper' type='primary' @click='save'>保存矩阵</el-button>
      </div>
    </template>
    <el-table :data='rows' border size='small' max-height='520'>
      <el-table-column prop='g' label='权限分组' width='110' />
      <el-table-column prop='n' label='权限点' width='130' />
      <el-table-column v-for='r in roles' :key='r' :label='r' align='center' min-width='120'>
        <template #default='{ row }'>
          <el-checkbox v-model='matrix[`${r}|${row.k}`]' :disabled='!isSuper' />
        </template>
      </el-table-column>
    </el-table>
    <div class='muted' style='margin-top:12px'>说明：配置的增删改仅系统管理员可操作；风险点清单维护对安全管理员开放。</div>
  </el-card>
</template>

<style scoped>
.head { display: flex; justify-content: space-between; align-items: center; }
.muted { color: var(--el-text-color-secondary); font-size: 13px; }
</style>
