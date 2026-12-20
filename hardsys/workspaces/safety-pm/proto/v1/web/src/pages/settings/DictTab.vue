<script setup lang='ts'>
import { ref, computed, reactive } from 'vue'
import { ElMessage } from 'element-plus'
import { useHsStore } from '@/hs'
import { ask, confirmBox } from './util'

const store = useHsStore()
const isSuper = (store.user as any)?.level === 'super_admin'

const mode = ref('人机环管')
const dicts = reactive<Record<string, string[]>>({
  人机环管: ['人的不安全行为', '物的不安全状态', '环境的不良因素', '管理的缺陷'],
  事故类别: ['物体打击', '高处坠落', '机械伤害', '触电', '火灾爆炸', '中毒窒息', '其他伤害'],
})
const items = computed(() => dicts[mode.value])

async function add() {
  const res = await ask('新增分类', `新增「${mode.value}」分类项，请输入名称`)
  if (!res) return
  dicts[mode.value].push(res.value.trim())
  ElMessage.success('已新增')
}
async function rename(name: string) {
  const res = await ask('编辑分类', '请输入新的分类名称', name)
  if (!res) return
  const list = dicts[mode.value]
  list[list.indexOf(name)] = res.value.trim()
  ElMessage.success('已保存')
}
async function del(name: string) {
  if (!(await confirmBox(`确认删除分类「${name}」？`))) return
  dicts[mode.value].splice(dicts[mode.value].indexOf(name), 1)
  ElMessage.success('已删除')
}
</script>

<template>
  <el-card>
    <template #header>
      <div class='head'>
        <span>分类字典（两套口径可切换）</span>
        <el-button v-if='isSuper' type='primary' size='small' @click='add'>新增分类</el-button>
      </div>
    </template>
    <el-radio-group v-model='mode' style='margin-bottom:12px'>
      <el-radio-button value='人机环管'>人机环管四分类</el-radio-button>
      <el-radio-button value='事故类别'>事故类别口径</el-radio-button>
    </el-radio-group>
    <el-table :data='items' border size='small'>
      <el-table-column label='分类名称'>
        <template #default='{ row }'>{{ row }}</template>
      </el-table-column>
      <el-table-column label='操作' width='140' align='center'>
        <template #default='{ row }'>
          <template v-if='isSuper'>
            <el-button link type='primary' @click='rename(row)'>编辑</el-button>
            <el-button link type='danger' @click='del(row)'>删除</el-button>
          </template>
          <span v-else class='muted'>只读</span>
        </template>
      </el-table-column>
    </el-table>
    <el-divider content-position='left'>风险等级（固定口径）</el-divider>
    <el-tag style='margin-right:8px'>一般</el-tag>
    <el-tag type='danger'>重大</el-tag>
    <div class='muted' style='margin-top:8px'>等级口径固定为「一般 / 重大」，不可增删改。</div>
  </el-card>
</template>

<style scoped>
.head { display: flex; justify-content: space-between; align-items: center; }
.muted { color: var(--el-text-color-secondary); font-size: 13px; }
</style>
