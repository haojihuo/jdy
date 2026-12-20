<script setup lang="ts">
import PaletteItemBase from '../palette-item-base.vue';
import type { PaletteItemEmits, PaletteItemProps } from '../palette-item-shared';

defineOptions({ name: 'FieldDepartmentPickerItem' });

const props = defineProps<PaletteItemProps>();
const emit = defineEmits<PaletteItemEmits>();
</script>

<template>
  <PaletteItemBase :item="props.item" @add="emit('add', $event)" />
</template>
