<script setup lang="ts">
import { reactive, ref } from 'vue';
import { ElButton, ElMessage } from 'element-plus';
import {
  fieldsFromServer,
  newIdempotencyKey,
  saveNodeDraft,
  showPartnerError,
  submitNode,
} from '@/service/api/partner-flow';
import FormFields from '../form-fields.vue';

/** 「提交表单」节点的固定页面（P2 §3.3 form）：顶部说明 + 表单 + 暂存 / 提交 */
defineOptions({ name: 'PartnerNodeForm' });

const props = defineProps<{ no: string; page: Api.PartnerFlow.NodePage }>();
const emit = defineEmits<{ done: [] }>();

// 配置里是引擎 FormSchema 格式，转成渲染器用的格式；数据按字段 code 存在 data.values 里
const fields = fieldsFromServer(props.page.config?.fields);
const saved = (props.page.data ?? {}) as Record<string, any>;
const model = reactive<Record<string, any>>({ ...(saved.values && typeof saved.values === 'object' ? saved.values : saved) });
// 多选、附件字段要是数组，否则 ElCheckboxGroup 会报错
fields.forEach((f) => {
  if ((f.type === 'checkbox' || f.type === 'attachment' || f.type === 'image') && !Array.isArray(model[f.field])) model[f.field] = [];
});

const formRef = ref<InstanceType<typeof FormFields>>();
const saving = ref(false);
const submitting = ref(false);
let rev = props.page.rev;

async function saveDraft() {
  saving.value = true;
  try {
    const r = await saveNodeDraft(props.no, props.page.run_id, { values: JSON.parse(JSON.stringify(model)) }, rev);
    if (r?.rev !== undefined) rev = r.rev;
    ElMessage.success('已暂存');
  } catch (e) {
    showPartnerError(e, '暂存失败');
  } finally {
    saving.value = false;
  }
}

async function submit() {
  if (!(await formRef.value?.validate())) {
    ElMessage.warning('请把必填项填完整');
    return;
  }
  submitting.value = true;
  try {
    await submitNode(props.no, props.page.run_id, { values: JSON.parse(JSON.stringify(model)) }, rev, newIdempotencyKey());
    ElMessage.success('已提交');
    emit('done');
  } catch (e) {
    showPartnerError(e, '提交失败');
  } finally {
    submitting.value = false;
  }
}
</script>

<template>
  <div class="pn">
    <p v-if="page.description" class="pn-desc">{{ page.description }}</p>
    <FormFields ref="formRef" :fields="fields" :model="model" :readonly="!page.editable" :instance-no="no" />
    <div v-if="page.editable" class="pn-actions">
      <ElButton v-if="page.config?.allow_draft !== false" :loading="saving" @click="saveDraft">暂存</ElButton>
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
  justify-content: flex-end;
  gap: 8px;
  padding-top: 12px;
  border-top: 1px solid var(--el-border-color-lighter);
}
</style>
