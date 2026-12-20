<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDescriptions, ElDescriptionsItem, ElForm, ElFormItem, ElInput, ElInputNumber, ElOption, ElSelect, ElTag } from 'element-plus';
import { type PromptSlotDetail, type PromptTrialResult, contentErrorMessage, tryRunPrompt } from '@/service/api/ai-content';

/** 试跑：选内置版或某个库版本，填占位变量，调一次模型（点数记平台企业，每人每分钟最多 6 次） */
const props = defineProps<{ detail: PromptSlotDetail; initialVersionId?: number | null }>();

/** 0 = 内置版 */
const versionId = ref<number>(0);
const vars = ref<Record<string, string>>({});
const userOverride = ref('');
const maxTokens = ref(2048);
const running = ref(false);
const error = ref('');
const result = ref<PromptTrialResult | null>(null);

watch(
  () => [props.detail.slot, props.initialVersionId],
  () => {
    versionId.value = props.initialVersionId ?? 0;
    vars.value = Object.fromEntries(props.detail.placeholders.map(k => [k, '']));
    result.value = null;
    error.value = '';
  },
  { immediate: true },
);

const pretty = computed(() => {
  if (!result.value) return '';
  try {
    return JSON.stringify(JSON.parse(result.value.content), null, 2);
  } catch {
    return result.value.content;
  }
});

async function run() {
  running.value = true;
  error.value = '';
  result.value = null;
  try {
    const filled = Object.fromEntries(Object.entries(vars.value).filter(([, v]) => v.trim() !== ''));
    result.value = await tryRunPrompt(props.detail.slot, {
      version_id: versionId.value || null,
      vars: filled,
      user: userOverride.value.trim() || null,
      max_tokens: maxTokens.value,
    });
  } catch (e) {
    error.value = contentErrorMessage(e, '试跑失败');
  } finally {
    running.value = false;
  }
}
</script>

<template>
  <div>
    <ElAlert
      type="info"
      :closable="false"
      class="mb-3"
      title="试跑只调一次模型，不建会话、不影响任何企业；点数记到平台企业。没填的占位变量用示例值；生成规则（按企业追加的参考段）不参与试跑。"
    />
    <ElForm label-width="110px">
      <ElFormItem label="试跑版本">
        <ElSelect v-model="versionId" class="w-360px" placeholder="内置版">
          <ElOption :value="0" label="内置版" />
          <ElOption v-for="v in detail.versions" :key="v.id" :value="v.id" :label="`v${v.version} ${v.name}`" />
        </ElSelect>
      </ElFormItem>
      <ElFormItem v-for="k in detail.placeholders" :key="k" :label="k">
        <ElInput v-model="vars[k]" type="textarea" :rows="1" autosize :placeholder="`{{${k}}}，留空用示例值`" />
      </ElFormItem>
      <ElFormItem label="user 消息">
        <ElInput v-model="userOverride" type="textarea" :rows="3" placeholder="可选：直接给整条 user 消息（覆盖模板）" />
      </ElFormItem>
      <ElFormItem label="输出上限">
        <ElInputNumber v-model="maxTokens" :min="256" :max="4096" :step="256" />
        <ElButton type="primary" class="ml-3" :loading="running" @click="run">试跑</ElButton>
      </ElFormItem>
    </ElForm>
    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-2" />
    <template v-if="result">
      <ElDescriptions :column="4" size="small" border class="mb-2">
        <ElDescriptionsItem label="模型">{{ result.model }}</ElDescriptionsItem>
        <ElDescriptionsItem label="JSON">
          <ElTag :type="result.json_ok ? 'success' : 'danger'" size="small">{{ result.json_ok ? '合法' : '不是纯 JSON' }}</ElTag>
        </ElDescriptionsItem>
        <ElDescriptionsItem label="token">{{ result.usage.prompt_tokens }} + {{ result.usage.completion_tokens }} = {{ result.usage.total_tokens }}</ElDescriptionsItem>
        <ElDescriptionsItem label="点数 / 耗时">{{ result.points }} 点 · {{ (result.ms / 1000).toFixed(1) }} 秒</ElDescriptionsItem>
      </ElDescriptions>
      <pre class="trial-output">{{ pretty }}</pre>
      <div v-if="result.truncated" class="text-12px text-[var(--el-text-color-secondary)]">输出太长，只显示前 40000 字</div>
    </template>
  </div>
</template>

<style scoped>
.trial-output {
  max-height: 480px;
  overflow: auto;
  background: var(--el-fill-color-lighter);
  padding: 8px;
  font-size: 12px;
  white-space: pre-wrap;
  word-break: break-all;
}
</style>
