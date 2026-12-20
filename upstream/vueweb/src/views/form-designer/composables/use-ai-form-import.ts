import { ref } from 'vue';
import { validateAndNormalizeAiSchema } from '../utils/ai-schema-validator';
import { useDesignerState } from './use-designer-state';

export function useAiFormImport() {
  const loading = ref(false);
  const errorMessage = ref('');
  const designerState = useDesignerState();

  function importFromAiResult(rawPayload: unknown): boolean {
    loading.value = true;
    errorMessage.value = '';
    try {
      const normalized = validateAndNormalizeAiSchema(rawPayload);
      designerState.replaceAllFromAi(normalized);
      return true;
    } catch (error) {
      errorMessage.value = error instanceof Error ? error.message : '导入失败';
      return false;
    } finally {
      loading.value = false;
    }
  }

  return {
    loading,
    errorMessage,
    importFromAiResult,
  };
}
