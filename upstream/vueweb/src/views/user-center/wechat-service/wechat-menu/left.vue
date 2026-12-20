<script setup lang="ts">
import { ref, watch } from 'vue';
import { VueDraggable } from 'vue-draggable-plus';
import { ArrowDown, ArrowRight, Delete, Edit, Plus, Rank } from '@element-plus/icons-vue';
import { useWechatEditAccess } from '../use-wechat-access';

const canEdit = useWechatEditAccess();

defineOptions({ name: 'WechatMenuLeft' });

const MAX_LEVEL2_COUNT = 5;

interface WechatMenuNode {
  id: string;
  name: string;
  type: 'none' | 'link' | 'click';
  url: string;
  key: string;
  sort: number;
  enabled: boolean;
  children?: WechatMenuNode[];
}

const menuTree = defineModel<WechatMenuNode[]>('menuTree', { required: true });

const props = defineProps<{
  selectedId: string | null;
  canAddLevel1: boolean;
}>();

const emit = defineEmits<{
  select: [id: string];
  addLevel1: [];
  addLevel2: [];
  delete: [id: string];
  reorderLevel1: [];
  reorderLevel2: [parentId: string];
}>();

function handleAddLevel2(level1Id: string) {
  emit('select', level1Id);
  emit('addLevel2');
}

function canAddLevel2For(level1: WechatMenuNode) {
  return (level1.children?.length ?? 0) < MAX_LEVEL2_COUNT;
}

function level1ChildCount(level1: WechatMenuNode) {
  return level1.children?.length ?? 0;
}

const expandedIds = ref<Set<string>>(new Set());

function hasChildren(node: WechatMenuNode) {
  return (node.children?.length ?? 0) > 0;
}

function isExpanded(id: string) {
  return expandedIds.value.has(id);
}

function toggleExpand(id: string) {
  const next = new Set(expandedIds.value);
  if (next.has(id)) next.delete(id);
  else next.add(id);
  expandedIds.value = next;
}

function ensureExpanded(id: string) {
  if (!expandedIds.value.has(id)) {
    expandedIds.value = new Set([...expandedIds.value, id]);
  }
}

function syncExpandedState() {
  const next = new Set(expandedIds.value);
  menuTree.value.forEach((item) => {
    if (hasChildren(item)) next.add(item.id);
  });
  expandedIds.value = next;
}

function findParentId(nodeId: string): string | null {
  for (const level1 of menuTree.value) {
    if (level1.children?.some((child) => child.id === nodeId)) return level1.id;
  }
  return null;
}

watch(
  () => props.selectedId,
  (id) => {
    if (!id) return;
    const parentId = findParentId(id);
    if (parentId) ensureExpanded(parentId);
  },
  { immediate: true },
);

watch(menuTree, syncExpandedState, { immediate: true, deep: true });
</script>

<template>
  <aside class="wechat-menu-page__panel wechat-menu-page__panel--tree">
    <header class="wechat-menu-page__panel-head">
      <h4 class="wechat-menu-page__panel-title">菜单结构</h4>
      <ElButton
        type="primary"
        link
        :disabled="!canEdit || !canAddLevel1"
        @click="emit('addLevel1')"
      >
        + 新增一级菜单
      </ElButton>
    </header>

    <div class="wechat-menu-page__panel-body">
      <div v-if="!menuTree.length" class="wechat-menu-tree__empty">暂无菜单，请先新增一级菜单</div>

      <VueDraggable
        v-else
        v-model="menuTree"
        :disabled="!canEdit"
        class="wechat-menu-tree"
        handle=".wechat-menu-tree__drag"
        ghost-class="wechat-menu-tree__ghost"
        :animation="0"
        @end="emit('reorderLevel1')"
      >
        <div v-for="level1 in menuTree" :key="level1.id" class="wechat-menu-tree__group">
          <div
            class="wechat-menu-tree__item wechat-menu-tree__item--level1"
            :class="{ 'is-active': selectedId === level1.id }"
            @click="emit('select', level1.id)"
          >
            <span class="wechat-menu-tree__drag" @click.stop>
              <ElIcon :size="14"><Rank /></ElIcon>
            </span>
            <button
              type="button"
              class="wechat-menu-tree__expand"
              :class="{ 'is-placeholder': !hasChildren(level1) }"
              @click.stop="hasChildren(level1) && toggleExpand(level1.id)"
            >
              <ElIcon v-if="hasChildren(level1)" :size="12">
                <ArrowDown v-if="isExpanded(level1.id)" />
                <ArrowRight v-else />
              </ElIcon>
            </button>
            <span class="wechat-menu-tree__name">
              {{ level1.name }}
              <span class="wechat-menu-tree__count">
                ({{ level1ChildCount(level1) }}/{{ MAX_LEVEL2_COUNT }})
              </span>
            </span>
            <span class="wechat-menu-tree__actions" @click.stop>
              <button
                type="button"
                class="wechat-menu-tree__action-btn"
                title="新增子菜单"
                :disabled="!canEdit || !canAddLevel2For(level1)"
                @click="handleAddLevel2(level1.id)"
              >
                <ElIcon :size="14"><Plus /></ElIcon>
              </button>
              <button
                type="button"
                class="wechat-menu-tree__action-btn"
                title="编辑"
                @click="emit('select', level1.id)"
              >
                <ElIcon :size="14"><Edit /></ElIcon>
              </button>
              <button
                :disabled="!canEdit"
                type="button"
                class="wechat-menu-tree__action-btn is-danger"
                title="删除"
                @click="emit('delete', level1.id)"
              >
                <ElIcon :size="14"><Delete /></ElIcon>
              </button>
            </span>
          </div>

          <VueDraggable
            v-if="hasChildren(level1) && isExpanded(level1.id)"
            v-model="level1.children"
            :disabled="!canEdit"
            class="wechat-menu-tree__children"
            handle=".wechat-menu-tree__drag"
            ghost-class="wechat-menu-tree__ghost"
            :animation="0"
            @end="emit('reorderLevel2', level1.id)"
          >
            <div
              v-for="level2 in level1.children"
              :key="level2.id"
              class="wechat-menu-tree__item wechat-menu-tree__item--level2"
              :class="{ 'is-active': selectedId === level2.id }"
              @click="emit('select', level2.id)"
            >
              <span class="wechat-menu-tree__drag" @click.stop>
                <ElIcon :size="14"><Rank /></ElIcon>
              </span>
              <span class="wechat-menu-tree__name">{{ level2.name }}</span>
              <span class="wechat-menu-tree__actions" @click.stop>
                <button
                  type="button"
                  class="wechat-menu-tree__action-btn"
                  title="编辑"
                  @click="emit('select', level2.id)"
                >
                  <ElIcon :size="14"><Edit /></ElIcon>
                </button>
                <button
                  :disabled="!canEdit"
                  type="button"
                  class="wechat-menu-tree__action-btn is-danger"
                  title="删除"
                  @click="emit('delete', level2.id)"
                >
                  <ElIcon :size="14"><Delete /></ElIcon>
                </button>
              </span>
            </div>
          </VueDraggable>
        </div>
      </VueDraggable>
    </div>
  </aside>
</template>

<style scoped lang="scss">
.wechat-menu-page__panel {
  display: flex;
  min-width: 0;
  min-height: 0;
  flex-direction: column;
  overflow: hidden;
  border: 1px solid var(--wcm-border);
  border-radius: var(--wcm-radius);
  background: var(--wcm-card);
  box-shadow: none;
}

.wechat-menu-page__panel--preview {
  width: var(--wcm-preview-col-width);
  min-width: var(--wcm-preview-col-width);
  max-width: var(--wcm-preview-col-width);
  flex-shrink: 0;
}

.wechat-menu-page__panel--tree .wechat-menu-page__panel-body,
.wechat-menu-page__panel--form .wechat-menu-page__panel-body {
  overflow-x: hidden;
  overflow-y: auto;
}

.wechat-menu-page__panel--preview .wechat-menu-page__panel-body {
  display: flex;
  min-height: 0;
  flex-direction: column;
  overflow: hidden;
}

.wechat-menu-page__panel-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  height: 44px;
  padding: 0 16px;
  border-bottom: 1px solid var(--wcm-border);
  background: var(--wcm-panel-head-bg);
}

.wechat-menu-page__panel-title {
  margin: 0;
  color: var(--wcm-text);
  font-size: 14px;
  font-weight: 500;
  line-height: 22px;
}

.wechat-menu-page__panel-body {
  min-height: 0;
  flex: 1;
  overflow: auto;
  background: var(--wcm-card);
}

.wechat-menu-page__panel-head :deep(.el-button.is-link) {
  height: auto;
  padding: 0;
  border: none;
  color: var(--wcm-accent);
  font-size: 13px;
  font-weight: 400;
  box-shadow: none;

  &.is-disabled {
    color: var(--wcm-text-placeholder);
  }
}

// ---- 菜单树 ----
.wechat-menu-tree {
  margin: 0;
  padding: 4px 0;
}

.wechat-menu-tree__group,
.wechat-menu-tree__children {
  margin: 0;
  padding: 0;
}

.wechat-menu-tree__empty {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 160px;
  color: var(--wcm-text-secondary);
  font-size: 13px;
}

.wechat-menu-tree__item {
  position: relative;
  display: flex;
  align-items: center;
  gap: 4px;
  min-height: 36px;
  padding: 0 12px 0 8px;
  cursor: pointer;

  &:hover {
    background: var(--wcm-hover-bg);

    .wechat-menu-tree__actions {
      opacity: 1;
    }
  }

  &.is-active {
    background: var(--wcm-active-bg);

    .wechat-menu-tree__actions {
      opacity: 1;
    }

    &::before {
      position: absolute;
      top: 0;
      bottom: 0;
      left: 0;
      width: 3px;
      background: var(--wcm-accent);
      content: '';
    }
  }
}

.wechat-menu-tree__item--level2 {
  padding-left: 24px;
}

.wechat-menu-tree__drag {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 16px;
  height: 16px;
  flex-shrink: 0;
  color: var(--wcm-text-placeholder);
  cursor: grab;

  &:active {
    cursor: grabbing;
  }
}

.wechat-menu-tree__ghost {
  opacity: 0.6;
  background: var(--wcm-hover-bg);
}

.wechat-menu-tree__expand {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 16px;
  height: 16px;
  flex-shrink: 0;
  padding: 0;
  border: none;
  background: transparent;
  color: var(--wcm-text-secondary);
  cursor: pointer;

  &.is-placeholder {
    visibility: hidden;
  }
}

.wechat-menu-tree__name {
  min-width: 0;
  flex: 1;
  overflow: hidden;
  color: var(--wcm-text);
  font-size: 13px;
  line-height: 22px;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.wechat-menu-tree__count {
  margin-left: 4px;
  color: var(--wcm-text-placeholder);
  font-size: 12px;
  font-weight: 400;
}

.wechat-menu-tree__actions {
  display: flex;
  align-items: center;
  flex-shrink: 0;
  gap: 0;
  opacity: 0;
  transition: opacity 0.15s ease;
}

.wechat-menu-tree__action-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 24px;
  height: 24px;
  padding: 0;
  border: none;
  background: transparent;
  color: var(--wcm-text-secondary);
  cursor: pointer;

  &:hover {
    color: var(--wcm-accent);
  }

  &.is-danger:hover {
    color: #f53f3f;
  }

  &:disabled {
    cursor: not-allowed;
    opacity: 0.35;
  }
}
</style>
