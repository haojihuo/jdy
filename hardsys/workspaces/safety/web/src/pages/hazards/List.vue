<script setup lang="ts">
import { ref } from 'vue';
import HazardTable from './HazardTable.vue';
import HazardDetail from './HazardDetail.vue';
import ReportDialog from './ReportDialog.vue';

const table = ref<InstanceType<typeof HazardTable> | null>(null);
const openId = ref<number | null>(null);
const reporting = ref(false);
</script>

<template>
  <HsPage title="隐患台账" description="按你的数据范围展示：员工看本部门，管理员看全企业">
    <template #actions>
      <el-button v-can="'hazard.report'" type="primary" @click="reporting = true"><IconPlus style="width: 1em; margin-right: 4px" />上报隐患</el-button>
    </template>
    <HazardTable ref="table" endpoint="api/hazards" @open="(id) => (openId = id)" />
    <HazardDetail :id="openId" @close="openId = null" @changed="table?.reload()" />
    <ReportDialog v-model="reporting" @created="table?.reload()" />
  </HsPage>
</template>
