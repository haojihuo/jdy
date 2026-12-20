<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElButton, ElEmpty, ElSkeleton } from 'element-plus';
import { fetchMarketTopic } from '@/service/api/market';
import MarketProductCard from '@/components/market/market-product-card.vue';
import { handleMarketError } from '@/components/market/use-market-error';

/** 组合专题页（M1 §6.1 专题 / 解决方案：运营编排的一组商品 + 分段说明） */
defineOptions({ name: 'AppMarketTopic' });

const route = useRoute();
const router = useRouter();
const id = computed(() => Number(route.query.id) || 0);
const loading = ref(true);
const topic = ref<Api.Market.Topic | null>(null);

async function load() {
  if (!id.value) {
    loading.value = false;
    return;
  }
  loading.value = true;
  try {
    topic.value = await fetchMarketTopic(id.value);
  } catch (e) {
    topic.value = null;
    handleMarketError(e, '专题加载失败');
  } finally {
    loading.value = false;
  }
}

watch(id, load, { immediate: true });
</script>

<template>
  <div class="mk-page mkt">
    <ElSkeleton v-if="loading" :rows="8" animated />
    <ElEmpty v-else-if="!topic" description="专题不存在或已下线">
      <ElButton @click="router.push({ name: 'app-market_home' as never })">回市场首页</ElButton>
    </ElEmpty>
    <template v-else>
      <section class="mkt__hero" :style="topic.cover ? { backgroundImage: `url(${topic.cover})` } : undefined">
        <h1>{{ topic.title }}</h1>
        <p v-if="topic.subtitle">{{ topic.subtitle }}</p>
      </section>
      <section v-if="topic.body" class="mk-card mkt__body">{{ topic.body }}</section>
      <section v-if="topic.items.length" class="mk-card">
        <div class="mk-grid">
          <MarketProductCard v-for="p in topic.items" :key="p.code" :product="p" />
        </div>
      </section>
      <section v-for="(s, i) in topic.sections ?? []" :key="i" class="mk-card">
        <div class="mk-card__head">
          <h3 class="mk-card__title">{{ s.title }}</h3>
        </div>
        <p v-if="s.body" class="mkt__body mb-12px">{{ s.body }}</p>
        <div class="mk-grid">
          <MarketProductCard v-for="p in s.items" :key="p.code" :product="p" />
        </div>
      </section>
    </template>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mkt {
  &__hero {
    display: flex;
    flex-direction: column;
    justify-content: flex-end;
    min-height: 160px;
    padding: 28px 32px;
    border-radius: 16px;
    color: #fff;
    background: linear-gradient(135deg, #0ea5e9, #6366f1) center / cover no-repeat;
    text-shadow: 0 1px 6px rgba(0, 0, 0, 0.25);

    h1 {
      margin: 0;
      font-size: 26px;
    }

    p {
      margin: 8px 0 0;
      font-size: 14px;
      opacity: 0.92;
    }
  }

  &__body {
    font-size: 14px;
    line-height: 1.8;
    white-space: pre-wrap;
    color: var(--el-text-color-regular);
  }
}
</style>
