<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDatePicker,
  ElDialog,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElSelect,
  ElSkeleton,
  ElTable,
  ElTableColumn,
} from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import BillingCheckout from '@/components/billing/billing-checkout.vue';
import { formatCents, formatDate } from '@/components/billing/billing-format';
import { PROMOTION_STATUS, SellerFeatureOff, SellerStatusTag, featureName, handleSellerError, isFeatureOff } from '@/components/market-seller';
import {
  applyPartnerPromotion,
  cancelPartnerPromotion,
  fetchPartnerProducts,
  fetchPartnerPromotions,
  fetchPromotionSlots,
} from '@/service/api/market-partner';

/**
 * 合作伙伴中心 · 推广位（契约 §8 partner-center_market-promotion；MS2 Promotion；开关 paid_promotion，二期）。
 * 规则（契约 §0.2）：付费推广只给排序加权（≤ 15%），每页最多 3 个，结果上一律标「推广」——买不到「第一名」，不影响自然排序的公平性。
 * 付款（C11）：billing 新订单类型 MARKET_PROMO，伙伴企业用现金余额或预存款付；申请返回 order_no 后用已上线的收银台组件付款。
 * 金额由服务端按首页推荐位单价 × 天数计算，这里只做预估展示，不提交价格。
 */
defineOptions({ name: 'PartnerCenterMarketPromotion' });

const loading = ref(true);
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });
const slots = ref<Api.MarketPartner.PromotionSlot[]>([]);
const rows = ref<Api.MarketPartner.Promotion[]>([]);
const total = ref(0);
const page = ref(1);
const perPage = 20;

async function load() {
  loading.value = true;
  try {
    const [s, p] = await Promise.all([fetchPromotionSlots(), fetchPartnerPromotions({ page: page.value, per_page: perPage })]);
    slots.value = s;
    rows.value = p.items;
    total.value = p.total;
    off.value = { off: false };
  } catch (e) {
    off.value = isFeatureOff(e);
    if (!off.value.off) handleSellerError(e, '推广位加载失败');
  } finally {
    loading.value = false;
  }
}

async function loadMine() {
  try {
    const p = await fetchPartnerPromotions({ page: page.value, per_page: perPage });
    rows.value = p.items;
    total.value = p.total;
  } catch (e) {
    handleSellerError(e, '我的推广加载失败');
  }
}

// —— 申请 ——
const dialog = ref(false);
const products = ref<Api.MarketPartner.Product[]>([]);
const form = ref({ slot_code: '', product_id: null as number | null, range: [] as string[] });
const saving = ref(false);
const slot = computed(() => slots.value.find((s) => s.code === form.value.slot_code) ?? null);
const days = computed(() => {
  const [a, b] = form.value.range;
  if (!a || !b) return 0;
  return Math.round((Date.parse(b) - Date.parse(a)) / 86_400_000) + 1;
});
const estimate = computed(() => (slot.value?.price_cents_per_day ?? 0) * days.value);

async function openApply(code?: string) {
  form.value = { slot_code: code ?? slots.value[0]?.code ?? '', product_id: null, range: [] };
  dialog.value = true;
  if (!products.value.length) {
    try {
      products.value = (await fetchPartnerProducts({ status: 'ON_SALE', per_page: 100 })).items;
    } catch (e) {
      handleSellerError(e, '在售商品加载失败');
    }
  }
}

const checkoutVisible = ref(false);
const checkoutOrder = ref<string | null>(null);

async function submit() {
  const f = form.value;
  if (!f.slot_code || !f.product_id || f.range.length !== 2) {
    ElMessage.warning('请选择首页推荐位、商品和投放日期');
    return;
  }
  saving.value = true;
  try {
    const d = await applyPartnerPromotion({ slot_code: f.slot_code, product_id: f.product_id, from: f.range[0], to: f.range[1] });
    dialog.value = false;
    const orderNo = (d.order_no ?? d.cashier?.order_no ?? null) as string | null;
    if (orderNo) {
      checkoutOrder.value = orderNo;
      checkoutVisible.value = true;
      ElMessage.success('已提交申请，请完成付款');
    } else {
      ElMessage.success('已提交申请');
    }
    loadMine();
  } catch (e) {
    handleSellerError(e, '申请失败');
    loadMine(); // 支付单还在确认时，活动已经保留在列表里
  } finally {
    saving.value = false;
  }
}

function payAgain(row: Api.MarketPartner.Promotion) {
  if (!row.order_no) return;
  checkoutOrder.value = row.order_no;
  checkoutVisible.value = true;
}

async function cancel(row: Api.MarketPartner.Promotion) {
  try {
    await ElMessageBox.confirm('取消未开始的推广？已付款的按规则退回。', '取消推广', { type: 'warning' });
  } catch {
    return;
  }
  try {
    await cancelPartnerPromotion(row.no ?? row.id);
    ElMessage.success('已取消');
    loadMine();
  } catch (e) {
    handleSellerError(e, '取消失败');
  }
}

function ctr(row: Api.MarketPartner.Promotion) {
  if (!row.impressions) return '—';
  return `${(((row.clicks ?? 0) / row.impressions) * 100).toFixed(1)}%`;
}

const disabledDate = (d: Date) => d.getTime() < Date.now() - 86_400_000;

onMounted(load);
</script>

<template>
  <div class="pp-page">
    <div class="pp-head">
      <div>
        <h2>付费推广位</h2>
        <p>在市场首页、分类、搜索结果里获得额外曝光。推广只加权排序，不能直接买第一名。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" @click="load">刷新</ElButton>
        <ElButton v-if="!off.off" type="primary" @click="openApply()">申请推广</ElButton>
      </div>
    </div>

    <SellerFeatureOff v-if="off.off" class="pp-card" :feature="featureName(off.feature || 'paid_promotion')" :not-ready="off.notReady" @retry="load" />
    <template v-else>
      <ElAlert
        type="info"
        :closable="false"
        show-icon
        title="规则：推广对排序的加权不超过 15%；每页最多 3 个推广位；推广商品统一标「推广」。申请经平台审核，付款可用企业余额或预存款。"
      />

      <div class="pp-card">
        <h3 class="pp-card__title">可申请的首页推荐位</h3>
        <ElSkeleton v-if="loading" :rows="3" animated />
        <div v-else-if="slots.length" class="pm-slots">
          <div v-for="s in slots" :key="s.code" class="pm-slot">
            <div class="pm-slot__name">{{ s.name }}</div>
            <div class="ms-sub">{{ s.position || s.code }}</div>
            <div class="pm-slot__price">{{ formatCents(s.price_cents_per_day) }}<small> / 天</small></div>
            <div class="ms-sub">每页最多 {{ s.max_per_page ?? 3 }} 个</div>
            <ElButton size="small" type="primary" plain @click="openApply(s.code)">申请</ElButton>
          </div>
        </div>
        <ElEmpty v-else description="暂无开放的推广位" :image-size="64" />
      </div>

      <div class="pp-card">
        <h3 class="pp-card__title">我的推广</h3>
        <ElTable :data="rows" size="small">
          <ElTableColumn label="商品" min-width="160">
            <template #default="{ row }">{{ row.product_title || `商品 ${row.product_id}` }}</template>
          </ElTableColumn>
          <ElTableColumn label="首页推荐位" min-width="120">
            <template #default="{ row }">{{ row.slot_name || row.slot_code }}</template>
          </ElTableColumn>
          <ElTableColumn label="投放期" width="200">
            <template #default="{ row }">{{ formatDate(row.from) }} ~ {{ formatDate(row.to) }}</template>
          </ElTableColumn>
          <ElTableColumn label="金额" width="110" align="right">
            <template #default="{ row }">{{ formatCents(row.amount_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="110">
            <template #default="{ row }">
              <SellerStatusTag :map="PROMOTION_STATUS" :value="row.status" />
              <div v-if="row.reject_reason" class="ms-sub">{{ row.reject_reason }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="曝光 / 点击 / 点击率 / 订单" min-width="200">
            <template #default="{ row }">
              {{ row.impressions ?? 0 }} / {{ row.clicks ?? 0 }} / {{ ctr(row) }} / {{ row.orders ?? 0 }}
            </template>
          </ElTableColumn>
          <ElTableColumn label="" width="120" fixed="right">
            <template #default="{ row }">
              <ElButton v-if="row.status === 'PENDING_PAY' && row.order_no" link type="primary" @click="payAgain(row)">去付款</ElButton>
              <ElButton v-if="row.status === 'PENDING_PAY'" link type="danger" @click="cancel(row)">取消</ElButton>
            </template>
          </ElTableColumn>
          <template #empty><ElEmpty description="还没有推广" :image-size="64" /></template>
        </ElTable>
        <div class="ms-pager">
          <ElPagination v-model:current-page="page" :page-size="perPage" :total="total" layout="total, prev, pager, next" @current-change="loadMine" />
        </div>
      </div>
    </template>

    <ElDialog v-model="dialog" title="申请推广" width="520px">
      <ElForm label-width="80px">
        <ElFormItem label="首页推荐位" required>
          <ElSelect v-model="form.slot_code" placeholder="选择首页推荐位">
            <ElOption v-for="s in slots" :key="s.code" :value="s.code" :label="`${s.name}（${formatCents(s.price_cents_per_day)}/天）`" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="商品" required>
          <ElSelect v-model="form.product_id" filterable placeholder="只能推广在售商品">
            <ElOption v-for="p in products" :key="p.id" :value="p.id" :label="p.title" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="投放日期" required>
          <ElDatePicker
            v-model="form.range"
            type="daterange"
            value-format="YYYY-MM-DD"
            start-placeholder="开始"
            end-placeholder="结束"
            :disabled-date="disabledDate"
          />
        </ElFormItem>
        <ElFormItem label="预估金额">
          <b>{{ formatCents(estimate) }}</b>
          <span class="ms-sub">　{{ days }} 天；以平台下单金额为准</span>
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="dialog = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="submit">提交并付款</ElButton>
      </template>
    </ElDialog>

    <BillingCheckout v-model="checkoutVisible" :order-no="checkoutOrder" @paid="loadMine" />
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.pm-slots {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
  gap: 12px;
}

.pm-slot {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 4px;
  padding: 14px;
  border-radius: 10px;
  border: 1px solid var(--el-border-color-lighter);
  background: linear-gradient(135deg, var(--el-color-primary-light-9), var(--el-bg-color));

  &__name {
    font-weight: 600;
  }

  &__price {
    font-size: 18px;
    font-weight: 700;
    color: var(--el-color-primary);

    small {
      font-size: 12px;
      font-weight: 400;
      color: var(--el-text-color-secondary);
    }
  }
}
</style>
