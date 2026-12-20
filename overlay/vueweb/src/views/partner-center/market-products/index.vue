<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import { ElAlert, ElButton, ElProgress, ElTabPane, ElTabs } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { LISTING_REASONS, handleSellerError, isFeatureOff } from '@/components/market-seller';
import { fetchPartnerMarketOverview, fetchPartnerProducts } from '@/service/api/market-partner';
import BundlePanel from './modules/bundle-panel.vue';
import FeedbackPanel from './modules/feedback-panel.vue';
import ProductList from './modules/product-list.vue';
import SkuPanel from './modules/sku-panel.vue';
import StatsPanel from './modules/stats-panel.vue';
import { sellerAbility } from './modules/seller-roles';

/**
 * 合作伙伴中心 ·「商品管理」（契约 §8 partner-center_market-products；M2 §7.1）。
 *
 * 标签页：在售与全部商品 / 规格与价格 / 组合管理 / 评价与问答 / 数据。
 * 顶部是上架名额（p_market_listings、p_market_bundles）与上架闸门状态（M2 §1.1：配额只计在售 + 审核中 + 下架未满 30 天）。
 * 团队角色（M2 §1.3）：负责人 / 管理员 / 作品运营可编辑；销售只看评价问答并可回复；工程师只读（可回复评价问答）；
 * 同意联合组合、申诉须管理员。角色由 MB 的 overview 给出，后端 STAFF_FORBIDDEN 兜底。
 * 价格一律以服务端为准（MZ6），本页所有改价都先过 pricing/validate。
 */
defineOptions({ name: 'PartnerCenterMarketProducts' });

const route = useRoute();

const overview = ref<Api.MarketPartner.Overview>({});
const ability = computed(() => sellerAbility(overview.value.team_roles));
const tab = ref<string>(String(route.query.tab ?? 'products'));
const skuProductId = ref<number | null>(route.query.product ? Number(route.query.product) : null);
const productBrief = ref<{ id: number; title: string }[]>([]);
const listRef = ref<InstanceType<typeof ProductList> | null>(null);

async function loadOverview() {
  try {
    overview.value = (await fetchPartnerMarketOverview()) ?? {};
  } catch (e) {
    // overview 不可用（MB 未交付 / 开关关）不挡页面：各标签页自己显示占位
    if (!isFeatureOff(e).off) handleSellerError(e, '上架概况加载失败', { silent: true });
    overview.value = {};
  }
  fetchPartnerProducts({ per_page: 100 })
    .then((r) => {
      productBrief.value = r.items.map((p) => ({ id: p.id, title: p.title }));
    })
    .catch(() => {
      productBrief.value = [];
    });
}

onMounted(() => {
  loadOverview();
  if (ability.value.feedbackOnly) tab.value = 'feedback';
});

function openSkus(p: Api.MarketPartner.Product) {
  skuProductId.value = p.id;
  tab.value = 'skus';
}

function refresh() {
  loadOverview();
  listRef.value?.reload();
}

function quotaPct(used?: number, limit?: number | null) {
  if (!limit || limit <= 0) return 0;
  return Math.min(100, Math.round(((used ?? 0) / limit) * 100));
}

const gateText = computed(() => {
  const r = overview.value.gate_reason;
  return r ? (LISTING_REASONS[r] ?? r) : '';
});
</script>

<template>
  <div class="pp-page">
    <header class="pp-head">
      <div>
        <h2>商品管理</h2>
        <p>管理在售商品、规格与价格、组合、评价问答。下架不影响已售授权、服务与结算；价格以平台定价规则实时校验为准。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" @click="refresh">刷新</ElButton>
      </div>
    </header>

    <ElAlert v-if="gateText" type="warning" :closable="false" show-icon :title="`暂时不能新上架：${gateText}`" />
    <ElAlert
      v-else-if="!ability.edit"
      type="info"
      :closable="false"
      show-icon
      :title="ability.feedbackOnly ? '你可以查看并回复评价问答；商品编辑与定价由作品运营或伙伴管理员负责。' : '你目前只有查看权限；编辑、定价、上下架由作品运营或伙伴管理员负责。'"
    />

    <section v-if="overview.listings_limit !== undefined || overview.bundles_limit !== undefined" class="pp-card">
      <div class="ms-stats">
        <div class="ms-stat">
          <div class="ms-stat__label">上架名额（在售 + 审核中 + 下架未满 30 天）</div>
          <div class="ms-stat__value">{{ overview.listings_used ?? 0 }} / {{ overview.listings_limit ?? '不限' }}</div>
          <ElProgress
            v-if="overview.listings_limit"
            :percentage="quotaPct(overview.listings_used, overview.listings_limit)"
            :stroke-width="6"
            :show-text="false"
            :status="quotaPct(overview.listings_used, overview.listings_limit) >= 100 ? 'exception' : undefined"
          />
        </div>
        <div class="ms-stat">
          <div class="ms-stat__label">组合名额</div>
          <div class="ms-stat__value">{{ overview.bundles_used ?? 0 }} / {{ overview.bundles_limit ?? '不限' }}</div>
        </div>
        <div class="ms-stat">
          <div class="ms-stat__label">可参与的联合组合</div>
          <div class="ms-stat__value">{{ overview.joint_used ?? 0 }} / {{ overview.joint_limit ?? '不限' }}</div>
        </div>
        <div class="ms-stat" :class="overview.whitelisted === false ? 'is-warn' : 'is-good'">
          <div class="ms-stat__label">上架资格</div>
          <div class="ms-stat__value">{{ overview.whitelisted === false ? '未进白名单' : '已开通' }}</div>
          <div v-if="overview.whitelisted === false" class="ms-stat__hint">到「申请上架资格」提交申请</div>
        </div>
      </div>
    </section>

    <section class="pp-card">
      <ElTabs v-model="tab">
        <ElTabPane v-if="!ability.feedbackOnly" label="在售与全部商品" name="products">
          <ProductList ref="listRef" :can-edit="ability.edit" @skus="openSkus" @changed="loadOverview" />
        </ElTabPane>
        <ElTabPane v-if="!ability.feedbackOnly" label="规格与价格" name="skus" lazy>
          <SkuPanel v-model:product-id="skuProductId" :can-edit="ability.edit" :listing-role-id="overview.listing_roles?.[0]?.id ?? null" />
        </ElTabPane>
        <ElTabPane v-if="!ability.feedbackOnly" label="组合管理" name="bundles" lazy>
          <BundlePanel :can-edit="ability.edit" :is-admin="ability.admin" :bundles-used="overview.bundles_used" :bundles-limit="overview.bundles_limit" />
        </ElTabPane>
        <ElTabPane label="评价与问答" name="feedback" lazy>
          <FeedbackPanel :can-reply="ability.reply" :is-admin="ability.admin" :products="productBrief" />
        </ElTabPane>
        <ElTabPane v-if="!ability.feedbackOnly" label="数据" name="stats" lazy>
          <StatsPanel />
        </ElTabPane>
      </ElTabs>
    </section>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;
</style>
