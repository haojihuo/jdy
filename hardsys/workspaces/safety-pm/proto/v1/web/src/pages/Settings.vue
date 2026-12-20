<script setup lang='ts'>
import { ref } from 'vue'
import { ElMessage } from 'element-plus'
import { useHsStore } from '@/hs'
import OrgTab from './settings/OrgTab.vue'
import AreaTab from './settings/AreaTab.vue'
import DictTab from './settings/DictTab.vue'
import RuleTab from './settings/RuleTab.vue'
import ReminderTab from './settings/ReminderTab.vue'
import RoleTab from './settings/RoleTab.vue'
import RiskTab from './settings/RiskTab.vue'

const store = useHsStore()
const isSuper = (store.user as any)?.level === 'super_admin'
const activeTab = ref('org')

function goCrud() {
  activeTab.value = 'org'
  ElMessage.info('请在各配置页签内进行新增 / 编辑 / 删除操作')
}
function goRisk() {
  activeTab.value = 'risk'
  ElMessage.success('已切换到风险点清单')
}
</script>

<template>
  <HsPage title='基础设置' description='系统配置中心：组织人员、区域与分类字典、时限与提醒规则、角色权限及风险点清单维护。'>
    <template #actions>
      <el-button v-can="'settings.manage'" type='primary' @click='goCrud'>新增/编辑/删除</el-button>
      <el-button v-can="'risk.manage'" @click='goRisk'>维护风险点</el-button>
    </template>
    <el-alert v-if='!isSuper' type='info' :closable='false' show-icon style='margin-bottom:12px'
      title='当前角色仅可查看配置；增删改仅系统管理员可操作，风险点清单对安全管理员开放。' />
    <el-tabs v-model='activeTab' tab-position='left' class='tabs'>
      <el-tab-pane label='组织与人员' name='org'><OrgTab /></el-tab-pane>
      <el-tab-pane label='区域/部位字典' name='area'><AreaTab /></el-tab-pane>
      <el-tab-pane label='分类/等级字典' name='dict'><DictTab /></el-tab-pane>
      <el-tab-pane label='整改时限规则' name='rule'><RuleTab /></el-tab-pane>
      <el-tab-pane label='提醒与升级规则' name='remind'><ReminderTab /></el-tab-pane>
      <el-tab-pane label='角色权限' name='role'><RoleTab /></el-tab-pane>
      <el-tab-pane label='风险点清单' name='risk'><RiskTab /></el-tab-pane>
    </el-tabs>
  </HsPage>
</template>

<style scoped>
.tabs { min-height: 460px; }
</style>
