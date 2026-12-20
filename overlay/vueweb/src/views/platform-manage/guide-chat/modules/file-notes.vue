<script setup lang="ts">
import type { FileNote } from './guide-files';

/** 附件没读到、没读完、还在读：一条一句，能重新读的给按钮 */
defineProps<{ notes: FileNote[] }>();
const emit = defineEmits<{ retry: [id: number] }>();
</script>

<template>
  <ul v-if="notes.length" class="notes">
    <li v-for="n in notes" :key="n.key" :class="`is-${n.tone}`">
      {{ n.text }}
      <button v-if="n.retry !== null" type="button" @click="emit('retry', n.retry)">重新读</button>
    </li>
  </ul>
</template>

<style scoped lang="scss">
.notes {
  display: grid;
  gap: 2px;
  margin: 0;
  padding: 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.7;
  list-style: none;
  overflow-wrap: anywhere;

  .is-warning {
    color: var(--el-color-warning-dark-2);
  }

  button {
    padding: 0;
    border: 0;
    background: none;
    color: var(--el-color-primary);
    font: inherit;
    cursor: pointer;
  }
}
</style>
