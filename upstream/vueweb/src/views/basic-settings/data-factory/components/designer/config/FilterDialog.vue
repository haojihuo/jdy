<script setup lang="ts">
import { ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import type { CleanFilters } from '../../../types/cleanNode';
import {
  FILTER_PUBLISH_ALLOWED_OPS,
  collectFilterTreeValidationErrors,
  collectInvalidFilterOperators,
  defaultFilterRoot,
} from '../../../utils/filterTree';
import FilterGroup from './FilterGroup.vue';
import type { FilterFieldOption } from './FilterCondition.vue';

const props = defineProps<{
  open: boolean;
  /** 当前节点已保存的筛选树 */
  filters: CleanFilters;
  fieldOptions: FilterFieldOption[];
}>();

const emit = defineEmits<{
  'update:open': [v: boolean];
  save: [v: CleanFilters];
}>();

const draft = ref<CleanFilters>(defaultFilterRoot());

function cloneFilters(f: CleanFilters): CleanFilters {
  return JSON.parse(JSON.stringify(f)) as CleanFilters;
}

watch(
  () => props.open,
  (v) => {
    if (!v) return;
    const base = cloneFilters(props.filters);
    if (!base.children || base.children.length === 0) {
      draft.value = defaultFilterRoot();
    } else {
      draft.value = base;
    }
  },
);

function close(): void {
  emit('update:open', false);
}

function confirm(): void {
  const opErr = collectInvalidFilterOperators(draft.value, FILTER_PUBLISH_ALLOWED_OPS);
  if (opErr) {
    ElMessage.warning(opErr);
    return;
  }
  const errs = collectFilterTreeValidationErrors(draft.value);
  if (errs.length > 0) {
    ElMessage.warning(errs.join('\n'));
    return;
  }
  emit('save', cloneFilters(draft.value));
  emit('update:open', false);
}
</script>

<template>
  <Teleport to="body">
    <div v-if="open" class="filter-dlg-overlay" role="presentation">
      <div class="filter-dlg-backdrop" aria-hidden="true" @click="close" />
      <div class="filter-dlg" role="dialog" aria-labelledby="filter-dlg-title" @click.stop>
        <header class="filter-dlg__header">
          <h2 id="filter-dlg-title" class="filter-dlg__title">条件筛选</h2>
          <button type="button" class="filter-dlg__close" aria-label="关闭" @click="close">
            ×
          </button>
        </header>
        <div class="filter-dlg__body">
          <p class="filter-dlg__hint">
            顶层支持「且 / 或」；可添加同级条件与子条件组，确认后参与预览。
          </p>
          <FilterGroup v-model="draft" :field-options="fieldOptions" :depth="0" />
        </div>
        <footer class="filter-dlg__footer">
          <button type="button" class="filter-dlg__btn filter-dlg__btn--ghost" @click="close">
            取消
          </button>
          <button type="button" class="filter-dlg__btn filter-dlg__btn--primary" @click="confirm">
            确认
          </button>
        </footer>
      </div>
    </div>
  </Teleport>
</template>

<style scoped>
.filter-dlg-overlay {
  position: fixed;
  inset: 0;
  z-index: 5020;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 20px 16px;
  box-sizing: border-box;
}
.filter-dlg-backdrop {
  position: absolute;
  inset: 0;
  background: rgba(15, 23, 42, 0.48);
}
/**
 * 高度随内容自适应；仅当整体接近视口高度时，由内容区单独滚动，避免整窗空白也出现滚动条。
 */
.filter-dlg {
  position: relative;
  z-index: 1;
  width: 100%;
  max-width: min(820px, 100%);
  max-height: calc(100vh - 40px);
  display: flex;
  flex-direction: column;
  overflow: hidden;
  background: #fff;
  border-radius: 14px;
  box-shadow:
    0 24px 64px rgba(15, 23, 42, 0.18),
    0 0 0 1px rgba(15, 23, 42, 0.06);
}
.filter-dlg__header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 16px 20px 14px;
  border-bottom: 1px solid #eef2f7;
  flex-shrink: 0;
}
.filter-dlg__title {
  margin: 0;
  font-size: 17px;
  font-weight: 600;
  color: #0f172a;
  letter-spacing: 0.02em;
}
.filter-dlg__close {
  flex-shrink: 0;
  width: 36px;
  height: 36px;
  border: none;
  border-radius: 10px;
  background: transparent;
  color: #94a3b8;
  font-size: 22px;
  line-height: 1;
  cursor: pointer;
  transition:
    background 0.15s,
    color 0.15s;
}
.filter-dlg__close:hover {
  background: #f1f5f9;
  color: #334155;
}
.filter-dlg__body {
  flex: 0 1 auto;
  min-height: 0;
  max-height: calc(100vh - 40px - 120px);
  overflow-x: hidden;
  overflow-y: auto;
  padding: 16px 20px 18px;
  -webkit-overflow-scrolling: touch;
}
.filter-dlg__hint {
  margin: 0 0 14px;
  font-size: 12px;
  color: #64748b;
  line-height: 1.55;
}
.filter-dlg__footer {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  padding: 14px 20px 16px;
  border-top: 1px solid #eef2f7;
  flex-shrink: 0;
  background: linear-gradient(180deg, #fafbfc 0%, #fff 40%);
}
.filter-dlg__btn {
  padding: 8px 18px;
  border-radius: 10px;
  font-size: 13px;
  font-weight: 500;
  cursor: pointer;
  border: 1px solid #d1d9e6;
  background: #fff;
  color: #475569;
  transition:
    border-color 0.15s,
    background 0.15s,
    color 0.15s;
}
.filter-dlg__btn--primary {
  background: linear-gradient(180deg, #3b82f6 0%, #2563eb 100%);
  border-color: #2563eb;
  color: #fff;
  box-shadow: 0 1px 2px rgba(37, 99, 235, 0.25);
}
.filter-dlg__btn--primary:hover {
  background: linear-gradient(180deg, #2563eb 0%, #1d4ed8 100%);
  border-color: #1d4ed8;
}
.filter-dlg__btn--ghost:hover {
  background: #f8fafc;
  border-color: #cbd5e1;
  color: #0f172a;
}
</style>
