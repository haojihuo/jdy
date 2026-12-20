<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ElButton, ElInputNumber, ElSkeleton, ElTable, ElTableColumn } from 'element-plus';
import {
  billingErrorText,
  centsNumber,
  editionRank,
  formatDate,
  formatQty,
  meterMeta,
} from '@/components/billing/billing-format';
import { usePlanCenter } from './context';

/**
 * 资源包：当前版本 ≥ 基础版才能买（契约 §4）；有效期跟主套餐剩余期，算力点包例外是 12 个月；
 * 按月计量的包是「总量」，不按月清零，先到期的先用。下面列出当前生效的包。
 */
defineOptions({ name: 'PlanCenterPacksTab' });

const route = useRoute();
const { overview, catalog, loadCatalog, openCheckout, goTab } = usePlanCenter();

const loading = ref(false);
const error = ref('');
const qty = reactive<Record<string, number>>({});

onMounted(async () => {
  loading.value = true;
  try {
    const c = await loadCatalog();
    (c?.packs ?? []).forEach((p) => {
      qty[p.code] = qty[p.code] ?? 1;
    });
  } catch (e) {
    error.value = billingErrorText(e, '资源包目录加载失败');
  } finally {
    loading.value = false;
  }
});

const current = computed(() => String(overview.value?.edition ?? 'FREE'));
const exempt = computed(() => current.value === 'INTERNAL' || Boolean(overview.value?.exempt));
const eligible = computed(() => !exempt.value && editionRank(current.value) >= editionRank('BASIC'));
const focusMeter = computed(() => String(route.query.meter ?? ''));

const packs = computed(() => {
  const list = [...(catalog.value?.packs ?? [])];
  // 从「额度不足」跳过来时，把对应计量项的包排到前面
  if (focusMeter.value) list.sort((a, b) => Number(b.meter === focusMeter.value) - Number(a.meter === focusMeter.value));
  return list;
});

const active = computed(() => overview.value?.packs ?? []);

function validityText(p: Api.Billing.CatalogPack) {
  if (p.validity) return p.validity;
  return p.meter === 'ai_points' ? '购买起 12 个月有效' : '与当前套餐同时到期';
}

function contentText(p: Api.Billing.CatalogPack) {
  const m = meterMeta(p.meter, catalog.value?.meters?.[p.meter]);
  return `${m.name} +${formatQty(p.meter, p.qty, m.unit)}`;
}

function buy(p: Api.Billing.CatalogPack) {
  openCheckout({ quote: { type: 'PACK', sku_code: p.code, qty: qty[p.code] || 1 } });
}
</script>

<template>
  <div class="pk">
    <div v-if="!eligible" class="pk-gate">
      <template v-if="exempt">当前企业不受额度限制，无需购买资源包。</template>
      <template v-else>
        资源包需要基础版及以上才能购买。
        <ElButton link type="primary" @click="goTab('plans')">去升级套餐</ElButton>
      </template>
    </div>

    <ElSkeleton v-if="loading && !catalog" :rows="4" animated />
    <div v-else-if="error && !catalog" class="pk-empty">{{ error }}</div>
    <div v-else class="pk-grid">
      <article v-for="p in packs" :key="p.code" class="pk-card" :class="{ 'is-focus': focusMeter && p.meter === focusMeter }">
        <h3>{{ p.name }}</h3>
        <div class="pk-card__content">{{ contentText(p) }}</div>
        <div class="pk-card__validity">{{ validityText(p) }}</div>
        <p v-if="p.description" class="pk-card__desc">{{ p.description }}</p>
        <div class="pk-card__foot">
          <div class="pk-card__price"><em>¥</em>{{ centsNumber(p.price_cents).replace(/\.00$/, '') }}</div>
          <ElInputNumber v-model="qty[p.code]" :min="1" :max="99" size="small" :disabled="!eligible" controls-position="right" style="width: 86px" />
        </div>
        <ElButton type="primary" :disabled="!eligible" class="pk-card__btn" @click="buy(p)">购买</ElButton>
      </article>
      <div v-if="!packs.length" class="pk-empty">暂无可购买的资源包</div>
    </div>

    <section class="pk-active">
      <div class="pk-active__head">
        <h3>生效中的资源包</h3>
        <p>按月计量的资源包不按月清零，先到期的先用</p>
      </div>
      <ElTable :data="active" empty-text="暂无生效中的资源包" size="default">
        <ElTableColumn label="资源包" min-width="160">
          <template #default="{ row }">{{ row.name || row.code }}</template>
        </ElTableColumn>
        <ElTableColumn label="内容" min-width="150">
          <template #default="{ row }">{{ meterMeta(row.meter).name }} +{{ formatQty(row.meter, row.qty) }}</template>
        </ElTableColumn>
        <ElTableColumn label="剩余" min-width="120">
          <template #default="{ row }">{{ row.remaining === null || row.remaining === undefined ? '—' : formatQty(row.meter, row.remaining) }}</template>
        </ElTableColumn>
        <ElTableColumn label="购买时间" width="130">
          <template #default="{ row }">{{ formatDate(row.created_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="到期" width="130">
          <template #default="{ row }">{{ formatDate(row.expires_at) }}</template>
        </ElTableColumn>
      </ElTable>
    </section>
  </div>
</template>

<style scoped lang="scss">
@use './pc.scss' as *;

.pk {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.pk-gate {
  padding: 10px 16px;
  border-radius: 12px;
  background: var(--el-color-warning-light-9);
  color: var(--el-color-warning-dark-2);
  font-size: 13px;
}

.pk-empty {
  @include pc-empty;
}

.pk-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(230px, 1fr));
  gap: 16px;
}

.pk-card {
  @include pc-card;

  display: flex;
  flex-direction: column;
  padding: 18px 18px 16px;

  &.is-focus {
    border-color: var(--el-color-primary);
    box-shadow: 0 0 0 3px var(--el-color-primary-light-8);
  }

  h3 {
    margin: 0;
    font-size: 15px;
    font-weight: 600;
  }

  &__content {
    margin-top: 8px;
    font-size: 18px;
    font-weight: 700;
    color: var(--el-color-primary);
  }

  &__validity {
    margin-top: 4px;
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }

  &__desc {
    margin: 8px 0 0;
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }

  &__foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-top: auto;
    padding-top: 14px;
  }

  &__price {
    font-size: 22px;
    font-weight: 700;

    em {
      margin-right: 2px;
      font-size: 13px;
      font-style: normal;
    }
  }

  &__btn {
    margin-top: 12px;
  }
}

.pk-active {
  @include pc-card;

  padding: 18px 22px;

  &__head {
    @include pc-section-head;
  }
}
</style>
