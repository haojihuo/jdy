<script setup lang="ts">
import { computed, inject, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElMessage } from 'element-plus';
import { isSystemAppAuthError } from '@/service/api/system-app';
import { showCounterWarnings, showSaveError } from '@/views/docgen/counter-errors';
import FormRuntime from '@/views/form-designer/modules/runtime/form-runtime.vue';
import type { RuntimeScope } from '@/views/form-designer/modules/runtime/context';
import type { FormSchema, PersistedFieldSchema } from '@/views/form-designer/types/schema';
import {
  cubeModelToRuntimeModel,
  runtimeModelToCubeModel,
} from '../../runtime/form-runtime-adapter';
import { buildEmptyRowDialogModelFromSchema } from '../../runtime/dialog-values';
import { buildInstanceCreatePayloadFromSchema } from '../../runtime/instance';
import { systemManagePageKey } from '../../service/system-manage-page-key';
import ShareLinkDialog from '../../components/share-link-dialog.vue';

defineOptions({ name: 'SystemManageCreateOnlyPage' });

const router = useRouter();
const page = inject(systemManagePageKey)!;
const {
  selectedNode,
  selectedFd,
  formContextLoading,
  currentSystemId,
  currentColumnId,
  rightTitle,
  apiMode,
  canCreateByPublish,
  createInstance,
} = page;

const runtimeModel = ref<Record<string, unknown>>({});
const formRuntimeRef = ref<InstanceType<typeof FormRuntime> | null>(null);
const submitting = ref(false);
const shareLinkDialogVisible = ref(false);

const formRuntimeSchema = computed((): FormSchema | null => {
  const schema = selectedFd.value?.schema;
  if (!schema || !Array.isArray(schema.fieldSchema)) return null;
  return schema as FormSchema;
});

const usesFormRuntime = computed(() => {
  const fieldSchema = selectedFd.value?.schema?.fieldSchema;
  return Array.isArray(fieldSchema) && fieldSchema.length > 0;
});

const runtimeScope = computed((): RuntimeScope | undefined => {
  const sid = currentSystemId.value;
  const cid = currentColumnId.value;
  if (sid === null || sid === undefined || cid === null || cid === undefined) return undefined;
  return {
    systemId: String(sid),
    columnId: String(cid),
  };
});

const formTitle = computed(() => {
  const formSchema = selectedFd.value?.schema?.formSchema as Record<string, unknown> | undefined;
  const titleFromSchema = formSchema?.title;
  if (typeof titleFromSchema === 'string' && titleFromSchema.trim()) {
    return titleFromSchema.trim();
  }
  const fromFd = selectedFd.value?.title?.trim();
  if (fromFd) return fromFd;
  return rightTitle.value || '数据';
});

function getFieldSchema(): PersistedFieldSchema[] {
  return (selectedFd.value?.schema?.fieldSchema || []) as PersistedFieldSchema[];
}

function initCreateOnlyRuntimeModel(): void {
  const fieldSchema = getFieldSchema();
  if (!fieldSchema.length) {
    runtimeModel.value = {};
    return;
  }
  const cubeModel = buildEmptyRowDialogModelFromSchema(fieldSchema);
  runtimeModel.value = cubeModelToRuntimeModel(cubeModel, fieldSchema);
}

function handleApiAuthError(error: unknown): boolean {
  if (!isSystemAppAuthError(error)) return false;
  ElMessage.warning('登录已失效，请重新登录');
  router.push({ name: 'login' }).catch(() => undefined);
  return true;
}

function validateBeforeSubmit(): boolean {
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

async function submitCreateOnly(): Promise<void> {
  if (submitting.value) return;
  if (!canCreateByPublish.value) {
    ElMessage.warning('当前账号无新增权限');
    return;
  }
  if (!selectedFd.value) {
    ElMessage.warning('请先在表单设计器中保存表单定义');
    return;
  }
  if (!apiMode.value) {
    ElMessage.warning('请先在表单设计器中保存表单定义');
    return;
  }
  if (!validateBeforeSubmit()) return;
  if (!(await formRuntimeRef.value?.confirmUnfinishedRichTextUpload())) return;

  const fieldSchema = getFieldSchema();
  const submitModel = runtimeModelToCubeModel(runtimeModel.value, fieldSchema);
  const { root_values, subform_values } = buildInstanceCreatePayloadFromSchema(
    fieldSchema,
    submitModel,
  );

  submitting.value = true;
  try {
    const created = await createInstance({
      submit_mode: 'submit',
      root_values,
      subform_values,
    });
    ElMessage.success('提交成功');
    showCounterWarnings(created);
    initCreateOnlyRuntimeModel();
  } catch (error) {
    if (handleApiAuthError(error)) return;
    if (showSaveError(error)) initCreateOnlyRuntimeModel();
  } finally {
    submitting.value = false;
  }
}

watch(() => selectedFd.value, initCreateOnlyRuntimeModel, { immediate: true });
</script>

<template>
  <ElCard shadow="never" class="system-manage-create-only-card h-full min-h-full card-wrapper">
    <div
      v-if="selectedNode?.kind === 'form' && formContextLoading"
      v-loading="true"
      class="system-manage-page-loading"
    />

    <template v-else-if="selectedNode?.kind === 'form' && selectedFd && usesFormRuntime">
      <div class="system-manage-create-only">
        <header class="system-manage-create-only__header">
          <h2 class="system-manage-create-only__title">{{ formTitle }}</h2>
          <ElButton @click="shareLinkDialogVisible = true">分享链接</ElButton>
        </header>
        <p class="cube-form-preview-notice system-manage-create-only__notice">
          请完善字段信息后保存，带
          <span class="cube-form-preview-notice__emphasis">*</span>
          的字段建议优先填写。
        </p>
        <div class="cube-form-preview-shell system-manage-create-only__form-shell">
          <FormRuntime
            ref="formRuntimeRef"
            v-model="runtimeModel"
            :schema="formRuntimeSchema!"
            mode="create"
            :scope="runtimeScope"
          />
        </div>
        <footer
          class="cube-form-action-footer cube-form-action-footer--separated system-manage-create-only__footer"
        >
          <ElButton
            v-if="canCreateByPublish"
            type="primary"
            :loading="submitting"
            :disabled="submitting"
            @click="submitCreateOnly"
          >
            提交
          </ElButton>
        </footer>
        <ShareLinkDialog
          v-model:visible="shareLinkDialogVisible"
          :system-app-id="currentSystemId ?? undefined"
          :column-id="currentColumnId ?? undefined"
          :form-title="formTitle"
        />
      </div>
    </template>

    <template v-else-if="selectedNode?.kind === 'form' && selectedFd && !usesFormRuntime">
      <ElEmpty description="当前表单暂无可展示字段" class="py-48px" />
    </template>

    <template v-else-if="selectedNode?.kind === 'form' && !selectedFd">
      <ElAlert
        type="warning"
        :closable="false"
        show-icon
        title="未找到该栏目的表单定义"
        description="请先在「基础设置 → CUBE 系统设置 → 栏目」中打开表单设计器并保存；保存后本页会自动读取 definition_id。"
      />
    </template>

    <template v-else>
      <ElEmpty description="请从左侧选择菜单项" class="py-48px" />
    </template>
  </ElCard>
</template>

<style scoped lang="scss">
.system-manage-create-only-card {
  border: none;
  border-radius: 0;
  box-shadow: none;

  :deep(.el-card__body) {
    height: 100%;
    padding: 0;
  }
}

.system-manage-page-loading {
  height: 100%;
  min-height: 320px;
}

.system-manage-create-only {
  display: flex;
  flex-direction: column;
  min-height: 0;
  height: 100%;
  padding: 20px 24px 24px;
  gap: 12px;
}

.system-manage-create-only__notice {
  flex: none;
  margin-bottom: 0;
}

.system-manage-create-only__header {
  flex: none;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
}

.system-manage-create-only__title {
  margin: 0;
  flex: 1;
  min-width: 0;
  font-size: 18px;
  font-weight: 650;
  line-height: 1.4;
  color: var(--el-text-color-primary);
}

.system-manage-create-only__form-shell {
  flex: 1;
  min-height: 0;
  overflow: auto;
}

.system-manage-create-only__footer {
  :deep(.el-button--primary) {
    background-color: var(--el-color-primary);
    border-color: var(--el-color-primary);
  }

  :deep(.el-button--primary:hover),
  :deep(.el-button--primary:focus) {
    background-color: var(--el-color-primary-dark-2);
    border-color: var(--el-color-primary-dark-2);
  }
}
</style>
