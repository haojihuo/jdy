<script setup lang="ts">
import { computed } from 'vue';

const props = withDefaults(
  defineProps<{
    fieldType: string;
    compact?: boolean;
  }>(),
  { compact: true },
);

const kind = computed(() => {
  const t = String(props.fieldType ?? '').toLowerCase();
  if (
    ['int', 'integer', 'bigint', 'decimal', 'float', 'double', 'number', 'numeric'].some((x) =>
      t.includes(x),
    )
  ) {
    return 'number';
  }
  if (t.includes('date') || t.includes('time')) return 'date';
  if (t.includes('bool')) return 'bool';
  return 'text';
});

const label = computed(() => {
  switch (kind.value) {
    case 'number':
      return '#';
    case 'date':
      return 'D';
    case 'bool':
      return 'B';
    default:
      return 'T';
  }
});
</script>

<template>
  <span
    class="ft-badge"
    :data-kind="kind"
    :class="{ 'ft-badge--wide': !compact }"
    :title="fieldType"
  >
    {{ label }}
  </span>
</template>

<style scoped>
.ft-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 18px;
  height: 18px;
  padding: 0 4px;
  border-radius: 4px;
  font-size: 10px;
  font-weight: 700;
  color: #fff;
  flex-shrink: 0;
}
.ft-badge--wide {
  min-width: 22px;
  height: 20px;
  font-size: 11px;
}
.ft-badge[data-kind='number'] {
  background: #1677ff;
}
.ft-badge[data-kind='date'] {
  background: #722ed1;
}
.ft-badge[data-kind='bool'] {
  background: #13c2c2;
}
.ft-badge[data-kind='text'] {
  background: #64748b;
}
</style>
