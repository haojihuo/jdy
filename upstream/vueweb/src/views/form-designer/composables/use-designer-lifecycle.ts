import { type Ref, onBeforeUnmount, onMounted, watch } from 'vue';
import { ElMessageBox } from 'element-plus';
import { isSystemAppAuthError } from '@/service/api/system-app';
import { tryNormalizeFormsScopePair } from '@/service/api/form-designer';
import { extractDesignerApiErrorMessage, loadDesignerSchema } from '../services/designer-api';
import { type FormSchema, defaultFormSchema } from '../types/schema';

type UseDesignerLifecycleOptions = {
  formId: Ref<string>;
  formName: Ref<string>;
  systemId: Ref<number | undefined>;
  columnId: Ref<number | undefined>;
  selectedWidgetId: Ref<string>;
  editingName: Ref<boolean>;
  nameDraft: Ref<string>;
  hasUnsavedChanges: Ref<boolean>;
  setSchemaTitle: (title: string) => void;
  resetDesignerState: () => void;
  applyFormSchema: (schema: FormSchema) => void;
  captureSavedSchema: () => void;
  setStateSelectedFieldId: (id: string | null) => void;
  onFormulaGlobalClick: (event: MouseEvent) => void;
  onLoadError?: (message: string) => void;
};

export function useDesignerLifecycle(options: UseDesignerLifecycleOptions) {
  let loadSeq = 0;

  watch(
    () => options.formName.value,
    (value) => {
      if (!options.editingName.value) options.nameDraft.value = value;
      if (value) options.setSchemaTitle(value);
    },
    { immediate: true },
  );

  watch(
    () =>
      [options.formId.value, options.systemId.value, options.columnId.value] as [
        string,
        number | undefined,
        number | undefined,
      ],
    async ([id, systemId, columnId]) => {
      options.resetDesignerState();
      loadSeq += 1;
      const seq = loadSeq;
      const scope = tryNormalizeFormsScopePair(systemId, columnId);
      if (!scope) {
        options.applyFormSchema(structuredClone(defaultFormSchema));
        options.captureSavedSchema();
        return;
      }
      try {
        const loaded = await loadDesignerSchema(id || '', {
          systemId: scope.system_id,
          columnId: scope.column_id,
        });
        if (seq !== loadSeq) return;
        options.applyFormSchema(loaded);
        if (options.formName.value) options.setSchemaTitle(options.formName.value);
        options.selectedWidgetId.value = loaded.runtimeState?.selectedFieldId || '';
        options.setStateSelectedFieldId(options.selectedWidgetId.value || null);
        options.captureSavedSchema();
      } catch (error) {
        if (seq !== loadSeq) return;
        options.applyFormSchema(structuredClone(defaultFormSchema));
        if (isSystemAppAuthError(error)) {
          options.onLoadError?.('登录已失效，请重新登录');
          return;
        }
        options.onLoadError?.(extractDesignerApiErrorMessage(error));
      }
    },
    { immediate: true },
  );

  watch(
    () => options.selectedWidgetId.value,
    (id) => {
      options.setStateSelectedFieldId(id || null);
    },
  );

  function onBeforeUnload(event: BeforeUnloadEvent): void {
    if (!options.hasUnsavedChanges.value) return;
    event.preventDefault();
    event.returnValue = '';
  }

  async function confirmLeaveIfDirty(): Promise<boolean> {
    if (!options.hasUnsavedChanges.value) return true;
    try {
      await ElMessageBox.confirm('当前有未保存的修改，离开后将丢失，是否继续？', '提示', {
        type: 'warning',
        confirmButtonText: '继续离开',
        cancelButtonText: '取消',
      });
      return true;
    } catch {
      return false;
    }
  }

  onMounted(() => {
    document.addEventListener('click', options.onFormulaGlobalClick);
    window.addEventListener('beforeunload', onBeforeUnload);
  });

  onBeforeUnmount(() => {
    document.removeEventListener('click', options.onFormulaGlobalClick);
    window.removeEventListener('beforeunload', onBeforeUnload);
  });

  return {
    confirmLeaveIfDirty,
  };
}
