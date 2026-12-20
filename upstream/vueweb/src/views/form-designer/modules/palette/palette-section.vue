<script setup lang="ts">
import { computed } from 'vue';
import { VueDraggable } from 'vue-draggable-plus';
import type { FieldCatalogItem, FieldType } from '../../types/schema';
import type { PaletteGroup } from './palette-config';
import PaletteItemBase from './palette-item-base.vue';
import { paletteItemComponentMap } from './items';

defineOptions({ name: 'PaletteSection' });

const props = defineProps<{
  group: PaletteGroup;
  cloneItem: (item: FieldCatalogItem) => unknown;
}>();

const emit = defineEmits<{
  add: [item: FieldCatalogItem];
}>();

const itemComponentMap = computed(() => paletteItemComponentMap);

function resolveItemComponent(type: FieldType) {
  return itemComponentMap.value[type] || PaletteItemBase;
}
</script>

<template>
  <section class="palette-section fd-panel-card">
    <div class="palette-group-title fd-section-title">{{ props.group.title }}</div>
    <VueDraggable
      :model-value="props.group.items"
      :group="{ name: 'form-widgets', pull: 'clone', put: false }"
      :sort="false"
      :clone="props.cloneItem"
      class="palette-control-grid"
      item-key="type"
    >
      <component
        :is="resolveItemComponent(item.type)"
        v-for="item in props.group.items"
        :key="item.type"
        :data-ai-palette="item.type"
        :item="item"
        @add="emit('add', $event)"
      />
    </VueDraggable>
  </section>
</template>

<style scoped lang="scss">
.palette-section {
  margin-bottom: var(--fd-space-md, 12px);
  padding: var(--fd-space-sm, 10px);
}

.palette-control-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--fd-space-xs, 6px);
}
</style>
