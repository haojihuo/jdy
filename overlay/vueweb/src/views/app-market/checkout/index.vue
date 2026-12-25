<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElCheckbox,
  ElEmpty,
  ElInput,
  ElMessage,
  ElOption,
  ElResult,
  ElSelect,
  ElSkeleton,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import BillingCheckout from '@/components/billing/billing-checkout.vue';
import {
  buyLicenseUpdateService,
  changeMarketLicense,
  checkoutMarketCart,
  checkoutPurchaseRequest,
  fetchMarketOrder,
  quoteMarketCheckout,
  renewMarketLicense,
  submitMarketOrder,
} from '@/service/api/market';
import { fetchRefundTerms } from '@/service/api/market-refund';
import type { RefundTerms } from '@/service/api/market-refund';
import MarketPrecheckCard from '@/components/market/market-precheck-card.vue';
import MarketPurchaseRequestDialog from '@/components/market/market-purchase-request-dialog.vue';
import { productTypeMeta } from '@/components/market/market-dict';
import { formatCents, formatDate, priceText, readCheckout } from '@/components/market/market-utils';
import type { CheckoutSource } from '@/components/market/market-utils';
import { noteFinance, useMarketFeatures } from '@/components/market/market-features';
import { handleMarketError, resolveMarketError } from '@/components/market/use-market-error';
import TargetPicker from '../modules/target-picker.vue';

/**
 * 确认订单 → 下单 → 收银台 → 结果（M1 §3.1 / §6.8；契约 §0.2 价格只信服务端）。
 *
 *   入参来源（?k= sessionStorage 暂存，见 market-utils stashCheckout）：详情页立即购买、采购清单、采购申请代付、续费 / 升档 / 更新服务；
 *   1. POST /market/checkout（或对应入口）拿确认单：逐行列价、组合分摊、已拥有抵扣、券、补贴、预检、K4 提示；
 *   2. 财务才有 submit_token；成员拿到 need_purchase_request → 只能「申请采购」；
 *   3. POST /market/orders：0 元单直接完成；有金额 → billing 收银台（BillingCheckout orderNo = cashier.billing_order_no）；
 *      付款前要单独勾选退款规则（默认不勾），原文和版本由服务端给，勾选的版本随订单提交，服务端存证（契约 69 §6）；
 *   4. PRICE_CHANGED / QUOTE_EXPIRED：自动重新确认并提示「价格有变化」。
 */
defineOptions({ name: 'AppMarketCheckout' });

const route = useRoute();
const router = useRouter();
const features = useMarketFeatures();

const src = ref<CheckoutSource | null>(null);
const loading = ref(true);
const failed = ref('');
const quote = ref<Api.Market.Quote | null>(null);
const target = ref<Api.Market.InstallTarget>({ kind: 'new_system', name: null });
const installNow = ref(true);
const agreed = ref(false);
const terms = ref<RefundTerms | null>(null);
const termsAgreed = ref(false);
const termsFailed = ref(false);
const invoice = reactive({ need: false, title: '', tax_no: '', email: '' });
const couponNos = ref<string[]>([]);
const couponOptions = computed(() => quote.value?.coupon_options ?? []);
const usableCoupons = computed(() => couponOptions.value.filter((c) => c.usable));
/** 续费、升档、更新服务的确认单不接收优惠券 */
const couponAllowed = computed(() => ['items', 'cart', 'pr'].includes(src.value?.from ?? ''));
const submitting = ref(false);
const priceChanged = ref(false);
const prOpen = ref(false);

const step = ref<'confirm' | 'pay' | 'done'>('confirm');
const result = ref<Api.Market.SubmitResult | null>(null);
const cashierOpen = ref(false);

function parseSource(): CheckoutSource | null {
  const k = typeof route.query.k === 'string' ? route.query.k : '';
  const s = readCheckout(k);
  if (s) return s;
  // 兜底：地址栏直接带参数（分享 / 刷新丢了 sessionStorage）
  if (route.query.sku) return { from: 'items', input: { items: [{ sku_id: Number(route.query.sku), qty: Number(route.query.qty) || 1 }] } };
  if (route.query.cart) return { from: 'cart' };
  if (route.query.pr) return { from: 'pr', id: Number(route.query.pr) };
  return null;
}

const firstInstallLine = computed(() => quote.value?.lines.find((l) => l.fulfill_type === 'INSTALL') ?? null);
const hasInstall = computed(() => Boolean(firstInstallLine.value) && (src.value?.from === 'items' || src.value?.from === 'cart' || src.value?.from === 'pr'));

/** 退款规则原文：取不到就不能付款（不能让客户在没看到规则的情况下付钱） */
async function loadTerms() {
  termsFailed.value = false;
  try {
    const t = await fetchRefundTerms();
    if (t.version !== terms.value?.version) termsAgreed.value = false;
    terms.value = t;
  } catch {
    termsFailed.value = true;
  }
}

async function requote(silentPriceChange = false) {
  const s = src.value;
  if (!s) return;
  const t = hasInstall.value && installNow.value ? target.value : null;
  loading.value = !quote.value;
  failed.value = '';
  const before = quote.value?.totals.pay_cents;
  try {
    let q: Api.Market.Quote;
    if (s.from === 'items') q = await quoteMarketCheckout({ ...s.input, target: t ?? s.input.target ?? null, coupon_nos: couponNos.value });
    else if (s.from === 'cart') q = await checkoutMarketCart({ target: t, coupon_nos: couponNos.value });
    else if (s.from === 'pr') q = await checkoutPurchaseRequest(s.id, { target: t, coupon_nos: couponNos.value });
    else if (s.from === 'renew') q = await renewMarketLicense(s.licenseId, { sku_id: s.skuId ?? null, qty: s.qty ?? 1 });
    else if (s.from === 'change') q = await changeMarketLicense(s.licenseId, { sku_id: s.skuId ?? null, seats: s.seats ?? null });
    else q = await buyLicenseUpdateService(s.licenseId, Number(s.skuId));
    quote.value = { ...q, lines: q.lines ?? [], precheck: q.precheck ?? { ok: true, items: [] } };
    // 后端：need_purchase_request = 不是财务；submit_token 只有「财务 且 can_submit」才发
    if (typeof q.need_purchase_request === 'boolean') noteFinance(!q.need_purchase_request);
    else if (q.submit_token) noteFinance(true);
    if (silentPriceChange && before !== undefined && before !== q.totals.pay_cents) priceChanged.value = true;
  } catch (e) {
    const p = resolveMarketError(e);
    if (couponNos.value.length && p?.code === 'VALIDATION_FAILED' && p.data?.errors?.coupon_nos) {
      // 选的券用不了（过期、刚被用掉、没到门槛）：去掉券重新算，不挡住下单
      couponNos.value = [];
      ElMessage.warning(`${(p.data.errors.coupon_nos as string[])[0] ?? '优惠券用不了'}，已去掉`);
      await requote();
      return;
    }
    failed.value = p?.message || '确认单生成失败';
    handleMarketError(e, '确认单生成失败');
  } finally {
    loading.value = false;
  }
}

onMounted(async () => {
  src.value = parseSource();
  if (!src.value) {
    loading.value = false;
    failed.value = '没有要下单的商品，回详情页重新选一下';
    return;
  }
  loadTerms();
  await requote();
  // 第一次还不知道买的东西要不要安装，没带安装位置，服务端就没检查能不能装；知道了马上带上再算一次
  if (hasInstall.value && installNow.value) await requote();
});

const needPr = computed(() => Boolean(quote.value?.need_purchase_request));
const prItems = computed<Api.Market.CheckoutItem[]>(() => {
  if (src.value?.from === 'items') return src.value.input.items;
  return (quote.value?.lines ?? []).filter((l) => !l.bundle_product_id || l.is_core).map((l) => ({ sku_id: l.sku_id, qty: l.qty }));
});
const blocking = computed(() => (quote.value?.precheck.items ?? []).filter((i) => i.level === 'error'));
/** 有金额的订单才要看退款规则 */
const needTerms = computed(() => (quote.value?.totals.pay_cents ?? 0) > 0);
const canSubmit = computed(() => Boolean(quote.value?.submit_token) && quote.value?.can_submit !== false && agreed.value && (!needTerms.value || termsAgreed.value) && !submitting.value);

function lineTag(l: Api.Market.QuoteLine) {
  return productTypeMeta(l.product_type);
}

async function submit() {
  if (!quote.value?.submit_token) return;
  if (invoice.need && !invoice.title.trim()) {
    ElMessage.warning('填一下发票抬头');
    return;
  }
  submitting.value = true;
  try {
    const r = await submitMarketOrder({
      submit_token: quote.value.submit_token,
      install_now: hasInstall.value ? installNow.value : false,
      invoice: invoice.need ? { title: invoice.title.trim(), tax_no: invoice.tax_no.trim() || undefined, email: invoice.email.trim() || undefined } : null,
      refund_terms: needTerms.value && terms.value ? { version: terms.value.version, agreed: true } : undefined,
    });
    result.value = r;
    if (r.pay_cents > 0 && r.cashier?.billing_order_no) {
      step.value = 'pay';
      cashierOpen.value = true;
    } else {
      step.value = 'done';
    }
  } catch (e) {
    const p = resolveMarketError(e);
    // PRICE_CHANGED：重算结果变了；VALIDATION_FAILED + errors.submit_token：确认单过期 / 已用过
    const tokenGone = p?.code === 'VALIDATION_FAILED' && Boolean(p.data?.errors?.submit_token);
    if (p && (p.code === 'PRICE_CHANGED' || tokenGone)) {
      ElMessage.warning('价格或优惠有变化，已按最新价格重新生成确认单，请再核对一下');
      await requote(true);
    } else if (p && ['REFUND_TERMS_CHANGED', 'REFUND_TERMS_REQUIRED'].includes(p.code)) {
      termsAgreed.value = false;
      ElMessage.warning(p.message || '退款规则刚更新了，请重新看一遍再勾选');
      await loadTerms();
    } else {
      handleMarketError(e, '下单失败');
      // 清单里的某件刚刚买不了了：重新算一次，它会被挑出来，其他件照常能买
      if (src.value?.from === 'cart') await requote(true);
    }
  } finally {
    submitting.value = false;
  }
}

function onPaid() {
  cashierOpen.value = false;
  step.value = 'done';
}

function toOrder() {
  if (result.value) router.push({ name: 'app-market_orders' as never, query: { no: result.value.order_no } });
}

const goingInstall = ref(false);

/** 授权发下来后进安装向导选负责人；付款回调还没到（授权没发）时先去订单详情，那里也有「去安装」 */
async function toInstall() {
  if (!result.value) return;
  goingInstall.value = true;
  try {
    const order = await fetchMarketOrder(result.value.order_no);
    const ready = (order.lines ?? []).filter((l) => l.fulfill_type === 'INSTALL' && l.license_id && l.status === 'TO_INSTALL');
    if (ready.length === 1) router.push({ name: 'app-market_install' as never, query: { license: String(ready[0].license_id) } });
    else toOrder();
  } catch {
    toOrder();
  } finally {
    goingInstall.value = false;
  }
}

function toMyApps() {
  router.push({ name: 'app-market_my-apps' as never });
}

/** 付款期限以服务端配置为准 */
const payLimitText = computed(() => {
  const l = quote.value?.pay_limits;
  return `提交后 ${l?.balance_minutes ?? 30} 分钟内付款；选对公转账的，订单保留 ${l?.transfer_days ?? 7} 天。超时自动关闭。`;
});

const notices = computed(() => quote.value?.notices ?? []);
const warnings = computed(() => (quote.value?.warnings ?? []).map((w) => (typeof w === 'string' ? w : ((w as Api.Market.AnyRec)?.msg ?? ''))).filter(Boolean));
</script>

<template>
  <div class="mk-page mkc">
    <div class="mk-head">
      <div>
        <h2>确认订单</h2>
        <p>价格以这里为准；{{ payLimitText }}</p>
      </div>
      <div class="mkc__steps">
        <span :class="{ on: step === 'confirm' }">1 确认订单</span>
        <span :class="{ on: step === 'pay' }">2 付款</span>
        <span :class="{ on: step === 'done' }">3 完成</span>
      </div>
    </div>

    <ElSkeleton v-if="loading" :rows="8" animated />
    <ElEmpty v-else-if="!quote && failed" :description="failed">
      <ElButton @click="router.back()">返回</ElButton>
    </ElEmpty>

    <!-- 完成 -->
    <section v-else-if="step === 'done' && result" class="mk-card">
      <ElResult icon="success" :title="result.pay_cents > 0 ? '付款成功' : '下单成功'" :sub-title="`订单号 ${result.order_no}`">
        <template #extra>
          <p class="mk-muted mb-12px">
            {{ hasInstall && installNow ? '还差一步：选好各环节由谁负责，再点安装，一般一分钟内装好。' : '授权已到账，可以在「我的应用」里安装或分配。' }}
          </p>
          <ElButton v-if="hasInstall && installNow" type="primary" :loading="goingInstall" @click="toInstall">去安装</ElButton>
          <ElButton :type="hasInstall && installNow ? 'default' : 'primary'" @click="toOrder">查看订单</ElButton>
          <ElButton @click="toMyApps">去我的应用</ElButton>
        </template>
      </ElResult>
    </section>

    <template v-else-if="quote">
      <ElAlert v-if="priceChanged" type="warning" show-icon title="价格有变化：已按最新价格重新计算，请核对后再提交" class="mkc__alert" @close="priceChanged = false" />
      <ElAlert v-for="(n, i) in notices" :key="`n${i}`" :type="n.level === 'warn' ? 'warning' : 'info'" :closable="false" show-icon :title="n.msg" class="mkc__alert" />
      <ElAlert v-if="quote.skipped?.length" type="warning" :closable="false" show-icon class="mkc__alert" :title="`有 ${quote.skipped.length} 件现在买不了，没有算进这张订单，还留在采购清单里`">
        <div v-for="x in quote.skipped" :key="x.id">{{ x.title }}：{{ x.reason }}</div>
      </ElAlert>
      <ElAlert v-for="(w, i) in warnings" :key="`w${i}`" type="warning" :closable="false" show-icon :title="w" class="mkc__alert" />

      <section class="mk-card">
        <div class="mk-card__head">
          <h3 class="mk-card__title">商品清单</h3>
        </div>
        <ElTable :data="quote.lines" row-key="line_no" size="small">
          <ElTableColumn label="商品" min-width="240">
            <template #default="{ row }">
              <div class="mkc__line" :class="{ 'is-child': row.bundle_product_id && !row.is_core }">
                <ElTag size="small" :type="lineTag(row).tone" effect="light">{{ lineTag(row).label }}</ElTag>
                <span>{{ row.title }}</span>
                <ElTag v-if="row.owned_license_id" size="small" type="success" effect="plain">已拥有，抵扣</ElTag>
                <ElTag v-if="row.depends_on_line_no" size="small" type="info" effect="plain">依赖</ElTag>
              </div>
              <small v-if="row.period_months || row.seats" class="mk-muted">
                {{ row.period_months ? `${row.period_months} 个月` : '' }}{{ row.seats ? ` · ${row.seats} 人` : '' }}
              </small>
            </template>
          </ElTableColumn>
          <ElTableColumn label="数量" prop="qty" width="70" align="center" />
          <ElTableColumn label="标价" width="110" align="right">
            <template #default="{ row }">{{ priceText(row.list_price_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="优惠 / 抵扣" width="150" align="right">
            <template #default="{ row }">
              <span v-if="row.discount_cents + row.owned_deduct_cents + (row.coupon_cents ?? 0) + (row.subsidy_cents ?? 0) > 0" class="mkc__minus">
                -{{ formatCents(row.discount_cents + row.owned_deduct_cents + (row.coupon_cents ?? 0) + (row.subsidy_cents ?? 0)) }}
              </span>
              <span v-else class="mk-muted">—</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="应付" width="120" align="right">
            <template #default="{ row }"><b>{{ priceText(row.pay_cents) }}</b></template>
          </ElTableColumn>
        </ElTable>
      </section>

      <div class="mkc__grid">
        <div class="mkc__col">
          <section v-if="hasInstall" class="mk-card">
            <div class="mk-card__head">
              <h3 class="mk-card__title">安装</h3>
              <ElCheckbox v-model="installNow" @change="requote()">付款后接着安装</ElCheckbox>
            </div>
            <TargetPicker
              v-if="installNow"
              v-model="target"
              :product-type="firstInstallLine?.product_type"
              :subtype="firstInstallLine?.template_subtype ?? null"
              :default-name="firstInstallLine?.title"
            />
            <p v-else class="mk-muted">先买下来，之后在「我的应用」里随时安装。</p>
            <div v-if="installNow" class="mt-10px">
              <ElButton size="small" @click="requote()">按这个位置重新预检</ElButton>
            </div>
          </section>

          <MarketPrecheckCard v-if="quote.precheck.items.length || !quote.precheck.ok || quote.precheck.usage" :result="quote.precheck" title="能不能装" />

          <section v-if="features.on('coupon') && couponAllowed && quote.submit_token" class="mk-card">
            <div class="mk-card__head">
              <h3 class="mk-card__title">优惠券</h3>
              <span class="mk-card__sub">{{ usableCoupons.length ? `${usableCoupons.length} 张能用` : '没有能用的券' }}</span>
            </div>
            <ElSelect v-model="couponNos" multiple :multiple-limit="2" collapse-tags placeholder="选择优惠券（最多 2 张）" class="w-full" :disabled="!couponOptions.length" @change="requote()">
              <ElOption
                v-for="c in couponOptions"
                :key="c.coupon_no"
                :label="c.usable ? `${c.name}（减 ${formatCents(c.off_cents)}）` : c.name"
                :value="c.coupon_no"
                :disabled="!c.usable && !couponNos.includes(c.coupon_no)"
              >
                <span>{{ c.name }}</span>
                <small class="mk-muted ml-8px">{{ c.usable ? `减 ${formatCents(c.off_cents)}` : c.reason }}{{ c.valid_to ? ` · ${formatDate(c.valid_to)} 到期` : '' }}</small>
              </ElOption>
            </ElSelect>
            <p class="mk-muted mt-8px">每单最多用 1 张平台券和 1 张商家券。整单退款后，没过期的券会退回；只退一部分的不退券。</p>
          </section>

          <section v-if="quote.submit_token && quote.totals.pay_cents > 0" class="mk-card">
            <div class="mk-card__head">
              <h3 class="mk-card__title">发票</h3>
              <ElCheckbox v-model="invoice.need">需要发票</ElCheckbox>
            </div>
            <div v-if="invoice.need" class="mkc__invoice">
              <ElInput v-model="invoice.title" placeholder="发票抬头（企业名称）" maxlength="100" />
              <ElInput v-model="invoice.tax_no" placeholder="纳税人识别号" maxlength="30" />
              <ElInput v-model="invoice.email" placeholder="接收邮箱（选填）" maxlength="100" />
              <p class="mk-muted">市场订单由平台统一开具电子发票，付款后在费用中心「发票」里查看。</p>
            </div>
          </section>
        </div>

        <aside class="mkc__col">
          <section class="mk-card mkc__sum">
            <dl class="mk-kv">
              <dt>商品总价</dt>
              <dd>{{ formatCents(quote.totals.list_cents) }}</dd>
              <template v-if="quote.totals.discount_cents">
                <dt>活动优惠</dt>
                <dd class="mkc__minus">-{{ formatCents(quote.totals.discount_cents) }}</dd>
              </template>
              <template v-if="quote.totals.owned_deduct_cents">
                <dt>已拥有抵扣</dt>
                <dd class="mkc__minus">-{{ formatCents(quote.totals.owned_deduct_cents) }}</dd>
              </template>
              <template v-if="quote.totals.coupon_cents">
                <dt>优惠券</dt>
                <dd class="mkc__minus">-{{ formatCents(quote.totals.coupon_cents) }}</dd>
              </template>
              <template v-if="quote.totals.subsidy_cents">
                <dt>平台补贴</dt>
                <dd class="mkc__minus">-{{ formatCents(quote.totals.subsidy_cents) }}</dd>
              </template>
            </dl>
            <div class="mkc__pay">
              <span>应付</span>
              <b>{{ priceText(quote.totals.pay_cents, '¥0.00') }}</b>
            </div>

            <template v-if="needPr">
              <ElAlert type="info" :closable="false" show-icon title="下单和付款需要财务权限" description="提交采购申请后，企业超管或财务会收到待办，确认后代你下单。" />
              <ElButton type="primary" size="large" class="w-full mt-12px" @click="prOpen = true">申请采购</ElButton>
            </template>
            <template v-else>
              <ElCheckbox v-model="agreed" class="mkc__agree">
                我已阅读并同意《应用市场购买与授权协议》
              </ElCheckbox>
              <div v-if="needTerms" class="mkc__terms">
                <b>退款规则</b>
                <p v-if="termsFailed">退款规则没有加载出来，<ElButton link type="primary" @click="loadTerms">重新加载</ElButton></p>
                <!-- 勾选框里就是存证的那段原文，一字不改 -->
                <ElCheckbox v-if="terms" v-model="termsAgreed" class="mkc__agree">{{ terms.text }}</ElCheckbox>
              </div>
              <ElButton type="primary" size="large" class="w-full" :disabled="!canSubmit" :loading="submitting" @click="submit">
                {{ quote.totals.pay_cents > 0 ? '提交订单并付款' : '确认领取' }}
              </ElButton>
              <p v-if="blocking.length && quote.can_submit === false" class="mkc__block">预检有 {{ blocking.length }} 项没通过，处理后再提交</p>
              <p v-else-if="blocking.length" class="mk-muted mt-8px">预检有 {{ blocking.length }} 项没通过：可以先买，装之前处理好就行。</p>
            </template>
          </section>
        </aside>
      </div>
    </template>

    <BillingCheckout v-if="result?.cashier?.billing_order_no" v-model="cashierOpen" :order-no="result.cashier.billing_order_no" @paid="onPaid" />
    <section v-if="step === 'pay' && !cashierOpen && result" class="mk-card">
      <ElResult icon="info" title="订单已提交，等待付款" :sub-title="`订单号 ${result.order_no}。${payLimitText}`">
        <template #extra>
          <ElButton type="primary" @click="cashierOpen = true">继续付款</ElButton>
          <ElButton @click="toOrder">查看订单</ElButton>
        </template>
      </ElResult>
    </section>

    <MarketPurchaseRequestDialog v-model="prOpen" :items="prItems" :title="quote?.lines[0]?.title" @done="router.push({ name: 'app-market_purchase-requests' as never })" />
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mkc {
  &__steps {
    display: flex;
    gap: 6px;

    span {
      padding: 4px 12px;
      border-radius: 14px;
      font-size: 12px;
      color: var(--el-text-color-secondary);
      background: var(--el-fill-color-light);

      &.on {
        color: #fff;
        background: linear-gradient(90deg, #3b5bfd, #8b5cf6);
      }
    }
  }

  &__alert {
    border-radius: 10px;
  }

  &__line {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;

    &.is-child {
      padding-left: 18px;
    }
  }

  &__terms {
    margin-bottom: 12px;
    padding: 10px 12px;
    border: 1px solid var(--el-color-warning-light-5);
    border-radius: 8px;
    font-size: 13px;
    line-height: 1.7;
    background: var(--el-color-warning-light-9);

    p {
      margin: 4px 0 6px;
    }
  }

  &__minus {
    color: var(--el-color-success);
  }

  &__grid {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 340px;
    gap: 16px;

    @media (max-width: 1000px) {
      grid-template-columns: 1fr;
    }
  }

  &__col {
    display: flex;
    flex-direction: column;
    gap: 16px;
    min-width: 0;
  }

  &__invoice {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;

    p {
      grid-column: 1 / -1;
      margin: 0;
    }
  }

  &__sum {
    position: sticky;
    top: 12px;
  }

  &__pay {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    margin: 14px 0;
    padding-top: 12px;
    border-top: 1px dashed var(--el-border-color);

    b {
      font-size: 26px;
      color: var(--el-color-danger);
    }
  }

  &__agree {
    height: auto;
    margin-bottom: 12px;
    white-space: normal;
    line-height: 1.5;

    :deep(.el-checkbox__label) {
      white-space: normal;
      font-size: 12px;
    }
  }

  &__block {
    margin: 8px 0 0;
    font-size: 12px;
    color: var(--el-color-danger);
  }
}
</style>
