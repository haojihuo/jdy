<script setup lang="ts">
import { computed } from 'vue';
import { ElBadge, ElButton, ElIcon, ElMessageBox } from 'element-plus';
import { Delete, Plus } from '@element-plus/icons-vue';
import type { GuideSessionRow } from '@/service/api/ai-guide';
import { groupSessions } from './guide-turn';

const props = defineProps<{
  sessions: GuideSessionRow[];
  activeId: number | null;
  /** 正在回答：先停止才能切换 */
  disabled: boolean;
  /** 等我审核的改动有几项；null = 没开配置功能，不显示入口 */
  reviews: number | null;
}>();
const emit = defineEmits<{ create: []; open: [id: number]; remove: [id: number]; review: [] }>();

const groups = computed(() => groupSessions(props.sessions));

async function confirmRemove(s: GuideSessionRow) {
  try {
    await ElMessageBox.confirm(`删除「${s.title || '未命名对话'}」和里面的全部问答？`, '删除对话', {
      type: 'warning',
      confirmButtonText: '删除',
      cancelButtonText: '取消',
    });
  } catch {
    return;
  }
  emit('remove', s.id);
}
</script>

<template>
  <aside class="sessions">
    <ElButton :icon="Plus" :disabled="disabled" @click="emit('create')">新对话</ElButton>
    <button v-if="reviews !== null" type="button" class="sessions__review" @click="emit('review')">
      待审核的改动
      <ElBadge :value="reviews" :hidden="!reviews" type="warning" />
    </button>
    <div class="sessions__list">
      <section v-for="g in groups" :key="g.label">
        <h3 class="sessions__label">{{ g.label }}</h3>
        <div
          v-for="s in g.items"
          :key="s.id"
          class="sessions__item"
          :class="{ 'is-active': s.id === activeId }"
        >
          <button
            type="button"
            class="sessions__open"
            :disabled="disabled"
            :title="disabled ? '正在回答，停止后再切换' : s.title || '未命名对话'"
            :aria-current="s.id === activeId || undefined"
            @click="emit('open', s.id)"
          >
            {{ s.title || '未命名对话' }}
          </button>
          <button
            type="button"
            class="sessions__del"
            aria-label="删除对话"
            title="删除"
            :disabled="disabled"
            @click="confirmRemove(s)"
          >
            <ElIcon :size="14"><Delete /></ElIcon>
          </button>
        </div>
      </section>
      <p v-if="!sessions.length" class="sessions__empty">还没有对话</p>
    </div>
  </aside>
</template>

<style scoped lang="scss">
.sessions {
  display: flex;
  flex: none;
  flex-direction: column;
  width: 220px;
  padding: 12px;
  border-right: 1px solid var(--el-border-color-lighter);
  background: var(--el-fill-color-lighter);
}

.sessions__review {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-top: 8px;
  padding: 7px 8px;
  border: 0;
  border-radius: 6px;
  background: none;
  color: var(--el-text-color-primary);
  font-size: 13px;
  cursor: pointer;

  &:hover {
    background: var(--el-fill-color);
  }
}

.sessions__list {
  flex: 1;
  min-height: 0;
  margin-top: 4px;
  overflow-y: auto;
}

.sessions__label {
  margin: 12px 8px 4px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  font-weight: 400;
}

.sessions__item {
  display: flex;
  align-items: center;
  border-radius: 6px;

  &:hover {
    background: var(--el-fill-color);
  }

  &.is-active {
    background: var(--el-color-primary-light-9);
  }
}

.sessions__open {
  flex: 1;
  min-width: 0;
  padding: 7px 8px;
  border: 0;
  overflow: hidden;
  background: none;
  color: var(--el-text-color-primary);
  font-size: 13px;
  text-align: left;
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: pointer;
}

.sessions__del {
  display: inline-flex;
  padding: 6px;
  border: 0;
  background: none;
  color: var(--el-text-color-secondary);
  opacity: 0;
  cursor: pointer;

  .sessions__item:hover &,
  &:focus-visible {
    opacity: 1;
  }

  &:hover {
    color: var(--el-color-danger);
  }
}

.sessions__open:disabled,
.sessions__del:disabled {
  cursor: not-allowed;
}

.sessions button:focus-visible {
  outline: 2px solid var(--el-color-primary);
  outline-offset: -2px;
}

.sessions__empty {
  margin: 24px 0;
  color: var(--el-text-color-secondary);
  font-size: 13px;
  text-align: center;
}
</style>
