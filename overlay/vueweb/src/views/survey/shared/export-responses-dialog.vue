<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElButton, ElCheckbox, ElDialog, ElForm, ElFormItem, ElMessage, ElRadio, ElRadioGroup } from 'element-plus';
import type { SurveyBrief, SurveyResponseFilter, SurveySchema } from '@/service/api/survey';
import { exportSurveyResponses, surveyErrorInfo } from '@/service/api/survey';

/** 导出答卷：范围（全部 / 筛选结果 / 选中的）、两种格式、统计汇总、附件链接 */
const props = withDefaults(
  defineProps<{
    modelValue: boolean;
    survey: SurveyBrief;
    schema?: SurveySchema | null;
    filter?: SurveyResponseFilter;
    filteredTotal?: number;
    picked?: number[];
    /** 后端开了新导出；没开就只有「全部、方便看」 */
    advanced?: boolean;
  }>(),
  { schema: null, filter: () => ({}), filteredTotal: 0, picked: () => [], advanced: false },
);
const emit = defineEmits<{ (e: 'update:modelValue', v: boolean): void }>();

const LIMIT = 5000;
const MAX_PICK = 200;
const range = ref<'all' | 'filter' | 'picked'>('all');
const format = ref<'simple' | 'expanded'>('simple');
const stats = ref(true);
const links = ref(false);
const meta = ref(false);
const busy = ref(false);
const failed = ref('');

const filtering = computed(() => Object.keys(props.filter).length > 0);
/** 列表页没带题目，不知道有没有附件题，就都让选 */
const hasFiles = computed(() => !props.schema || props.schema.questions.some((q) => q.type === 'file' || q.type === 'signature'));
const count = computed(() => ({ all: props.survey.response_count, filter: props.filteredTotal, picked: props.picked.length })[range.value]);
const problem = computed(() => {
  if (range.value === 'picked' && props.picked.length > MAX_PICK) return `一次最多选 ${MAX_PICK} 份，更多请用筛选`;
  if (count.value > LIMIT) return `一次最多导出 ${LIMIT} 份，现在有 ${count.value} 份。请到「统计 → 答卷明细」按提交日期筛选，分几次导`;
  return '';
});

watch(
  () => props.modelValue,
  (v) => {
    if (!v) return;
    range.value = props.picked.length ? 'picked' : filtering.value ? 'filter' : 'all';
    failed.value = '';
  },
);

async function run() {
  busy.value = true;
  failed.value = '';
  try {
    await exportSurveyResponses(props.survey, {
      ...(range.value === 'filter' ? props.filter : {}),
      ...(range.value === 'picked' ? { ids: props.picked.join(',') } : {}),
      ...(props.advanced
        ? { format: format.value, stats: stats.value ? 1 : 0, links: links.value && hasFiles.value ? 1 : 0, meta: meta.value ? 1 : 0 }
        : {}),
    });
    ElMessage.success('已开始下载');
    emit('update:modelValue', false);
  } catch (e) {
    failed.value = (await surveyErrorInfo(e, '导出失败')).message;
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <ElDialog :model-value="modelValue" title="导出答卷" width="min(560px, 94vw)" append-to-body @update:model-value="emit('update:modelValue', $event)">
    <ElForm label-width="64px">
      <ElFormItem label="范围">
        <ElRadioGroup v-model="range">
          <ElRadio value="all">全部（{{ survey.response_count }} 份）</ElRadio>
          <ElRadio v-if="filtering" value="filter">当前筛选结果（{{ filteredTotal }} 份）</ElRadio>
          <ElRadio v-if="picked.length" value="picked">选中的（{{ picked.length }} 份）</ElRadio>
        </ElRadioGroup>
      </ElFormItem>
      <template v-if="advanced">
        <ElFormItem label="格式">
          <ElRadioGroup v-model="format" class="ex__col">
            <ElRadio value="simple">方便看：每题一列</ElRadio>
            <ElRadio value="expanded">方便统计：多选、矩阵、排序等拆成多列</ElRadio>
          </ElRadioGroup>
        </ElFormItem>
        <ElFormItem label="附加">
          <div class="ex__col">
            <ElCheckbox v-model="stats">统计汇总（只算这次导出的答卷）</ElCheckbox>
            <ElCheckbox v-if="hasFiles" v-model="links">附件和签名的链接（要登录、有权限才能打开，30 天有效）</ElCheckbox>
            <ElCheckbox v-model="meta">登录填写的答卷带上 IP 和设备标识</ElCheckbox>
          </div>
        </ElFormItem>
      </template>
    </ElForm>
    <p class="ex__tip">没登录填的答卷不会带填写人、IP 和设备标识。题目里自己填的姓名、手机照常导出，发给别人前请留意。</p>
    <ElAlert v-if="problem || failed" :type="failed ? 'error' : 'warning'" :closable="false" show-icon :title="failed || problem" />
    <template #footer>
      <ElButton @click="emit('update:modelValue', false)">取消</ElButton>
      <ElButton type="primary" :loading="busy" :disabled="!count || Boolean(problem)" @click="run">导出</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.ex__col {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
}
.ex__tip {
  margin: 0 0 12px;
  font-size: 12.5px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
}
</style>
