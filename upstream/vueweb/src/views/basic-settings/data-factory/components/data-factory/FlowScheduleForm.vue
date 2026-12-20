<script setup lang="ts">
import { onMounted, reactive, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { extractDataFactoryErrorMessage, getFlowSchedule, saveFlowSchedule } from '../../api/flow';

const props = defineProps<{
  flowId: number;
  appId: number;
}>();

const loading = ref(false);
const saving = ref(false);

const form = reactive({
  is_enabled: false,
  preset_key: 'every_5m' as string,
  cron_expression: '',
  max_retry: 0,
  retry_on_fail: false,
  log_retention_days: 30,
});

const presets = [
  { v: 'every_5m', l: '每 5 分钟' },
  { v: 'every_10m', l: '每 10 分钟' },
  { v: 'every_30m', l: '每 30 分钟' },
  { v: 'hourly', l: '每小时' },
  { v: 'daily_1', l: '每天凌晨 1 点' },
  { v: 'daily_2', l: '每天凌晨 2 点' },
  { v: 'weekly_mon_1', l: '每周一凌晨 1 点' },
  { v: 'custom', l: '自定义 Cron' },
];

async function load(): Promise<void> {
  loading.value = true;
  try {
    const { data } = await getFlowSchedule(props.flowId, props.appId);
    const row = data?.data;
    if (row && typeof row === 'object') {
      form.is_enabled = Boolean(row.is_enabled);
      form.preset_key =
        typeof row.preset_key === 'string' && row.preset_key ? row.preset_key : 'every_5m';
      form.cron_expression = typeof row.cron_expression === 'string' ? row.cron_expression : '';
      form.max_retry = typeof row.max_retry === 'number' ? row.max_retry : 0;
      form.retry_on_fail = Boolean(row.retry_on_fail);
      form.log_retention_days =
        typeof row.log_retention_days === 'number' ? row.log_retention_days : 30;
    }
  } catch {
    ElMessage.error('加载调度规则失败');
  } finally {
    loading.value = false;
  }
}

async function onSave(): Promise<void> {
  saving.value = true;
  try {
    await saveFlowSchedule(props.flowId, props.appId, {
      is_enabled: form.is_enabled,
      preset_key: form.preset_key,
      cron_expression: form.preset_key === 'custom' ? form.cron_expression : '',
      max_retry: form.max_retry,
      retry_on_fail: form.retry_on_fail,
      log_retention_days: form.log_retention_days,
    });
    ElMessage.success('调度规则已保存');
    await load();
  } catch (e: unknown) {
    ElMessage.error(extractDataFactoryErrorMessage(e, '保存失败'));
  } finally {
    saving.value = false;
  }
}

onMounted(load);
watch(
  () => [props.flowId, props.appId] as const,
  () => {
    void load();
  },
);
</script>

<template>
  <div v-loading="loading" class="fsf">
    <ElForm label-position="top" class="fsf__form" @submit.prevent>
      <ElFormItem label="自动运行">
        <ElSwitch v-model="form.is_enabled" active-text="启用" inactive-text="停用" />
      </ElFormItem>
      <ElFormItem label="更新频率">
        <ElSelect v-model="form.preset_key" class="fsf__select" placeholder="选择频率">
          <ElOption v-for="p in presets" :key="p.v" :label="p.l" :value="p.v" />
        </ElSelect>
      </ElFormItem>
      <ElFormItem v-if="form.preset_key === 'custom'" label="Cron 表达式">
        <ElInput
          v-model="form.cron_expression"
          placeholder="例如 */10 * * * *（每 10 分钟）"
          clearable
        />
      </ElFormItem>
      <ElFormItem label="失败重试">
        <ElSwitch v-model="form.retry_on_fail" />
        <span class="fsf__hint">开启后由调度器按最大次数重试（后续版本可细化）</span>
      </ElFormItem>
      <ElFormItem label="最大重试次数">
        <ElInputNumber v-model="form.max_retry" :min="0" :max="20" />
      </ElFormItem>
      <ElFormItem label="日志保留天数">
        <ElInputNumber v-model="form.log_retention_days" :min="1" :max="3650" />
      </ElFormItem>
      <ElFormItem>
        <ElButton type="primary" :loading="saving" @click="onSave">保存规则</ElButton>
      </ElFormItem>
    </ElForm>
  </div>
</template>

<style scoped>
.fsf {
  min-height: 200px;
}
.fsf__form {
  max-width: 520px;
}
.fsf__select {
  width: 100%;
}
.fsf__hint {
  margin-left: 10px;
  font-size: 12px;
  color: #64748b;
}
</style>
