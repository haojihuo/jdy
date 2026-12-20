<script setup lang="ts">
import { ref } from 'vue';
import HazardTable from './HazardTable.vue';
import HazardDetail from './HazardDetail.vue';

const table = ref<InstanceType<typeof HazardTable> | null>(null);
const openId = ref<number | null>(null);
</script>

<template>
  <HsPage title="复查" description="已提交整改、等待复查的隐患">
    <HazardTable ref="table" endpoint="api/hazards/pending-review" :show-status-filter="false" :show-overdue="false" action-text="复查" @open="(id) => (openId = id)" />
    <HazardDetail :id="openId" @close="openId = null" @changed="table?.reload()" />
  </HsPage>
</template>
