<script setup lang="ts">
import { computed, inject, ref } from 'vue';
import { SelectDataPicker } from '@/features/select-data-picker';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { buildSelectDataSubformDisplayColumns } from '../../../utils/select-data-display-utils';
import { SELECT_DATA_SOURCE_INVALID_TEXT } from '../../../utils/select-data-runtime-utils';
import {
  ensureSelectDataSourceChecked,
  isSelectDataSourceDeleted,
} from '../../../utils/select-data-source-status';
import SelectDataFieldView from '../../canvas/select-data-field-view.vue';
import {
  RUNTIME_CURRENT_MODEL_KEY,
  RUNTIME_DIALOG_FIELDS_KEY,
  RUNTIME_MODEL_KEY,
  RUNTIME_ROW_PATCH_KEY,
  RUNTIME_SCOPE_KEY,
  type RuntimeScope,
} from '../context';
import { applyCurrentModelUpdates } from '../utils/current-model';
import type { FormRuntimeMode } from '../types';

defineOptions({ name: 'SelectDataControl' });

const props = defineProps<{
  field: FieldSchema;
  mode: FormRuntimeMode;
  readonly?: boolean;
  disabled?: boolean;
}>();

const model = defineModel<unknown>();

const runtimeScope = inject<RuntimeScope | undefined>(RUNTIME_SCOPE_KEY, undefined);
const runtimeRootModelRef = inject(RUNTIME_MODEL_KEY, null);
const runtimeCurrentModelRef = inject(RUNTIME_CURRENT_MODEL_KEY, null);
const runtimeDialogFieldsCtx = inject(RUNTIME_DIALOG_FIELDS_KEY, null);
const runtimeRowPatch = inject(RUNTIME_ROW_PATCH_KEY, null);

const pickerVisible = ref(false);

ensureSelectDataSourceChecked(props.field.specialSettings);

/** 源表单已删除：不再展示已选数据快照，也不允许重新选择 */
const sourceDeleted = computed(() => isSelectDataSourceDeleted(props.field.specialSettings));

const runtimeRootModel = computed(() => runtimeRootModelRef?.value ?? {});

const runtimeDialogFields = computed(() => runtimeDialogFieldsCtx?.flat.value ?? []);

const currentSystemId = computed(() => parseScopeId(runtimeScope?.systemId));

/** 位于子表行内时取所在子表 id，填充规则据此只写当前行 */
const ownerSubformKey = computed(() => {
  const node = runtimeDialogFieldsCtx?.find(props.field.id);
  if (!node || node.containerType !== 'subform') return null;
  return String(node.parentId ?? '').trim() || null;
});

/** 子表内已配置展示字段时，值由子表各展示字段列渲染，单元格只保留触发按钮 */
const subformCellLayout = computed<'stacked' | 'trigger'>(() => {
  if (ownerSubformKey.value === null) return 'stacked';
  const columns = buildSelectDataSubformDisplayColumns(props.field.id, props.field.specialSettings);
  return columns.length ? 'trigger' : 'stacked';
});

function parseScopeId(raw: string | undefined): number | null {
  const n = Number(raw);
  return Number.isFinite(n) && n > 0 ? n : null;
}

function onPick() {
  if (props.readonly) return;
  pickerVisible.value = true;
}

function onPickerConfirm(payload: { storedValue: unknown; fillUpdates: Record<string, unknown> }) {
  const stored = payload.storedValue;

  const updates = {
    [props.field.id]: stored,
    ...payload.fillUpdates,
  };

  // 子表行内单元格更新是整行替换，本值与填充值必须一次写回，否则后写的会落在过期行引用上
  if (runtimeRowPatch) {
    runtimeRowPatch(updates);
  } else {
    model.value = stored;
    applyCurrentModelUpdates(runtimeCurrentModelRef, runtimeRootModelRef, updates);
  }

  pickerVisible.value = false;
}
</script>

<template>
  <div class="form-runtime-select-data-control">
    <div v-if="sourceDeleted" class="form-runtime-select-data-control__invalid" role="alert">
      {{ SELECT_DATA_SOURCE_INVALID_TEXT }}
    </div>
    <SelectDataFieldView
      v-else
      v-model="model"
      variant="runtime-bare"
      :special-settings="field.specialSettings"
      :readonly="readonly"
      :subform-cell-layout="subformCellLayout"
      @pick="onPick"
    />

    <SelectDataPicker
      v-if="!readonly && !sourceDeleted"
      v-model="pickerVisible"
      :field="field as unknown as Record<string, unknown>"
      :form-model="runtimeRootModel"
      :dialog-fields="runtimeDialogFields"
      :current-system-id="currentSystemId"
      :owner-subform-key="ownerSubformKey"
      @confirm="onPickerConfirm"
    />
  </div>
</template>

<style scoped lang="scss">
.form-runtime-select-data-control {
  width: 100%;
  min-width: 0;
}

.form-runtime-select-data-control__invalid {
  font-size: 12px;
  line-height: 1.5;
  color: var(--el-color-danger);
}
</style>
