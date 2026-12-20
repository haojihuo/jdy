<script setup lang="ts">
import { computed, ref } from 'vue';
import { Search } from '@element-plus/icons-vue';
import type { AggregateDataSourceItem } from '../../services/data-factory-source';

/**
 * 数据源选择：数据工厂输出表卡片列表。
 * 数据中台入口预留但不可选，当前版本只支持数据工厂。
 */
defineOptions({ name: 'AggregateSourcePicker' });

const props = withDefaults(
  defineProps<{
    sources: AggregateDataSourceItem[];
    activeFlowId?: number;
    loading?: boolean;
  }>(),
  {
    activeFlowId: 0,
    loading: false,
  },
);

const emit = defineEmits<{
  (e: 'select', source: AggregateDataSourceItem): void;
}>();

const sourceType = ref<'data_factory' | 'data_center'>('data_factory');
const keyword = ref('');

const filteredSources = computed(() => {
  const text = keyword.value.trim().toLowerCase();
  if (!text) return props.sources;
  return props.sources.filter((item) =>
    [item.name, item.datasetName, item.tableName, item.updatedAt].some((field) =>
      field.toLowerCase().includes(text),
    ),
  );
});
</script>

<template>
  <div class="flex flex-col gap-12px">
    <p class="m-0 text-12px text-[var(--el-text-color-secondary)] leading-relaxed">
      先选择数据源类型，再选择数据工厂输出表，左侧画布直接显示该输出表字段形成的页面。
      只列出已发布的数据流，草稿需要先在数据工厂发布。
    </p>

    <ElFormItem label="数据源类型" class="m-0!">
      <ElSelect v-model="sourceType" class="w-full">
        <ElOption label="数据工厂" value="data_factory" />
        <ElOption label="数据中台（待开放）" value="data_center" disabled />
      </ElSelect>
    </ElFormItem>

    <ElInput
      v-model="keyword"
      :prefix-icon="Search"
      placeholder="搜索数据源名称 / 输出表"
      clearable
    />

    <div class="flex items-center justify-between text-12px text-[var(--el-text-color-secondary)]">
      <span>数据工厂卡片</span>
      <span>{{ filteredSources.length }} 个</span>
    </div>

    <div v-loading="loading" class="max-h-380px flex flex-col gap-8px overflow-y-auto">
      <button
        v-for="source in filteredSources"
        :key="source.flowId"
        type="button"
        class="aggregate-source-card"
        :class="{ 'is-active': source.flowId === activeFlowId }"
        @click="emit('select', source)"
      >
        <div class="flex items-center gap-10px">
          <span class="aggregate-source-card__icon">表</span>
          <span class="min-w-0 flex-1 truncate text-13px font-600">{{ source.name }}</span>
        </div>
        <dl
          class="m-0 mt-10px flex flex-col gap-6px border-t border-[var(--el-border-color-lighter)] border-solid pt-10px text-12px"
        >
          <div class="flex items-center gap-8px">
            <dt class="w-52px shrink-0 text-[var(--el-text-color-secondary)]">输出表</dt>
            <dd class="aggregate-source-card__code">
              {{ source.tableName || source.datasetName || '-' }}
            </dd>
          </div>
          <div class="flex items-center gap-8px">
            <dt class="w-52px shrink-0 text-[var(--el-text-color-secondary)]">最后更新</dt>
            <dd class="m-0 min-w-0 truncate text-[var(--el-text-color-regular)]">
              {{ source.updatedAt || '-' }}
            </dd>
          </div>
        </dl>
      </button>

      <ElEmpty
        v-if="!loading && !filteredSources.length"
        :description="
          sources.length ? '没有匹配的数据源' : '暂无已发布的输出表，请先在数据工厂发布数据流'
        "
        :image-size="60"
      />
    </div>
  </div>
</template>

<style scoped lang="scss">
.aggregate-source-card {
  display: block;
  width: 100%;
  padding: 12px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: var(--el-bg-color);
  color: var(--el-text-color-primary);
  text-align: left;
  cursor: pointer;
  transition: all 0.2s;

  &:hover {
    border-color: var(--el-color-primary-light-5);
  }

  &.is-active {
    border-color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
  }
}

.aggregate-source-card__icon {
  display: grid;
  width: 30px;
  height: 30px;
  flex-shrink: 0;
  place-items: center;
  border-radius: 8px;
  background: var(--el-color-primary-light-8);
  color: var(--el-color-primary);
  font-size: 13px;
  font-weight: 700;
}

.aggregate-source-card__code {
  min-width: 0;
  margin: 0;
  padding: 3px 6px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 4px;
  background: var(--el-fill-color-light);
  color: var(--el-text-color-regular);
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
</style>
