<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElDrawer,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElRadio,
  ElRadioGroup,
  ElSelect,
  ElSkeleton,
  ElSwitch,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import {
  cancelBillingOrder,
  fetchBillingChannels,
  fetchBillingOrder,
  fetchBillingOrders,
  fetchBillingWallet,
  fetchTypedWallets,
  payBillingOrderWith,
  startMarketOrderTransfer,
} from '@/service/api/billing';
import {
  CHANNEL_NAMES,
  CYCLE_NAMES,
  ORDER_STATUS,
  ORDER_TYPE,
  billingErrorText,
  formatCents,
  formatDateTime,
  statusOf,
} from '@/components/billing/billing-format';
import { usePlanCenter } from './context';

/**
 * 订单与账单：列表（按状态筛选）、详情抽屉（金额明细 + 开票信息）、待支付订单可「去支付」或取消。
 * 开票（H5 2026-12-20 起）：在「发票」标签按订单申请；这里只显示开票状态，并给一个去开票的入口。
 *
 * 合作伙伴体系（product/13 H1–H4、H11）：伙伴年费、钱包充值、违约账单也在这里列、看、付。
 * 这几类订单不走公共收银台，直接在详情抽屉里付——因为：
 *  - 违约账单要付的是「待缴」而不是订单总额，收银台按总额判断余额会误报不足；
 *  - 伙伴订单可以选「预存款」等类型化钱包付款（source = TYPED:编码），收银台没有这个选项。
 * 违约账单申诉期内（冻结中）不能缴、也不能取消；从伙伴中心跳过来时带 ?order_no= 直接打开详情。
 *
 * 应用市场（product/15 MH11）：市场订单（category = MARKET）也在这里列、看、付；同样在抽屉里直接付
 * （企业余额 / 能付市场订单的类型化钱包 / 对公转账），详情可跳到市场订单页看安装和售后；退款只能在市场售后发起。
 */
defineOptions({ name: 'PlanCenterOrdersTab' });

const { openCheckout, revision, goTab } = usePlanCenter();
const INVOICE_STATUS_TEXT: Record<string, string> = { NONE: '未开票', REQUESTED: '开票中', ISSUED: '已开票' };
const route = useRoute();
const router = useRouter();

const PAGE_SIZE = 20;
const status = ref('');
const category = ref('');
const CATEGORY_OPTIONS = [
  { value: 'PLAN', label: '套餐与资源包' },
  { value: 'PARTNER', label: '伙伴相关' },
  { value: 'MARKET', label: '应用市场' },
];
const page = ref(1);
const loading = ref(false);
const error = ref('');
const list = ref<Api.Billing.Order[]>([]);
const total = ref(0);

const detailVisible = ref(false);
const detailLoading = ref(false);
const detail = ref<Api.Billing.Order | null>(null);

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const p = await fetchBillingOrders({
      page: page.value,
      page_size: PAGE_SIZE,
      status: status.value || undefined,
      category: category.value || undefined,
    });
    list.value = p.items;
    total.value = p.total;
  } catch (e) {
    error.value = billingErrorText(e, '订单加载失败');
  } finally {
    loading.value = false;
  }
}

onMounted(() => {
  load();
  // 伙伴中心「去支付」带过来的单号：直接打开详情
  const no = String(route.query.order_no ?? '');
  if (no) openDetail(null, no);
});
watch(revision, load);
watch(page, load);
watch([status, category], () => {
  if (page.value === 1) load();
  else page.value = 1;
});

function isPending(o: Api.Billing.Order) {
  return String(o.status).toUpperCase() === 'PENDING';
}

function isPartner(o: Api.Billing.Order) {
  return o.category === 'PARTNER';
}

function isMarket(o: Api.Billing.Order) {
  return o.category === 'MARKET';
}

/** 伙伴订单、市场订单在抽屉里直接付（要选付款来源），其他订单走公共收银台 */
function isInlinePay(o: Api.Billing.Order) {
  return isPartner(o) || isMarket(o);
}

function isPenalty(o: Api.Billing.Order) {
  return String(o.type).toUpperCase() === 'PENALTY';
}

/** 能不能现在付：原有订单 = 待支付；伙伴订单以后端 payable_now 为准（违约账单申诉期内为 false） */
function canPay(o: Api.Billing.Order) {
  if (!isPending(o)) return false;
  return o.payable_now ?? true;
}

/** 能不能取消：违约账单不能由企业取消 */
function canCancel(o: Api.Billing.Order) {
  if (!isPending(o)) return false;
  return o.cancellable ?? !isPenalty(o);
}

const PENALTY_STATUS: Record<string, { label: string; tone: 'warning' | 'danger' | 'success' | 'info' }> = {
  FROZEN: { label: '申诉期·已冻结', tone: 'warning' },
  EXECUTED: { label: '已执行·待补缴', tone: 'danger' },
  SETTLED: { label: '已结清', tone: 'success' },
  CANCELLED: { label: '已撤销', tone: 'info' },
};

function penaltyStatus(o: Api.Billing.Order) {
  const k = String(o.penalty?.status ?? '').toUpperCase();
  return PENALTY_STATUS[k] ?? { label: k || '—', tone: 'info' as const };
}

/** 列表「金额」列：伙伴订单待支付时显示还要付多少 */
function dueText(o: Api.Billing.Order) {
  if (isPartner(o) && isPending(o) && o.due_cents !== undefined && o.due_cents !== o.amount_cents) {
    return `待付 ${formatCents(o.due_cents)}`;
  }
  return '';
}

function titleOf(o: Api.Billing.Order) {
  const t = o.title || `${ORDER_TYPE[String(o.type).toUpperCase()] ?? o.type} ${o.sku_code ?? ''}`.trim();
  return o.cycle ? `${t}（${CYCLE_NAMES[o.cycle] ?? o.cycle}）` : t;
}

async function openDetail(o: Api.Billing.Order | null, orderNo?: string) {
  detail.value = o;
  detailVisible.value = true;
  detailLoading.value = true;
  try {
    detail.value = await fetchBillingOrder(orderNo ?? o?.order_no ?? '');
  } catch {
    // 列表里的数据已够看，详情取不到不打扰
  } finally {
    detailLoading.value = false;
  }
  // 伙伴订单可在抽屉里直接付：顺手取余额和类型化钱包
  if (detail.value && isInlinePay(detail.value) && canPay(detail.value)) preparePay();
}

// ---------- 伙伴订单在抽屉里直接付 ----------
const payWallet = ref<Api.Billing.WalletBalance | null>(null);
const typedWallets = ref<Api.Billing.TypedWallet[]>([]);
const paySource = ref<Api.Billing.PaySource>('MAIN');
const payUseGift = ref(true);
const paying = ref(false);
const payError = ref('');

/** 有入账到钱包的行（如保证金）只能用企业余额付，防止钱包之间互转（后端同样拦） */
const hasWalletLines = computed(() => (detail.value?.order_lines ?? []).some((l) => (l.credit_to ?? 'REVENUE') !== 'REVENUE'));

/** 可选的类型化钱包：能消费、能付这类订单、余额够 */
const typedOptions = computed(() => {
  const d = detail.value;
  if (!d || isPenalty(d) || String(d.type).toUpperCase() === 'WALLET_TOPUP' || hasWalletLines.value) return [];
  if (isMarket(d) && d.has_marketplace) return [];
  const group = isMarket(d) ? 'MARKET' : 'PARTNER_FEE';
  return typedWallets.value.filter(
    (w) => w.consumable && (w.payable_order_types ?? []).includes(group) && w.status !== 'DISABLED',
  );
});

/** 赠送金只能抵平台收入部分；充值单、违约账单不能用 */
const giftUsable = computed(() => {
  const d = detail.value;
  if (!d || isPenalty(d) || String(d.type).toUpperCase() === 'WALLET_TOPUP') return false;
  return paySource.value === 'MAIN';
});

async function preparePay() {
  payError.value = '';
  paySource.value = 'MAIN';
  payUseGift.value = true;
  try {
    const [w, t] = await Promise.all([fetchBillingWallet(), fetchTypedWallets().catch(() => [])]);
    payWallet.value = w;
    typedWallets.value = t;
  } catch {
    // 余额取不到也能付，后端会校验
  }
}

async function payInline() {
  const d = detail.value;
  if (!d) return;
  paying.value = true;
  payError.value = '';
  try {
    detail.value = await payBillingOrderWith(d.order_no, { use_gift: giftUsable.value && payUseGift.value, source: paySource.value });
    ElMessage.success(isPenalty(d) ? '已补缴' : '支付成功');
    load();
  } catch (e) {
    payError.value = billingErrorText(e, '支付失败，请稍后重试');
  } finally {
    paying.value = false;
  }
}

// ---------- 市场订单：对公转账 ----------
const transferring = ref(false);
const transfer = ref<Api.Billing.Recharge | null>(null);
/** 平台没填收款账户时不给「改用对公转账」按钮（product/32 C1） */
const bankOn = ref(false);
fetchBillingChannels()
  .then((list) => {
    bankOn.value = list.some((c) => c.code === 'BANK_TRANSFER' && c.enabled);
  })
  .catch(() => undefined);

async function startTransfer() {
  const d = detail.value;
  if (!d) return;
  transferring.value = true;
  payError.value = '';
  try {
    transfer.value = await startMarketOrderTransfer(d.order_no);
  } catch (e) {
    payError.value = billingErrorText(e, '生成转账单失败，请稍后重试');
  } finally {
    transferring.value = false;
  }
}

function openMarket(o: Api.Billing.Order) {
  if (o.market_path) router.push(o.market_path).catch(() => {});
}

watch(detailVisible, (v) => {
  if (!v) transfer.value = null;
});

function pay(o: Api.Billing.Order) {
  if (isInlinePay(o)) {
    // 伙伴订单：打开详情，在抽屉里选付款来源
    openDetail(o);
    return;
  }
  detailVisible.value = false;
  openCheckout({ orderNo: o.order_no });
}

async function cancel(o: Api.Billing.Order) {
  try {
    await ElMessageBox.confirm(`确定取消订单 ${o.order_no}？取消后如需购买请重新下单。`, '取消订单', {
      type: 'warning',
      confirmButtonText: '取消订单',
      cancelButtonText: '再想想',
    });
  } catch {
    return;
  }
  try {
    await cancelBillingOrder(o.order_no);
    ElMessage.success('订单已取消');
    detailVisible.value = false;
    load();
  } catch (e) {
    ElMessage.error(billingErrorText(e, '取消失败'));
  }
}

const invoice = computed(() => {
  const d = detail.value;
  if (!d) return null;
  return {
    title: d.invoice?.title ?? d.invoice_title ?? null,
    tax_no: d.invoice?.tax_no ?? d.invoice_tax_no ?? null,
    tax_rate: d.invoice?.tax_rate ?? d.invoice_tax_rate ?? null,
    status: d.invoice?.status ?? d.invoice_status ?? null,
  };
});

function taxRateText(v: number | string | null | undefined) {
  if (v === null || v === undefined || v === '') return '—';
  const n = Number(v);
  if (!Number.isFinite(n)) return String(v);
  return `${n <= 1 ? Math.round(n * 10000) / 100 : n}%`;
}
</script>

<template>
  <section class="od">
    <div class="od__head">
      <ElSelect v-model="status" placeholder="全部状态" clearable style="width: 150px">
        <ElOption v-for="(m, k) in ORDER_STATUS" :key="k" :label="m.label" :value="k" />
      </ElSelect>
      <ElSelect v-model="category" placeholder="全部类别" clearable style="width: 150px">
        <ElOption v-for="c in CATEGORY_OPTIONS" :key="c.value" :label="c.label" :value="c.value" />
      </ElSelect>
      <span class="od__tip">待支付的订单超时会自动关闭；金额以订单详情为准</span>
    </div>

    <ElTable v-loading="loading" :data="list" :empty-text="error || '暂无订单'" stripe @row-click="(row: Api.Billing.Order) => openDetail(row)">
      <ElTableColumn label="订单号" prop="order_no" min-width="180" />
      <ElTableColumn label="内容" min-width="180">
        <template #default="{ row }">{{ titleOf(row) }}</template>
      </ElTableColumn>
      <ElTableColumn label="金额" width="130" align="right">
        <template #default="{ row }">
          <div>{{ formatCents(row.amount_cents) }}</div>
          <div v-if="dueText(row)" class="od__due">{{ dueText(row) }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="状态" width="120">
        <template #default="{ row }">
          <ElTag v-if="isPenalty(row) && row.penalty" :type="penaltyStatus(row).tone" size="small" effect="light">{{ penaltyStatus(row).label }}</ElTag>
          <ElTag v-else :type="statusOf(ORDER_STATUS, row.status).tone" size="small" effect="light">{{ statusOf(ORDER_STATUS, row.status).label }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="下单时间" width="170">
        <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
      </ElTableColumn>
      <ElTableColumn label="操作" width="150" fixed="right">
        <template #default="{ row }">
          <template v-if="canPay(row) || canCancel(row)">
            <ElButton v-if="canPay(row)" link type="primary" @click.stop="pay(row)">{{ isPenalty(row) ? '去补缴' : '去支付' }}</ElButton>
            <ElButton v-if="canCancel(row)" link @click.stop="cancel(row)">取消</ElButton>
          </template>
          <ElButton v-else link type="primary" @click.stop="openDetail(row)">详情</ElButton>
        </template>
      </ElTableColumn>
    </ElTable>
    <ElPagination
      v-if="total > PAGE_SIZE"
      v-model:current-page="page"
      class="od__pager"
      layout="total, prev, pager, next"
      :page-size="PAGE_SIZE"
      :total="total"
    />

    <ElDrawer v-model="detailVisible" title="订单详情" size="440px">
      <ElSkeleton v-if="detailLoading && !detail" :rows="6" animated />
      <template v-else-if="detail">
        <div class="od-d__status">
          <ElTag :type="statusOf(ORDER_STATUS, detail.status).tone" effect="light">{{ statusOf(ORDER_STATUS, detail.status).label }}</ElTag>
          <strong>{{ formatCents(detail.amount_cents) }}</strong>
        </div>
        <dl class="od-d__list">
          <div><dt>订单号</dt><dd>{{ detail.order_no }}</dd></div>
          <div><dt>内容</dt><dd>{{ titleOf(detail) }}</dd></div>
          <div v-if="detail.qty && detail.qty > 1"><dt>数量</dt><dd>{{ detail.qty }}</dd></div>
          <div><dt>下单时间</dt><dd>{{ formatDateTime(detail.created_at) }}</dd></div>
          <div v-if="detail.paid_at"><dt>支付时间</dt><dd>{{ formatDateTime(detail.paid_at) }}</dd></div>
          <div v-if="detail.channel"><dt>支付方式</dt><dd>{{ CHANNEL_NAMES[String(detail.channel)] ?? detail.channel }}</dd></div>
          <div v-if="detail.cash_cents || detail.gift_cents">
            <dt>扣款构成</dt>
            <dd>现金 {{ formatCents(detail.cash_cents ?? 0) }} · 赠送金 {{ formatCents(detail.gift_cents ?? 0) }}</dd>
          </div>
          <div v-if="detail.paid_typed_cents"><dt>钱包支付</dt><dd>{{ formatCents(detail.paid_typed_cents) }}（{{ detail.paid_wallet_code }}）</dd></div>
          <div v-if="isPending(detail) && detail.pay_expires_at"><dt>支付截止</dt><dd>{{ formatDateTime(detail.pay_expires_at) }}</dd></div>
          <div v-if="isMarket(detail) && detail.market_order_no"><dt>市场订单</dt><dd>{{ detail.market_order_no }}</dd></div>
          <div v-if="isMarket(detail) && detail.refunded_cents"><dt>已退款</dt><dd>{{ formatCents(detail.refunded_cents) }}（按原支付方式退回）</dd></div>
          <div v-if="isMarket(detail) && detail.refund_pending_cents"><dt>退款审批中</dt><dd>{{ formatCents(detail.refund_pending_cents) }}</dd></div>
          <div v-if="isPartner(detail) && isPending(detail) && detail.due_cents !== undefined">
            <dt>{{ isPenalty(detail) ? '待缴' : '待付' }}</dt>
            <dd><b>{{ formatCents(detail.due_cents) }}</b></dd>
          </div>
        </dl>

        <template v-if="isPenalty(detail) && detail.penalty">
          <h4 class="od-d__h">违约账单 <ElTag :type="penaltyStatus(detail).tone" size="small" effect="light">{{ penaltyStatus(detail).label }}</ElTag></h4>
          <dl class="od-d__list">
            <div v-if="detail.penalty.reason"><dt>原因</dt><dd>{{ detail.penalty.reason }}</dd></div>
            <div><dt>冻结余额</dt><dd>{{ formatCents(detail.penalty.frozen_cash_cents) }}</dd></div>
            <div v-if="detail.penalty.frozen_typed_cents">
              <dt>冻结钱包</dt>
              <dd>{{ formatCents(detail.penalty.frozen_typed_cents) }}（{{ detail.penalty.typed_wallet_code }}）</dd>
            </div>
            <div><dt>不足待缴</dt><dd>{{ formatCents(detail.penalty.arrears_cents) }}</dd></div>
            <div v-if="detail.penalty.appeal_ends_at"><dt>申诉截止</dt><dd>{{ formatDateTime(detail.penalty.appeal_ends_at) }}</dd></div>
          </dl>
          <ElAlert
            v-if="String(detail.penalty.status).toUpperCase() === 'FROZEN'"
            type="warning"
            :closable="false"
            show-icon
            title="申诉期内金额只冻结不扣除；如有异议请在伙伴中心提交申诉。申诉期满后执行扣除，不足部分需补缴。"
          />
        </template>

        <template v-if="isMarket(detail) && detail.market_lines?.length">
          <h4 class="od-d__h">
            应用明细
            <ElButton v-if="detail.market_path" link type="primary" size="small" @click="openMarket(detail)">到应用市场查看</ElButton>
          </h4>
          <ul class="od-d__lines">
            <li v-for="l in detail.market_lines" :key="l.line_no">
              <span>{{ l.title || `第 ${l.line_no} 项` }}<small v-if="l.refunded_cents" class="od-d__refund">已退 {{ formatCents(l.refunded_cents) }}</small></span>
              <b>{{ formatCents(l.alloc_cents) }}</b>
            </li>
          </ul>
        </template>

        <template v-if="detail.lines?.length">
          <h4 class="od-d__h">金额明细</h4>
          <ul class="od-d__lines">
            <li v-for="(l, i) in detail.lines" :key="i">
              <span>{{ l.label }}</span>
              <b>{{ formatCents(l.amount_cents) }}</b>
            </li>
          </ul>
        </template>

        <h4 class="od-d__h">开票信息 <small>在「发票」页按订单申请开票</small> <ElButton v-if="detail.status === 'PAID'" link type="primary" size="small" @click="detailVisible = false; goTab('invoice')">去开票</ElButton></h4>
        <dl class="od-d__list is-muted">
          <div><dt>发票抬头</dt><dd>{{ invoice?.title || '—' }}</dd></div>
          <div><dt>税号</dt><dd>{{ invoice?.tax_no || '—' }}</dd></div>
          <div><dt>税率</dt><dd>{{ taxRateText(invoice?.tax_rate) }}</dd></div>
          <div><dt>开票状态</dt><dd>{{ INVOICE_STATUS_TEXT[invoice?.status || 'NONE'] ?? invoice?.status }}</dd></div>
        </dl>

        <div v-if="isInlinePay(detail) && canPay(detail)" class="od-d__pay">
          <h4 class="od-d__h">付款方式</h4>
          <ElRadioGroup v-model="paySource" class="od-d__src">
            <ElRadio value="MAIN">
              企业余额
              <small v-if="payWallet">（现金 {{ formatCents(payWallet.cash_cents) }} · 赠送金 {{ formatCents(payWallet.gift_cents) }}）</small>
            </ElRadio>
            <ElRadio v-for="w in typedOptions" :key="w.wallet_code" :value="`TYPED:${w.wallet_code}`">
              {{ w.name }}
              <small>（可用 {{ formatCents(w.balance_cents) }}）</small>
            </ElRadio>
          </ElRadioGroup>
          <div v-if="giftUsable" class="od-d__gift">
            <ElSwitch v-model="payUseGift" size="small" />
            <span>使用赠送金（只能抵平台服务费部分）</span>
          </div>
          <p v-if="hasWalletLines" class="od-d__hint">含转入钱包的款项（如保证金），只能用企业余额支付</p>
          <p v-if="isPenalty(detail)" class="od-d__hint">违约金补缴只能使用企业现金余额</p>
          <template v-if="isMarket(detail)">
            <p v-if="detail.has_marketplace" class="od-d__hint">含第三方直销商品，暂不支持余额或钱包支付</p>
            <p v-if="detail.transfer_reviewing" class="od-d__hint">转账回单审核中，审核通过后自动完成支付</p>
            <div v-else-if="!detail.has_marketplace && bankOn" class="od-d__gift">
              <ElButton size="small" :loading="transferring" @click="startTransfer">改用对公转账</ElButton>
              <span>到账审核通过后自动付款</span>
            </div>
            <dl v-if="transfer" class="od-d__list">
              <div><dt>转账单号</dt><dd>{{ transfer.recharge_no }}</dd></div>
              <div><dt>金额</dt><dd>{{ formatCents(transfer.amount_cents) }}</dd></div>
              <template v-if="transfer.payee">
                <div><dt>户名</dt><dd>{{ transfer.payee.account_name || '—' }}</dd></div>
                <div><dt>开户行</dt><dd>{{ transfer.payee.bank_name || '—' }}</dd></div>
                <div><dt>账号</dt><dd>{{ transfer.payee.account_no || '—' }}</dd></div>
                <div><dt>附言</dt><dd>{{ transfer.payee.memo || transfer.recharge_no }}</dd></div>
              </template>
              <div><dt>下一步</dt><dd>转账后到「钱包 · 充值记录」上传回单</dd></div>
            </dl>
          </template>
          <p v-if="payError" class="od-d__err">{{ payError }}</p>
        </div>

        <div v-if="canPay(detail) || canCancel(detail)" class="od-d__actions">
          <ElButton v-if="canCancel(detail)" @click="cancel(detail)">取消订单</ElButton>
          <template v-if="canPay(detail)">
            <ElButton v-if="isInlinePay(detail)" type="primary" :loading="paying" :disabled="isMarket(detail) && detail.has_marketplace" @click="payInline">
              {{ isPenalty(detail) ? '确认补缴' : '确认支付' }} {{ formatCents(detail.due_cents ?? detail.amount_cents) }}
            </ElButton>
            <ElButton v-else type="primary" @click="pay(detail)">去支付</ElButton>
          </template>
        </div>
      </template>
    </ElDrawer>
  </section>
</template>

<style scoped lang="scss">
@use './pc.scss' as *;

.od {
  @include pc-card;

  padding: 16px 20px 20px;

  &__head {
    display: flex;
    align-items: center;
    gap: 14px;
    margin-bottom: 12px;
  }

  &__tip {
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }

  &__pager {
    justify-content: flex-end;
    margin-top: 14px;
  }

  &__due {
    font-size: 12px;
    color: var(--el-color-danger);
  }

  :deep(.el-table__row) {
    cursor: pointer;
  }
}

.od-d {
  &__status {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding-bottom: 14px;
    border-bottom: 1px solid var(--el-border-color-lighter);

    strong {
      font-size: 24px;
      font-weight: 700;
    }
  }

  &__list {
    margin: 0;

    div {
      display: flex;
      padding: 8px 0;
      font-size: 13px;
    }

    dt {
      width: 80px;
      flex-shrink: 0;
      color: var(--el-text-color-secondary);
    }

    dd {
      margin: 0;
      flex: 1;
      word-break: break-all;
      color: var(--el-text-color-primary);
    }

    &.is-muted dd {
      color: var(--el-text-color-secondary);
    }
  }

  &__h {
    margin: 18px 0 6px;
    font-size: 14px;

    small {
      margin-left: 6px;
      font-size: 12px;
      font-weight: 400;
      color: var(--el-text-color-secondary);
    }
  }

  &__lines {
    margin: 0;
    padding: 0;
    list-style: none;

    li {
      display: flex;
      justify-content: space-between;
      padding: 5px 0;
      font-size: 13px;
    }
  }

  &__actions {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
    margin-top: 24px;
  }

  &__src {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 6px;

    small {
      color: var(--el-text-color-secondary);
    }
  }

  &__gift {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-top: 10px;
    font-size: 13px;
  }

  &__hint {
    margin: 8px 0 0;
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }

  &__refund {
    margin-left: 6px;
    font-size: 12px;
    color: var(--el-color-warning);
  }

  &__err {
    margin: 8px 0 0;
    font-size: 13px;
    color: var(--el-color-danger);
  }
}
</style>
