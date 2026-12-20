<script setup lang="ts">
/** 企业成员选择（ai-locked）：远程搜索平台成员，value 是 user_id；回显靠 ids 查询。 */
import { ref, watch, onMounted } from 'vue';
import { platform, type PlatformUser } from '../api';

const props = withDefaults(
  defineProps<{ modelValue: number | number[] | null; multiple?: boolean; deptId?: number; placeholder?: string; disabled?: boolean; clearable?: boolean }>(),
  { multiple: false, placeholder: '搜索姓名', disabled: false, clearable: true },
);
const emit = defineEmits<{ (e: 'update:modelValue', v: number | number[] | null): void; (e: 'change', users: PlatformUser[]): void }>();

const options = ref<PlatformUser[]>([]);
const loading = ref(false);
const cache = new Map<number, PlatformUser>();

async function search(keyword: string): Promise<void> {
  loading.value = true;
  try {
    const r = await platform.users({ keyword, dept_id: props.deptId, limit: 30 });
    r.items.forEach((u) => cache.set(u.user_id, u));
    options.value = r.items;
  } finally {
    loading.value = false;
  }
}

async function ensureSelected(): Promise<void> {
  const ids = (Array.isArray(props.modelValue) ? props.modelValue : props.modelValue ? [props.modelValue] : []).filter((id) => !cache.has(id));
  if (ids.length === 0) {
    syncOptions();
    return;
  }
  const r = await platform.users({ ids, limit: ids.length });
  r.items.forEach((u) => cache.set(u.user_id, u));
  syncOptions();
}

function syncOptions(): void {
  const selected = (Array.isArray(props.modelValue) ? props.modelValue : props.modelValue ? [props.modelValue] : [])
    .map((id) => cache.get(id))
    .filter((u): u is PlatformUser => !!u);
  const ids = new Set(selected.map((u) => u.user_id));
  options.value = [...selected, ...options.value.filter((u) => !ids.has(u.user_id))];
}

function onChange(v: number | number[] | null): void {
  emit('update:modelValue', v);
  const ids = Array.isArray(v) ? v : v ? [v] : [];
  emit('change', ids.map((id) => cache.get(id)).filter((u): u is PlatformUser => !!u));
}

watch(() => props.modelValue, ensureSelected);
onMounted(async () => {
  await ensureSelected();
  if (options.value.length === 0) search('');
});
</script>

<template>
  <el-select
    :model-value="modelValue"
    :multiple="multiple"
    :disabled="disabled"
    :clearable="clearable"
    :placeholder="placeholder"
    filterable
    remote
    reserve-keyword
    :remote-method="search"
    :loading="loading"
    collapse-tags
    collapse-tags-tooltip
    style="width: 100%"
    @update:model-value="onChange"
    @visible-change="(v: boolean) => v && options.length === 0 && search('')"
  >
    <el-option v-for="u in options" :key="u.user_id" :value="u.user_id" :label="u.display_name">
      <span>{{ u.display_name }}</span>
      <span class="hs-user-option__dept">{{ u.primary_department_name ?? '' }}</span>
    </el-option>
  </el-select>
</template>

<style scoped>
.hs-user-option__dept { float: right; color: var(--el-text-color-secondary); font-size: 12px; }
</style>
