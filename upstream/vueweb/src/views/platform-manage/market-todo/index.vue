<script setup lang="ts">
import { computed } from 'vue';
import { MarketTabShell, useTodoSummary } from '@/components/market-govern';
import AppealList from './modules/appeal-list.vue';
import MineList from './modules/mine-list.vue';
import PendingList from './modules/pending-list.vue';
import RequestHistory from './modules/request-history.vue';

/** 平台管理 · 待我处理（契约 product/61 §12）：各处的审批都到这里来 */
defineOptions({ name: 'PlatformManageMarketTodo' });

const { summary } = useTodoSummary();
const counts = computed(() => {
  const s = summary.value;
  const n = (v: unknown) => Math.max(0, Number(v) || 0);
  return { pending: n(s?.product_requests) + n(s?.other_dual) + n(s?.due_deletes), appeals: n(s?.appeals) };
});

const pages = { pending: PendingList, mine: MineList, done: RequestHistory, appeals: AppealList };
</script>

<template>
  <MarketTabShell menu-key="platform-manage_market-todo" desc="自己发起的要由另一位平台人员来批，自己不能批自己的。" :pages="pages" :counts="counts" />
</template>
