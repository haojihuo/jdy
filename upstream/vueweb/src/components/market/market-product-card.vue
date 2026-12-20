<script setup lang="ts">
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { ElCheckbox, ElRate, ElTag } from 'element-plus';
import { productKindText, productTypeMeta } from './market-dict';
import { cardPriceText } from './market-utils';

/**
 * 商品卡片（首页、搜索、专题、推荐共用；MF2 只读复用）。
 * 字段命中显示「含字段：隐患等级（在『隐患登记』）」；付费推广位必须标「推广」（契约 §0.2）；
 * 星级 ≥ 3 条评价才显示（M1 §5.7）；同类安装 < 5 家时隐藏「N 家在用」（M1 §6.4 冷启动）。
 */
defineOptions({ name: 'MarketProductCard' });

const props = withDefaults(
  defineProps<{
    product: Api.Market.ProductCard;
    /** 显示「加入对比」勾选框 */
    comparable?: boolean;
    compared?: boolean;
    compact?: boolean;
  }>(),
  { comparable: false, compared: false, compact: false },
);

const emit = defineEmits<{ compare: [checked: boolean] }>();

const router = useRouter();

const typeMeta = computed(() => productTypeMeta(props.product.product_type));
const kindText = computed(() => productKindText(props.product));
const price = computed(() => cardPriceText(props.product));
const isFree = computed(() => price.value === '免费');
const initial = computed(() => (props.product.title || '应').slice(0, 1));
const showRating = computed(() => (props.product.rating_count ?? 0) >= 3 && typeof props.product.rating === 'number');
const showInstalls = computed(() => (props.product.install_count ?? 0) >= 5);
const owner = computed(() => {
  if (props.product.self_run || !props.product.owner_partner_id) return '平台官方';
  return props.product.partner_name || '服务商';
});

function open() {
  router.push({ name: 'app-market_detail' as never, query: { code: props.product.code } });
}
</script>

<template>
  <article class="mpc" :class="{ 'is-compact': compact }" role="link" tabindex="0" @click="open" @keydown.enter="open">
    <div class="mpc__top">
      <div class="mpc__icon" :class="`is-${typeMeta.tone}`">
        <img v-if="product.icon" :src="product.icon" alt="" />
        <span v-else>{{ initial }}</span>
      </div>
      <div class="mpc__titles">
        <h4 class="mpc__title" :title="product.title">{{ product.title }}</h4>
        <p class="mpc__owner">{{ owner }}</p>
      </div>
      <ElTag v-if="product.promoted" size="small" type="warning" effect="plain" class="mpc__promo">推广</ElTag>
    </div>

    <p v-if="!compact" class="mpc__sub">{{ product.subtitle || '暂无简介' }}</p>

    <div v-if="product.hits?.length" class="mpc__hits">
      <span v-for="(h, i) in product.hits.slice(0, 3)" :key="i" class="mpc__hit">
        含字段：{{ h.term }}<template v-if="h.where">（在『{{ h.where }}』）</template>
      </span>
    </div>

    <div class="mpc__tags">
      <ElTag size="small" :type="typeMeta.tone" effect="light" disable-transitions>{{ kindText }}</ElTag>
      <ElTag v-if="product.installable === true" size="small" type="success" effect="plain" disable-transitions>可直接安装</ElTag>
      <ElTag v-if="product.owned" size="small" type="info" effect="plain" disable-transitions>已拥有</ElTag>
      <ElTag v-for="t in (product.tags ?? []).slice(0, 2)" :key="t" size="small" type="info" effect="plain" disable-transitions>{{ t }}</ElTag>
    </div>

    <div class="mpc__foot">
      <span class="mpc__price" :class="{ 'is-free': isFree }">{{ price }}</span>
      <span v-if="product.original_price_cents && !isFree" class="mpc__strike">¥{{ (product.original_price_cents / 100).toFixed(2) }}</span>
      <span class="mpc__spacer" />
      <span v-if="showRating" class="mpc__rate"><ElRate :model-value="product.rating ?? 0" disabled size="small" /></span>
      <span v-else-if="showInstalls" class="mpc__meta">{{ product.install_count }} 家在用</span>
    </div>

    <div v-if="comparable" class="mpc__compare" @click.stop>
      <ElCheckbox :model-value="compared" size="small" @change="(v) => emit('compare', Boolean(v))">加入对比</ElCheckbox>
    </div>
  </article>
</template>

<style scoped lang="scss">
.mpc {
  position: relative;
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 16px;
  border-radius: 12px;
  border: 1px solid var(--el-border-color-lighter);
  background: var(--el-bg-color);
  cursor: pointer;
  transition:
    box-shadow 0.2s,
    transform 0.2s,
    border-color 0.2s;

  &:hover,
  &:focus-visible {
    border-color: var(--el-color-primary-light-5);
    box-shadow: 0 8px 22px rgba(47, 107, 255, 0.1);
    transform: translateY(-2px);
    outline: none;
  }

  &__top {
    display: flex;
    align-items: center;
    gap: 10px;
  }

  &__icon {
    flex: none;
    display: grid;
    place-items: center;
    width: 44px;
    height: 44px;
    overflow: hidden;
    border-radius: 12px;
    font-size: 18px;
    font-weight: 700;
    color: #fff;
    background: linear-gradient(135deg, #4f6bff, #8b5cf6);

    &.is-success {
      background: linear-gradient(135deg, #22c55e, #14b8a6);
    }

    &.is-warning {
      background: linear-gradient(135deg, #f59e0b, #f97316);
    }

    &.is-danger {
      background: linear-gradient(135deg, #ef4444, #ec4899);
    }

    &.is-info {
      background: linear-gradient(135deg, #64748b, #94a3b8);
    }

    img {
      width: 100%;
      height: 100%;
      object-fit: cover;
    }
  }

  &__titles {
    min-width: 0;
    flex: 1;
  }

  &__title {
    margin: 0;
    overflow: hidden;
    font-size: 15px;
    font-weight: 600;
    color: var(--el-text-color-primary);
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__owner {
    margin: 2px 0 0;
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }

  &__promo {
    flex: none;
  }

  &__sub {
    display: -webkit-box;
    min-height: 38px;
    margin: 0;
    overflow: hidden;
    font-size: 13px;
    line-height: 19px;
    color: var(--el-text-color-regular);
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
  }

  &__hits {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
  }

  &__hit {
    padding: 1px 8px;
    border-radius: 10px;
    font-size: 12px;
    color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
  }

  &__tags {
    display: flex;
    flex-wrap: wrap;
    gap: 4px;
  }

  &__foot {
    display: flex;
    align-items: baseline;
    gap: 6px;
    margin-top: auto;
  }

  &__price {
    font-size: 16px;
    font-weight: 700;
    color: var(--el-color-danger);

    &.is-free {
      color: var(--el-color-success);
    }
  }

  &__strike {
    font-size: 12px;
    color: var(--el-text-color-placeholder);
    text-decoration: line-through;
  }

  &__spacer {
    flex: 1;
  }

  &__meta {
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }

  &__rate :deep(.el-rate) {
    height: 16px;
  }

  &__compare {
    padding-top: 6px;
    border-top: 1px dashed var(--el-border-color-lighter);
  }

  &.is-compact {
    padding: 12px;
    gap: 8px;

    .mpc__icon {
      width: 36px;
      height: 36px;
      font-size: 15px;
    }
  }
}
</style>
