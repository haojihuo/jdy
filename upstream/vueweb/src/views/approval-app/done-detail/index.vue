<script setup lang="ts">
import ReadonlyDetail from '../components/readonly-detail.vue';

defineOptions({ name: 'ApprovalAppDoneDetail' });
</script>

<template>
  <ReadonlyDetail page-title="我的已办" list-path="/approval-app/done" mode="done" />
</template>
