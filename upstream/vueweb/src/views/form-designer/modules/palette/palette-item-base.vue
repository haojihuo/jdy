<script setup lang="ts">
import type { FieldCatalogItem } from '../../types/schema';

defineOptions({ name: 'PaletteItemBase' });

const props = defineProps<{
  item: FieldCatalogItem;
}>();

const emit = defineEmits<{
  add: [item: FieldCatalogItem];
}>();

function handleClick(event: MouseEvent): void {
  // 双击的第二次 click 不再新增；键盘激活的 detail 为 0，仍正常添加。
  if (event.detail > 1) return;
  emit('add', props.item);
}
</script>

<template>
  <button class="palette-item-base" type="button" @click="handleClick">
    {{ props.item.label }}
  </button>
</template>

<style scoped lang="scss">
.palette-item-base {
  width: 100%;
  height: 34px;
  border-radius: var(--fd-radius-sm, 8px);
  border: 1px solid var(--fd-border-field, #e3e9f4);
  background: var(--fd-bg-card, #fff);
  color: var(--fd-text-main, #4b566f);
  font-size: var(--fd-font-sm, 12px);
  font-weight: 600;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  user-select: none;
  transition:
    border-color var(--fd-transition-normal, 0.18s ease),
    background-color var(--fd-transition-normal, 0.18s ease),
    color var(--fd-transition-normal, 0.18s ease),
    box-shadow var(--fd-transition-normal, 0.18s ease);
}

.palette-item-base:hover {
  border-color: var(--fd-border-hover, #c9d6f3);
  background: var(--fd-field-hover-bg, #f7f9ff);
  color: var(--fd-primary-hover, #445fbe);
  box-shadow: var(--fd-shadow-sm, 0 2px 10px rgb(91 124 242 / 6%));
}

.palette-item-base:active {
  transform: translateY(1px);
}
</style>
