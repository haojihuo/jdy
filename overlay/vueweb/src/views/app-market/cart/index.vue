<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElAlert, ElButton, ElCheckbox, ElEmpty, ElInputNumber, ElMessage, ElSkeleton, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { fetchMarketCart, removeMarketCartItem, updateMarketCartItem } from '@/service/api/market';
import MarketPurchaseRequestDialog from '@/components/market/market-purchase-request-dialog.vue';
import { priceText, stashCheckout } from '@/components/market/market-utils';
import { useMarketFeatures } from '@/components/market/market-features';
import { handleMarketError } from '@/components/market/use-market-error';

/**
 * 采购清单（M1 §3.1，开关 cart）：每人一张，先攒再一起下单；勾选的进确认订单（POST cart/checkout）。
 * 每件能不能买、现在多少钱由服务端逐件给；买不了的写明原因、不能勾，不影响其他件。券和满减在确认订单里算。
 */
defineOptions({ name: 'AppMarketCart' });

const router = useRouter();
const features = useMarketFeatures();

const loading = ref(true);
const cart = ref<Api.Market.Cart | null>(null);
const prOpen = ref(false);

async function load() {
  loading.value = true;
  try {
    cart.value = await fetchMarketCart();
  } catch (e) {
    handleMarketError(e, '采购清单加载失败');
  } finally {
    loading.value = false;
  }
}

onMounted(() => {
  features.load();
  load();
});

const items = computed(() => cart.value?.items ?? []);
const selected = computed(() => items.value.filter((i) => i.selected && i.buyable));
const sum = computed(() => selected.value.reduce((s, i) => s + (i.pay_cents ?? 0), 0));
const allSelected = computed(() => items.value.some((i) => i.buyable) && items.value.filter((i) => i.buyable).every((i) => i.selected));

async function update(i: Api.Market.CartItem, body: { qty?: number; selected?: boolean }) {
  try {
    cart.value = await updateMarketCartItem(i.id, body);
  } catch (e) {
    handleMarketError(e, '更新失败');
  }
}

async function remove(i: Api.Market.CartItem) {
  try {
    cart.value = await removeMarketCartItem(i.id);
    ElMessage.success('已移除');
  } catch (e) {
    handleMarketError(e, '移除失败');
  }
}

async function toggleAll(v: boolean) {
  for (const i of items.value.filter((x) => x.buyable && x.selected !== v)) {
    // eslint-disable-next-line no-await-in-loop
    await update(i, { selected: v });
  }
}

function checkout() {
  if (!selected.value.length) {
    ElMessage.warning('先勾选要下单的商品');
    return;
  }
  const k = stashCheckout({ from: 'cart' });
  router.push({ name: 'app-market_checkout' as never, query: { k } });
}

const prItems = computed<Api.Market.CheckoutItem[]>(() => selected.value.map((i) => ({ sku_id: i.sku_id, qty: i.qty, bundle_options: i.bundle_options ?? null })));
</script>

<template>
  <div class="mk-page">
    <div class="mk-head">
      <div>
        <h2>采购清单</h2>
        <p>先把想买的放进来，再一起下单；优惠券和满减在确认订单里算，价格以那里为准。</p>
      </div>
    </div>

    <section class="mk-card">
      <ElSkeleton v-if="loading" :rows="5" animated />
      <ElEmpty v-else-if="!items.length" description="清单是空的，在商品详情点「加入采购清单」">
        <ElButton type="primary" @click="router.push({ name: 'app-market_home' as never })">去市场看看</ElButton>
      </ElEmpty>
      <template v-else>
        <ElTable :data="items" row-key="id" size="small">
          <ElTableColumn width="48">
            <template #header>
              <ElCheckbox :model-value="allSelected" @change="(v) => toggleAll(Boolean(v))" />
            </template>
            <template #default="{ row }">
              <ElCheckbox :model-value="row.selected && row.buyable" :disabled="!row.buyable" @change="(v) => update(row, { selected: Boolean(v) })" />
            </template>
          </ElTableColumn>
          <ElTableColumn label="商品" min-width="260">
            <template #default="{ row }">
              <a class="mkcart__title" @click="router.push({ name: 'app-market_detail' as never, query: { code: row.product_code } })">{{ row.title }}</a>
              <span v-if="row.sku_name" class="mk-muted ml-6px">{{ row.sku_name }}</span>
              <div v-if="!row.buyable" class="mkcart__reason">
                <ElTag size="small" type="warning" effect="plain">现在买不了</ElTag>
                {{ row.reason || '商品已下架' }}
              </div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="价格" width="130" align="right">
            <template #default="{ row }">
              <template v-if="row.buyable">
                <b>{{ priceText(row.pay_cents) }}</b>
                <div v-if="(row.list_cents ?? 0) > (row.pay_cents ?? 0)" class="mk-muted mkcart__was">{{ priceText(row.list_cents) }}</div>
              </template>
              <span v-else class="mk-muted">—</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="数量" width="160">
            <template #default="{ row }">
              <ElInputNumber :model-value="row.qty" :min="row.min_qty ?? 1" :max="row.max_qty ?? 9999" size="small" :disabled="(row.max_qty ?? 9999) <= (row.min_qty ?? 1)" @change="(v) => v && update(row, { qty: Number(v) })" />
            </template>
          </ElTableColumn>
          <ElTableColumn label="" width="80" align="right">
            <template #default="{ row }">
              <ElButton link size="small" @click="remove(row)">移除</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
        <ElAlert v-if="features.finance.value === false" type="info" :closable="false" show-icon class="mt-12px" title="你没有财务权限：可以把勾选的商品一起提交采购申请" />
        <div class="mkcart__foot">
          <span class="mk-muted">已选 {{ selected.length }} 项，合计</span>
          <b>{{ priceText(sum, '¥0.00') }}</b>
          <ElButton v-if="features.finance.value === false" type="primary" :disabled="!selected.length" @click="prOpen = true">申请采购</ElButton>
          <ElButton v-else type="primary" :disabled="!selected.length" @click="checkout">去下单</ElButton>
        </div>
      </template>
    </section>

    <MarketPurchaseRequestDialog v-model="prOpen" :items="prItems" :title="`采购清单 ${selected.length} 项`" />
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mkcart {
  &__title {
    color: var(--el-color-primary);
    cursor: pointer;
  }

  &__reason {
    margin-top: 4px;
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }

  &__was {
    font-size: 12px;
    text-decoration: line-through;
  }

  &__foot {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 12px;
    margin-top: 16px;
  }
}
</style>
