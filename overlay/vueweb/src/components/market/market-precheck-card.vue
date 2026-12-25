<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton, ElIcon, ElSkeleton } from 'element-plus';
import { CircleCheckFilled, CircleCloseFilled, Refresh, WarningFilled } from '@element-plus/icons-vue';
import { BILLING_DIALOG_CODES, type BillingDialogPayload, handleBillingError } from '@/components/billing/billing-guard';
import { precheckMarketProduct } from '@/service/api/market';
import MarketUsageTable from './market-usage-table.vue';
import { marketErrorText } from './use-market-error';

/**
 * 可安装性预检卡片（M1 §6.6「装到我这儿行不行」、M3 §4.2）。
 *
 * 两种用法：
 *   1. 传 code + skuId（+ target）：自己调 POST /market/products/{code}/precheck，sku / 目标变了自动重查；
 *   2. 传 result：只展示（确认订单页用确认单里带回的 precheck）。
 * 逐项绿 / 黄 / 红；额度项（key 以 quota 开头，data 内嵌 billing 402）点「去处理」直接弹已上线的「额度不足」对话框；
 * 依赖项带 fix_url（「一起买依赖」→ 依赖商品详情）。
 * `badge` 模式只出一行徽标：「可直接安装」/「还差：系统名额 1 个」。
 */
defineOptions({ name: 'MarketPrecheckCard' });

const props = withDefaults(
  defineProps<{
    code?: string | null;
    skuId?: number | null;
    target?: Api.Market.InstallTarget | null;
    result?: Api.Market.Precheck | null;
    badge?: boolean;
    title?: string;
  }>(),
  { code: null, skuId: null, target: null, result: null, badge: false, title: '可安装性预检' },
);

const emit = defineEmits<{ checked: [r: Api.Market.Precheck | null] }>();

const router = useRouter();
const loading = ref(false);
const error = ref('');
const own = ref<Api.Market.Precheck | null>(null);

const data = computed(() => props.result ?? own.value);
const errors = computed(() => (data.value?.items ?? []).filter((i) => i.level === 'error'));
const warns = computed(() => (data.value?.items ?? []).filter((i) => i.level !== 'error'));
const ok = computed(() => Boolean(data.value?.ok));
const usage = computed(() => (data.value?.usage?.rows?.length ? data.value.usage : null));

const badgeText = computed(() => {
  if (loading.value) return '正在检查能否安装…';
  if (error.value) return '暂时无法检查，安装时会再检查';
  if (!data.value) return '';
  if (ok.value) return warns.value.length ? `可以安装（${warns.value.length} 项提醒）` : '可直接安装';
  const first = errors.value[0]?.msg ?? '';
  return `还差：${first}${errors.value.length > 1 ? ` 等 ${errors.value.length} 项` : ''}`;
});

async function run() {
  if (props.result || !props.code || !props.skuId) return;
  loading.value = true;
  error.value = '';
  try {
    own.value = await precheckMarketProduct(props.code, { sku_id: props.skuId, target: props.target });
    emit('checked', own.value);
  } catch (e) {
    own.value = null;
    error.value = marketErrorText(e, '预检失败');
    emit('checked', null);
  } finally {
    loading.value = false;
  }
}

watch(
  () => [props.code, props.skuId, JSON.stringify(props.target ?? null)],
  () => {
    run();
  },
  { immediate: true },
);

function isQuota(i: Api.Market.PrecheckItem) {
  return i.key.startsWith('quota');
}

function fix(i: Api.Market.PrecheckItem) {
  if (isQuota(i)) {
    const d = (i.data ?? {}) as Record<string, any>;
    const code = typeof d.code === 'string' && (BILLING_DIALOG_CODES as readonly string[]).includes(d.code) ? d.code : 'QUOTA_EXCEEDED';
    const payload: BillingDialogPayload = { code: code as BillingDialogPayload['code'], message: i.msg, data: (d.data as Record<string, unknown>) ?? d };
    handleBillingError(payload);
    return;
  }
  if (i.fix_url) router.push(i.fix_url).catch(() => undefined);
}

defineExpose({ run });
</script>

<template>
  <div v-if="badge" class="mpk-badge" :class="{ 'is-ok': ok && !loading, 'is-bad': !ok && data && !loading, 'is-idle': loading || error }">
    <ElIcon>
      <CircleCheckFilled v-if="ok && !loading" />
      <CircleCloseFilled v-else-if="data && !loading" />
      <WarningFilled v-else />
    </ElIcon>
    <span>{{ badgeText }}</span>
  </div>

  <section v-else class="mpk">
    <header class="mpk__head">
      <strong>{{ title }}</strong>
      <span v-if="data && !loading" class="mpk__sum" :class="ok ? 'is-ok' : 'is-bad'">{{ ok ? '检查通过' : `${errors.length} 项未通过` }}</span>
      <span class="mpk__spacer" />
      <ElButton v-if="!result && code" link size="small" :icon="Refresh" :loading="loading" @click="run">重新检查</ElButton>
    </header>
    <ElSkeleton v-if="loading && !data" :rows="2" animated />
    <p v-else-if="error" class="mpk__error">{{ error }}</p>
    <MarketUsageTable v-if="usage && !error" :usage="usage" />
    <ul v-if="data && !error" class="mpk__list">
      <li v-if="!data.items.length" class="is-ok">
        <ElIcon><CircleCheckFilled /></ElIcon>
        <span>用量、功能和依赖都够，可以直接安装</span>
      </li>
      <li v-for="(i, idx) in data.items" :key="idx" :class="i.level === 'error' ? 'is-bad' : 'is-warn'">
        <ElIcon>
          <CircleCloseFilled v-if="i.level === 'error'" />
          <WarningFilled v-else />
        </ElIcon>
        <span class="mpk__msg">{{ i.msg }}</span>
        <ElButton v-if="isQuota(i) || i.fix_url" link type="primary" size="small" @click="fix(i)">
          {{ isQuota(i) ? '升级套餐 / 购买资源包' : i.key.startsWith('dependency') ? '一起买依赖' : '去解决' }}
        </ElButton>
      </li>
    </ul>
  </section>
</template>

<style scoped lang="scss">
.mpk-badge {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 4px 10px;
  border-radius: 14px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
  background: var(--el-fill-color-light);

  &.is-ok {
    color: var(--el-color-success);
    background: var(--el-color-success-light-9);
  }

  &.is-bad {
    color: var(--el-color-danger);
    background: var(--el-color-danger-light-9);
  }
}

.mpk {
  padding: 14px 16px;
  border-radius: 10px;
  border: 1px solid var(--el-border-color-lighter);
  background: var(--el-fill-color-blank);

  &__head {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 8px;
    font-size: 14px;
  }

  &__sum {
    font-size: 12px;

    &.is-ok {
      color: var(--el-color-success);
    }

    &.is-bad {
      color: var(--el-color-danger);
    }
  }

  &__spacer {
    flex: 1;
  }

  &__error {
    margin: 0;
    font-size: 13px;
    color: var(--el-text-color-secondary);
  }

  &__list {
    display: flex;
    flex-direction: column;
    gap: 6px;
    margin: 0;
    padding: 0;
    list-style: none;

    li {
      display: flex;
      align-items: center;
      gap: 8px;
      font-size: 13px;

      &.is-ok .el-icon {
        color: var(--el-color-success);
      }

      &.is-bad .el-icon {
        color: var(--el-color-danger);
      }

      &.is-warn .el-icon {
        color: var(--el-color-warning);
      }
    }
  }

  &__msg {
    flex: 1;
    color: var(--el-text-color-regular);
  }
}
</style>
