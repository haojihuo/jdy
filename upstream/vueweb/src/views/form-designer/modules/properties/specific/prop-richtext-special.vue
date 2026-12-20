<script setup lang="ts">
import { computed } from 'vue';
import type { FieldSchema } from '../../../types/schema';
import PropertyNumberInput from '../shared/property-number-input.vue';
import PropertySegment from '../shared/property-segment.vue';

defineOptions({ name: 'PropRichTextSpecial' });

const props = defineProps<{
  field: FieldSchema;
  updateValue: (path: string, value: unknown) => void;
}>();

const toolbarMode = computed({
  get: () => String(props.field.specialSettings.toolbarMode ?? 'full'),
  set: (v: string) => props.updateValue('specialSettings.toolbarMode', v),
});

const minHeight = computed({
  get: () => Number(props.field.specialSettings.minHeight ?? 240),
  set: (v: number | undefined) => props.updateValue('specialSettings.minHeight', Number(v ?? 240)),
});
</script>

<template>
  <div class="richtext-special">
    <div class="richtext-special__block">
      <div class="richtext-special__label">工具栏模式</div>
      <PropertySegment
        v-model="toolbarMode"
        :options="[
          { label: '完整', value: 'full' },
          { label: '基础', value: 'basic' },
        ]"
      />
    </div>
    <div class="richtext-special__block">
      <div class="richtext-special__label">最小高度</div>
      <PropertyNumberInput v-model="minHeight" :min="160" :step="20" />
    </div>
  </div>
</template>

<style scoped lang="scss">
.richtext-special {
  display: flex;
  flex-direction: column;
  gap: 16px;
  width: 100%;
  margin-bottom: 4px;
}
.richtext-special__label {
  margin: 0 0 8px;
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}
</style>
