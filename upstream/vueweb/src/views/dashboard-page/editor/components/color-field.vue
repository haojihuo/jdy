<script setup lang="ts">
import { computed } from 'vue';
import { ElColorPicker } from 'element-plus';

const props = defineProps<{
  modelValue?: string | null;
  disabled?: boolean;
  clearable?: boolean;
  popperClass?: string;
}>();

const emit = defineEmits<{
  'update:modelValue': [value: string];
  'active-change': [value: string];
}>();

const displayColor = computed(() => {
  const value = String(props.modelValue || '').trim();
  return value || 'transparent';
});

const hexLabel = computed(() => {
  const value = String(props.modelValue || '').trim();
  if (!value) return '未设置';
  return value.startsWith('#') ? value.toUpperCase() : value;
});
</script>

<template>
  <div class="dashboard-color-field" :class="{ 'is-disabled': disabled }">
    <span class="dashboard-color-field__swatch" :style="{ background: displayColor }" />
    <span class="dashboard-color-field__hex">{{ hexLabel }}</span>
    <!-- 取色器本体铺满整格但完全不可见，点击任意位置都能唤起面板 -->
    <span class="dashboard-color-field__trigger">
      <ElColorPicker
        :model-value="modelValue || undefined"
        :disabled="disabled"
        :clearable="clearable ?? false"
        :show-alpha="false"
        :popper-class="popperClass"
        @update:model-value="emit('update:modelValue', $event || '')"
        @active-change="emit('active-change', $event || '')"
      />
    </span>
  </div>
</template>

<style scoped lang="scss">
.dashboard-color-field {
  position: relative;
  display: flex;
  align-items: center;
  gap: 8px;
  width: 100%;
  height: 34px;
  padding: 0 10px 0 9px;
  overflow: hidden;
  border: 1px solid #dfe6f0;
  border-radius: 7px;
  background: #fff;
  cursor: pointer;
}

.dashboard-color-field.is-disabled {
  background: #f6f8fb;
  cursor: not-allowed;
}

.dashboard-color-field.is-disabled .dashboard-color-field__hex {
  color: #a8b3c4;
}

.dashboard-color-field__swatch {
  width: 18px;
  height: 18px;
  flex: none;
  border: 1px solid rgb(15 23 42 / 12%);
  border-radius: 4px;
}

.dashboard-color-field__hex {
  min-width: 0;
  overflow: hidden;
  color: #8e9db2;
  font-size: 12px;
  line-height: 1;
  text-overflow: ellipsis;
  white-space: nowrap;
}

/* 用外层包裹隐藏，避免依赖子组件根节点的 class 合并 */
.dashboard-color-field__trigger {
  position: absolute;
  inset: 0;
  overflow: hidden;
  opacity: 0;
}

.dashboard-color-field__trigger :deep(.el-color-picker),
.dashboard-color-field__trigger :deep(.el-color-picker__trigger) {
  width: 100%;
  height: 100%;
  padding: 0;
  border: 0;
}
</style>
