<script setup lang="ts">
import DesignerEmptyState from '../../../components/designer-empty-state.vue';

defineOptions({ name: 'PropertyTip' });

withDefaults(
  defineProps<{
    title?: string;
    description?: string;
  }>(),
  {
    title: '尚未选中组件',
    description: '点击画布中的字段或容器，在此配置标题、校验、布局等属性',
  },
);
</script>

<template>
  <div class="property-tip">
    <DesignerEmptyState :title="title" :description="description" icon="pointer" />
  </div>
</template>

<style scoped lang="scss">
.property-tip {
  min-height: 280px;
  padding: 24px 16px;
  display: flex;
  align-items: center;
  justify-content: center;
}
</style>
