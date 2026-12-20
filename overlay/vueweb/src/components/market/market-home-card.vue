<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton } from 'element-plus';
import { fetchMarketRecommend } from '@/service/api/market';
import MarketProductCard from './market-product-card.vue';

/**
 * 工作台「推荐应用」卡片（M1 §8.1、契约 §8；由 79-market-fe.mjs 插到首页）。
 * 两组推荐：「你的系统还缺什么」（已装系统的增强件，scene=my_systems）优先，没有再用「为你推荐」（scene=home）。
 * 市场没开 / 接口出错 / 没有推荐时整张卡不渲染。
 */
defineOptions({ name: 'MarketHomeCard' });

const router = useRouter();
const items = ref<Api.Market.ProductCard[]>([]);
const title = ref('推荐应用');

onMounted(async () => {
  try {
    const more = await fetchMarketRecommend('my_systems', { limit: 4 });
    if (more.length) {
      items.value = more;
      title.value = '你的系统还缺什么';
      return;
    }
    items.value = await fetchMarketRecommend('home', { limit: 4 });
  } catch {
    items.value = [];
  }
});

function more() {
  router.push({ name: 'app-market_home' as never }).catch(() => undefined);
}
</script>

<template>
  <section v-if="items.length" class="mhc">
    <header class="mhc__head">
      <div>
        <h3>{{ title }}</h3>
        <p>应用市场里的现成系统、模板和 AI 小工具，买完一键装进你的企业</p>
      </div>
      <ElButton link type="primary" @click="more">去应用市场 →</ElButton>
    </header>
    <div class="mhc__grid">
      <MarketProductCard v-for="p in items" :key="p.code" :product="p" compact />
    </div>
  </section>
</template>

<style scoped lang="scss">
.mhc {
  padding: 18px 20px;
  border-radius: 12px;
  border: 1px solid var(--el-border-color-lighter);
  background: linear-gradient(180deg, #f7f8ff 0%, var(--el-bg-color) 60%);

  &__head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 12px;

    h3 {
      margin: 0;
      font-size: 16px;
      font-weight: 600;
    }

    p {
      margin: 4px 0 0;
      font-size: 12px;
      color: var(--el-text-color-secondary);
    }
  }

  &__grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
    gap: 12px;
  }
}
</style>
