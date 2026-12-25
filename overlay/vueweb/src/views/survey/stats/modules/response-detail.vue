<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { ElButton, ElDescriptions, ElDescriptionsItem, ElDrawer, ElTag } from 'element-plus';
import { Download } from '@element-plus/icons-vue';
import type { SurveyQuestion, SurveyResponseItem, SurveySchema } from '@/service/api/survey';
import { downloadSurveyFile, fetchSurveyFileObjectUrl } from '@/service/api/survey';
import { formatDuration, questionNumbers, typeMeta } from '../../shared/question-types';

/** 单份答卷：逐题显示（按发布版 schema 的题目顺序），附件可下载 */
const props = defineProps<{ modelValue: boolean; response: SurveyResponseItem | null; schema: SurveySchema | null }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: boolean): void }>();

const questions = computed(() => (props.schema?.questions ?? []).filter((q) => typeMeta(q.type).answerable));
const numbers = computed(() => questionNumbers(props.schema?.questions ?? []));

function files(q: SurveyQuestion): { file_id: string; name: string; size: number }[] {
  // 改过题型的：旧答案可能是选项编号，不是附件
  const v = props.response?.answers[q.id];
  return Array.isArray(v) ? v.filter((x) => x && typeof x === 'object' && x.file_id) : [];
}

/** 签名图片需要带鉴权取回，转成 object URL 展示 */
const signUrls = ref<Record<string, string>>({});
function revokeAll() {
  Object.values(signUrls.value).forEach((u) => URL.revokeObjectURL(u));
  signUrls.value = {};
}
watch(
  () => props.response,
  async (r) => {
    revokeAll();
    if (!r) return;
    for (const q of questions.value.filter((x) => x.type === 'signature')) {
      const f = files(q)[0];
      if (!f) continue;
      try {
        signUrls.value = { ...signUrls.value, [q.id]: await fetchSurveyFileObjectUrl(f.file_id) };
      } catch {
        // 取图失败时退回下载按钮
      }
    }
  },
  { immediate: true },
);
onBeforeUnmount(revokeAll);

const STATUS_LABEL: Record<string, { text: string; type: 'success' | 'warning' | 'danger' | 'info' }> = {
  right: { text: '正确', type: 'success' },
  partial: { text: '部分正确', type: 'warning' },
  wrong: { text: '错误', type: 'danger' },
  blank: { text: '未作答', type: 'info' },
};
function examItem(q: SurveyQuestion) {
  return props.response?.exam_result?.[q.id] ?? null;
}
const examTotal = computed(() => Object.values(props.response?.exam_result ?? {}).reduce((n, it) => n + (Number(it.max) || 0), 0));
const passed = computed(() => (props.response?.score ?? 0) >= (props.schema?.exam?.passScore ?? 0));

function fmtSize(n: number) {
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
  return `${(n / 1024 / 1024).toFixed(1)} MB`;
}
</script>

<template>
  <ElDrawer :model-value="modelValue" title="答卷详情" size="560px" append-to-body destroy-on-close @update:model-value="emit('update:modelValue', $event)">
    <template v-if="response">
      <ElDescriptions :column="2" size="small" border class="mb-16px">
        <ElDescriptionsItem label="编号">#{{ response.id }}</ElDescriptionsItem>
        <ElDescriptionsItem label="提交时间">{{ response.submitted_at }}</ElDescriptionsItem>
        <ElDescriptionsItem label="填写人">
          {{ response.user_name || (response.user_id ? `用户#${response.user_id}` : '匿名') }}
        </ElDescriptionsItem>
        <ElDescriptionsItem label="用时">{{ formatDuration(response.duration_sec) }}</ElDescriptionsItem>
        <ElDescriptionsItem v-if="!response.anonymous" label="IP">{{ response.ip || '-' }}</ElDescriptionsItem>
        <ElDescriptionsItem label="问卷版本" :span="response.anonymous ? 2 : 1">v{{ response.version }}</ElDescriptionsItem>
        <ElDescriptionsItem v-if="response.score !== null && response.score !== undefined" label="得分" :span="2">
          <b :style="{ color: passed ? 'var(--el-color-success)' : 'var(--el-color-danger)', fontSize: '16px' }">
            {{ response.score }}
          </b>
          <span class="ml-4px text-12px text-[var(--el-text-color-secondary)]">/ {{ examTotal || '-' }}</span>
          <ElTag size="small" class="ml-8px" :type="passed ? 'success' : 'danger'">{{ passed ? '及格' : '不及格' }}</ElTag>
          <ElTag v-if="response.timed_out" size="small" type="warning" class="ml-6px">超时自动交卷</ElTag>
        </ElDescriptionsItem>
      </ElDescriptions>

      <ol class="ans">
        <li v-for="q in questions" :key="q.id" class="ans__item">
          <div class="ans__q">
            <span class="ans__num">{{ numbers.get(q.id) }}.</span>
            {{ q.title }}
            <ElTag size="small" effect="plain" class="ml-6px">{{ typeMeta(q.type).label }}</ElTag>
            <ElTag v-if="response.type_was?.[q.id]" size="small" type="warning" effect="plain" class="ml-6px">
              填写时是{{ typeMeta(response.type_was[q.id]).label }}
            </ElTag>
            <ElTag v-if="examItem(q)" size="small" :type="STATUS_LABEL[examItem(q)!.status]?.type" class="ml-6px">
              {{ STATUS_LABEL[examItem(q)!.status]?.text }} {{ examItem(q)!.score }}/{{ examItem(q)!.max }}
            </ElTag>
          </div>
          <div v-if="q.type === 'signature' && signUrls[q.id]" class="ans__sign">
            <img :src="signUrls[q.id]" alt="签名" />
          </div>
          <div v-else-if="(q.type === 'file' || q.type === 'signature') && files(q).length" class="ans__files">
            <div v-for="f in files(q)" :key="f.file_id" class="ans__file">
              <span class="ans__file-name">{{ f.name }}</span>
              <span class="ans__file-size">{{ fmtSize(f.size) }}</span>
              <ElButton size="small" text :icon="Download" @click="downloadSurveyFile(f.file_id, f.name)">下载</ElButton>
            </div>
          </div>
          <div v-else class="ans__a" :class="{ 'ans__a--empty': !response.texts?.[q.id] }">
            {{ response.texts?.[q.id] || '（未作答 / 被逻辑跳过）' }}
          </div>
        </li>
        <li v-for="r in response.removed ?? []" :key="r.id" class="ans__item">
          <div class="ans__q">
            {{ r.title }}
            <ElTag size="small" effect="plain" class="ml-6px">{{ typeMeta(r.type).label }}</ElTag>
            <ElTag size="small" type="info" class="ml-6px">这道题后来删掉了</ElTag>
          </div>
          <div class="ans__a">{{ r.text }}</div>
        </li>
      </ol>
    </template>
  </ElDrawer>
</template>

<style scoped lang="scss">
.ans {
  margin: 0;
  padding: 0;
  list-style: none;
}
.ans__item {
  padding: 10px 0;
  border-bottom: 1px dashed var(--el-border-color-lighter);
}
.ans__q {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  font-size: 13.5px;
  font-weight: 500;
}
.ans__num {
  margin-right: 4px;
  color: var(--el-text-color-secondary);
}
.ans__a {
  margin-top: 6px;
  padding: 8px 10px;
  border-radius: 8px;
  background: var(--el-fill-color-lighter);
  font-size: 13.5px;
  line-height: 1.6;
  white-space: pre-wrap;
  word-break: break-word;

  &--empty {
    color: var(--el-text-color-placeholder);
  }
}
.ans__files {
  margin-top: 6px;
}
.ans__sign {
  margin-top: 6px;
  padding: 8px;
  border-radius: 8px;
  background: var(--el-fill-color-lighter);

  img {
    display: block;
    max-width: 100%;
    max-height: 140px;
  }
}
.ans__file {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 4px 10px;
  border-radius: 8px;
  background: var(--el-fill-color-lighter);
  font-size: 13px;
  margin-bottom: 4px;
}
.ans__file-name {
  flex: 1;
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
}
.ans__file-size {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
</style>
