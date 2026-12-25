<script setup lang="ts">
import { reactive, ref, watch } from 'vue';
import { ElButton, ElMessage } from 'element-plus';
import {
  fieldsFromServer,
  newIdempotencyKey,
  showPartnerError,
  submitNode,
} from '@/service/api/partner-flow';
import DraftStatus from '../draft-status.vue';
import FormFields from '../form-fields.vue';
import { useDraftAutosave } from '../use-draft-autosave';

/** 「提交表单」节点的固定页面（P2 §3.3 form）：顶部说明 + 表单 + 自动保存 + 暂存 / 提交 */
defineOptions({ name: 'PartnerNodeForm' });

const props = defineProps<{ no: string; page: Api.PartnerFlow.NodePage }>();
const emit = defineEmits<{ done: [] }>();

// 配置里是引擎 FormSchema 格式，转成渲染器用的格式；数据按字段 code 存在 data.values 里
const fields = fieldsFromServer(props.page.config?.fields);
const saved = (props.page.data ?? {}) as Record<string, any>;
const model = reactive<Record<string, any>>({});
function fill(values: Record<string, any>) {
  Object.keys(model).forEach((k) => delete model[k]);
  Object.assign(model, JSON.parse(JSON.stringify(values)));
  // 多选、附件字段要是数组，否则 ElCheckboxGroup 会报错
  fields.forEach((f) => {
    if ((f.type === 'checkbox' || f.type === 'attachment' || f.type === 'image') && !Array.isArray(model[f.field])) model[f.field] = [];
  });
}
fill(saved.values && typeof saved.values === 'object' ? saved.values : saved);

const formRef = ref<InstanceType<typeof FormFields>>();
const submitting = ref(false);
const canDraft = props.page.config?.allow_draft !== false && Boolean(props.page.editable);

function show(f: Api.PartnerFlow.FormField, v: unknown): string {
  if (Array.isArray(v)) {
    return v.map((x) => (x && typeof x === 'object' ? String((x as { name?: string }).name ?? '附件') : show(f, x))).join('、');
  }
  if (v === undefined || v === null || v === '') return '';
  return f.options?.find((x) => String(x.value) === String(v))?.label ?? String(v);
}

const auto = useDraftAutosave({
  no: props.no,
  page: props.page,
  enabled: canDraft,
  payload: () => ({ values: JSON.parse(JSON.stringify(model)) }),
  apply: (d) => fill((d.values && typeof d.values === 'object' ? d.values : d) as Record<string, any>),
  describe: (d) => {
    const v = (d.values && typeof d.values === 'object' ? d.values : d) as Record<string, any>;
    return Object.fromEntries(fields.filter((f) => f.type !== 'divider').map((f) => [f.label, show(f, v[f.field])]));
  },
  uploading: () => (formRef.value?.uploadCount ?? 0) > 0,
});
// 证照、附件传完马上存，不等那几秒
watch(
  () => formRef.value?.uploadCount ?? 0,
  (n, old) => {
    if (n < (old ?? 0)) void auto.flush();
  },
);

const saving = ref(false);
async function saveDraft() {
  saving.value = true;
  if (await auto.flush()) ElMessage.success('已保存');
  saving.value = false;
}

async function submit() {
  if (!(await formRef.value?.validate())) {
    ElMessage.warning('请把必填项填完整');
    return;
  }
  submitting.value = true;
  try {
    const { ok, rev } = await auto.beforeSubmit();
    if (!ok) return;
    await submitNode(props.no, props.page.run_id, { values: JSON.parse(JSON.stringify(model)) }, rev, newIdempotencyKey());
    auto.stop();
    ElMessage.success('已提交');
    emit('done');
  } catch (e) {
    if (!auto.submitFailed(e)) showPartnerError(e, '提交失败');
  } finally {
    submitting.value = false;
  }
}
</script>

<template>
  <div class="pn">
    <p v-if="page.description" class="pn-desc">{{ page.description }}</p>
    <FormFields ref="formRef" :fields="fields" :model="model" :readonly="!page.editable || submitting" :instance-no="no" />
    <div v-if="page.editable" class="pn-actions">
      <DraftStatus v-if="canDraft" :auto="auto" />
      <ElButton v-if="canDraft" :loading="saving" @click="saveDraft">暂存</ElButton>
      <ElButton type="primary" :loading="submitting" @click="submit">提交</ElButton>
    </div>
  </div>
</template>

<style scoped>
.pn-desc {
  margin: 0 0 14px;
  padding: 10px 12px;
  font-size: 13px;
  line-height: 1.6;
  white-space: pre-wrap;
  color: var(--el-text-color-regular);
  border-radius: 6px;
  background: var(--el-fill-color-light);
}

.pn-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: 8px;
  padding-top: 12px;
  border-top: 1px solid var(--el-border-color-lighter);
}
</style>
