<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { ElButton, ElOption, ElSelect, ElTreeSelect, vLoading } from 'element-plus';
import { formatCents } from '@/components/billing/billing-format';
import { PRODUCT_TYPES, SellerFeatureOff, featureName, handleSellerError, isFeatureOff, optionsOf } from '@/components/market-seller';
import { fetchPartnerPriceReference } from '@/service/api/market-partner';

/**
 * 定价助手 ·「同类参考」：同类目、同类型在售商品的价格分布（P25 / P50 / P75 + 分段柱），
 * 只给统计，不显示具体对手商品与店铺（M2 §7.1）。样本太少时后端可能不返回分位数，按「样本不足」显示。
 */
defineOptions({ name: 'PricingReferencePanel' });

const props = defineProps<{ categories: any[] }>();

const q = reactive({ category_id: null as number | null, product_type: 'APP_SYSTEM' });
const loading = ref(false);
const ref_ = ref<Api.MarketPartner.PriceReference | null>(null);
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });

async function load() {
  loading.value = true;
  try {
    const params: Record<string, any> = { product_type: q.product_type };
    if (q.category_id) params.category_id = q.category_id;
    ref_.value = await fetchPartnerPriceReference(params);
    off.value = { off: false };
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) off.value = f;
    else handleSellerError(e, '参考数据加载失败');
  } finally {
    loading.value = false;
  }
}

const maxCount = computed(() => Math.max(1, ...(ref_.value?.buckets ?? []).map((b) => b.count)));
defineExpose({ load });
</script>

<template>
  <SellerFeatureOff v-if="off.off" :feature="featureName(off.feature) || '同类参考'" :not-ready="off.notReady" @retry="load" />
  <div v-else v-loading="loading">
    <div class="ms-toolbar">
      <ElSelect v-model="q.product_type">
        <ElOption v-for="o in optionsOf(PRODUCT_TYPES)" :key="o.value" :label="o.label" :value="o.value" />
      </ElSelect>
      <ElTreeSelect v-model="q.category_id" :data="props.categories" check-strictly clearable filterable placeholder="全部类目" style="width: 220px" />
      <ElButton type="primary" @click="load">查看</ElButton>
    </div>
    <template v-if="ref_">
      <div class="ms-stats">
        <div class="ms-stat"><div class="ms-stat__label">样本数</div><div class="ms-stat__value">{{ ref_.sample_size }}</div></div>
        <div class="ms-stat"><div class="ms-stat__label">P25（便宜的四分之一以下）</div><div class="ms-stat__value">{{ formatCents(ref_.p25_cents) }}</div></div>
        <div class="ms-stat is-good"><div class="ms-stat__label">P50 中位数</div><div class="ms-stat__value">{{ formatCents(ref_.p50_cents) }}</div></div>
        <div class="ms-stat"><div class="ms-stat__label">P75</div><div class="ms-stat__value">{{ formatCents(ref_.p75_cents) }}</div></div>
      </div>
      <div v-if="ref_.buckets?.length" class="rf-bars">
        <div v-for="(b, i) in ref_.buckets" :key="i" class="rf-bar">
          <div class="rf-bar__col">
            <i :style="{ height: `${Math.max(4, Math.round((b.count / maxCount) * 100))}%` }" />
          </div>
          <div class="rf-bar__label">{{ formatCents(b.from_cents) }}</div>
          <div class="ms-sub">{{ b.count }} 件</div>
        </div>
      </div>
      <p class="ms-sub">只统计在售商品的当前标价，不展示具体商品；样本少于 5 件时仅供参考。</p>
    </template>
    <p v-else class="ms-sub">选择类型和类目后查看同类价格分布。</p>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;

.rf-bars {
  display: flex;
  align-items: flex-end;
  gap: 8px;
  height: 200px;
  margin-top: 16px;
  padding: 0 4px;
  overflow-x: auto;
}

.rf-bar {
  display: flex;
  flex: 1;
  flex-direction: column;
  align-items: center;
  min-width: 56px;
  height: 100%;

  &__col {
    display: flex;
    flex: 1;
    align-items: flex-end;
    width: 70%;

    i {
      display: block;
      width: 100%;
      border-radius: 4px 4px 0 0;
      background: linear-gradient(180deg, var(--el-color-primary-light-3), var(--el-color-primary-light-7));
    }
  }

  &__label {
    margin-top: 4px;
    font-size: 11px;
    color: var(--el-text-color-regular);
    white-space: nowrap;
  }
}
</style>
