<script setup lang="ts">
import { ElIcon } from 'element-plus';
import { Select } from '@element-plus/icons-vue';
import type { PayMethodOption } from './billing-format';

/**
 * 支付方式卡片（收银台、充值共用）。没开通的渠道由 resolveChannels 过滤掉，不会出现在这里。
 */
defineOptions({ name: 'BillingPayMethods' });

defineProps<{ options: PayMethodOption[] }>();
const model = defineModel<string>({ required: true });

const MARK: Record<string, { text: string; color: string }> = {
  BALANCE: { text: '余', color: '#4d6bfe' },
  BANK_TRANSFER: { text: '转', color: '#13a8c2' },
  WECHAT_PAY: { text: '微', color: '#1aad19' },
  ALIPAY: { text: '支', color: '#1677ff' },
  HUIFU: { text: '扫', color: '#f08c00' },
};

function pick(o: PayMethodOption) {
  if (o.enabled) model.value = o.code;
}
</script>

<template>
  <div class="pm-list" role="radiogroup">
    <button
      v-for="o in options"
      :key="o.code"
      type="button"
      role="radio"
      class="pm-item"
      :aria-checked="model === o.code"
      :aria-disabled="!o.enabled"
      :class="{ 'is-active': model === o.code && o.enabled, 'is-disabled': !o.enabled }"
      @click="pick(o)"
    >
      <span class="pm-item__mark" :style="{ '--c': MARK[o.code]?.color ?? '#8a8f99' }">{{ MARK[o.code]?.text ?? o.name.slice(0, 1) }}</span>
      <span class="pm-item__text">
        <span class="pm-item__name">
          {{ o.name }}
          <em v-if="!o.enabled">暂不可用</em>
        </span>
        <span class="pm-item__desc">{{ o.desc }}</span>
      </span>
      <span v-if="o.extra" class="pm-item__extra">{{ o.extra }}</span>
      <ElIcon v-if="model === o.code && o.enabled" class="pm-item__check"><Select /></ElIcon>
    </button>
  </div>
</template>

<style scoped lang="scss">
.pm-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.pm-item {
  display: flex;
  align-items: center;
  gap: 12px;
  width: 100%;
  padding: 10px 14px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 10px;
  background: var(--el-bg-color);
  text-align: left;
  cursor: pointer;
  transition:
    border-color 0.15s,
    background 0.15s;

  &:hover:not(.is-disabled) {
    border-color: var(--el-color-primary-light-5);
  }

  &.is-active {
    border-color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
  }

  &.is-disabled {
    cursor: not-allowed;
    opacity: 0.6;
  }

  &__mark {
    display: grid;
    place-items: center;
    width: 30px;
    height: 30px;
    flex-shrink: 0;
    border-radius: 8px;
    background: var(--c);
    color: #fff;
    font-size: 14px;
    font-weight: 700;
  }

  &__text {
    display: flex;
    flex-direction: column;
    gap: 2px;
    flex: 1;
    min-width: 0;
  }

  &__name {
    font-size: 14px;
    font-weight: 600;
    color: var(--el-text-color-primary);

    em {
      margin-left: 6px;
      padding: 1px 6px;
      border-radius: 4px;
      background: var(--el-fill-color);
      color: var(--el-text-color-secondary);
      font-size: 11px;
      font-style: normal;
      font-weight: 400;
    }
  }

  &__desc {
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }

  &__extra {
    font-size: 13px;
    color: var(--el-text-color-regular);
    font-variant-numeric: tabular-nums;
  }

  &__check {
    color: var(--el-color-primary);
    font-size: 16px;
  }
}
</style>
