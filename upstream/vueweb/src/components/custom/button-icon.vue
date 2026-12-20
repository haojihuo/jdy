<script setup lang="ts">
import type { Placement } from 'element-plus';
import { twMerge } from 'tailwind-merge';

defineOptions({
  name: 'ButtonIcon',
  inheritAttrs: false,
});

interface Props {
  /** Button class */
  class?: string;
  /** Local svg icon name */
  localIcon?: string;
  /** Tooltip content */
  tooltipContent?: string;
  /** Tooltip placement */
  tooltipPlacement?: Placement;
  zIndex?: number;
}

const props = withDefaults(defineProps<Props>(), {
  class: '',
  localIcon: '',
  tooltipContent: '',
  tooltipPlacement: 'bottom',
  zIndex: 98,
});

const DEFAULT_CLASS = 'h-[36px] text-icon';
</script>

<template>
  <ElTooltip
    :placement="tooltipPlacement"
    :content="tooltipContent"
    :z-index="zIndex"
    :disabled="!tooltipContent"
  >
    <ElButton
      text
      quaternary
      :aria-label="tooltipContent || undefined"
      :class="twMerge(DEFAULT_CLASS, props.class)"
      v-bind="$attrs"
    >
      <!-- jdy2-audit: Z-181 button aria-label：只有图标的按钮把提示文字同时作为读屏名称 -->
      <div class="flex-center gap-8px text-lg">
        <slot>
          <SvgIcon :local-icon="localIcon" />
        </slot>
      </div>
    </ElButton>
  </ElTooltip>
</template>
