<script setup lang="ts">
import { computed } from 'vue';

defineOptions({ name: 'PropertyRow' });

const props = withDefaults(
  defineProps<{
    label: string;
    /** 标签在上、控件占满宽度（参考属性面板稿） */
    layout?: 'inline' | 'stacked';
    /** 横向通栏卡片，左侧标签、右侧控件（用于开关行） */
    variant?: 'plain' | 'card';
  }>(),
  {
    layout: 'inline',
    variant: 'plain',
  },
);

const rowClass = computed(() => {
  if (props.variant === 'card') return 'property-row--card';
  if (props.layout === 'stacked') return 'property-row--stacked';
  return 'property-row--inline';
});
</script>

<template>
  <div class="property-row" :class="rowClass" :data-ai-prop="label">
    <div class="property-row__label">{{ label }}</div>
    <div class="property-row__content">
      <slot />
    </div>
  </div>
</template>

<style scoped lang="scss">
.property-row {
  margin-bottom: 8px;

  &:last-child {
    margin-bottom: 0;
  }
}

.property-row--inline {
  display: grid;
  grid-template-columns: 88px minmax(0, 1fr);
  gap: 8px;
  align-items: center;
}

.property-row--inline .property-row__label {
  font-size: 12px;
  color: #7f8aa3;
}

.property-row--stacked {
  display: block;
  margin-bottom: 12px;
}

.property-row--stacked .property-row__label {
  margin-bottom: 6px;
  font-size: 12px;
  font-weight: 600;
  color: #4a556d;
}

.property-row--stacked .property-row__content {
  width: 100%;
}

.property-row--card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 8px 10px;
  margin-bottom: 10px;
  border: 1px solid #e8ebee;
  border-radius: 8px;
  background: #fff;
}

.property-row--card .property-row__label {
  flex: 1;
  min-width: 0;
  font-size: 12px;
  font-weight: 600;
  color: #4a556d;
}

.property-row--card .property-row__content {
  flex-shrink: 0;
}
</style>
