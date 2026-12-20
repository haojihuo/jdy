<script setup lang='ts'>
import { ref } from 'vue'
import { ElMessage } from 'element-plus'
import { useHsStore } from '@/hs'
import { ask, confirmBox } from './util'

const store = useHsStore()
const isSuper = (store.user as any)?.level === 'super_admin'

const remindDays = ref(3)
const escalations = ref([
  '超期第1天：提醒整改责任人',
  '超期第3天：升级至部门负责人',
  '超期第7天：升级至主要负责人/分管领导',
  '超期第15天：升级至系统管理员并全厂通报',
])

async function addE() {
  const res = await ask('新增升级规则', '如：超期第30天：启动问责流程')
  if (!res) return
  escalations.value.push(res.value.trim())
  ElMessage.success('已新增')
}
async function editE(i: number) {
  const res = await ask('编辑升级规则', '请输入规则内容', escalations.value[i])
  if (!res) return
  escalations.value[i] = res.value.trim()
  ElMessage.success('已保存')
}
async function delE(i: number) {
  if (!(await confirmBox('确认删除该升级规则？'))) return
  escalations.value.splice(i, 1)
  ElMessage.success('已删除')
}
function save() {
  ElMessage.success('提醒与升级规则已保存')
}
</script>

<template>
  <el-row :gutter='16'>
    <el-col :span='10'>
      <el-card header='到期提醒'>
        <div class='row-line'>
          <span>到期前</span>
          <el-input-number v-model='remindDays' :min='1' :max='30' :disabled='!isSuper' />
          <span>天开始提醒整改责任人</span>
        </div>
        <div class='muted' style='margin-top:12px'>提醒同时抄送所属部门负责人。</div>
      </el-card>
    </el-col>
    <el-col :span='14'>
      <el-card>
        <template #header>
          <div class='head'>
            <span>超期升级层级</span>
            <el-button v-if='isSuper' size='small' @click='addE'>新增</el-button>
          </div>
        </template>
        <div v-for='(e, i) in escalations' :key='e + i' class='esc-row'>
          <span>{{ e }}</span>
          <span v-if='isSuper'>
            <el-button link type='primary' @click='editE(i)'>编辑</el-button>
            <el-button link type='danger' @click='delE(i)'>删除</el-button>
          </span>
        </div>
        <el-button v-if='isSuper' type='primary' style='margin-top:16px' @click='save'>保存规则</el-button>
      </el-card>
    </el-col>
  </el-row>
</template>

<style scoped>
.row-line { display: flex; align-items: center; gap: 12px; }
.esc-row { display: flex; justify-content: space-between; align-items: center; padding: 8px 0; border-bottom: 1px solid var(--el-border-color-lighter); }
.head { display: flex; justify-content: space-between; align-items: center; }
.muted { color: var(--el-text-color-secondary); font-size: 13px; }
</style>
