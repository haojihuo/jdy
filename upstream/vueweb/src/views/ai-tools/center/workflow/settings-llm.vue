<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElCheckbox, ElDropdown, ElDropdownItem, ElDropdownMenu, ElIcon, ElInput, ElOption, ElSelect, ElSlider } from 'element-plus';
import { ArrowDown, Close, Plus } from '@element-plus/icons-vue';
import type { AiModelTier, AiParamSpec, AiParamType, AiToolsMeta, AiWfLlmConfig, AiWfNode } from '@/service/api/ai-tools';
import { PARAM_TYPE_META_MAP } from '../param-types';
import VarSelect from './var-select.vue';
import { type WfContext, ancestorsOf, endMapping, llmOutputs, nodeTitle, operandFilled, refLabel, uniqueKey, varGroups } from './model';
import { extName } from '@/utils/ext-name';

/**
 * 大模型节点：选哪些上游变量交给它 → 任务说明 / 规则 → 它要给出哪些输出项。
 * 就是一份缩小了的「单步处理」；示例和粘贴的资料从单步转过来时会带着，这里只显示数量不提供编辑。
 */

defineOptions({ name: 'WfSettingsLlm' });

const props = defineProps<{
  node: AiWfNode;
  ctx: WfContext;
  meta: AiToolsMeta | null;
}>();

const OPEN = '{{';
const CLOSE = '}}';

/** 父组件持有的 reactive 节点；这里就是要改它。缺的部分先补上空位，后面才有地方写 */
function ensureShape(node: AiWfNode) {
  if (!node.config) node.config = { system: '', template: '', model_tier: 'auto', temperature: 0.1 };
  if (!node.inputs) node.inputs = [];
  if (!Array.isArray(node.outputs)) node.outputs = [];
}

watch(() => props.node, ensureShape, { immediate: true });

const n = computed(() => props.node);
const config = computed<AiWfLlmConfig>(() => n.value.config ?? {});
const inputs = computed(() => n.value.inputs ?? []);
const outputs = computed<AiParamSpec[]>(() => llmOutputs(n.value));

const groups = computed(() => varGroups(props.ctx, props.node.id));

// ---- 输入变量 ----
const adding = ref('');

function inputView(i: { key: string; from: string }) {
  const label = refLabel(props.ctx, i.from);
  const spec = groups.value.flatMap((g) => g.vars).find((v) => v.ref === i.from)?.spec;
  return { text: label.text, ok: label.ok, auto: spec?.type === 'image' || spec?.type === 'images' };
}

function addInput(refId: string, spec: AiParamSpec) {
  adding.value = '';
  if (inputs.value.some((i) => i.from === refId)) return;
  inputs.value.push({ key: uniqueKey(inputs.value.map((i) => i.key), spec.key), from: refId });
}

function removeInput(idx: number) {
  inputs.value.splice(idx, 1);
}

const taskRef = ref<InstanceType<typeof ElInput> | null>(null);

function used(key: string): boolean {
  return (config.value.template ?? '').includes(`${OPEN}${key}${CLOSE}`);
}

/** 在任务说明光标处插入 {{key}} */
function insertRef(key: string) {
  const token = `${OPEN}${key}${CLOSE}`;
  const el = taskRef.value?.textarea as HTMLTextAreaElement | undefined;
  const current = config.value.template ?? '';
  if (!el) {
    config.value.template = `${current}${token}`;
    return;
  }
  const start = el.selectionStart ?? current.length;
  const end = el.selectionEnd ?? current.length;
  config.value.template = current.slice(0, start) + token + current.slice(end);
  requestAnimationFrame(() => {
    el.focus();
    el.setSelectionRange(start + token.length, start + token.length);
  });
}

// ---- 输出项 ----
const OUTPUT_TYPES: AiParamType[] = ['text', 'long_text', 'number', 'date', 'datetime', 'boolean', 'enum', 'multi_enum'];

function typeOptions(o: AiParamSpec): AiParamType[] {
  // 明细表等从单步转过来的类型照样保留，只是这里不能新选
  return OUTPUT_TYPES.includes(o.type) ? OUTPUT_TYPES : [o.type, ...OUTPUT_TYPES];
}

function setType(o: AiParamSpec, t: AiParamType) {
  o.type = t;
  if (t === 'enum' || t === 'multi_enum') o.enum = o.enum?.length ? o.enum : [];
  else Reflect.deleteProperty(o, 'enum');
}

function isChoice(o: AiParamSpec): boolean {
  return o.type === 'enum' || o.type === 'multi_enum';
}

function setEnum(o: AiParamSpec, text: string) {
  o.enum = text
    .split(/[,，、;；\n]/)
    .map((s) => s.trim())
    .filter(Boolean);
}

function addOutput() {
  outputs.value.push({ key: uniqueKey(outputs.value.map((o) => o.key), 'v'), label: '', type: 'text', description: '' });
}

function removeOutput(idx: number) {
  outputs.value.splice(idx, 1);
}

/** 工具的输出里还没在这个节点出现的：一键照样加一项，并在「结束」里把它对上（那边还没指定来源的话） */
const toolOutputsLeft = computed(() => {
  const have = new Set(outputs.value.map((o) => o.key));
  return props.ctx.outputs.filter((o) => !have.has(o.key));
});

function addFromTool(key: string) {
  const spec = props.ctx.outputs.find((o) => o.key === key);
  if (!spec) return;
  const copy = JSON.parse(JSON.stringify(spec)) as AiParamSpec;
  Reflect.deleteProperty(copy, 'judgement');
  Reflect.deleteProperty(copy, 'required');
  outputs.value.push(copy);
  const end = props.ctx.wf.nodes.find((x) => x.type === 'end');
  if (!end) return;
  if (!end.outputs || Array.isArray(end.outputs)) end.outputs = {};
  const map = endMapping(end);
  if (!(map[key] ?? []).some(operandFilled)) map[key] = [`${props.node.id}.${key}`];
}

// ---- 进阶 ----
const TIER_LABELS: Record<AiModelTier, { label: string; hint: string }> = {
  auto: { label: '自动', hint: '有图片时用视觉模型，否则用快速模型' },
  fast: { label: '快速', hint: '提取、分类，速度快、消耗少' },
  thinking: { label: '深思', hint: '需要推理判断，消耗多一些' },
  vision: { label: '视觉', hint: '强制用视觉模型（输入里有图片）' },
};

const tiers = computed<AiModelTier[]>(() => props.meta?.model_tiers ?? ['auto', 'fast', 'thinking', 'vision']);
const tier = computed<AiModelTier>(() => config.value.model_tier ?? 'auto');
const visionAvailable = computed(() => props.meta?.vision_available !== false);

const temperature = computed({
  get: () => (typeof config.value.temperature === 'number' ? config.value.temperature : 0.1),
  set: (v: number) => {
    config.value.temperature = v;
  },
});

const knowledgeNodes = computed(() => {
  const up = ancestorsOf(props.ctx.wf, props.node.id);
  return props.ctx.wf.nodes.filter((x) => x.type === 'knowledge' && up.has(x.id));
});

function usesKnowledge(id: string): boolean {
  return (config.value.knowledge_from ?? []).includes(id);
}

function toggleKnowledge(id: string, on: boolean) {
  const list = (config.value.knowledge_from ?? []).filter((x) => x !== id);
  config.value.knowledge_from = on ? [...list, id] : list;
}

/** 从单步处理带过来、这里不提供编辑的内容 */
const carried = computed(() => {
  const parts: string[] = [];
  if (config.value.examples?.length) parts.push(`${config.value.examples.length} 组示例`);
  if (config.value.knowledge?.length) parts.push(`${config.value.knowledge.length} 份粘贴的资料`);
  if (config.value.knowledge_refs?.length) parts.push(`${config.value.knowledge_refs.length} 个专家库`);
  return parts.join('、');
});
</script>

<template>
  <div class="ns-sections">
    <section class="ns-sec">
      <h4 class="ns-sec__title">
        交给它的内容
        <span class="atx-hint">点一下变量，插入到任务说明里</span>
      </h4>
      <div v-if="inputs.length" class="wl-inputs">
        <span v-for="(i, idx) in inputs" :key="i.key" class="wl-input" :class="{ 'is-bad': !inputView(i).ok }">
          <button v-if="!inputView(i).auto" type="button" class="wl-input__main" :title="used(i.key) ? '任务说明里已经用到，点一下再插入一次' : '点一下，插入到任务说明的光标处'" @click="insertRef(i.key)">
            {{ inputView(i).text }}
            <code>{{ OPEN }}{{ i.key }}{{ CLOSE }}</code>
          </button>
          <span v-else class="wl-input__main is-auto" title="图片会自动作为附件交给模型，不用写进任务说明">
            {{ inputView(i).text }}
            <small>自动附带</small>
          </span>
          <button type="button" class="wl-input__rm" :aria-label="`不再交给它「${inputView(i).text}」`" @click="removeInput(idx)">
            <ElIcon><Close /></ElIcon>
          </button>
        </span>
      </div>
      <VarSelect v-model="adding" :groups="groups" placeholder="添加一个上游变量" @pick="addInput" />
    </section>

    <section class="ns-sec">
      <h4 class="ns-sec__title">
        任务说明
        <span class="atx-tag atx-tag--blue">必填</span>
      </h4>
      <ElInput
        ref="taskRef"
        v-model="config.template"
        type="textarea"
        :autosize="{ minRows: 5, maxRows: 16 }"
        maxlength="8000"
        aria-label="任务说明"
        placeholder="这一步要模型做什么。例如：根据隐患描述和风险等级，给出整改完成前要立即采取的临时管控措施，3～5 条。"
      />
      <h4 class="ns-sec__title ns-sec__title--sub">
        角色与规则
        <span class="atx-tag">可选</span>
      </h4>
      <ElInput v-model="config.system" type="textarea" :autosize="{ minRows: 2, maxRows: 10 }" maxlength="4000" aria-label="角色与规则" placeholder="模型的身份、判断口径和不能做的事" />
    </section>

    <section class="ns-sec">
      <h4 class="ns-sec__title">
        它要给出什么
        <span class="atx-hint">后面的节点可以用这些结果</span>
      </h4>
      <div v-for="(o, idx) in outputs" :key="idx" class="wl-out">
        <div class="wl-out__line">
          <ElInput v-model="o.label" placeholder="名称，如：风险等级" :aria-label="`第 ${idx + 1} 个输出项的名称`" />
          <ElSelect :model-value="o.type" class="wl-out__type" :aria-label="`第 ${idx + 1} 个输出项的类型`" @update:model-value="(t: AiParamType) => setType(o, t)">
            <ElOption v-for="t in typeOptions(o)" :key="t" :value="t" :label="PARAM_TYPE_META_MAP[t]?.label ?? t" />
          </ElSelect>
          <button type="button" class="atx-icon-btn is-danger" :aria-label="`删除输出项「${o.label || o.key}」`" @click="removeOutput(idx)">
            <ElIcon><Close /></ElIcon>
          </button>
        </div>
        <ElInput v-if="isChoice(o)" :model-value="(o.enum ?? []).join('、')" placeholder="有哪些选项，用顿号隔开" :aria-label="`「${o.label || o.key}」的选项`" @change="(v: string) => setEnum(o, v)" />
        <ElInput v-model="o.description" placeholder="填写要求（可选），如：只填数字、80 字以内" :aria-label="`「${o.label || o.key}」的填写要求`" />
      </div>
      <div class="wl-out__add">
        <button type="button" class="atx-link" :disabled="outputs.length >= 30" @click="addOutput">
          <ElIcon><Plus /></ElIcon>
          添加输出项
        </button>
        <ElDropdown v-if="toolOutputsLeft.length" trigger="click" @command="addFromTool">
          <button type="button" class="atx-link">
            照{{ extName.tool }}的输出字段添加
            <ElIcon><ArrowDown /></ElIcon>
          </button>
          <template #dropdown>
            <ElDropdownMenu>
              <ElDropdownItem v-for="o in toolOutputsLeft" :key="o.key" :command="o.key">{{ o.label || o.key }}</ElDropdownItem>
            </ElDropdownMenu>
          </template>
        </ElDropdown>
      </div>
    </section>

    <section class="ns-sec">
      <h4 class="ns-sec__title">模型与参考资料</h4>
      <div class="wl-set">
        <span class="wl-set__label">模型档位</span>
        <div class="atx-seg wl-set__seg" role="group" aria-label="模型档位">
          <button
            v-for="t in tiers"
            :key="t"
            type="button"
            class="atx-seg__item atx-seg__item--sm"
            :class="{ 'is-active': tier === t }"
            :aria-pressed="tier === t"
            :disabled="t === 'vision' && !visionAvailable"
            @click="config.model_tier = t"
          >
            {{ TIER_LABELS[t]?.label ?? t }}
          </button>
        </div>
      </div>
      <p class="atx-hint ns-p">{{ TIER_LABELS[tier]?.hint }}</p>
      <div class="wl-set">
        <span class="wl-set__label">随机度</span>
        <ElSlider v-model="temperature" :min="0" :max="1" :step="0.1" aria-label="随机度" class="wl-set__slider" />
        <output>{{ temperature.toFixed(1) }}</output>
      </div>

      <template v-if="knowledgeNodes.length">
        <span class="wl-set__label wl-set__label--block">参考上游检索到的资料</span>
        <ElCheckbox v-for="k in knowledgeNodes" :key="k.id" :model-value="usesKnowledge(k.id)" class="wl-check" @update:model-value="(v) => toggleKnowledge(k.id, Boolean(v))">
          {{ nodeTitle(k) }}
        </ElCheckbox>
      </template>
      <p v-else class="atx-hint ns-p">要让它参考企业专家库，先在它前面加一个「知识检索」节点。</p>
      <p v-if="carried" class="atx-hint ns-p">另外带着 {{ carried }}（从单步处理转过来的，运行时照常生效）。</p>
    </section>
  </div>
</template>

<style scoped lang="scss">
.wl-inputs {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-bottom: 8px;
}

.wl-input {
  display: inline-flex;
  align-items: center;
  max-width: 100%;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: 6px;

  &.is-bad {
    color: var(--at-red);
    border-color: var(--at-red);
  }
}

.wl-input__main {
  display: inline-flex;
  gap: 6px;
  align-items: center;
  min-width: 0;
  min-height: 28px;
  padding: 2px 4px 2px 10px;
  font: inherit;
  font-size: 13px;
  color: inherit;
  text-align: left;
  cursor: pointer;
  background: none;
  border: none;
  border-radius: 6px 0 0 6px;
  overflow-wrap: anywhere;

  code {
    font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    font-size: 12px;
    color: var(--at-faint);
    white-space: nowrap;
  }

  small {
    font-size: 12px;
    color: var(--at-faint);
    white-space: nowrap;
  }

  &:hover:not(.is-auto) {
    color: var(--at-blue-ink);
    background: var(--at-blue-soft);
  }

  &:focus-visible {
    outline: 2px solid var(--at-blue);
    outline-offset: -2px;
  }

  &.is-auto {
    cursor: default;
  }
}

.wl-input__rm {
  display: inline-flex;
  flex: 0 0 auto;
  align-items: center;
  justify-content: center;
  width: 24px;
  height: 28px;
  padding: 0;
  font-size: 12px;
  color: var(--at-faint);
  cursor: pointer;
  background: none;
  border: none;
  border-radius: 0 6px 6px 0;

  &:hover {
    color: var(--at-red);
  }

  &:focus-visible {
    outline: 2px solid var(--at-blue);
    outline-offset: -2px;
  }
}

.wl-out {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 10px;
  background: var(--at-fill);
  border-radius: var(--at-radius-sm);

  & + & {
    margin-top: 8px;
  }
}

.wl-out__line {
  display: flex;
  gap: 6px;
  align-items: center;
}

.wl-out__type {
  flex: 0 0 108px;
  width: 108px;
}

.wl-out__add {
  display: flex;
  gap: 16px;
  align-items: center;
  margin-top: 10px;
}

.wl-set {
  display: flex;
  gap: 12px;
  align-items: center;
  min-height: 36px;

  output {
    width: 28px;
    font-size: 14px;
    font-weight: 500;
    color: var(--at-ink);
    text-align: right;
  }
}

.wl-set__label {
  flex: 0 0 auto;
  font-size: 13px;
  color: var(--at-text);

  &--block {
    display: block;
    margin-top: 12px;
  }
}

.wl-set__seg {
  gap: 4px;
  margin-left: auto;
}

.wl-set__slider {
  flex: 1;
  margin: 0 4px 0 8px;
}

.wl-check {
  display: flex;
  height: 30px;
  margin-right: 0;
}
</style>
