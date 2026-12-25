<script setup lang="ts">
import { computed, nextTick, reactive, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDialog, ElDropdown, ElDropdownItem, ElDropdownMenu, ElIcon, ElMessage, ElMessageBox, ElOption, ElSelect } from 'element-plus';
import { ArrowLeft, ChatDotRound, Check, MoreFilled } from '@element-plus/icons-vue';
import {
  AI_TOOL_CATEGORY_LABELS,
  type AiTool,
  type AiToolCategory,
  type AiToolDefinition,
  type AiToolDraftResult,
  type AiToolLogic,
  type AiToolRunStep,
  type AiToolVisibility,
  type AiToolsMeta,
  createAiTool,
  fetchAiTool,
  isTrialError,
  publishAiTool,
  setAiToolStatus,
  toolErrorMessage,
  updateAiTool,
} from '@/service/api/ai-tools';
import { compactParamSpec } from './param-types';
import ParamCanvas from './param-canvas.vue';
import LogicTab from './logic-tab.vue';
import TestBench from './test-bench.vue';
import HistoryPanel from './history-panel.vue';
import RefinePanel from './refine-drawer.vue';
import { compactWorkflow, findNode, nodeVars, validateWorkflow, wfContext } from './workflow/model';
import '../shared/ui.scss';
import { extName } from '@/utils/ext-name';
import NoSecret from '../shared/no-secret.vue';
import { WRONG_WHY } from '../shared/checks';

/**
 * 搭建器：全屏对话框。顶部是名称 / 状态 / 保存与发布，下面四个页签 ——
 * 输入与输出、处理方式、测试、版本与记录；「对话修改」是右侧并排的面板，不遮住主页面。
 * 草稿随时保存；发布生成新版本号，挂在表单上的绑定默认跟随最新版（除非钉了版本）。
 *
 * 处理方式有两种：单步处理（一次模型调用 / 证照识别）和工作流（logic.mode = workflow，多步 + 规则分支）。
 * 两种的内容在内存里各留一份，存盘时只带当前选中的那一种。
 */

defineOptions({ name: 'ToolBuilder' });

const props = defineProps<{
  visible: boolean;
  /** 已存在的工具（编辑）；null = 新建空白 */
  tool: AiTool | null;
  meta: AiToolsMeta | null;
  /** AI 生成的草稿（新建、未落库）：打开时用它填画布 */
  prefill?: AiToolDraftResult | null;
  /** 打开时先到哪个页签 */
  initialTab?: TabKey;
}>();

const emit = defineEmits<{
  (e: 'update:visible', v: boolean): void;
  (e: 'saved', tool: AiTool): void;
}>();

type TabKey = 'params' | 'logic' | 'test' | 'history';

const TABS: { key: TabKey; label: string }[] = [
  { key: 'params', label: '输入与输出' },
  { key: 'logic', label: '处理方式' },
  { key: 'test', label: '测试' },
  { key: 'history', label: '版本与记录' },
];

function emptyDefinition(): AiToolDefinition {
  return { inputs: [], outputs: [], logic: { mode: 'prompt', system: '', template: '', examples: [], knowledge: [], model_tier: 'auto', temperature: 0.1 }, dynamic_outputs: false };
}

function cloneDef(d: AiToolDefinition | null | undefined): AiToolDefinition {
  const base = emptyDefinition();
  if (!d) return base;
  const c = JSON.parse(JSON.stringify(d)) as AiToolDefinition;
  return {
    inputs: c.inputs ?? [],
    outputs: c.outputs ?? [],
    logic: { ...base.logic, ...(c.logic ?? {}) },
    dynamic_outputs: Boolean(c.dynamic_outputs),
    personal_data: Boolean(c.personal_data),
  };
}

const toolId = ref<number | null>(null);
const current = ref<AiTool | null>(null);
const form = reactive({ name: '', description: '', category: 'custom' as AiToolCategory, visibility: 'company' as AiToolVisibility });
const definition = reactive<AiToolDefinition>(emptyDefinition());
const tab = ref<TabKey>('params');
const saving = ref(false);
const publishing = ref(false);
const definitionErrors = ref<string[]>([]);
const historyRef = ref<InstanceType<typeof HistoryPanel> | null>(null);

/** 上次保存时的样子。必须是 ref：保存以后定义本身没变，只有它变了，「有未保存的修改」要跟着消失 */
const savedSnapshot = ref('');
const savedDefinition = ref('');

const isWorkflow = computed(() => definition.logic.mode === 'workflow');

function payloadLogic(): AiToolLogic {
  if (definition.logic.mode === 'workflow') {
    return { mode: 'workflow', workflow: compactWorkflow(definition.logic.workflow ?? { nodes: [], edges: [] }, definition.outputs) };
  }
  if (definition.logic.mode === 'hazard') return { mode: 'hazard' };
  const logic = { ...definition.logic };
  delete logic.workflow;
  if (logic.mode === 'prompt') delete logic.ocr_template;
  return logic;
}

function payloadDefinition(): AiToolDefinition {
  const logic = payloadLogic();
  return {
    inputs: definition.inputs.map(compactParamSpec),
    outputs: definition.outputs.map(compactParamSpec),
    logic,
    dynamic_outputs: Boolean(definition.dynamic_outputs),
    ...(definition.personal_data ? { personal_data: true } : {}),
  };
}

function snapshot(): string {
  return JSON.stringify({ form: { ...form }, definition: payloadDefinition() });
}

const dirty = computed(() => snapshot() !== savedSnapshot.value);

/** AI 生成 / 对话修改 后在页签下面显示的一句话 */
const aiSummary = ref('');
const refineVisible = ref(false);

/** 最近一次测试的执行过程（工作流才有）：画布上标出每个节点的结果 */
const lastSteps = ref<AiToolRunStep[] | null>(null);
const logicTab = ref<InstanceType<typeof LogicTab> | null>(null);

function locateNode(nodeId: string) {
  tab.value = 'logic';
  // 画布第一次显示要等一拍才建好
  nextTick(() => logicTab.value?.focusNode(nodeId));
}

/** 运行记录里看工作流的步骤时，把变量标识换成中文名（按现在的草稿查） */
function stepVarLabel(nodeId: string, key: string): string {
  if (!isWorkflow.value) return key;
  const ctx = wfContext(definition, props.meta);
  return nodeVars(ctx, findNode(ctx.wf, nodeId)).find((v) => v.key === key)?.label || key;
}

// 对话修改现在只会改单步处理的定义；切到工作流就收起面板
watch(isWorkflow, (v) => {
  if (v) refineVisible.value = false;
  else lastSteps.value = null;
});

function setDefinition(def: AiToolDefinition) {
  definition.inputs = def.inputs;
  definition.outputs = def.outputs;
  definition.logic = def.logic;
  definition.dynamic_outputs = def.dynamic_outputs;
  definition.personal_data = def.personal_data;
}

function fillForm(tool: AiTool | null, prefill: AiToolDraftResult | null) {
  const base = tool ?? prefill?.tool;
  form.name = base?.name ?? '';
  form.description = base?.description ?? '';
  form.category = base?.category ?? 'custom';
  form.visibility = tool?.visibility ?? 'company';
}

function reset(tool: AiTool | null, prefill: AiToolDraftResult | null = null) {
  toolId.value = tool?.id ?? null;
  current.value = tool;
  fillForm(tool, prefill);
  setDefinition(cloneDef(tool?.draft ?? tool?.definition ?? prefill?.definition ?? null));
  definitionErrors.value = [];
  lastSteps.value = null;
  tab.value = (tool && props.initialTab) || 'params';
  savedDefinition.value = JSON.stringify(payloadDefinition());
  savedSnapshot.value = snapshot();
  if (prefill) {
    // AI 生成的还没落库：标成未保存，提醒用户看完要存
    savedSnapshot.value = '';
    aiSummary.value = prefill.summary || 'AI 已生成一份草稿，检查无误后保存或发布。';
  } else {
    aiSummary.value = '';
  }
}

/** 对话修改面板点了「应用到草稿」：留在当前页签，改动只进草稿，保存 / 发布仍由用户决定 */
function applyRefine(result: AiToolDraftResult) {
  setDefinition(cloneDef(result.definition));
  if (result.tool.name && result.tool.name !== form.name && !current.value) form.name = result.tool.name;
  if (result.tool.description && !form.description) form.description = result.tool.description;
  definitionErrors.value = [];
  aiSummary.value = '';
}

watch(
  () => props.visible,
  (v) => {
    if (v) {
      refineVisible.value = false;
      reset(props.tool, props.prefill ?? null);
    }
  },
  { immediate: true },
);

/** 隐患识别：调的是专用接口，输入输出都是固定的，没有提示词可改 */
const isHazard = computed(() => definition.logic.mode === 'hazard');
const outputsLocked = computed(() => definition.logic.mode === 'ocr' || isHazard.value);

/** 本地快速体检（后端还会再校验一遍）；tab = 去哪个页签处理 */
const localProblems = computed<{ text: string; tab: TabKey | null }[]>(() => {
  const out: { text: string; tab: TabKey | null }[] = [];
  if (!form.name.trim()) out.push({ text: `${extName.tool}还没有名称`, tab: null });
  if (!definition.inputs.length) out.push({ text: '至少要有一个输入字段', tab: 'params' });
  if (isWorkflow.value) {
    if (!definition.outputs.length) out.push({ text: '至少要有一个输出字段', tab: 'params' });
  } else if (!definition.dynamic_outputs && !definition.outputs.length) {
    out.push({ text: '至少要有一个输出字段，或开启「动态出参」', tab: 'params' });
  }
  if (definition.logic.mode === 'prompt' && !(definition.logic.template ?? '').trim()) out.push({ text: '任务说明还是空的', tab: 'logic' });
  if (definition.logic.mode === 'ocr' && !definition.logic.ocr_template) out.push({ text: '标准证照 OCR 要选证照类型', tab: 'logic' });
  if (definition.inputs.some((p) => !p.label.trim()) || definition.outputs.some((p) => !p.label.trim())) out.push({ text: '有字段没有名称', tab: 'params' });
  if (isWorkflow.value) {
    // 工作流的问题在画布上逐个节点标着，这里只带头几条
    const ctx = wfContext(definition, props.meta);
    const found = validateWorkflow(ctx, props.meta?.workflow?.limits);
    found.slice(0, 5).forEach((p) => {
      const node = p.nodeId ? ctx.wf.nodes.find((n) => n.id === p.nodeId) : undefined;
      out.push({ text: node ? `工作流节点「${node.name}」：${p.text}` : `工作流：${p.text}`, tab: 'logic' });
    });
    if (found.length > 5) out.push({ text: `工作流还有 ${found.length - 5} 处问题，到画布左侧的「检查」里看`, tab: 'logic' });
  }
  return out;
});

const nameInput = ref<HTMLInputElement | null>(null);

function goFix(target: TabKey | null) {
  if (target) tab.value = target;
  else nameInput.value?.focus();
}

async function save(silent = false): Promise<AiTool | null> {
  if (!form.name.trim()) {
    ElMessage.warning(`先给${extName.tool}起个名字`);
    nameInput.value?.focus();
    return null;
  }
  saving.value = true;
  try {
    const body = { name: form.name.trim(), description: form.description.trim(), category: form.category, visibility: form.visibility, definition: payloadDefinition() };
    // 从 AI 生成进来的第一次保存：来源记为 ai（采纳率按来源分开统计）
    const res = toolId.value ? await updateAiTool(toolId.value, body) : await createAiTool({ ...body, source: props.prefill ? 'ai' : 'custom' });
    toolId.value = res.tool.id;
    current.value = res.tool;
    definitionErrors.value = res.definitionErrors;
    savedSnapshot.value = snapshot();
    savedDefinition.value = JSON.stringify(payloadDefinition());
    emit('saved', res.tool);
    if (!silent) ElMessage.success(res.definitionErrors.length ? '草稿已保存，但还有问题需要处理' : '草稿已保存');
    return res.tool;
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, '保存失败'));
    return null;
  } finally {
    saving.value = false;
  }
}

async function saveForRefine(done: (id: number | null) => void) {
  if (!form.name.trim()) form.name = `未命名${extName.tool}`;
  const t = await save(true);
  done(t?.id ?? null);
}

/** 总开关开着：没用现在的内容试过、确认都对，就不能发布（后台也拦）。返回原因，能发布是空串 */
/** 刚在「测试」里说了有不对的：记下当时的内容，改过、换了一个就不算了 */
const doubt = ref('');
const trialWhy = computed(() => {
  if (!extName.enabled) return '';
  const t = current.value?.trial;
  if (t && !t.required) return '';
  if (!toolId.value || !t) return '还没试过，试一次、确认都对再发布';
  if (JSON.stringify(payloadDefinition()) !== savedDefinition.value) return '内容改过了，再试一次、确认都对再发布';
  if (doubt.value === savedDefinition.value) return WRONG_WHY;
  if (t.ok) return '';
  return t.reason === 'changed' ? '内容改过了，再试一次、确认都对再发布' : '还没试过，试一次、确认都对再发布';
});

/** 试过并确认都对：取一次最新的发布资格。正在改的内容不动 */
async function onConfirmed() {
  if (!toolId.value) return;
  try {
    current.value = await fetchAiTool(toolId.value);
    emit('saved', current.value);
  } catch (error) {
    ElMessage.warning(toolErrorMessage(error, '已经记下了，但没取到最新状态，请关掉再打开'));
  }
}

async function publish() {
  if (trialWhy.value) {
    ElMessage.warning(`还不能发布：${trialWhy.value}`);
    tab.value = 'test';
    return;
  }
  const problem = localProblems.value[0];
  if (problem) {
    ElMessage.warning(`还不能发布：${problem.text}`);
    goFix(problem.tab);
    return;
  }
  const saved = await save(true);
  if (!saved) return;
  if (definitionErrors.value.length) {
    ElMessage.warning(`定义还有 ${definitionErrors.value.length} 处问题，修好再发布`);
    return;
  }
  let note = '';
  try {
    const r = await ElMessageBox.prompt('这次改了什么？（可选，会显示在版本历史里）', `发布 v${(current.value?.version ?? 0) + 1}`, {
      confirmButtonText: '发布',
      cancelButtonText: '取消',
      inputPlaceholder: '例如：补充了功率单位的说明',
    });
    note = String(r.value ?? '').trim();
  } catch {
    return;
  }
  publishing.value = true;
  try {
    const t = await publishAiTool(saved.id, note || undefined);
    current.value = t;
    ElMessage.success(`已发布 v${t.version}，表单里的绑定会自动用上新版本`);
    emit('saved', t);
    historyRef.value?.reload();
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, '发布失败'));
    if (isTrialError(error)) {
      tab.value = 'test';
      await onConfirmed();
    }
  } finally {
    publishing.value = false;
  }
}

async function toggleStatus() {
  if (!current.value) return;
  const disable = current.value.status === 'published';
  try {
    if (disable) {
      await ElMessageBox.confirm(`停用后表单里的按钮会提示「${extName.tool}已停用」，不会再扣额度。可随时重新启用。`, `停用${extName.tool}`, { type: 'warning', confirmButtonText: '停用' });
    }
    const t = await setAiToolStatus(current.value.id, disable ? 'disabled' : 'published');
    current.value = t;
    ElMessage.success(disable ? '已停用' : '已启用');
    emit('saved', t);
  } catch (error) {
    if (error === 'cancel' || error === 'close') return;
    ElMessage.error(toolErrorMessage(error, '操作失败'));
  }
}

async function close() {
  if (dirty.value) {
    try {
      await ElMessageBox.confirm('有未保存的修改，直接离开会丢失。', '离开搭建器', { confirmButtonText: '不保存，离开', cancelButtonText: '留在这里', type: 'warning' });
    } catch {
      return;
    }
  }
  emit('update:visible', false);
}

async function onSaveFirst() {
  const t = await save(true);
  if (t) ElMessage.info('草稿已保存，再点一次运行');
}

async function afterRestore() {
  if (!toolId.value) return;
  // 恢复版本后草稿变了，重新拉一遍
  const t = await fetchAiTool(toolId.value);
  reset(t);
  emit('saved', t);
}

const status = computed(() => {
  const s = current.value?.status;
  if (s === 'published') return { text: `已发布 v${current.value?.version}`, cls: 'is-published' };
  if (s === 'disabled') return { text: '已停用', cls: 'is-disabled' };
  return { text: '草稿', cls: 'is-draft' };
});

/** 页签右侧的一句话：现在的修改处在哪一步 */
const saveState = computed<{ text: string; tone: 'busy' | 'warn' | 'ok' | 'idle' }>(() => {
  if (saving.value) return { text: '正在保存…', tone: 'busy' };
  if (dirty.value) return { text: '有未保存的修改', tone: 'warn' };
  if (!toolId.value) return { text: '尚未保存', tone: 'idle' };
  if (current.value?.status !== 'published' || current.value?.draft_dirty) return { text: '草稿已保存，尚未发布', tone: 'idle' };
  return { text: '所有修改已保存', tone: 'ok' };
});

const hasPublished = computed(() => Boolean(current.value && current.value.version > 0));

function onMore(command: string) {
  if (command === 'toggle') toggleStatus();
}
</script>

<template>
  <ElDialog :model-value="visible" fullscreen :show-close="false" class="tool-builder" destroy-on-close @update:model-value="close">
    <template #header>
      <div class="tb-head">
        <button type="button" class="tb-back" @click="close">
          <ElIcon><ArrowLeft /></ElIcon>
          {{ extName.center }}
        </button>

        <div class="tb-id">
          <div class="tb-id__row">
            <span class="tb-grow tb-grow--name" :data-value="form.name || `未命名${extName.tool}`">
              <input ref="nameInput" v-model="form.name" class="tb-name" maxlength="64" :placeholder="`未命名${extName.tool}`" :aria-label="`${extName.tool}名称`" />
            </span>
            <span class="atx-status" :class="status.cls">{{ status.text }}</span>
          </div>
          <div class="tb-id__row tb-id__row--meta">
            <input v-model="form.description" class="tb-desc" maxlength="500" :placeholder="`一句话说明这个${extName.tool}做什么、给谁用`" aria-label="用途说明" />
            <ElSelect v-model="form.category" size="small" class="tb-meta-select" aria-label="分类">
              <ElOption v-for="(label, key) in AI_TOOL_CATEGORY_LABELS" :key="key" :label="label" :value="key" />
            </ElSelect>
            <ElSelect v-model="form.visibility" size="small" class="tb-meta-select tb-meta-select--wide" aria-label="可见范围">
              <ElOption label="全企业可用" value="company" />
              <ElOption label="仅我自己" value="private" />
            </ElSelect>
          </div>
        </div>

        <div class="tb-actions">
          <button
            type="button"
            class="atx-seg__item"
            :class="{ 'is-active': refineVisible }"
            :aria-pressed="refineVisible"
            :disabled="isWorkflow || isHazard"
            :title="isWorkflow ? '工作流方式暂时不能用对话修改，请在画布上直接改' : isHazard ? '隐患识别的输入输出是固定的，没有可以用对话修改的内容' : undefined"
            @click="refineVisible = !refineVisible"
          >
            <ElIcon><ChatDotRound /></ElIcon>
            对话修改
          </button>
          <ElButton :loading="saving" @click="save()">保存草稿</ElButton>
          <span v-if="trialWhy" class="tb-why">
            {{ trialWhy }}
            <button v-if="tab !== 'test'" type="button" class="atx-link" @click="tab = 'test'">去试</button>
          </span>
          <ElButton type="primary" :loading="publishing" :disabled="Boolean(trialWhy)" @click="publish">{{ hasPublished ? '发布新版本' : '发布' }}</ElButton>
          <ElDropdown v-if="hasPublished" trigger="click" placement="bottom-end" @command="onMore">
            <button type="button" class="atx-icon-btn tb-more" aria-label="更多操作">
              <ElIcon><MoreFilled /></ElIcon>
            </button>
            <template #dropdown>
              <ElDropdownMenu>
                <ElDropdownItem command="toggle">{{ current?.status === 'published' ? `停用${extName.tool}` : '重新启用' }}</ElDropdownItem>
              </ElDropdownMenu>
            </template>
          </ElDropdown>
        </div>
      </div>

      <div class="tb-nav">
        <div class="tb-tabs" role="tablist" aria-label="搭建步骤">
          <button
            v-for="t in TABS"
            :key="t.key"
            type="button"
            role="tab"
            class="tb-tab"
            :class="{ 'is-active': tab === t.key }"
            :aria-selected="tab === t.key"
            :disabled="t.key === 'history' && !toolId"
            :title="t.key === 'history' && !toolId ? '保存后才有版本与运行记录' : undefined"
            @click="tab = t.key"
          >
            {{ t.label }}
          </button>
        </div>
        <NoSecret class="tb-safe" />
        <span class="tb-save" :class="`is-${saveState.tone}`" role="status">
          <ElIcon v-if="saveState.tone === 'ok'"><Check /></ElIcon>
          {{ saveState.text }}
        </span>
      </div>
    </template>

    <div class="tb-body">
      <div class="tb-main">
        <ElAlert v-if="aiSummary" type="success" closable show-icon class="tb-alert" :title="aiSummary" @close="aiSummary = ''" />
        <ElAlert v-if="definitionErrors.length" type="error" :closable="false" show-icon class="tb-alert" :title="`保存时发现 ${definitionErrors.length} 处问题，修好才能发布`">
          <ul class="tb-errors">
            <li v-for="(e, i) in definitionErrors" :key="i">{{ e }}</li>
          </ul>
        </ElAlert>

        <div v-show="tab === 'params'" class="tb-pane" role="tabpanel">
          <ParamCanvas
            :definition="definition"
            :outputs-locked="outputsLocked"
            :inputs-locked="isHazard"
            :locked-by="isHazard ? '隐患识别服务' : undefined"
            :compact="refineVisible"
          />
        </div>
        <div v-show="tab === 'logic'" class="tb-pane" role="tabpanel">
          <LogicTab ref="logicTab" :definition="definition" :meta="meta" :active="tab === 'logic'" :last-steps="lastSteps" @goto-params="tab = 'params'" />
        </div>
        <div v-show="tab === 'test'" class="tb-pane" role="tabpanel">
          <div v-if="localProblems.length" class="tb-blocked atx-panel">
            <h2 class="atx-h3">还差 {{ localProblems.length }} 项才能测试</h2>
            <ul>
              <li v-for="p in localProblems" :key="p.text">
                {{ p.text }}
                <button type="button" class="atx-link" @click="goFix(p.tab)">去处理</button>
              </li>
            </ul>
          </div>
          <TestBench v-else :tool-id="toolId" :definition="definition" :meta="meta" :dirty="dirty" @save-first="onSaveFirst" @steps="(s) => (lastSteps = s)" @locate="locateNode" @confirmed="onConfirmed" @doubt="(on: boolean) => (doubt = on ? savedDefinition : '')" />
        </div>
        <div v-if="tab === 'history' && toolId" class="tb-pane" role="tabpanel">
          <HistoryPanel ref="historyRef" :tool-id="toolId" :current-version="current?.version ?? 0" :label-of="stepVarLabel" @restored="afterRestore" />
        </div>
      </div>

      <RefinePanel
        v-show="refineVisible"
        v-model:visible="refineVisible"
        :tool-id="toolId"
        :tool-name="form.name"
        :current="payloadDefinition"
        @need-save="saveForRefine"
        @apply="applyRefine"
      />
    </div>
  </ElDialog>
</template>

<style lang="scss">
.tool-builder.el-dialog {
  display: flex;
  flex-direction: column;
  padding: 0;
  background: var(--at-canvas);

  .el-dialog__header {
    padding: 0;
    margin: 0;
    background: var(--at-surface);
    border-bottom: 1px solid var(--at-line);
  }

  .el-dialog__body {
    display: flex;
    flex: 1;
    flex-direction: column;
    min-height: 0;
    padding: 16px 24px 20px;
  }
}
</style>

<style scoped lang="scss">
.tb-why {
  max-width: 280px;
  font-size: 13px;
  line-height: 1.5;
  color: var(--at-amber, #b54708);
}

.tb-head {
  display: flex;
  gap: 16px;
  align-items: center;
  padding: 12px 24px 10px;
}

.tb-back {
  display: inline-flex;
  flex: 0 0 auto;
  gap: 6px;
  align-items: center;
  height: 36px;
  padding: 0 12px 0 8px;
  font: inherit;
  font-size: 14px;
  color: var(--at-muted);
  cursor: pointer;
  background: none;
  border: none;
  border-radius: var(--at-radius-sm);
  transition:
    color 0.15s,
    background-color 0.15s;

  &:hover {
    color: var(--at-ink);
    background: var(--at-fill);
  }

  &:focus-visible {
    outline: 2px solid var(--at-blue);
    outline-offset: 1px;
  }
}

.tb-id {
  flex: 1;
  min-width: 0;
  padding-left: 16px;
  border-left: 1px solid var(--at-line);
}

.tb-id__row {
  display: flex;
  gap: 12px;
  align-items: center;
  min-width: 0;

  &--meta {
    gap: 4px;
    margin-top: 2px;
  }
}

/* 输入框跟着文字变宽：用一个看不见的副本撑开格子 */
.tb-grow {
  display: inline-grid;
  min-width: 0;
  max-width: 100%;
  overflow: hidden;

  &::after {
    grid-area: 1 / 1;
    padding: 0 8px;
    white-space: pre;
    visibility: hidden;
    content: attr(data-value) ' ';
  }

  > input {
    grid-area: 1 / 1;
    width: 100%;
    min-width: 0;
  }

  &--name {
    margin-left: -8px;
    font-size: 18px;
    font-weight: 600;
    line-height: 30px;
  }
}

.tb-name,
.tb-desc {
  padding: 0 8px;
  font: inherit;
  color: var(--at-ink);
  background: transparent;
  border: 1px solid transparent;
  border-radius: 6px;
  outline: none;
  transition:
    border-color 0.15s,
    background-color 0.15s;

  &::placeholder {
    color: var(--at-faint);
  }

  &:hover {
    background: var(--at-fill);
  }

  &:focus {
    background: var(--at-surface);
    border-color: var(--at-blue);
  }
}

.tb-name {
  height: 32px;
}

.tb-desc {
  flex: 1;
  min-width: 0;
  max-width: 560px;
  height: 26px;
  margin-left: -8px;
  font-size: 13px;
  color: var(--at-muted);
  text-overflow: ellipsis;
}

.tb-meta-select {
  flex: 0 0 auto;
  width: 96px;

  &--wide {
    width: 112px;
  }

  :deep(.el-select__wrapper) {
    font-size: 13px;
    background: transparent;
    box-shadow: none;

    &:hover,
    &.is-focused {
      background: var(--at-fill);
    }
  }

  :deep(.el-select__placeholder) {
    color: var(--at-muted);
  }
}

.tb-actions {
  display: flex;
  flex: 0 0 auto;
  gap: 12px;
  align-items: center;

  .el-button + .el-button {
    margin-left: 0;
  }
}

.tb-more {
  width: 36px;
  height: 36px;
}

.tb-nav {
  display: flex;
  gap: 16px;
  align-items: center;
  justify-content: space-between;
  padding: 0 24px;
}

.tb-tabs {
  display: flex;
  gap: 4px;
}

.tb-tab {
  position: relative;
  height: 40px;
  padding: 0 14px;
  font: inherit;
  font-size: 14px;
  color: var(--at-muted);
  cursor: pointer;
  background: none;
  border: none;
  border-radius: 6px 6px 0 0;
  transition: color 0.15s;

  &::after {
    position: absolute;
    right: 14px;
    bottom: -1px;
    left: 14px;
    height: 2px;
    content: '';
    background: var(--at-blue);
    border-radius: 2px 2px 0 0;
    opacity: 0;
    transition: opacity 0.15s;
  }

  &:hover:not(:disabled) {
    color: var(--at-ink);
  }

  &:focus-visible {
    outline: 2px solid var(--at-blue);
    outline-offset: -2px;
  }

  &.is-active {
    font-weight: 600;
    color: var(--at-blue-ink);

    &::after {
      opacity: 1;
    }
  }

  &:disabled {
    color: #a0a8b4;
    cursor: not-allowed;
  }
}

/* 顶栏不随内容滚动：名称、用途和下面各页的输入框都由这一句管着 */
.tb-safe {
  margin: 0 0 0 auto;
}

.tb-save {
  display: inline-flex;
  gap: 4px;
  align-items: center;
  font-size: 13px;
  color: var(--at-faint);

  &.is-warn {
    color: var(--at-amber);
  }

  &.is-ok {
    color: var(--at-muted);
  }
}

.tb-body {
  display: flex;
  flex: 1;
  gap: 16px;
  min-height: 0;
}

.tb-main {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
  min-height: 0;
}

.tb-alert {
  flex: 0 0 auto;
  margin-bottom: 12px;
}

.tb-errors {
  padding-left: 16px;
  margin: 4px 0 0;
  font-size: 13px;
  line-height: 1.7;
}

.tb-pane {
  flex: 1;
  min-height: 0;
}

.tb-blocked {
  max-width: 560px;
  padding: 20px 24px;

  ul {
    padding: 0;
    margin: 12px 0 0;
    list-style: none;
  }

  li {
    display: flex;
    gap: 12px;
    align-items: center;
    justify-content: space-between;
    padding: 10px 0;
    font-size: 14px;
    border-top: 1px solid var(--at-line-soft);
  }
}

@media (max-width: 768px) {
  .tb-nav:has(.tb-safe) {
    flex-wrap: wrap;
    row-gap: 0;
    padding-bottom: 6px;

    .tb-tabs {
      flex-basis: 100%;
    }

    .tb-tab {
      padding: 0 8px;
      white-space: nowrap;

      &::after {
        right: 8px;
        left: 8px;
      }
    }
  }

  .tb-safe {
    margin-left: 8px;
  }
}

@media (max-width: 1100px) {
  .tb-head {
    flex-wrap: wrap;
  }

  .tb-id {
    flex-basis: 60%;
  }
}
</style>
