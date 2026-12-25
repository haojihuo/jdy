<script setup lang="ts">
import { MarketTabShell } from '@/components/market-govern';
import Applications from '../market-applications/index.vue';
import Supervision from '../market-supervision/index.vue';
import ReviewList from './modules/review-list.vue';

/** 平台管理 · 上架审核（契约 product/61 §12.1）：商品审核、上架资格、伙伴监管 */
defineOptions({ name: 'PlatformManageMarketReviews' });

const pages = { reviews: ReviewList, access: Applications, partners: Supervision };
</script>

<template>
  <MarketTabShell menu-key="platform-manage_market-reviews" :pages="pages" />
</template>
