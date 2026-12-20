<script setup lang="ts">
import type { AiStudioPlanCounts } from '@/service/api/ai-studio';
import { LEGEND, countParts, countTotal } from './plan-model';

/** 图例 + 总数，固定在原型弹窗顶部（不跟着滚） */
defineOptions({ name: 'AiStudioPreviewLegend' });

defineProps<{ counts: AiStudioPlanCounts | null; forms: number }>();
</script>

<template>
  <div class="legend" aria-label="图例">
    <span v-for="item in LEGEND" :key="item.tone" class="legend__item">
      <span v-if="item.shape === 'arrow'" class="legend__arrow" />
      <span v-else class="legend__box" :class="`is-${item.tone}`" />
      <b :class="`tx-${item.tone}`">{{ item.label }}</b>
    </span>
    <span v-if="counts" class="legend__sum">
      这次动 {{ forms }} 张，共 {{ countTotal(counts) }} 处：
      <template v-for="(part, i) in countParts(counts, true)" :key="part.text">
        <template v-if="i"> · </template><b :class="`tx-${part.tone}`">{{ part.text }}</b>
      </template>
    </span>
  </div>
</template>

<style scoped lang="scss">
.legend {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 16px;
  padding: 10px 20px;
  border-top: 1px solid var(--el-border-color-lighter);
  border-bottom: 1px solid var(--el-border-color-lighter);
  background: #fafbfc;
  font-size: 13px;
}

.legend__item {
  display: flex;
  align-items: center;
  gap: 6px;

  b {
    font-weight: 600;
  }

  .tx-rel {
    font-weight: 400;
    color: var(--el-text-color-regular);
  }
}

.legend__box {
  width: 26px;
  height: 16px;
  border: 2px solid;
  border-radius: 3px;

  &.is-add {
    border-color: var(--plan-add);
    background: var(--plan-add-soft);
  }

  &.is-mod {
    border-color: var(--plan-mod);
    background: var(--plan-mod-soft);
  }

  &.is-del {
    border-color: var(--plan-del);
    background: var(--plan-del-soft);
  }

  &.is-rel {
    border-style: dashed;
    border-color: var(--plan-rel);
    background: var(--plan-rel-soft);
  }

  &.is-pend {
    border-style: dashed;
    border-color: var(--plan-pend);
    background: var(--plan-pend-soft);
  }
}

.legend__arrow {
  position: relative;
  width: 30px;
  height: 0;
  border-top: 3px dashed var(--plan-move);

  &::after {
    position: absolute;
    top: -7px;
    right: -2px;
    border: 5px solid transparent;
    border-left: 8px solid var(--plan-move);
    content: '';
  }
}

.legend__sum {
  margin-left: auto;
  color: var(--el-text-color-regular);
}

.tx-add {
  color: var(--plan-add);
}

.tx-mod {
  color: var(--plan-mod);
}

.tx-del {
  color: var(--plan-del);
}

.tx-move {
  color: var(--plan-move);
}

.tx-pend {
  color: var(--plan-pend-text);
}
</style>
