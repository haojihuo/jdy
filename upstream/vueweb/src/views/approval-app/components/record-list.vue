<script setup lang="ts">
import { computed } from 'vue';
import { Share } from '@element-plus/icons-vue';
import StatusBadge from './status-badge.vue';

defineOptions({ name: 'ApprovalRecordList' });

export interface ApprovalListItem {
  id: number | string;
  /** 主标题：栏目名 */
  title: string;
  /** 辅标题：当前/处理节点名，跟在栏目名后 */
  nodeName?: string;
  /** 流程版本号，形如 V2；空串表示不展示 */
  version?: string;
  time?: string | null;
  status: string;
  /**
   * 标题行尾的小红点，值是悬停说明；不传就不显示。
   *
   * 只标「还没处理」这一类需要人注意的事，反面不标——满屏都挂着标记等于没标记，
   * 该跳出来的那几条就淹在里头了。
   */
  dot?: string;
  lines: Array<{ label: string; value: string }>;
}

const props = withDefaults(
  defineProps<{
    items: ApprovalListItem[];
    loading?: boolean;
    emptyText?: string;
  }>(),
  {
    loading: false,
    emptyText: '暂无记录',
  },
);

const emit = defineEmits<{
  select: [item: ApprovalListItem];
}>();

const hasItems = computed(() => props.items.length > 0);

function onSelect(item: ApprovalListItem): void {
  emit('select', item);
}
</script>

<template>
  <div v-loading="loading" class="record-list" :class="{ 'record-list--empty': !hasItems }">
    <ElEmpty v-if="!loading && !hasItems" :description="emptyText" />
    <button
      v-for="item in items"
      :key="item.id"
      type="button"
      class="record-list__item"
      @click="onSelect(item)"
    >
      <div class="record-list__top">
        <div class="record-list__heading">
          <span class="record-list__title">{{ item.title }}</span>
          <template v-if="item.nodeName">
            <ElIcon class="record-list__sep" :size="14"><Share /></ElIcon>
            <span class="record-list__node">{{ item.nodeName }}</span>
          </template>
          <ElTag v-if="item.version" size="small" type="info" effect="plain">
            {{ item.version }}
          </ElTag>
          <span v-if="item.dot" class="record-list__dot" :title="item.dot" />
        </div>
        <div class="record-list__meta">
          <div class="record-list__time">{{ item.time || '-' }}</div>
          <StatusBadge :status="item.status" />
        </div>
      </div>
      <div v-if="item.lines.length" class="record-list__lines">
        <div v-for="(line, idx) in item.lines" :key="idx" class="record-list__line">
          <span class="record-list__label">{{ line.label }}：</span>
          <span class="record-list__value">{{ line.value || '-' }}</span>
        </div>
      </div>
    </button>
  </div>
</template>

<style scoped lang="scss">
.record-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
  min-height: 180px;

  &--empty {
    justify-content: center;
  }

  &__item {
    width: 100%;
    padding: 16px 18px;
    border: 1px solid var(--el-border-color);
    border-radius: var(--el-border-radius-base, 8px);
    background: var(--el-bg-color);
    box-shadow: 0 1px 2px rgb(15 23 42 / 3%);
    text-align: left;
    cursor: pointer;
    transition:
      border-color 0.15s ease,
      box-shadow 0.15s ease,
      transform 0.15s ease;

    &:hover {
      border-color: var(--el-color-primary-light-5);
      box-shadow: 0 4px 14px rgb(15 23 42 / 6%);
    }

    &:focus-visible {
      outline: 2px solid var(--el-color-primary-light-5);
      outline-offset: 2px;
    }
  }

  &__top {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 16px;
  }

  &__heading {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px 8px;
    min-width: 0;
  }

  &__title {
    font-size: 15px;
    font-weight: 600;
    line-height: 1.4;
    color: var(--el-text-color-primary);
  }

  &__sep {
    flex-shrink: 0;
    color: var(--el-text-color-placeholder);
  }

  &__node {
    font-size: 13px;
    font-weight: 400;
    line-height: 1.4;
    color: var(--el-text-color-secondary);
  }

  &__dot {
    flex-shrink: 0;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--el-color-danger);
  }

  &__meta {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 8px;
    flex-shrink: 0;
  }

  &__time {
    font-size: 12px;
    line-height: 1.4;
    color: var(--el-text-color-secondary);
    white-space: nowrap;
  }

  &__badges {
    display: flex;
    align-items: center;
    gap: 6px;
  }

  &__lines {
    display: flex;
    flex-direction: column;
    gap: 6px;
    margin-top: 10px;
    font-size: 13px;
    line-height: 1.5;
  }

  &__line {
    min-width: 0;
  }

  &__label {
    color: var(--el-text-color-secondary);
  }

  &__value {
    color: var(--el-text-color-regular);
  }
}
</style>
