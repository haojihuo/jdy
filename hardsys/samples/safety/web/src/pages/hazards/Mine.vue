<script setup lang="ts">
import { ref } from 'vue';
import HazardTable from './HazardTable.vue';
import HazardDetail from './HazardDetail.vue';

const table = ref<InstanceType<typeof HazardTable> | null>(null);
const openId = ref<number | null>(null);
</script>

<template>
  <HsPage title="我的整改" description="指派给我、或我部门内待整改 / 被退回的隐患，按期限排序">
    <HazardTable ref="table" endpoint="api/hazards/mine" :show-status-filter="false" action-text="整改" @open="(id) => (openId = id)" />
    <HazardDetail :id="openId" @close="openId = null" @changed="table?.reload()" />
  </HsPage>
</template>
