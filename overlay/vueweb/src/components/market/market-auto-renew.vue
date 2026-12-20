<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElButton, ElCheckbox, ElDialog, ElMessage, ElMessageBox, ElTag } from 'element-plus';
import { fetchAutoRenew, setAutoRenew } from '@/service/api/market';
import { formatCents, formatDate, formatDateTime } from '@/components/market/market-utils';
import { handleMarketError, resolveMarketError } from '@/components/market/use-market-error';

/**
 * 自动续费（开关 auto_renew）：默认关。开启要看清「每期最多扣多少、什么时候提醒、什么时候扣、怎么关」并勾选同意；
 * 涨价或换周期后状态变「需要重新同意」，不会扣款。关闭随时可以，平台把功能关掉以后也能关。
 */
defineOptions({ name: 'MarketAutoRenew' });

const props = defineProps<{ licenseId: number; canFinance: boolean }>();
const emit = defineEmits<{ changed: [] }>();

const info = ref<Api.Market.AutoRenew | null>(null);
const busy = ref(false);
const consentOpen = ref(false);
const agree = ref(false);

async function load() {
  try {
    info.value = await fetchAutoRenew(props.licenseId);
  } catch {
    info.value = null; // 读不到就不显示这一块，不影响授权详情
  }
}

watch(() => props.licenseId, load, { immediate: true });

const on = computed(() => info.value?.status === 'ON');
const needConsent = computed(() => info.value?.status === 'NEEDS_CONSENT');
const visible = computed(() => Boolean(info.value && (info.value.available || info.value.status !== 'OFF')));

const RUN: Record<string, string> = {
  REMINDED: '已提醒，等待扣款',
  CHARGING: '扣款处理中',
  CHARGED: '已续费',
  FAILED: '没扣成，会再试',
  GAVE_UP: '没有续成，请手动续费',
  PRICE_CHANGED: '价格有变化，没有扣款',
  CANCELLED: '已关闭，没有扣款',
  SKIPPED: '已手动续过，跳过',
};

function openConsent() {
  agree.value = false;
  consentOpen.value = true;
}

async function enable() {
  if (!info.value || info.value.current_max_cents === null || info.value.current_max_cents === undefined) return;
  busy.value = true;
  try {
    info.value = await setAutoRenew(props.licenseId, { on: true, agree: agree.value, max_cents: info.value.current_max_cents });
    consentOpen.value = false;
    ElMessage.success('已开启自动续费');
    emit('changed');
  } catch (e) {
    if (resolveMarketError(e)?.code === 'PRICE_CHANGED') {
      ElMessage.warning('价格刚有变化，请按新的金额重新确认');
      agree.value = false;
      await load();
    } else {
      handleMarketError(e, '开启失败');
    }
  } finally {
    busy.value = false;
  }
}

async function disable() {
  const ok = await ElMessageBox.confirm('关闭后到期不会自动扣款，到期前请记得手动续费。', '关闭自动续费', { type: 'warning', confirmButtonText: '关闭自动续费', cancelButtonText: '先不关' })
    .then(() => true)
    .catch(() => false);
  if (!ok) return;
  busy.value = true;
  try {
    info.value = await setAutoRenew(props.licenseId, { on: false });
    ElMessage.success('已关闭自动续费');
    emit('changed');
  } catch (e) {
    handleMarketError(e, '关闭失败');
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <div v-if="visible && info" class="mkar">
    <div class="mkar__row">
      <span>自动续费</span>
      <ElTag size="small" :type="on ? 'success' : needConsent ? 'warning' : 'info'">{{ on ? '已开启' : needConsent ? '需要重新同意' : '未开启' }}</ElTag>
      <span class="mkar__grow" />
      <ElButton v-if="!on && canFinance && info.available" size="small" type="primary" plain @click="openConsent">{{ needConsent ? '查看并重新同意' : '开启' }}</ElButton>
      <ElButton v-if="on || needConsent" size="small" :loading="busy" @click="disable">关闭</ElButton>
    </div>
    <p v-if="on" class="mk-muted">
      每期最多扣 {{ formatCents(info.agreed_max_cents) }}；{{ formatDate(info.remind_at ?? '') }} 起提醒，{{ formatDateTime(info.charge_at ?? '') }} 后从企业余额扣款。
    </p>
    <p v-else-if="needConsent" class="mk-muted">续费价格或周期有变化，没有扣款。重新同意之前不会自动扣。</p>
    <p v-else-if="!canFinance" class="mk-muted">开启自动续费需要财务权限。</p>
    <ul v-if="info.runs?.length" class="mkar__runs">
      <li v-for="r in info.runs" :key="r.period_end">
        <span>{{ formatDate(r.period_end) }} 到期那一期</span>
        <span class="mk-muted">{{ RUN[r.status] ?? r.status }}{{ r.order_no ? ` · ${r.order_no}` : '' }}{{ r.last_error ? ` · ${r.last_error}` : '' }}</span>
      </li>
    </ul>

    <ElDialog v-model="consentOpen" title="开启自动续费" width="480px" append-to-body>
      <ul class="mkar__terms">
        <li>
          每 {{ info.period_months }} 个月续一次，每期最多扣 <b>{{ formatCents(info.current_max_cents) }}</b>
          <template v-if="(info.current_pay_cents ?? 0) < (info.current_max_cents ?? 0)">（现在有优惠，预计扣 {{ formatCents(info.current_pay_cents) }}）</template>
        </li>
        <li>从企业余额扣，不会扣银行卡或微信、支付宝。</li>
        <li>到期前 {{ info.remind_days }} 天发站内信提醒，到期前 {{ info.charge_days }} 天扣款；提醒之后至少隔 24 小时才会扣。</li>
        <li>余额不够会通知你，隔天再试，最多试 {{ info.max_attempts }} 次。</li>
        <li>涨价或换了周期不会自动扣，要你重新同意。</li>
        <li>随时可以在这里关闭。</li>
      </ul>
      <ElAlert type="info" :closable="false" title="默认不开启；不开启也会在到期前提醒你手动续费。" />
      <ElCheckbox v-model="agree" class="mt-10px">我已看清以上内容，同意开启自动续费</ElCheckbox>
      <template #footer>
        <ElButton @click="consentOpen = false">取消</ElButton>
        <ElButton type="primary" :disabled="!agree" :loading="busy" @click="enable">同意并开启</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mkar {
  margin-top: 12px;
  padding: 10px 12px;
  border-radius: 8px;
  border: 1px solid var(--el-border-color-lighter);
  font-size: 13px;

  &__row {
    display: flex;
    align-items: center;
    gap: 8px;
  }

  &__grow {
    flex: 1;
  }

  &__runs {
    margin: 8px 0 0;
    padding: 0;
    list-style: none;

    li {
      display: flex;
      justify-content: space-between;
      gap: 12px;
      padding: 3px 0;
      font-size: 12px;
    }
  }

  &__terms {
    margin: 0 0 12px;
    padding-left: 18px;
    line-height: 1.9;
  }
}
</style>
