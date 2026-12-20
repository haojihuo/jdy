<script setup lang="ts">
import { useRoute, useRouter } from 'vue-router';

const route = useRoute();
const router = useRouter();
</script>

<template>
  <el-result icon="error" title="没有权限" :sub-title="route.query.need ? `需要权限：${route.query.need}` : '请联系企业管理员开通'">
    <template #extra>
      <el-button type="primary" @click="router.replace('/')">返回首页</el-button>
    </template>
  </el-result>
</template>
