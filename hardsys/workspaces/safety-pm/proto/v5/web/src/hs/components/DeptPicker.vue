<script setup lang="ts">
/** 部门选择（ai-locked）：平台组织树，value 是 dept_id。 */
import { ref, onMounted } from 'vue';
import { platform, type DeptNode } from '../api';

withDefaults(defineProps<{ modelValue: number | number[] | null; multiple?: boolean; placeholder?: string; disabled?: boolean; clearable?: boolean; checkStrictly?: boolean }>(), {
  multiple: false,
  placeholder: '选择部门',
  disabled: false,
  clearable: true,
  checkStrictly: true,
});
const emit = defineEmits<{ (e: 'update:modelValue', v: number | number[] | null): void }>();

const tree = ref<DeptNode[]>([]);
const loading = ref(false);

onMounted(async () => {
  loading.value = true;
  try {
    tree.value = (await platform.depts()).items;
  } finally {
    loading.value = false;
  }
});
</script>

<template>
  <el-tree-select
    :model-value="modelValue"
    :data="tree"
    :props="{ label: 'name', value: 'id', children: 'children' }"
    node-key="id"
    :multiple="multiple"
    :check-strictly="checkStrictly"
    :show-checkbox="multiple"
    :disabled="disabled"
    :clearable="clearable"
    :placeholder="placeholder"
    :loading="loading"
    filterable
    default-expand-all
    collapse-tags
    collapse-tags-tooltip
    style="width: 100%"
    @update:model-value="(v: number | number[] | null) => emit('update:modelValue', v)"
  />
</template>
