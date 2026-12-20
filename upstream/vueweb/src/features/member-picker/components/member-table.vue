<script setup lang="ts">
import { computed } from 'vue';
import { Search } from '@element-plus/icons-vue';
import type { MemberPickerRow } from '../types';

defineOptions({ name: 'MemberPickerMemberTable' });

export type MemberRow = MemberPickerRow;

const props = defineProps<{
  members: MemberRow[];
  total: number;
  page: number;
  pageSize: number;
  keyword: string;
  selectedIds: string[];
  isPageAllChecked: boolean;
  isPageIndeterminate: boolean;
  showSelectAll?: boolean;
  loading?: boolean;
  readonly?: boolean;
  blockFrozenSelection?: boolean;
  conditionMode?: boolean;
  showUnfilled?: boolean;
  includeEmpty?: boolean;
}>();

const emit = defineEmits<{
  'update:keyword': [value: string];
  'update:page': [value: number];
  'update:pageSize': [value: number];
  'update:includeEmpty': [value: boolean];
  toggleMember: [id: string, checked: boolean];
  togglePageAll: [checked: boolean];
}>();

const multiple = computed(() => props.showSelectAll !== false);

function searchPlaceholder(): string {
  if (!props.conditionMode) return '搜索成员（姓名 / 工号）';
  return multiple.value ? '搜索 (多个关键词用空格隔开)' : '搜索';
}

function isSelected(memberId: string) {
  return props.selectedIds.includes(memberId);
}

function isFrozenLocked(member: MemberRow) {
  return (
    Boolean(props.blockFrozenSelection) && member.status === 'frozen' && !isSelected(member.id)
  );
}
</script>

<template>
  <section class="member-picker__main">
    <div class="member-picker__toolbar">
      <ElInput
        :model-value="keyword"
        clearable
        :prefix-icon="Search"
        data-ai="member-picker.search"
        :placeholder="searchPlaceholder()"
        class="member-picker__search"
        @update:model-value="emit('update:keyword', $event)"
      />
      <label v-if="multiple && !readonly" class="member-picker__select-all">
        <ElCheckbox
          :model-value="isPageAllChecked"
          :indeterminate="isPageIndeterminate"
          @update:model-value="emit('togglePageAll', Boolean($event))"
        />
        {{ conditionMode ? '全选' : '全部成员' }}
      </label>
      <ElCheckbox
        v-if="conditionMode && showUnfilled && !readonly"
        :model-value="Boolean(includeEmpty)"
        @update:model-value="emit('update:includeEmpty', Boolean($event))"
      >
        未填写
      </ElCheckbox>
    </div>

    <div class="member-picker__list-header">成员（共 {{ total }} 人）</div>

    <div v-loading="Boolean(loading)" class="member-picker__list-wrap">
      <ul v-if="members.length" class="member-picker__list">
        <li
          v-for="member in members"
          :key="member.id"
          class="member-card"
          :data-ai-member="member.id"
          :class="{
            'is-selected': isSelected(member.id),
            'is-readonly': readonly,
            'is-frozen-locked': isFrozenLocked(member),
          }"
          @click="
            !readonly &&
            !isFrozenLocked(member) &&
            emit('toggleMember', member.id, !isSelected(member.id))
          "
        >
          <div class="member-card__inner">
            <ElCheckbox
              v-if="!readonly && multiple"
              :model-value="isSelected(member.id)"
              :disabled="isFrozenLocked(member)"
              class="member-card__checkbox"
              @click.stop
              @update:model-value="emit('toggleMember', member.id, Boolean($event))"
            />
            <div class="member-card__body">
              <div class="member-card__primary">
                <span class="member-card__name">{{ member.name }}</span>
                <span
                  v-if="blockFrozenSelection && member.status === 'frozen'"
                  class="member-card__frozen"
                >
                  冻结
                </span>
                <span class="member-card__job-no">{{ member.jobNo }}</span>
              </div>
              <div class="member-card__secondary">{{ member.department }} / {{ member.role }}</div>
            </div>
          </div>
        </li>
      </ul>
      <ElEmpty v-else description="暂无匹配成员" class="member-picker__empty" />
    </div>

    <div class="member-picker__pagination">
      <ElPagination
        :current-page="page"
        :page-size="pageSize"
        :total="total"
        :page-sizes="[10, 20, 50]"
        :pager-count="5"
        layout="prev, pager, next, sizes"
        size="small"
        background
        class="member-picker__pagination-control"
        @update:current-page="emit('update:page', $event)"
        @update:page-size="emit('update:pageSize', $event)"
      />
    </div>
  </section>
</template>

<style scoped lang="scss">
.member-picker__main {
  display: flex;
  min-width: 0;
  min-height: 0;
  height: 100%;
  flex: 1;
  flex-direction: column;
  overflow: hidden;
  border-right: 1px solid var(--mp-border, #eef0f3);
  font-family: inherit;
}

.member-picker__toolbar {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  gap: 12px;
  padding: 12px 16px 8px;
}

.member-picker__search {
  flex: 1;
  min-width: 0;

  :deep(.el-input__wrapper) {
    border-radius: 6px;
    box-shadow: 0 0 0 1px var(--mp-border, #eef0f3) inset;
  }

  :deep(.el-input__inner) {
    font-family: inherit;
    font-size: var(--mp-text-body, 13px);
    color: var(--mp-text-regular, #373c43);

    &::placeholder {
      color: var(--mp-text-caption, #a8adb4);
    }
  }
}

.member-picker__select-all {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  gap: 6px;
  font-size: var(--mp-text-body, 13px);
  color: var(--mp-text-secondary, #646a73);
  white-space: nowrap;
  cursor: pointer;
  user-select: none;
}

.member-picker__list-header {
  flex-shrink: 0;
  margin: 0 16px;
  padding: 7px 12px;
  border-radius: 6px;
  background: var(--mp-border-light, #f5f6f7);
  font-size: var(--mp-text-sm, 12px);
  font-weight: var(--mp-text-weight-medium, 500);
  color: var(--mp-text-secondary, #646a73);
}

.member-picker__list-wrap {
  flex: 1;
  min-height: 0;
  margin: 8px 0 0;
  padding: 0 16px;
  overflow: auto;
}

.member-picker__list {
  margin: 0;
  padding: 0;
  list-style: none;
}

.member-card {
  min-height: 56px;
  margin-bottom: 4px;
  border-radius: 6px;
  cursor: pointer;
  transition: background-color 0.15s ease;

  &:last-child {
    margin-bottom: 0;
  }

  &:hover {
    background: var(--mp-bg-hover, #f5f6f7);
  }

  &.is-selected {
    background: var(--mp-bg-selected, rgba(51, 112, 255, 0.06));
  }

  &.is-selected:hover {
    background: var(--mp-bg-selected, rgba(51, 112, 255, 0.06));
  }

  &.is-readonly {
    cursor: default;
  }
}

.member-card__inner {
  display: flex;
  min-height: 56px;
  align-items: center;
  padding: 0 12px;
  gap: 12px;
}

.member-card__checkbox {
  flex-shrink: 0;
  height: auto;
  margin-right: 0;

  :deep(.el-checkbox__label) {
    display: none;
  }
}

.member-card__body {
  max-width: 480px;
  flex-shrink: 0;
  text-align: left;
}

.member-card__primary {
  display: flex;
  align-items: center;
  gap: 8px;
  line-height: 20px;
}

.member-card__name {
  font-size: var(--mp-text-body, 13px);
  font-weight: var(--mp-text-weight-semibold, 600);
  color: var(--mp-text-primary, #1f2329);
  letter-spacing: -0.01em;
}

.member-card__frozen {
  flex-shrink: 0;
  padding: 0 6px;
  border-radius: 4px;
  background: #f2f3f5;
  color: #8f959e;
  font-size: 12px;
  line-height: 18px;
}

.member-card.is-frozen-locked {
  cursor: not-allowed;
}

.member-card__job-no {
  font-size: var(--mp-text-sm, 12px);
  color: var(--mp-text-tertiary, #8f959e);
  font-weight: var(--mp-text-weight-medium, 500);
}

.member-card__secondary {
  margin-top: 2px;
  font-size: var(--mp-text-sm, 12px);
  color: var(--mp-text-tertiary, #8f959e);
  line-height: 18px;
}

.member-picker__pagination {
  flex-shrink: 0;
  min-width: 0;
  padding: 8px 12px 10px;
  border-top: 1px solid var(--mp-border, #eef0f3);
  background: #fff;
}

.member-picker__pagination-control {
  width: 100%;
  min-width: 0;
}

.member-picker__pagination :deep(.el-pagination) {
  --el-pagination-hover-color: var(--mp-primary, #3370ff);
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: 6px 8px;
  width: 100%;
  min-width: 0;
  margin: 0;
  font-family: inherit;

  .el-pagination__sizes {
    margin: 0;
  }

  .el-pager li.is-active {
    background-color: var(--mp-primary, #3370ff);
  }
}

.member-picker__empty {
  padding: 24px 0;

  :deep(.el-empty__description) {
    font-family: inherit;
    font-size: var(--mp-text-sm, 12px);
    color: var(--mp-text-caption, #a8adb4);
  }
}
</style>
