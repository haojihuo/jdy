<script setup lang="ts">
defineOptions({ name: 'PropertySwitch' });

const modelValue = defineModel<boolean>({ required: true });
</script>

<template>
  <ElSwitch v-model="modelValue" class="property-switch" />
</template>

<style scoped lang="scss">
.property-switch {
  --el-switch-on-color: #5b7cf2;
  --el-switch-off-color: #dcdfe6;
}
</style>
