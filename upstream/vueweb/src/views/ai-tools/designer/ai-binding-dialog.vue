<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDialog, ElEmpty, ElInput, ElMessage, ElOption, ElRadioButton, ElRadioGroup, ElSelect, ElSwitch, ElTag, ElCheckbox } from 'element-plus';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import { AI_TOOL_CATEGORY_LABELS, type AiParamSpec, type AiTool, fetchAiTools, isJudgementParam, toolErrorMessage } from '@/service/api/ai-tools';
import {
  AI_BINDING_CONTEXT_KEYS,
  AI_BINDING_TRIGGERS,
  type AiBinding,
  type AiBindingConfirm,
  type AiBindingInputSource,
  type AiBindingOutput,
  type AiBindingTrigger,
  type AiBindingWriteMode,
  carryCandidates,
  createAiBindingId,
  fieldCanFeedParam,
  fieldCanReceiveParam,
  fieldInputParamType,
  flattenFields,
  matchTableColumns,
  ownerSubformId,
  tableColumnCandidates,
} from '../shared/binding';
import { extName } from '@/utils/ext-name';
import NoSecret from '../shared/no-secret.vue';

/**
 * 「把一个 AI 小工具挂到这个字段上」的向导：选工具 → 入参从哪来 → 出参填到哪 → 触发与确认方式。
 */

defineOptions({ name: 'AiBindingDialog' });

const props = defineProps<{
  visible: boolean;
  field: FieldSchema;
  allFields: FieldSchema[];
  /** 编辑已有绑定；新建时为 null */
  binding: AiBinding | null;
}>();

const emit = defineEmits<{
  (e: 'update:visible', v: boolean): void;
  (e: 'save', binding: AiBinding): void;
}>();

const step = ref<1 | 2>(1);
const loading = ref(false);
const tools = ref<AiTool[]>([]);
const keyword = ref('');
const selected = ref<AiTool | null>(null);

const label = ref('');
const trigger = ref<AiBindingTrigger>('button');
const confirm = ref<AiBindingConfirm>('preview');
const pinVersion = ref(false);
const extraRules = ref('');
const inputs = ref<Record<string, { source: AiBindingInputSource; fieldId?: string; value?: string }>>({});
const outputs = ref<AiBindingOutput[]>([]);

const isUploadField = computed(() => props.field.type === 'image_upload' || props.field.type === 'attachment');
const triggerOptions = computed(() => AI_BINDING_TRIGGERS.filter((t) => t.value !== 'auto_on_upload' || isUploadField.value));
const triggerHint = computed(() => AI_BINDING_TRIGGERS.find((t) => t.value === trigger.value)?.hint ?? '');
/** 只提示不改值时不需要出参映射（固定出参工具）；动态出参工具仍要勾字段告诉 AI 看哪些 */
const outputsOptional = computed(() => confirm.value === 'notify' && !definition.value?.dynamic_outputs);

/** 哪些入参类型能让填表人运行时手敲 */
const PROMPTABLE = ['text', 'long_text', 'number', 'enum', 'multi_enum', 'boolean', 'date', 'datetime'];
/** 哪些入参类型能喂上下文（都是字符串） */
const CONTEXTABLE = ['text', 'long_text', 'date', 'datetime'];
const selfParamType = computed(() => fieldInputParamType(props.field));
const mySubform = computed(() => ownerSubformId(props.allFields, props.field.id));

const filteredTools = computed(() => {
  const k = keyword.value.trim().toLowerCase();
  return tools.value.filter((t) => !k || t.name.toLowerCase().includes(k) || t.description.toLowerCase().includes(k));
});

const definition = computed(() => selected.value?.definition ?? null);

/** 候选来源字段：本字段除外；子表内的字段只能喂同一子表或主表 */
function sourceCandidates(spec: AiParamSpec): FieldSchema[] {
  return flattenFields(props.allFields).filter((f) => {
    if (f.id === props.field.id) return false;
    if (f.type === 'tabs' || f.type === 'divider') return false;
    const owner = ownerSubformId(props.allFields, f.id);
    if (owner && owner !== mySubform.value) return false;
    return fieldCanFeedParam(f, spec.type);
  });
}

/**
 * 候选目标字段：本字段除外；同一子表的列，或主表字段；明细表只接 table 类出参。
 * 本字段在子表里时，可以往别的明细表里加行（比如「现场照片」这一行识别出的隐患加到「隐患明细」），不能往自己所在的子表里加。
 */
const targetCandidates = computed<FieldSchema[]>(() =>
  flattenFields(props.allFields).filter((f) => {
    if (f.id === props.field.id) return false;
    if (f.type === 'tabs' || f.type === 'divider' || f.type === 'query' || f.type === 'serial_number') return false;
    const owner = ownerSubformId(props.allFields, f.id);
    if (owner && owner !== mySubform.value) return false;
    if (f.type === 'subform' && f.id === mySubform.value) return false;
    return true;
  }),
);

function targetLabel(f: FieldSchema): string {
  const owner = ownerSubformId(props.allFields, f.id);
  if (!owner) return f.label || f.id;
  const sub = flattenFields(props.allFields).find((x) => x.id === owner);
  return `${sub?.label || '子表'} · ${f.label || f.id}`;
}

/** 固定出参：某出参可选的目标 */
function targetsFor(spec: AiParamSpec): FieldSchema[] {
  return targetCandidates.value.filter((f) => fieldCanReceiveParam(f, spec.type));
}

/** 动态出参：可勾选的目标（任何能当出参的字段；成员 / 部门按姓名对通讯录） */
const dynamicTargets = computed(() =>
  targetCandidates.value.filter((f) =>
    [
      'input_text',
      'textarea',
      'rich_text',
      'number',
      'date_time',
      'radio',
      'select',
      'checkbox',
      'multi_select',
      'subform',
      'member_picker',
      'member_multi',
      'department_picker',
      'department_multi',
    ].includes(f.type),
  ),
);

const WRITE_MODES: { value: AiBindingWriteMode; label: string }[] = [
  { value: 'fill_empty', label: '只填空值' },
  { value: 'overwrite', label: '覆盖' },
  { value: 'append', label: '追加' },
];

async function load() {
  loading.value = true;
  try {
    const { tools: list } = await fetchAiTools();
    tools.value = list.filter((t) => t.status === 'published' && t.definition);
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, `加载${extName.item}失败`));
  } finally {
    loading.value = false;
  }
}

function resetFrom(b: AiBinding | null) {
  step.value = b ? 2 : 1;
  label.value = b?.label ?? '';
  trigger.value = b?.trigger ?? 'button';
  confirm.value = b?.confirm ?? 'preview';
  extraRules.value = b?.extraRules ?? '';
  pinVersion.value = Boolean(b?.toolVersion);
  inputs.value = b ? { ...b.inputs } : {};
  outputs.value = b ? b.outputs.map((o) => ({ ...o })) : [];
  selected.value = b ? (tools.value.find((t) => t.id === b.toolId) ?? null) : null;
  ensureInputKeys();
}

/** 工具升级后多出来的入参要有默认来源，模板里才不会读到 undefined */
function ensureInputKeys() {
  const def = selected.value?.definition;
  if (!def) return;
  const next = { ...inputs.value };
  for (const spec of def.inputs) {
    if (!next[spec.key]) next[spec.key] = { source: spec.type === 'json' ? 'record' : 'field' };
  }
  inputs.value = next;
}

watch(
  () => props.visible,
  async (v) => {
    if (!v) return;
    await load();
    resetFrom(props.binding);
    if (props.binding && !selected.value) {
      ElMessage.warning(`原来绑定的${extName.tool}已不存在或未发布，请重新选择`);
      step.value = 1;
    }
  },
  { immediate: true },
);

/** 工具含判断类出参（定级、定性）：升级可能改变判断口径，默认锁版本（业务方案 §7.4） */
function toolHasJudgement(tool: AiTool | null): boolean {
  if (!tool) return false;
  if (typeof tool.has_judgement === 'boolean') return tool.has_judgement;
  return (tool.definition?.outputs ?? []).some((p) => isJudgementParam(p));
}

const hasJudgement = computed(() => toolHasJudgement(selected.value));

/** 编辑旧绑定时：钉死的版本落后于工具当前版本 */
const newerVersion = computed(() => {
  const pinned = props.binding?.toolVersion;
  const cur = selected.value?.version ?? 0;
  return pinned && cur > pinned && props.binding?.toolId === selected.value?.id ? cur : null;
});

function pick(tool: AiTool) {
  selected.value = tool;
  pinVersion.value = toolHasJudgement(tool);
  const def = tool.definition;
  if (!def) return;
  // 入参默认值：第一个本字段能喂的入参 ← 本字段；json ← 整张表单；其它留空
  const next: typeof inputs.value = {};
  let selfUsed = false;
  for (const spec of def.inputs) {
    if (spec.type === 'json') {
      next[spec.key] = { source: 'record' };
    } else if (!selfUsed && selfParamType.value && fieldCanFeedParam(props.field, spec.type)) {
      next[spec.key] = { source: 'self' };
      selfUsed = true;
    } else {
      next[spec.key] = { source: 'field' };
    }
  }
  inputs.value = next;
  // 出参默认：固定出参按名称相同自动对上
  if (!def.dynamic_outputs) {
    outputs.value = def.outputs
      .map((spec) => {
        const hit = targetsFor(spec).find((f) => (f.label || '').trim() === spec.label.trim());
        return hit ? newFixedOutput(spec, hit) : null;
      })
      .filter((x): x is AiBindingOutput => Boolean(x));
  } else {
    outputs.value = [];
  }
  // 默认触发 / 确认：检查类工具 → 提交前体检、只提示；上传字段 + 识别类 → 上传完自动
  if (tool.category === 'check') {
    trigger.value = 'before_submit';
    confirm.value = 'notify';
  } else {
    trigger.value = isUploadField.value && (tool.category === 'recognize' || tool.category === 'extract') ? 'auto_on_upload' : 'button';
    confirm.value = 'preview';
  }
  step.value = 2;
}

function isDynamicChecked(fieldId: string): boolean {
  return outputs.value.some((o) => o.targetFieldId === fieldId);
}

function toggleDynamic(fieldId: string, on: boolean) {
  if (on) {
    if (isDynamicChecked(fieldId)) return;
    const idx = outputs.value.length + 1;
    outputs.value = [...outputs.value, { paramKey: `o${idx}_${Math.random().toString(36).slice(2, 6)}`, targetFieldId: fieldId, mode: 'fill_empty' }];
  } else {
    outputs.value = outputs.value.filter((o) => o.targetFieldId !== fieldId);
  }
}

function fixedTarget(paramKey: string): string {
  return outputs.value.find((o) => o.paramKey === paramKey)?.targetFieldId ?? '';
}

/** 一个固定出参新选了目标：明细表 → 子表时，列按名称先对好，缺省是「追加」（子表里已有的行留着） */
function newFixedOutput(spec: AiParamSpec, target: FieldSchema): AiBindingOutput {
  if (spec.type === 'table' && target.type === 'subform') {
    return { paramKey: spec.key, targetFieldId: target.id, mode: 'append', columns: matchTableColumns(spec, target) };
  }
  return { paramKey: spec.key, targetFieldId: target.id, mode: 'fill_empty' };
}

function setFixedTarget(paramKey: string, fieldId: string) {
  const rest = outputs.value.filter((o) => o.paramKey !== paramKey);
  const spec = definition.value?.outputs.find((p) => p.key === paramKey);
  const target = fieldId ? targetCandidates.value.find((f) => f.id === fieldId) : undefined;
  if (!spec || !target) {
    outputs.value = rest;
    return;
  }
  const prev = outputs.value.find((o) => o.paramKey === paramKey);
  const next = newFixedOutput(spec, target);
  // 换目标时写入方式沿用原来选的；明细表换了子表，列要重新对
  outputs.value = [...rest, prev && !next.columns ? { ...next, mode: prev.mode } : next];
}

// ---- 明细表 → 子表：一列一列对 ----

/** 这个明细表出参选中的子表；没选或不是子表返回 null */
function tableTarget(spec: AiParamSpec): FieldSchema | null {
  if (spec.type !== 'table') return null;
  const id = fixedTarget(spec.key);
  const target = id ? targetCandidates.value.find((f) => f.id === id) : undefined;
  return target && target.type === 'subform' ? target : null;
}

/** 现在生效的列对应（老绑定没存过的，按列名相同现算） */
function columnsOf(spec: AiParamSpec): Record<string, string> {
  const o = outputs.value.find((x) => x.paramKey === spec.key);
  const target = tableTarget(spec);
  if (!o || !target) return {};
  return o.columns ?? matchTableColumns(spec, target);
}

/** 某一列可选的子表字段：类型接得住的，别的列已经占用的不再出现 */
function columnOptions(spec: AiParamSpec, col: AiParamSpec): FieldSchema[] {
  const target = tableTarget(spec);
  if (!target) return [];
  const map = columnsOf(spec);
  const taken = new Set(Object.entries(map).filter(([k]) => k !== col.key).map(([, v]) => v));
  return tableColumnCandidates(col, target).filter((c) => !taken.has(c.id));
}

function setColumn(spec: AiParamSpec, colKey: string, fieldId: string) {
  const map = Object.fromEntries(Object.entries(columnsOf(spec)).filter(([k]) => k !== colKey));
  if (fieldId) map[colKey] = fieldId;
  outputs.value = outputs.value.map((o) => (o.paramKey === spec.key ? { ...o, columns: map } : o));
}

/** 「每一行带上本字段」可选的子表字段：控件类型和本字段一样、还没被上面的列占用的 */
function carryOptions(spec: AiParamSpec): FieldSchema[] {
  const target = tableTarget(spec);
  if (!target) return [];
  const taken = new Set(Object.values(columnsOf(spec)));
  return carryCandidates(props.field, target).filter((c) => !taken.has(c.id));
}

function carryOf(spec: AiParamSpec): string {
  const id = outputs.value.find((o) => o.paramKey === spec.key)?.carrySelfTo ?? '';
  return carryOptions(spec).some((c) => c.id === id) ? id : '';
}

function setCarry(spec: AiParamSpec, fieldId: string) {
  outputs.value = outputs.value.map((o) => {
    if (o.paramKey !== spec.key) return o;
    const next = { ...o };
    if (fieldId) next.carrySelfTo = fieldId;
    else delete next.carrySelfTo;
    return next;
  });
}

function modeOf(paramKey: string): AiBindingWriteMode {
  return outputs.value.find((o) => o.paramKey === paramKey)?.mode ?? 'fill_empty';
}

function setMode(paramKey: string, mode: AiBindingWriteMode) {
  outputs.value = outputs.value.map((o) => (o.paramKey === paramKey ? { ...o, mode } : o));
}

function modeOfTarget(fieldId: string): AiBindingWriteMode {
  return outputs.value.find((o) => o.targetFieldId === fieldId)?.mode ?? 'fill_empty';
}

function setModeOfTarget(fieldId: string, mode: AiBindingWriteMode) {
  outputs.value = outputs.value.map((o) => (o.targetFieldId === fieldId ? { ...o, mode } : o));
}

const problems = computed<string[]>(() => {
  const def = definition.value;
  if (!def || !selected.value) return [`请先选择${extName.tool}`];
  const out: string[] = [];
  for (const spec of def.inputs) {
    const cfg = inputs.value[spec.key];
    if (!spec.required) continue;
    if (!cfg) out.push(`入参「${spec.label}」没有来源`);
    else if (cfg.source === 'field' && !cfg.fieldId) out.push(`入参「${spec.label}」还没选字段`);
    else if (cfg.source === 'const' && !(cfg.value ?? '').trim()) out.push(`入参「${spec.label}」固定值为空`);
    else if (cfg.source === 'context' && !cfg.value) out.push(`入参「${spec.label}」还没选上下文项`);
    else if (cfg.source === 'self' && selfParamType.value && !fieldCanFeedParam(props.field, spec.type)) out.push(`本字段不能作为「${spec.label}」`);
  }
  if (!outputs.value.length && !outputsOptional.value) out.push(def.dynamic_outputs ? '至少勾一个要让 AI 看的字段' : '至少选一个要填写的字段');
  if (!def.dynamic_outputs) {
    for (const spec of def.outputs) {
      const target = tableTarget(spec);
      if (target && !Object.keys(columnsOf(spec)).length) out.push(`「${spec.label}」还没有选要填到「${target.label || '明细表'}」的哪几列`);
    }
  }
  if (trigger.value === 'auto_on_upload' && !isUploadField.value) out.push('「上传完自动」只能用在图片 / 附件字段');
  if (trigger.value === 'on_blur' && !Object.values(inputs.value).some((c) => c.source === 'self')) out.push('「填完离开时」触发要有一个入参来自本字段');
  if (extraRules.value.length > 1000) out.push('补充要求最多 1000 字');
  return out;
});

/** 存之前把明细表的列对应定下来（老绑定现算的那份也存上），不再适用的「带上本字段」去掉 */
function finalOutput(o: AiBindingOutput): AiBindingOutput {
  const spec = definition.value?.dynamic_outputs ? undefined : definition.value?.outputs.find((p) => p.key === o.paramKey);
  const next: AiBindingOutput = { paramKey: o.paramKey, targetFieldId: o.targetFieldId, mode: o.mode };
  if (spec && tableTarget(spec)) {
    next.columns = { ...columnsOf(spec) };
    const carry = carryOf(spec);
    if (carry) next.carrySelfTo = carry;
  }
  return next;
}

function save() {
  if (problems.value.length || !selected.value) {
    ElMessage.warning(problems.value[0] ?? '配置不完整');
    return;
  }
  const b: AiBinding = {
    id: props.binding?.id ?? createAiBindingId(),
    toolId: selected.value.id,
    toolVersion: pinVersion.value ? selected.value.version : null,
    toolName: selected.value.name,
    label: label.value.trim() || undefined,
    trigger: trigger.value,
    confirm: confirm.value,
    inputs: { ...inputs.value },
    outputs: outputs.value.map((o) => finalOutput(o)),
    extraRules: extraRules.value.trim() || undefined,
  };
  emit('save', b);
  emit('update:visible', false);
}
</script>

<template>
  <ElDialog
    :model-value="visible"
    :title="binding ? `编辑${extName.one}绑定` : `挂一个${extName.one}`"
    width="760px"
    append-to-body
    destroy-on-close
    class="ai-binding-dialog"
    @update:model-value="(v: boolean) => emit('update:visible', v)"
  >
    <!-- 第 1 步：选工具 -->
    <div v-if="step === 1" class="abd-step">
      <div class="abd-toolbar">
        <ElInput v-model="keyword" :placeholder="`搜索${extName.tool}名称 / 说明`" clearable style="width: 280px" />
        <ElButton text type="primary" @click="$router.push({ name: 'ai-tools' as never })">去{{ extName.place }}创建 →</ElButton>
      </div>
      <div v-loading="loading" class="abd-tools">
        <ElEmpty v-if="!loading && !filteredTools.length" :description="`还没有已发布的${extName.item}，先到「${extName.center}」里从模板创建一个`" />
        <div v-for="t in filteredTools" :key="t.id" class="abd-tool" @click="pick(t)">
          <div class="abd-tool__head">
            <span class="abd-tool__name">{{ t.name }}</span>
            <ElTag size="small" effect="plain">{{ AI_TOOL_CATEGORY_LABELS[t.category] ?? t.category }}</ElTag>
            <ElTag size="small" type="info" effect="plain">v{{ t.version }}</ElTag>
          </div>
          <div class="abd-tool__desc">{{ t.description }}</div>
          <div class="abd-tool__io">
            <span>入参：{{ t.inputs.map((p) => p.label).join('、') || '—' }}</span>
            <span>出参：{{ t.dynamic_outputs ? '由目标字段决定' : t.outputs.map((p) => p.label).join('、') }}</span>
          </div>
        </div>
      </div>
    </div>

    <!-- 第 2 步：入参 / 出参 / 触发 -->
    <div v-else-if="selected && definition" class="abd-step">
      <div class="abd-selected">
        <div>
          <span class="abd-tool__name">{{ selected.name }}</span>
          <ElTag size="small" type="info" effect="plain" class="ml-6px">v{{ selected.version }}</ElTag>
          <span class="abd-selected__desc">{{ selected.description }}</span>
        </div>
        <ElButton text size="small" @click="step = 1">换一个</ElButton>
      </div>

      <h4 class="abd-h">入参从哪来</h4>
      <div v-for="spec in definition.inputs" :key="spec.key" class="abd-row">
        <div class="abd-row__label">
          {{ spec.label }}
          <span v-if="spec.required" class="abd-required">*</span>
          <div class="abd-row__hint">{{ spec.description || spec.type }}</div>
        </div>
        <div class="abd-row__ctrl">
          <ElRadioGroup v-model="inputs[spec.key].source" size="small">
            <ElRadioButton v-if="fieldCanFeedParam(field, spec.type)" value="self">本字段</ElRadioButton>
            <ElRadioButton value="field">其它字段</ElRadioButton>
            <ElRadioButton v-if="!['image', 'images', 'file', 'files', 'table', 'json'].includes(spec.type)" value="const">固定值</ElRadioButton>
            <ElRadioButton v-if="spec.type === 'json' || spec.type === 'long_text'" value="record">整张表单</ElRadioButton>
            <ElRadioButton v-if="CONTEXTABLE.includes(spec.type)" value="context">上下文</ElRadioButton>
            <ElRadioButton v-if="PROMPTABLE.includes(spec.type)" value="prompt">运行时输入</ElRadioButton>
          </ElRadioGroup>
          <ElSelect
            v-if="inputs[spec.key].source === 'field'"
            v-model="inputs[spec.key].fieldId"
            placeholder="选择字段"
            size="small"
            filterable
            class="abd-row__select"
          >
            <ElOption v-for="f in sourceCandidates(spec)" :key="f.id" :label="targetLabel(f)" :value="f.id" />
          </ElSelect>
          <ElInput v-if="inputs[spec.key].source === 'const'" v-model="inputs[spec.key].value" size="small" placeholder="固定内容" class="abd-row__select" />
          <ElSelect v-if="inputs[spec.key].source === 'context'" v-model="inputs[spec.key].value" placeholder="选一项" size="small" class="abd-row__select">
            <ElOption v-for="c in AI_BINDING_CONTEXT_KEYS" :key="c.value" :label="c.label" :value="c.value" />
          </ElSelect>
          <span v-if="inputs[spec.key].source === 'prompt'" class="abd-row__hint">点按钮 / 提交时先弹窗让填表人输入这一项</span>
        </div>
      </div>

      <h4 class="abd-h">{{ confirm === 'notify' ? '让 AI 检查哪些字段' : '结果填到哪些字段' }}</h4>
      <ElAlert v-if="outputsOptional" type="info" :closable="false" show-icon class="mb-8px">
        「只提示不改值」：{{ extName.tool }}的全部出参只在结果卡里给人看，不写任何字段；下面可以不选。
      </ElAlert>
      <template v-if="definition.dynamic_outputs">
        <ElAlert type="info" :closable="false" show-icon class="mb-8px">
          这个{{ extName.tool }}的出参由你勾选的字段决定：勾哪些，AI 就从资料里提取哪些。选项类字段只会从它的选项里挑。
        </ElAlert>
        <div v-for="f in dynamicTargets" :key="f.id" class="abd-target">
          <ElCheckbox :model-value="isDynamicChecked(f.id)" @change="(v: unknown) => toggleDynamic(f.id, Boolean(v))">
            {{ targetLabel(f) }}
          </ElCheckbox>
          <ElSelect v-if="isDynamicChecked(f.id)" :model-value="modeOfTarget(f.id)" size="small" style="width: 110px" @update:model-value="(v: AiBindingWriteMode) => setModeOfTarget(f.id, v)">
            <ElOption v-for="m in WRITE_MODES" :key="m.value" :label="m.label" :value="m.value" />
          </ElSelect>
        </div>
      </template>
      <template v-else>
        <div v-for="spec in definition.outputs" :key="spec.key" class="abd-row">
          <div class="abd-row__label">
            {{ spec.label }}
            <div class="abd-row__hint">{{ spec.enum?.length ? spec.enum.join(' / ') : spec.type }}</div>
          </div>
          <div class="abd-row__ctrl">
            <ElSelect :model-value="fixedTarget(spec.key)" placeholder="不填写" size="small" clearable filterable class="abd-row__select" @update:model-value="(v: string) => setFixedTarget(spec.key, v)">
              <ElOption v-for="f in targetsFor(spec)" :key="f.id" :label="targetLabel(f)" :value="f.id" />
            </ElSelect>
            <ElSelect v-if="fixedTarget(spec.key)" :model-value="modeOf(spec.key)" size="small" style="width: 110px" @update:model-value="(v: AiBindingWriteMode) => setMode(spec.key, v)">
              <ElOption v-for="m in WRITE_MODES" :key="m.value" :label="m.label" :value="m.value" />
            </ElSelect>
            <!-- 明细表 → 子表：一列一列对 -->
            <div v-if="tableTarget(spec)" class="abd-cols">
              <div class="abd-cols__title">每一列填到「{{ tableTarget(spec)?.label || '明细表' }}」的哪一列（不选就不填）</div>
              <div v-for="col in spec.item ?? []" :key="col.key" class="abd-cols__row">
                <span class="abd-cols__name" :title="col.description || undefined">{{ col.label }}</span>
                <ElSelect
                  :model-value="columnsOf(spec)[col.key] ?? ''"
                  placeholder="不填写"
                  size="small"
                  clearable
                  filterable
                  class="abd-cols__select"
                  :aria-label="`「${col.label}」填到哪一列`"
                  @update:model-value="(v: string) => setColumn(spec, col.key, v)"
                >
                  <ElOption v-for="c in columnOptions(spec, col)" :key="c.id" :label="c.label || c.id" :value="c.id" />
                </ElSelect>
              </div>
              <div v-if="carryOptions(spec).length" class="abd-cols__row">
                <span class="abd-cols__name">本字段（{{ field.label || '本字段' }}）</span>
                <ElSelect
                  :model-value="carryOf(spec)"
                  placeholder="不带"
                  size="small"
                  clearable
                  class="abd-cols__select"
                  aria-label="每一行带上本字段，填到哪一列"
                  @update:model-value="(v: string) => setCarry(spec, v)"
                >
                  <ElOption v-for="c in carryOptions(spec)" :key="c.id" :label="c.label || c.id" :value="c.id" />
                </ElSelect>
                <span class="abd-row__hint">加进去的每一行都带上本字段现在的内容</span>
              </div>
            </div>
          </div>
        </div>
      </template>

      <h4 class="abd-h">怎么触发、怎么确认</h4>
      <div class="abd-row">
        <div class="abd-row__label">触发方式</div>
        <div class="abd-row__ctrl abd-row__ctrl--wrap">
          <ElRadioGroup v-model="trigger" size="small">
            <ElRadioButton v-for="t in triggerOptions" :key="t.value" :value="t.value">{{ t.label }}</ElRadioButton>
          </ElRadioGroup>
          <span class="abd-row__hint w-full">{{ triggerHint }}</span>
        </div>
      </div>
      <div v-if="trigger === 'button'" class="abd-row">
        <div class="abd-row__label">按钮文字</div>
        <div class="abd-row__ctrl"><ElInput v-model="label" size="small" placeholder="默认「AI 识别」" style="width: 220px" /></div>
      </div>
      <div class="abd-row">
        <div class="abd-row__label">结果怎么处理</div>
        <div class="abd-row__ctrl abd-row__ctrl--wrap">
          <ElRadioGroup v-model="confirm" size="small">
            <ElRadioButton value="preview">先看对照卡再写入</ElRadioButton>
            <ElRadioButton value="direct">直接写入</ElRadioButton>
            <ElRadioButton value="notify">只提示不改值</ElRadioButton>
          </ElRadioGroup>
          <span class="abd-row__hint w-full">
            <template v-if="confirm === 'direct'">把握 ≥ 60% 的结果直接填进去；含判断类（定级 / 定性 / 是否）出参时服务端会强制走对照卡。</template>
            <template v-else-if="confirm === 'notify'">填写体检：AI 只给结论和依据，不碰任何字段；提交前触发时可「返回修改」或「仍然提交」。</template>
            <template v-else>先逐项核对、可就地订正，勾选后写入。</template>
          </span>
        </div>
      </div>
      <div class="abd-row">
        <div class="abd-row__label">
          补充要求
          <div class="abd-row__hint">只对这张表单生效，不改{{ extName.tool }}本身</div>
        </div>
        <div class="abd-row__ctrl">
          <ElInput
            v-model="extraRules"
            type="textarea"
            :autosize="{ minRows: 2, maxRows: 5 }"
            size="small"
            maxlength="1000"
            show-word-limit
            placeholder="例：日期一律按 2026-01-01 格式；设备名称不要带厂家名；找不到的项留空不要猜。"
            class="w-full"
          />
        </div>
      </div>
      <div class="abd-row">
        <div class="abd-row__label">版本</div>
        <div class="abd-row__ctrl abd-row__ctrl--wrap">
          <ElSwitch v-model="pinVersion" size="small" />
          <span class="abd-row__hint ml-8px">
            {{ pinVersion ? `钉死在 v${newerVersion && binding?.toolVersion ? binding.toolVersion : selected.version}，${extName.tool}升级不影响这里` : `跟随${extName.tool}最新版本` }}
            <template v-if="hasJudgement">（含判断类出参，建议锁定：升级可能改变定级口径）</template>
          </span>
          <ElAlert
            v-if="newerVersion"
            type="warning"
            :closable="false"
            show-icon
            class="mt-6px w-full"
            :title="`这个${extName.tool}已发布 v${newerVersion}，这里仍用 v${binding?.toolVersion}。保存时会升到 v${newerVersion}；要继续用旧版请先关掉再打开锁定开关。`"
          />
        </div>
      </div>

      <ElAlert v-if="problems.length" type="warning" :closable="false" show-icon class="mt-8px" :title="problems[0]" />
    </div>
    <!-- 放在滚动区外面，滚到哪都看得见 -->
    <NoSecret v-if="step === 2" />

    <template #footer>
      <ElButton @click="emit('update:visible', false)">取消</ElButton>
      <ElButton v-if="step === 2" type="primary" :disabled="problems.length > 0" @click="save">保存绑定</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.abd-step {
  max-height: 60vh;
  overflow: auto;
}

.abd-toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 10px;
}

.abd-tools {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
  min-height: 120px;
}

.abd-tool {
  padding: 12px;
  cursor: pointer;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  transition: border-color 0.15s, box-shadow 0.15s;

  &:hover {
    border-color: #a99cf0;
    box-shadow: 0 2px 10px rgba(91, 75, 214, 0.1);
  }
}

.abd-tool__head {
  display: flex;
  gap: 6px;
  align-items: center;
}

.abd-tool__name {
  font-weight: 600;
}

.abd-tool__desc {
  margin: 6px 0;
  font-size: 12px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
}

.abd-tool__io {
  display: flex;
  flex-direction: column;
  gap: 2px;
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}

.abd-selected {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 10px 12px;
  background: #f5f3ff;
  border-radius: 8px;
}

.abd-selected__desc {
  margin-left: 10px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.abd-h {
  margin: 16px 0 8px;
  font-size: 13px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.abd-row {
  display: flex;
  gap: 12px;
  align-items: flex-start;
  padding: 6px 0;
  border-bottom: 1px dashed var(--el-border-color-lighter);
}

.abd-row__label {
  flex: 0 0 160px;
  font-size: 13px;
}

.abd-row__hint {
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}

.abd-required {
  color: var(--el-color-danger);
}

.abd-row__ctrl {
  display: flex;
  flex: 1;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
}

.abd-row__select {
  width: 220px;
}

.abd-target {
  display: flex;
  gap: 10px;
  align-items: center;
  padding: 4px 0;
}

.abd-cols {
  flex: 0 0 100%;
  padding: 8px 12px;
  background: var(--el-fill-color-lighter);
  border-radius: 6px;
}

.abd-cols__title {
  margin-bottom: 4px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.abd-cols__row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  padding: 3px 0;
}

.abd-cols__name {
  flex: 0 0 112px;
  font-size: 13px;
}

.abd-cols__select {
  width: 200px;
}
</style>
