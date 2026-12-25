<script setup lang="ts">
import { computed } from 'vue';
import { formatNum, formatQty, meterMeta, toneOf, unitText, usagePercent } from '@/components/billing/billing-format';

/**
 * 一个计量项的用量行：名称、已用 / 额度、进度条。
 * FLOW / STOCK 有进度条；CAP / RATE 只显示上限；-1 显示「不限」。资源包、赠送的剩余额度单独标出来。
 */
defineOptions({ name: 'PlanCenterMeterBar' });

const props = defineProps<{ meterKey: string; usage: Api.Billing.MeterUsage }>();

const meta = computed(() => meterMeta(props.meterKey, props.usage));
const unit = computed(() => unitText(props.meterKey, meta.value.unit));
const capLike = computed(() => meta.value.type === 'CAP' || meta.value.type === 'RATE');
const unlimited = computed(() => props.usage.limit < 0);
const extra = computed(() => Number(props.usage.pack_remaining ?? 0) + Number(props.usage.grant_remaining ?? 0));
const total = computed(() => (unlimited.value ? -1 : props.usage.limit + extra.value));
const used = computed(() => (props.usage.used === null || props.usage.used === undefined ? null : Number(props.usage.used)));
const percent = computed(() => (used.value === null ? 0 : usagePercent(used.value, total.value)));
const tone = computed(() => toneOf(percent.value));

const hint = computed(() => {
  if (capLike.value || unlimited.value || used.value === null) return '';
  if (total.value === 0) return '当前套餐不含此项';
  if (percent.value >= 100) return meta.value.type === 'FLOW' ? '本月已用完' : '已达上限，无法继续新增';
  return '';
});
</script>

<template>
  <div class="mb" :class="{ 'is-full': percent >= 100 && !unlimited && !capLike }">
    <div class="mb__top">
      <span class="mb__name">{{ meta.name }}</span>
      <span class="mb__value">
        <template v-if="capLike">
          <strong>{{ formatNum(usage.limit) }}</strong>
          <small>{{ unlimited ? '' : `${unit} 上限` }}</small>
        </template>
        <template v-else-if="used !== null">
          <strong>{{ formatNum(used) }}</strong>
          <small>/ {{ unlimited ? '不限' : formatQty(meterKey, total, meta.unit) }}</small>
        </template>
        <template v-else>
          <strong>未知</strong>
          <small>/ {{ unlimited ? '不限' : formatQty(meterKey, total, meta.unit) }}</small>
        </template>
      </span>
    </div>
    <div v-if="!capLike" class="mb__bar" :class="[`is-${tone}`, { 'is-inf': unlimited || used === null }]">
      <i :style="{ width: `${unlimited || used === null ? 100 : Math.max(percent, used ? 3 : 0)}%` }" />
    </div>
    <div v-if="hint || (extra > 0 && !unlimited)" class="mb__foot">
      <span v-if="extra > 0 && !unlimited" class="mb__extra">含资源包 / 赠送 {{ formatQty(meterKey, extra, meta.unit) }}</span>
      <span v-if="hint" class="mb__hint">{{ hint }}</span>
    </div>
  </div>
</template>

<style scoped lang="scss">
@use './pc.scss' as *;

.mb {
  padding: 10px 0;

  &__top {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 8px;
    margin-bottom: 8px;
  }

  &__name {
    font-size: 13px;
    color: var(--el-text-color-regular);
  }

  &__value {
    white-space: nowrap;

    strong {
      font-size: 15px;
      font-weight: 600;
      color: var(--el-text-color-primary);
    }

    small {
      margin-left: 4px;
      font-size: 12px;
      color: var(--el-text-color-secondary);
    }
  }

  &__bar {
    @include pc-bar;
  }

  &__foot {
    display: flex;
    justify-content: space-between;
    gap: 8px;
    margin-top: 6px;
    font-size: 12px;
  }

  &__extra {
    color: var(--el-text-color-secondary);
  }

  &__hint {
    margin-left: auto;
    color: var(--el-color-danger);
  }

  &.is-full .mb__value strong {
    color: var(--el-color-danger);
  }
}
</style>
