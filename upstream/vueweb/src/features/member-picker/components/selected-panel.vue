<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import type { ElInput } from 'element-plus';
import { Close, Search } from '@element-plus/icons-vue';
import type { MemberPickerRow } from '../types';

defineOptions({ name: 'MemberPickerSelectedPanel' });

const props = defineProps<{
  /** 已选成员列表（由 composable 计算后传入） */
  members: MemberPickerRow[];
  readonly?: boolean;
}>();

const emit = defineEmits<{
  /** 移除单个已选成员 */
  remove: [id: string];
  /** 清空全部已选 */
  clear: [];
}>();

const searchKeyword = ref('');
const searchActive = ref(false);
const searchInputRef = ref<InstanceType<typeof ElInput>>();

const filteredMembers = computed(() => {
  const keyword = searchKeyword.value.trim().toLowerCase();
  if (!keyword) return props.members;

  return props.members.filter((member) => {
    return (
      member.name.toLowerCase().includes(keyword) ||
      member.jobNo.toLowerCase().includes(keyword) ||
      member.department.toLowerCase().includes(keyword) ||
      member.role.toLowerCase().includes(keyword)
    );
  });
});

function openSearch() {
  searchActive.value = true;
  nextTick(() => {
    searchInputRef.value?.focus();
  });
}

function closeSearchIfIdle() {
  if (!searchKeyword.value.trim()) {
    searchActive.value = false;
  }
}

function handleSearchBlur() {
  window.setTimeout(() => {
    closeSearchIfIdle();
  }, 150);
}
</script>

<template>
  <aside class="member-picker__selected">
    <div class="member-picker__selected-header">
      <span class="member-picker__selected-title">已选成员（{{ members.length }}）</span>
      <div class="selected-panel-actions">
        <div class="org-sidebar-search" :class="{ 'is-active': searchActive }">
          <ElInput
            v-show="searchActive"
            ref="searchInputRef"
            v-model="searchKeyword"
            clearable
            class="org-sidebar-search__input"
            placeholder="搜索已选"
            @blur="handleSearchBlur"
          />
          <ElButton
            v-show="!searchActive"
            class="org-sidebar-search__trigger org-sidebar-action-btn"
            text
            :icon="Search"
            aria-label="搜索已选成员"
            @mouseenter="openSearch"
            @click="openSearch"
          />
        </div>
        <button
          v-if="!readonly"
          type="button"
          class="member-picker__clear-btn"
          :disabled="!members.length"
          @click="emit('clear')"
        >
          清空
        </button>
      </div>
    </div>

    <ul v-if="filteredMembers.length" class="member-picker__selected-list">
      <li v-for="member in filteredMembers" :key="member.id" :data-ai-picked="member.id" class="member-picker__selected-item">
        <div class="member-picker__member">
          <div class="member-picker__member-line1">
            <span class="member-picker__member-name">{{ member.name }}</span>
            <span class="member-picker__member-no">{{ member.jobNo }}</span>
          </div>
          <div class="member-picker__member-line2">{{ member.department }} / {{ member.role }}</div>
        </div>
        <button
          v-if="!readonly"
          type="button"
          class="member-picker__remove-btn"
          aria-label="移除"
          @click="emit('remove', member.id)"
        >
          <ElIcon :size="12"><Close /></ElIcon>
        </button>
      </li>
    </ul>

    <div v-else-if="members.length" class="member-picker__empty">暂无匹配成员</div>
    <div v-else class="member-picker__empty">暂未选择成员</div>
  </aside>
</template>

<style scoped lang="scss">
.member-picker__selected {
  display: flex;
  width: 280px;
  flex-shrink: 0;
  flex-direction: column;
  background: #fff;
  font-family: inherit;
}

.member-picker__selected-header {
  display: flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: space-between;
  height: 44px;
  padding: 0 12px;
  border-bottom: 1px solid var(--mp-border, #eef0f3);
}

.member-picker__selected-title {
  flex-shrink: 0;
  font-size: var(--mp-text-body, 13px);
  font-weight: var(--mp-text-weight-semibold, 600);
  color: var(--mp-text-primary, #1f2329);
  letter-spacing: -0.01em;
}

.selected-panel-actions {
  display: flex;
  flex: 1;
  align-items: center;
  justify-content: flex-end;
  gap: 6px;
  min-width: 0;
}

.org-sidebar-search {
  position: relative;
  width: 24px;
  height: 28px;
  flex-shrink: 0;
  transition: width 0.25s cubic-bezier(0.4, 0, 0.2, 1);

  &.is-active {
    width: 132px;
  }

  &__trigger {
    position: absolute;
    top: 50%;
    right: 0;
    transform: translateY(-50%);
  }

  &__input {
    position: absolute;
    top: 0;
    right: 0;
    width: 132px;

    :deep(.el-input__wrapper) {
      height: 28px;
      min-height: 28px;
      padding-top: 0;
      padding-bottom: 0;
      box-shadow: 0 0 0 1px var(--mp-border, #eef0f3) inset;
    }

    :deep(.el-input__inner) {
      height: 26px;
      line-height: 26px;
      font-family: inherit;
      font-size: var(--mp-text-sm, 12px);
      color: var(--mp-text-regular, #373c43);
    }
  }
}

.org-sidebar-action-btn {
  width: 24px;
  height: 24px;
  padding: 0;
  border-radius: 6px;
  color: var(--mp-text-secondary, #646a73);

  &:hover {
    background: var(--mp-bg-hover, #f5f6f7);
    color: var(--mp-primary, #3370ff);
  }
}

.member-picker__clear-btn {
  flex-shrink: 0;
  border: none;
  background: transparent;
  font-family: inherit;
  font-size: var(--mp-text-sm, 12px);
  color: var(--mp-primary, #3370ff);
  cursor: pointer;
  line-height: 1;

  &:disabled {
    color: var(--mp-text-caption, #a8adb4);
    cursor: not-allowed;
  }

  &:not(:disabled):hover {
    opacity: 0.85;
  }
}

.member-picker__selected-list {
  flex: 1;
  min-height: 0;
  margin: 0;
  padding: 4px 8px;
  overflow: auto;
  list-style: none;
}

.member-picker__selected-item {
  display: flex;
  align-items: flex-start;
  gap: 4px;
  padding: 8px 4px;
  border-radius: 6px;
  transition: background-color 0.15s ease;

  &:hover {
    background: var(--mp-bg-hover, #f5f6f7);
  }
}

.member-picker__member {
  flex: 1;
  min-width: 0;
}

.member-picker__member-line1 {
  display: flex;
  align-items: center;
  gap: 6px;
}

.member-picker__member-name {
  overflow: hidden;
  font-size: var(--mp-text-body, 13px);
  font-weight: var(--mp-text-weight-semibold, 600);
  color: var(--mp-text-primary, #1f2329);
  text-overflow: ellipsis;
  white-space: nowrap;
  letter-spacing: -0.01em;
}

.member-picker__member-no {
  flex-shrink: 0;
  font-size: var(--mp-text-sm, 12px);
  color: var(--mp-text-tertiary, #8f959e);
}

.member-picker__member-line2 {
  overflow: hidden;
  margin-top: 2px;
  font-size: var(--mp-text-sm, 12px);
  color: var(--mp-text-tertiary, #8f959e);
  line-height: 1.3;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.member-picker__remove-btn {
  display: flex;
  width: 18px;
  height: 18px;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  border: none;
  border-radius: 4px;
  background: transparent;
  color: var(--mp-text-caption, #a8adb4);
  cursor: pointer;

  &:hover {
    background: var(--mp-border-light, #f5f6f7);
    color: var(--mp-text-tertiary, #8f959e);
  }
}

.member-picker__empty {
  flex: 1;
  padding: 16px 12px;
  font-size: var(--mp-text-sm, 12px);
  color: var(--mp-text-caption, #a8adb4);
  text-align: center;
}
</style>
