<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElEmpty } from 'element-plus';
import DiffTree from './diff-tree.vue';
import DiffNodeDetail from './node-detail.vue';
import { findFirst, isChanged, totals } from './diff-utils';
import type { DiffData, DiffNode, NodeDetail } from './types';

/**
 * 租户差异视图（共享组件，MZ11）：左对象树 + 右详情。升级预览（MF1）、伙伴版本对比与平台审核（MF2）共用。
 *
 *   <TenantDiff :diff="diffJson" :load-detail="(n) => api.detail(n.key)" height="560px" />
 *
 * 输入 = kit DiffBuilder 形状的 JSON（{tree, summary?}）；loadDetail 可选：传了就在选中节点时取明细（结果并进节点显示），
 * 不传就只显示节点自带的 changes（before / after）。
 */
defineOptions({ name: 'TenantDiff' });

const props = withDefaults(
  defineProps<{ diff: DiffData | null; loadDetail?: (node: DiffNode) => Promise<NodeDetail | null | undefined | Record<string, any>>; height?: number | string }>(),
  { loadDetail: undefined, height: 560 },
);

const emit = defineEmits<{ select: [node: DiffNode] }>();

const treeRef = ref<InstanceType<typeof DiffTree>>();
const selected = ref<DiffNode | null>(null);
const detailLoading = ref(false);
const detailCache = new Map<string, NodeDetail>();
let seq = 0;

const sum = computed(() => totals(props.diff));
const heightCss = computed(() => (typeof props.height === 'number' ? `${props.height}px` : props.height));

async function select(n: DiffNode) {
  selected.value = n;
  emit('select', n);
  if (!props.loadDetail) return;
  const cached = detailCache.get(n.key);
  if (cached) {
    selected.value = { ...n, ...cached };
    return;
  }
  const my = ++seq;
  detailLoading.value = true;
  try {
    const d = (await props.loadDetail(n)) as NodeDetail | null | undefined;
    if (my !== seq) return;
    if (d) {
      detailCache.set(n.key, d);
      selected.value = { ...n, ...d };
    }
  } catch {
    // 取明细失败不影响浏览：保留节点自带的 before / after
  } finally {
    if (my === seq) detailLoading.value = false;
  }
}

// 换了一份差异：清缓存，默认选第一个有变化的节点
watch(
  () => props.diff,
  (d) => {
    detailCache.clear();
    selected.value = null;
    const first = findFirst(d?.tree, isChanged);
    if (first) select(first);
  },
  { immediate: true },
);

defineExpose({ focus: (key: string) => treeRef.value?.focus(key) });
</script>

<template>
  <div class="tenant-diff" :style="{ height: heightCss }">
    <ElEmpty v-if="!diff || !diff.tree?.length" description="没有可对比的内容" :image-size="80" class="tenant-diff__empty" />
    <template v-else>
      <div class="tenant-diff__sum">
        <span class="is-added">新增 {{ sum.added }}</span>
        <span class="is-modified">修改 {{ sum.modified }}</span>
        <span class="is-removed">删除 {{ sum.removed }}</span>
      </div>
      <div class="tenant-diff__main">
        <DiffTree ref="treeRef" :diff="diff" :selected-key="selected?.key ?? null" max-height="100%" class="tenant-diff__tree" @select="select" />
        <div class="tenant-diff__detail">
          <DiffNodeDetail :node="selected" :loading="detailLoading">
            <template #extra="{ node }"><slot name="detail-extra" :node="node" /></template>
          </DiffNodeDetail>
        </div>
      </div>
    </template>
  </div>
</template>

<style scoped lang="scss">
.tenant-diff {
  display: flex;
  flex-direction: column;
  min-height: 320px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 12px;
  overflow: hidden;
  background: var(--el-bg-color);

  &__empty {
    margin: auto;
  }

  &__sum {
    display: flex;
    gap: 16px;
    padding: 8px 14px;
    font-size: 12px;
    background: var(--el-fill-color-lighter);
    border-bottom: 1px solid var(--el-border-color-lighter);

    .is-added {
      color: var(--el-color-success);
    }

    .is-modified {
      color: var(--el-color-warning);
    }

    .is-removed {
      color: var(--el-color-danger);
    }
  }

  &__main {
    display: grid;
    flex: 1;
    grid-template-columns: minmax(280px, 5fr) minmax(0, 7fr);
    min-height: 0;
  }

  &__tree {
    min-height: 0;
    border-right: 1px solid var(--el-border-color-lighter);
  }

  &__detail {
    min-height: 0;
    overflow: auto;
  }
}
</style>
