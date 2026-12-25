<script setup lang="ts">
import { useTodoPolling, useTodoSummary } from './use-todo-summary';

/** 菜单「待我处理」后面的数字 */
defineOptions({ name: 'MarketTodoBadge' });

const { total } = useTodoSummary();
useTodoPolling();
</script>

<template>
  <span v-if="total > 0" class="todo-badge" :aria-label="`${total} 件待处理`">{{ total > 99 ? '99+' : total }}</span>
</template>

<style scoped>
.todo-badge {
  flex: none;
  min-width: 18px;
  height: 18px;
  margin-left: 8px;
  padding: 0 5px;
  border-radius: 9px;
  background: var(--el-color-danger);
  color: #fff;
  font-size: 12px;
  line-height: 18px;
  text-align: center;
}
</style>
