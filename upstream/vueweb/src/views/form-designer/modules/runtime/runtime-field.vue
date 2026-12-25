<script setup lang="ts">
import { computed, inject, provide } from 'vue';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { RUNTIME_CURRENT_MODEL_KEY, RUNTIME_MODEL_KEY } from './context';
import { runtimeRegistry } from './runtime-registry';
import Jdy2RuleFieldError from '../../jdy2-rules/rule-field-error.vue'; // jdy2-z2: rule field error import
import VoiceInputBar from '@/views/voice-input/runtime/voice-input-bar.vue';
import AiBindingBar from '@/views/ai-tools/runtime/ai-binding-bar.vue';
import {
  type FormRuntimeMode,
  resolveRuntimeFieldDisabled,
  resolveRuntimeFieldReadonly,
} from './types';

defineOptions({ name: 'RuntimeField' });

const props = defineProps<{
  field: FieldSchema;
  mode: FormRuntimeMode;
}>();

const model = defineModel<unknown>({ required: true });

const runtimeModelRef = inject(RUNTIME_MODEL_KEY, null);
const runtimeCurrentModelRef = inject(RUNTIME_CURRENT_MODEL_KEY, null);

/** 运行上下文（根 model / 子表行）；供 select_data、联动等 inject 读取，不绑定字段值。 */
const currentModelContext = computed(
  () => runtimeCurrentModelRef?.value ?? runtimeModelRef?.value ?? {},
);

/**
 * RuntimeField 字段值唯一来源：
 * 父级 v-model。
 *
 * RUNTIME_CURRENT_MODEL_KEY 只用于运行上下文读取，
 * 不参与字段值双向绑定。
 *
 * 避免输入过程中 context 旧值覆盖当前输入值。
 */
const resolvedModel = computed({
  get: () => model.value,
  set: (value: unknown) => {
    model.value = value;
  },
});

provide(
  RUNTIME_CURRENT_MODEL_KEY,
  computed(() => currentModelContext.value),
);

const runtimeComponent = computed(() => runtimeRegistry[props.field.type] ?? null);

const runtimeReadonly = computed(() => resolveRuntimeFieldReadonly(props.mode, props.field));

const runtimeDisabled = computed(() => resolveRuntimeFieldDisabled(props.mode, props.field));
</script>

<template>
  <component
    :is="runtimeComponent"
    v-if="runtimeComponent"
    v-model:model-value="resolvedModel"
    :field="field"
    :mode="mode"
    :readonly="runtimeReadonly"
    :disabled="runtimeDisabled"
  />
  <span v-else class="form-runtime-field--unknown">未知字段类型：{{ field.type }}</span>
  <Jdy2RuleFieldError v-if="runtimeComponent" :field="field" :value="resolvedModel" />
  <VoiceInputBar v-if="runtimeComponent" :field="field" :mode="mode" :value="resolvedModel" :readonly="runtimeReadonly" :disabled="runtimeDisabled" @update="resolvedModel = $event" />
  <AiBindingBar v-if="runtimeComponent" :field="field" :mode="mode" :value="resolvedModel" />
</template>

<style scoped lang="scss">
.form-runtime-field--unknown {
  font-size: 13px;
  color: var(--el-text-color-secondary);
}
</style>
