<script setup lang="ts">
import { MarketTabShell } from '@/components/market-govern';
import Feedback from '../market-feedback/index.vue';
import Promo from '../market-promo/index.vue';
import Reports from '../market-reports/index.vue';
import Search from '../market-search/index.vue';
import Slots from '../market-slots/index.vue';

/** 平台管理 · 市场运营（契约 product/61 §12.1） */
defineOptions({ name: 'PlatformManageMarketOperation' });

const pages = { slots: Slots, promo: Promo, search: Search, feedback: Feedback, reports: Reports };
</script>

<template>
  <MarketTabShell menu-key="platform-manage_market-operation" :pages="pages" />
</template>
