<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElButton, ElDatePicker, ElProgress, ElTable, ElTableColumn, ElTag, vLoading } from 'element-plus';
import { formatCents } from '@/components/billing/billing-format';
import { SellerFeatureOff, featureName, handleSellerError, isFeatureOff } from '@/components/market-seller';
import { fetchPartnerHotTerms, fetchPartnerMarketStats } from '@/service/api/market-partner';
import { pctText } from './seller-roles';

/**
 * 商品管理 ·「数据」：每件商品的曝光、详情访问、下单、转化、安装成功率（M2 §6.1 商品侧指标），
 * 外加平台给的「需求热词」（买家搜了没找到的词），帮伙伴找选题。只用表格与进度条，不引图表库。
 */
defineOptions({ name: 'MarketStatsPanel' });

const range = ref<[string, string] | null>(null);
const loading = ref(false);
const data = ref<Record<string, any>>({});
const terms = ref<{ term: string; count: number; [k: string]: any }[]>([]);
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });

async function load() {
  loading.value = true;
  try {
    const params: Record<string, any> = { scope: 'products' };
    if (range.value) [params.from, params.to] = range.value;
    data.value = (await fetchPartnerMarketStats(params)) ?? {};
    off.value = { off: false };
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) off.value = f;
    else handleSellerError(e, '数据加载失败');
  } finally {
    loading.value = false;
  }
  fetchPartnerHotTerms({ limit: 20 })
    .then((t) => {
      terms.value = t;
    })
    .catch(() => {
      terms.value = [];
    });
}

onMounted(load);

const rows = computed<Record<string, any>[]>(() => (Array.isArray(data.value.items) ? data.value.items : []));
const totals = computed(() => {
  const t = (data.value.totals ?? {}) as Record<string, any>;
  const sum = (k: string) => rows.value.reduce((s, r) => s + Number(r[k] ?? 0), 0);
  return {
    impressions: t.impressions ?? sum('impressions'),
    views: t.detail_views ?? sum('detail_views'),
    orders: t.orders ?? sum('orders'),
    gmv: t.gmv_cents ?? sum('gmv_cents'),
  };
});
const maxTerm = computed(() => Math.max(1, ...terms.value.map((t) => Number(t.count) || 0)));

function rate(v: unknown): number {
  const n = Number(v);
  if (!Number.isFinite(n)) return 0;
  return Math.min(100, Math.round((n <= 1 ? n * 100 : n) * 10) / 10);
}
</script>

<template>
  <SellerFeatureOff v-if="off.off" :feature="featureName(off.feature) || '商品数据'" :not-ready="off.notReady" @retry="load" />
  <div v-else v-loading="loading">
    <div class="ms-toolbar">
      <ElDatePicker v-model="range" type="daterange" value-format="YYYY-MM-DD" start-placeholder="开始" end-placeholder="结束" @change="load" />
      <span class="ms-sub">默认近 30 天；数据每天凌晨更新。</span>
      <span class="ms-toolbar__grow" />
      <ElButton @click="load">刷新</ElButton>
    </div>
    <div class="ms-stats">
      <div class="ms-stat"><div class="ms-stat__label">曝光</div><div class="ms-stat__value">{{ totals.impressions }}</div></div>
      <div class="ms-stat"><div class="ms-stat__label">详情访问</div><div class="ms-stat__value">{{ totals.views }}</div></div>
      <div class="ms-stat"><div class="ms-stat__label">成交单数</div><div class="ms-stat__value">{{ totals.orders }}</div></div>
      <div class="ms-stat is-good"><div class="ms-stat__label">成交额</div><div class="ms-stat__value">{{ formatCents(totals.gmv) }}</div></div>
    </div>

    <div class="ms-section-title">分商品</div>
    <ElTable :data="rows" size="small" empty-text="暂无数据">
      <ElTableColumn label="商品" prop="title" min-width="180" />
      <ElTableColumn label="曝光" prop="impressions" width="90" align="right" />
      <ElTableColumn label="访问" prop="detail_views" width="90" align="right" />
      <ElTableColumn label="成交" prop="orders" width="80" align="right" />
      <ElTableColumn label="转化率" width="160">
        <template #default="{ row }"><ElProgress :percentage="rate(row.conversion)" :stroke-width="8" :format="() => pctText(row.conversion)" /></template>
      </ElTableColumn>
      <ElTableColumn label="安装成功率" width="170">
        <template #default="{ row }">
          <ElProgress
            :percentage="rate(row.install_success_rate)"
            :stroke-width="8"
            :status="rate(row.install_success_rate) < 90 ? 'exception' : 'success'"
            :format="() => pctText(row.install_success_rate)"
          />
        </template>
      </ElTableColumn>
      <ElTableColumn label="质量退款率" width="110" align="right">
        <template #default="{ row }">{{ pctText(row.refund_rate) }}</template>
      </ElTableColumn>
    </ElTable>

    <div class="ms-section-title">需求热词 <span class="ms-sub">买家搜索后没找到满意结果的词，可作为新作品的方向</span></div>
    <div v-if="terms.length" class="st-terms">
      <div v-for="t in terms" :key="t.term" class="st-term">
        <span class="st-term__name">{{ t.term }}</span>
        <div class="st-term__bar"><i :style="{ width: `${Math.round((Number(t.count) / maxTerm) * 100)}%` }" /></div>
        <ElTag size="small" type="info">{{ t.count }}</ElTag>
      </div>
    </div>
    <p v-else class="ms-sub">暂无</p>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;

.st-terms {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
  gap: 8px 20px;
}

.st-term {
  display: flex;
  align-items: center;
  gap: 8px;

  &__name {
    width: 96px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__bar {
    flex: 1;
    height: 8px;
    border-radius: 4px;
    background: var(--el-fill-color);

    i {
      display: block;
      height: 100%;
      border-radius: 4px;
      background: var(--el-color-primary-light-3);
    }
  }
}
</style>
