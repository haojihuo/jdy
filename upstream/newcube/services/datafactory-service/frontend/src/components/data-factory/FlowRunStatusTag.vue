<script setup lang="ts">
import { computed } from 'vue'
import { getRunStatusDisplay } from '../../utils/flowRunStatusDisplay'

const props = defineProps<{
  status: unknown
}>()

const meta = computed(() => getRunStatusDisplay(props.status))
</script>

<template>
  <el-tag class="flow-run-status-tag" :type="meta.type" effect="light" size="small">
    {{ meta.label }}
  </el-tag>
</template>

<style scoped>
.flow-run-status-tag {
  font-weight: 600;
  border: none;
}
</style>
