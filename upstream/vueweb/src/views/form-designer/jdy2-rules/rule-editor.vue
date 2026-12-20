<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import {
  type FormRule,
  type FormRuleApplyOn,
  type FormRuleBound,
  type FormRuleConfig,
  type FormRuleDraft,
  type FormRuleField,
  type FormRuleOp,
  type FormRuleType,
  createFormRule,
  fetchRuleSourceFields,
  formRulesErrorMessage,
  updateFormRule,
} from '@/service/api/jdy2-form-rules';
import RuleValueInput from './rule-value-input.vue';
import {
  APPLY_ON_OPTIONS,
  OP_OPTIONS,
  PRESET_OPTIONS,
  RULE_TYPE_LABELS,
  RULE_TYPE_OPTIONS,
  fieldsOfKind,
  isDateField,
} from './rule-text';

/** 表单校验规则（Z2）：新增 / 编辑一条规则。字段只列已保存定义里的主表字段；最终合法性以服务端校验为准 */
defineOptions({ name: 'Jdy2RuleEditor' });

const props = defineProps<{
  systemId: number;
  columnId: number;
  fields: FormRuleField[];
  /** 编辑时传原规则；新增时为 null，类型取 type */
  rule: FormRule | null;
  type: FormRuleType;
}>();
const visible = defineModel<boolean>({ required: true });
const emit = defineEmits<{ saved: [rule: FormRule] }>();

type BoundKind = 'none' | 'value' | 'field';

interface Draft {
  type: FormRuleType;
  name: string;
  message: string;
  enabled: boolean;
  apply_on: FormRuleApplyOn[];
  fields: string[];
  include_drafts: boolean;
  field: string;
  minKind: BoundKind;
  minValue: string;
  minField: string;
  maxKind: BoundKind;
  maxValue: string;
  maxField: string;
  preset: string;
  regex: string;
  ignore_case: boolean;
  whenOn: boolean;
  whenField: string;
  whenOp: FormRuleOp;
  whenValue: string | number | Array<string | number> | null | undefined;
  target_field: string;
  op: FormRuleOp;
  value: string | number | Array<string | number> | null | undefined;
  dateOn: boolean;
  dateField: string;
  dateDays: number;
  dateMode: 'expired' | 'within';
  exempt_super_admin: boolean;
  lock_delete: boolean;
}

function blank(type: FormRuleType): Draft {
  return {
    type,
    name: '',
    message: '',
    enabled: true,
    apply_on: type === 'lock' ? ['update', 'import'] : ['create', 'update', 'import'],
    fields: [],
    include_drafts: false,
    field: '',
    minKind: 'none',
    minValue: '',
    minField: '',
    maxKind: 'none',
    maxValue: '',
    maxField: '',
    preset: 'mobile',
    regex: '',
    ignore_case: false,
    whenOn: type !== 'lock',
    whenField: '',
    whenOp: 'eq',
    whenValue: '',
    target_field: '',
    op: 'eq',
    value: '',
    dateOn: false,
    dateField: '',
    dateDays: 30,
    dateMode: 'within',
    exempt_super_admin: false,
    lock_delete: false,
  };
}

function boundKind(b: FormRuleBound | undefined): BoundKind {
  return b ? b.kind : 'none';
}

function fromRule(rule: FormRule): Draft {
  const d = blank(rule.type);
  const c: FormRuleConfig = rule.config ?? {};
  d.name = rule.name;
  d.message = rule.message;
  d.enabled = rule.enabled;
  d.apply_on = [...rule.apply_on];
  d.fields = [...(c.fields ?? [])];
  d.include_drafts = Boolean(c.include_drafts);
  d.field = c.field ?? '';
  d.minKind = boundKind(c.min);
  d.minValue = c.min?.kind === 'value' ? String(c.min.value ?? '') : '';
  d.minField = c.min?.kind === 'field' ? (c.min.field ?? '') : '';
  d.maxKind = boundKind(c.max);
  d.maxValue = c.max?.kind === 'value' ? String(c.max.value ?? '') : '';
  d.maxField = c.max?.kind === 'field' ? (c.max.field ?? '') : '';
  d.preset = c.preset ?? 'mobile';
  d.regex = c.regex ?? '';
  d.ignore_case = Boolean(c.ignore_case);
  d.whenOn = Boolean(c.when);
  d.whenField = c.when?.field ?? '';
  d.whenOp = c.when?.op ?? 'eq';
  d.whenValue = c.when?.value ?? '';
  d.target_field = c.target_field ?? '';
  d.op = (c.op as FormRuleOp) ?? 'eq';
  d.value = c.value ?? '';
  d.dateOn = Boolean(c.date);
  d.dateField = c.date?.field ?? '';
  d.dateDays = c.date?.days ?? 30;
  d.dateMode = c.date?.mode ?? 'within';
  d.exempt_super_admin = Boolean(c.exempt_super_admin);
  d.lock_delete = Boolean(c.lock_delete);
  return d;
}

const draft = reactive<Draft>(blank(props.type));
const errors = ref<Record<string, string>>({});
const saving = ref(false);
const sourceFields = ref<FormRuleField[]>([]);
const sourceLoading = ref(false);

const fieldMap = computed(() => new Map(props.fields.map(f => [f.code, f])));
const title = computed(() => `${props.rule ? '编辑' : '新增'}规则 · ${RULE_TYPE_LABELS[draft.type]}`);
const hint = computed(() => RULE_TYPE_OPTIONS.find(o => o.value === draft.type)?.hint ?? '');
const rangeField = computed(() => fieldMap.value.get(draft.field));
const rangeIsDate = computed(() => isDateField(rangeField.value));
const rangeRefFields = computed(() =>
  fieldsOfKind(props.fields, 'range').filter(f => f.code !== draft.field && isDateField(f) === rangeIsDate.value),
);

watch(
  () => visible.value,
  v => {
    if (!v) return;
    Object.assign(draft, props.rule ? fromRule(props.rule) : blank(props.type));
    errors.value = {};
    sourceFields.value = [];
    if (draft.type === 'ref_precondition' && draft.field) loadSourceFields();
  },
  { immediate: true },
);

async function loadSourceFields() {
  if (!draft.field) return;
  sourceLoading.value = true;
  try {
    const res = await fetchRuleSourceFields({ systemId: props.systemId, columnId: props.columnId }, draft.field);
    sourceFields.value = res.fields ?? [];
  } catch (e) {
    sourceFields.value = [];
    ElMessage.warning(formRulesErrorMessage(e, '读取被关联表单的字段失败'));
  } finally {
    sourceLoading.value = false;
  }
}

function onRefFieldChange() {
  draft.target_field = '';
  loadSourceFields();
}

const targetField = computed(() => sourceFields.value.find(f => f.code === draft.target_field));

function bound(kind: BoundKind, value: string, field: string): FormRuleBound | undefined {
  if (kind === 'value' && value.trim() !== '') return { kind: 'value', value: value.trim() };
  if (kind === 'field' && field) return { kind: 'field', field };
  return undefined;
}

function buildConfig(): FormRuleConfig {
  switch (draft.type) {
    case 'unique':
      return { fields: draft.fields, include_drafts: draft.include_drafts };
    case 'range':
      return {
        field: draft.field,
        min: bound(draft.minKind, draft.minValue, draft.minField),
        max: bound(draft.maxKind, draft.maxValue, draft.maxField),
      };
    case 'pattern':
      return draft.preset === 'custom'
        ? { field: draft.field, preset: 'custom', regex: draft.regex, ignore_case: draft.ignore_case }
        : { field: draft.field, preset: draft.preset as FormRuleConfig['preset'] };
    case 'required_if':
      return { when: { field: draft.whenField, op: draft.whenOp, value: draft.whenValue }, fields: draft.fields };
    case 'ref_precondition':
      return { field: draft.field, target_field: draft.target_field, op: draft.op, value: draft.value };
    case 'lock':
      return {
        when: draft.whenOn ? { field: draft.whenField, op: draft.whenOp, value: draft.whenValue } : undefined,
        date: draft.dateOn ? { field: draft.dateField, days: Number(draft.dateDays) || 0, mode: draft.dateMode } : undefined,
        fields: draft.fields,
        exempt_super_admin: draft.exempt_super_admin,
        lock_delete: draft.lock_delete,
      };
    default:
      return {};
  }
}

function payload(): FormRuleDraft {
  return {
    type: draft.type,
    name: draft.name.trim(),
    message: draft.message.trim(),
    enabled: draft.enabled,
    apply_on: draft.apply_on,
    config: buildConfig(),
  };
}

function err(key: string): string {
  return errors.value[key] ?? '';
}

async function save() {
  if (draft.type === 'lock' && !draft.whenOn && !draft.dateOn) {
    errors.value = { 'config.when': '请至少设置一个锁定条件' };
    return;
  }
  saving.value = true;
  errors.value = {};
  try {
    const scope = { systemId: props.systemId, columnId: props.columnId };
    const res = props.rule ? await updateFormRule(scope, props.rule.id, payload()) : await createFormRule(scope, payload());
    ElMessage.success('规则已保存');
    emit('saved', res.rule);
    visible.value = false;
  } catch (e) {
    const data = (e as { response?: { data?: { data?: { errors?: Record<string, string> } } } })?.response?.data;
    const map = data?.data?.errors;
    if (map && typeof map === 'object' && !Array.isArray(map)) errors.value = map;
    ElMessage.error(formRulesErrorMessage(e, '保存失败'));
  } finally {
    saving.value = false;
  }
}

const applyOnOptions = computed(() =>
  draft.type === 'lock' ? APPLY_ON_OPTIONS.filter(o => o.value !== 'create') : APPLY_ON_OPTIONS,
);
const whenField = computed(() => fieldMap.value.get(draft.whenField));
</script>

<template>
  <ElDialog v-model="visible" :title="title" width="620px" append-to-body destroy-on-close :close-on-click-modal="false">
    <p class="jdy2-rule-editor__hint">{{ hint }}</p>
    <ElForm label-width="108px" label-position="right" class="jdy2-rule-editor">
      <ElFormItem label="规则名称" :error="err('name')">
        <ElInput v-model="draft.name" maxlength="100" placeholder="可选，便于在列表里辨认" />
      </ElFormItem>

      <!-- 唯一 -->
      <template v-if="draft.type === 'unique'">
        <ElFormItem label="唯一字段" required :error="err('config.fields')">
          <ElSelect v-model="draft.fields" multiple :multiple-limit="3" filterable placeholder="选择 1–3 个字段，组合不能重复" class="w-full">
            <ElOption v-for="f in fieldsOfKind(fields, 'unique')" :key="f.code" :label="f.label" :value="f.code" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="">
          <ElCheckbox v-model="draft.include_drafts">草稿也参与查重</ElCheckbox>
          <span class="jdy2-rule-editor__tip">比较时忽略首尾空格、全角半角和英文大小写；空值不参与</span>
        </ElFormItem>
      </template>

      <!-- 范围 -->
      <template v-if="draft.type === 'range'">
        <ElFormItem label="字段" required :error="err('config.field')">
          <ElSelect v-model="draft.field" filterable placeholder="数字或日期字段" class="w-full">
            <ElOption v-for="f in fieldsOfKind(fields, 'range')" :key="f.code" :label="f.label" :value="f.code" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem
          v-for="end in (['min', 'max'] as const)"
          :key="end"
          :label="end === 'min' ? (rangeIsDate ? '不早于' : '最小值') : (rangeIsDate ? '不晚于' : '最大值')"
          :error="err(`config.${end}`) || err(`config.${end}.value`) || err(`config.${end}.field`)"
        >
          <div class="jdy2-rule-editor__row">
            <ElSelect v-if="end === 'min'" v-model="draft.minKind" class="!w-120px">
              <ElOption label="不限" value="none" />
              <ElOption label="固定值" value="value" />
              <ElOption label="其他字段" value="field" />
            </ElSelect>
            <ElSelect v-else v-model="draft.maxKind" class="!w-120px">
              <ElOption label="不限" value="none" />
              <ElOption label="固定值" value="value" />
              <ElOption label="其他字段" value="field" />
            </ElSelect>
            <template v-if="(end === 'min' ? draft.minKind : draft.maxKind) === 'value'">
              <ElDatePicker
                v-if="rangeIsDate && end === 'min'"
                v-model="draft.minValue"
                type="date"
                value-format="YYYY-MM-DD"
                placeholder="日期"
              />
              <ElDatePicker
                v-else-if="rangeIsDate"
                v-model="draft.maxValue"
                type="date"
                value-format="YYYY-MM-DD"
                placeholder="日期"
              />
              <ElInput v-else-if="end === 'min'" v-model="draft.minValue" placeholder="数字" />
              <ElInput v-else v-model="draft.maxValue" placeholder="数字" />
            </template>
            <template v-else-if="(end === 'min' ? draft.minKind : draft.maxKind) === 'field'">
              <ElSelect v-if="end === 'min'" v-model="draft.minField" filterable placeholder="选择字段" class="flex-1">
                <ElOption v-for="f in rangeRefFields" :key="f.code" :label="f.label" :value="f.code" />
              </ElSelect>
              <ElSelect v-else v-model="draft.maxField" filterable placeholder="选择字段" class="flex-1">
                <ElOption v-for="f in rangeRefFields" :key="f.code" :label="f.label" :value="f.code" />
              </ElSelect>
            </template>
          </div>
        </ElFormItem>
      </template>

      <!-- 文本格式 -->
      <template v-if="draft.type === 'pattern'">
        <ElFormItem label="字段" required :error="err('config.field')">
          <ElSelect v-model="draft.field" filterable placeholder="文本字段" class="w-full">
            <ElOption v-for="f in fieldsOfKind(fields, 'pattern')" :key="f.code" :label="f.label" :value="f.code" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="格式" required :error="err('config.preset')">
          <ElSelect v-model="draft.preset" class="w-full">
            <ElOption v-for="p in PRESET_OPTIONS" :key="p.value" :label="p.label" :value="p.value" />
          </ElSelect>
        </ElFormItem>
        <template v-if="draft.preset === 'custom'">
          <ElFormItem label="正则" required :error="err('config.regex')">
            <ElInput v-model="draft.regex" maxlength="200" show-word-limit placeholder="例如 ^[A-Z]{2}\d{6}$（不用写两端的 /）" />
          </ElFormItem>
          <ElFormItem label="">
            <ElCheckbox v-model="draft.ignore_case">忽略大小写</ElCheckbox>
            <span class="jdy2-rule-editor__tip">过于复杂、可能卡顿的正则会被拒绝保存</span>
          </ElFormItem>
        </template>
      </template>

      <!-- 条件（条件必填 / 锁定） -->
      <template v-if="draft.type === 'required_if' || draft.type === 'lock'">
        <ElFormItem v-if="draft.type === 'lock'" label="字段条件">
          <ElSwitch v-model="draft.whenOn" />
        </ElFormItem>
        <ElFormItem v-if="draft.whenOn" label="当" :error="err('config.when') || err('config.when.field') || err('config.when.op') || err('config.when.value')">
          <div class="jdy2-rule-editor__row">
            <ElSelect v-model="draft.whenField" filterable placeholder="字段" class="flex-1">
              <ElOption v-for="f in fieldsOfKind(fields, 'condition')" :key="f.code" :label="f.label" :value="f.code" />
            </ElSelect>
            <ElSelect v-model="draft.whenOp" class="!w-150px">
              <ElOption v-for="o in OP_OPTIONS" :key="o.value" :label="o.label" :value="o.value" />
            </ElSelect>
            <div class="flex-1">
              <RuleValueInput v-model="draft.whenValue" :field="whenField" :op="draft.whenOp" />
            </div>
          </div>
        </ElFormItem>
      </template>

      <template v-if="draft.type === 'required_if'">
        <ElFormItem label="则必填" required :error="err('config.fields')">
          <ElSelect v-model="draft.fields" multiple filterable placeholder="选择必填的字段" class="w-full">
            <ElOption
              v-for="f in fields.filter(x => x.code !== draft.whenField)"
              :key="f.code"
              :label="f.label"
              :value="f.code"
            />
          </ElSelect>
        </ElFormItem>
      </template>

      <!-- 关联前置 -->
      <template v-if="draft.type === 'ref_precondition'">
        <ElFormItem label="选择数据字段" required :error="err('config.field')">
          <ElSelect v-model="draft.field" filterable placeholder="本表单的「选择数据」字段" class="w-full" @change="onRefFieldChange">
            <ElOption
              v-for="f in fieldsOfKind(fields, 'select_data')"
              :key="f.code"
              :label="f.source_name ? `${f.label}（关联：${f.source_name}）` : f.label"
              :value="f.code"
            />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="关联记录的" required :error="err('config.target_field') || err('config.op') || err('config.value')">
          <div class="jdy2-rule-editor__row">
            <ElSelect v-model="draft.target_field" v-loading="sourceLoading" filterable placeholder="被关联表单的字段" class="flex-1">
              <ElOption v-for="f in sourceFields" :key="f.code" :label="f.label" :value="f.code" />
            </ElSelect>
            <ElSelect v-model="draft.op" class="!w-150px">
              <ElOption v-for="o in OP_OPTIONS" :key="o.value" :label="o.label" :value="o.value" />
            </ElSelect>
            <div class="flex-1">
              <RuleValueInput v-model="draft.value" :field="targetField" :op="draft.op" />
            </div>
          </div>
        </ElFormItem>
      </template>

      <!-- 锁定 -->
      <template v-if="draft.type === 'lock'">
        <ElFormItem label="日期条件">
          <ElSwitch v-model="draft.dateOn" />
        </ElFormItem>
        <ElFormItem v-if="draft.dateOn" label="" :error="err('config.date.field') || err('config.date.days') || err('config.date.mode')">
          <div class="jdy2-rule-editor__row">
            <ElSelect v-model="draft.dateField" filterable placeholder="日期字段" class="flex-1">
              <ElOption v-for="f in fieldsOfKind(fields, 'date')" :key="f.code" :label="f.label" :value="f.code" />
            </ElSelect>
            <span>起</span>
            <ElInputNumber v-model="draft.dateDays" :min="0" :max="3650" controls-position="right" class="!w-110px" />
            <ElSelect v-model="draft.dateMode" class="!w-130px">
              <ElOption label="天内锁定" value="within" />
              <ElOption label="天后锁定" value="expired" />
            </ElSelect>
          </div>
        </ElFormItem>
        <ElFormItem label="锁定范围" :error="err('config.fields')">
          <ElSelect v-model="draft.fields" multiple filterable placeholder="留空 = 整条记录不可编辑" class="w-full">
            <ElOption v-for="f in fields" :key="f.code" :label="f.label" :value="f.code" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="">
          <ElCheckbox v-model="draft.lock_delete">同时禁止删除</ElCheckbox>
          <ElCheckbox v-model="draft.exempt_super_admin">企业超管不受限</ElCheckbox>
        </ElFormItem>
      </template>

      <ElFormItem label="提示文案" :error="err('message')">
        <ElInput v-model="draft.message" maxlength="200" placeholder="留空使用默认提示" />
      </ElFormItem>
      <ElFormItem label="生效场景" :error="err('apply_on')">
        <ElCheckboxGroup v-model="draft.apply_on">
          <ElCheckbox v-for="o in applyOnOptions" :key="o.value" :value="o.value">{{ o.label }}</ElCheckbox>
        </ElCheckboxGroup>
      </ElFormItem>
      <ElFormItem label="启用">
        <ElSwitch v-model="draft.enabled" />
      </ElFormItem>
    </ElForm>
    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton type="primary" :loading="saving" @click="save">保存</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped>
.jdy2-rule-editor__hint {
  margin: 0 0 12px;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

.jdy2-rule-editor__row {
  display: flex;
  width: 100%;
  align-items: center;
  gap: 8px;
}

.jdy2-rule-editor__tip {
  margin-left: 12px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>
