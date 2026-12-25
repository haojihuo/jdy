<script setup lang="ts">
import { computed, inject } from 'vue';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import MemberFieldView from '../../canvas/member-field-view.vue';
import type { MemberFieldRef } from '../../../utils/member-field-utils';
import { RUNTIME_DIALOG_FIELDS_KEY, RUNTIME_FIELDS_KEY, RUNTIME_MODEL_KEY } from '../context';
import type { FormRuntimeMode } from '../types';

defineOptions({ name: 'MemberControl' });

const props = defineProps<{
  field: FieldSchema;
  mode: FormRuntimeMode;
  readonly?: boolean;
  disabled?: boolean;
}>();

const model = defineModel<MemberFieldRef | MemberFieldRef[] | null | undefined>();

const runtimeRootModelRef = inject(RUNTIME_MODEL_KEY, null);
const runtimeFieldsRef = inject(RUNTIME_FIELDS_KEY, null);
const runtimeDialogFieldsCtx = inject(RUNTIME_DIALOG_FIELDS_KEY, null);

const multiple = computed(() => props.field.type === 'member_multi');

/** 成员选择器过滤上下文读取根级 model */
const runtimeRootModel = computed(() => runtimeRootModelRef?.value ?? {});

const runtimeFields = computed(() => runtimeFieldsRef?.value ?? []);

const runtimeDialogFields = computed(() => runtimeDialogFieldsCtx?.flat.value ?? []);
</script>

<template>
  <MemberFieldView
    v-model="model"
    class="form-runtime-member-control"
    variant="runtime-bare"
    :special-settings="field.specialSettings"
    :readonly="readonly"
    :multiple="multiple"
    :form-model="runtimeRootModel"
    :dialog-fields="runtimeDialogFields"
    :schema-fields="runtimeFields"
  />
</template>

<style scoped lang="scss">
.form-runtime-member-control {
  width: 100%;
  min-width: 0;
}
</style>
