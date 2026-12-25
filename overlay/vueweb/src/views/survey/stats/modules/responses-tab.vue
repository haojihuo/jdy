<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { ElButton, ElDatePicker, ElInput, ElMessage, ElMessageBox, ElOption, ElPagination, ElSelect, ElTable, ElTableColumn, ElTooltip } from 'element-plus';
import { Delete, Download, Refresh, Search, View } from '@element-plus/icons-vue';
import type { SurveyBrief, SurveyPageMeta, SurveyQuestionType, SurveyResponseFilter, SurveyResponseItem, SurveySchema } from '@/service/api/survey';
import { deleteSurveyResponse, fetchSurveyMe, fetchSurveyResponses, surveyErrorMessage } from '@/service/api/survey';
import { formatDuration } from '../../shared/question-types';
import ExportResponsesDialog from '../../shared/export-responses-dialog.vue';
import ResponseDetail from './response-detail.vue';

/** 答卷明细：表格（每题一列，文本化）+ 筛选 + 查看 / 删除 + 导出（全部 / 筛选结果 / 选中的） */
const props = defineProps<{ survey: SurveyBrief; schema: SurveySchema | null }>();
const emit = defineEmits<{ (e: 'changed'): void }>();

const loading = ref(false);
const rows = ref<SurveyResponseItem[]>([]);
const questions = ref<{ id: string; type: SurveyQuestionType; title: string }[]>([]);
const meta = ref<SurveyPageMeta>({ total: 0, page: 1, page_size: 20, last_page: 1 });
const page = ref(1);
const keyword = ref('');
const range = ref<[string, string] | null>(null);
const passed = ref<'' | '1' | '0'>('');
const picked = ref<SurveyResponseItem[]>([]);
const exportVisible = ref(false);
const advanced = ref(false);

const filter = computed<SurveyResponseFilter>(() => {
  const f: SurveyResponseFilter = {};
  if (keyword.value.trim()) f.keyword = keyword.value.trim();
  if (range.value) [f.from, f.to] = range.value;
  if (passed.value) f.passed = passed.value;
  return f;
});

const detailVisible = ref(false);
const detail = ref<SurveyResponseItem | null>(null);

async function load() {
  loading.value = true;
  try {
    const res = await fetchSurveyResponses(props.survey.id, { page: page.value, page_size: 20, ...filter.value });
    rows.value = res.data;
    questions.value = res.questions;
    meta.value = res.meta;
  } catch (e) {
    ElMessage.error(surveyErrorMessage(e, '加载失败'));
  } finally {
    loading.value = false;
  }
}
onMounted(() => {
  void load();
  fetchSurveyMe()
    .then((m) => {
      advanced.value = m.features?.export_v2 ?? false;
    })
    .catch(() => undefined);
});

let timer: ReturnType<typeof setTimeout> | null = null;
watch(keyword, () => {
  if (timer) clearTimeout(timer);
  timer = setTimeout(() => {
    page.value = 1;
    void load();
  }, 350);
});

watch([range, passed], () => {
  page.value = 1;
  void load();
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

defineExpose({ reload: load });
</script>

<template>
  <div class="rt">
    <div class="rt__bar">
      <ElInput v-model="keyword" placeholder="搜索答案内容 / 填写人" clearable :prefix-icon="Search" class="rt__search" />
      <div class="rt__range">
        <ElDatePicker v-model="range" type="daterange" value-format="YYYY-MM-DD" start-placeholder="提交开始日期" end-placeholder="提交结束日期" class="w-full!" />
      </div>
      <ElSelect v-if="schema?.exam?.enabled" v-model="passed" class="rt__passed" :empty-values="[null, undefined]">
        <ElOption value="" label="全部成绩" />
        <ElOption value="1" label="及格" />
        <ElOption value="0" label="不及格" />
      </ElSelect>
      <span class="flex-1" />
      <ElButton :icon="Refresh" circle :loading="loading" @click="load" />
      <ElButton type="primary" plain :icon="Download" :disabled="!survey.response_count" @click="exportVisible = true">
        {{ picked.length ? `导出 Excel（已选 ${picked.length} 份）` : '导出 Excel' }}
      </ElButton>
    </div>

    <ElTable :data="rows" v-loading="loading" stripe border size="small" class="rt__table" max-height="640" row-key="id" @selection-change="picked = $event">
      <ElTableColumn type="selection" width="40" fixed reserve-selection />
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

    <ExportResponsesDialog
      v-model="exportVisible"
      :survey="survey"
      :schema="schema"
      :filter="filter"
      :filtered-total="meta.total"
      :picked="picked.map((r) => r.id)"
      :advanced="advanced"
    />
    <ResponseDetail v-model="detailVisible" :response="detail" :schema="schema" />
  </div>
</template>

<style scoped lang="scss">
.rt__search {
  width: 220px;
}
.rt__range {
  width: 260px;
}
.rt__passed {
  width: 120px;
}
.rt__bar {
  display: flex;
  flex-wrap: wrap;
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
