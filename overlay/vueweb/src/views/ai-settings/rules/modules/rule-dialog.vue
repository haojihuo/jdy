<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import {
  ElButton,
  ElCheckbox,
  ElCheckboxGroup,
  ElDialog,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElOption,
  ElSelect,
  ElSwitch,
} from 'element-plus';
import {
  AI_RULE_STAGE_LABELS,
  type AiRule,
  type AiRuleInput,
  type AiRuleStage,
  type AiRuleTemplate,
  type AiRuleType,
  type AiRuleTypeInfo,
} from '@/service/api/ai-rules';

/**
 * 生成规则编辑框（企业页、平台页共用，契约 17 · A7，AG2）。参数表单按类型的参数说明现画：
 * int / number → 数字；bool → 开关；a|b|c → 单选；a|b|c[] → 多选；string[] → 逗号隔开；其余 → 文本。
 */
defineOptions({ name: 'AiRuleDialog' });

const props = defineProps<{
  modelValue: boolean;
  types: Record<AiRuleType, AiRuleTypeInfo> | null;
  stages: AiRuleStage[];
  /** 编辑时传规则；新建时传模板或 null */
  rule: AiRule | AiRuleTemplate | null;
  platform?: boolean;
  saving?: boolean;
}>();

const emit = defineEmits<{
  (e: 'update:modelValue', v: boolean): void;
  (e: 'submit', body: AiRuleInput): void;
}>();

const PARAM_LABELS: Record<string, string> = {
  target: '作用于',
  max_length: '最长字数',
  prefix: '必须的前缀',
  suffix: '必须的后缀',
  forbid_chars: '禁用字符',
  label: '字段名称',
  field_type: '字段类型',
  applies_to: '适用表单',
  form_name_contains: '表单名包含',
  label_contains: '字段名包含',
  field_label_contains: '金额等字段名包含',
  threshold: '超过多少',
  min_approval_nodes: '至少几级审批',
  min_dashboards: '至少几个驾驶舱',
  min_charts: '至少几张图表',
  words: '禁用词（逗号隔开）',
  targets: '检查范围',
  max_pages: '最多几个自定义页面',
  disallow: '禁止使用自定义页面',
};

const OPTION_LABELS: Record<string, string> = {
  form: '表单',
  field: '字段',
  app: '系统名',
  all: '全部表单',
  flow_form: '流程表单',
};

const type = ref<AiRuleType>('other');
const title = ref('');
const content = ref('');
const params = ref<Record<string, unknown>>({});
const chosenStages = ref<AiRuleStage[]>([]);
const enabled = ref(true);
const mandatory = ref(false);

const typeOptions = computed(() =>
  (Object.entries(props.types ?? {}) as Array<[AiRuleType, AiRuleTypeInfo]>).map(([value, info]) => ({ value, label: info.label })),
);
const typeInfo = computed(() => props.types?.[type.value] ?? null);
const paramSpecs = computed(() =>
  Object.entries(typeInfo.value?.params ?? {}).map(([key, hint]) => {
    const multi = hint.endsWith('[]');
    const base = multi ? hint.slice(0, -2) : hint;
    let kind: 'number' | 'bool' | 'select' | 'multi' | 'list' | 'text' = 'text';
    if (base === 'int' || base === 'number') kind = 'number';
    else if (base === 'bool') kind = 'bool';
    else if (base.includes('|')) kind = multi ? 'multi' : 'select';
    else if (multi) kind = 'list';
    return { key, kind, options: base.includes('|') ? base.split('|') : [], label: PARAM_LABELS[key] ?? key };
  }),
);

function listText(v: unknown) {
  return Array.isArray(v) ? v.join('，') : typeof v === 'string' ? v : '';
}

function setList(key: string, text: string) {
  params.value = {
    ...params.value,
    [key]: text
      .split(/[,，、\s]+/)
      .map(s => s.trim())
      .filter(Boolean),
  };
}

function setParam(key: string, v: unknown) {
  params.value = { ...params.value, [key]: v };
}

watch(
  () => [props.modelValue, props.rule] as const,
  ([open]) => {
    if (!open) return;
    const r = props.rule;
    type.value = (r?.type ?? 'other') as AiRuleType;
    title.value = r?.title ?? '';
    content.value = r?.content ?? '';
    params.value = { ...(r?.params ?? {}) };
    chosenStages.value = r && 'stages' in r ? [...r.stages] : [];
    enabled.value = r && 'enabled' in r ? r.enabled : true;
    mandatory.value = r && 'mandatory' in r ? r.mandatory : false;
  },
  { immediate: true },
);

const isEdit = computed(() => Boolean(props.rule && 'id' in props.rule));

function submit() {
  const body: AiRuleInput = {
    type: type.value,
    title: title.value.trim(),
    content: content.value.trim() || null,
    params: params.value,
    stages: chosenStages.value,
    enabled: enabled.value,
  };
  if (props.platform) body.mandatory = mandatory.value;
  emit('submit', body);
}
</script>

<template>
  <ElDialog
    :model-value="modelValue"
    :title="isEdit ? '编辑生成规则' : '新建生成规则'"
    width="620px"
    @close="emit('update:modelValue', false)"
  >
    <ElForm label-width="120px" size="default">
      <ElFormItem label="类型">
        <ElSelect v-model="type" :disabled="isEdit" class="w-full" @change="params = {}">
          <ElOption v-for="t in typeOptions" :key="t.value" :label="t.label" :value="t.value" />
        </ElSelect>
        <div v-if="typeInfo" class="mt-1 text-12px text-[var(--el-text-color-secondary)] leading-snug">{{ typeInfo.desc }}</div>
      </ElFormItem>
      <ElFormItem label="标题">
        <ElInput v-model="title" maxlength="100" placeholder="一句话说清这条规则" />
      </ElFormItem>
      <ElFormItem label="说明（给 AI 看）">
        <ElInput v-model="content" type="textarea" :rows="3" maxlength="2000" placeholder="不写就用标题" />
      </ElFormItem>
      <ElFormItem v-for="p in paramSpecs" :key="p.key" :label="p.label">
        <ElInputNumber
          v-if="p.kind === 'number'"
          :model-value="typeof params[p.key] === 'number' ? (params[p.key] as number) : undefined"
          :min="0"
          controls-position="right"
          @update:model-value="v => setParam(p.key, v ?? null)"
        />
        <ElSwitch v-else-if="p.kind === 'bool'" :model-value="Boolean(params[p.key])" @update:model-value="v => setParam(p.key, v)" />
        <ElSelect
          v-else-if="p.kind === 'select'"
          :model-value="(params[p.key] as string) ?? ''"
          clearable
          @update:model-value="v => setParam(p.key, v)"
        >
          <ElOption v-for="o in p.options" :key="o" :label="OPTION_LABELS[o] ?? o" :value="o" />
        </ElSelect>
        <ElSelect
          v-else-if="p.kind === 'multi'"
          :model-value="Array.isArray(params[p.key]) ? (params[p.key] as string[]) : []"
          multiple
          @update:model-value="v => setParam(p.key, v)"
        >
          <ElOption v-for="o in p.options" :key="o" :label="OPTION_LABELS[o] ?? o" :value="o" />
        </ElSelect>
        <ElInput
          v-else-if="p.kind === 'list'"
          :model-value="listText(params[p.key])"
          @update:model-value="v => setList(p.key, v)"
        />
        <ElInput v-else :model-value="(params[p.key] as string) ?? ''" @update:model-value="v => setParam(p.key, v)" />
      </ElFormItem>
      <ElFormItem label="生效阶段">
        <ElCheckboxGroup v-model="chosenStages">
          <ElCheckbox v-for="s in props.stages" :key="s" :value="s">
            {{ AI_RULE_STAGE_LABELS[s] ?? s }}
          </ElCheckbox>
        </ElCheckboxGroup>
        <div class="text-12px text-[var(--el-text-color-secondary)]">
          不勾 = 按类型默认（{{ (typeInfo?.stages ?? []).map(s => AI_RULE_STAGE_LABELS[s]).join('、') || '所有阶段' }}）
        </div>
      </ElFormItem>
      <ElFormItem label="启用">
        <ElSwitch v-model="enabled" />
      </ElFormItem>
      <ElFormItem v-if="platform" label="强制">
        <ElSwitch v-model="mandatory" />
        <span class="ml-2 text-12px text-[var(--el-text-color-secondary)]">强制规则企业不能关闭；不强制的企业可以在自己的规则页关掉</span>
      </ElFormItem>
    </ElForm>
    <template #footer>
      <ElButton @click="emit('update:modelValue', false)">取消</ElButton>
      <ElButton type="primary" :loading="saving" :disabled="!title.trim()" @click="submit">保存</ElButton>
    </template>
  </ElDialog>
</template>
