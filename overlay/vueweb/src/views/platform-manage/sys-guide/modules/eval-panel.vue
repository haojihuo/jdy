<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElTable, ElTableColumn } from 'element-plus';
import { type GuideEvalReport, fetchGuideEval } from '@/service/api/ai-guide';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { type EvalType, formatTime, normalizeEval } from './guide-view';

/** 质量评测：固定考题最近一次的成绩、按题型的对错、答错清单 */
const report = ref<GuideEvalReport | null>(null);
const loading = ref(true);
const error = ref('');
const view = computed(() => (report.value ? normalizeEval(report.value) : null));
const rate = (t: EvalType) => (t.total ? `${Math.round((t.passed / t.total) * 100)}%` : '—');

async function load() {
  loading.value = true;
  error.value = '';
  try {
    report.value = await fetchGuideEval();
  } catch (e) {
    error.value = jdy2ErrorMessage(e, '评测报告没有加载出来');
  } finally {
    loading.value = false;
  }
}
onMounted(load);
</script>

<template>
  <div v-loading="loading" class="min-h-160px">
    <ElAlert v-if="error" type="error" :closable="false">
      <template #title>
        {{ error }}
        <ElButton link type="primary" @click="load">重试</ElButton>
      </template>
    </ElAlert>

    <div v-else-if="!loading && !view" class="eval__none">
      <h3>还没有评测报告</h3>
      <p>
        评测是拿一套固定考题问一遍，看结论对不对。题目包括支持、部分支持、不支持、追问、资料里没有的和诱导提问。
        目前由研发在服务器上运行，跑完后成绩会显示在这里。
      </p>
    </div>

    <template v-else-if="view">
      <div class="eval__score">
        <strong>{{ view.score }}%</strong>
        <span>答对 {{ view.passed }} 题，共 {{ view.total }} 题</span>
        <span class="eval__time">{{ formatTime(view.createdAt) }}</span>
      </div>

      <h3>按题型</h3>
      <ElTable :data="view.types" size="small" class="eval__types" empty-text="报告里没有题型统计">
        <ElTableColumn label="题型" prop="name" min-width="160" />
        <ElTableColumn label="题数" prop="total" width="90" align="right" />
        <ElTableColumn label="答对" prop="passed" width="90" align="right" />
        <ElTableColumn label="答对率" width="100" align="right">
          <template #default="{ row }: { row: EvalType }">{{ rate(row) }}</template>
        </ElTableColumn>
      </ElTable>

      <h3>答错的题（{{ view.wrong.length }}）</h3>
      <ElTable :data="view.wrong" size="small" empty-text="没有答错的题">
        <ElTableColumn label="题型" prop="type" width="110" show-overflow-tooltip />
        <ElTableColumn label="问题" prop="question" min-width="240" />
        <ElTableColumn label="应该答" prop="expected" min-width="130" />
        <ElTableColumn label="实际答" prop="actual" min-width="130" />
        <ElTableColumn label="错在哪里" prop="reason" min-width="180" />
      </ElTable>
    </template>
  </div>
</template>

<style scoped lang="scss">
h3 {
  margin: 20px 0 8px;
  font-size: 14px;
  font-weight: 600;
}

.eval__none {
  max-width: 560px;

  p {
    margin: 0;
    color: var(--el-text-color-secondary);
    line-height: 1.7;
  }
}

.eval__score {
  display: flex;
  align-items: baseline;
  gap: 14px;

  strong {
    font-size: 28px;
    font-weight: 600;
  }
}

.eval__time {
  color: var(--el-text-color-secondary);
  font-size: 13px;
}

.eval__types {
  max-width: 560px;
}
</style>
