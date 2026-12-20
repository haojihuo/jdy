<script setup lang="ts">
import { computed, inject, onUnmounted, provide, ref, watch } from 'vue';
import { Loading } from '@element-plus/icons-vue';
import FormRuntime from '@/views/form-designer/modules/runtime/form-runtime.vue';
import type { RuntimeValidateResult } from '@/views/form-designer/modules/runtime/utils/validate-runtime';
import type { FormSchema } from '@/views/form-designer/types/schema';
import {
  ORG_DEFAULT_INITIALIZATION_KEY,
  createOrgDefaultInitialization,
} from '@/views/form-designer/utils/org-default-initialization';
import StandardDialog from '@/components/common/standard-dialog.vue';
import DocgenLinksPanel from '@/views/docgen/links-panel.vue';
import { systemManagePageKey } from '../../service/system-manage-page-key';
import Jdy2HistoryEntry from './jdy2-history/history-entry.vue'; // jdy2-z3

defineOptions({ name: 'SystemManageRowDialog' });

const page = inject(systemManagePageKey)!;
const {
  rowDialogVisible,
  rowDialogLoading,
  editingMongoInstanceId,
  currentSystemId,
  currentColumnId,
  rowDialogTitle,
  rowDialogMode,
  rowDialogIsDraft,
  rowDialogReadonly,
  showSubmitButton,
  showDraftButton,
  rowDialogHasWritableField,
  runtimeDialogModel,
  runtimeDialogModelReady,
  rowDialogRuntimeScope,
  rowDialogUsesFormRuntime,
  selectedFd,
  closeRowDialog,
  setRowDialogValidate,
  submitRowDialog,
  submitDraftRowDialog,
} = page;

const rowDialogRuntimeSchema = computed((): FormSchema | null => {
  const schema = selectedFd.value?.schema;
  if (!schema || !Array.isArray(schema.fieldSchema)) return null;
  return schema as FormSchema;
});

const rowDialogFormRuntimeMode = computed(() => {
  if (rowDialogReadonly.value) return 'view' as const;
  if (rowDialogMode.value === 'create') return 'create' as const;
  return 'edit' as const;
});

const formRuntimeRef = ref<InstanceType<typeof FormRuntime> | null>(null);
const orgDefaults = createOrgDefaultInitialization();
provide(ORG_DEFAULT_INITIALIZATION_KEY, orgDefaults.begin);
const rowDialogEffectiveLoading = computed(
  () =>
    rowDialogLoading.value ||
    (rowDialogFormRuntimeMode.value !== 'view' &&
      rowDialogUsesFormRuntime.value &&
      (!runtimeDialogModelReady.value || !formRuntimeRef.value || orgDefaults.initializing.value)),
);
const rowDialogMaximized = ref(false);
/** 每次打开弹窗递增，强制 FormRuntime/富文本编辑器重新挂载，避免残留上一次内容 */
const formRuntimeMountKey = ref(0);

const showRowDialogFooter = computed(
  () => !rowDialogReadonly.value && (showSubmitButton.value || showDraftButton.value),
);

function validate(action: 'submit' | 'draft' = 'submit'): RuntimeValidateResult {
  const runtime = formRuntimeRef.value;
  const result = action === 'draft' ? runtime?.validateUploads() : runtime?.validate();
  return (
    result ?? {
      valid: false,
      errors: [{ fieldId: '', label: '', message: '表单尚未就绪' }],
    }
  );
}

function confirmUnfinishedRichTextUpload(): Promise<boolean> {
  return formRuntimeRef.value?.confirmUnfinishedRichTextUpload() ?? Promise.resolve(true);
}

defineExpose({ validate });

watch(
  () => [rowDialogUsesFormRuntime.value, formRuntimeRef.value] as const,
  ([usesFormRuntime, runtimeInstance]) => {
    setRowDialogValidate(
      usesFormRuntime && runtimeInstance ? { validate, confirmUnfinishedRichTextUpload } : null,
    );
  },
  { immediate: true },
);

onUnmounted(() => {
  setRowDialogValidate(null);
});

watch(
  () => rowDialogVisible.value,
  (visible) => {
    if (visible) {
      formRuntimeMountKey.value += 1;
      return;
    }
    rowDialogMaximized.value = false;
  },
);
</script>

<template>
  <StandardDialog
    v-if="rowDialogVisible"
    v-model="rowDialogVisible"
    v-model:fullscreen="rowDialogMaximized"
    :title="rowDialogTitle"
    width="1100px"
    top="6vh"
    footer-align="center"
    class="row-edit-dialog"
    :class="[{ 'row-edit-dialog--view': rowDialogReadonly }]"
    @closed="closeRowDialog"
  >
    <template v-if="rowDialogIsDraft" #header-extra>
      <span class="row-edit-dialog__draft-chip">草稿</span>
    </template>
    <div class="row-edit-dialog__content">
      <div v-if="rowDialogEffectiveLoading" class="row-edit-dialog__loading-mask">
        <ElIcon class="row-edit-dialog__loading-icon is-loading" :size="28">
          <Loading />
        </ElIcon>
        <span class="row-edit-dialog__loading-text">加载中...</span>
      </div>

      <div
        class="row-edit-dialog__body-scroll"
        :class="{
          'is-masked': rowDialogEffectiveLoading,
          'row-edit-dialog__body-scroll--no-footer': !showRowDialogFooter,
        }"
        :aria-hidden="rowDialogEffectiveLoading"
      >
        <Jdy2HistoryEntry />
        <p class="cube-form-preview-notice">
          <template v-if="rowDialogReadonly">当前为查看模式，字段内容仅展示不可修改。</template>
          <template v-else>
            请完善字段信息后保存，带
            <span class="cube-form-preview-notice__emphasis">*</span>
            的字段建议优先填写。
          </template>
        </p>
        <DocgenLinksPanel
          v-if="rowDialogMode !== 'create' && !rowDialogIsDraft && editingMongoInstanceId && currentSystemId && currentColumnId"
          :system-id="Number(currentSystemId)"
          :column-id="Number(currentColumnId)"
          :record-id="String(editingMongoInstanceId)"
        />
        <div class="cube-form-preview-shell row-edit-dialog__form-shell">
          <FormRuntime
            v-if="rowDialogUsesFormRuntime && runtimeDialogModelReady"
            :key="formRuntimeMountKey"
            ref="formRuntimeRef"
            v-model="runtimeDialogModel"
            :schema="rowDialogRuntimeSchema!"
            :mode="rowDialogFormRuntimeMode"
            :scope="rowDialogRuntimeScope"
          />
        </div>
      </div>
    </div>

    <template v-if="!rowDialogEffectiveLoading && showRowDialogFooter" #footer>
      <div class="cube-form-action-footer row-edit-dialog__footer">
        <!-- 全只读时只套禁用样式不设 disabled：禁用按钮不触发点击，就无法提示原因 -->
        <ElButton
          v-if="showDraftButton"
          :class="{ 'is-disabled': !rowDialogHasWritableField }"
          @click="submitDraftRowDialog"
        >
          保存草稿
        </ElButton>
        <ElButton
          v-if="showSubmitButton"
          type="primary"
          :class="{ 'is-disabled': !rowDialogHasWritableField }"
          @click="submitRowDialog"
        >
          提交
        </ElButton>
      </div>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
/* 与列表草稿标签同色 */
.row-edit-dialog__draft-chip {
  display: inline-flex;
  height: 22px;
  align-items: center;
  padding: 0 8px;
  border: 1px solid #f3dfbd;
  border-radius: 999px;
  background: #fff8ed;
  color: #b7791f;
  font-size: 12px;
  line-height: 22px;
  white-space: nowrap;
}

.row-edit-dialog__content {
  position: relative;
  min-height: min(62vh, 720px);
}

.row-edit-dialog__loading-mask {
  position: absolute;
  inset: 0;
  z-index: 20;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 12px;
  border-radius: var(--cube-ui-radius-md, 8px);
  background: rgb(255 255 255 / 88%);
  color: var(--el-color-primary);
}

.row-edit-dialog__loading-text {
  font-size: 14px;
  line-height: 1.4;
  color: var(--el-text-color-secondary);
}

.row-edit-dialog__loading-icon {
  color: var(--el-color-primary);
}

.row-edit-dialog__body-scroll {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 16px;
  min-height: min(62vh, 720px);
  min-width: 0;
}

.row-edit-dialog__body-scroll.is-masked {
  pointer-events: none;
  user-select: none;
}

.row-edit-dialog__body-scroll--no-footer .row-edit-dialog__form-shell {
  padding-bottom: 52px;
}

.row-edit-dialog__form-shell {
  min-height: 0;
  max-height: min(62vh, 720px);
  overflow: auto;
  box-shadow: none;
  padding-bottom: 36px;
}

.row-edit-dialog__footer {
  width: 100%;
  gap: 16px;

  :deep(.el-button--primary:not(.is-disabled)) {
    background-color: var(--el-color-primary);
    border-color: var(--el-color-primary);
  }

  :deep(.el-button--primary:not(.is-disabled):hover),
  :deep(.el-button--primary:not(.is-disabled):focus) {
    background-color: var(--el-color-primary-dark-2);
    border-color: var(--el-color-primary-dark-2);
  }
}

:deep(.standard-dialog.row-edit-dialog.el-dialog) {
  border-radius: var(--cube-ui-radius-md, 8px);
  overflow: hidden;
  box-shadow: 0 20px 52px rgb(15 23 42 / 16%);
  transition:
    width 0.2s ease,
    margin 0.2s ease,
    border-radius 0.2s ease;
}

:deep(.standard-dialog.row-edit-dialog.el-dialog .el-dialog__header) {
  flex: none;
  margin-right: 0;
  padding: 14px 20px;
  border-bottom: 1px solid #e6eaf0;
  background: #fff;
}

:deep(.standard-dialog.row-edit-dialog.el-dialog .el-dialog__body) {
  display: flex;
  flex-direction: column;
  padding: var(--cube-form-preview-dialog-body-padding);
  background: var(--cube-form-preview-chrome-bg);
}

:deep(.standard-dialog.row-edit-dialog.el-dialog .el-dialog__footer) {
  flex: none;
  padding: 16px 20px 20px;
  border-top: 1px solid #e6eaf0;
  background: #fff;
}

:deep(.standard-dialog.row-edit-dialog.el-dialog.row-edit-dialog--view .el-dialog__body) {
  padding-bottom: 36px;
}

:deep(.standard-dialog.row-edit-dialog .standard-dialog__footer) {
  width: 100%;
}
</style>

<!-- 全屏弹窗 teleport 到 body，布局规则需全局生效 -->
<style lang="scss">
.standard-dialog.row-edit-dialog.el-dialog.is-fullscreen {
  display: flex !important;
  flex-direction: column !important;
  height: 100vh !important;
  max-height: none !important;
  margin: 0 !important;
  overflow: hidden !important;
  border-radius: 0;
}

.standard-dialog.row-edit-dialog.el-dialog.is-fullscreen .el-dialog__header {
  flex: 0 0 auto;
}

.standard-dialog.row-edit-dialog.el-dialog.is-fullscreen .el-dialog__body {
  display: flex !important;
  flex: 1 1 auto !important;
  flex-direction: column;
  min-height: 0 !important;
  overflow: hidden !important;
}

.standard-dialog.row-edit-dialog.el-dialog.is-fullscreen .el-dialog__footer {
  flex: 0 0 auto !important;
}

.standard-dialog.row-edit-dialog.el-dialog.is-fullscreen .row-edit-dialog__content {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  min-height: 0 !important;
  height: 100%;
}

.standard-dialog.row-edit-dialog.el-dialog.is-fullscreen .row-edit-dialog__body-scroll {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  min-height: 0 !important;
  overflow: hidden;
}

.standard-dialog.row-edit-dialog.el-dialog.is-fullscreen.row-edit-dialog--view .el-dialog__body {
  padding-bottom: 36px !important;
}

.standard-dialog.row-edit-dialog.el-dialog.is-fullscreen
  .row-edit-dialog__body-scroll--no-footer
  .row-edit-dialog__form-shell {
  padding-bottom: 52px;
}

.standard-dialog.row-edit-dialog.el-dialog.is-fullscreen .row-edit-dialog__form-shell {
  flex: 1 1 auto;
  min-height: 0;
  max-height: none !important;
  overflow: auto;
}
</style>
