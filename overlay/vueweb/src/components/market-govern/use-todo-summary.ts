import { computed, ref } from 'vue';
import { useDocumentVisibility, useIntervalFn } from '@vueuse/core';
import { fetchTodoSummary } from '@/service/api/market-govern';
import type { TodoSummary } from '@/service/api/market-govern';
import { todoTotal } from './govern-dict';

/** 「待我处理」的数字。菜单角标和页面共用一份；读不到就不显示数字，不打扰人 */
const summary = ref<TodoSummary | null>(null);
let running: Promise<void> | null = null;

export function refreshTodoSummary(): Promise<void> {
  running ??= fetchTodoSummary()
    .then((s) => {
      summary.value = s ?? null;
    })
    .catch(() => {
      summary.value = null;
    })
    .finally(() => {
      running = null;
    });
  return running;
}

export function useTodoSummary() {
  return { summary, total: computed(() => todoTotal(summary.value as Record<string, unknown> | null)), refresh: refreshTodoSummary };
}

/** 只在角标组件里调用一次：打开时读一次，之后页面看得见的时候每 2 分钟读一次 */
export function useTodoPolling() {
  const visible = useDocumentVisibility();
  refreshTodoSummary();
  useIntervalFn(() => {
    if (visible.value === 'visible') refreshTodoSummary();
  }, 120_000);
}
