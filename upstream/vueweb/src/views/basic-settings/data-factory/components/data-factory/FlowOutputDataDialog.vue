<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import {
  type FlowOutputColumn,
  extractDataFactoryErrorMessage,
  fetchFlowOutputData,
} from '../../api/flow';
import { outputPagerAfterSizeChange } from '../../utils/outputPageSizeChange';

const props = defineProps<{
  open: boolean;
  flowId: number | null;
  appId: number;
  fallbackTitle: string;
}>();

const emit = defineEmits<{ 'update:open': [boolean] }>();

const loading = ref(false);
const title = ref('');
const lastUpdated = ref('');
const columns = ref<FlowOutputColumn[]>([]);
const rows = ref<Array<Record<string, unknown>>>([]);
const page = ref(1);
const perPage = ref(20);
const total = ref(0);

const labelLastUpdated = '\u6700\u540E\u66F4\u65B0';
const labelRefresh = '\u5237\u65B0';
const labelEmpty = '\u6682\u65E0\u6570\u636E';

const lastUpdatedMeta = computed(() => {
  const time = lastUpdated.value ? lastUpdated.value : '-';
  return `${labelLastUpdated}\uFF1A${time}`;
});

function formatCell(value: unknown): string {
  if (value === null || value === undefined) return '';
  return String(value);
}

function cellOf(row: unknown, name: string): string {
  if (row === null || typeof row !== 'object') return '';
  return formatCell((row as Record<string, unknown>)[name]);
}

async function loadPage(): Promise<void> {
  const fid = props.flowId;
  if (fid === null || fid < 1) return;
  loading.value = true;
  try {
    const { data } = await fetchFlowOutputData(fid, props.appId, {
      page: page.value,
      per_page: perPage.value,
    });
    const body = data?.data;
    title.value = (body?.dataset_name || '').trim() || props.fallbackTitle;
    lastUpdated.value = body?.last_update_time || '';
    columns.value = Array.isArray(body?.columns) ? body.columns : [];
    rows.value = Array.isArray(body?.rows) ? body.rows : [];
    const pg = body?.pagination;
    total.value = typeof pg?.total === 'number' ? pg.total : 0;
    if (typeof pg?.current_page === 'number' && pg.current_page > 0) {
      page.value = pg.current_page;
    }
    if (typeof pg?.per_page === 'number' && pg.per_page > 0) {
      perPage.value = pg.per_page;
    }
  } catch (e: unknown) {
    ElMessage.error(
      extractDataFactoryErrorMessage(e, '\u52A0\u8F7D\u8F93\u51FA\u6570\u636E\u5931\u8D25'),
    );
    columns.value = [];
    rows.value = [];
    total.value = 0;
  } finally {
    loading.value = false;
  }
}

function onPageChange(): void {
  void loadPage();
}

function onPageSizeChange(): void {
  const next = outputPagerAfterSizeChange(page.value);
  page.value = next.page;
  if (next.reload) {
    void loadPage();
  }
}

watch(
  () => [props.open, props.flowId, props.appId] as const,
  ([open]) => {
    if (!open) return;
    page.value = 1;
    void loadPage();
  },
);
</script>

<template>
  <ElDialog
    :model-value="open"
    :title="title || fallbackTitle"
    width="90%"
    top="6vh"
    destroy-on-close
    append-to-body
    class="fodd"
    @update:model-value="emit('update:open', $event)"
  >
    <div class="fodd__toolbar">
      <p class="fodd__meta">{{ lastUpdatedMeta }}</p>
      <ElButton text type="primary" :loading="loading" @click="loadPage">
        {{ labelRefresh }}
      </ElButton>
    </div>
    <ElTable
      v-loading="loading"
      :data="rows"
      stripe
      border
      class="fodd__table"
      max-height="62vh"
      :empty-text="labelEmpty"
    >
      <ElTableColumn
        v-for="col in columns"
        :key="col.code"
        :prop="col.name"
        :label="col.name"
        min-width="140"
        show-overflow-tooltip
      >
        <template #default="{ row }">
          {{ cellOf(row, col.name) }}
        </template>
      </ElTableColumn>
    </ElTable>
    <div class="fodd__pager">
      <ElPagination
        v-model:current-page="page"
        v-model:page-size="perPage"
        :total="total"
        :page-sizes="[20, 50, 100]"
        layout="total, sizes, prev, pager, next"
        background
        @current-change="onPageChange"
        @size-change="onPageSizeChange"
      />
    </div>
  </ElDialog>
</template>

<style scoped>
.fodd__toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 12px;
}
.fodd__meta {
  margin: 0;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}
.fodd__table {
  width: 100%;
}
.fodd__pager {
  margin-top: 12px;
  display: flex;
  justify-content: flex-end;
}
</style>
