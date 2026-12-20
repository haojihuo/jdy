<script setup lang="ts">
/** 看板设计器顶栏的「统计范围」（XJ，S08-1）。 */
import { computed } from 'vue';
import type { DashboardSchema } from '../types/schema';
import { type DashboardDataScope, confirmPublicFigures } from '../utils/jdy2-data-scope';

defineOptions({ name: 'Jdy2DataScopeSelect' });

const props = defineProps<{ schema: DashboardSchema }>();
const emit = defineEmits<{ change: [value: DashboardDataScope] }>();

// 没设置过的老看板显示「未设置」：超管和能搭建的人按全部数据，其他人按自己的权限（RT4-1 后改），不能显示成「按全部数据」
const value = computed<DashboardDataScope | ''>(() => props.schema.globalSettings?.dataScope ?? '');

async function onChange(next: DashboardDataScope): Promise<void> {
  if (next === value.value) return;
  if (next === 'all' && !(await confirmPublicFigures(props.schema, '选择'))) return;
  emit('change', next);
}
</script>

<template>
  <ElSelect
    :model-value="value"
    class="jdy2-data-scope-select"
    popper-class="jdy2-data-scope-popper"
    aria-label="统计范围"
    placeholder="统计范围：未设置"
    @update:model-value="onChange"
  >
    <template #label="{ label }">统计范围：{{ label }}</template>
    <ElOption label="按查看人的数据权限" value="viewer">
      <p class="jdy2-data-scope-select__name">按查看人的数据权限</p>
      <p class="jdy2-data-scope-select__hint">每个人只统计自己有权查看的数据，不同的人看到的数可能不同</p>
    </ElOption>
    <ElOption label="按全部数据" value="all">
      <p class="jdy2-data-scope-select__name">按全部数据</p>
      <p class="jdy2-data-scope-select__hint">
        图表和指标所有人看到同一个总数。明细表和筛选选项仍按各人的权限；筛选后记录太少时不显示，避免看出个人的数据
      </p>
    </ElOption>
  </ElSelect>
</template>

<style lang="scss">
.jdy2-data-scope-select {
  width: 244px;
  flex: 0 0 244px;
}

.jdy2-data-scope-popper {
  max-width: 380px;

  .el-select-dropdown__item {
    height: auto;
    padding: 8px 16px;
    line-height: 1.5;
    white-space: normal;
  }

  p {
    margin: 0;
  }

  .jdy2-data-scope-select__hint {
    font-size: 12px;
    font-weight: 400;
    color: var(--el-text-color-secondary);
  }
}
</style>
