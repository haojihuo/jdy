<script setup lang="ts">
import { MarketTabShell } from '@/components/market-govern';
import Categories from '../market-categories/index.vue';
import Installs from '../market-installs/index.vue';
import Marketplace from '../market-marketplace/index.vue';
import PriceRules from '../market-price-rules/index.vue';

/** 平台管理 · 市场设置（契约 product/61 §12.1） */
defineOptions({ name: 'PlatformManageMarketSettings' });

const pages = { categories: Categories, 'price-rules': PriceRules, marketplace: Marketplace, installs: Installs };
</script>

<template>
  <MarketTabShell menu-key="platform-manage_market-settings" :pages="pages" />
</template>
