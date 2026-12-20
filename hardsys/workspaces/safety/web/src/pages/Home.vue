<script setup lang="ts">
/** 示例首页（业务可改 / 覆盖）：展示身份与权限，确认链路通。 */
import { useHsStore } from '@/hs';

const store = useHsStore();
</script>

<template>
  <HsPage :title="store.systemName || '首页'" description="base-kit 示例页：当前身份与权限点">
    <el-descriptions :column="2" border>
      <el-descriptions-item label="姓名">{{ store.user?.name }}</el-descriptions-item>
      <el-descriptions-item label="等级">{{ store.user?.level }}</el-descriptions-item>
      <el-descriptions-item label="部门">{{ store.user?.dept_ids.join(', ') || '—' }}</el-descriptions-item>
      <el-descriptions-item label="用户 ID">{{ store.user?.user_id }}</el-descriptions-item>
    </el-descriptions>
    <h4 style="margin: 18px 0 8px">权限点</h4>
    <el-tag v-for="(scope, key) in store.permissions" :key="key" style="margin: 0 8px 8px 0">{{ key }} · {{ scope }}</el-tag>
    <span v-if="Object.keys(store.permissions).length === 0" class="hs-muted">没有任何权限点</span>
  </HsPage>
</template>
