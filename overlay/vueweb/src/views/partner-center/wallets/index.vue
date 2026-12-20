<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElDialog,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInputNumber,
  ElMessage,
  ElPagination,
  ElProgress,
  ElSkeleton,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import BillingCheckout from '@/components/billing/billing-checkout.vue';
import { formatCents, formatDate, formatDateTime, yuanToCents } from '@/components/billing/billing-format';
import { PENALTY_STATUS, handlePartnerError, metaOf } from '@/components/partner';
import {
  createWalletTopup,
  fetchPartnerMe,
  fetchPartnerPenalties,
  fetchPartnerWalletTxns,
  fetchPartnerWallets,
} from '@/service/api/partner-core';

/**
 * 合作伙伴中心 · 伙伴钱包（契约 §8 partner-center_wallets；P1 §4、§9.2；Z4、Z5）。
 *
 * - 每种类型化钱包（预存款 PREPAID、保证金 DEPOSIT……，平台可配）一张卡：可用、赠送、冻结、应缴（进度）、欠款；
 * - 「充值」「补缴」：partner-service 调 billing 建 WALLET_TOPUP 订单（H1），返回订单号后用已上线的收银台付款
 *   （余额支付；余额不够先对公转账充值）——钱一律在 billing，本页不碰金额计算；
 * - 冻结中 / 待缴的违约账单（Z5）：申诉期内只冻结不划走；待缴的可直接补缴；申诉在「我的评分」（E 包）；
 * - 流水按钱包分页。
 * 能付款的人：企业超管、伙伴事务管理员、伙伴财务（其余人只读）。
 */
defineOptions({ name: 'PartnerCenterWallets' });

const router = useRouter();

const loading = ref(true);
const wallets = ref<Api.PartnerCore.Wallet[]>([]);
const penalties = ref<Api.PartnerCore.Penalty[]>([]);
const staffRoles = ref<Api.PartnerCore.StaffRole[]>([]);
const notPartner = ref(false);

const canPay = computed(() => staffRoles.value.some((r) => ['SUPER_ADMIN', 'PARTNER_ADMIN', 'FINANCE'].includes(r)));

async function load() {
  loading.value = true;
  try {
    const [me, ws] = await Promise.all([fetchPartnerMe(), fetchPartnerWallets()]);
    notPartner.value = !me.subject;
    staffRoles.value = me.staff_roles;
    wallets.value = ws;
    if (!activeCode.value || !ws.some((w) => w.code === activeCode.value)) activeCode.value = ws[0]?.code ?? '';
  } catch (e) {
    handlePartnerError(e, '钱包加载失败');
  } finally {
    loading.value = false;
  }
  fetchPartnerPenalties()
    .then((p) => {
      penalties.value = p;
    })
    .catch(() => {
      penalties.value = [];
    });
}

onMounted(load);

// ---------- 卡片 ----------

// X1（R3 P1-5）：后端 arrears_cents 就是 max(0, 应缴 − 可用)，再相加会把差额算两遍；补缴额只按应缴 − 可用算
function shortfall(w: Api.PartnerCore.Wallet): number {
  return Math.max(0, (w.required_cents ?? 0) - w.available_cents);
}

function requiredPercent(w: Api.PartnerCore.Wallet): number | null {
  const req = w.required_cents ?? 0;
  if (req <= 0) return null;
  return Math.min(100, Math.round((w.available_cents / req) * 100));
}

function natureName(w: Api.PartnerCore.Wallet) {
  if (w.nature === 'DEPOSIT') return '押金性质 · 不可消费';
  if (w.nature === 'PREPAID') return '预付性质 · 可支付年费与平台商品';
  return '';
}

// ---------- 充值 / 补缴 ----------

const topupVisible = ref(false);
const topupWallet = ref<Api.PartnerCore.Wallet | null>(null);
const topupPurpose = ref<'RECHARGE' | 'SHORTFALL'>('RECHARGE');
const topupYuan = ref<number>(0);
const topupSubmitting = ref(false);
const checkoutVisible = ref(false);
const checkoutOrder = ref<string | null>(null);

const minYuan = computed(() => {
  const w = topupWallet.value;
  if (!w) return 0.01;
  if (topupPurpose.value === 'SHORTFALL') return 0.01;
  return Math.max(0.01, (w.min_recharge_cents ?? 0) / 100);
});
const maxYuan = computed(() => {
  const max = topupWallet.value?.max_recharge_cents;
  return max && max > 0 ? max / 100 : Number.MAX_SAFE_INTEGER;
});

function openTopup(w: Api.PartnerCore.Wallet, purpose: 'RECHARGE' | 'SHORTFALL') {
  topupWallet.value = w;
  topupPurpose.value = purpose;
  topupYuan.value = purpose === 'SHORTFALL' ? shortfall(w) / 100 : Math.max(1000, (w.min_recharge_cents ?? 0) / 100);
  topupVisible.value = true;
}

async function submitTopup() {
  const w = topupWallet.value;
  if (!w) return;
  const cents = yuanToCents(topupYuan.value);
  if (cents <= 0) {
    ElMessage.warning('请输入金额');
    return;
  }
  topupSubmitting.value = true;
  try {
    const { order_no } = await createWalletTopup(w.code, cents, topupPurpose.value);
    topupVisible.value = false;
    checkoutOrder.value = order_no;
    checkoutVisible.value = true;
  } catch (e) {
    handlePartnerError(e, '下单失败');
  } finally {
    topupSubmitting.value = false;
  }
}

/**
 * 罚金是 billing 的应收（PENALTY），不走收银台单独付（H 的约定）：
 * 统一引导往保证金补缴，billing 入账时先冲欠款（P1 §4.4）。
 */
function payPenalty(_p: Api.PartnerCore.Penalty) {
  const deposit = wallets.value.find((w) => w.nature === 'DEPOSIT') ?? wallets.value[0];
  if (deposit) openTopup(deposit, 'SHORTFALL');
}

function onPaid() {
  checkoutVisible.value = false;
  ElMessage.success('支付成功，钱包余额稍后更新');
  setTimeout(() => {
    load();
    loadTxns();
  }, 1500);
}

/** 申诉按 E 的账单号（bill_no，PB 开头）走；billing 单号（PN）E 不认，没有 bill_no 的历史单不给申诉入口 */
function goAppeal(p: Api.PartnerCore.Penalty) {
  if (!p.bill_no) return;
  router.push({ name: 'partner-center_score' as never, query: { tab: 'appeals', penalty: p.bill_no } }).catch(() => undefined);
}

function goOrders() {
  router.push({ name: 'plan-center' as never, query: { tab: 'orders' } }).catch(() => undefined);
}

// ---------- 流水 ----------

const activeCode = ref('');
const txns = ref<Api.PartnerCore.WalletTxn[]>([]);
const txnTotal = ref(0);
const txnPage = ref(1);
const txnLoading = ref(false);

async function loadTxns() {
  if (!activeCode.value) return;
  txnLoading.value = true;
  try {
    const r = await fetchPartnerWalletTxns(activeCode.value, { page: txnPage.value, per_page: 15 });
    txns.value = r.items;
    txnTotal.value = r.total;
  } catch (e) {
    txns.value = [];
    txnTotal.value = 0;
    handlePartnerError(e, '流水加载失败', { silent: true });
  } finally {
    txnLoading.value = false;
  }
}

watch(activeCode, () => {
  txnPage.value = 1;
  loadTxns();
});
watch(txnPage, loadTxns);

// 已扣款但有欠款（E：EXECUTED + arrears_cents > 0）仍要显示，用来补缴
const openPenalties = computed(() =>
  penalties.value.filter(
    (p) => !['CANCELLED', 'OVERTURNED', 'REJECTED'].includes(p.status) && !(p.status === 'EXECUTED' && !(p.unpaid_cents ?? 0)),
  ),
);
</script>

<template>
  <div class="pp-page">
    <header class="pp-head">
      <div>
        <h2>伙伴钱包</h2>
        <p>预存款在伙伴期内只存不出，退出时转入企业余额；保证金退出后冻结 90 天再转入企业余额。所有伙伴相关退款一律退到企业余额。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" :loading="loading" @click="load">刷新</ElButton>
        <ElButton @click="goOrders">年费订单</ElButton>
      </div>
    </header>

    <ElAlert
      v-if="!loading && !notPartner && !canPay"
      type="info"
      :closable="false"
      show-icon
      title="你可以查看余额与流水；充值、补缴需要企业超管、伙伴事务管理员或伙伴财务办理。"
    />

    <ElSkeleton v-if="loading && !wallets.length" :rows="6" animated />
    <section v-else-if="notPartner" class="pp-card">
      <ElEmpty description="当前企业还不是合作伙伴" />
    </section>
    <section v-else-if="!wallets.length" class="pp-card">
      <ElEmpty description="暂无伙伴钱包：入驻流程到缴费节点或身份生效后自动开立" />
    </section>

    <template v-else>
      <div class="pp-grid">
        <article v-for="w in wallets" :key="w.code" class="pp-card wl">
          <div class="pp-card__head">
            <h3 class="pp-card__title">{{ w.name }} <small>{{ natureName(w) }}</small></h3>
            <ElTag v-if="w.hold_until" type="warning" size="small">冻结至 {{ formatDate(w.hold_until) }}</ElTag>
          </div>
          <div class="wl__main">
            <span class="pp-muted">可用</span>
            <strong class="pp-money">{{ formatCents(w.available_cents) }}</strong>
          </div>
          <dl class="pp-kv">
            <div v-if="(w.gift_cents ?? 0) > 0">
              <dt>赠送（只能消费）</dt>
              <dd class="pp-money">{{ formatCents(w.gift_cents) }}</dd>
            </div>
            <div>
              <dt>冻结</dt>
              <dd class="pp-money">{{ formatCents(w.frozen_cents) }}</dd>
            </div>
            <div v-if="(w.required_cents ?? 0) > 0">
              <dt>应缴</dt>
              <dd class="pp-money">{{ formatCents(w.required_cents) }}</dd>
            </div>
            <div v-if="shortfall(w) > 0">
              <dt>差额</dt>
              <dd class="pp-money wl__bad">{{ formatCents(shortfall(w)) }}</dd>
            </div>
          </dl>
          <div v-if="requiredPercent(w) !== null" class="wl__req">
            <ElProgress
              :percentage="requiredPercent(w) ?? 0"
              :status="(requiredPercent(w) ?? 0) >= 100 ? 'success' : 'warning'"
              :stroke-width="8"
              :format="() => ((requiredPercent(w) ?? 0) >= 100 ? '已达标' : `差 ${formatCents(shortfall(w))}`)"
            />
          </div>
          <div v-if="canPay" class="pp-actions">
            <ElButton v-if="shortfall(w) > 0" type="danger" @click="openTopup(w, 'SHORTFALL')">补缴 {{ formatCents(shortfall(w)) }}</ElButton>
            <ElButton v-if="w.can_recharge !== false" :type="shortfall(w) > 0 ? 'default' : 'primary'" @click="openTopup(w, 'RECHARGE')">充值</ElButton>
          </div>
        </article>
      </div>

      <section v-if="openPenalties.length" class="pp-card">
        <div class="pp-card__head">
          <h3 class="pp-card__title">违约账单 <small>申诉期内只冻结、不划走；期满或申诉驳回后按「企业余额 → 保证金」扣款，不够的挂待缴</small></h3>
        </div>
        <ElTable :data="openPenalties" size="small">
          <ElTableColumn prop="penalty_no" label="账单号" min-width="150" />
          <ElTableColumn label="金额" width="120">
            <template #default="{ row }">
              <span class="pp-money">{{ formatCents(row.amount_cents) }}</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="原因" min-width="200" show-overflow-tooltip>
            <template #default="{ row }">{{ row.violation_type ? `${row.violation_type}：` : '' }}{{ row.reason }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="130">
            <template #default="{ row }">
              <ElTag :type="metaOf(PENALTY_STATUS, row.status).type" size="small">{{ metaOf(PENALTY_STATUS, row.status).label }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="冻结 / 待缴" width="160">
            <template #default="{ row }">
              <span class="pp-money">{{ formatCents(row.frozen_cents ?? 0) }} / {{ formatCents(row.unpaid_cents ?? 0) }}</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="申诉截止" width="120">
            <template #default="{ row }">{{ formatDate(row.appeal_until) }}</template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="150" fixed="right">
            <template #default="{ row }">
              <ElButton v-if="row.bill_no && (row.status === 'APPEALING' || row.status === 'FROZEN')" link type="primary" @click="goAppeal(row)">申诉</ElButton>
              <ElButton v-if="canPay && (row.unpaid_cents ?? 0) > 0" link type="danger" @click="payPenalty(row)">补缴</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </section>

      <section class="pp-card">
        <div class="pp-card__head">
          <h3 class="pp-card__title">流水</h3>
        </div>
        <ElTabs v-model="activeCode">
          <ElTabPane v-for="w in wallets" :key="w.code" :label="w.name" :name="w.code" />
        </ElTabs>
        <ElTable v-loading="txnLoading" :data="txns" size="small" empty-text="暂无流水">
          <ElTableColumn label="时间" width="160">
            <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="类型" width="140">
            <template #default="{ row }">{{ row.type_name || row.type }}</template>
          </ElTableColumn>
          <ElTableColumn label="金额" width="140" align="right">
            <template #default="{ row }">
              <span class="pp-money" :class="row.amount_cents < 0 ? 'wl__out' : 'wl__in'">{{ formatCents(row.amount_cents, { sign: true }) }}</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="余额" width="140" align="right">
            <template #default="{ row }">
              <span class="pp-money">{{ row.balance_cents === null || row.balance_cents === undefined ? '—' : formatCents(row.balance_cents) }}</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="说明" min-width="200" show-overflow-tooltip>
            <template #default="{ row }">{{ row.remark || row.ref_no || '' }}</template>
          </ElTableColumn>
        </ElTable>
        <div v-if="txnTotal > 15" class="wl__pager">
          <ElPagination v-model:current-page="txnPage" :page-size="15" :total="txnTotal" layout="prev, pager, next, total" small />
        </div>
      </section>
    </template>

    <ElDialog v-model="topupVisible" :title="topupPurpose === 'SHORTFALL' ? `补缴${topupWallet?.name ?? ''}` : `${topupWallet?.name ?? ''}充值`" width="440px" align-center>
      <ElForm label-width="80px" @submit.prevent>
        <ElFormItem label="金额（元）">
          <ElInputNumber v-model="topupYuan" :min="minYuan" :max="maxYuan" :precision="2" :step="1000" controls-position="right" class="w-full" />
        </ElFormItem>
        <p class="pp-muted wl__tip">
          <template v-if="topupPurpose === 'SHORTFALL'">补缴时先冲抵欠款，再补足应缴额；补足后「保证金不足 / 欠费」标记自动解除。</template>
          <template v-else-if="topupWallet?.min_recharge_cents">单笔最低 {{ formatCents(topupWallet.min_recharge_cents) }}。</template>
          提交后生成订单，在收银台用企业余额支付（余额不够可先对公转账充值）。
        </p>
      </ElForm>
      <template #footer>
        <ElButton @click="topupVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="topupSubmitting" @click="submitTopup">去支付</ElButton>
      </template>
    </ElDialog>

    <BillingCheckout v-model="checkoutVisible" :order-no="checkoutOrder" @paid="onPaid" />
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss';

.wl {
  &__main {
    display: flex;
    align-items: baseline;
    gap: 10px;
    margin-bottom: 12px;

    strong {
      font-size: 26px;
      font-weight: 700;
      color: var(--el-text-color-primary);
    }
  }

  &__req {
    margin-top: 12px;
  }

  &__bad,
  &__out {
    color: var(--el-color-danger);
  }

  &__in {
    color: var(--el-color-success);
  }

  &__pager {
    display: flex;
    justify-content: flex-end;
    margin-top: 12px;
  }

  &__tip {
    margin: 0;
    line-height: 1.7;
  }
}
</style>
