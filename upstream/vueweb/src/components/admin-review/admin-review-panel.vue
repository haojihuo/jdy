<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';
import { ElAlert, ElButton, ElCollapse, ElCollapseItem, ElTable, ElTableColumn, ElTag } from 'element-plus';
import AdminReviewCard from './admin-review-card.vue';
import {
  type ReviewAction,
  type ReviewApi,
  type ReviewChange,
  formatTime,
  requesterLabel,
  reviewErrorMessage,
  reviewerLabel,
  statusMeta,
} from './review-model';

/**
 * 通用双审组件：待审面板（待审卡列表 + 折叠的处理记录）。
 * 用法：<AdminReviewPanel :api="createReviewApi('/api/v1/...')" @changed="reloadBusiness" />
 */
const props = withDefaults(
  defineProps<{
    api: ReviewApi;
    title?: string;
    showHistory?: boolean;
    subjectId?: string | number | null;
    emptyText?: string;
  }>(),
  { title: '待复核', showHistory: true, subjectId: null, emptyText: '没有待复核的申请' },
);
const emit = defineEmits<{ changed: [action: ReviewAction, change: ReviewChange]; loaded: [pendingCount: number] }>();

const loading = ref(false);
const error = ref('');
const pending = ref<ReviewChange[]>([]);
const history = ref<ReviewChange[]>([]);
const historyLoaded = ref(false);
const historyOpen = ref<string[]>([]);

async function reload() {
  loading.value = true;
  error.value = '';
  try {
    const r = await props.api.list('pending', 50, props.subjectId);
    pending.value = r.items.filter(i => i.status === 'pending');
    emit('loaded', pending.value.length);
    if (historyLoaded.value) await loadHistory();
  } catch (e) {
    error.value = reviewErrorMessage(e, '待审单加载失败');
  } finally {
    loading.value = false;
  }
}

async function loadHistory() {
  try {
    history.value = (await props.api.list('history', 50, props.subjectId)).items;
    historyLoaded.value = true;
  } catch (e) {
    error.value = reviewErrorMessage(e, '处理记录加载失败');
  }
}

function onHistoryToggle(names: unknown) {
  const open = (Array.isArray(names) ? names : [names]).map(String);
  if (open.includes('history') && !historyLoaded.value) loadHistory();
}

function onDone(action: ReviewAction, change: ReviewChange) {
  emit('changed', action, change);
  reload();
}

watch(() => [props.api.base, props.subjectId], reload);
onMounted(reload);
defineExpose({ reload });
</script>

<template>
  <div class="admin-review-panel">
    <div class="admin-review-panel__head">
      <span class="admin-review-panel__title">{{ title }}</span>
      <ElTag v-if="pending.length" type="warning" size="small" round>{{ pending.length }}</ElTag>
      <ElButton class="ml-auto" link size="small" :loading="loading" @click="reload">刷新</ElButton>
    </div>
    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-2" />
    <div v-if="!pending.length && !loading" class="admin-review-panel__empty">{{ emptyText }}</div>
    <AdminReviewCard v-for="c in pending" :key="c.id" :change="c" :api="api" :busy="loading" @done="onDone" />
    <ElCollapse v-if="showHistory" v-model="historyOpen" class="admin-review-panel__history" @change="onHistoryToggle">
      <ElCollapseItem name="history" title="处理记录">
        <ElTable :data="history" size="small" empty-text="还没有处理记录">
          <ElTableColumn label="状态" width="80">
            <template #default="{ row }">
              <ElTag :type="statusMeta(row.status).type" size="small">{{ statusMeta(row.status).label }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="申请" min-width="220" prop="title" show-overflow-tooltip />
          <ElTableColumn label="提交" width="170">
            <template #default="{ row }">{{ requesterLabel(row) }} · {{ formatTime(row.requested_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="处理" width="170">
            <template #default="{ row }">{{ reviewerLabel(row) }} · {{ formatTime(row.reviewed_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="意见 / 原因" min-width="160" prop="review_note" show-overflow-tooltip />
        </ElTable>
      </ElCollapseItem>
    </ElCollapse>
  </div>
</template>

<style scoped>
.admin-review-panel__head {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-bottom: 6px;
}
.admin-review-panel__title {
  font-weight: 600;
}
.admin-review-panel__empty {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  padding: 4px 0 8px;
}
.admin-review-panel__history {
  margin-top: 4px;
}
</style>
