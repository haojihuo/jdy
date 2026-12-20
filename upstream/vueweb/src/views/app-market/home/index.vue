<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton, ElCarousel, ElCarouselItem, ElEmpty, ElIcon, ElInput, ElMessage, ElSkeleton } from 'element-plus';
import { ArrowRight, Search } from '@element-plus/icons-vue';
import { claimCoupon, fetchAvailableCoupons, fetchMarketHome } from '@/service/api/market';
import MarketProductCard from '@/components/market/market-product-card.vue';
import { primeMarketFeatures, useMarketFeatures } from '@/components/market/market-features';
import { handleMarketError } from '@/components/market/use-market-error';
import { formatDate, couponThresholdText, couponValueText } from '@/components/market/market-utils';
import ZeroPaths from '../modules/zero-paths.vue';

/**
 * 市场首页（M1 §6.1）：搜索框 → 运营坑位 → 为你推荐 → 类目宫格 → 专题 → 热门 / 新上架 / 免费好用 → 精选组合 → 优质服务商 →
 * 底部「找不到？」三条路。数据全部来自 MB GET /market/home（一次拿齐）；领券条只在优惠券开关开时出现。
 */
defineOptions({ name: 'AppMarketHome' });

const router = useRouter();
const features = useMarketFeatures();

const loading = ref(true);
const failed = ref('');
const home = ref<Api.Market.HomeData | null>(null);
const keyword = ref('');
const coupons = ref<Api.Market.CouponCampaign[]>([]);

const HOT_WORDS = ['进销存', '隐患排查', '设备点检', '合同台账', '考勤', '巡检'];

async function load() {
  loading.value = true;
  failed.value = '';
  try {
    home.value = await fetchMarketHome();
    primeMarketFeatures(home.value);
    if (features.on('coupon')) {
      fetchAvailableCoupons()
        .then((list) => {
          coupons.value = list.slice(0, 4);
        })
        .catch(() => undefined);
    }
  } catch (e) {
    failed.value = '市场首页暂时打不开，可以先用搜索找应用';
    handleMarketError(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

onMounted(load);

function search(q = keyword.value) {
  router.push({ name: 'app-market_search' as never, query: q.trim() ? { q: q.trim() } : {} });
}

function openCategory(c: Api.Market.Category) {
  router.push({ name: 'app-market_search' as never, query: { cat: String(c.id) } });
}

function openTopic(t: Api.Market.TopicBrief) {
  router.push({ name: 'app-market_topic' as never, query: { id: String(t.id) } });
}

function openBanner(b: NonNullable<Api.Market.HomeData['banners']>[number]) {
  if (!b.link) return;
  if (/^https?:\/\//.test(b.link)) {
    window.open(b.link, '_blank', 'noopener');
    return;
  }
  router.push(b.link).catch(() => undefined);
}

function openPartner(sid: number) {
  router.push({ name: 'service-provider_profile' as never, query: { id: String(sid) } });
}

async function claim(c: Api.Market.CouponCampaign) {
  try {
    await claimCoupon(c.id);
    c.claimed += 1;
    ElMessage.success('已领取，下单时可用');
  } catch (e) {
    handleMarketError(e, '领取失败');
  }
}

const sections = computed(() => (home.value?.sections ?? []).filter((s) => s.items.length));
</script>

<template>
  <div class="mk-page mkh">
    <!-- 搜索横幅 -->
    <section class="mkh__hero">
      <div class="mkh__hero-text">
        <h1>应用市场</h1>
        <p>现成的系统、表单模板和 AI 小工具，买完一键装进你的企业；按字段名也能搜，比如「隐患等级」</p>
      </div>
      <div class="mkh__search">
        <ElInput v-model="keyword" size="large" clearable placeholder="搜应用、模板、字段名…" @keyup.enter="search()">
          <template #prefix>
            <ElIcon><Search /></ElIcon>
          </template>
          <template #append>
            <ElButton type="primary" @click="search()">搜索</ElButton>
          </template>
        </ElInput>
        <div class="mkh__hot">
          <span>大家在搜：</span>
          <button v-for="w in HOT_WORDS" :key="w" type="button" @click="search(w)">{{ w }}</button>
        </div>
      </div>
    </section>

    <ElSkeleton v-if="loading" :rows="8" animated />
    <ElEmpty v-else-if="failed && !home" :description="failed">
      <ElButton type="primary" @click="load">重试</ElButton>
    </ElEmpty>

    <template v-else-if="home">
      <!-- 运营坑位 -->
      <ElCarousel v-if="home.banners?.length" height="160px" :interval="5000" indicator-position="outside" class="mkh__banners">
        <ElCarouselItem v-for="b in home.banners.slice(0, 5)" :key="b.id">
          <div
            class="mkh__banner"
            :style="b.image ? { backgroundImage: `url(${b.image})` } : undefined"
            role="link"
            tabindex="0"
            @click="openBanner(b)"
          >
            <div class="mkh__banner-text">
              <b>{{ b.title }}</b>
              <span v-if="b.subtitle">{{ b.subtitle }}</span>
            </div>
          </div>
        </ElCarouselItem>
      </ElCarousel>

      <!-- 领券 -->
      <section v-if="coupons.length" class="mk-card mkh__coupons">
        <div class="mk-card__head">
          <h3 class="mk-card__title">领券中心</h3>
        </div>
        <div class="mkh__coupon-list">
          <div v-for="c in coupons" :key="c.id" class="mkh__coupon">
            <div>
              <b>{{ c.name }}</b>
              <small>{{ couponValueText(c.rules) }} · {{ couponThresholdText(c.rules) }}</small>
              <small v-if="c.rules?.valid_days">领取后 {{ c.rules.valid_days }} 天内有效</small>
              <small v-else-if="c.ends_at">{{ formatDate(c.ends_at) }} 前有效</small>
            </div>
            <ElButton size="small" type="danger" plain :disabled="c.claimable === false || c.claimed >= (c.limit ?? 1)" @click="claim(c)">{{ c.claimed >= (c.limit ?? 1) ? '已领取' : c.claimable === false ? '已领完' : '领取' }}</ElButton>
          </div>
        </div>
      </section>

      <!-- 为你推荐 -->
      <section v-if="home.recommend?.length" class="mk-card">
        <div class="mk-card__head">
          <h3 class="mk-card__title">为你推荐</h3>
          <span class="mk-card__sub">按你的行业、套餐和已装系统挑的</span>
        </div>
        <div class="mk-grid">
          <MarketProductCard v-for="p in home.recommend.slice(0, 8)" :key="p.code" :product="p" />
        </div>
      </section>

      <!-- 类目宫格 -->
      <section v-if="home.categories?.length" class="mk-card">
        <div class="mk-card__head">
          <h3 class="mk-card__title">按业务找</h3>
          <ElButton link type="primary" @click="search('')">全部分类 <ElIcon><ArrowRight /></ElIcon></ElButton>
        </div>
        <div class="mkh__cats">
          <button v-for="c in home.categories" :key="c.id" type="button" class="mkh__cat" @click="openCategory(c)">
            <span class="mkh__cat-icon">
              <img v-if="c.icon" :src="c.icon" alt="" />
              <template v-else>{{ c.name.slice(0, 1) }}</template>
            </span>
            <span>{{ c.name }}</span>
            <small v-if="c.product_count">{{ c.product_count }}</small>
          </button>
        </div>
      </section>

      <!-- 专题 -->
      <section v-if="home.topics?.length" class="mkh__topics">
        <div
          v-for="t in home.topics.slice(0, 4)"
          :key="t.id"
          class="mkh__topic"
          :style="t.cover ? { backgroundImage: `url(${t.cover})` } : undefined"
          role="link"
          tabindex="0"
          @click="openTopic(t)"
        >
          <b>{{ t.title }}</b>
          <span>{{ t.subtitle }}</span>
        </div>
      </section>

      <!-- 热门 / 新上架 / 免费好用 -->
      <section v-for="s in sections" :key="s.key" class="mk-card">
        <div class="mk-card__head">
          <h3 class="mk-card__title">{{ s.title }}</h3>
        </div>
        <div class="mk-grid">
          <MarketProductCard v-for="p in s.items.slice(0, 8)" :key="p.code" :product="p" />
        </div>
      </section>

      <!-- 精选组合 -->
      <section v-if="home.bundles?.length" class="mk-card mkh__bundles">
        <div class="mk-card__head">
          <h3 class="mk-card__title">精选组合与解决方案</h3>
          <span class="mk-card__sub">一次买齐，比单买省；已买过的子项按分摊价抵扣</span>
        </div>
        <div class="mk-grid">
          <MarketProductCard v-for="p in home.bundles.slice(0, 6)" :key="p.code" :product="p" />
        </div>
      </section>

      <!-- 优质服务商 -->
      <section v-if="home.partners?.length" class="mk-card">
        <div class="mk-card__head">
          <h3 class="mk-card__title">优质服务商</h3>
          <ElButton link type="primary" @click="router.push({ name: 'service-provider_directory' as never })">
            服务商名录 <ElIcon><ArrowRight /></ElIcon>
          </ElButton>
        </div>
        <div class="mkh__partners">
          <button v-for="p in home.partners.slice(0, 6)" :key="p.subject_id" type="button" class="mkh__partner" @click="openPartner(p.subject_id)">
            <span class="mkh__partner-logo">
              <img v-if="p.logo" :src="p.logo" alt="" />
              <template v-else>{{ p.name.slice(0, 1) }}</template>
            </span>
            <span class="mkh__partner-name">{{ p.name }}</span>
            <small>{{ (p.tags ?? []).slice(0, 2).join(' · ') || `在售 ${p.products_count ?? 0} 个作品` }}</small>
          </button>
        </div>
      </section>

      <ElEmpty
        v-if="!home.recommend?.length && !sections.length && !home.categories?.length && !home.bundles?.length"
        description="市场正在上新，先搜搜看，或者让 AI 帮你生成"
      />
    </template>

    <!-- 找不到？ -->
    <section class="mk-card mkh__zero">
      <div class="mk-card__head">
        <h3 class="mk-card__title">没找到合适的？</h3>
      </div>
      <ZeroPaths :keyword="keyword" />
    </section>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mkh {
  &__hero {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 20px;
    padding: 28px 32px;
    border-radius: 16px;
    background:
      radial-gradient(circle at 85% 20%, rgba(139, 92, 246, 0.18), transparent 45%),
      linear-gradient(135deg, #eef2ff 0%, #f5f3ff 55%, #fdf4ff 100%);
  }

  &__hero-text {
    min-width: 260px;
    flex: 1;

    h1 {
      margin: 0;
      font-size: 26px;
      font-weight: 700;
      background: linear-gradient(90deg, #3b5bfd, #8b5cf6);
      background-clip: text;
      -webkit-background-clip: text;
      color: transparent;
    }

    p {
      margin: 8px 0 0;
      font-size: 13px;
      color: var(--el-text-color-regular);
    }
  }

  &__search {
    width: min(560px, 100%);
  }

  &__hot {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
    margin-top: 10px;
    font-size: 12px;
    color: var(--el-text-color-secondary);

    button {
      padding: 2px 10px;
      border: none;
      border-radius: 12px;
      font-size: 12px;
      color: var(--el-text-color-regular);
      background: rgba(255, 255, 255, 0.8);
      cursor: pointer;

      &:hover {
        color: var(--el-color-primary);
      }
    }
  }

  &__banners {
    border-radius: 12px;
    overflow: hidden;
  }

  &__banner {
    display: flex;
    align-items: flex-end;
    height: 100%;
    padding: 20px 28px;
    border-radius: 12px;
    background: linear-gradient(120deg, #3b5bfd, #8b5cf6) center / cover no-repeat;
    cursor: pointer;
  }

  &__banner-text {
    display: flex;
    flex-direction: column;
    gap: 4px;
    color: #fff;
    text-shadow: 0 1px 6px rgba(0, 0, 0, 0.25);

    b {
      font-size: 20px;
    }

    span {
      font-size: 13px;
      opacity: 0.9;
    }
  }

  &__coupon-list {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
    gap: 10px;
  }

  &__coupon {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 10px 14px;
    border-radius: 10px;
    border: 1px dashed var(--el-color-danger-light-5);
    background: var(--el-color-danger-light-9);

    div {
      display: flex;
      flex-direction: column;
    }

    b {
      font-size: 14px;
      color: var(--el-color-danger);
    }

    small {
      font-size: 12px;
      color: var(--el-text-color-secondary);
    }
  }

  &__cats {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(112px, 1fr));
    gap: 10px;
  }

  &__cat {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 6px;
    padding: 14px 8px;
    border: 1px solid var(--el-border-color-extra-light);
    border-radius: 10px;
    background: var(--el-bg-color);
    font-size: 13px;
    color: var(--el-text-color-primary);
    cursor: pointer;
    transition: all 0.2s;

    small {
      font-size: 11px;
      color: var(--el-text-color-placeholder);
    }

    &:hover {
      border-color: var(--el-color-primary-light-5);
      color: var(--el-color-primary);
    }
  }

  &__cat-icon {
    display: grid;
    place-items: center;
    width: 36px;
    height: 36px;
    overflow: hidden;
    border-radius: 10px;
    font-weight: 700;
    color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);

    img {
      width: 100%;
      height: 100%;
      object-fit: cover;
    }
  }

  &__topics {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
    gap: 14px;
  }

  &__topic {
    display: flex;
    flex-direction: column;
    justify-content: flex-end;
    gap: 4px;
    min-height: 120px;
    padding: 16px 18px;
    border-radius: 12px;
    color: #fff;
    background: linear-gradient(135deg, #0ea5e9, #6366f1) center / cover no-repeat;
    cursor: pointer;
    text-shadow: 0 1px 6px rgba(0, 0, 0, 0.25);

    b {
      font-size: 16px;
    }

    span {
      font-size: 12px;
      opacity: 0.92;
    }

    &:nth-child(2) {
      background-image: linear-gradient(135deg, #f59e0b, #ef4444);
    }

    &:nth-child(3) {
      background-image: linear-gradient(135deg, #10b981, #0ea5e9);
    }

    &:nth-child(4) {
      background-image: linear-gradient(135deg, #8b5cf6, #ec4899);
    }
  }

  &__partners {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(160px, 1fr));
    gap: 10px;
  }

  &__partner {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 6px;
    padding: 14px 10px;
    border: 1px solid var(--el-border-color-extra-light);
    border-radius: 10px;
    background: var(--el-bg-color);
    cursor: pointer;

    small {
      font-size: 12px;
      color: var(--el-text-color-secondary);
    }

    &:hover {
      border-color: var(--el-color-primary-light-5);
    }
  }

  &__partner-logo {
    display: grid;
    place-items: center;
    width: 42px;
    height: 42px;
    overflow: hidden;
    border-radius: 50%;
    font-weight: 700;
    color: #fff;
    background: linear-gradient(135deg, #22c55e, #0ea5e9);

    img {
      width: 100%;
      height: 100%;
      object-fit: cover;
    }
  }

  &__partner-name {
    font-size: 13px;
    font-weight: 600;
    color: var(--el-text-color-primary);
  }
}
</style>
