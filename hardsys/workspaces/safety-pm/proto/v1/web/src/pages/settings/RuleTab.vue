<script setup lang='ts'>
import { ref } from 'vue'
import { ElMessage } from 'element-plus'
import { useHsStore } from '@/hs'

const store = useHsStore()
const isSuper = (store.user as any)?.level === 'super_admin'

const categories = ['人的不安全行为', '物的不安全状态', '环境的不良因素', '管理的缺陷']
const gen = (level: string, days: number[]) => categories.map((c, i) => ({ level, category: c, days: days[i] }))
const rules = ref([...gen('一般', [7, 7, 7, 14]), ...gen('重大', [3, 3, 3, 5])])

function save() {
  ElMessage.success('整改时限规则已保存')
}
</script>

<template>
  <el-card>
    <template #header>
      <div class='head'>
        <span>整改时限规则表（等级 + 分类 → 默认天数）</span>
        <el-button v-if='isSuper' type='primary' @click='save'>保存规则</el-button>
      </div>
    </template>
    <el-table :data='rules' border>
      <el-table-column prop='level' label='隐患等级' width='120' align='center'>
        <template #default='{ row }'>
          <el-tag :type="row.level === '重大' ? 'danger' : 'warning'">{{ row.level }}</el-tag>
        </template>
      </el-table-column>
      <el-table-column prop='category' label='隐患分类' />
      <el-table-column label='默认整改天数' width='200' align='center'>
        <template #default='{ row }'>
          <el-input-number v-model='row.days' :min='1' :max='365' :disabled='!isSuper' size='small' />
        </template>
      </el-table-column>
    </el-table>
    <div class='muted' style='margin-top:12px'>
      说明：隐患受理时按「等级 + 分类」默认带出对应天数，受理人可根据实际情况覆盖。
    </div>
  </el-card>
</template>

<style scoped>
.head { display: flex; justify-content: space-between; align-items: center; }
.muted { color: var(--el-text-color-secondary); font-size: 13px; }
</style>
