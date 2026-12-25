<script setup lang="ts">
import { computed } from 'vue';
import { ElButton } from 'element-plus';
import { MarketTabShell } from '@/components/market-govern';
import { grantedMenuKeys } from '@/components/market-govern/market-nav-state';
import AfterSales from '../market-after-sales/index.vue';
import Orders from '../market-orders/index.vue';
import Quotes from '../market-quotes/index.vue';

/** 平台管理 · 交易与售后（契约 product/61 §12.1）：订单与授权、售后与赔付、询价报价 */
defineOptions({ name: 'PlatformManageMarketTrade' });

const pages = { orders: Orders, 'after-sales': AfterSales, quotes: Quotes };
/** 伙伴结算在「财务与结算」里，有权限的人给个入口 */
const canSettle = computed(() => grantedMenuKeys.value.has('platform-manage_billing-settlements'));
</script>

<template>
  <MarketTabShell menu-key="platform-manage_market-trade" :pages="pages">
    <template v-if="canSettle" #extra>
      <ElButton link type="primary" @click="$router.push('/platform-manage/billing-settlements')">去伙伴结算 →</ElButton>
    </template>
  </MarketTabShell>
</template>
