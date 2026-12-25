<script setup lang="ts">
import { MarketTabShell } from '@/components/market-govern';
import Bundles from '../market-bundles/index.vue';
import ProductBoard from './modules/product-board.vue';

/** 平台管理 · 商品管理（契约 product/61 §12）：商品、组合商品 */
defineOptions({ name: 'PlatformManageMarketProducts' });

const pages = { products: ProductBoard, bundles: Bundles };
</script>

<template>
  <MarketTabShell menu-key="platform-manage_market-products" desc="平台自营商品确认后直接生效；合作伙伴的商品要由另一位平台人员批准。" :pages="pages" />
</template>
