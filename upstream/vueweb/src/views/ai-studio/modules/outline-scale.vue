<script setup lang="ts">
import { computed } from 'vue';
import type { AiOutlineScale, AiOutlineSize } from '@/service/api/ai-studio';
import { scaleOptionText, scaleOptions } from './outline-extra';

/**
 * 目录确认卡上的规模三档（product/45 S6）：标准（默认，按行业完整体系）/ 精简 / 完整。
 * 每档写清建几张表单、生成后约几个页面（含看板和统计页）、约多少点、几分钟。
 * 点了别的档只重新规划目录这一段；点数不够标准档时服务端已经先按精简规划，并在 reason 里说明。
 */
defineOptions({ name: 'AiStudioOutlineScale' });

const props = defineProps<{ scale?: AiOutlineScale | null; busy?: boolean }>();
const emit = defineEmits<{ choose: [size: AiOutlineSize] }>();

const options = computed(() => scaleOptions(props.scale));

function choose(size: AiOutlineSize) {
  if (props.busy || size === props.scale?.current) return;
  emit('choose', size);
}
</script>

<template>
  <div v-if="options.length" class="scale">
    <div class="scale__title">规模</div>
    <p v-if="scale?.reason" class="scale__reason">{{ scale.reason }}</p>
    <button
      v-for="option in options"
      :key="option.size"
      type="button"
      class="scale__item"
      :class="{ 'is-current': option.size === scale?.current, 'is-short': !option.enough }"
      :disabled="busy"
      :aria-pressed="option.size === scale?.current"
      @click="choose(option.size)"
    >
      <span class="scale__label">{{ option.label }}<em v-if="option.size === 'standard'">（推荐）</em></span>
      <span class="scale__text">{{ scaleOptionText(option) }}</span>
      <span v-if="!option.enough" class="scale__tag">点数不够</span>
    </button>
    <p class="scale__tip">换一档会按那一档重新规划目录，只花规划目录的点数。</p>
  </div>
</template>

<style scoped lang="scss">
.scale {
  margin-top: 8px;
  font-size: 13px;
  line-height: 1.6;
}

.scale__title {
  margin-bottom: 4px;
  color: var(--el-text-color-secondary);
}

.scale__reason {
  margin: 0 0 6px;
  padding: 6px 10px;
  border-radius: 6px;
  background: var(--el-color-warning-light-9);
  color: var(--el-color-warning-dark-2);
}

.scale__item {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 6px;
  width: 100%;
  margin-top: 4px;
  padding: 6px 10px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  background: none;
  color: var(--el-text-color-regular);
  font: inherit;
  text-align: left;
  cursor: pointer;

  &.is-current {
    border-color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
    cursor: default;
  }

  &:disabled {
    cursor: not-allowed;
    opacity: 0.6;
  }
}

.scale__label {
  font-weight: 600;
  color: var(--el-text-color-primary);

  em {
    font-style: normal;
    font-weight: 400;
    color: var(--el-text-color-secondary);
  }
}

.scale__tag {
  color: var(--el-color-warning-dark-2);
}

.scale__tip {
  margin: 4px 0 0;
  color: var(--el-text-color-placeholder);
  font-size: 12px;
}
</style>
