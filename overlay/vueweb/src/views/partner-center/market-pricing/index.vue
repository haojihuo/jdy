<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElMessage,
  ElMessageBox,
  ElProgress,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
  vLoading,
} from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import { PRICING_MODES, SellerFeatureOff, featureName, handleSellerError, isFeatureOff, labelOf } from '@/components/market-seller';
import {
  applySuggestedPrice,
  fetchPartnerChangeQuota,
  fetchPartnerMarketOverview,
  fetchPartnerNeedsAdjust,
  fetchPartnerProducts,
} from '@/service/api/market-partner';
import { leftText, sellerAbility } from '../market-products/modules/seller-roles';
import { loadCategoryTree } from './modules/categories';
import type { CatNode } from './modules/categories';
import PolicyPanel from './modules/policy-panel.vue';
import ReferencePanel from './modules/reference-panel.vue';
import SimulatorPanel from './modules/simulator-panel.vue';

/**
 * 合作伙伴中心 ·「定价助手」（契约 §8 partner-center_market-pricing；M2 §4、§7.1）。
 *
 * 标签页：我的规则 / 试算器 / 价格待调整 / 改价额度 / 同类参考。
 * 定价规则引擎在 MB（8 层作用域 + 营销活动层，锁字段只能收紧）；本页只读规则、调 pricing/validate 试算，
 * 唯一的写操作是「一键按建议价调整」（越界商品），它同样经服务端校验与改价频次限制。
 * 用词照 M2 §5.1：说「预计到手」「平台服务费」，不说「收入」「可提现」。
 */
defineOptions({ name: 'PartnerCenterMarketPricing' });

const router = useRouter();

const tab = ref('policy');
const overview = ref<Api.MarketPartner.Overview>({});
const ability = computed(() => sellerAbility(overview.value.team_roles));
const products = ref<{ id: number; title: string }[]>([]);
const categories = ref<CatNode[]>([]);
const refPanel = ref<InstanceType<typeof ReferencePanel> | null>(null);

async function loadBase() {
  fetchPartnerMarketOverview()
    .then((o) => {
      overview.value = o ?? {};
    })
    .catch(() => {
      overview.value = {};
    });
  fetchPartnerProducts({ per_page: 100 })
    .then((r) => {
      products.value = r.items.filter((p) => p.product_type !== 'BUNDLE').map((p) => ({ id: p.id, title: p.title }));
    })
    .catch(() => {
      products.value = [];
    });
  categories.value = await loadCategoryTree();
}

// ---------------- 价格待调整 ----------------

const adjLoading = ref(false);
const adjRows = ref<Record<string, any>[]>([]);
const adjOff = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });
const applying = ref<string | null>(null);

async function loadAdjust() {
  adjLoading.value = true;
  try {
    adjRows.value = await fetchPartnerNeedsAdjust();
    adjOff.value = { off: false };
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) adjOff.value = f;
    else handleSellerError(e, '加载失败');
  } finally {
    adjLoading.value = false;
  }
}

function rangeText(r: Record<string, any>) {
  const v = r.allowed_range_cents ?? r.price_range_cents ?? r.allowed?.price_range_cents;
  return Array.isArray(v) && v.length >= 2 ? `${formatCents(v[0])} ~ ${formatCents(v[1])}` : '—';
}

async function applySuggest(r: Record<string, any>) {
  const suggested = r.suggested_cents ?? r.allowed?.suggested_cents;
  try {
    await ElMessageBox.confirm(
      `把「${r.product_title ?? r.title ?? '该商品'}」${r.sku_name ? `（${r.sku_name}）` : ''}的标价改为建议价 ${formatCents(suggested)}？会占用一次改价额度。`,
      '按建议价调整',
      { type: 'info' },
    );
  } catch {
    return;
  }
  const key = `${r.product_id}-${r.sku_id}`;
  applying.value = key;
  try {
    await applySuggestedPrice({ product_id: Number(r.product_id), sku_id: Number(r.sku_id) });
    ElMessage.success('已调整，商品恢复正常销售');
    loadAdjust();
  } catch (e) {
    handleSellerError(e, '调整失败');
  } finally {
    applying.value = null;
  }
}

// ---------------- 改价额度 ----------------

const quotaLoading = ref(false);
const quota = ref<Record<string, any> | null>(null);
const quotaOff = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });

async function loadQuota() {
  quotaLoading.value = true;
  try {
    quota.value = (await fetchPartnerChangeQuota()) ?? {};
    quotaOff.value = { off: false };
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) quotaOff.value = f;
    else handleSellerError(e, '加载失败');
  } finally {
    quotaLoading.value = false;
  }
}

const quotaItems = computed<Record<string, any>[]>(() => (Array.isArray(quota.value?.items) ? quota.value.items : []));

function usedPct(used: unknown, max: unknown) {
  const u = Number(used ?? 0);
  const m = Number(max ?? 0);
  return m > 0 ? Math.min(100, Math.round((u / m) * 100)) : 0;
}

function onTab(name: string | number) {
  if (name === 'adjust' && !adjRows.value.length) loadAdjust();
  if (name === 'quota' && !quota.value) loadQuota();
  if (name === 'reference') refPanel.value?.load();
}

function refresh() {
  loadBase();
  if (tab.value === 'adjust') loadAdjust();
  if (tab.value === 'quota') loadQuota();
}

onMounted(() => {
  loadBase();
  // 价格待调整有宽限倒计时，进页就拉一次用于角标
  loadAdjust();
});
</script>

<template>
  <div class="pp-page">
    <header class="pp-head">
      <div>
        <h2>定价试算</h2>
        <p>查看对你生效的定价规则、试算到手、处理越界价格。所有价格以平台实时校验为准，已售订单按下单时快照结算。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" @click="refresh">刷新</ElButton>
        <ElButton @click="router.push('/partner-center/market-products?tab=skus')">去改价</ElButton>
      </div>
    </header>

    <ElAlert
      v-if="adjRows.length"
      type="warning"
      :closable="false"
      show-icon
      :title="`有 ${adjRows.length} 个规格的价格因规则变更越界，宽限期满未调整将暂停销售`"
    />

    <section class="pp-card">
      <ElTabs v-model="tab" @tab-change="onTab">
        <ElTabPane label="我的规则" name="policy">
          <PolicyPanel :products="products" />
        </ElTabPane>
        <ElTabPane label="试算器" name="simulator" lazy>
          <SimulatorPanel :products="products" :listing-roles="overview.listing_roles" :categories="categories" />
        </ElTabPane>
        <ElTabPane name="adjust">
          <template #label>
            价格待调整
            <ElTag v-if="adjRows.length" type="warning" size="small" round>{{ adjRows.length }}</ElTag>
          </template>
          <SellerFeatureOff v-if="adjOff.off" :feature="featureName(adjOff.feature) || '价格待调整'" :not-ready="adjOff.notReady" @retry="loadAdjust" />
          <ElTable v-else v-loading="adjLoading" :data="adjRows" empty-text="没有越界的价格">
            <ElTableColumn label="商品 / 规格" min-width="200">
              <template #default="{ row }">
                <div class="pr-name">{{ row.product_title ?? row.title }}</div>
                <div class="ms-sub">{{ row.sku_name || labelOf(PRICING_MODES, row.pricing_mode) }}</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="当前标价" width="120" align="right">
              <template #default="{ row }">{{ formatCents(row.price_cents ?? row.list_price_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="现在允许" width="200">
              <template #default="{ row }">{{ rangeText(row) }}</template>
            </ElTableColumn>
            <ElTableColumn label="原因" min-width="180">
              <template #default="{ row }"><span class="ms-sub">{{ row.reason ?? row.msg ?? '规则变更后越界' }}</span></template>
            </ElTableColumn>
            <ElTableColumn label="宽限" width="140">
              <template #default="{ row }">
                <ElTag :type="leftText(row.deadline ?? row.price_adjust_deadline) === '已超时' ? 'danger' : 'warning'" size="small">
                  {{ leftText(row.deadline ?? row.price_adjust_deadline) || '宽限期内' }}
                </ElTag>
                <div class="ms-sub">{{ formatDateTime(row.deadline ?? row.price_adjust_deadline) }}</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="建议价" width="120" align="right">
              <template #default="{ row }">{{ formatCents(row.suggested_cents ?? row.allowed?.suggested_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn v-if="ability.edit" label="操作" width="200" fixed="right">
              <template #default="{ row }">
                <ElButton
                  link
                  type="primary"
                  :disabled="(row.suggested_cents ?? row.allowed?.suggested_cents) == null"
                  :loading="applying === `${row.product_id}-${row.sku_id}`"
                  @click="applySuggest(row)"
                >
                  按建议价调整
                </ElButton>
                <ElButton link type="primary" @click="router.push(`/partner-center/market-products?tab=skus&product=${row.product_id}`)">手动改价</ElButton>
              </template>
            </ElTableColumn>
          </ElTable>
        </ElTabPane>
        <ElTabPane label="改价额度" name="quota">
          <SellerFeatureOff v-if="quotaOff.off" :feature="featureName(quotaOff.feature) || '改价额度'" :not-ready="quotaOff.notReady" @retry="loadQuota" />
          <div v-else v-loading="quotaLoading">
            <template v-if="quota">
              <div class="ms-stats">
                <div class="ms-stat" :class="{ 'is-warn': usedPct(quota.used_30d, quota.max_30d) >= 100 }">
                  <div class="ms-stat__label">近 30 天已改价（每个规格单独计）</div>
                  <div class="ms-stat__value">{{ quota.used_30d ?? 0 }} / {{ quota.max_30d ?? '—' }}</div>
                </div>
                <div class="ms-stat">
                  <div class="ms-stat__label">两次改价最短间隔</div>
                  <div class="ms-stat__value">{{ quota.min_interval_hours ?? '—' }} 小时</div>
                </div>
                <div class="ms-stat">
                  <div class="ms-stat__label">涨价冷却</div>
                  <div class="ms-stat__value">{{ quota.raise_cooldown_days ?? '—' }} 天</div>
                  <div class="ms-stat__hint">涨价后（或促销结束后）这段时间内不能再涨</div>
                </div>
                <div class="ms-stat">
                  <div class="ms-stat__label">下次可改</div>
                  <div class="ms-stat__value pr-small">{{ quota.next_allowed_at ? formatDateTime(quota.next_allowed_at) : '现在' }}</div>
                </div>
              </div>
              <ElTable v-if="quotaItems.length" :data="quotaItems" size="small" class="pr-quota">
                <ElTableColumn label="商品 / 规格" min-width="200">
                  <template #default="{ row }">{{ row.product_title ?? row.title }} <span class="ms-sub">{{ row.sku_name }}</span></template>
                </ElTableColumn>
                <ElTableColumn label="已用" width="200">
                  <template #default="{ row }">
                    <ElProgress :percentage="usedPct(row.used_30d, row.max_30d)" :stroke-width="8" :format="() => `${row.used_30d ?? 0}/${row.max_30d ?? '—'}`" />
                  </template>
                </ElTableColumn>
                <ElTableColumn label="下次可改" width="160">
                  <template #default="{ row }">{{ row.next_allowed_at ? formatDateTime(row.next_allowed_at) : '现在' }}</template>
                </ElTableColumn>
              </ElTable>
              <p class="ms-sub">涨价超过一定幅度、或低于近 90 天最低成交价较多时，改价会先进人工复核；7 天内降价超过 30% 会记入「价格稳定性」。</p>
            </template>
          </div>
        </ElTabPane>
        <ElTabPane label="同类参考" name="reference">
          <ReferencePanel ref="refPanel" :categories="categories" />
        </ElTabPane>
      </ElTabs>
    </section>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.pr-name {
  font-weight: 600;
}

.pr-small {
  font-size: 15px;
}

.pr-quota {
  margin-top: 12px;
}
</style>
