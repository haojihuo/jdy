<script setup lang="ts">
import { computed, inject } from 'vue';
import QueryFieldView from '@/views/form-designer/modules/canvas/query-field-view.vue';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import {
  RUNTIME_DIALOG_FIELDS_KEY,
  RUNTIME_MODEL_KEY,
  RUNTIME_SCOPE_KEY,
  type RuntimeScope,
} from '../context';
import type { FormRuntimeMode } from '../types';

defineOptions({ name: 'QueryControl' });

defineProps<{
  field: FieldSchema;
  mode: FormRuntimeMode;
}>();

const runtimeScope = inject<RuntimeScope | undefined>(RUNTIME_SCOPE_KEY, undefined);
const runtimeRootModelRef = inject(RUNTIME_MODEL_KEY, null);
const runtimeDialogFieldsCtx = inject(RUNTIME_DIALOG_FIELDS_KEY, null);

/** 查询组件过滤上下文读取根级 model */
const runtimeRootModel = computed(() => runtimeRootModelRef?.value ?? {});

const runtimeDialogFields = computed(() => runtimeDialogFieldsCtx?.flat.value ?? []);

const currentSystemId = computed(() => parseScopeId(runtimeScope?.systemId));

const currentColumnId = computed(() => parseScopeId(runtimeScope?.columnId));

function parseScopeId(raw: string | undefined): number | null {
  const n = Number(raw);
  return Number.isFinite(n) && n > 0 ? n : null;
}
</script>

<template>
  <QueryFieldView
    class="form-runtime-query-control"
    mode="runtime"
    variant="runtime-bare"
    :special-settings="field.specialSettings"
    :form-model="runtimeRootModel"
    :dialog-fields="runtimeDialogFields"
    :current-system-id="currentSystemId"
    :current-column-id="currentColumnId"
  />
</template>

<style scoped lang="scss">
.form-runtime-query-control {
  width: 100%;
  min-width: 0;
}
</style>
