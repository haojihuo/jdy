<script setup lang="ts">
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue';
import { ElIcon, ElInput, ElOption, ElSelect, ElSlider, ElSwitch } from 'element-plus';
import { ArrowRight, Check, Close, Plus, WarningFilled } from '@element-plus/icons-vue';
import type { AiModelTier, AiParamSpec, AiToolDefinition, AiToolLogic, AiToolsMeta } from '@/service/api/ai-tools';
import { type AiExpert, fetchExperts } from '@/service/api/ai-expert';
import { extName } from '@/utils/ext-name';

/**
 * 「处理方式」页：AI 怎么做。主角是任务说明（变量在编辑器上方，点一下插入）；
 * 模型档位 / 随机度 / 动态出参 / 个人信息收在「进阶设置」里，示例和参考资料各自一个可展开的分区。
 * 直接改 definition.logic（父组件持有 reactive 对象）。
 */

defineOptions({ name: 'LogicEditor' });

const props = defineProps<{
  definition: AiToolDefinition;
  meta: AiToolsMeta | null;
}>();

const OPEN = '{{';
const CLOSE = '}}';

const TIER_LABELS: Record<AiModelTier, { label: string; hint: string }> = {
  auto: { label: '自动', hint: '有图片时用视觉模型，否则用快速模型' },
  fast: { label: '快速', hint: '文本提取、分类，速度快、消耗少' },
  thinking: { label: '深思', hint: '需要推理判断的检查类任务，消耗多一些' },
  vision: { label: '视觉', hint: '强制使用视觉模型（输入里有图片）' },
};

/** 父组件持有的 reactive 定义；这里就是要改它 */
const def = computed(() => props.definition);
const logic = computed<AiToolLogic>(() => def.value.logic);
const isOcr = computed(() => logic.value.mode === 'ocr');

const templateRef = ref<InstanceType<typeof ElInput> | null>(null);

const templatePlaceholder = `例如：这是一张设备铭牌照片：${OPEN}photo${CLOSE}。请识别设备名称、型号、额定功率、出厂编号、出厂日期和制造单位。额定功率只填数字（kW）；看不清的项留空，不要编造。`;

/** 在任务说明光标处插入 {{key}} */
function insertRef(key: string) {
  const token = `${OPEN}${key}${CLOSE}`;
  const el = templateRef.value?.textarea as HTMLTextAreaElement | undefined;
  const current = logic.value.template ?? '';
  if (!el) {
    logic.value.template = `${current}${current && !current.endsWith('\n') ? '\n' : ''}${token}`;
    return;
  }
  const start = el.selectionStart ?? current.length;
  const end = el.selectionEnd ?? current.length;
  logic.value.template = current.slice(0, start) + token + current.slice(end);
  requestAnimationFrame(() => {
    el.focus();
    el.setSelectionRange(start + token.length, start + token.length);
  });
}

function refUsed(key: string): boolean {
  return (logic.value.template ?? '').includes(`${OPEN}${key}${CLOSE}`);
}

function isImage(p: AiParamSpec): boolean {
  return p.type === 'image' || p.type === 'images';
}

// ---- 处理方式 / OCR ----
const ocrTemplates = computed(() => props.meta?.ocr_templates ?? []);
const ocrAvailable = computed(() => Boolean(props.meta?.ocr_available));
const imageInputs = computed(() => def.value.inputs.filter(isImage));

function applyOcrTemplate(key: string) {
  logic.value.ocr_template = key;
  const t = ocrTemplates.value.find((x) => x.key === key);
  if (!t) return;
  // 输出 = 证照的标准输出项（保留已有同名输出的自定义名称 / 说明）
  const old = new Map(def.value.outputs.map((o) => [o.key, o]));
  def.value.outputs = t.outputs.map((o) => {
    const prev = old.get(o.key);
    const spec: AiParamSpec = { key: o.key, label: prev?.label ?? o.label, type: o.type };
    if (prev?.description) spec.description = prev.description;
    return spec;
  });
}

function setMode(mode: 'prompt' | 'ocr') {
  if (mode === 'ocr' && !ocrAvailable.value) return;
  logic.value.mode = mode;
  if (mode === 'ocr') {
    def.value.dynamic_outputs = false;
    if (!logic.value.ocr_template && ocrTemplates.value.length) applyOcrTemplate(ocrTemplates.value[0].key);
  }
}

// ---- 示例 ----
interface ExampleDraft {
  inputs: string;
  outputs: string;
  error: string;
}

function toDrafts(source: AiToolLogic['examples']): ExampleDraft[] {
  return (source ?? []).map((ex) => ({ inputs: JSON.stringify(ex.inputs, null, 2), outputs: JSON.stringify(ex.outputs, null, 2), error: '' }));
}

const exampleDrafts = ref<ExampleDraft[]>(toDrafts(logic.value.examples));

// 对话修改 / 恢复版本会整份替换 logic：示例的编辑稿跟着重建
watch(logic, (next) => {
  exampleDrafts.value = toDrafts(next.examples);
});

function parseObject(text: string): Record<string, unknown> {
  const v: unknown = text.trim() ? JSON.parse(text) : {};
  if (typeof v !== 'object' || v === null || Array.isArray(v)) throw new Error('要写成 {"标识": 值} 这样的对象');
  return v as Record<string, unknown>;
}

function syncExamples() {
  const list: { inputs: Record<string, unknown>; outputs: Record<string, unknown> }[] = [];
  exampleDrafts.value.forEach((d) => {
    try {
      list.push({ inputs: parseObject(d.inputs), outputs: parseObject(d.outputs) });
      d.error = '';
    } catch (e) {
      d.error = e instanceof SyntaxError ? 'JSON 格式不对，这一组暂时不会生效' : `${e instanceof Error ? e.message : '格式不对'}，这一组暂时不会生效`;
    }
  });
  logic.value.examples = list;
}

function addExample() {
  const i: Record<string, unknown> = {};
  const o: Record<string, unknown> = {};
  def.value.inputs.forEach((p) => {
    if (!['image', 'images', 'file', 'files', 'json'].includes(p.type)) i[p.key] = '';
  });
  def.value.outputs.forEach((p) => {
    o[p.key] = p.type === 'number' ? 0 : '';
  });
  exampleDrafts.value.push({ inputs: JSON.stringify(i, null, 2), outputs: JSON.stringify(o, null, 2), error: '' });
  syncExamples();
}

function removeExample(idx: number) {
  exampleDrafts.value.splice(idx, 1);
  syncExamples();
}

// ---- 参考资料 ----
function addKnowledge() {
  if (!logic.value.knowledge) logic.value.knowledge = [];
  logic.value.knowledge.push({ name: `资料 ${logic.value.knowledge.length + 1}`, text: '' });
}

function removeKnowledge(idx: number) {
  logic.value.knowledge?.splice(idx, 1);
}

const knowledgeChars = computed(() => (logic.value.knowledge ?? []).reduce((n, k) => n + (k.text?.length ?? 0), 0));

// 企业专家库引用：运行时按企业隔离取已编译的知识，结果里带来源
const experts = ref<AiExpert[]>([]);
const expertsLoading = ref(false);

onMounted(async () => {
  expertsLoading.value = true;
  try {
    experts.value = await fetchExperts(true);
  } catch {
    experts.value = [];
  } finally {
    expertsLoading.value = false;
  }
});

const knowledgeRefs = computed({
  get: () => logic.value.knowledge_refs ?? [],
  set: (v: number[]) => {
    logic.value.knowledge_refs = v.slice(0, 5);
  },
});

// ---- 进阶设置 ----
const tiers = computed<AiModelTier[]>(() => props.meta?.model_tiers ?? ['auto', 'fast', 'thinking', 'vision']);
const tier = computed<AiModelTier>(() => logic.value.model_tier ?? 'auto');
const visionAvailable = computed(() => props.meta?.vision_available !== false);

function setTier(t: AiModelTier) {
  if (t === 'vision' && !visionAvailable.value) return;
  logic.value.model_tier = t;
}

const personalData = computed({
  get: () => def.value.personal_data === true,
  set: (v: boolean) => {
    def.value.personal_data = v;
  },
});

const dynamicOutputs = computed({
  get: () => Boolean(def.value.dynamic_outputs),
  set: (v: boolean) => {
    def.value.dynamic_outputs = v;
  },
});

const temperature = computed({
  get: () => (typeof logic.value.temperature === 'number' ? logic.value.temperature : 0.1),
  set: (v: number) => {
    logic.value.temperature = v;
  },
});

// ---- 分区展开 / 左侧导航 ----
type SectionKey = 'task' | 'advanced' | 'examples' | 'knowledge';

const open = reactive<Record<Exclude<SectionKey, 'task'>, boolean>>({ advanced: false, examples: false, knowledge: false });
const activeNav = ref<SectionKey>('task');
const sectionEls: Partial<Record<SectionKey, HTMLElement>> = {};

function sectionBinder(key: SectionKey) {
  return (el: unknown) => {
    if (el instanceof HTMLElement) sectionEls[key] = el;
  };
}

const bindSection: Record<SectionKey, (el: unknown) => void> = {
  task: sectionBinder('task'),
  advanced: sectionBinder('advanced'),
  examples: sectionBinder('examples'),
  knowledge: sectionBinder('knowledge'),
};

const navItems = computed<{ key: SectionKey; label: string; note: string }[]>(() => {
  const items: { key: SectionKey; label: string; note: string }[] = [
    { key: 'task', label: isOcr.value ? '证照类型' : '任务与规则', note: '' },
    { key: 'advanced', label: '进阶设置', note: '' },
  ];
  if (!isOcr.value) {
    items.push({ key: 'examples', label: '示例', note: String(exampleDrafts.value.length) });
    items.push({ key: 'knowledge', label: '参考资料', note: String((logic.value.knowledge ?? []).length + knowledgeRefs.value.length) });
  }
  return items;
});

async function goto(key: SectionKey) {
  activeNav.value = key;
  if (key !== 'task') open[key] = true;
  await nextTick();
  const smooth = !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  sectionEls[key]?.scrollIntoView({ behavior: smooth ? 'smooth' : 'auto', block: 'start' });
}

const advancedSummary = computed(() => {
  const parts: string[] = [];
  if (!isOcr.value) {
    parts.push(`${TIER_LABELS[tier.value]?.label ?? tier.value}模型`, `随机度 ${temperature.value.toFixed(1)}`, `动态出参${dynamicOutputs.value ? '开启' : '关闭'}`);
  }
  parts.push(personalData.value ? '涉及个人信息' : '不涉及个人信息');
  return parts.join(' · ');
});

const examplesSummary = computed(() => (exampleDrafts.value.length ? `${exampleDrafts.value.length} / 8 组` : '给 AI 看几组「这样的输入 → 这样的输出」，格式更稳定'));

const knowledgeSummary = computed(() => {
  const count = (logic.value.knowledge ?? []).length;
  const refs = knowledgeRefs.value.length;
  if (!count && !refs) return '标准条文、术语表、公司规定，AI 处理时会参考';
  const parts = [`${count} 份资料`, `${knowledgeChars.value.toLocaleString()} / 60,000 字`];
  if (refs) parts.push(`引用 ${refs} 个专家库`);
  return parts.join(' · ');
});
</script>

<template>
  <div class="le">
    <!-- 左：处理配置导航 + 输入输出一览 -->
    <aside class="le-nav atx-panel">
      <h2 class="le-nav__title">处理配置</h2>
      <nav aria-label="处理配置">
        <button v-for="n in navItems" :key="n.key" type="button" class="le-nav__item" :class="{ 'is-active': activeNav === n.key }" :aria-current="activeNav === n.key ? 'true' : undefined" @click="goto(n.key)">
          {{ n.label }}
          <span v-if="n.note" class="le-nav__note">{{ n.note }}</span>
        </button>
      </nav>

      <h2 class="le-nav__title le-nav__title--gap">输入 {{ definition.inputs.length }} 项</h2>
      <ul class="le-nav__list">
        <li v-for="p in definition.inputs" :key="p.key" :title="p.label">{{ p.label || p.key }}</li>
        <li v-if="!definition.inputs.length" class="is-empty">还没有输入字段</li>
      </ul>

      <h2 class="le-nav__title le-nav__title--gap">输出 {{ definition.dynamic_outputs ? '按表单决定' : `${definition.outputs.length} 项` }}</h2>
      <ul class="le-nav__list">
        <li v-for="p in definition.outputs" :key="p.key" :title="p.label">{{ p.label || p.key }}</li>
        <li v-if="!definition.outputs.length" class="is-empty">{{ definition.dynamic_outputs ? '挂到表单时勾选' : '还没有输出字段' }}</li>
      </ul>
    </aside>

    <!-- 右：配置内容 -->
    <div class="le-scroll">
      <div class="le-main">
        <header>
          <h2 class="atx-h2">配置 AI 如何处理信息</h2>
          <p class="atx-sub">写清楚要做什么、按什么口径，AI 会按输出字段逐项给出结果。</p>
        </header>

        <div class="le-mode">
          <div class="atx-seg" role="group" aria-label="处理方式">
            <button type="button" class="atx-seg__item" :class="{ 'is-active': !isOcr }" :aria-pressed="!isOcr" @click="setMode('prompt')">AI 理解（通用）</button>
            <button type="button" class="atx-seg__item" :class="{ 'is-active': isOcr }" :aria-pressed="isOcr" :disabled="!ocrAvailable" @click="setMode('ocr')">
              标准证照 OCR
              <span v-if="!ocrAvailable" class="le-mode__off">暂未配置</span>
            </button>
          </div>
          <p class="atx-hint">
            <template v-if="!isOcr">把输入（含图片）交给大模型，按任务说明填写每个输出字段。适合铭牌、证书、隐患照片、文本提取、分类判断。</template>
            <template v-else>营业执照、发票、行驶证这类标准证照走专用识别接口，更准也更省（每次 {{ meta?.ocr_points ?? 0.5 }} 点），输出项固定。</template>
          </p>
        </div>

        <!-- 证照类型（OCR） -->
        <section v-if="isOcr" :ref="bindSection.task" class="le-card atx-panel">
          <h3 class="atx-h3">证照类型</h3>
          <p class="atx-sub">选定后，输出字段自动替换为这类证照的标准输出项；名称与说明可以到「输入与输出」里改。</p>
          <ElSelect :model-value="logic.ocr_template ?? ''" placeholder="选择证照类型" class="le-ocr-select" @update:model-value="applyOcrTemplate">
            <ElOption v-for="t in ocrTemplates" :key="t.key" :label="t.label" :value="t.key" />
          </ElSelect>
          <p v-if="!imageInputs.length" class="le-warn">
            <ElIcon><WarningFilled /></ElIcon>
            还没有图片类输入，请到「输入与输出」添加一个「图片」字段。
          </p>
        </section>

        <!-- 任务说明 + 角色与规则 -->
        <section v-else :ref="bindSection.task" class="le-card atx-panel">
          <div class="le-card__head">
            <h3 class="atx-h3">任务说明</h3>
            <span class="atx-tag atx-tag--blue">必填</span>
          </div>

          <div class="le-vars">
            <span class="le-vars__label">可用变量</span>
            <template v-for="p in definition.inputs" :key="p.key">
              <span v-if="isImage(p)" class="le-var is-auto" :title="`「${p.label}」是图片，会自动作为附件交给 AI，不需要写进任务说明`">
                {{ p.label }}
                <small>自动附带</small>
              </span>
              <button v-else type="button" class="le-var" :class="{ 'is-used': refUsed(p.key) }" :title="refUsed(p.key) ? '任务说明里已经引用，点一下再插入一次' : '点一下，插入到光标所在位置'" @click="insertRef(p.key)">
                <ElIcon v-if="refUsed(p.key)" class="le-var__ok"><Check /></ElIcon>
                {{ p.label }}
                <code>{{ OPEN }}{{ p.key }}{{ CLOSE }}</code>
              </button>
            </template>
            <span v-if="!definition.inputs.length" class="atx-hint">先到「输入与输出」添加输入字段</span>
          </div>

          <ElInput
            ref="templateRef"
            v-model="logic.template"
            type="textarea"
            :autosize="{ minRows: 10, maxRows: 26 }"
            maxlength="8000"
            show-word-limit
            class="le-task"
            aria-label="任务说明"
            :placeholder="templatePlaceholder"
          />
          <p class="atx-hint">输出字段的名称、类型和选项会自动附在任务说明后面，不用重复写。</p>

          <div class="le-card__head le-card__head--gap">
            <h3 class="atx-h3">角色与规则</h3>
            <span class="atx-tag">可选</span>
          </div>
          <ElInput
            v-model="logic.system"
            type="textarea"
            :autosize="{ minRows: 3, maxRows: 12 }"
            maxlength="4000"
            aria-label="角色与规则"
            placeholder="例如：你是安全生产管理员的助手，熟悉 GB 标准与特种设备术语。只根据资料作答，不确定就留空并在备注里说明。"
          />
          <p class="atx-hint">AI 的身份、判断口径和不能做的事。</p>
        </section>

        <!-- 进阶设置 -->
        <section :ref="bindSection.advanced" class="atx-fold">
          <button type="button" class="atx-fold__head" :aria-expanded="open.advanced" @click="open.advanced = !open.advanced">
            <span class="atx-fold__title">进阶设置</span>
            <span class="atx-fold__summary">{{ advancedSummary }}</span>
            <ElIcon class="atx-fold__arrow" :class="{ 'is-open': open.advanced }"><ArrowRight /></ElIcon>
          </button>
          <div v-show="open.advanced" class="atx-fold__body">
            <template v-if="!isOcr">
              <div class="le-set">
                <div class="le-set__text">
                  <span class="le-set__label">模型档位</span>
                  <span class="atx-hint">
                    {{ TIER_LABELS[tier]?.hint }}
                    <template v-if="!visionAvailable">；当前环境没有配置视觉模型，图片类{{ extName.tool }}暂时不能运行</template>
                  </span>
                </div>
                <div class="atx-seg le-set__seg" role="group" aria-label="模型档位">
                  <button
                    v-for="t in tiers"
                    :key="t"
                    type="button"
                    class="atx-seg__item atx-seg__item--sm"
                    :class="{ 'is-active': tier === t }"
                    :aria-pressed="tier === t"
                    :disabled="t === 'vision' && !visionAvailable"
                    @click="setTier(t)"
                  >
                    {{ TIER_LABELS[t]?.label ?? t }}
                  </button>
                </div>
              </div>

              <div class="le-set">
                <div class="le-set__text">
                  <span class="le-set__label">随机度</span>
                  <span class="atx-hint">识别、提取用 0 ～ 0.2；写文案可以到 0.7。</span>
                </div>
                <div class="le-set__slider">
                  <ElSlider v-model="temperature" :min="0" :max="1" :step="0.1" aria-label="随机度" />
                  <output>{{ temperature.toFixed(1) }}</output>
                </div>
              </div>

              <div class="le-set">
                <div class="le-set__text">
                  <span class="le-set__label">动态出参</span>
                  <span class="atx-hint">开启后不在{{ extName.tool }}里定义输出字段，挂到表单时再勾选要填写的字段（通用提取、分类{{ extName.tool }}常用）。</span>
                </div>
                <ElSwitch v-model="dynamicOutputs" aria-label="动态出参" />
              </div>
            </template>

            <div class="le-set">
              <div class="le-set__text">
                <span class="le-set__label">涉及个人信息</span>
                <span class="atx-hint">姓名、证件号、电话等。开启后，企业需要在「外部 AI 授权」里同意「个人信息处理」才能运行。</span>
              </div>
              <ElSwitch v-model="personalData" aria-label="涉及个人信息" />
            </div>
          </div>
        </section>

        <!-- 示例 -->
        <section v-if="!isOcr" :ref="bindSection.examples" class="atx-fold">
          <button type="button" class="atx-fold__head" :aria-expanded="open.examples" @click="open.examples = !open.examples">
            <span class="atx-fold__title">示例</span>
            <span class="atx-fold__summary">{{ examplesSummary }}</span>
            <ElIcon class="atx-fold__arrow" :class="{ 'is-open': open.examples }"><ArrowRight /></ElIcon>
          </button>
          <div v-show="open.examples" class="atx-fold__body">
            <div v-for="(ex, idx) in exampleDrafts" :key="idx" class="le-item">
              <div class="le-item__head">
                <span class="le-set__label">示例 {{ idx + 1 }}</span>
                <button type="button" class="atx-icon-btn is-danger" :aria-label="`删除示例 ${idx + 1}`" @click="removeExample(idx)">
                  <ElIcon><Close /></ElIcon>
                </button>
              </div>
              <div class="le-item__grid">
                <label>
                  <span class="atx-hint">输入</span>
                  <ElInput v-model="ex.inputs" type="textarea" :rows="5" class="le-code" placeholder='{"in1": "..."}' @blur="syncExamples" />
                </label>
                <label>
                  <span class="atx-hint">期望输出</span>
                  <ElInput v-model="ex.outputs" type="textarea" :rows="5" class="le-code" placeholder='{"out1": "..."}' @blur="syncExamples" />
                </label>
              </div>
              <p v-if="ex.error" class="le-warn">
                <ElIcon><WarningFilled /></ElIcon>
                {{ ex.error }}
              </p>
            </div>
            <button type="button" class="atx-link" :disabled="exampleDrafts.length >= 8" @click="addExample">
              <ElIcon><Plus /></ElIcon>
              添加一组示例
            </button>
          </div>
        </section>

        <!-- 参考资料 -->
        <section v-if="!isOcr" :ref="bindSection.knowledge" class="atx-fold">
          <button type="button" class="atx-fold__head" :aria-expanded="open.knowledge" @click="open.knowledge = !open.knowledge">
            <span class="atx-fold__title">参考资料</span>
            <span class="atx-fold__summary">{{ knowledgeSummary }}</span>
            <ElIcon class="atx-fold__arrow" :class="{ 'is-open': open.knowledge }"><ArrowRight /></ElIcon>
          </button>
          <div v-show="open.knowledge" class="atx-fold__body">
            <div v-for="(k, idx) in logic.knowledge ?? []" :key="idx" class="le-item">
              <div class="le-item__head">
                <ElInput v-model="k.name" placeholder="资料名称" class="le-item__name" :aria-label="`资料 ${idx + 1} 的名称`" />
                <button type="button" class="atx-icon-btn is-danger" :aria-label="`删除资料 ${idx + 1}`" @click="removeKnowledge(idx)">
                  <ElIcon><Close /></ElIcon>
                </button>
              </div>
              <ElInput v-model="k.text" type="textarea" :autosize="{ minRows: 4, maxRows: 14 }" placeholder="粘贴资料正文" :aria-label="`资料 ${idx + 1} 的正文`" />
            </div>
            <button type="button" class="atx-link" @click="addKnowledge">
              <ElIcon><Plus /></ElIcon>
              添加一份资料
            </button>

            <div class="le-refs">
              <span class="le-set__label">引用企业专家库</span>
              <span class="atx-hint">最多 5 个。运行时自动带上这些专家里已编译的知识，结果会标明依据来自哪份资料。</span>
              <ElSelect v-model="knowledgeRefs" multiple filterable :multiple-limit="5" :loading="expertsLoading" placeholder="选择专家（只能选本企业可见的）" class="le-refs__select">
                <ElOption v-for="e in experts" :key="e.id" :value="e.id" :label="`${e.name}${e.knowledge_count ? ` · ${e.knowledge_count} 份知识` : ''}`" :disabled="!e.knowledge_count" />
              </ElSelect>
              <span class="atx-hint">专家库在「AI 生成系统 → 专家」里维护。</span>
            </div>
          </div>
        </section>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.le {
  display: grid;
  grid-template-columns: 200px minmax(0, 1fr);
  gap: 16px;
  height: 100%;
  min-height: 0;
}

.le-nav {
  align-self: start;
  max-height: 100%;
  padding: 16px 12px;
  overflow: auto;
}

.le-nav__title {
  padding: 0 8px;
  margin: 0 0 8px;
  font-size: 12px;
  font-weight: 500;
  color: var(--at-faint);

  &--gap {
    padding-top: 16px;
    margin-top: 16px;
    border-top: 1px solid var(--at-line-soft);
  }
}

.le-nav__item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  width: 100%;
  height: 36px;
  padding: 0 8px;
  font: inherit;
  font-size: 14px;
  color: var(--at-text);
  text-align: left;
  cursor: pointer;
  background: none;
  border: none;
  border-radius: var(--at-radius-sm);
  transition:
    color 0.15s,
    background-color 0.15s;

  &:hover {
    background: var(--at-fill);
  }

  &:focus-visible {
    outline: 2px solid var(--at-blue);
    outline-offset: -2px;
  }

  &.is-active {
    font-weight: 500;
    color: var(--at-blue-ink);
    background: var(--at-blue-soft);
  }
}

.le-nav__note {
  font-size: 12px;
  font-weight: 400;
  color: var(--at-faint);

  .is-active & {
    color: inherit;
  }
}

.le-nav__list {
  padding: 0 8px;
  margin: 0;
  list-style: none;

  li {
    overflow: hidden;
    font-size: 13px;
    line-height: 26px;
    color: var(--at-muted);
    text-overflow: ellipsis;
    white-space: nowrap;

    &.is-empty {
      color: var(--at-faint);
    }
  }
}

.le-scroll {
  min-width: 0;
  min-height: 0;
  padding-right: 4px;
  overflow: auto;
  scroll-padding-top: 8px;
}

/* 正文限宽：任务说明一行 45 个字上下，读写都不累 */
.le-main {
  display: flex;
  flex-direction: column;
  gap: 16px;
  max-width: 840px;
  padding-bottom: 8px;
}

.le-mode {
  display: flex;
  flex-direction: column;
  gap: 8px;

  p {
    margin: 0;
  }
}

.le-mode__off {
  font-size: 12px;
}

.le-card {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 20px;

  .atx-hint,
  .atx-sub {
    margin: 0;
  }
}

.le-card__head {
  display: flex;
  gap: 8px;
  align-items: center;

  &--gap {
    padding-top: 20px;
    margin-top: 12px;
    border-top: 1px solid var(--at-line-soft);
  }
}

.le-ocr-select {
  width: 280px;
  margin-top: 4px;
}

.le-vars {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  padding: 4px 0;
}

.le-vars__label {
  margin-right: 4px;
  font-size: 13px;
  color: var(--at-muted);
}

.le-var {
  display: inline-flex;
  gap: 6px;
  align-items: center;
  height: 28px;
  padding: 0 10px;
  font: inherit;
  font-size: 13px;
  color: var(--at-text);
  cursor: pointer;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: 6px;
  transition:
    color 0.15s,
    border-color 0.15s,
    background-color 0.15s;

  code {
    font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    font-size: 12px;
    color: var(--at-faint);
  }

  small {
    font-size: 12px;
    color: var(--at-faint);
  }

  &:hover:not(.is-auto) {
    color: var(--at-blue-ink);
    background: var(--at-blue-soft);
    border-color: var(--at-blue-line);
  }

  &:focus-visible {
    outline: 2px solid var(--at-blue);
    outline-offset: 1px;
  }

  &.is-auto {
    cursor: default;
    background: var(--at-fill);
    border-color: transparent;
  }
}

.le-var__ok {
  font-size: 13px;
  color: var(--at-green-dot);
}

.le-task :deep(.el-textarea__inner) {
  padding: 14px 16px 28px;
  font-size: 15px;
  line-height: 1.75;
  color: var(--at-ink);
}

.le-warn {
  display: flex;
  gap: 6px;
  align-items: center;
  margin: 4px 0 0;
  font-size: 13px;
  color: var(--at-amber);
}

/* 进阶设置：一行一项，左边说明、右边控件 */
.le-set {
  display: flex;
  gap: 24px;
  align-items: center;
  justify-content: space-between;
  padding: 14px 0;

  & + & {
    border-top: 1px solid var(--at-line-soft);
  }

  &:last-child {
    padding-bottom: 0;
  }
}

.le-set__text {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
  max-width: 460px;
}

.le-set__label {
  font-size: 14px;
  font-weight: 500;
  color: var(--at-ink);
}

.le-set__seg {
  flex: 0 0 auto;
  gap: 4px;
}

.le-set__slider {
  display: flex;
  flex: 0 0 auto;
  gap: 16px;
  align-items: center;
  width: 240px;

  .el-slider {
    flex: 1;
  }

  output {
    width: 28px;
    font-size: 14px;
    font-weight: 500;
    color: var(--at-ink);
    text-align: right;
  }
}

.le-item {
  padding: 12px;
  margin-bottom: 12px;
  background: var(--at-fill);
  border-radius: var(--at-radius-sm);
}

.le-item__head {
  display: flex;
  gap: 8px;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8px;
}

.le-item__name {
  max-width: 320px;
}

.le-item__grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 12px;

  label {
    display: flex;
    flex-direction: column;
    gap: 4px;
  }
}

.le-code :deep(.el-textarea__inner) {
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 13px;
}

.le-refs {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding-top: 16px;
  margin-top: 16px;
  border-top: 1px solid var(--at-line-soft);
}

.le-refs__select {
  width: 100%;
  margin-top: 2px;
}

@media (max-width: 1000px) {
  .le {
    grid-template-columns: minmax(0, 1fr);
  }

  .le-nav {
    display: none;
  }

  .le-set {
    flex-direction: column;
    gap: 10px;
    align-items: flex-start;
  }
}
</style>
