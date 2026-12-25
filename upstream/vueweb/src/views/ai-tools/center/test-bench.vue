<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDatePicker, ElIcon, ElInput, ElInputNumber, ElMessage, ElOption, ElSelect, ElSwitch, ElUpload, type UploadFile } from 'element-plus';
import { Close, Plus, UploadFilled } from '@element-plus/icons-vue';
import {
  type AiParamSpec,
  type AiToolDefinition,
  AiToolRunError,
  type AiToolRunProgress,
  type AiToolRunResult,
  type AiToolRunStep,
  type AiToolsMeta,
  confirmAiToolTrial,
  isJudgementParam,
  runProgressText,
  testAiTool,
  testAiToolNode,
  toolErrorMessage,
} from '@/service/api/ai-tools';
import { handleQuotaError, notifyQuotaChanged } from '@/service/api/ai-quota';
import { PARAM_TYPE_META_MAP } from './param-types';
import RunSteps from './workflow/run-steps.vue';
import { findNode, nodeVars, seedVars, wfContext } from './workflow/model';
import { extName } from '@/utils/ext-name';
import { SAMPLE_MAX_COUNT, photoProblem, uploadSampleImage } from '../shared/sample-image';
import { MISSING_NOTE, RIGHT_PART_TEXT, RIGHT_TEXT, WRONG_WHY, checkOf, checkText, engineName } from '../shared/checks';

/**
 * 测试台：左边约四成放样例输入，右边约六成放结果。
 * 结果区在运行前就按输出字段摆好结构（待生成），运行后原地填上结果、把握度和依据。
 * 调 POST /tools/{id}/test（跑草稿）；图片直接读成 data: URL 发过去（≤10MB）。
 *
 * 工作流方式是后台异步跑的：运行中下面的「执行过程」一步步刷新；跑完每一步都能点开看输入输出，
 * 也能「只重跑这一步」（上游的结果沿用这次运行的，不用整条重来）。
 */

defineOptions({ name: 'TestBench' });

const props = defineProps<{
  toolId: number | null;
  definition: AiToolDefinition;
  meta: AiToolsMeta | null;
  /** 草稿有未保存改动时先保存 */
  dirty: boolean;
}>();

const emit = defineEmits<{
  (e: 'save-first'): void;
  /** 工作流的执行过程变了（跑完 / 重跑了一步 / 清空）：画布上同步标出来 */
  (e: 'steps', steps: AiToolRunStep[] | null): void;
  (e: 'locate', nodeId: string): void;
  /** 人看过结果说对不对，后台已经记下：发布资格跟着变 */
  (e: 'confirmed'): void;
  /** 刚说了有不对的：不等后台回话，先不让发布。新跑一次或改说都对就还原 */
  (e: 'doubt', on: boolean): void;
}>();

interface ImgItem {
  name: string;
  /** 界面上显示用 */
  dataUrl: string;
  /** 总开关开着：先传文件，发给后台的是地址 */
  url?: string;
  state?: 'uploading' | 'done' | 'failed';
  file?: File;
}

const values = reactive<Record<string, unknown>>({});
const images = reactive<Record<string, ImgItem[]>>({});
const jsonErrors = reactive<Record<string, string>>({});
const dynamicOutputText = ref('');

const running = ref(false);
const result = ref<AiToolRunResult | null>(null);
const errorText = ref('');

watch(
  () => props.definition.inputs.map((p) => p.key).join(','),
  () => {
    const keep = new Set(props.definition.inputs.map((p) => p.key));
    Object.keys(values).forEach((k) => {
      if (!keep.has(k)) Reflect.deleteProperty(values, k);
    });
  },
);

const MAX_MB = 10;
const MAX_IMAGES = extName.enabled ? SAMPLE_MAX_COUNT : 6;
const TABLE_PLACEHOLDER = '[{"c1": "..."}]';
const JSON_PLACEHOLDER = '{"字段": "值"}';

function onPick(key: string, multi: boolean, file: UploadFile) {
  const raw = file.raw;
  if (!raw) return;
  if (!raw.type.startsWith('image/')) {
    ElMessage.warning('这里只能放图片');
    return;
  }
  if (extName.enabled) {
    pickAndUpload(key, multi, raw);
    return;
  }
  if (raw.size > MAX_MB * 1024 * 1024) {
    ElMessage.warning(`「${raw.name}」超过 ${MAX_MB}MB，换一张小一点的`);
    return;
  }
  const reader = new FileReader();
  reader.onload = () => {
    const list = images[key] ?? [];
    const item = { name: raw.name, dataUrl: String(reader.result) };
    images[key] = multi ? [...list, item].slice(0, MAX_IMAGES) : [item];
  };
  reader.readAsDataURL(raw);
}

function pickAndUpload(key: string, multi: boolean, file: File) {
  const problem = photoProblem(file);
  if (problem) {
    ElMessage.warning(problem);
    return;
  }
  const list = images[key] ?? [];
  if (multi && list.length >= MAX_IMAGES) {
    ElMessage.warning(`一次最多 ${MAX_IMAGES} 张照片`);
    return;
  }
  images[key] = [...(multi ? list : []), { name: file.name, dataUrl: URL.createObjectURL(file), file }];
  const added = images[key].at(-1);
  if (added) sendImage(added);
}

async function sendImage(item: ImgItem) {
  if (!item.file) return;
  item.state = 'uploading';
  try {
    item.url = await uploadSampleImage(item.file);
    item.state = 'done';
  } catch {
    item.state = 'failed';
  }
}

const imageUrl = (i: ImgItem) => (extName.enabled ? i.url : i.dataUrl);

function removeImage(key: string, idx: number) {
  images[key]?.splice(idx, 1);
}

function canAddImage(p: AiParamSpec): boolean {
  const count = images[p.key]?.length ?? 0;
  return p.type === 'images' ? count < MAX_IMAGES : count === 0;
}

function parseJsonField(key: string, text: string) {
  if (!text.trim()) {
    Reflect.deleteProperty(jsonErrors, key);
    Reflect.deleteProperty(values, key);
    return;
  }
  try {
    values[key] = JSON.parse(text);
    Reflect.deleteProperty(jsonErrors, key);
  } catch {
    jsonErrors[key] = 'JSON 格式不对，检查一下引号和逗号';
  }
}

function setValue(key: string, v: unknown) {
  values[key] = v;
}

// 模板里不写类型断言，取值统一走这几个函数
function numberValue(key: string): number | undefined {
  const v = values[key];
  return typeof v === 'number' ? v : undefined;
}

function textValue(key: string): string {
  const v = values[key];
  return typeof v === 'string' ? v : '';
}

function choiceValue(p: AiParamSpec): string | string[] {
  const v = values[p.key];
  if (p.type === 'multi_enum') return Array.isArray(v) ? v.map(String) : [];
  return typeof v === 'string' ? v : '';
}

const dynamicOutputs = computed<AiParamSpec[] | undefined>(() => {
  if (!props.definition.dynamic_outputs) return undefined;
  return dynamicOutputText.value
    .split('\n')
    .map((s) => s.trim())
    .filter(Boolean)
    .slice(0, 60)
    .map((label, i) => ({ key: `o${i + 1}`, label, type: 'text' as const }));
});

const outputSpecs = computed<AiParamSpec[]>(() => dynamicOutputs.value ?? props.definition.outputs);

function inputValue(p: AiParamSpec): unknown {
  if (p.type === 'image') {
    const first = images[p.key]?.[0];
    return first && imageUrl(first);
  }
  if (p.type === 'images') return images[p.key]?.map(imageUrl);
  if (p.type === 'file' || p.type === 'files') {
    const list = String(values[p.key] ?? '')
      .split('\n')
      .map((s) => s.trim())
      .filter(Boolean)
      .map((u) => ({ name: u.split('/').pop() ?? u, url: u }));
    return p.type === 'file' ? list[0] : list;
  }
  return values[p.key];
}

function isEmpty(v: unknown): boolean {
  return v === undefined || v === null || v === '' || (Array.isArray(v) && !v.length);
}

function buildInputs(): Record<string, unknown> | null {
  const out: Record<string, unknown> = {};
  const missing = props.definition.inputs.find((p) => p.required && isEmpty(inputValue(p)));
  if (missing) {
    ElMessage.warning(`「${missing.label}」是必填的，先填上再运行`);
    return null;
  }
  props.definition.inputs.forEach((p) => {
    const v = inputValue(p);
    if (!isEmpty(v)) out[p.key] = v;
  });
  return out;
}

// 工作流的运行进度和每一步的记录（单步处理用不到，一直是空的）
const isWorkflow = computed(() => props.definition.logic.mode === 'workflow');
const progress = ref<AiToolRunProgress | null>(null);
const steps = ref<AiToolRunStep[]>([]);
const rerunning = ref<string | null>(null);
const rerunDone = ref<string[]>([]);

async function run() {
  if (!props.toolId || props.dirty) {
    emit('save-first');
    return;
  }
  if (Object.keys(jsonErrors).length) {
    ElMessage.warning('有一处 JSON 格式不对，改好再运行');
    return;
  }
  if (props.definition.dynamic_outputs && !dynamicOutputs.value?.length) {
    ElMessage.warning(`这个${extName.tool}是动态出参：先在左侧写下要提取的字段`);
    return;
  }
  const notReady = Object.values(images).flat().find((i) => i.state === 'uploading' || i.state === 'failed');
  if (notReady) {
    ElMessage.warning(notReady.state === 'uploading' ? '照片还在上传，传完再运行' : `「${notReady.name}」没传上，点它重传或者移除`);
    return;
  }
  const inputs = buildInputs();
  if (!inputs) return;
  running.value = true;
  errorText.value = '';
  progress.value = null;
  steps.value = [];
  rerunDone.value = [];
  emit('steps', null);
  try {
    result.value = await testAiTool(props.toolId, inputs, dynamicOutputs.value, {
      onProgress: (p) => {
        progress.value = p;
        steps.value = p.steps;
      },
    });
    steps.value = result.value.steps ?? [];
    notifyQuotaChanged();
  } catch (error) {
    if (!handleQuotaError(error)) errorText.value = toolErrorMessage(error, '测试失败');
    // 工作流跑到一半失败：前面几步的结果照样留着看
    if (error instanceof AiToolRunError) {
      steps.value = error.steps;
      notifyQuotaChanged();
    }
    result.value = null;
  } finally {
    running.value = false;
    progress.value = null;
    emit('steps', steps.value.length ? steps.value : null);
  }
}

// ---- 工作流：执行过程 ----

const wfCtx = computed(() => wfContext(props.definition, props.meta));
const stepsTotal = computed(() => progress.value?.steps_total ?? wfCtx.value.wf.nodes.filter((n) => n.type !== 'start' && n.type !== 'end').length);

function stepLabel(nodeId: string, key: string): string {
  const spec = nodeVars(wfCtx.value, findNode(wfCtx.value.wf, nodeId)).find((v) => v.key === key);
  return spec?.label || key;
}

/** 只重跑一个节点：输入用左边现在填的，上游节点的结果沿用这次运行里的 */
async function rerunStep(step: AiToolRunStep) {
  if (!props.toolId || props.dirty) {
    emit('save-first');
    return;
  }
  const inputs = buildInputs();
  if (!inputs) return;
  rerunning.value = step.node_id;
  try {
    const fresh = await testAiToolNode(props.toolId, step.node_id, inputs, seedVars(steps.value));
    steps.value = steps.value.map((s) => (s.node_id === step.node_id ? { ...fresh, seq: s.seq } : s));
    if (!rerunDone.value.includes(step.node_id)) rerunDone.value.push(step.node_id);
    emit('steps', steps.value);
    notifyQuotaChanged();
    ElMessage.success(`「${step.node_name}」重跑完了。下面的最终结果还是整次运行时的，要更新请重新运行测试`);
  } catch (error) {
    if (!handleQuotaError(error)) ElMessage.error(toolErrorMessage(error, '这一步重跑失败'));
  } finally {
    rerunning.value = null;
  }
}

const ORIGIN_LABELS: Record<string, string> = { llm: '模型给出', ocr: '证照识别', rule: '按规则算出', input: '填表人填写', knowledge: '资料' };

function originText(key: string): string {
  const o = result.value?.origins?.[key];
  if (!o) return '';
  const kind = ORIGIN_LABELS[o.kind] ?? o.kind;
  return o.name && o.kind !== 'input' ? `${o.name} · ${kind}` : kind;
}

// ---- 说对不对（总开关开着才有）：都对才能发布，后台按这次运行的内容核对 ----

const verdict = ref<'right' | 'wrong' | null>(null);
const judging = ref(false);
watch(result, () => {
  verdict.value = null;
  emit('doubt', false);
});

async function judge(ok: boolean) {
  const runId = result.value?.run_id;
  if (!props.toolId || !runId || judging.value) return;
  judging.value = true;
  if (!ok) emit('doubt', true);
  try {
    await confirmAiToolTrial(props.toolId, runId, { ok });
    verdict.value = ok ? 'right' : 'wrong';
    if (ok) emit('doubt', false);
    emit('confirmed');
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, '没记上，请再点一次'));
  } finally {
    judging.value = false;
  }
}

// ---- 结果 ----

function showValue(v: unknown): string {
  if (v === null || v === undefined || v === '') return '';
  if (typeof v === 'boolean') return v ? '是' : '否';
  if (Array.isArray(v)) {
    if (!v.length) return '';
    return v.every((x) => x && typeof x === 'object') ? JSON.stringify(v, null, 2) : v.map(String).join('、');
  }
  if (typeof v === 'object') return JSON.stringify(v, null, 2);
  return String(v);
}

function confidenceView(c: number | null | undefined): { text: string; tone: 'ok' | 'mid' | 'low' | 'none' } {
  if (typeof c !== 'number') return { text: '—', tone: 'none' };
  const text = `${Math.round(c * 100)}%`;
  if (c >= 0.85) return { text, tone: 'ok' };
  return { text, tone: c >= 0.6 ? 'mid' : 'low' };
}

const CHECK_TONE = { ok: 'ok', unknown: 'none', review: 'mid', missing: 'low' } as const;

/** 有检查结论就写结论（校验通过 / 请核对 / 有疑点 / 没认出），没有的照旧写把握度 */
function sureView(key: string) {
  const c = checkOf(result.value, key);
  return c ? { text: checkText(c), tone: CHECK_TONE[c.level] } : confidenceView(result.value?.confidence[key]);
}

/** 运行前也有：按输出字段摆好的结构 */
const rows = computed(() =>
  outputSpecs.value.map((spec) => {
    const r = result.value;
    return {
      key: spec.key,
      label: spec.label || spec.key,
      type: PARAM_TYPE_META_MAP[spec.type]?.label ?? spec.type,
      judgement: isJudgementParam(spec),
      value: r ? showValue(r.outputs[spec.key]) : '',
      confidence: sureView(spec.key),
      evidence: r?.evidence?.[spec.key] ?? '',
      origin: originText(spec.key),
    };
  }),
);

const stage = computed<'running' | 'done' | 'idle'>(() => {
  if (running.value) return 'running';
  return result.value ? 'done' : 'idle';
});

const someMissing = computed(() => Object.values(result.value?.checks ?? {}).some((c) => c.level === 'missing'));

const metaText = computed(() => {
  const r = result.value;
  if (!r) return '';
  const head = r.steps ? `工作流 ${r.steps.filter((s) => s.status === 'succeeded').length} 步` : extName.enabled ? engineName(props.definition.logic.mode) : r.model;
  const parts = [head, `耗时 ${(r.duration_ms / 1000).toFixed(1)} 秒`, `消耗 ${r.points} 点`];
  if (r.repair_rounds) parts.push(`自动修正 ${r.repair_rounds} 轮`);
  return parts.join(' · ');
});

const runningText = computed(() => {
  if (!isWorkflow.value) return 'AI 正在处理，通常需要几秒到几十秒。';
  const text = progress.value ? runProgressText(progress.value) : '';
  return text ? `正在运行：${text}` : '已交给后台运行，马上开始…';
});

const runLabel = computed(() => {
  if (running.value) return '正在运行…';
  return !props.toolId || props.dirty ? '保存并运行' : '运行测试';
});
</script>

<template>
  <div class="tb">
    <!-- 左：样例输入 -->
    <section class="tb-col atx-panel">
      <header class="tb-col__head">
        <h2 class="atx-h2">样例输入</h2>
        <p class="atx-sub">按{{ extName.tool }}的输入字段准备一份样例。</p>
      </header>

      <div class="tb-col__body">
        <p v-if="!definition.inputs.length" class="atx-sub">这个{{ extName.tool }}还没有输入字段。</p>

        <div v-for="p in definition.inputs" :key="p.key" class="tb-field">
          <div class="tb-field__label">
            <span>{{ p.label || p.key }}</span>
            <span v-if="p.required" class="tb-field__req" title="必填">*</span>
            <span v-else class="atx-hint">选填</span>
          </div>

          <template v-if="p.type === 'image' || p.type === 'images'">
            <ElUpload
              v-if="!(images[p.key]?.length)"
              drag
              class="tb-drop"
              :auto-upload="false"
              :show-file-list="false"
              accept="image/*"
              :multiple="p.type === 'images'"
              :on-change="(f: UploadFile) => onPick(p.key, p.type === 'images', f)"
            >
              <ElIcon class="tb-drop__icon"><UploadFilled /></ElIcon>
              <div class="tb-drop__title">点击或拖拽图片到这里</div>
              <div class="tb-drop__note">支持 JPG、PNG，单张不超过 {{ MAX_MB }}MB{{ p.type === 'images' ? `，最多 ${MAX_IMAGES} 张` : '' }}</div>
            </ElUpload>
            <div v-else class="tb-images">
              <div v-for="(img, idx) in images[p.key] ?? []" :key="idx" class="tb-image">
                <img :src="img.dataUrl" :alt="img.name" />
                <span v-if="img.state === 'uploading'" class="tb-image__state" role="status">上传中…</span>
                <button v-else-if="img.state === 'failed'" type="button" class="tb-image__state" @click="sendImage(img)">没传上，点这里重传</button>
                <button type="button" class="tb-image__rm" :aria-label="`移除「${img.name}」`" @click="removeImage(p.key, idx)">
                  <ElIcon><Close /></ElIcon>
                </button>
              </div>
              <ElUpload
                v-if="canAddImage(p)"
                :auto-upload="false"
                :show-file-list="false"
                accept="image/*"
                multiple
                :on-change="(f: UploadFile) => onPick(p.key, true, f)"
              >
                <div class="tb-image tb-image--add">
                  <ElIcon><Plus /></ElIcon>
                  再加一张
                </div>
              </ElUpload>
            </div>
          </template>

          <ElInput
            v-else-if="p.type === 'file' || p.type === 'files'"
            :model-value="String(values[p.key] ?? '')"
            type="textarea"
            :autosize="{ minRows: 2, maxRows: 6 }"
            :placeholder="p.type === 'files' ? '文件链接，一行一个' : '文件链接'"
            @update:model-value="(v: string) => setValue(p.key, v)"
          />

          <ElInputNumber
            v-else-if="p.type === 'number'"
            :model-value="numberValue(p.key)"
            controls-position="right"
            class="tb-narrow"
            @update:model-value="(v) => setValue(p.key, v)"
          />

          <ElDatePicker
            v-else-if="p.type === 'date' || p.type === 'datetime'"
            :model-value="textValue(p.key)"
            :type="p.type === 'date' ? 'date' : 'datetime'"
            :value-format="p.type === 'date' ? 'YYYY-MM-DD' : 'YYYY-MM-DD HH:mm'"
            class="tb-narrow"
            @update:model-value="(v: string) => setValue(p.key, v)"
          />

          <ElSwitch v-else-if="p.type === 'boolean'" :model-value="Boolean(values[p.key])" :aria-label="p.label" @update:model-value="(v) => setValue(p.key, v)" />

          <ElSelect
            v-else-if="p.type === 'enum' || p.type === 'multi_enum'"
            :model-value="choiceValue(p)"
            :multiple="p.type === 'multi_enum'"
            clearable
            placeholder="请选择"
            @update:model-value="(v) => setValue(p.key, v)"
          >
            <ElOption v-for="o in p.enum ?? []" :key="o" :label="o" :value="o" />
          </ElSelect>

          <template v-else-if="p.type === 'table' || p.type === 'json'">
            <ElInput
              type="textarea"
              :autosize="{ minRows: 4, maxRows: 12 }"
              class="tb-code"
              :placeholder="p.type === 'table' ? TABLE_PLACEHOLDER : JSON_PLACEHOLDER"
              @update:model-value="(v: string) => parseJsonField(p.key, v)"
            />
            <div v-if="jsonErrors[p.key]" class="tb-err" role="alert">{{ jsonErrors[p.key] }}</div>
          </template>

          <!-- 文本一律多行：补充说明这类输入经常不止一句 -->
          <ElInput
            v-else
            :model-value="String(values[p.key] ?? '')"
            type="textarea"
            :autosize="{ minRows: p.type === 'long_text' ? 4 : 2, maxRows: 12 }"
            :placeholder="p.description || `填写${p.label}`"
            @update:model-value="(v: string) => setValue(p.key, v)"
          />
        </div>

        <div v-if="definition.dynamic_outputs" class="tb-field">
          <div class="tb-field__label">
            <span>要提取的字段</span>
            <span class="atx-hint">动态出参，一行一个</span>
          </div>
          <ElInput v-model="dynamicOutputText" type="textarea" :autosize="{ minRows: 4, maxRows: 10 }" placeholder="设备名称&#10;型号&#10;额定功率" />
        </div>
      </div>

      <footer class="tb-col__foot">
        <ElButton type="primary" :loading="running" @click="run">{{ runLabel }}</ElButton>
        <span class="atx-hint">测试按实际消耗扣 AI 额度；记录标为「测试」，不计入成功率。</span>
      </footer>
    </section>

    <!-- 右：运行结果 -->
    <section class="tb-col atx-panel" aria-live="polite">
      <header class="tb-col__head">
        <h2 class="atx-h2">运行结果</h2>
        <p class="atx-sub">
          <template v-if="stage === 'running'">{{ runningText }}</template>
          <template v-else-if="stage === 'done'">{{ metaText }}</template>
          <template v-else>运行后，结果会按下面的结构逐项填入。</template>
        </p>
      </header>

      <div class="tb-col__body">
        <ElAlert v-if="errorText" type="error" :closable="false" show-icon :title="errorText" class="tb-alert" />

        <p v-if="!rows.length" class="atx-sub">
          {{ definition.dynamic_outputs ? '在左侧写下要提取的字段，这里会列出结果结构。' : `这个${extName.tool}还没有输出字段。` }}
        </p>

        <div v-else class="tb-rows" :class="`is-${stage}`" role="table" aria-label="输出结果">
          <div class="tb-row tb-row--head" role="row">
            <span role="columnheader">输出字段</span>
            <span role="columnheader">AI 结果</span>
            <span role="columnheader" class="tb-row__conf">把握</span>
          </div>
          <div v-for="r in rows" :key="r.key" class="tb-row" role="row">
            <div role="cell" class="tb-row__field">
              <span class="tb-row__label">{{ r.label }}</span>
              <span class="atx-hint">
                {{ r.type }}
                <template v-if="r.judgement"> · 需确认</template>
              </span>
            </div>
            <div role="cell" class="tb-row__value">
              <span v-if="stage === 'running'" class="tb-skeleton" aria-label="识别中" />
              <span v-else-if="stage === 'idle'" class="tb-pending">待生成</span>
              <template v-else>
                <span v-if="r.value" class="tb-value">{{ r.value }}</span>
                <span v-else class="tb-pending">（空）</span>
                <span v-if="r.evidence" class="tb-evidence">依据：{{ r.evidence }}</span>
                <span v-if="r.origin" class="tb-evidence">来自：{{ r.origin }}</span>
              </template>
            </div>
            <div role="cell" class="tb-row__conf" :class="`is-${r.confidence.tone}`">{{ stage === 'done' ? r.confidence.text : '—' }}</div>
          </div>
        </div>

        <template v-if="result">
          <p v-if="result.notes" class="tb-note">
            <b>AI 备注</b>
            {{ result.notes }}
          </p>
          <p v-if="result.sources?.length" class="tb-note">
            <b>参考资料</b>
            {{ result.sources.map((s) => s.name).join('、') }}
          </p>
          <ul v-if="result.warnings.length" class="tb-warnings">
            <li v-for="(w, i) in result.warnings" :key="i">{{ w }}</li>
          </ul>
          <div v-if="extName.enabled && stage === 'done'" class="tb-judge" role="group" aria-label="这次的结果对不对">
            <p v-if="verdict === 'right'" class="tb-judge__ok" role="status">记下了：这次都对，可以发布了。</p>
            <p v-else-if="verdict === 'wrong'" role="status">记下了：{{ WRONG_WHY }}。</p>
            <p v-else>请对着资料看一遍。都对，才能发布。{{ someMissing ? `${MISSING_NOTE}。` : '' }}</p>
            <ElButton v-if="verdict !== 'right'" :type="verdict ? undefined : 'primary'" :loading="judging" @click="judge(true)">{{ someMissing ? RIGHT_PART_TEXT : RIGHT_TEXT }}</ElButton>
            <ElButton v-if="verdict !== 'wrong'" :disabled="judging" @click="judge(false)">有不对的</ElButton>
          </div>
        </template>

        <template v-if="isWorkflow && (steps.length || running)">
          <h3 class="atx-h3 tb-steps__title">
            执行过程
            <span class="atx-hint">点开一步，看它拿到了什么、给出了什么</span>
          </h3>
          <RunSteps
            :steps="steps"
            :running="running"
            :total="stepsTotal"
            :label-of="stepLabel"
            :rerunnable="!running"
            :rerunning="rerunning"
            :rerun-done="rerunDone"
            locatable
            @rerun="rerunStep"
            @locate="(id) => emit('locate', id)"
          />
        </template>
      </div>
    </section>
  </div>
</template>

<style scoped lang="scss">
.tb-judge {
  padding: 12px;
  margin-top: 16px;
  background: var(--at-fill);
  border-radius: 8px;

  p {
    margin: 0;
  }

  .el-button {
    margin-top: 8px;
  }
}

.tb-judge__ok {
  color: var(--at-green);
}

.tb-image__state {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 4px;
  font: inherit;
  font-size: 12px;
  color: #fff;
  background: rgb(16 24 40 / 55%);
  border: none;
}

.tb {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 3fr);
  gap: 16px;
  height: 100%;
  min-height: 0;
}

.tb-col {
  display: flex;
  flex-direction: column;
  min-width: 0;
  min-height: 0;
}

.tb-col__head {
  flex: 0 0 auto;
  padding: 20px 24px 16px;
  border-bottom: 1px solid var(--at-line-soft);
}

.tb-col__body {
  flex: 1;
  min-height: 0;
  padding: 20px 24px;
  overflow: auto;
}

.tb-col__foot {
  display: flex;
  flex: 0 0 auto;
  gap: 16px;
  align-items: center;
  padding: 14px 24px;
  border-top: 1px solid var(--at-line-soft);

  .el-button {
    flex: 0 0 auto;
    min-width: 112px;
  }
}

.tb-field {
  & + & {
    margin-top: 20px;
  }

  .el-select {
    width: 100%;
  }
}

.tb-field__label {
  display: flex;
  gap: 6px;
  align-items: baseline;
  margin-bottom: 8px;
  font-size: 14px;
  font-weight: 500;
  color: var(--at-ink);

  .atx-hint {
    font-weight: 400;
  }
}

.tb-field__req {
  color: var(--at-red);
}

.tb-narrow {
  width: 220px;
}

.tb-code :deep(.el-textarea__inner) {
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 13px;
}

/* 上传区做大：样例图是测试的主角 */
.tb-drop {
  :deep(.el-upload) {
    display: block;
  }

  :deep(.el-upload-dragger) {
    display: flex;
    flex-direction: column;
    gap: 4px;
    align-items: center;
    justify-content: center;
    min-height: 176px;
    padding: 24px;
    background: var(--at-fill);
    border: 1px dashed #c3cad5;
    border-radius: var(--at-radius);
    transition:
      border-color 0.15s,
      background-color 0.15s;

    &:hover,
    &.is-dragover {
      background: var(--at-blue-soft);
      border-color: var(--at-blue);
    }
  }
}

.tb-drop__icon {
  margin-bottom: 4px;
  font-size: 36px;
  color: var(--at-faint);
}

.tb-drop__title {
  font-size: 14px;
  font-weight: 500;
  color: var(--at-ink);
}

.tb-drop__note {
  font-size: 12px;
  color: var(--at-faint);
}

.tb-images {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
}

.tb-image {
  position: relative;
  width: 120px;
  height: 120px;
  overflow: hidden;
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius-sm);

  img {
    width: 100%;
    height: 100%;
    object-fit: cover;
  }

  &--add {
    display: flex;
    flex-direction: column;
    gap: 6px;
    align-items: center;
    justify-content: center;
    font-size: 13px;
    color: var(--at-muted);
    cursor: pointer;
    background: var(--at-fill);
    border: 1px dashed #c3cad5;
    transition:
      color 0.15s,
      border-color 0.15s;

    .el-icon {
      font-size: 18px;
    }

    &:hover {
      color: var(--at-blue-ink);
      border-color: var(--at-blue);
    }
  }
}

.tb-image__rm {
  position: absolute;
  top: 4px;
  right: 4px;
  display: flex;
  align-items: center;
  justify-content: center;
  width: 24px;
  height: 24px;
  padding: 0;
  color: #fff;
  cursor: pointer;
  background: rgb(16 24 40 / 62%);
  border: none;
  border-radius: 50%;

  &:hover {
    background: rgb(16 24 40 / 85%);
  }

  &:focus-visible {
    outline: 2px solid #fff;
    outline-offset: -3px;
  }
}

.tb-err {
  margin-top: 6px;
  font-size: 12px;
  color: var(--at-red);
}

.tb-alert {
  margin-bottom: 16px;
}

/* ---- 结果结构 ---- */

.tb-rows {
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius-sm);
}

.tb-row {
  display: grid;
  grid-template-columns: minmax(112px, 0.9fr) minmax(0, 2.4fr) 56px;
  gap: 16px;
  align-items: start;
  padding: 14px 16px;

  & + & {
    border-top: 1px solid var(--at-line-soft);
  }

  &--head {
    padding: 10px 16px;
    font-size: 12px;
    color: var(--at-faint);
    background: var(--at-fill);
    border-radius: var(--at-radius-sm) var(--at-radius-sm) 0 0;
  }
}

.tb-row__field {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.tb-row__label {
  font-size: 14px;
  font-weight: 500;
  color: var(--at-ink);
  overflow-wrap: anywhere;
}

.tb-row__value {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
  min-height: 22px;
}

.tb-value {
  font-size: 14px;
  line-height: 1.7;
  color: var(--at-ink);
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.tb-pending {
  font-size: 14px;
  color: #8a93a1;
}

.tb-evidence {
  font-size: 12px;
  line-height: 1.6;
  color: var(--at-faint);
  overflow-wrap: anywhere;
}

.tb-skeleton {
  display: block;
  width: 62%;
  height: 12px;
  margin-top: 5px;
  background: linear-gradient(90deg, var(--at-fill-strong) 25%, var(--at-line-soft) 40%, var(--at-fill-strong) 60%);
  background-size: 300% 100%;
  border-radius: 6px;
  animation: tb-shimmer 1.4s ease-in-out infinite;

  .tb-row:nth-child(odd) & {
    width: 44%;
  }
}

.tb-row__conf {
  font-size: 13px;
  color: var(--at-muted);
  text-align: right;

  &.is-mid {
    color: var(--at-amber);
  }

  &.is-low {
    font-weight: 500;
    color: var(--at-red);
  }
}

.tb-note {
  margin: 16px 0 0;
  font-size: 13px;
  line-height: 1.7;
  color: var(--at-text);

  b {
    margin-right: 8px;
    font-weight: 500;
    color: var(--at-muted);
  }
}

.tb-steps__title {
  display: flex;
  gap: 10px;
  align-items: baseline;
  margin: 24px 0 10px;

  .atx-hint {
    font-weight: 400;
  }
}

.tb-warnings {
  padding: 10px 14px 10px 30px;
  margin: 16px 0 0;
  font-size: 13px;
  line-height: 1.7;
  color: var(--at-amber);
  background: var(--at-amber-soft);
  border-radius: var(--at-radius-sm);
}

@keyframes tb-shimmer {
  from {
    background-position: 100% 0;
  }

  to {
    background-position: 0 0;
  }
}

@media (prefers-reduced-motion: reduce) {
  .tb-skeleton {
    animation: none;
  }
}

@media (max-width: 1000px) {
  .tb {
    grid-template-columns: minmax(0, 1fr);
    grid-auto-rows: max-content;
    overflow: auto;
  }

  .tb-col__body {
    flex: 0 0 auto;
    overflow: visible;
  }
}
</style>
