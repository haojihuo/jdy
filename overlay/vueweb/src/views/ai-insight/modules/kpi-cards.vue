<script setup lang="ts">
import { computed } from 'vue';
import { ElTooltip } from 'element-plus';
import { formatNumber } from '../utils/format';

/**
 * 回答里的 jdy:kpi 块：一排指标卡（标签 / 大数字 / 单位 / 环比变化）。
 * verified 由服务端标记：这个数字能在查询结果里找到。
 */
export interface KpiItem {
  label: string;
  value: string | number;
  unit?: string | null;
  delta?: string | null;
  trend?: 'up' | 'down' | 'flat' | null;
  verified?: boolean;
}

const props = defineProps<{ items: KpiItem[] }>();

const ARROWS: Record<string, string> = { up: '↑', down: '↓' };

const cards = computed(() =>
  props.items.slice(0, 6).map((it) => ({
    ...it,
    display: typeof it.value === 'number' ? formatNumber(it.value) : String(it.value ?? '—'),
    arrow: ARROWS[it.trend ?? ''] ?? '',
  })),
);
</script>

<template>
  <div class="ai-kpi" :class="`ai-kpi--${Math.min(cards.length, 4)}`">
    <div v-for="(c, i) in cards" :key="i" class="ai-kpi__card">
      <div class="ai-kpi__label">
        <span>{{ c.label }}</span>
        <ElTooltip v-if="c.verified" content="已与查询结果核对" placement="top">
          <span class="ai-kpi__verified" aria-label="已核对" />
        </ElTooltip>
      </div>
      <div class="ai-kpi__value">
        <span class="ai-kpi__num">{{ c.display }}</span>
        <span v-if="c.unit" class="ai-kpi__unit">{{ c.unit }}</span>
      </div>
      <div v-if="c.delta" class="ai-kpi__delta" :class="c.trend ? `is-${c.trend}` : ''">
        <span v-if="c.arrow" class="ai-kpi__arrow">{{ c.arrow }}</span>
        {{ c.delta }}
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.ai-kpi {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));
  gap: 10px;
  margin: 10px 0 12px;
}

.ai-kpi__card {
  padding: 12px 14px 10px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 10px;
  background: linear-gradient(180deg, #fafbff 0%, #fff 100%);
}

.ai-kpi__label {
  display: flex;
  align-items: center;
  gap: 6px;
  color: var(--el-text-color-secondary);
  font-size: 12.5px;
  line-height: 1.4;
}

.ai-kpi__verified {
  display: inline-block;
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #10b981;
}

.ai-kpi__value {
  display: flex;
  align-items: baseline;
  gap: 4px;
  margin-top: 4px;
}

.ai-kpi__num {
  font-size: 24px;
  font-weight: 650;
  font-variant-numeric: tabular-nums;
  letter-spacing: -0.3px;
  color: #1f2a44;
}

.ai-kpi__unit {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.ai-kpi__delta {
  margin-top: 4px;
  font-size: 12px;
  font-variant-numeric: tabular-nums;
  color: var(--el-text-color-secondary);

  &.is-up {
    color: #e8590c;
  }

  &.is-down {
    color: #0f9d75;
  }
}

.ai-kpi__arrow {
  margin-right: 2px;
}
</style>
