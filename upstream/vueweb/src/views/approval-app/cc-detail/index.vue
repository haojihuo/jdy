<script setup lang="ts">
import ReadonlyDetail from '../components/readonly-detail.vue';

defineOptions({ name: 'ApprovalAppCcDetail' });
</script>

<template>
  <ReadonlyDetail page-title="抄送我的" list-path="/approval-app/cc" mode="cc" />
</template>
