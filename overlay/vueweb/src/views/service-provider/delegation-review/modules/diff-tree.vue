<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { ElBadge, ElEmpty, ElIcon, ElSwitch, ElTabPane, ElTabs, ElTag, ElTree } from 'element-plus';
import { countByType, filterTree, findFirst, findNode, isChanged, opMeta, typeMeta, walk } from './review-utils';

/**
 * 左侧差异树：系统 → 栏目 → 表单 → 字段 / 审批 / 打印。
 *
 * 为什么不用 ElTree 自带的 filter-node-method：它只能整节点显隐，「只看有变化」时
 * 父节点（op = unchanged，只是挂子节点用的）会被一起藏掉，子节点就没了上下文。
 * 这里先把树按条件裁剪成新数组（命中节点 + 通往它的路径）再交给 ElTree。
 */
defineOptions({ name: 'DelegationReviewDiffTree' });

type DiffNode = Api.PartnerSandbox.DiffNode;
type TypeTab = Api.PartnerSandbox.ObjectType | 'all';

const props = defineProps<{
  review: Api.PartnerSandbox.Review | null;
  selectedKey: string | null;
}>();

const emit = defineEmits<{
  select: [node: DiffNode];
}>();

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

const counts = computed(() => countByType(props.review));

function countOf(name: TypeTab) {
  return name === 'all' ? 0 : (counts.value[name] ?? 0);
}
const data = computed(() => filterTree(props.review?.tree, onlyChanged.value, typeTab.value));

/** 默认展开：子孙里有变化的节点都展开，否则几百个字段的大表单一打开就是一屏「未变」 */
const expandedKeys = computed(() => {
  const keys: string[] = [];
  walk(data.value, (n) => {
    if (!n.children?.length) return;
    if (findFirst(n.children, isChanged)) keys.push(n.key);
  });
  // 太多时只展开前 300 个，避免首屏渲染卡顿
  return keys.slice(0, 300);
});

const treeProps = { label: 'name', children: 'children' };

function onNodeClick(n: DiffNode) {
  emit('select', n);
}

watch(
  () => props.selectedKey,
  async (key) => {
    await nextTick();
    treeRef.value?.setCurrentKey(key ?? undefined);
  },
);

/**
 * 从 lint 面板定位到某个对象：当前过滤条件下看不到它就先放开过滤，
 * 再展开它的所有祖先、设为当前节点并滚到可见处。
 */
async function focus(key: string) {
  const raw = findNode(props.review?.tree, key);
  if (!raw) return false;
  if (!findNode(data.value, key)) {
    typeTab.value = 'all';
    onlyChanged.value = false;
    await nextTick();
  }
  await nextTick();
  const tree = treeRef.value;
  if (!tree) return false;
  const node = tree.getNode(key);
  // Node.expand(callback, expandParent)：第二个参数为 true 时连同祖先一起展开
  node?.parent?.expand(undefined, true);
  tree.setCurrentKey(key);
  emit('select', raw);
  await nextTick();
  const el = (tree.$el as HTMLElement | undefined)?.querySelector('.el-tree-node.is-current');
  el?.scrollIntoView({ block: 'center', behavior: 'smooth' });
  return true;
}

defineExpose({ focus });
</script>

<template>
  <div class="dr-tree">
    <div class="dr-tree__bar">
      <ElTabs v-model="typeTab" class="dr-tree__tabs">
        <ElTabPane v-for="t in TABS" :key="t.name" :name="t.name">
          <template #label>
            <ElBadge
              v-if="countOf(t.name)"
              :value="countOf(t.name)"
              :max="99"
              type="info"
              class="dr-tree__badge"
            >
              {{ t.label }}
            </ElBadge>
            <span v-else>{{ t.label }}</span>
          </template>
        </ElTabPane>
      </ElTabs>
      <label class="dr-tree__toggle">
        <ElSwitch v-model="onlyChanged" size="small" />
        <span>只看有变化</span>
      </label>
    </div>

    <div class="dr-tree__body">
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
        @node-click="onNodeClick"
      >
        <template #default="{ data: n }">
          <div class="dr-node" :class="{ 'is-dim': n.op === 'unchanged' }">
            <span class="dr-op" :class="`is-${n.op}`" :title="opMeta(n.op).label">{{ opMeta(n.op).short }}</span>
            <ElIcon class="dr-node__icon"><component :is="typeMeta(n.type).icon" /></ElIcon>
            <span class="dr-node__type">{{ typeMeta(n.type).label }}</span>
            <span class="dr-node__name" :title="n.name">{{ n.name || n.key }}</span>
            <ElTag v-if="n.is_new" size="small" type="success" effect="plain" round>新建</ElTag>
            <ElTag v-if="n.reference_only" size="small" type="info" effect="plain" round>只读引用</ElTag>
            <ElTag v-if="n.type_change && !n.type_change.compatible" size="small" type="danger" effect="plain" round>
              类型不兼容
            </ElTag>
          </div>
        </template>
      </ElTree>
      <ElEmpty v-else :image-size="80" :description="onlyChanged ? '当前分类下没有变化' : '没有对象'" />
    </div>
  </div>
</template>

<style scoped lang="scss">
@use './review.scss' as *;

.dr-tree {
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
    max-height: 640px;
    overflow: auto;
    padding: 8px 6px 12px;

    :deep(.el-tree-node__content) {
      height: 32px;
      border-radius: 8px;
    }
  }
}

.dr-node {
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

.dr-op {
  @include dr-op-badge;
}
</style>
