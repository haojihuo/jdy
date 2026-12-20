<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';
import { ElButton, ElInput, ElMessage, ElMessageBox, ElPagination, ElTable, ElTableColumn, ElTooltip } from 'element-plus';
import { Delete, Download, Refresh, Search, View } from '@element-plus/icons-vue';
import type { SurveyBrief, SurveyPageMeta, SurveyQuestionType, SurveyResponseItem, SurveySchema } from '@/service/api/survey';
import { deleteSurveyResponse, exportSurveyResponses, fetchSurveyResponses, surveyErrorMessage } from '@/service/api/survey';
import { formatDuration } from '../../shared/question-types';
import ResponseDetail from './response-detail.vue';

/** 答卷明细：表格（每题一列，文本化）+ 搜索 + 查看 / 删除 + Excel 导出 */
const props = defineProps<{ survey: SurveyBrief; schema: SurveySchema | null }>();
const emit = defineEmits<{ (e: 'changed'): void }>();

const loading = ref(false);
const rows = ref<SurveyResponseItem[]>([]);
const questions = ref<{ id: string; type: SurveyQuestionType; title: string }[]>([]);
const meta = ref<SurveyPageMeta>({ total: 0, page: 1, page_size: 20, last_page: 1 });
const page = ref(1);
const keyword = ref('');
const exporting = ref(false);

const detailVisible = ref(false);
const detail = ref<SurveyResponseItem | null>(null);

async function load() {
  loading.value = true;
  try {
    const res = await fetchSurveyResponses(props.survey.id, { page: page.value, page_size: 20, keyword: keyword.value.trim() });
    rows.value = res.data;
    questions.value = res.questions;
    meta.value = res.meta;
  } catch (e) {
    ElMessage.error(surveyErrorMessage(e, '加载失败'));
  } finally {
    loading.value = false;
  }
}
onMounted(load);

let timer: ReturnType<typeof setTimeout> | null = null;
watch(keyword, () => {
  if (timer) clearTimeout(timer);
  timer = setTimeout(() => {
    page.value = 1;
    void load();
  }, 350);
});

function open(r: SurveyResponseItem) {
  detail.value = r;
  detailVisible.value = true;
}

async function remove(r: SurveyResponseItem) {
  try {
    await ElMessageBox.confirm(`删除答卷 #${r.id}？不可恢复。`, '确认删除', { type: 'warning', confirmButtonText: '删除' });
  } catch {
    return;
  }
  try {
    await deleteSurveyResponse(props.survey.id, r.id);
    ElMessage.success('已删除');
    await load();
    emit('changed');
  } catch (e) {
    ElMessage.error(surveyErrorMessage(e, '删除失败'));
  }
}

async function doExport() {
  exporting.value = true;
  try {
    await exportSurveyResponses(props.survey);
  } catch (e) {
    ElMessage.error(surveyErrorMessage(e, '导出失败'));
  } finally {
    exporting.value = false;
  }
}

defineExpose({ reload: load });
</script>

<template>
  <div class="rt">
    <div class="rt__bar">
      <ElInput v-model="keyword" placeholder="搜索答案内容 / 填写人 / IP" clearable :prefix-icon="Search" class="w-280px" />
      <span class="flex-1" />
      <ElButton :icon="Refresh" circle :loading="loading" @click="load" />
      <ElButton type="primary" plain :icon="Download" :loading="exporting" :disabled="!meta.total" @click="doExport">导出 Excel</ElButton>
    </div>

    <ElTable :data="rows" v-loading="loading" stripe border size="small" class="rt__table" max-height="640">
      <ElTableColumn label="#" width="64" fixed>
        <template #default="{ row }">{{ row.id }}</template>
      </ElTableColumn>
      <ElTableColumn label="提交时间" width="150" fixed>
        <template #default="{ row }">{{ row.submitted_at.slice(0, 16) }}</template>
      </ElTableColumn>
      <ElTableColumn label="填写人" width="110">
        <template #default="{ row }">{{ row.user_name || (row.user_id ? `用户#${row.user_id}` : '匿名') }}</template>
      </ElTableColumn>
      <ElTableColumn label="用时" width="90">
        <template #default="{ row }">{{ formatDuration(row.duration_sec) }}</template>
      </ElTableColumn>
      <ElTableColumn v-if="schema?.exam?.enabled" label="得分" width="100" fixed>
        <template #default="{ row }">
          <template v-if="row.score !== null && row.score !== undefined">
            <b :class="row.score >= (schema?.exam?.passScore ?? 0) ? 'rt__pass' : 'rt__fail'">{{ row.score }}</b>
            <ElTooltip v-if="row.timed_out" content="超时自动交卷"><span class="rt__timeout">超时</span></ElTooltip>
          </template>
          <span v-else class="rt__empty">—</span>
        </template>
      </ElTableColumn>
      <ElTableColumn v-for="(q, i) in questions" :key="q.id" :label="`${i + 1}. ${q.title}`" min-width="180" show-overflow-tooltip>
        <template #default="{ row }">
          <span :class="{ 'rt__empty': !row.texts?.[q.id] }">{{ row.texts?.[q.id] || '—' }}</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="操作" width="110" fixed="right">
        <template #default="{ row }">
          <ElTooltip content="查看"><ElButton size="small" text :icon="View" @click="open(row)" /></ElTooltip>
          <ElTooltip content="删除"><ElButton size="small" text type="danger" :icon="Delete" @click="remove(row)" /></ElTooltip>
        </template>
      </ElTableColumn>
    </ElTable>

    <div class="rt__pager">
      <ElPagination v-model:current-page="page" :page-size="20" :total="meta.total" layout="prev, pager, next, total" background @current-change="load" />
    </div>

    <ResponseDetail v-model="detailVisible" :response="detail" :schema="schema" />
  </div>
</template>

<style scoped lang="scss">
.rt__bar {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 12px;
}
.rt__table {
  width: 100%;
}
.rt__empty {
  color: var(--el-text-color-placeholder);
}
.rt__pass {
  color: var(--el-color-success);
}
.rt__fail {
  color: var(--el-color-danger);
}
.rt__timeout {
  margin-left: 6px;
  padding: 0 5px;
  border-radius: 4px;
  background: var(--el-color-danger-light-9);
  color: var(--el-color-danger);
  font-size: 11px;
}
.rt__pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 12px;
}
</style>
