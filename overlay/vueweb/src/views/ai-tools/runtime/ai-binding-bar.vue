<script setup lang="ts">
import { computed, inject, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { ElButton, ElMessage, ElTooltip } from 'element-plus';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import {
  RUNTIME_CURRENT_MODEL_KEY,
  RUNTIME_FIELDS_KEY,
  RUNTIME_MODEL_KEY,
  RUNTIME_ROW_PATCH_KEY,
  RUNTIME_SCOPE_KEY,
  type RuntimeScope,
} from '@/views/form-designer/modules/runtime/context';
import { applyCurrentModelUpdates, isNestedRuntimeContext } from '@/views/form-designer/modules/runtime/utils/current-model';
import type { FormRuntimeMode } from '@/views/form-designer/modules/runtime/types';
import { useAuthStore } from '@/store/modules/auth';
import type { AiParamSpec, AiToolDefinition, AiToolResolved, AiToolRunResult } from '@/service/api/ai-tools';
import { isConsentError, isPhotoError, isJudgementParam, resolveToolError, runAiTool, runProgressText, sendAiToolFeedback, toolErrorMessage } from '@/service/api/ai-tools';
import { handleQuotaError, notifyQuotaChanged } from '@/service/api/ai-quota';
import {
  type AiBinding,
  type AiBindingOutput,
  type ConvertedOutput,
  buildDynamicOutputs,
  collectInputs,
  convertOutputForField,
  displayValue,
  ensureDirectory,
  filledSubformRows,
  findField,
  isEmptyValue,
  mergeByMode,
  needsDirectory,
  ownerSubformId,
  promptInputSpecs,
  readAiBindings,
} from '../shared/binding';
import CheckResultCard, { type CheckItem } from './check-result-card.vue';
import PromptInputsDialog from './prompt-inputs-dialog.vue';
import ToolPreviewCard, { type PreviewRow } from './tool-preview-card.vue';
import { useAiPreSubmit } from './use-ai-pre-submit';
import { resolveToolRef } from './use-resolved-tools';
import { extName } from '@/utils/ext-name';
import { checkOf, looksRight } from '../shared/checks';

/**
 * 挂在运行态字段下方的「AI 识别」按钮条（runtime-field.vue 锚点插入）。
 * 字段没挂工具时什么都不渲染；查看态不渲染。
 *
 * 第三批：触发多了「填完离开」「提交前」；确认多了「只提示不改值」（体检卡）；
 * 对照卡可就地改（edited_keys）、显示依据；判断类结果以服务端 must_confirm 为准强制走卡；
 * 入参可来自上下文 / 运行时输入；成员 / 部门出参按通讯录姓名对 id。
 */

defineOptions({ name: 'AiBindingBar' });

const props = defineProps<{
  field: FieldSchema;
  mode: FormRuntimeMode;
  /** 本字段当前值（RuntimeField 的 resolvedModel） */
  value: unknown;
}>();

const rootModelRef = inject(RUNTIME_MODEL_KEY, null);
const currentModelRef = inject(RUNTIME_CURRENT_MODEL_KEY, null);
const rowPatch = inject(RUNTIME_ROW_PATCH_KEY, null);
const fieldsRef = inject(RUNTIME_FIELDS_KEY, null);
const scope = inject<RuntimeScope | undefined>(RUNTIME_SCOPE_KEY, undefined);
const authStore = useAuthStore();

const bindings = computed<AiBinding[]>(() => readAiBindings(props.field));
const active = computed(() => bindings.value.length > 0 && props.mode !== 'view');
const buttonBindings = computed(() => bindings.value.filter((b) => b.trigger === 'button'));

interface BindingState {
  resolved: AiToolResolved | null;
  loading: boolean;
}
const states = ref<Record<string, BindingState>>({});

const allFields = computed<FieldSchema[]>(() => fieldsRef?.value ?? []);

async function ensureResolved(b: AiBinding): Promise<AiToolResolved | null> {
  const st = states.value[b.id] ?? { resolved: null, loading: false };
  if (st.resolved) return st.resolved;
  const resolved = await resolveToolRef(b.toolId, b.toolVersion);
  states.value = { ...states.value, [b.id]: { resolved, loading: false } };
  return resolved;
}

onMounted(() => {
  if (!active.value) return;
  bindings.value.forEach((b) => void ensureResolved(b));
});

function unavailableReason(b: AiBinding): string | null {
  const r = states.value[b.id]?.resolved;
  if (!r) return null;
  if (r.available) return null;
  switch (r.reason) {
    case 'not_found':
      return `${extName.tool}已被删除`;
    case 'not_visible':
      return `你没有这个${extName.tool}的使用权限`;
    case 'disabled':
      return `${extName.tool}已停用`;
    case 'not_published':
      return `${extName.tool}还没发布`;
    case 'version_missing':
      return `${extName.tool}版本不存在`;
    default:
      return `${extName.tool}暂不可用`;
  }
}

function buttonLabel(b: AiBinding): string {
  if (b.label?.trim()) return b.label.trim();
  const r = states.value[b.id]?.resolved;
  // 总开关开着：识别类的按钮统一叫「识别并填写」，判断、生成、检查照旧
  if (extName.enabled && !['classify', 'generate', 'check'].includes(r?.tool?.category ?? '')) return extName.run;
  return r?.tool?.name ? `AI ${shortVerb(r.tool.category)}` : extName.run;
}

/** 点一次大约几点，写在按钮旁边；后台没给就不写 */
function priceText(b: AiBinding): string {
  const r = states.value[b.id]?.resolved;
  return r?.available ? (r.price?.text ?? '') : '';
}

function shortVerb(category?: string): string {
  switch (category) {
    case 'classify':
      return '判断';
    case 'generate':
      return '生成';
    case 'check':
      return '检查';
    case 'extract':
      return '提取';
    default:
      return '识别';
  }
}

// ---------- 运行 ----------

type RunTrigger = 'button' | 'auto' | 'on_blur' | 'before_submit';

const running = ref<string | null>(null);
/** 工作流方式的工具运行中的进度（「第 2 步 / 共 4 步 · 节点名」）；单步处理的工具一直是空的 */
const progressText = ref('');
const preview = ref<{ binding: AiBinding; definition: AiToolDefinition; result: AiToolRunResult; rows: PreviewRow[]; specs: AiParamSpec[]; /** 弹卡以前已经直接写进去的 */ written?: string[] } | null>(null);
const previewVisible = ref(false);
const applying = ref(false);

const check = ref<{ binding: AiBinding; result: AiToolRunResult; items: CheckItem[]; submitFlow: boolean } | null>(null);
const checkVisible = ref(false);

const promptState = ref<{ specs: AiParamSpec[]; title: string } | null>(null);
const promptVisible = ref(false);
let promptResolver: ((values: Record<string, unknown> | null) => void) | null = null;

/** 卡片关掉时要通知的等待者（提交前流程靠它决定放不放行） */
let flowResolver: ((proceed: boolean) => void) | null = null;
let consentWarned = false;

const currentModel = computed<Record<string, unknown>>(() => (currentModelRef?.value as Record<string, unknown>) ?? {});
const rootModel = computed<Record<string, unknown>>(() => rootModelRef?.value ?? {});

function askPromptInputs(specs: AiParamSpec[], title: string): Promise<Record<string, unknown> | null> {
  return new Promise((resolve) => {
    promptResolver = resolve;
    promptState.value = { specs, title };
    promptVisible.value = true;
  });
}

function onPromptSubmit(values: Record<string, unknown>) {
  promptResolver?.(values);
  promptResolver = null;
}

function onPromptCancel() {
  promptResolver?.(null);
  promptResolver = null;
}

function waitForCard(): Promise<boolean> {
  return new Promise((resolve) => {
    flowResolver = resolve;
  });
}

function settleFlow(proceed: boolean) {
  const r = flowResolver;
  flowResolver = null;
  r?.(proceed);
}

function warn(trigger: RunTrigger, message: string) {
  if (trigger === 'button' || trigger === 'before_submit') ElMessage.warning(message);
}

interface Prepared {
  resolved: AiToolResolved;
  definition: AiToolDefinition;
  inputs: Record<string, unknown>;
  dynamicOutputs: AiParamSpec[];
  /** 对照卡 / 体检卡按这份出参说明展示 */
  specs: AiParamSpec[];
  notify: boolean;
}

/** 运行前的准备：解析工具、问运行时输入、收集入参、拼出参。有问题就提示并返回 null。 */
async function prepare(b: AiBinding, trigger: RunTrigger): Promise<Prepared | null> {
  const resolved = await ensureResolved(b);
  if (!resolved?.available || !resolved.definition) {
    warn(trigger, unavailableReason(b) ?? `${extName.tool}暂不可用`);
    return null;
  }
  const definition = resolved.definition;

  let promptValues: Record<string, unknown> | undefined;
  const promptSpecs = promptInputSpecs(b, definition);
  if (promptSpecs.length) {
    if (trigger !== 'button' && trigger !== 'before_submit') return null;
    const got = await askPromptInputs(promptSpecs, `${buttonLabel(b)} · 补充信息`);
    if (!got) return null;
    promptValues = got;
  }

  const { inputs, missing } = collectInputs(b, definition, {
    selfValue: props.value,
    currentModel: currentModel.value,
    rootModel: rootModel.value,
    fields: allFields.value,
    context: { user_name: authStore.userInfo.userName || '' },
    promptValues,
  });
  if (missing.length) {
    warn(trigger, `请先填写：${missing.join('、')}`);
    return null;
  }
  const notify = b.confirm === 'notify';
  if (!b.outputs.length && (!notify || definition.dynamic_outputs)) {
    warn(trigger, '这个绑定还没设置要填到哪些字段');
    return null;
  }
  const dynamicOutputs = b.outputs.length ? buildDynamicOutputs(b, definition, allFields.value) : [];
  if (b.outputs.length && !dynamicOutputs.length) {
    warn(trigger, '目标字段已不存在，请重新设置绑定');
    return null;
  }
  return { resolved, definition, inputs, dynamicOutputs, specs: dynamicOutputs.length ? dynamicOutputs : definition.outputs, notify };
}

function reportError(error: unknown, trigger: RunTrigger) {
  if (handleQuotaError(error)) return;
  const loud = trigger === 'button' || trigger === 'before_submit';
  if (isConsentError(error)) {
    if (loud || !consentWarned) ElMessage.warning(`${toolErrorMessage(error)}。请联系企业超级管理员在「${extName.center}」页完成外部 AI 授权。`);
    consentWarned = true;
    return;
  }
  // 照片本身的问题（没字、不是这种证照）：再点一次没有用，要重拍。自动认的也说一声，不然会以为还在认
  if (extName.enabled && isPhotoError(error)) {
    const text = toolErrorMessage(error);
    ElMessage.warning(text.includes('重拍') ? text : `${text}，请重拍`);
    return;
  }
  if (loud) ElMessage.error(toolErrorMessage(error));
}

/**
 * 跑一个绑定。返回值只对「提交前」有意义：false = 拦下这次提交。
 */
async function run(b: AiBinding, trigger: RunTrigger): Promise<boolean> {
  if (running.value) return true;
  const p = await prepare(b, trigger);
  if (!p) return true;

  running.value = b.id;
  progressText.value = '';
  try {
    if (!p.notify && needsDirectory(b, allFields.value)) await ensureDirectory();
    const result = await runAiTool(
      b.toolId,
      {
        inputs: p.inputs,
        version: p.resolved.version,
        dynamic_outputs: p.dynamicOutputs.length ? p.dynamicOutputs : undefined,
        context: {
          system_key: scope?.systemId,
          column_key: scope?.columnId,
          record_id: scope?.instanceId,
          field_id: props.field.id,
          binding_id: b.id,
          trigger,
          extra_rules: b.extraRules,
        },
      },
      {
        // 工作流方式的工具是分步跑的：把「第几步 / 共几步」显示在按钮旁边
        onProgress: (progress) => {
          progressText.value = runProgressText(progress);
        },
      },
    );
    notifyQuotaChanged();
    running.value = null;
    return await present(b, p, { result, trigger });
  } catch (error) {
    reportError(error, trigger);
    return true;
  } finally {
    running.value = null;
  }
}

/** 拿到结果后：体检卡 / 直接写入 / 对照卡 */
async function present(b: AiBinding, p: Prepared, got: { result: AiToolRunResult; trigger: RunTrigger }): Promise<boolean> {
  const { result, trigger } = got;
  if (p.notify) {
    check.value = { binding: b, result, items: buildCheckItems(p.specs, result), submitFlow: trigger === 'before_submit' };
    checkVisible.value = true;
    return waitForCard();
  }
  const rows = buildRows(b, p.specs, result);
  // 判断类结果以服务端口径为准：must_confirm 时「直接写入」失效，必须过卡
  const mustConfirm = result.must_confirm === true || rows.some((r) => r.judgement);
  if (b.confirm === 'direct' && !mustConfirm) {
    const keys = rows.filter((r) => r.value !== null && r.value !== undefined && !r.blocked && !r.willSkip && looksRight(r.check, r.confidence)).map((r) => r.key);
    const doubtful = rows.filter((r) => r.check && !looksRight(r.check, r.confidence) && !r.willSkip).map((r) => r.key);
    const written = keys.length || !doubtful.length ? await applyRows({ binding: b, result, rows, specs: p.specs }, { keys, edits: {}, confirmed: false }) : [];
    if (!doubtful.length) return true;
    // 有疑点的、没认出来的不直接写：没问题的先写，剩下的弹对照卡让人看
    const rest = buildRows(b, p.specs, result).filter((r) => doubtful.includes(r.key));
    preview.value = { binding: b, definition: p.definition, result, rows: rest, specs: p.specs, written };
    previewVisible.value = true;
    return waitForCard();
  }
  preview.value = { binding: b, definition: p.definition, result, rows, specs: p.specs };
  previewVisible.value = true;
  return waitForCard();
}

function buildRows(b: AiBinding, specs: AiParamSpec[], result: AiToolRunResult): PreviewRow[] {
  const rows: PreviewRow[] = [];
  for (const o of b.outputs) {
    const spec = specs.find((s) => s.key === o.paramKey);
    const target = findField(allFields.value, o.targetFieldId);
    if (!spec || !target) continue;
    const raw = result.outputs[o.paramKey];
    const conv = convertFor(o, raw, { spec, target });
    // 子表只算真正填过的行（新建时自带的那行空行不算）
    const current = target.type === 'subform' ? filledSubformRows(target, readTargetValue(o.targetFieldId)) : readTargetValue(o.targetFieldId);
    rows.push({
      key: o.paramKey,
      label: target.label || target.id,
      current,
      value: conv.value,
      display: conv.display,
      table: conv.table,
      append: o.mode === 'append' && target.type === 'subform',
      confidence: Number(result.confidence?.[o.paramKey] ?? 0),
      check: checkOf(result, o.paramKey),
      blocked: conv.blocked,
      willSkip: o.mode === 'fill_empty' && !isEmptyValue(current) && conv.value !== null,
      // 判断类以后端返回为准（工具定义里标的）；旧版本没返回就按类型兜底
      judgement: result.judgement && o.paramKey in result.judgement ? Boolean(result.judgement[o.paramKey]) : isJudgementParam(spec),
      type: spec.type,
      enum: spec.enum,
      evidence: result.evidence?.[o.paramKey],
      origin: result.origins?.[o.paramKey]?.kind,
    });
  }
  return rows;
}

/**
 * 把一个出参换成目标控件能存的值。
 * 明细表写进子表、绑定又设了「每一行带上本字段」时，给每一行补上本字段现在的内容（比如这张照片）。
 */
function convertFor(o: AiBindingOutput, raw: unknown, to: { spec: AiParamSpec; target: FieldSchema }): ConvertedOutput {
  const { spec, target } = to;
  const conv = convertOutputForField(raw, spec, target);
  if (!o.carrySelfTo || target.type !== 'subform' || !Array.isArray(conv.value) || isEmptyValue(props.value)) return conv;
  const column = (target.children || []).find((c) => c.id === o.carrySelfTo);
  if (!column || column.type !== props.field.type) return conv;
  const rows = (conv.value as Record<string, unknown>[]).map((row) => ({ ...row, [column.id]: cloneValue(props.value) }));
  return { ...conv, value: rows };
}

/** 每一行各拿一份，不共用同一个数组（不然在一行里删了照片，别的行也跟着没） */
function cloneValue(v: unknown): unknown {
  return v === undefined ? v : JSON.parse(JSON.stringify(v));
}

function buildCheckItems(specs: AiParamSpec[], result: AiToolRunResult): CheckItem[] {
  return specs
    .filter((s) => s.key in result.outputs && !isEmptyValue(result.outputs[s.key]))
    .map((s) => {
      const raw = result.outputs[s.key];
      const bool = s.type === 'boolean' ? raw === true || raw === 'true' : null;
      let display = displayValue(raw);
      if (s.type === 'boolean') display = bool ? '是' : '否';
      else if (typeof raw === 'string') display = raw;
      return { key: s.key, label: s.label, display, evidence: result.evidence?.[s.key], pass: bool };
    });
}

function readTargetValue(fieldId: string): unknown {
  const mine = ownerSubformId(allFields.value, props.field.id);
  const theirs = ownerSubformId(allFields.value, fieldId);
  if (mine && theirs === mine) return currentModel.value[fieldId];
  return rootModel.value[fieldId];
}

interface ApplyBundle {
  binding: AiBinding;
  result: AiToolRunResult;
  rows: PreviewRow[];
  specs: AiParamSpec[];
}

/** 要写入的最终值：人改过就按改后的值重新换算，否则用 AI 的 */
function finalValue(
  o: AiBindingOutput,
  row: PreviewRow,
  ctx: { edits: Record<string, unknown>; specs: AiParamSpec[] },
): { value: unknown; blocked?: string } {
  if (!(o.paramKey in ctx.edits)) return { value: row.value, blocked: row.blocked };
  const spec = ctx.specs.find((s) => s.key === o.paramKey);
  const target = findField(allFields.value, o.targetFieldId);
  if (!spec || !target) return { value: null, blocked: '目标字段不存在' };
  const conv = convertFor(o, ctx.edits[o.paramKey], { spec, target });
  return { value: conv.value, blocked: conv.blocked };
}

interface ApplySelection {
  keys: string[];
  /** 对照卡上人改过的原始值 */
  edits: Record<string, unknown>;
  /** 是否经过对照卡（服务端判断类拦截用） */
  confirmed: boolean;
  /** 同一次识别里前面已经写过的，反馈时一起报 */
  before?: string[];
}

/** 返回写进去的出参 */
async function applyRows(bundle: ApplyBundle, selection: ApplySelection): Promise<string[]> {
  const { binding: b, result, rows, specs } = bundle;
  const { keys, edits, confirmed, before = [] } = selection;
  const applied: string[] = [];
  applying.value = true;
  try {
    const rowUpdates: Record<string, unknown> = {};
    const rootUpdates: Record<string, unknown> = {};
    const mine = ownerSubformId(allFields.value, props.field.id);
    const edited: string[] = [];
    const rejected: string[] = [];
    /** 往明细表里加了几行（提示用） */
    const added: string[] = [];
    for (const o of b.outputs) {
      if (!keys.includes(o.paramKey)) continue;
      const row = rows.find((r) => r.key === o.paramKey);
      if (!row) continue;
      const { value, blocked } = finalValue(o, row, { edits, specs });
      if (blocked && o.paramKey in edits) rejected.push(`${row.label}（${blocked}）`);
      if (value === null || value === undefined || blocked) continue;
      const merged = mergeByMode(row.current, value, o.mode);
      if (merged.skipped) continue;
      const theirs = ownerSubformId(allFields.value, o.targetFieldId);
      if (mine && theirs === mine) rowUpdates[o.targetFieldId] = merged.value;
      else rootUpdates[o.targetFieldId] = merged.value;
      applied.push(o.paramKey);
      if (o.paramKey in edits) edited.push(o.paramKey);
      added.push(...tableNote(o, row, value));
    }
    if (Object.keys(rowUpdates).length) {
      if (rowPatch && isNestedRuntimeContext(currentModelRef, rootModelRef)) rowPatch(rowUpdates);
      else applyCurrentModelUpdates(currentModelRef, rootModelRef, rowUpdates);
    }
    if (Object.keys(rootUpdates).length) {
      applyCurrentModelUpdates(rootModelRef, rootModelRef, rootUpdates);
    }
    if (rejected.length) ElMessage.warning(`${rejected.join('；')}，没有写入`);
    announce(applied.length - added.length, added);
    void sendAiToolFeedback(result.run_id, { accepted: applied.length + before.length > 0, applied_keys: [...before, ...applied], edited_keys: edited, confirmed }).catch((error) => {
      const body = resolveToolError(error);
      if (body?.code === 'TOOL_JUDGEMENT_UNCONFIRMED') ElMessage.warning(body.message);
    });
  } finally {
    applying.value = false;
    previewVisible.value = false;
    preview.value = null;
    settleFlow(true);
  }
  return applied;
}

/** 这一项是往明细表里写行的话，给一句「加了几行」；不是就没有 */
function tableNote(o: AiBindingOutput, row: PreviewRow, value: unknown): string[] {
  if (!row.table || !Array.isArray(value)) return [];
  return [`「${row.label}」${o.mode === 'overwrite' ? '换成' : '加了'} ${value.length} 行`];
}

/** 写完以后说一声：填了几个字段、往哪张明细表里加了几行 */
function announce(plainCount: number, added: string[]) {
  const done = [...added, ...(plainCount > 0 ? [`填了 ${plainCount} 个字段`] : [])];
  if (done.length) ElMessage.success(`${done.join('，')}，请核对`);
  else ElMessage.info('没有可写入的内容');
}

function onApply(keys: string[], edits: Record<string, unknown>) {
  if (!preview.value) return;
  const { binding, result, rows, specs, written } = preview.value;
  void applyRows({ binding, result, rows, specs }, { keys, edits, confirmed: true, before: written });
}

function onDiscard() {
  const p = preview.value;
  preview.value = null;
  // 前面已经直接写进去一部分的，算采用了，不改成「没采用」
  if (p && !p.written?.length) void sendAiToolFeedback(p.result.run_id, { accepted: false, confirmed: true }).catch(() => undefined);
  settleFlow(true);
}

function onCheckProceed() {
  const c = check.value;
  check.value = null;
  // 提交前体检：看完仍然提交 = 没采纳提示；按钮 / 失焦触发的「知道了」不计采纳
  if (c?.submitFlow) void sendAiToolFeedback(c.result.run_id, { accepted: false, confirmed: true }).catch(() => undefined);
  settleFlow(true);
}

function onCheckBack() {
  const c = check.value;
  check.value = null;
  if (c?.submitFlow) void sendAiToolFeedback(c.result.run_id, { accepted: true, confirmed: true }).catch(() => undefined);
  settleFlow(!c?.submitFlow);
}

// ---------- 上传后自动触发 ----------

const autoBindings = computed(() => bindings.value.filter((b) => b.trigger === 'auto_on_upload'));
let autoTimer: ReturnType<typeof setTimeout> | null = null;
let lastAutoDigest = '';

watch(
  () => props.value,
  (v) => {
    if (!active.value || !autoBindings.value.length) return;
    if (props.field.type !== 'image_upload' && props.field.type !== 'attachment') return;
    const list = Array.isArray(v) ? v : [];
    // 上传控件在上传中会先放一个 status='uploading' + blob: 预览地址的占位项，必须等它换成服务端地址
    const urls = list
      .map((x) => {
        if (x && typeof x === 'object') {
          const item = x as { url?: unknown; status?: unknown };
          if (item.status === 'uploading' || item.status === 'fail' || item.status === 'error') return '';
          return String(item.url ?? '');
        }
        return String(x ?? '');
      })
      .filter((u) => u && !u.startsWith('blob:'));
    // 还在上传（有项但没拿到服务端地址）就等
    if (!urls.length || urls.length !== list.length) return;
    const digest = urls.join('|');
    if (digest === lastAutoDigest) return;
    lastAutoDigest = digest;
    if (autoTimer) clearTimeout(autoTimer);
    autoTimer = setTimeout(() => {
      const b = autoBindings.value[0];
      if (b) void run(b, 'auto');
    }, 400);
  },
  { deep: true },
);

// ---------- 填完离开时触发 ----------

const blurBindings = computed(() => bindings.value.filter((b) => b.trigger === 'on_blur'));
const rootEl = ref<HTMLElement | null>(null);
let blurTimer: ReturnType<typeof setTimeout> | null = null;
let lastBlurDigest = '';
let blurHost: HTMLElement | null = null;

function onFocusOut(e: FocusEvent) {
  if (!active.value || !blurBindings.value.length || running.value) return;
  const related = e.relatedTarget as Node | null;
  if (related && blurHost?.contains(related)) return;
  if (isEmptyValue(props.value)) return;
  const digest = JSON.stringify(props.value);
  if (digest === lastBlurDigest) return;
  if (blurTimer) clearTimeout(blurTimer);
  blurTimer = setTimeout(() => {
    lastBlurDigest = digest;
    const b = blurBindings.value[0];
    if (b) void run(b, 'on_blur');
  }, 600);
}

onMounted(() => {
  if (!active.value || !blurBindings.value.length) return;
  blurHost = rootEl.value?.parentElement ?? null;
  blurHost?.addEventListener('focusout', onFocusOut);
});

onBeforeUnmount(() => {
  blurHost?.removeEventListener('focusout', onFocusOut);
  if (blurTimer) clearTimeout(blurTimer);
  if (autoTimer) clearTimeout(autoTimer);
  settleFlow(true);
});

// ---------- 提交前触发 ----------

const beforeSubmitBindings = computed(() => bindings.value.filter((b) => b.trigger === 'before_submit'));

useAiPreSubmit(`${props.field.id}:${Math.random().toString(36).slice(2, 8)}`, () => {
  if (!active.value || !beforeSubmitBindings.value.length) return Promise.resolve(true);
  return beforeSubmitBindings.value.reduce<Promise<boolean>>(
    async (prev, b) => ((await prev) ? run(b, 'before_submit') : false),
    Promise.resolve(true),
  );
});
</script>

<template>
  <div v-if="active" ref="rootEl" class="ai-binding-bar" :class="{ 'is-silent': !buttonBindings.length && !running }">
    <template v-for="b in buttonBindings" :key="b.id">
      <ElTooltip :disabled="!unavailableReason(b)" :content="unavailableReason(b) ?? ''" placement="top">
        <span>
          <ElButton
            size="small"
            class="ai-binding-bar__btn"
            :disabled="Boolean(unavailableReason(b))"
            :loading="running === b.id"
            @click="run(b, 'button')"
          >
            <icon-local-ai-sparkle v-if="running !== b.id" class="ai-binding-bar__icon" />
            {{ buttonLabel(b) }}
          </ElButton>
        </span>
      </ElTooltip>
      <span v-if="priceText(b) && running !== b.id" class="ai-binding-bar__status">{{ priceText(b) }}</span>
    </template>
    <span v-if="running" class="ai-binding-bar__status">{{ progressText ? `AI 正在处理：${progressText}` : 'AI 正在处理，请稍候…' }}</span>

    <ToolPreviewCard
      v-model:visible="previewVisible"
      :title="preview ? `${buttonLabel(preview.binding)} · 识别结果` : ''"
      :rows="preview?.rows ?? []"
      :result="preview?.result ?? null"
      :mode="preview?.definition.logic.mode"
      :applying="applying"
      @apply="onApply"
      @discard="onDiscard"
    />

    <CheckResultCard
      v-model:visible="checkVisible"
      :title="check ? `${buttonLabel(check.binding)} · 检查结果` : ''"
      :items="check?.items ?? []"
      :result="check?.result ?? null"
      :submit-flow="check?.submitFlow ?? false"
      @proceed="onCheckProceed"
      @back="onCheckBack"
    />

    <PromptInputsDialog
      v-model:visible="promptVisible"
      :title="promptState?.title ?? ''"
      :specs="promptState?.specs ?? []"
      @submit="onPromptSubmit"
      @cancel="onPromptCancel"
    />
  </div>
</template>

<style scoped lang="scss">
.ai-binding-bar {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  align-items: center;
  margin-top: 6px;

  /* 只有自动触发（失焦 / 提交前）没有按钮：不占高度，卡片走 append-to-body */
  &.is-silent {
    margin-top: 0;
  }
}

.ai-binding-bar__btn {
  --el-button-text-color: #5b4bd6;
  --el-button-border-color: #c9c2f5;
  --el-button-bg-color: #f5f3ff;
  --el-button-hover-text-color: #4f3fc9;
  --el-button-hover-border-color: #a99cf0;
  --el-button-hover-bg-color: #ede9fe;
}

.ai-binding-bar__icon {
  margin-right: 4px;
  font-size: 14px;
}

.ai-binding-bar__status {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>
