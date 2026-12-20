<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton, ElEmpty, ElInput, ElMessage, ElSkeleton, ElTabPane, ElTabs, ElTag } from 'element-plus';
import { createNotifySub, deleteNotifySub, fetchNotifySubs } from '@/service/api/market';
import MarketProductCard from '@/components/market/market-product-card.vue';
import { formatDate } from '@/components/market/market-utils';
import { handleMarketError } from '@/components/market/use-market-error';

/**
 * 收藏与关注（M1 §6.15）：收藏的商品（降价 / 新版本提醒）、关注的服务商（上新提醒）、关键词到货通知。
 * 三者都由 MB notify-me 承载（kind = PRODUCT_FAVORITE / PARTNER_FOLLOW / KEYWORD）。
 */
defineOptions({ name: 'AppMarketFavorites' });

const router = useRouter();
const tab = ref<Api.Market.NotifyKind>('PRODUCT_FAVORITE');
const loading = ref(false);
const items = ref<Api.Market.NotifySub[]>([]);
const word = ref('');

async function load() {
  loading.value = true;
  try {
    items.value = (await fetchNotifySubs(tab.value)).items;
  } catch (e) {
    items.value = [];
    handleMarketError(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

onMounted(load);
watch(tab, load);

async function remove(s: Api.Market.NotifySub) {
  try {
    await deleteNotifySub(s.id);
    items.value = items.value.filter((x) => x.id !== s.id);
    ElMessage.success(tab.value === 'PRODUCT_FAVORITE' ? '已取消收藏' : tab.value === 'PARTNER_FOLLOW' ? '已取消关注' : '已取消订阅');
  } catch (e) {
    handleMarketError(e, '操作失败');
  }
}

async function addWord() {
  const w = word.value.trim();
  if (!w) return;
  try {
    await createNotifySub('KEYWORD', w);
    word.value = '';
    load();
  } catch (e) {
    handleMarketError(e, '订阅失败');
  }
}

function openPartner(s: Api.Market.NotifySub) {
  router.push({ name: 'service-provider_profile' as never, query: { id: s.target } });
}

function searchWord(s: Api.Market.NotifySub) {
  router.push({ name: 'app-market_search' as never, query: { q: s.target } });
}
</script>

<template>
  <div class="mk-page">
    <div class="mk-head">
      <div>
        <h2>收藏与关注</h2>
        <p>收藏的商品降价或出新版本、关注的服务商上新、订阅的关键词有新应用，都会发站内信给你。</p>
      </div>
    </div>

    <section class="mk-card">
      <ElTabs v-model="tab">
        <ElTabPane name="PRODUCT_FAVORITE" label="收藏的商品" />
        <ElTabPane name="PARTNER_FOLLOW" label="关注的服务商" />
        <ElTabPane name="KEYWORD" label="到货通知" />
      </ElTabs>

      <div v-if="tab === 'KEYWORD'" class="mk-toolbar">
        <ElInput v-model="word" placeholder="输入关键词，比如「设备点检」" maxlength="40" class="w-260px" @keyup.enter="addWord" />
        <ElButton type="primary" @click="addWord">订阅</ElButton>
      </div>

      <ElSkeleton v-if="loading" :rows="4" animated />
      <ElEmpty v-else-if="!items.length" :description="tab === 'PRODUCT_FAVORITE' ? '还没有收藏的商品' : tab === 'PARTNER_FOLLOW' ? '还没有关注服务商' : '还没有订阅关键词'">
        <ElButton v-if="tab !== 'KEYWORD'" @click="router.push({ name: tab === 'PARTNER_FOLLOW' ? 'service-provider_directory' : 'app-market_home' } as never)">去逛逛</ElButton>
      </ElEmpty>

      <div v-else-if="tab === 'PRODUCT_FAVORITE'" class="mk-grid">
        <div v-for="s in items" :key="s.id" class="mkf__fav">
          <MarketProductCard v-if="s.product" :product="s.product" />
          <div v-else class="mkf__gone">
            <b>{{ s.title ?? s.target }}</b>
            <span class="mk-muted">商品已下架</span>
          </div>
          <ElButton link size="small" class="mkf__remove" @click="remove(s)">取消收藏</ElButton>
        </div>
      </div>

      <ul v-else class="mkf__list">
        <li v-for="s in items" :key="s.id">
          <template v-if="tab === 'PARTNER_FOLLOW'">
            <a @click="openPartner(s)">{{ s.title ?? `服务商 ${s.target}` }}</a>
          </template>
          <template v-else>
            <a @click="searchWord(s)">「{{ s.target }}」</a>
            <ElTag v-if="s.hit_count" size="small" type="success" effect="plain">已有 {{ s.hit_count }} 个新应用</ElTag>
          </template>
          <span class="mk-muted">{{ formatDate(s.created_at) }}</span>
          <span class="flex-1" />
          <ElButton link size="small" @click="remove(s)">{{ tab === 'PARTNER_FOLLOW' ? '取消关注' : '取消订阅' }}</ElButton>
        </li>
      </ul>
    </section>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mkf {
  &__fav {
    position: relative;
  }

  &__remove {
    position: absolute;
    right: 10px;
    bottom: 8px;
  }

  &__gone {
    display: flex;
    flex-direction: column;
    gap: 4px;
    padding: 16px;
    border-radius: 12px;
    border: 1px dashed var(--el-border-color);
  }

  &__list {
    margin: 0;
    padding: 0;
    list-style: none;

    li {
      display: flex;
      align-items: center;
      gap: 10px;
      padding: 10px 0;
      border-bottom: 1px solid var(--el-border-color-extra-light);
      font-size: 13px;
    }

    a {
      color: var(--el-color-primary);
      cursor: pointer;
    }
  }
}
</style>
