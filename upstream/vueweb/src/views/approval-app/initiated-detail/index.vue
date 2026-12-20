<script setup lang="ts">
import ReadonlyDetail from '../components/readonly-detail.vue';

defineOptions({ name: 'ApprovalAppInitiatedDetail' });
</script>

<template>
  <ReadonlyDetail page-title="我发起的" list-path="/approval-app/initiated" mode="initiated" />
</template>
