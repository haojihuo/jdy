<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElButton, ElDialog, ElIcon } from 'element-plus';
import { Box, Coin, Lock, Odometer, Timer, Top, WarningFilled } from '@element-plus/icons-vue';
import { router } from '@/router';
import { fetchBillingOverview } from '@/service/api/billing';
import { fetchPointsOverview } from '@/service/api/points';
import { editionName, formatCents, formatNum, formatQty, meterMeta, usagePercent } from './billing-format';
import type { BillingDialogPayload } from './billing-guard';

/**
 * 全局「额度不足」对话框（由 billing-guard.ts 用独立的小 app 挂到 body 上，所以这里直接用 router 单例跳转）。
 * 按钮去向：升级套餐 → ?tab=plans，购买资源包 → ?tab=packs，充值 → ?tab=wallet&action=recharge。
 * 没有财务权限的人（D8）看不到购买 / 充值按钮，只给「查看用量」和一句「请联系超级管理员」。
 * 财务权限按「确认有」才算有（复核 P2-19）：概览没取到 / 取失败一律当没有，购买按钮宁可不显示。
 * 金额只在有财务权限、且服务端真给了金额字段时显示（复核 P2-18）：非财务的人服务端按 D8 不给金额，不能显示成 ¥0.00。
 */
defineOptions({ name: 'BillingQuotaDialog' });

const props = defineProps<{ payload: BillingDialogPayload }>();
const emit = defineEmits<{ closed: [] }>();

const visible = ref(true);
/** null = 不知道（还在取 / 取失败）：按「没有权限」处理，不显示购买 / 充值按钮（fail closed） */
const finance = ref<boolean | null>(null);
const loading = ref(true);
/** FXQ：点数不够时现在可用多少（和费用中心「点数」页同一个数）；null = 没取到，按回包里的上限 − 已用估 */
const pointsAvailable = ref<number | null>(null);

onMounted(async () => {
  if (String(props.payload.data?.meter ?? '') === 'points') {
    fetchPointsOverview(true)
      .then((p) => {
        if (p && !p.unlimited) pointsAvailable.value = Math.max(0, Number(p.available ?? 0));
      })
      .catch(() => undefined);
  }
  try {
    const o = await fetchBillingOverview();
    finance.value = o.viewer?.finance ?? Boolean(o.wallet);
  } catch {
    finance.value = null;
  } finally {
    loading.value = false;
  }
});

const isFinance = computed(() => finance.value === true);

function isAmount(v: unknown): boolean {
  return v !== null && v !== undefined && v !== '' && Number.isFinite(Number(v));
}

const d = computed(() => props.payload.data);
const meterKey = computed(() => String(d.value.meter ?? ''));
const meter = computed(() => meterMeta(meterKey.value, { name: d.value.name as string | undefined, unit: d.value.unit as string | undefined }));
const upgradeTo = computed(() => (d.value.upgrade_to ? editionName(String(d.value.upgrade_to)) : ''));

/** FXQ：统一点数冻结被拒（data.points = 这一次要冻结多少点）。说清楚要多少、有多少、差多少，主按钮去「点数」页买点 */
function pointsView(limit: number, used: number) {
  const need = Math.max(0, Number(d.value.points ?? d.value.need ?? 0));
  const have = pointsAvailable.value ?? Math.max(0, limit - used);
  const short = Math.max(0, need - have);
  return {
    icon: Odometer,
    tone: 'warn',
    title: '点数不够',
    text: `这次要 ${formatNum(need)} 点，现在可用 ${formatNum(have)} 点${short > 0 ? `，还差 ${formatNum(short)} 点` : ''}。买点数或升级套餐（每月赠送更多点）后再点一次就能接着做；这次没有扣点。`,
    progress: null,
    upgrade: true,
    pack: true,
    recharge: false,
    primary: 'pack',
  };
}

const view = computed(() => {
  const p = props.payload;
  switch (p.code) {
    case 'QUOTA_EXCEEDED': {
      const limit = Number(d.value.limit ?? 0);
      const used = Number(d.value.used ?? 0);
      if (meterKey.value === 'points') return pointsView(limit, used);
      return {
        icon: Odometer,
        tone: 'warn',
        title: `${meter.value.name}额度不足`,
        text:
          limit === 0
            ? `当前套餐不包含「${meter.value.name}」。`
            : `「${meter.value.name}」已用 ${formatQty(meterKey.value, used, meter.value.unit)}，上限 ${formatQty(meterKey.value, limit, meter.value.unit)}${
                d.value.need ? `，本次还需要 ${formatQty(meterKey.value, Number(d.value.need), meter.value.unit)}` : ''
              }。`,
        progress: limit > 0 ? usagePercent(used, limit) : null,
        upgrade: true,
        pack: Boolean(meter.value.pack),
        recharge: Boolean(d.value.can_overage),
        primary: meter.value.pack ? 'pack' : 'upgrade',
      };
    }
    case 'INSUFFICIENT_BALANCE':
      return {
        icon: Coin,
        tone: 'warn',
        title: '账户余额不足',
        text:
          isFinance.value && isAmount(d.value.need_cents) && isAmount(d.value.balance_cents)
            ? `本次需要 ${formatCents(Number(d.value.need_cents))}，当前可用余额 ${formatCents(Number(d.value.balance_cents))}。充值到账后即可继续使用。`
            : '账户余额不足，暂时无法继续使用。请联系企业的财务管理员充值，到账后即可继续使用。',
        progress: null,
        upgrade: true,
        pack: false,
        recharge: true,
        primary: 'recharge',
      };
    case 'FEATURE_NOT_IN_PLAN': {
      const name = String(d.value.name ?? '') || '该功能';
      return {
        icon: Lock,
        tone: 'info',
        title: '当前套餐未开通此功能',
        text: `「${name}」不在当前套餐内${upgradeTo.value ? `，升级到${upgradeTo.value}即可使用` : '，升级套餐后即可使用'}。已有数据仍可正常查看。`,
        progress: null,
        upgrade: true,
        pack: false,
        recharge: false,
        primary: 'upgrade',
      };
    }
    case 'CONCURRENCY_LIMIT':
      return {
        icon: Timer,
        tone: 'info',
        title: '同时运行的任务已达上限',
        text: `当前套餐最多同时运行 ${formatQty(meterKey.value, Number(d.value.limit ?? 0), meter.value.unit)}「${meter.value.name}」。请等正在运行的任务结束后再试，或升级套餐提高上限。`,
        progress: null,
        upgrade: true,
        pack: false,
        recharge: false,
        primary: 'none',
      };
    default:
      return {
        icon: WarningFilled,
        tone: 'bad',
        title: '计费服务暂时不可用',
        text: '为保证账目准确，较大的任务（AI 生成系统、页面助手、批量生成单据）暂时无法发起，请稍后再试。日常的小操作不受影响。',
        progress: null,
        upgrade: false,
        pack: false,
        recharge: false,
        primary: 'none',
      };
  }
});

const showActions = computed(() => isFinance.value);

function close() {
  visible.value = false;
}

function go(tab: string, extra?: Record<string, string>) {
  close();
  router.push({ name: 'plan-center' as never, query: { tab, ...extra } }).catch(() => undefined);
}

function goUpgrade() {
  go('plans', d.value.upgrade_to ? { edition: String(d.value.upgrade_to) } : undefined);
}
function goPack() {
  go('packs', meterKey.value ? { meter: meterKey.value } : undefined);
}
function goRecharge() {
  go('wallet', { action: 'recharge' });
}
function goUsage() {
  go('usage', meterKey.value ? { meter: meterKey.value } : undefined);
}
</script>

<template>
  <ElDialog v-model="visible" width="440px" align-center append-to-body class="billing-quota-dialog" :show-close="true" @closed="emit('closed')">
    <template #header>
      <div class="bq-head">
        <span class="bq-head__icon" :class="`is-${view.tone}`"><ElIcon><component :is="view.icon" /></ElIcon></span>
        <span class="bq-head__title">{{ view.title }}</span>
      </div>
    </template>

    <p class="bq-text">{{ view.text }}</p>
    <div v-if="view.progress !== null" class="bq-bar"><i :style="{ width: `${Math.max(view.progress, 4)}%` }" /></div>
    <p v-if="payload.message && payload.code === 'BILLING_UNAVAILABLE'" class="bq-sub">{{ payload.message }}</p>
    <p v-if="!loading && !showActions && view.upgrade" class="bq-sub">升级套餐、购买资源包和充值需要财务权限，请联系企业超级管理员处理。</p>

    <template #footer>
      <div class="bq-foot">
        <ElButton v-if="meterKey && payload.code === 'QUOTA_EXCEEDED'" text @click="goUsage">查看用量</ElButton>
        <span class="bq-foot__spacer" />
        <template v-if="showActions">
          <ElButton v-if="view.recharge" :type="view.primary === 'recharge' ? 'primary' : 'default'" :icon="Coin" @click="goRecharge">充值</ElButton>
          <ElButton v-if="view.pack" :type="view.primary === 'pack' ? 'primary' : 'default'" :icon="Box" @click="goPack">{{ meterKey === 'points' ? '买点数' : '购买资源包' }}</ElButton>
          <ElButton v-if="view.upgrade" :type="view.primary === 'upgrade' ? 'primary' : 'default'" :icon="Top" @click="goUpgrade">升级套餐</ElButton>
        </template>
        <ElButton v-if="!showActions || !view.upgrade || view.primary === 'none'" :type="view.upgrade && showActions ? 'default' : 'primary'" @click="close">
          我知道了
        </ElButton>
      </div>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.bq-head {
  display: flex;
  align-items: center;
  gap: 10px;

  &__icon {
    display: grid;
    place-items: center;
    width: 34px;
    height: 34px;
    border-radius: 10px;
    font-size: 18px;

    &.is-warn {
      background: var(--el-color-warning-light-9);
      color: var(--el-color-warning);
    }

    &.is-info {
      background: var(--el-color-primary-light-9);
      color: var(--el-color-primary);
    }

    &.is-bad {
      background: var(--el-color-danger-light-9);
      color: var(--el-color-danger);
    }
  }

  &__title {
    font-size: 16px;
    font-weight: 600;
    color: var(--el-text-color-primary);
  }
}

.bq-text {
  margin: 0;
  line-height: 1.7;
  color: var(--el-text-color-regular);
}

.bq-sub {
  margin: 10px 0 0;
  font-size: 12px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
}

.bq-bar {
  height: 6px;
  margin-top: 12px;
  overflow: hidden;
  border-radius: 99px;
  background: var(--el-fill-color);

  i {
    display: block;
    height: 100%;
    border-radius: inherit;
    background: var(--el-color-danger);
  }
}

.bq-foot {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;

  &__spacer {
    flex: 1;
  }

  :deep(.el-button + .el-button) {
    margin-left: 0;
  }
}
</style>
