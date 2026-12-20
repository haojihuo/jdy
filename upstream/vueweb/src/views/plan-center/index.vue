<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, provide, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElButton, ElIcon, ElSkeleton, ElTabPane, ElTabs } from 'element-plus';
import { OfficeBuilding, Refresh, Wallet, WarningFilled } from '@element-plus/icons-vue';
import { fetchBillingCatalog, fetchBillingOverview, isPlatformOverview } from '@/service/api/billing';
import BillingCheckout from '@/components/billing/billing-checkout.vue';
import BillingRechargeDialog from '@/components/billing/billing-recharge-dialog.vue';
import { billingErrorText } from '@/components/billing/billing-format';
import { BILLING_CHANGED } from '@/components/billing/billing-guard';
import { PLAN_CENTER_CTX, type PlanCenterContext, type PlanCenterTab } from './modules/context';
import OverviewTab from './modules/overview-tab.vue';
import PlansTab from './modules/plans-tab.vue';
import UsageTab from './modules/usage-tab.vue';
import WalletTab from './modules/wallet-tab.vue';
import PacksTab from './modules/packs-tab.vue';
import OrdersTab from './modules/orders-tab.vue';
import SettingsTab from './modules/settings-tab.vue';
import PointsTab from './modules/points-tab.vue';
import InvoiceTab from './modules/invoice-tab.vue'; // H5 开票

/**
 * 费用中心（routeKey 仍是 plan-center，契约 D7）。
 *
 * 标签：概览 / 点数 / 套餐 / 用量 / 钱包 / 资源包 / 订单与账单 / 设置。
 * 「点数」是统一点数（product/44）：余额、月送、买的点、明细、价目表、买点数包、自动续点，全员可看（明细只看自己的除外）。
 * 没有财务权限的人（普通管理员、成员，D8）只有「概览」「用量」，看不到金额和任何购买按钮；
 * 财务权限以概览接口的 viewer.finance 为准（没有这个字段时看有没有返回钱包金额）。
 * 当前标签写在地址栏 ?tab=，全局「额度不足」对话框据此直接跳到升级 / 资源包 / 充值。
 */
defineOptions({ name: 'PlanCenter' });

const route = useRoute();
const router = useRouter();

const overview = ref<Api.Billing.Overview | null>(null);
const catalog = ref<Api.Billing.Catalog | null>(null);
const loading = ref(false);
const errorMessage = ref('');
const revision = ref(0);

const finance = computed(() => {
  const o = overview.value;
  if (!o) return false;
  if (typeof o.viewer?.finance === 'boolean') return o.viewer.finance;
  return Boolean(o.wallet);
});
const superAdmin = computed(() => overview.value?.viewer?.role === 'super_admin');
const isPlatform = computed(() => (overview.value ? isPlatformOverview(overview.value) : false));

const TABS: { name: PlanCenterTab; label: string; finance: boolean }[] = [
  { name: 'overview', label: '概览', finance: false },
  { name: 'points', label: '点数', finance: false },
  { name: 'plans', label: '套餐', finance: true },
  { name: 'usage', label: '用量', finance: false },
  { name: 'wallet', label: '钱包', finance: true },
  { name: 'packs', label: '资源包', finance: true },
  { name: 'orders', label: '订单与账单', finance: true },
  { name: 'invoice', label: '发票', finance: true }, // H5 开票：抬头、可开票订单、开票记录
  { name: 'settings', label: '设置', finance: true },
];

const tabs = computed(() => TABS.filter((t) => finance.value || !t.finance));

const activeTab = computed<PlanCenterTab>({
  get() {
    let q = String(route.query.tab ?? '');
    // 「点数不够」对话框按老规矩跳 资源包 / 用量（带 meter=points）：统一点数都在「点数」标签里
    if (String(route.query.meter ?? '') === 'points' && (q === 'packs' || q === 'usage')) q = 'points';
    return (tabs.value.some((t) => t.name === q) ? q : 'overview') as PlanCenterTab;
  },
  set(tab) {
    goTab(tab);
  },
});

function goTab(tab: PlanCenterTab, query?: Record<string, string>) {
  router.replace({ query: { tab, ...(query ?? {}) } }).catch(() => undefined);
}

async function reload() {
  loading.value = true;
  errorMessage.value = '';
  try {
    overview.value = await fetchBillingOverview({ force: true });
  } catch (e) {
    errorMessage.value = billingErrorText(e, '费用信息加载失败，请稍后重试');
  } finally {
    loading.value = false;
  }
  revision.value += 1;
}

let catalogInflight: Promise<Api.Billing.Catalog | null> | null = null;
async function loadCatalog(force = false) {
  if (catalog.value && !force) return catalog.value;
  if (catalogInflight) return catalogInflight;
  catalogInflight = fetchBillingCatalog()
    .then((c) => {
      catalog.value = c;
      return c;
    })
    .finally(() => {
      catalogInflight = null;
    });
  return catalogInflight;
}

// ---------- 收银台 / 充值（挂在页面根上，各标签共用一份） ----------
const checkoutVisible = ref(false);
const checkoutQuote = ref<Api.Billing.QuoteRequest | null>(null);
const checkoutOrderNo = ref<string | null>(null);
const rechargeVisible = ref(false);
const rechargePreset = ref<number | null>(null);
const rechargeExisting = ref<Api.Billing.Recharge | null>(null);

function openCheckout(src: { quote?: Api.Billing.QuoteRequest; orderNo?: string }) {
  checkoutQuote.value = src.quote ?? null;
  checkoutOrderNo.value = src.orderNo ?? null;
  checkoutVisible.value = true;
  loadCatalog().catch(() => undefined);
}

function openRecharge(options?: { presetCents?: number; recharge?: Api.Billing.Recharge }) {
  rechargePreset.value = options?.presetCents ?? null;
  rechargeExisting.value = options?.recharge ?? null;
  rechargeVisible.value = true;
  loadCatalog().catch(() => undefined);
}

function onPaid() {
  reload();
}

function onOrdered() {
  revision.value += 1;
}

const ctx: PlanCenterContext = {
  overview,
  finance,
  superAdmin,
  catalog,
  loadCatalog,
  reload,
  openCheckout,
  openRecharge,
  goTab,
  revision,
};
provide(PLAN_CENTER_CTX, ctx);

// 全局对话框跳过来时带 action=recharge：直接打开充值
watch(
  () => [route.query.action, finance.value] as const,
  ([action, fin]) => {
    if (action === 'recharge' && fin) {
      openRecharge();
      const { action: _drop, ...rest } = route.query;
      router.replace({ query: rest }).catch(() => undefined);
    }
  },
);

const onBillingChanged = () => {
  window.setTimeout(() => {
    fetchBillingOverview({ force: true })
      .then((o) => {
        overview.value = o;
      })
      .catch(() => undefined);
  }, 800);
};

onMounted(() => {
  reload();
  window.addEventListener(BILLING_CHANGED, onBillingChanged);
});

onBeforeUnmount(() => {
  window.removeEventListener(BILLING_CHANGED, onBillingChanged);
});
</script>

<template>
  <div class="plan-center">
    <header class="pc-head">
      <div class="pc-head__title">
        <span class="pc-head__icon"><ElIcon><Wallet /></ElIcon></span>
        <div>
          <h1>费用中心</h1>
          <p>{{ finance ? '套餐、用量、钱包与账单，一处办理' : '查看本企业的套餐与用量' }}</p>
        </div>
      </div>
      <ElButton round :icon="Refresh" :loading="loading" @click="reload">刷新</ElButton>
    </header>

    <div v-if="loading && !overview" class="pc-card pc-pad">
      <ElSkeleton :rows="8" animated />
    </div>

    <div v-else-if="errorMessage && !overview" class="pc-card pc-error">
      <span class="pc-error__icon"><ElIcon><WarningFilled /></ElIcon></span>
      <h2>{{ errorMessage }}</h2>
      <ElButton type="primary" round @click="reload">重试</ElButton>
    </div>

    <section v-else-if="overview && isPlatform" class="pc-card pc-platform">
      <span class="pc-platform__icon"><ElIcon><OfficeBuilding /></ElIcon></span>
      <div>
        <h2>平台企业无需付费</h2>
        <p>平台企业不受套餐额度限制，也不会产生费用。套餐与价格的配置请到「平台管理」。</p>
      </div>
    </section>

    <template v-else-if="overview">
      <ElTabs v-model="activeTab" class="pc-tabs">
        <ElTabPane v-for="t in tabs" :key="t.name" :label="t.label" :name="t.name" lazy>
          <OverviewTab v-if="t.name === 'overview'" />
          <PointsTab v-else-if="t.name === 'points'" />
          <PlansTab v-else-if="t.name === 'plans'" />
          <UsageTab v-else-if="t.name === 'usage'" />
          <WalletTab v-else-if="t.name === 'wallet'" />
          <PacksTab v-else-if="t.name === 'packs'" />
          <OrdersTab v-else-if="t.name === 'orders'" />
          <InvoiceTab v-else-if="t.name === 'invoice'" />
          <SettingsTab v-else-if="t.name === 'settings'" />
        </ElTabPane>
      </ElTabs>
    </template>

    <BillingCheckout
      v-if="finance"
      v-model="checkoutVisible"
      :quote-request="checkoutQuote"
      :order-no="checkoutOrderNo"
      :channels="catalog?.channels"
      @paid="onPaid"
      @ordered="onOrdered"
    />
    <BillingRechargeDialog
      v-if="finance"
      v-model="rechargeVisible"
      :preset-cents="rechargePreset"
      :recharge="rechargeExisting"
      :channels="catalog?.channels"
      @changed="revision += 1"
    />
  </div>
</template>

<style scoped lang="scss">
@use './modules/pc.scss' as *;

.plan-center {
  /* 布局外层是 flex-column，auto 外边距会让元素缩成内容宽度，必须显式占满 */
  width: 100%;
  max-width: 1280px;
  margin: 0 auto;
  padding: 24px 24px 48px;
  color: var(--el-text-color-primary);
  font-variant-numeric: tabular-nums;
}

.pc-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8px;

  &__title {
    display: flex;
    align-items: center;
    gap: 14px;
  }

  &__icon {
    display: grid;
    place-items: center;
    width: 44px;
    height: 44px;
    border-radius: 14px;
    background: linear-gradient(135deg, #5b7cff, #8a5cff);
    color: #fff;
    font-size: 24px;
    box-shadow: 0 8px 18px -8px rgb(77 107 254 / 60%);
  }

  h1 {
    margin: 0;
    font-size: 22px;
    font-weight: 700;
    letter-spacing: 0.2px;
  }

  p {
    margin: 4px 0 0;
    color: var(--el-text-color-secondary);
    font-size: 13px;
  }
}

.pc-card {
  @include pc-card;
}

.pc-pad {
  padding: 28px;
}

.pc-error {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 12px;
  padding: 48px 24px;
  text-align: center;

  &__icon {
    display: grid;
    place-items: center;
    width: 56px;
    height: 56px;
    border-radius: 50%;
    background: var(--el-color-danger-light-9);
    color: var(--el-color-danger);
    font-size: 28px;
  }

  h2 {
    margin: 0;
    font-size: 15px;
    font-weight: 500;
  }
}

.pc-platform {
  display: flex;
  align-items: center;
  gap: 18px;
  margin-top: 16px;
  padding: 28px;

  &__icon {
    display: grid;
    place-items: center;
    width: 52px;
    height: 52px;
    border-radius: 16px;
    background: var(--el-color-primary-light-9);
    color: var(--el-color-primary);
    font-size: 26px;
  }

  h2 {
    margin: 0 0 6px;
    font-size: 17px;
  }

  p {
    margin: 0;
    color: var(--el-text-color-secondary);
    font-size: 13px;
  }
}

.pc-tabs {
  :deep(.el-tabs__header) {
    margin-bottom: 18px;
  }

  :deep(.el-tabs__item) {
    height: 44px;
    font-size: 14px;
  }
}

@media (max-width: 768px) {
  .plan-center {
    padding: 16px 12px 32px;
  }
}
</style>
