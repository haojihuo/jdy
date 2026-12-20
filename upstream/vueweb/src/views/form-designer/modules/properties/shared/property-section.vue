<script setup lang="ts">
defineOptions({ name: 'PropertySection' });

defineProps<{
  /** 保留 prop 兼容调用方，属性面板不再展示分组标题 */
  title?: string;
}>();
</script>

<template>
  <section class="property-section">
    <slot />
  </section>
</template>

<style scoped lang="scss">
.property-section {
  margin-bottom: 12px;
  padding: 0;

  &:last-child {
    margin-bottom: 0;
  }
}
</style>
