<script setup lang="ts">
/**
 * jdy2 overlay 新增文件（G5，缺口第 7 项）：表单分享页（不登录也能打开、提交）。
 * 结构和提交都走网关匿名接口 /api/v1/public/form-share/{token}，不用登录令牌，出错不会跳到登录页。
 * 链接停用、过期、份数满、删掉、表单下线时显示后端给的提示。
 */
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import FormRuntime from '@/views/form-designer/modules/runtime/form-runtime.vue';
import type { FormSchema, PersistedFieldSchema } from '@/views/form-designer/types/schema';
import {
  cubeModelToRuntimeModel,
  runtimeModelToCubeModel,
} from '@/views/cube/system-manage/runtime/form-runtime-adapter';
import { buildEmptyRowDialogModelFromSchema } from '@/views/cube/system-manage/runtime/dialog-values';
import { buildInstanceCreatePayloadFromSchema } from '@/views/cube/system-manage/runtime/instance';
import {
  PublicShareError,
  fetchPublicFormShare,
  submitPublicFormShare,
} from '@/service/api/jdy2-form-share';

defineOptions({ name: 'Jdy2ShareFormPage' });

const props = defineProps<{ token: string }>();

const pageLoading = ref(true);
const loadError = ref('');
const formTitle = ref('表单填写');
const runtimeModel = ref<Record<string, unknown>>({});
const formRuntimeSchema = ref<FormSchema | null>(null);
const formRuntimeRef = ref<InstanceType<typeof FormRuntime> | null>(null);
const submitting = ref(false);
const submitted = ref(false);

const usesFormRuntime = computed(() => {
  const fieldSchema = formRuntimeSchema.value?.fieldSchema;
  return Array.isArray(fieldSchema) && fieldSchema.length > 0;
});

function getFieldSchema(): PersistedFieldSchema[] {
  return (formRuntimeSchema.value?.fieldSchema || []) as PersistedFieldSchema[];
}

function initModel(): void {
  const fieldSchema = getFieldSchema();
  if (!fieldSchema.length) {
    runtimeModel.value = {};
    return;
  }
  runtimeModel.value = cubeModelToRuntimeModel(buildEmptyRowDialogModelFromSchema(fieldSchema), fieldSchema);
}

async function load(): Promise<void> {
  const token = String(props.token || '').trim();
  submitted.value = false;
  formRuntimeSchema.value = null;
  if (!token) {
    loadError.value = '分享链接无效';
    pageLoading.value = false;
    return;
  }
  pageLoading.value = true;
  loadError.value = '';
  try {
    const data = await fetchPublicFormShare(token);
    formTitle.value = data.title || '表单填写';
    if (typeof document !== 'undefined') document.title = formTitle.value;
    formRuntimeSchema.value = {
      formSchema: { ...(data.schema.formSchema || {}) },
      fieldSchema: data.schema.fieldSchema || [],
      runtimeState: { selectedFieldId: null, visibleFieldCount: 0 },
    } as unknown as FormSchema;
    initModel();
  } catch (error) {
    loadError.value = error instanceof PublicShareError ? error.message : '链接打不开，请稍后重试';
  } finally {
    pageLoading.value = false;
  }
}

function validate(): boolean {
  const result = formRuntimeRef.value?.validate() ?? {
    valid: false,
    errors: [{ fieldId: '', label: '', message: '表单尚未就绪' }],
  };
  if (!result.valid) {
    ElMessage.warning(result.errors[0]?.message ?? '请完善必填项');
    return false;
  }
  return true;
}

async function submit(): Promise<void> {
  if (submitting.value || !formRuntimeSchema.value) return;
  if (!validate()) return;
  const fieldSchema = getFieldSchema();
  const { root_values, subform_values } = buildInstanceCreatePayloadFromSchema(
    fieldSchema,
    runtimeModelToCubeModel(runtimeModel.value, fieldSchema),
  );
  submitting.value = true;
  try {
    await submitPublicFormShare(String(props.token), { root_values, subform_values });
    submitted.value = true;
  } catch (error) {
    const e = error instanceof PublicShareError ? error : null;
    if (e && ['SHARE_DISABLED', 'SHARE_EXPIRED', 'SHARE_FULL', 'SHARE_NOT_FOUND', 'SHARE_UNAVAILABLE'].includes(e.code)) {
      loadError.value = e.message;
      return;
    }
    ElMessage.error(e?.message || '提交失败，请稍后重试');
  } finally {
    submitting.value = false;
  }
}

function again(): void {
  submitted.value = false;
  initModel();
}

watch(
  () => props.token,
  () => {
    load().catch(() => undefined);
  },
  { immediate: true },
);
</script>

<template>
  <div class="jdy2-share-form">
    <div v-if="pageLoading" v-loading="true" class="jdy2-share-form__loading" />

    <ElResult v-else-if="loadError" icon="warning" title="暂时不能填写" :sub-title="loadError" class="jdy2-share-form__state" />

    <ElResult v-else-if="submitted" icon="success" title="提交成功" sub-title="感谢填写，你的信息已经提交。" class="jdy2-share-form__state">
      <template #extra>
        <ElButton @click="again">再填一份</ElButton>
      </template>
    </ElResult>

    <div v-else-if="usesFormRuntime && formRuntimeSchema" class="jdy2-share-form__body">
      <header>
        <h1 class="jdy2-share-form__title">{{ formTitle }}</h1>
      </header>
      <p class="cube-form-preview-notice">
        带
        <span class="cube-form-preview-notice__emphasis">*</span>
        的是必填项。
      </p>
      <div class="cube-form-preview-shell jdy2-share-form__shell">
        <FormRuntime ref="formRuntimeRef" v-model="runtimeModel" :schema="formRuntimeSchema" mode="create" />
      </div>
      <footer class="cube-form-action-footer cube-form-action-footer--separated">
        <ElButton type="primary" :loading="submitting" :disabled="submitting" @click="submit">提交</ElButton>
      </footer>
    </div>

    <ElEmpty v-else description="这张表单没有可以填写的字段" class="jdy2-share-form__state" />
  </div>
</template>

<style scoped lang="scss">
.jdy2-share-form {
  display: flex;
  flex-direction: column;
  min-height: 100vh;
  background: var(--cube-form-preview-chrome-bg, var(--el-bg-color));
}

.jdy2-share-form__loading {
  flex: 1;
  min-height: 240px;
}

.jdy2-share-form__state {
  flex: 1;
  padding: 48px 24px;
}

.jdy2-share-form__body {
  display: flex;
  flex: 1;
  flex-direction: column;
  width: 100%;
  max-width: 960px;
  margin: 0 auto;
  padding: 24px 16px 32px;
  gap: 16px;
}

.jdy2-share-form__title {
  margin: 0;
  font-size: 20px;
  font-weight: 650;
  line-height: 1.4;
  color: var(--el-text-color-primary);
}

.jdy2-share-form__shell {
  flex: 1;
  min-height: 0;
  overflow: auto;
}
</style>
