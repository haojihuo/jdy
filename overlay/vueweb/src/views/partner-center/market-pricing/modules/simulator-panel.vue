<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import {
  ElButton,
  ElDatePicker,
  ElForm,
  ElFormItem,
  ElInputNumber,
  ElOption,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElSwitch,
  ElTreeSelect,
  vLoading,
} from 'element-plus';
import {
  MoneyInput,
  PRICING_MODES,
  PRODUCT_TYPES,
  PriceCheckPanel,
  handleSellerError,
  optionsOf,
} from '@/components/market-seller';
import { fetchPartnerProduct, validatePartnerPricing } from '@/service/api/market-partner';
import type { CatNode } from './categories';
import { debounce } from '../../market-products/modules/seller-roles';

/**
 * 定价助手 ·「试算器」（M2 §7.1）：选我的商品或「虚拟商品」（类型 + 类目），填定价模式与价格（可加促销），
 * 实时得到允许区间、建议价、服务费拆解、预计到手、决定规则。只试算不落库；真正改价在「商品管理 → 规格与价格」。
 */
defineOptions({ name: 'PricingSimulatorPanel' });

const props = defineProps<{ products: { id: number; title: string }[]; listingRoles?: { id: number; name: string }[]; categories: CatNode[] }>();

const form = reactive({
  mode: 'mine' as 'mine' | 'virtual',
  product_id: null as number | null,
  product_type: 'APP_SYSTEM',
  category_id: null as number | null,
  listing_role_id: null as number | null,
  pricing_mode: 'ONE_TIME',
  price_cents: null as number | null,
  period_months: 12 as number | null,
  promo: false,
  promo_price_cents: null as number | null,
  promo_range: null as [string, string] | null,
});



watch(
  () => form.product_id,
  async (id) => {
    if (!id) return;
    try {
      const p = await fetchPartnerProduct(id);
      const s = p.skus?.[0];
      if (s) {
        form.pricing_mode = s.pricing_mode;
        form.price_cents = s.list_price_cents;
      }
      if (p.listing_role_id) form.listing_role_id = p.listing_role_id;
    } catch {
      // 拿不到商品详情时只用用户手填的价格试算
    }
  },
);

const result = ref<Api.MarketPartner.PricingValidateResp | null>(null);
const loading = ref(false);
const isSub = computed(() => ['SUBSCRIPTION', 'PER_SEAT'].includes(form.pricing_mode));

async function run() {
  if (form.mode === 'mine' && !form.product_id) return;
  const price = form.pricing_mode === 'FREE' ? 0 : form.price_cents;
  if (price === null) return;
  loading.value = true;
  try {
    const body: Api.MarketPartner.PricingValidateReq = {
      product_id: form.mode === 'mine' ? form.product_id : null,
      listing_role_id: form.listing_role_id,
      sku: { pricing_mode: form.pricing_mode, price_cents: price, period_months: isSub.value ? form.period_months : null },
      promo:
        form.promo && form.promo_price_cents && form.promo_range
          ? { price_cents: form.promo_price_cents, from: form.promo_range[0], to: form.promo_range[1] }
          : null,
    };
    if (form.mode === 'virtual') {
      body.product_type = form.product_type;
      body.category_id = form.category_id;
    }
    result.value = await validatePartnerPricing(body);
  } catch (e) {
    handleSellerError(e, '试算失败');
  } finally {
    loading.value = false;
  }
}

const auto = debounce(run, 300);
watch(
  () => [form.mode, form.product_id, form.product_type, form.category_id, form.listing_role_id, form.pricing_mode, form.price_cents, form.period_months, form.promo, form.promo_price_cents, form.promo_range],
  () => auto(),
);
</script>

<template>
  <div class="sim">
    <ElForm label-width="96px" class="sim__form">
      <ElFormItem label="试算对象">
        <ElRadioGroup v-model="form.mode">
          <ElRadioButton value="mine">我的商品</ElRadioButton>
          <ElRadioButton value="virtual">还没上架的商品</ElRadioButton>
        </ElRadioGroup>
      </ElFormItem>
      <ElFormItem v-if="form.mode === 'mine'" label="商品">
        <ElSelect v-model="form.product_id" filterable placeholder="选择商品" style="width: 100%">
          <ElOption v-for="p in props.products" :key="p.id" :label="p.title" :value="p.id" />
        </ElSelect>
      </ElFormItem>
      <template v-else>
        <ElFormItem label="商品类型">
          <ElSelect v-model="form.product_type">
            <ElOption v-for="o in optionsOf(PRODUCT_TYPES)" :key="o.value" :label="o.label" :value="o.value" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="类目">
          <ElTreeSelect v-model="form.category_id" :data="props.categories" check-strictly clearable filterable placeholder="选择类目" style="width: 100%" />
        </ElFormItem>
      </template>
      <ElFormItem v-if="(props.listingRoles?.length ?? 0) > 1" label="上架角色">
        <ElSelect v-model="form.listing_role_id" placeholder="以哪个角色上架" clearable>
          <ElOption v-for="r in props.listingRoles" :key="r.id" :label="r.name" :value="r.id" />
        </ElSelect>
      </ElFormItem>
      <ElFormItem label="定价模式">
        <ElSelect v-model="form.pricing_mode">
          <ElOption v-for="o in optionsOf(PRICING_MODES)" :key="o.value" :label="o.label" :value="o.value" />
        </ElSelect>
      </ElFormItem>
      <ElFormItem v-if="form.pricing_mode !== 'FREE'" label="标价">
        <MoneyInput v-model="form.price_cents" />
      </ElFormItem>
      <ElFormItem v-if="isSub" label="期限（月）">
        <ElInputNumber v-model="form.period_months" :min="1" :max="120" />
      </ElFormItem>
      <ElFormItem label="加促销">
        <ElSwitch v-model="form.promo" />
      </ElFormItem>
      <template v-if="form.promo">
        <ElFormItem label="促销价">
          <MoneyInput v-model="form.promo_price_cents" />
        </ElFormItem>
        <ElFormItem label="促销日期">
          <ElDatePicker v-model="form.promo_range" type="daterange" value-format="YYYY-MM-DD" start-placeholder="开始" end-placeholder="结束" />
        </ElFormItem>
      </template>
      <ElFormItem>
        <ElButton type="primary" :loading="loading" @click="run">试算</ElButton>
      </ElFormItem>
    </ElForm>
    <div v-loading="loading" class="sim__result">
      <PriceCheckPanel v-if="result" :result="result" />
      <p v-else class="ms-sub">填写左侧条件后自动试算：给出允许区间、建议价、平台服务费拆解、预计到手和决定这些数的规则。</p>
    </div>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;

.sim {
  display: grid;
  grid-template-columns: 380px minmax(0, 1fr);
  gap: 20px;

  @media (max-width: 1100px) {
    grid-template-columns: 1fr;
  }

  &__result {
    min-height: 200px;
    padding: 12px 16px;
    border-radius: 10px;
    background: var(--el-fill-color-lighter);
  }
}
</style>
