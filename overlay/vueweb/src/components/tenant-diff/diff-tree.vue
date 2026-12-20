<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { ElBadge, ElEmpty, ElIcon, ElSwitch, ElTabPane, ElTabs, ElTag, ElTree } from 'element-plus';
import { countByType, filterTree, findFirst, findNode, isChanged, opMeta, typeMeta, walk } from './diff-utils';
import type { DiffData, DiffNode } from './types';

/**
 * 差异对象树（从 G 的 delegation-review/modules/diff-tree.vue 复制抽取，MZ11）：系统 → 栏目 → 表单 → 字段 / 审批 / 打印。
 * 不用 ElTree 的 filter-node-method：它整节点显隐，「只看有变化」时挂子节点的父节点会被藏掉；这里先裁剪成新数组。
 */
defineOptions({ name: 'TenantDiffTree' });

type TypeTab = string;

const props = withDefaults(defineProps<{ diff: DiffData | null; selectedKey?: string | null; maxHeight?: number | string }>(), {
  selectedKey: null,
  maxHeight: 640,
});

const emit = defineEmits<{ select: [node: DiffNode] }>();

const onlyChanged = ref(true);
const typeTab = ref<TypeTab>('all');
const treeRef = ref<InstanceType<typeof ElTree>>();

const TABS: { name: TypeTab; label: string }[] = [
  { name: 'all', label: '全部' },
  { name: 'system', label: '系统' },
  { name: 'column', label: '栏目' },
  { name: 'form', label: '表单' },
  { name: 'field', label: '字段' },
  { name: 'approval', label: '审批' },
  { name: 'print', label: '打印' },
];

const counts = computed(() => countByType(props.diff));
function countOf(name: TypeTab) {
  return name === 'all' ? 0 : (counts.value[name] ?? 0);
}
const data = computed(() => filterTree(props.diff?.tree, onlyChanged.value, typeTab.value));

/** 默认展开：子孙里有变化的节点；太多时只展开前 300 个，避免首屏卡顿 */
const expandedKeys = computed(() => {
  const keys: string[] = [];
  walk(data.value, (n) => {
    if (!n.children?.length) return;
    if (findFirst(n.children, isChanged)) keys.push(n.key);
  });
  return keys.slice(0, 300);
});

const treeProps = { label: 'name', children: 'children' };
const bodyStyle = computed(() => ({ maxHeight: typeof props.maxHeight === 'number' ? `${props.maxHeight}px` : props.maxHeight }));

watch(
  () => props.selectedKey,
  async (key) => {
    await nextTick();
    treeRef.value?.setCurrentKey(key ?? undefined);
  },
);

/** 外部定位（如扫描报告点某个对象）：看不到就先放开过滤，再展开祖先、选中并滚到可见处 */
async function focus(key: string) {
  const raw = findNode(props.diff?.tree, key);
  if (!raw) return false;
  if (!findNode(data.value, key)) {
    typeTab.value = 'all';
    onlyChanged.value = false;
    await nextTick();
  }
  await nextTick();
  const tree = treeRef.value;
  if (!tree) return false;
  tree.getNode(key)?.parent?.expand(undefined, true);
  tree.setCurrentKey(key);
  emit('select', raw);
  await nextTick();
  (tree.$el as HTMLElement | undefined)?.querySelector('.el-tree-node.is-current')?.scrollIntoView({ block: 'center', behavior: 'smooth' });
  return true;
}

defineExpose({ focus });
</script>

<template>
  <div class="td-tree">
    <div class="td-tree__bar">
      <ElTabs v-model="typeTab" class="td-tree__tabs">
        <ElTabPane v-for="t in TABS" :key="t.name" :name="t.name">
          <template #label>
            <ElBadge v-if="countOf(t.name)" :value="countOf(t.name)" :max="99" type="info" class="td-tree__badge">
              {{ t.label }}
            </ElBadge>
            <span v-else>{{ t.label }}</span>
          </template>
        </ElTabPane>
      </ElTabs>
      <label class="td-tree__toggle">
        <ElSwitch v-model="onlyChanged" size="small" />
        <span>只看有变化</span>
      </label>
    </div>

    <div class="td-tree__body" :style="bodyStyle">
      <ElTree
        v-if="data.length"
        ref="treeRef"
        :data="data"
        :props="treeProps"
        node-key="key"
        :default-expanded-keys="expandedKeys"
        :current-node-key="selectedKey ?? undefined"
        :expand-on-click-node="false"
        highlight-current
        @node-click="(n: DiffNode) => emit('select', n)"
      >
        <template #default="{ data: n }">
          <div class="td-node" :class="{ 'is-dim': n.op === 'unchanged' }">
            <span class="td-op" :class="`is-${n.op}`" :title="opMeta(n.op).label">{{ opMeta(n.op).short }}</span>
            <ElIcon class="td-node__icon"><component :is="typeMeta(n.type).icon" /></ElIcon>
            <span class="td-node__type">{{ typeMeta(n.type).label }}</span>
            <span class="td-node__name" :title="n.name">{{ n.name || n.key }}</span>
            <ElTag v-if="n.is_new" size="small" type="success" effect="plain" round>新建</ElTag>
            <ElTag v-if="n.reference_only" size="small" type="info" effect="plain" round>只读引用</ElTag>
            <ElTag v-if="n.type_change && !n.type_change.compatible" size="small" type="danger" effect="plain" round>类型不兼容</ElTag>
          </div>
        </template>
      </ElTree>
      <ElEmpty v-else :image-size="80" :description="onlyChanged ? '当前分类下没有变化' : '没有对象'" />
    </div>
  </div>
</template>

<style scoped lang="scss">
@use './diff.scss' as *;

.td-tree {
  display: flex;
  flex-direction: column;
  min-height: 0;

  &__bar {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 4px 14px 0;
    border-bottom: 1px solid var(--el-border-color-lighter);
  }

  &__tabs {
    flex: 1;
    min-width: 0;

    :deep(.el-tabs__header) {
      margin: 0;
    }

    :deep(.el-tabs__nav-wrap::after) {
      display: none;
    }

    :deep(.el-tabs__item) {
      height: 40px;
      padding: 0 10px;
    }
  }

  &__badge :deep(.el-badge__content) {
    transform: translate(70%, -20%) scale(0.85);
  }

  &__toggle {
    display: inline-flex;
    flex: none;
    align-items: center;
    gap: 6px;
    font-size: 12px;
    color: var(--el-text-color-regular);
    cursor: pointer;
  }

  &__body {
    flex: 1;
    min-height: 0;
    overflow: auto;
    padding: 8px 6px 12px;

    :deep(.el-tree-node__content) {
      height: 32px;
      border-radius: 8px;
    }
  }
}

.td-node {
  display: flex;
  flex: 1;
  align-items: center;
  gap: 6px;
  min-width: 0;
  padding-right: 8px;
  font-size: 13px;

  &.is-dim {
    color: var(--el-text-color-secondary);
  }

  &__icon {
    flex: none;
    color: var(--el-text-color-secondary);
  }

  &__type {
    flex: none;
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }

  &__name {
    overflow: hidden;
    min-width: 0;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}

.td-op {
  @include td-op-badge;
}
</style>
