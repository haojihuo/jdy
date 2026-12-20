<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { ElButton, ElOption, ElPagination, ElRadioButton, ElRadioGroup, ElSelect, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { Plus } from '@element-plus/icons-vue';
import {
  fetchBillingRecharges,
  fetchBillingTransactions,
  fetchBillingWallet,
  fetchTypedWalletTransactions,
  fetchTypedWallets,
} from '@/service/api/billing';
import {
  CHANNEL_NAMES,
  RECHARGE_STATUS,
  billingErrorText,
  centsNumber,
  formatCents,
  formatDateTime,
  statusOf,
} from '@/components/billing/billing-format';
import { usePlanCenter } from './context';

/**
 * 钱包：现金 / 赠送金余额，收支明细，充值记录（对公转账的充值单可以补传、重传回单）。
 * 现金可退（平台人工审核），赠送金不退（D6）——在余额卡片上直接说清楚，免得用户误会。
 */
defineOptions({ name: 'PlanCenterWalletTab' });

/*
 * 合作伙伴体系（product/13 H3、H11）：企业名下的类型化钱包（预存款、保证金……）只读展示余额和流水。
 * 充值 / 退款都由伙伴中心发起（建充值单后在「订单」里付），这里不给操作按钮；
 * 一家普通企业所有钱包都是 0 时整块不显示，免得给不相关的企业添噪音。
 */

const { openRecharge, revision } = usePlanCenter();

const wallet = ref<Api.Billing.WalletBalance | null>(null);
const walletError = ref('');
const view = ref<'tx' | 'recharge' | 'typed'>('tx');

const typedWallets = ref<Api.Billing.TypedWallet[]>([]);
const typedCode = ref('');
const ttLoading = ref(false);
const ttError = ref('');
const tt = ref<Api.Billing.TypedWalletTxn[]>([]);
const ttTotal = ref(0);
const ttPage = ref(1);

/** 有余额、冻结或应缴的钱包才显示 */
const shownTyped = computed(() =>
  typedWallets.value.filter((w) => w.available_cents || w.gift_cents || w.frozen_cents || w.required_cents),
);

const txLoading = ref(false);
const txError = ref('');
const tx = ref<Api.Billing.Transaction[]>([]);
const txTotal = ref(0);
const txPage = ref(1);

const rcLoading = ref(false);
const rcError = ref('');
const rc = ref<Api.Billing.Recharge[]>([]);
const rcTotal = ref(0);
const rcPage = ref(1);

const PAGE_SIZE = 20;

async function loadWallet() {
  walletError.value = '';
  try {
    wallet.value = await fetchBillingWallet();
  } catch (e) {
    walletError.value = billingErrorText(e, '余额加载失败');
  }
}

async function loadTx() {
  txLoading.value = true;
  txError.value = '';
  try {
    const p = await fetchBillingTransactions({ page: txPage.value, page_size: PAGE_SIZE });
    tx.value = p.items;
    txTotal.value = p.total;
  } catch (e) {
    txError.value = billingErrorText(e, '收支明细加载失败');
  } finally {
    txLoading.value = false;
  }
}

async function loadTyped() {
  try {
    typedWallets.value = await fetchTypedWallets();
  } catch {
    // billing 旧版本没有这个接口：当作没有类型化钱包
    typedWallets.value = [];
  }
  if (!shownTyped.value.some((w) => w.wallet_code === typedCode.value)) typedCode.value = shownTyped.value[0]?.wallet_code ?? '';
  if (view.value === 'typed' && !typedCode.value) view.value = 'tx';
}

async function loadTt() {
  if (!typedCode.value) return;
  ttLoading.value = true;
  ttError.value = '';
  try {
    const p = await fetchTypedWalletTransactions(typedCode.value, { page: ttPage.value, page_size: PAGE_SIZE });
    tt.value = p.items;
    ttTotal.value = p.total;
  } catch (e) {
    ttError.value = billingErrorText(e, '钱包流水加载失败');
  } finally {
    ttLoading.value = false;
  }
}

function loadView(v: typeof view.value) {
  if (v === 'tx') loadTx();
  else if (v === 'recharge') loadRc();
  else loadTt();
}

const BUCKET_NAMES: Record<string, string> = { AVAILABLE: '可用', GIFT: '赠送', FROZEN: '冻结' };

async function loadRc() {
  rcLoading.value = true;
  rcError.value = '';
  try {
    const p = await fetchBillingRecharges({ page: rcPage.value, page_size: PAGE_SIZE });
    rc.value = p.items;
    rcTotal.value = p.total;
  } catch (e) {
    rcError.value = billingErrorText(e, '充值记录加载失败');
  } finally {
    rcLoading.value = false;
  }
}

function refreshAll() {
  loadWallet();
  loadTyped();
  loadView(view.value);
}

onMounted(refreshAll);
watch(revision, refreshAll);
watch(view, loadView);
watch(txPage, loadTx);
watch(rcPage, loadRc);
watch(ttPage, loadTt);
watch(typedCode, () => {
  if (ttPage.value === 1) loadTt();
  else ttPage.value = 1;
});

const total = computed(() => (wallet.value ? wallet.value.cash_cents + wallet.value.gift_cents : 0));

function accountName(a?: string) {
  const k = String(a ?? '').toUpperCase().replace(/^COMPANY_/, '');
  if (k === 'GIFT') return '赠送金';
  if (k === 'CASH') return '现金';
  if (k === 'FROZEN') return '冻结';
  return a || '—';
}

/** 微信 / 支付宝还没付的单：可以回来继续扫码 */
function canContinue(r: Api.Billing.Recharge) {
  return ['WECHAT_PAY', 'ALIPAY'].includes(String(r.channel).toUpperCase()) && String(r.status).toUpperCase() === 'PENDING';
}

function canUpload(r: Api.Billing.Recharge) {
  return String(r.channel).toUpperCase() === 'BANK_TRANSFER' && ['PENDING', 'REVIEWING', 'REJECTED'].includes(String(r.status).toUpperCase());
}
</script>

<template>
  <div class="wl">
    <div class="wl-cards">
      <section class="wl-card is-main">
        <div class="wl-card__label">可用余额</div>
        <div class="wl-card__num"><em>¥</em>{{ wallet ? centsNumber(total) : '—' }}</div>
        <p class="wl-card__desc">{{ walletError || '用于购买套餐、资源包，以及「余额续用」时的超额扣费' }}</p>
        <ElButton type="primary" round :icon="Plus" class="wl-card__btn" @click="openRecharge()">充值</ElButton>
      </section>
      <section class="wl-card">
        <div class="wl-card__label">现金</div>
        <div class="wl-card__num is-small">{{ formatCents(wallet?.cash_cents) }}</div>
        <p class="wl-card__desc">充值所得；如需退款可联系平台，审核后原路退回</p>
      </section>
      <section class="wl-card">
        <div class="wl-card__label">赠送金</div>
        <div class="wl-card__num is-small">{{ formatCents(wallet?.gift_cents) }}</div>
        <p class="wl-card__desc">平台赠送；扣费时可优先使用，不可退款</p>
      </section>
      <section v-if="wallet?.frozen_cents || wallet?.pending_cents" class="wl-card">
        <div class="wl-card__label">冻结 / 待扣</div>
        <div class="wl-card__num is-small">{{ formatCents((wallet?.frozen_cents ?? 0) + (wallet?.pending_cents ?? 0)) }}</div>
        <p class="wl-card__desc">退款审核中的冻结金额，以及余额续用尚未结算的应付</p>
      </section>
    </div>

    <div v-if="shownTyped.length" class="wl-cards">
      <section v-for="w in shownTyped" :key="w.wallet_code" class="wl-card">
        <div class="wl-card__label">
          {{ w.name }}
          <ElTag size="small" effect="plain" :type="w.nature === 'DEPOSIT' ? 'warning' : 'primary'">{{ w.nature === 'DEPOSIT' ? '押金' : '预存' }}</ElTag>
        </div>
        <div class="wl-card__num is-small">{{ formatCents(w.available_cents + w.gift_cents) }}</div>
        <p class="wl-card__desc">
          <template v-if="w.gift_cents">其中赠送 {{ formatCents(w.gift_cents) }}；</template>
          <template v-if="w.frozen_cents">冻结 {{ formatCents(w.frozen_cents) }}；</template>
          <template v-if="w.required_cents">应缴 {{ formatCents(w.required_cents) }}<span v-if="w.shortfall_cents" class="wl-short">，还差 {{ formatCents(w.shortfall_cents) }}</span>；</template>
          {{ w.description || (w.consumable ? '可用于支付伙伴年费等订单' : '不可用于消费') }}
        </p>
      </section>
    </div>

    <section class="wl-list">
      <div class="wl-list__head">
        <ElRadioGroup v-model="view">
          <ElRadioButton value="tx">收支明细</ElRadioButton>
          <ElRadioButton value="recharge">充值记录</ElRadioButton>
          <ElRadioButton v-if="shownTyped.length" value="typed">钱包流水</ElRadioButton>
        </ElRadioGroup>
        <ElSelect v-if="view === 'typed'" v-model="typedCode" style="width: 160px; margin-left: 12px">
          <ElOption v-for="w in shownTyped" :key="w.wallet_code" :label="w.name" :value="w.wallet_code" />
        </ElSelect>
      </div>

      <template v-if="view === 'typed'">
        <ElTable v-loading="ttLoading" :data="tt" :empty-text="ttError || '暂无流水'" stripe>
          <ElTableColumn label="时间" width="170">
            <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="类型" min-width="160">
            <template #default="{ row }">
              <div class="wl-title">{{ row.title || row.biz_type || '—' }}</div>
              <div v-if="row.biz_no" class="wl-sub">{{ row.biz_no }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="分类" width="90">
            <template #default="{ row }">{{ BUCKET_NAMES[row.bucket] ?? row.bucket }}</template>
          </ElTableColumn>
          <ElTableColumn label="金额" width="140" align="right">
            <template #default="{ row }">
              <span :class="row.change_cents >= 0 ? 'is-in' : 'is-out'">{{ formatCents(row.change_cents, { sign: true }) }}</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="备注" min-width="140" show-overflow-tooltip>
            <template #default="{ row }">{{ row.memo || '' }}</template>
          </ElTableColumn>
        </ElTable>
        <ElPagination
          v-if="ttTotal > PAGE_SIZE"
          v-model:current-page="ttPage"
          class="wl-pager"
          layout="total, prev, pager, next"
          :page-size="PAGE_SIZE"
          :total="ttTotal"
        />
      </template>

      <template v-else-if="view === 'tx'">
        <ElTable v-loading="txLoading" :data="tx" :empty-text="txError || '暂无收支记录'" stripe>
          <ElTableColumn label="时间" width="170">
            <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="类型" min-width="160">
            <template #default="{ row }">
              <div class="wl-title">{{ row.title || row.type || '—' }}</div>
              <div v-if="row.ref_no" class="wl-sub">{{ row.ref_no }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="账户" width="90">
            <template #default="{ row }">{{ accountName(row.account) }}</template>
          </ElTableColumn>
          <ElTableColumn label="金额" width="140" align="right">
            <template #default="{ row }">
              <span :class="row.amount_cents >= 0 ? 'is-in' : 'is-out'">{{ formatCents(row.amount_cents, { sign: true }) }}</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="余额" width="140" align="right">
            <template #default="{ row }">{{ formatCents(row.balance_after_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="备注" min-width="140" show-overflow-tooltip>
            <template #default="{ row }">{{ row.remark || '' }}</template>
          </ElTableColumn>
        </ElTable>
        <ElPagination
          v-if="txTotal > PAGE_SIZE"
          v-model:current-page="txPage"
          class="wl-pager"
          layout="total, prev, pager, next"
          :page-size="PAGE_SIZE"
          :total="txTotal"
        />
      </template>

      <template v-else>
        <ElTable v-loading="rcLoading" :data="rc" :empty-text="rcError || '暂无充值记录'" stripe>
          <ElTableColumn label="充值单号" min-width="170" prop="recharge_no" />
          <ElTableColumn label="金额" width="130" align="right">
            <template #default="{ row }">{{ formatCents(row.amount_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="方式" width="100">
            <template #default="{ row }">{{ CHANNEL_NAMES[row.channel] ?? row.channel }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="110">
            <template #default="{ row }">
              <ElTag :type="statusOf(RECHARGE_STATUS, row.status).tone" size="small" effect="light">{{ canContinue(row) ? '待付款' : statusOf(RECHARGE_STATUS, row.status).label }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="提交时间" width="170">
            <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="说明" min-width="160" show-overflow-tooltip>
            <template #default="{ row }">{{ row.reject_reason ? `驳回：${row.reject_reason}` : row.receipt_url || row.receipt_file_id ? '已上传回单' : '' }}</template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="130" fixed="right">
            <template #default="{ row }">
              <ElButton v-if="canUpload(row)" link type="primary" @click="openRecharge({ recharge: row })">
                {{ row.receipt_url || row.receipt_file_id ? '查看 / 重传回单' : '上传回单' }}
              </ElButton>
              <ElButton v-if="canContinue(row)" link type="primary" @click="openRecharge({ recharge: row })">继续付款</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
        <ElPagination
          v-if="rcTotal > PAGE_SIZE"
          v-model:current-page="rcPage"
          class="wl-pager"
          layout="total, prev, pager, next"
          :page-size="PAGE_SIZE"
          :total="rcTotal"
        />
      </template>
    </section>
  </div>
</template>

<style scoped lang="scss">
@use './pc.scss' as *;

.wl {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.wl-cards {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
  gap: 16px;
}

.wl-card {
  @include pc-card;

  display: flex;
  flex-direction: column;
  padding: 18px 20px;

  &.is-main {
    border: 0;
    background: linear-gradient(135deg, #4d6bfe 0%, #7c5cff 100%);
    color: #fff;

    .wl-card__label,
    .wl-card__desc {
      color: rgb(255 255 255 / 85%);
    }

    .wl-card__num {
      color: #fff;
    }
  }

  &__label {
    font-size: 13px;
    color: var(--el-text-color-secondary);
  }

  &__num {
    margin: 8px 0 6px;
    font-size: 30px;
    font-weight: 700;
    color: var(--el-text-color-primary);

    em {
      margin-right: 2px;
      font-size: 16px;
      font-style: normal;
    }

    &.is-small {
      font-size: 22px;
    }
  }

  &__desc {
    margin: 0;
    font-size: 12px;
    line-height: 1.5;
    color: var(--el-text-color-secondary);
  }

  &__btn {
    align-self: flex-start;
    margin-top: 14px;
    border: 0;
    background: #fff;
    color: #4d6bfe;
    font-weight: 600;
  }
}

.wl-list {
  @include pc-card;

  padding: 16px 20px 20px;

  &__head {
    display: flex;
    align-items: center;
    margin-bottom: 12px;
  }
}

.wl-short {
  color: var(--el-color-danger);
}

.wl-title {
  color: var(--el-text-color-primary);
}

.wl-sub {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.is-in {
  color: var(--el-color-success);
  font-weight: 600;
}

.is-out {
  color: var(--el-text-color-primary);
  font-weight: 600;
}

.wl-pager {
  justify-content: flex-end;
  margin-top: 14px;
}

</style>
