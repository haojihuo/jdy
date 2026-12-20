<script setup lang="ts">
import { ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton, ElDialog, ElSkeleton } from 'element-plus';
import { fetchMarketProduct } from '@/service/api/market';
import { INSTALL_MODE, productKindText } from '@/components/market/market-dict';
import { cardPriceText, minSkuPrice, priceText, pricingModeText, formatDate } from '@/components/market/market-utils';

/** 商品对比（≤ 4 个；M1 §6.2）：逐个拉详情，按价格、计价、表单数、字段数、审批节点、安装方式、售后天数并排看 */
defineOptions({ name: 'MarketCompareDialog' });

const props = defineProps<{ products: Api.Market.ProductCard[] }>();
const visible = defineModel<boolean>({ required: true });

const router = useRouter();
const loading = ref(false);
const details = ref<(Api.Market.ProductDetail | null)[]>([]);

watch(visible, async (v) => {
  if (!v) return;
  loading.value = true;
  details.value = await Promise.all(props.products.map((p) => fetchMarketProduct(p.code).catch(() => null)));
  loading.value = false;
});

function inv(d: Api.Market.ProductDetail | null) {
  return d?.version?.inventory ?? null;
}

function fieldCount(d: Api.Market.ProductDetail | null): number {
  return (inv(d)?.forms ?? []).reduce((s, f) => s + (f.field_count ?? f.fields?.length ?? 0), 0);
}

function nodeCount(d: Api.Market.ProductDetail | null): number {
  return (inv(d)?.forms ?? []).reduce((s, f) => s + (f.flow?.nodes?.length ?? 0), 0);
}

const ROWS: { label: string; get: (d: Api.Market.ProductDetail | null, p: Api.Market.ProductCard) => string }[] = [
  { label: '类型', get: (d, p) => productKindText(d ?? p) },
  { label: '起售价', get: (d, p) => (d ? priceText(minSkuPrice(d.skus)) : cardPriceText(p)) },
  { label: '计价方式', get: (d) => [...new Set((d?.skus ?? []).map((s) => pricingModeText(s.pricing_mode)))].join('、') || '—' },
  { label: '安装方式', get: (d) => (d?.install_mode ? INSTALL_MODE[d.install_mode]?.label ?? d.install_mode : '—') },
  { label: '表单数', get: (d) => String(inv(d)?.forms?.length ?? '—') },
  { label: '字段数', get: (d) => (inv(d) ? String(fieldCount(d)) : '—') },
  { label: '审批节点', get: (d) => (inv(d) ? String(nodeCount(d)) : '—') },
  { label: 'AI 小工具', get: (d) => String(inv(d)?.ai_tools?.length ?? '—') },
  { label: '当前版本', get: (d) => (d?.version ? `${d.version.version}（${formatDate(d.version.released_at ?? '')}）` : '—') },
  { label: '评分', get: (_d, p) => ((p.rating_count ?? 0) >= 3 && p.rating ? `${p.rating.toFixed(1)}（${p.rating_count} 条）` : '评价不足') },
  { label: '售后期', get: (d) => (d?.after_sale_days ? `${d.after_sale_days} 天` : '—') },
];

function open(code: string) {
  visible.value = false;
  router.push({ name: 'app-market_detail' as never, query: { code } });
}
</script>

<template>
  <ElDialog v-model="visible" title="商品对比" width="min(960px, 96vw)" append-to-body>
    <ElSkeleton v-if="loading" :rows="8" animated />
    <div v-else class="mcd">
      <table>
        <thead>
          <tr>
            <th />
            <th v-for="p in products" :key="p.code">
              <b>{{ p.title }}</b>
              <ElButton link type="primary" size="small" @click="open(p.code)">看详情</ElButton>
            </th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="r in ROWS" :key="r.label">
            <td class="mcd__label">{{ r.label }}</td>
            <td v-for="(p, i) in products" :key="p.code">{{ r.get(details[i] ?? null, p) }}</td>
          </tr>
        </tbody>
      </table>
    </div>
  </ElDialog>
</template>

<style scoped lang="scss">
.mcd {
  overflow-x: auto;

  table {
    width: 100%;
    border-collapse: collapse;
    font-size: 13px;
  }

  th,
  td {
    padding: 10px 12px;
    border-bottom: 1px solid var(--el-border-color-extra-light);
    text-align: left;
    vertical-align: top;
  }

  th {
    background: var(--el-fill-color-light);

    b {
      display: block;
      margin-bottom: 2px;
    }
  }

  &__label {
    width: 90px;
    color: var(--el-text-color-secondary);
  }
}
</style>
