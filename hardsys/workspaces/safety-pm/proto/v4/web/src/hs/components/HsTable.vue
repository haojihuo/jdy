<script setup lang="ts" generic="T extends Record<string, any>">
/**
 * 服务端分页表格（ai-locked）。
 *   <HsTable :fetch="(q) => api.get<Page<Hazard>>('api/hazards', q)" :params="filters" ref="table">
 *     <el-table-column prop="no" label="单号" />
 *   </HsTable>
 * fetch 收到 { page, page_size, ...params }，返回 { items, total }。
 */
import { ref, watch, onMounted } from 'vue';
import type { Page } from '../api';

const props = withDefaults(
  defineProps<{
    fetch: (q: Record<string, unknown>) => Promise<Page<T>>;
    params?: Record<string, unknown>;
    pageSize?: number;
    rowKey?: string;
    autoLoad?: boolean;
    emptyText?: string;
  }>(),
  { params: () => ({}), pageSize: 20, rowKey: 'id', autoLoad: true, emptyText: '暂无数据' },
);

const items = ref<T[]>([]);
const total = ref(0);
const page = ref(1);
const size = ref(props.pageSize);
const loading = ref(false);

async function load(toPage?: number): Promise<void> {
  if (toPage) page.value = toPage;
  loading.value = true;
  try {
    const r = await props.fetch({ page: page.value, page_size: size.value, ...props.params });
    items.value = r.items ?? [];
    total.value = r.total ?? items.value.length;
    if (items.value.length === 0 && page.value > 1 && total.value > 0) {
      page.value = Math.max(1, Math.ceil(total.value / size.value));
      await load();
    }
  } catch {
    // api 层已提示
  } finally {
    loading.value = false;
  }
}

watch(() => props.params, () => load(1), { deep: true });
onMounted(() => {
  if (props.autoLoad) load(1);
});

defineExpose({ reload: () => load(), load, items, total, page });
</script>

<template>
  <div class="hs-table">
    <el-table v-loading="loading" :data="items" :row-key="rowKey" :empty-text="emptyText" stripe border size="default" style="width: 100%">
      <slot />
    </el-table>
    <div class="hs-table__footer">
      <slot name="footer-left" />
      <el-pagination
        v-model:current-page="page"
        v-model:page-size="size"
        :total="total"
        :page-sizes="[10, 20, 50, 100]"
        layout="total, sizes, prev, pager, next, jumper"
        background
        @current-change="() => load()"
        @size-change="() => load(1)"
      />
    </div>
  </div>
</template>

<style scoped>
.hs-table__footer { display: flex; justify-content: space-between; align-items: center; margin-top: 12px; gap: 12px; flex-wrap: wrap; }
</style>
