<script setup lang="ts">
import { computed, defineAsyncComponent, h, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElAlert,
  ElBadge,
  ElButton,
  ElCheckbox,
  ElDialog,
  ElDropdown,
  ElDropdownItem,
  ElDropdownMenu,
  ElIcon,
  ElMessage,
  ElMessageBox,
  ElResult,
  ElTabPane,
  ElTabs,
  ElTag,
} from 'element-plus';
import { ArrowLeft, MoreFilled, User } from '@element-plus/icons-vue';
import { type AiPrecheckIssue, type AiStage, fetchAiFieldTypesCached, resolveAiError } from '@/service/api/ai-generator';
import { aiErrorCode, createBlankStudioSession, fetchStudioDataFlow, fetchStudioPrintTemplate } from '@/service/api/ai-studio';
import type { AiAttachment } from '@/service/api/ai-context';
import { type AiTool, fetchAiTools } from '@/service/api/ai-tools';
import MarketAiHint from '@/components/market/market-ai-hint.vue';
import AgentsStrip from './modules/agents-strip.vue';
import DirectoryPlaceholder from './modules/blank/directory-placeholder.vue';
import ExamplesBoard from './modules/blank/examples-board.vue';
import ChatPanel from './modules/chat-panel.vue';
import ColumnTree from './modules/column-tree.vue';
import { addLaterText } from './modules/outline-extra';
import { TAB_LABELS, blockingSummary, buildPrecheckMarks, columnKeyOf, tabMarks, tabOf } from './modules/precheck-marks';
import CompletenessBadge from './modules/completeness-badge.vue';
import QuotaBadge from './modules/quota-badge.vue';
import DataFlowCanvas from './modules/data-flow-canvas.vue';
import Dock from './modules/dock/dock.vue';
import type { DockSection } from './modules/dock/dock-model';
import FlowCanvas from './modules/flow-canvas.vue';
import FormCanvas from './modules/form-canvas.vue';
import PageCanvas from './modules/page-canvas.vue';
import PrintCanvas from './modules/print-canvas.vue';
import StageRail from './modules/stage-rail.vue';
import SystemTitle from './modules/system-title.vue';
import WaitingStage from './modules/waiting-stage.vue';
import SwarmBoard from './modules/swarm/swarm-board.vue';
import SwarmCursors from './modules/swarm/swarm-cursors.vue';
import { normalizeTemplateData } from './modules/print-sheet-model';
import { useStudio } from './composables/use-studio';
import type { IndustryTemplate } from './industry-templates';
import { useAiToolPicker } from './composables/use-ai-tool-picker';
import {
  type SwarmAct,
  type SwarmDemoSpeed,
  type SwarmWorker,
  useSwarm,
} from './composables/use-swarm';

defineOptions({ name: 'BasicSettingsAiStudio' });

const route = useRoute();
const router = useRouter();
const sessionId = Number(route.query.session ?? 0);

const studio = useStudio(sessionId);
const {
  view,
  session,
  activity,
  activityLabel,
  progressText,
  pipelineProgress,
  lastItem,
  loadError,
  quotaBlocked,
  busy,
  lastSync,
  published,
  hasUnpublishedChanges,
  publishGap,
  canModify,
  viewOnly,
  expert,
  completeness,
  selection,
  agents,
  isBlank,
  planSummary,
  syncIncomplete,
} = studio;

/** 有一版计划等确认（契约 43 · 8.4）：画布顶上挂一条；画布、目录始终是现在的系统，不画候选 */
const planPending = computed(() => planSummary.value?.status === 'draft' && !viewOnly.value);

const activeColumnKey = ref('');
const activeTab = ref<'form' | 'flow' | 'print' | 'data_flow' | 'page'>('form');
const fieldTypeLabels = ref<Record<string, string>>({});

const columns = computed(() => view.value?.columns ?? []);

/** 只有表单能被选中查看；分组是容器，点它没有内容可看 */
const selectableColumns = computed(() => columns.value.filter((c) => c.node_type !== 'group'));

/** 栏目 key → 栏目名，改动清单里要用它把 key 换成用户认得的名字 */
const columnNames = computed(() =>
  Object.fromEntries(columns.value.map((column) => [column.key, column.name])),
);

const activeColumn = computed(
  () => columns.value.find((c) => c.key === activeColumnKey.value) ?? null,
);

const activeForm = computed(() => view.value?.forms?.[activeColumnKey.value] ?? null);

/**
 * 选中的是仪表盘还是聚合页。
 *
 * 这两类栏目没有字段也没有审批流，选中它们时右边只该有「页面」这一个页签 ——
 * 留着「表单字段」只会让用户点进去看到一片空白。
 */
const activePage = computed(
  () => view.value?.pages?.find((p) => p.column_key === activeColumnKey.value) ?? null,
);

const activeFlow = computed(
  () => view.value?.approval_flows.find((f) => f.column_key === activeColumnKey.value) ?? null,
);

/** 打印模板摘要里没有网格，全量要按数组下标另拉，所以这里记下标而不是对象 */
const activePrintIndex = computed(
  () => view.value?.print_templates.findIndex((t) => t.column_key === activeColumnKey.value) ?? -1,
);

const activePrint = computed(() => view.value?.print_templates[activePrintIndex.value] ?? null);

/**
 * 当前这张表单挂着的数据工厂报表，带上它在 data_flows 里的下标。
 *
 * 和打印模板一样，整张画布要按下标另拉，所以下标得一路带到画布组件里。
 * 一张表单可以挂好几条（日报、月报、到期预警），所以是个数组。
 */
const activeDataFlows = computed(() =>
  (view.value?.data_flows ?? [])
    .map((summary, index) => ({ index, summary }))
    .filter((item) => item.summary.column_key === activeColumnKey.value),
);

/** 行业蓝本建议为当前这张表单做的报表与预警。已经建出来的那几条会从这里去掉 */
const activeReport = computed(() => {
  const suggestion = view.value?.report_suggestions?.find(
    (s) => s.form_key === activeColumnKey.value,
  );
  if (!suggestion) return null;

  // 已经真建出来的报表就别再用「建议」的口气重复一遍了
  const built = new Set(activeDataFlows.value.map((item) => item.summary.name));
  const reports = suggestion.reports.filter((text) => ![...built].some((n) => text.includes(n)));
  const alerts = suggestion.alerts.filter((text) => ![...built].some((n) => text.includes(n)));

  return reports.length || alerts.length ? { ...suggestion, reports, alerts } : null;
});

/** 有真报表或还剩建议，页签就该在 */
const hasDataFactoryTab = computed(
  () => activeDataFlows.value.length > 0 || activeReport.value !== null,
);

const failedKeys = computed(() => Object.keys(view.value?.field_failures ?? {}));

/** 自检里的硬错误，有的话发布按钮要拦住 */
const precheckErrors = computed(
  () => view.value?.precheck.issues.filter((issue) => issue.level === 'error') ?? [],
);

const readyToPublish = computed(
  () => !published.value && session.value?.phase === 'ready' && !busy.value,
);

/**
 * H2：上一趟发布停在半路、已经建出了系统（带硬错误的部分成功 / 建了应用后中途失败）。
 * 这种会话不能再表现得像从没发布过：按钮叫「继续发布」，状态标签写「部分发布」。
 */
const partiallyPublished = computed(
  () => !published.value && publishGap.value !== null && (publishGap.value.kind ?? 'soft') !== 'soft',
);

/** 缺口明细（已建好 / 还差 / 逐条）默认收起：先看一句话，想看再展开 */
const gapDetailOpen = ref(false);

/** 缺口按钮的字：和对话里那个按钮用同一个说法（服务端按缺的是什么给），其余都是「继续发布」 */
const gapActionText = computed(() => {
  if ((publishGap.value?.kind ?? 'soft') !== 'soft') return '继续发布';
  return session.value?.publish_facts?.actions?.find((a) => a.key === 'resume')?.label ?? '补齐报表';
});

// ---------- H2：自检问题标色 ----------

/** 自检问题按栏目 / 页签归好：目录树标红橙、页签打点、顶部清单都从这里取 */
const precheckMarks = computed(() => buildPrecheckMarks(view.value?.precheck?.issues, columns.value));

/** 当前栏目各页签上的点 */
const activeTabMarks = computed(() => tabMarks(precheckMarks.value.byColumn[activeColumnKey.value]));

/** 顶部「自检」清单展开没有。有错误时默认展开；只有警告时收起，别吓人 */
const issuesOpen = ref(false);
watch(
  () => precheckMarks.value.errors,
  (n, old) => {
    if (n > 0 && !old) issuesOpen.value = true;
  },
  { immediate: true },
);

/** 剩下的错都能先不建（服务端给了这个按钮）时，不再说「改好才能发布」 */
const canSkipBroken = computed(() => session.value?.publish_facts?.actions?.some((a) => a.key === 'publish_skip') ?? false);

/** 顶部横条那一句：有错误先说错误，警告另起一截、颜色淡一点 */
const issuesHeadline = computed(() =>
  precheckMarks.value.errors
    ? `自检：${precheckMarks.value.errors} 处要改（${canSkipBroken.value ? '改好再发布，或有问题的先不建' : '改好才能发布'}）`
    : '自检：没有必须改的',
);
const issuesSoftText = computed(() =>
  precheckMarks.value.errors
    ? `；另有 ${precheckMarks.value.warnings} 条建议`
    : `，有 ${precheckMarks.value.warnings} 条建议（不影响发布，可以不改）`,
);

/** 顶部清单：全局问题在前，然后按目录顺序一栏一组 */
const issueGroups = computed(() => {
  const marks = precheckMarks.value;
  const groups: Array<{ key: string; name: string; issues: AiPrecheckIssue[] }> = [];
  if (marks.global.length) groups.push({ key: '', name: '整体', issues: marks.global });
  columns.value.forEach((c) => {
    const mark = marks.byColumn[c.key];
    if (mark) groups.push({ key: c.key, name: c.name, issues: mark.issues });
  });
  return groups;
});

/** 目录已经出来但还没确认：这是工作台的第二道也是最后一道人工确认 */
const awaitingOutline = computed(
  () => session.value?.stage === 'outline' && session.value?.phase === 'clarified',
);

const clarifyStage = computed(
  () => session.value?.stage === 'clarify' && session.value?.phase === 'drafting',
);

/** 需求卡有内容才算「出来了」：回合刚起步或半路失败时蓝图还是空的，别摆一张 0/0 的空卡 */
const clarifyReady = computed(() => {
  const clarify = view.value?.clarify;
  return !!clarify && ((clarify.modules?.length ?? 0) > 0 || (clarify.questions?.length ?? 0) > 0);
});

const awaitingClarify = computed(() => clarifyStage.value && clarifyReady.value);

/** 理解需求的回合半路停了（多半是模型排队超时），什么都没留下：给他一个重跑的入口 */
const clarifyMissing = computed(() => clarifyStage.value && !clarifyReady.value && !busy.value);

const needsFix = computed(() => session.value?.phase === 'needs_fix' && !studio.stopped.value);

const selectionLabel = computed(() => {
  if (!selection.kind) return '';

  // 选中整条数据流时没有节点 id，报表名比「1 个节点」有用
  if (selection.kind === 'data_flow' && !selection.ids.length) {
    const flow = view.value?.data_flows?.find((f) => f.pattern_code === selection.flowCode);
    return flow ? `报表「${flow.name}」` : '';
  }

  if (!selection.ids.length) return '';

  // 栏目选区是「改动范围」，报名字比报个数有用：用户要确认的是「圈对了没」
  if (selection.kind === 'column') {
    const names = selection.ids
      .map((key) => columns.value.find((c) => c.key === key)?.name ?? '')
      .filter(Boolean);
    return names.length ? `栏目「${names.join('」「')}」` : '';
  }

  const noun = {
    field: '个字段',
    flow_node: '个审批节点',
    flow_branch: '条分支',
    column: '个栏目',
    print: '份打印模板',
    data_flow: '个数据流节点',
  }[selection.kind];
  return `${selection.ids.length} ${noun}`;
});

/** 选区落在哪张表单上（选中字段 / 单个表单栏目时有），/ 选工具时芯片默认挂到它 */
const selectionFormKey = computed(() => {
  if (selection.formKey) return selection.formKey;
  if (selection.kind === 'column' && selection.ids.length === 1) {
    const c = columns.value.find((x) => x.key === selection.ids[0]);
    if (c && c.node_type !== 'group') return c.key;
  }
  return '';
});

/** AI 小工具：悬浮球里那一页用。没权限 / 套餐没有时 caps 说不可用，清单也不去拉 */
const toolPicker = useAiToolPicker(view);

const phaseTagType = computed(() => {
  if (published.value) return hasUnpublishedChanges.value ? 'warning' : 'success';
  if (partiallyPublished.value) return 'warning';
  if (needsFix.value) return 'danger';
  return 'info';
});

/** 画布还空着时，右边那片灰区要告诉他「现在该他做什么」 */
const waitingHint = computed(() => {
  if (awaitingClarify.value) return '左边先把需求确认一下，确认完 AI 会先给出目录。';
  if (clarifyMissing.value) return '上一轮需求分析没跑完，左边点「重新分析需求」再来一次。';
  if (awaitingOutline.value) return '目录已经出来了，左边确认一下就开始生成表单。';
  return '在左边把想管什么说清楚，AI 会先规划目录，再一张张把表单生成出来。';
});

/** 第一次拿到栏目时自动打开第一张表单，省掉一次没有意义的点击 */
watch(selectableColumns, (list) => {
  if (!activeColumnKey.value && list.length) {
    activeColumnKey.value = list[0].key;
  }
});

/**
 * 切换表单时清掉字段/节点级选区：它们属于上一张表单，留着只会让指令指错对象。
 * 栏目级选区是用户划的「改动范围」，跟看哪张表无关，要留着 ——
 * 否则「选中采购分组，再点开采购订单看一眼字段」这个最自然的动作会把范围弄丢。
 */
watch(activeColumnKey, () => {
  if (selection.kind !== 'column') studio.clearSelection();

  // 页面栏目只有一个页签，进出都得跟着切
  if (activePage.value) {
    activeTab.value = 'page';
    return;
  }
  if (activeTab.value === 'page') activeTab.value = 'form';

  // 新表单未必有审批流/打印/报表，留在一个不存在的页签上会看到空白
  if (activeTab.value === 'flow' && !activeFlow.value) activeTab.value = 'form';
  if (activeTab.value === 'print' && !activePrint.value) activeTab.value = 'form';
  if (activeTab.value === 'data_flow' && !hasDataFactoryTab.value) activeTab.value = 'form';
});

/** 字段、节点、模板分属三个页签，切页签后旧选区在画布上已经看不见了，留着只会让指令指错对象 */
watch(activeTab, () => {
  if (selection.kind !== 'column') studio.clearSelection();
});

/** 当前作为改动范围的栏目 key，树上要标出来 */
const scopedKeys = computed(() => (selection.kind === 'column' ? selection.ids : []));

// ---------- 生成中的揭示：树打勾、自动跳转、蓝紫波浪 ----------

/** 树上刚亮起来的那一行 */
const freshKey = ref('');

/** 用户最近一次自己点栏目 / 切页签的时间：5 秒内不抢他的视线 */
const lastUserPickAt = ref(0);

/** 揭示动画开着 */
const revealing = ref(false);
let revealTimer: number | undefined;
let freshTimer: number | undefined;

/** 做好的那一项要切到哪个页签；内容还没拉回来时先记着，拉回来再切 */
const pendingTab = ref<{ key: string; tab: 'form' | 'flow' | 'print' } | null>(null);

function triggerReveal() {
  // 先关再开，连续两张表单做完也能各放一次
  revealing.value = false;
  nextTick(() => {
    revealing.value = true;
  });
  window.clearTimeout(revealTimer);
  revealTimer = window.setTimeout(() => {
    revealing.value = false;
  }, 1400);
}

function tabFor(kind: string): 'form' | 'flow' | 'print' | null {
  if (kind === 'form') return 'form';
  if (kind === 'flow') return 'flow';
  if (kind === 'print') return 'print';
  return null;
}

/** 这一项的内容已经在视图里了没有（item_done 先到，蓝图要再拉一次才有） */
function hasContent(key: string, tab: 'form' | 'flow' | 'print'): boolean {
  const v = view.value;
  if (!v) return false;
  if (tab === 'form') return !!v.forms?.[key];
  if (tab === 'flow') return v.approval_flows.some((f) => f.column_key === key);
  return v.print_templates.some((t) => t.column_key === key);
}

function showItem(key: string, tab: 'form' | 'flow' | 'print') {
  activeColumnKey.value = key;
  activeTab.value = tab;
  triggerReveal();
}

// ---------- 蜂群看板：表单、审批流、打印模板、数据工厂一个节目一个节目画出来 ----------

/**
 * 演示模式：地址上带 ?swarmDemo=1（或 fast）。不碰任何生成接口，拿这套系统已有的
 * 表单、审批流、打印模板、数据流按假节奏回放，调动画用。fast 档的假后端故意比
 * 动画快得多，用来看「后端先做完，动画把欠的画完」。正式使用时没有这个参数。
 */
const swarmDemo = computed<SwarmDemoSpeed>(() => {
  const v = String(route.query.swarmDemo ?? '');
  if (!v) return '';
  return v === 'fast' ? 'fast' : 'slow';
});

/** 后端的流水线正在跑（含排队）。看板从这里开场，但不跟着它收场 —— 欠的画完才收 */
const swarmRunning = computed(() => {
  const p = pipelineProgress.value;
  if (!p || activity.value !== 'running') return false;
  return p.status === 'running' || p.status === 'queued';
});

const stageRef = ref<HTMLElement>();
const treeRef = ref<InstanceType<typeof ColumnTree>>();
const boardRef = ref<InstanceType<typeof SwarmBoard>>();

const swarm = useSwarm({
  columns,
  forms: computed(() => view.value?.forms),
  failures: computed(() => view.value?.field_failures),
  items: computed(() => pipelineProgress.value?.items),
  flows: computed(() => view.value?.approval_flows),
  prints: computed(() => view.value?.print_templates),
  reports: computed(() => view.value?.data_flows),
  running: swarmRunning,
  stage: computed(() => String(pipelineProgress.value?.stage ?? '')),
  percent: computed(() => pipelineProgress.value?.percent),
  making: computed(() => {
    const entry = pipelineProgress.value?.stages.find((s) => s.stage === 'artifacts');
    if (!entry) return 0;
    if (entry.status === 'done') return 1;
    return entry.total ? (entry.done_items ?? 0) / entry.total : 0;
  }),
  loadPrint: async (index) => normalizeTemplateData((await fetchStudioPrintTemplate(sessionId, index)).data),
  loadReport: (index) => fetchStudioDataFlow(sessionId, index),
  onSeek: (key) => treeRef.value?.reveal(key),
  demo: swarmDemo,
});

/** 这一场演出开着：从流水线开跑，到欠的全画完（看板显不显示另说） */
const swarmActive = swarm.live;

/**
 * 这一趟生成里已经做好的表单：只在流水线跑着的时候打勾，跑完勾就没意义了。
 * 蜂群看板开着时勾跟着动画打（画完一张打一个），不跟着后端打。
 */
const doneKeys = computed(() => {
  if (swarmActive.value) return swarm.drawnKeys.value;
  if (activity.value !== 'running') return [];
  return (pipelineProgress.value?.items ?? [])
    .filter((item) => item.kind === 'form' && item.ok)
    .map((item) => item.key);
});

/**
 * 顶上的阶段条。看板开着的时候和对话框里的进度条一样跟着看板走：后端已经在做
 * 审批流了、台上表单才画到一半，这里亮的还是「设计表单」，百分比也是画到哪算哪。
 */
interface RailState {
  stage: AiStage | '';
  busy: boolean;
  detail: string;
  percent: number | null;
}

const rail = computed<RailState>(() => {
  const shown = swarm.progress.value;
  const stage = session.value?.stage ?? '';

  if (!shown) {
    return {
      stage,
      busy: busy.value,
      detail: busy.value ? progressText.value || activityLabel.value : '',
      percent: activity.value === 'running' ? pipelineProgress.value?.percent ?? null : null,
    };
  }

  // 幕间台上没东西在画：后端还在跑就照后端的说；后端停了，等的只能是刚做好的审批流 / 打印 / 数据工厂
  if (shown.scene === 'wait') {
    return {
      stage: swarm.backendDone.value ? 'artifacts' : stage,
      busy: true,
      detail: busy.value ? progressText.value || activityLabel.value : '',
      percent: shown.percent,
    };
  }

  return {
    stage: shown.scene === 'fields' ? 'fields' : 'artifacts',
    busy: true,
    detail: `${shown.label} ${shown.counter}`.trim(),
    percent: shown.percent,
  };
});

/** 用户点了栏目 / 页签，看板让位给真画布；下一项做好且他 5 秒没动，或点「返回蜂群视图」，再回来 */
const swarmHidden = ref(false);
/** 这一场刚结束：卡片收拢、淡出，然后切回真画布 */
const swarmClosing = ref(false);
let swarmCloseTimer: number | undefined;

const swarmVisible = computed(
  () => !swarmHidden.value && ((swarmActive.value && swarm.hasWork.value) || swarmClosing.value),
);

/** 看板被用户藏起来了但还在画：页签栏上给他一个回去的入口 */
const swarmReturnable = computed(() => swarmHidden.value && swarmActive.value && swarm.hasWork.value);

watch(swarmActive, (on, was) => {
  if (on) {
    swarmHidden.value = false;
    swarmClosing.value = false;
    window.clearTimeout(swarmCloseTimer);
    return;
  }
  if (!was || swarmHidden.value) return;
  swarmClosing.value = true;
  window.clearTimeout(swarmCloseTimer);
  swarmCloseTimer = window.setTimeout(() => {
    swarmClosing.value = false;
  }, 1200);
});

/** 光标层问：这个 worker 的光标现在该落在哪个元素上 */
function resolveCursor(worker: SwarmWorker): DOMRect | null {
  if (worker.target.kind === 'tree') {
    return (
      treeRef.value?.rowRect(worker.target.key) ??
      boardRef.value?.cardRect(worker.index, { kind: 'home' }) ??
      null
    );
  }
  return boardRef.value?.cardRect(worker.index, worker.target) ?? null;
}

const SWARM_TABS: Record<SwarmAct, 'form' | 'flow' | 'print' | 'data_flow'> = {
  fields: 'form',
  flows: 'flow',
  prints: 'print',
  reports: 'data_flow',
};

/** 点小卡（或那张打印纸）：去看这一件的真画布 */
function onOpenSwarmCard(key: string, act: SwarmAct) {
  markUserPick();
  activeColumnKey.value = key;
  activeTab.value = SWARM_TABS[act];
}

/**
 * 一张表单 / 一条审批流 / 一份打印模板刚做好。
 *
 * 树上打勾、亮一下；用户没在自己翻的话，画布跳过去并从上到下揭示出来。
 * 他正在看别的（5 秒内点过），就只在树上提示，不抢。
 * 蜂群看板开着时由它接手：做好的东西是在看板上画出来的，不切真画布。
 */
watch(lastItem, (item) => {
  if (!item || !item.ok) return;

  const tab = tabFor(item.kind);
  if (!tab) return;

  freshKey.value = item.key;
  window.clearTimeout(freshTimer);
  freshTimer = window.setTimeout(() => {
    if (freshKey.value === item.key) freshKey.value = '';
  }, 1600);

  if (Date.now() - lastUserPickAt.value < 5000) return;

  if (swarmActive.value) {
    swarmHidden.value = false;
    return;
  }

  if (hasContent(item.key, tab)) {
    showItem(item.key, tab);
  } else {
    pendingTab.value = { key: item.key, tab };
  }
});

/** 蓝图拉回来了：刚才那一项的内容到位就切过去 */
watch(view, () => {
  const pending = pendingTab.value;
  if (!pending) return;
  if (!hasContent(pending.key, pending.tab)) return;

  pendingTab.value = null;
  if (Date.now() - lastUserPickAt.value < 5000) return;
  showItem(pending.key, pending.tab);
});

function markUserPick() {
  lastUserPickAt.value = Date.now();
  pendingTab.value = null;
  swarmHidden.value = true;
}

onBeforeUnmount(() => {
  window.clearTimeout(revealTimer);
  window.clearTimeout(freshTimer);
  window.clearTimeout(swarmCloseTimer);
});

/**
 * 点任何一个栏目（分组、表单、二级栏目都一样）都把它圈成改动范围，同时把能看的打开。
 *
 * 以前只有分组能当范围，表单点了只是打开看看；后端又只把选区写进提示词，模型顺手改
 * 到别处也没人拦 —— 用户的体感就是「选了也没用」。现在后端按选区做硬校验，所以这里
 * 得让每个栏目都能被圈进去。再点一次已经圈住的栏目就是取消范围。
 */
function onPickColumn(key: string) {
  const column = columns.value.find((c) => c.key === key);
  if (!column) return;

  markUserPick();

  const isForm = column.node_type === 'form' || column.node_type === 'flow_form';
  if (column.node_type !== 'group') {
    activeColumnKey.value = key;
  }

  if (selection.kind === 'column' && selection.ids.length === 1 && selection.ids[0] === key) {
    studio.clearSelection();
    return;
  }

  studio.setSelection({ kind: 'column', formKey: isForm ? key : '', ids: [key] });
}

function onSelectFields(ids: string[]) {
  studio.setSelection({ kind: 'field', formKey: activeColumnKey.value, ids });
}

/**
 * H2：点一条自检问题 → 打开对应栏目、切到该改的页签；问题落在某个字段上时顺手选中它。
 * 找不到栏目（整体问题、已删的表）就只把顶部清单展开。
 */
async function jumpToIssue(issue: AiPrecheckIssue, fromKey = '') {
  const key = fromKey || columnKeyOf(issue);
  const column = columns.value.find((c) => c.key === key);
  if (!column) {
    issuesOpen.value = true;
    return;
  }

  markUserPick();
  treeRef.value?.reveal(key);
  if (column.node_type === 'group') return;

  activeColumnKey.value = key;
  await nextTick();

  const want = tabOf(issue);
  const available: Record<string, boolean> = {
    form: activePage.value === null,
    flow: activeFlow.value !== null,
    print: activePrint.value !== null,
    data_flow: hasDataFactoryTab.value,
    page: activePage.value !== null,
  };
  const fallback = activePage.value === null ? 'form' : 'page';
  activeTab.value = available[want] ? want : fallback;

  const fieldId = issue.locator?.field_id;
  if (activeTab.value === 'form' && typeof fieldId === 'string' && fieldId) {
    await nextTick();
    onSelectFields([fieldId]);
  }
}

/** 检查建议的「去看看」：和自检问题同一套跳转，审批类的切到审批页签 */
function onReviewPlace(place: { form: string; field: string }, rule: string) {
  const flow = rule === 'no_approval' || rule.startsWith('tier_');
  void jumpToIssue({
    level: 'warning',
    category: flow ? 'approval' : 'field',
    code: rule,
    message: '',
    locator: flow
      ? { stage: 'artifacts', artifact_kind: 'approval_flow', column_key: place.form }
      : { stage: 'fields', column_key: place.form, field_id: place.field },
  } as AiPrecheckIssue);
}

function onSelectFlow(kind: 'flow_node' | 'flow_branch', ids: string[]) {
  studio.setSelection({ kind, formKey: activeColumnKey.value, ids });
}

/** 打印模板整份是一个选区单位：后端 selectionText 把 print 解释成这张表单的模板 */
function onSelectPrint(on: boolean) {
  if (!on) {
    studio.clearSelection();
    return;
  }
  studio.setSelection({
    kind: 'print',
    formKey: activeColumnKey.value,
    ids: [activeColumnKey.value],
  });
}

/**
 * 页面整张是一个选区单位。
 *
 * 用它自己的栏目 key 作为 column 选区：用户对页面的要求基本都是整体的
 * （「再加一张饼图」「这张报表页不要了」），没有比栏目更细的粒度可选。
 */
function onSelectPage(on: boolean) {
  if (!on) {
    studio.clearSelection();
    return;
  }
  studio.setSelection({ kind: 'column', ids: [activeColumnKey.value] });
}

/**
 * 数据流按版式 code 定位，节点是可选的。
 *
 * 只给 flowCode 就是「这整张报表」（重做 / 删掉），再带上节点 id 就是
 * 「这一段算得不对」—— 后端的选区切片会把那个节点的配置单独摊给模型看。
 */
function onSelectDataFlow(flowCode: string, nodeIds: string[]) {
  if (!flowCode) {
    studio.clearSelection();
    return;
  }
  studio.setSelection({ kind: 'data_flow', flowCode, ids: nodeIds });
}

/** 发布确认框里的那个勾：默认勾上，装机第一眼看到有数据的报表比空表直观得多 */
const publishWithDemo = ref(true);

/** 演示数据账本：已有多少条（菜单上的角标、确认框里的数字都从这儿来） */
const demoLive = computed(() => studio.demoSummary.value?.live ?? 0);
/** 统计还没拿到时不把「清除」灰掉：宁可让后端回「账本为空」也别挡住一次本该能做的清除 */
const demoKnown = computed(() => studio.demoSummary.value !== null);

// 已发布的系统一进来就看一眼账本，角标才有数
watch(published, (v) => {
  if (v) void studio.refreshDemoSummary();
}, { immediate: true });

/**
 * 发布。
 *
 * 演示数据在 5174 上走 AI 服务自己的账本（不动 forms / workflow 的代码）：
 * 每写一条记一条，清除只按账本逐条删，所以这里可以放心给出「同时生成演示数据」的勾。
 */
async function onPublish() {
  if (precheckErrors.value.length) {
    // H2：说清是哪几个栏目的哪几条，并把顶部清单展开
    const where = blockingSummary(precheckMarks.value, columnNames.value);
    issuesOpen.value = true;
    ElMessage.warning({
      message: `自检还有 ${precheckErrors.value.length} 处要先改：${where || '见顶部「自检」清单'}。点目录里的红色数字可以直接跳过去`,
      duration: 8000,
    });
    return;
  }

  // 「补齐报表」是接着上一趟发布继续，系统已经在了，不再问演示数据
  if (publishGap.value?.resumable) {
    await studio.publish();
    return;
  }

  publishWithDemo.value = true;

  try {
    await ElMessageBox.confirm(
      () =>
        h('div', { class: 'ai-studio__publish-confirm' }, [
          h('p', null, '发布后会正式建好这套系统，包括表单、流转、打印模板、报表和看板。以后要改，回到这个工作台里说就行。'),
          h(
            ElCheckbox,
            {
              modelValue: publishWithDemo.value,
              'onUpdate:modelValue': (v: string | number | boolean) => {
                publishWithDemo.value = v === true;
              },
            },
            () => '同时生成演示数据：每张表单 6~8 条，流程单会自动走完审批，报表和仪表盘马上有东西看，可随时一键清除',
          ),
        ]),
      '发布到系统',
      { confirmButtonText: '发布', cancelButtonText: '再看看', type: 'info' },
    );
  } catch {
    return;
  }

  await studio.publish({ demoData: publishWithDemo.value });
}

/**
 * 生成 / 追加演示数据。
 *
 * 已有演示数据时后端会拒绝第一次请求（DEMO_EXISTS），这里接着问一句是追加还是先清除，
 * 不让用户看到一个报错。
 */
async function onSeedDemoData(append = false) {
  const live = demoLive.value;

  try {
    await ElMessageBox.confirm(
      append && live > 0
        ? `现在已有 ${live} 条演示数据。再追加一批：每张表单 6~8 条，流程单自动走完审批（以真实成员身份提交与审批，不会给同事留待办）。每一条都记入账本，之后可以一键清除。`
        : '会往每张表单里写 6~8 条演示数据：以企业里真实成员的身份提交，流程单自动走完审批，不会给同事留待办。每一条都记入账本，之后可以在这个菜单里一键清除；手工录入的真实数据不受影响。',
      append ? '追加演示数据' : '生成演示数据',
      { confirmButtonText: append ? '追加' : '生成', cancelButtonText: '取消', type: 'info' },
    );
  } catch {
    return;
  }

  const outcome = await studio.seedDemoData({ append });

  if (outcome !== 'exists') return;

  try {
    await ElMessageBox.confirm(
      `这套系统里已经有 ${studio.demoSummary.value?.live ?? live} 条演示数据。是再追加一批，还是先清除？`,
      '已有演示数据',
      { confirmButtonText: '追加一批', cancelButtonText: '先清除', type: 'warning', distinguishCancelAndClose: true },
    );
  } catch (action) {
    if (action === 'cancel') await onClearDemoData();
    return;
  }

  await studio.seedDemoData({ append: true });
}

async function onClearDemoData() {
  const live = demoLive.value;

  try {
    await ElMessageBox.confirm(
      live > 0
        ? `只删除账本里记着的 ${live} 条演示数据：每一条先与系统里的记录核对（表单、创建人一致）再软删，核对不上的一律不删。手工录入的真实数据不会动。删完会重新跑一遍报表。`
        : '账本里目前没有记到演示数据。清除只按账本逐条进行，不会按任何条件去系统里找数据删。',
      '清除演示数据',
      { confirmButtonText: '清除', cancelButtonText: '取消', type: 'warning' },
    );
  } catch {
    return;
  }

  await studio.clearDemoData();
}

/** 菜单展开时刷新一下账本统计，角标和确认文案里的数字才是新的 */
function onDemoMenuVisible(visible: boolean) {
  if (visible) void studio.refreshDemoSummary();
}

function backToCubeSystem() {
  // 「创建系统」是在当前页签跳进来的：原路回到 AI 系统设置，不关页签
  if (window.history.state?.back) {
    router.push({ name: 'ai-system' as never });
    return;
  }
  // 工作台是独立页签打开的，直接关掉比 router.back() 可靠 —— 这一页
  // 多半是整个页签的第一条历史，back 只会退到空白页
  window.close();
  // 浏览器拒绝关闭脚本未打开的页签时退回 AI 系统设置页。
  // 走 router.resolve 而不是写死路径：部署时前端可能挂在子目录下
  window.location.href = router.resolve({ name: 'ai-system' }).href;
}

onMounted(async () => {
  fieldTypeLabels.value = Object.fromEntries(
    (await fetchAiFieldTypesCached().catch(() => [])).map((t) => [t.type, t.label]),
  );
  // 有的入口（比如应用市场的「让 AI 生成」）不带会话号就过来了：补一个空白会话，别给他看报错
  if (!sessionId) {
    await openBlankSession();
    return;
  }
  await studio.bootstrap();
});

async function openBlankSession() {
  try {
    const created = await createBlankStudioSession();
    // 会话号在这一页里是定死的，换会话就整页换
    window.location.replace(router.resolve({ name: 'ai-studio' as never, query: { session: String(created.id) } }).href);
  } catch (error) {
    // 再试一次后台会给回同一个没用过的空白系统，不会多建
    loadError.value = aiErrorCode(error) === 'AI_SERVICE_UNREACHABLE'
      ? 'AI 现在连不上，系统没有建成，请稍后再试。'
      : resolveAiError(error, '没能新建系统，请返回后再试一次');
  }
}

function goPlanCenter() {
  router.push({ name: 'plan-center' as never }).catch(() => undefined);
}

/** 充值 / 升级后回来再跑：bootstrap 会按会话当前阶段接着走（intent 阶段重新理解需求） */
async function retryAfterQuota() {
  quotaBlocked.value = '';
  await studio.bootstrap();
}

// ---------- 三块：对话 / 目录 / 主内容区 ----------

const chatRef = ref<InstanceType<typeof ChatPanel>>();
const dockRef = ref<InstanceType<typeof Dock>>();

/** 主内容区这一刻摆什么 */
const mainState = computed<'loading' | 'quota' | 'blank' | 'waiting' | 'swarm' | 'canvas'>(() => {
  if (!session.value) return 'loading';
  if (!columns.value.length) {
    if (quotaBlocked.value && !busy.value) return 'quota';
    return isBlank.value && !busy.value ? 'blank' : 'waiting';
  }
  return swarmVisible.value ? 'swarm' : 'canvas';
});

/** 已经填进输入框的示例，卡片上标出来 */
const pickedExample = ref('');
/** 拿它去应用市场问一声有没有现成的；原来新建弹窗里就有这个提示 */
const pickedPrompt = ref('');

async function onPickExample(template: IndustryTemplate) {
  const ok = await chatRef.value?.setDraft(template.prompt);
  // 输入框里已经有字、他选了不替换
  if (ok === false) return;
  pickedExample.value = template.title;
  pickedPrompt.value = template.prompt;
}

const UNTITLED = '未命名系统';
/**
 * 会话上的名字说了算：用户改名改的是它，蓝图里的名字要等下一次生成才跟上。
 * 还没起名时才看蓝图；蓝图也没有名字时后端给的是「未命名应用」，界面上统一叫「未命名系统」。
 */
const systemName = computed(() => {
  const own = session.value?.system_name?.trim();
  if (own && own !== UNTITLED) return own;
  const planned = view.value?.app.name?.trim();
  return planned && planned !== '未命名应用' ? planned : UNTITLED;
});
const untitled = computed(() => systemName.value === UNTITLED);

// ---------- 专家与悬浮球 ----------

/** 顶栏上的专家：团队接口还没回来时先用会话上的主专家、直播里的专家顶着 */
const expertSummary = computed(() => {
  const team = dockRef.value?.team ?? null;
  const live = agents.value;
  const lead = team?.lead?.name || expert.value?.name || live.find((a) => a.role === 'lead')?.name || '';
  const members = new Set([
    ...(team?.members ?? []).map((m) => m.name),
    ...live.filter((a) => a.role === 'member').map((a) => a.name),
  ]);
  members.delete(lead);
  return { lead, members: [...members] };
});

const expertTitle = computed(() => {
  const { lead, members } = expertSummary.value;
  return [lead ? `主专家：${lead}` : '', members.length ? `子专家：${members.join('、')}` : ''].filter(Boolean).join('；');
});

function openDock(section?: DockSection) {
  dockRef.value?.show(section);
}

/** 发过的附件接口上不能再绑一次，引用靠文件名：AI 读得到这套系统的全部附件 */
async function onQuoteAttachment(attachment: AiAttachment) {
  const text = `参考附件「${attachment.filename}」，`;
  const panel = chatRef.value as (InstanceType<typeof ChatPanel> & { appendDraft?: (text: string) => void }) | undefined;
  // 能接在后面就接在后面；对话面板没给这个口子时退回「替换前先问一声」
  if (panel?.appendDraft) panel.appendDraft(text);
  else await panel?.setDraft(text);
}

function onUseTool(payload: { tool: AiTool; formKey: string }) {
  chatRef.value?.pickTool(payload.tool, payload.formKey || undefined);
}

// ---------- 说话生成扩展 ----------

const ExtBuildDialog = defineAsyncComponent(() => import('@/views/ai-tools/build/ext-build-dialog.vue'));
/** key 为空 = 从「/」菜单来的，不对应哪条建议 */
const extBuild = ref<{ open: boolean; key: string; template: string | null; text: string } | null>(null);

function openExtBuild(action: { [key: string]: unknown }) {
  const form = String(action.form ?? '');
  extBuild.value = {
    open: true,
    key: String(action.key ?? ''),
    template: action.template ? String(action.template) : null,
    text: form ? `给「${form}」做一个${String(action.name ?? '识别')}` : '',
  };
}

/** 试过、发布好了：是从建议来的就挂上；从菜单来的放进输入框，挂到哪张表由人说 */
async function onExtPublished({ toolId }: { toolId: number }) {
  const key = extBuild.value?.key;
  if (extBuild.value) extBuild.value.open = false;
  if (key) {
    const done = await studio.acceptExt(key, toolId);
    if (done?.added) ElMessage.success('加上了');
    return;
  }
  const tool = (await fetchAiTools().catch(() => null))?.tools.find((t) => t.id === toolId);
  if (tool) onUseTool({ tool, formKey: '' });
  ElMessage.success('已经发布。说一下要挂到哪张表，就能加上');
}

/** E4：输入框「/」菜单里选的动作。会改线上系统的一律先问一声，不直接执行 */
async function onComposerAct(action: { type: string; [key: string]: unknown }) {
  if (action.type === 'focus') {
    issuesOpen.value = true;
    await nextTick();
    document.querySelector('.ai-studio__issues-bar')?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  } else if (action.type === 'ext_build') {
    openExtBuild(action);
  } else if (action.type === 'dock') {
    openDock(action.section as DockSection);
  } else if (action.type === 'experts') {
    await Promise.all([dockRef.value?.reloadExperts(), studio.reloadAll()]);
  } else if (action.type === 'refresh') {
    await studio.reloadAll();
  } else if (action.type === 'publish') {
    if (!published.value && !publishGap.value?.resumable) {
      await onPublish();
      return;
    }
    try {
      await ElMessageBox.confirm(
        published.value ? '会把刚才的改动更新到已经在用的系统里。' : '会接着上次没发布完的地方继续，系统已经建好的部分不会重复建。',
        published.value ? '同步到系统' : '继续发布',
        { confirmButtonText: published.value ? '同步' : '继续发布', cancelButtonText: '再看看', type: 'info' },
      );
    } catch {
      return;
    }
    if (published.value && !publishGap.value?.resumable) await studio.sync();
    else await onPublish();
  }
}

/** 悬浮球别盖住输入框和发送按钮 */
function dockAvoid(): HTMLElement[] {
  const root = chatRef.value?.$el as HTMLElement | undefined;
  const composer = root?.querySelector?.<HTMLElement>('[data-dock-avoid], .composer');
  return composer ? [composer] : [];
}

async function copyIntent() {
  const text = session.value?.intent_text ?? '';
  try {
    await navigator.clipboard.writeText(text);
    ElMessage.success('已复制需求');
  } catch {
    ElMessage.info(text);
  }
}
</script>

<template>
  <div class="ai-studio h-full w-full flex flex-col overflow-hidden">
    <ElResult
      v-if="loadError"
      class="m-auto"
      icon="error"
      title="打不开这个工作台"
      :sub-title="loadError"
    >
      <template #extra>
        <ElButton @click="backToCubeSystem">返回系统设置</ElButton>
      </template>
    </ElResult>

    <template v-else>
      <!-- 顶栏 -->
      <header class="ai-studio__header h-56px flex shrink-0 items-center gap-2 px-4">
        <ElButton text @click="backToCubeSystem">
          <ElIcon class="mr-1"><ArrowLeft /></ElIcon>
          返回
        </ElButton>

        <span class="ai-studio__divider" />

        <SystemTitle
          :name="systemName"
          :untitled="untitled"
          :readonly="!session || session.phase === 'archived' || viewOnly"
          :save="studio.rename"
        />

        <ElTag size="small" effect="plain" type="primary" round>AI 托管</ElTag>
        <ElTag v-if="session && !isBlank" size="small" effect="plain" round :type="phaseTagType">
          {{ studio.stopped.value ? '已停下' : hasUnpublishedChanges ? '有改动未同步' : partiallyPublished ? '部分发布' : session.phase_label }}
        </ElTag>

        <button
          v-if="expertSummary.lead || expertSummary.members.length"
          type="button"
          class="ai-studio__experts"
          :title="expertTitle"
          @click="openDock('experts')"
        >
          <ElIcon :size="14"><User /></ElIcon>
          <span class="truncate">{{ expertSummary.lead || '通用生成' }}</span>
          <span v-if="expertSummary.members.length" class="shrink-0">+ {{ expertSummary.members.length }}<span class="ai-studio__experts-unit"> 位子专家</span></span>
        </button>

        <CompletenessBadge :completeness="completeness" :busy="busy" @fill="studio.fillMissing()" />

        <div class="ml-auto flex items-center gap-2">
          <QuotaBadge :live="busy" />

          <ElButton v-if="readyToPublish && !viewOnly" type="primary" :loading="busy" @click="onPublish">
            {{ partiallyPublished ? '继续发布' : '发布到系统' }}
          </ElButton>

          <ElButton
            v-else-if="published && hasUnpublishedChanges && !viewOnly"
            type="primary"
            :loading="busy"
            @click="studio.sync()"
          >
            同步到系统
          </ElButton>

          <!-- 演示数据：角标是账本里还活着的条数；菜单展开时刷新 -->
          <ElDropdown v-if="published && !viewOnly" trigger="click" @visible-change="onDemoMenuVisible">
            <ElBadge :value="demoLive" :hidden="demoLive === 0" :max="999" type="primary">
              <ElButton text circle title="演示数据">
                <ElIcon :size="18"><MoreFilled /></ElIcon>
              </ElButton>
            </ElBadge>
            <template #dropdown>
              <ElDropdownMenu>
                <ElDropdownItem v-if="demoLive === 0" :disabled="busy" @click="onSeedDemoData(false)">
                  生成演示数据
                </ElDropdownItem>
                <ElDropdownItem v-else :disabled="busy" @click="onSeedDemoData(true)">
                  追加演示数据（已有 {{ demoLive }} 条）
                </ElDropdownItem>
                <ElDropdownItem :disabled="busy || (demoKnown && demoLive === 0)" @click="onClearDemoData">
                  清除演示数据
                </ElDropdownItem>
              </ElDropdownMenu>
            </template>
          </ElDropdown>
        </div>
      </header>

      <!--
        系统能用了，只是还差几张报表。摆一条常驻提示而不是弹一次窗：额度这件事
        用户不一定马上能解决，等他升级套餐回来，入口还得在原地等着他
      -->
      <ElAlert
        v-if="publishGap"
        class="ai-studio__gap shrink-0"
        type="warning"
        :closable="false"
        show-icon
      >
        <div class="ai-studio__gap-body">
          <div class="ai-studio__gap-line">
            <span>{{ publishGap.message }}</span>
            <ElButton
              v-if="publishGap.resumable && !viewOnly"
              class="ml-2"
              type="warning"
              size="small"
              :plain="(publishGap.kind ?? 'soft') === 'soft'"
              :loading="busy"
              @click="onPublish"
            >
              {{ gapActionText }}
            </ElButton>
            <ElButton
              v-if="publishGap.built?.length || publishGap.items?.length"
              size="small"
              text
              @click="gapDetailOpen = !gapDetailOpen"
            >
              {{ gapDetailOpen ? '收起明细' : '查看明细' }}
            </ElButton>
          </div>
          <div v-if="gapDetailOpen" class="ai-studio__gap-detail">
            <p v-if="publishGap.built?.length">
              <b>已建好：</b>{{ publishGap.built.join('、') }}
            </p>
            <p v-if="publishGap.missing?.length">
              <b>还差：</b>{{ publishGap.missing.map((m) => m.text).join('、') }}
            </p>
            <ul v-if="publishGap.items?.length">
              <li v-for="(item, i) in publishGap.items" :key="i">
                {{ item.step_label }}<template v-if="item.name">「{{ item.name }}」</template>：{{ item.reason }}
              </li>
            </ul>
          </div>
        </div>
      </ElAlert>

      <!--
        H2：自检清单。错误默认展开（发布会被拦），只有警告时收成一行（不拦发布，别吓人）。
        点一条跳到对应栏目和页签；没有栏目的整体问题排在最前。
      -->
      <div
        v-if="view?.precheck?.ran && (precheckMarks.errors || precheckMarks.warnings) && !viewOnly"
        class="ai-studio__issues shrink-0"
        :class="precheckMarks.errors ? 'is-error' : 'is-warning'"
      >
        <button type="button" class="ai-studio__issues-bar" @click="issuesOpen = !issuesOpen">
          <span class="ai-studio__issues-dot" />
          <span>{{ issuesHeadline }}</span>
          <span v-if="precheckMarks.warnings" class="ai-studio__issues-soft">{{ issuesSoftText }}</span>
          <span class="ai-studio__issues-toggle">{{ issuesOpen ? '收起' : '展开看看' }}</span>
        </button>
        <div v-if="issuesOpen" class="ai-studio__issues-list">
          <div v-for="group in issueGroups" :key="group.key || '__global'" class="ai-studio__issues-group">
            <div class="ai-studio__issues-name">{{ group.name }}</div>
            <button
              v-for="(issue, i) in group.issues"
              :key="i"
              type="button"
              class="ai-studio__issues-item"
              :class="issue.level === 'error' ? 'is-error' : 'is-warning'"
              :disabled="!group.key"
              @click="jumpToIssue(issue, group.key)"
            >
              <span class="ai-studio__issues-level">{{ issue.level === 'error' ? '要改' : '建议' }}</span>
              <span v-if="group.key" class="ai-studio__issues-tab">{{ TAB_LABELS[tabOf(issue)] }}</span>
              <span class="min-w-0 flex-1">
                {{ issue.message }}<span v-if="issue.suggestion" class="ai-studio__issues-hint"> {{ issue.suggestion }}</span>
              </span>
            </button>
          </div>
        </div>
      </div>

      <!-- 原子同步没走完（契约 43 · 7.5）：系统里改了一半，常驻红条，只能重试；对话照常能发，后端会拒绝改动并说原因 -->
      <ElAlert
        v-if="syncIncomplete"
        class="ai-studio__gap shrink-0"
        type="error"
        :closable="false"
        show-icon
      >
        <span>
          同步没完成：系统里有一部分改了、一部分没改。点「继续同步」把它做完，做完之前改动会被拦下。
        </span>
        <ElButton
          v-if="!viewOnly"
          class="ml-2"
          type="danger"
          size="small"
          :loading="busy"
          @click="studio.sync()"
        >
          继续同步
        </ElButton>
      </ElAlert>

      <!-- 还没发布时把进度摆出来：这几分钟里用户最想知道的就是「走到哪了」 -->
      <StageRail
        v-if="session && !published && !isBlank"
        :stage="rail.stage"
        :busy="rail.busy"
        :detail="rail.detail"
        :percent="rail.percent"
      />

      <div class="ai-studio__body min-h-0 flex flex-1 overflow-hidden">
        <!-- 左：对话 -->
        <ChatPanel
          v-if="session"
          ref="chatRef"
          class="ai-studio__chat h-full shrink-0"
          :studio="studio"
          title="对话"
          :selection-label="selectionLabel"
          :selection-form-key="selectionFormKey"
          :form-names="columnNames"
          :swarm-progress="swarm.progress.value"
          @publish="onPublish"
          @act="onComposerAct"
          @place="onReviewPlace"
          @open-dock="openDock"
        />
        <div v-else class="ai-studio__chat h-full shrink-0" />

        <section ref="stageRef" class="ai-studio__stage relative min-w-0 flex flex-1 overflow-hidden">
          <!-- 中：目录 -->
          <ColumnTree
            v-if="columns.length"
            ref="treeRef"
            class="ai-studio__tree h-full shrink-0"
            :columns="columns"
            :active-key="activeColumnKey"
            :failed-keys="failedKeys"
            :scoped-keys="scopedKeys"
            :done-keys="doneKeys"
            :fresh-key="freshKey"
            :working-keys="swarm.workingKeys.value"
            :later="view?.later"
            :issue-marks="precheckMarks.byColumn"
            @pick="onPickColumn"
            @issue="jumpToIssue"
            @add-later="(name) => chatRef?.appendDraft(addLaterText(name))"
          />
          <DirectoryPlaceholder
            v-else
            class="ai-studio__tree h-full shrink-0"
            :mode="mainState === 'blank' ? 'sketch' : 'waiting'"
            :live="busy"
          />

          <!-- 右：主内容区 -->
          <div class="min-w-0 flex flex-col flex-1 overflow-hidden">
            <div class="ai-studio__tabbar flex shrink-0 items-center gap-3 px-4">
              <span class="shrink-0 text-14px font-600">主内容区</span>
              <template v-if="mainState === 'canvas'">
                <span class="min-w-0 truncate text-13px text-[var(--el-text-color-secondary)]" :title="activeColumn?.name">
                  {{ activeColumn?.name }}
                </span>
                <ElTabs v-model="activeTab" class="ai-studio__tabs ml-auto shrink-0" @tab-click="markUserPick">
                  <ElTabPane v-if="activePage" name="page">
                    <template #label>
                      {{ activePage.page_type === 'dashboard' ? '仪表盘' : '报表页' }}<i v-if="activeTabMarks.page" class="ai-studio__tab-dot" :class="`is-${activeTabMarks.page}`" />
                    </template>
                  </ElTabPane>
                  <template v-else>
                    <ElTabPane name="form">
                      <template #label>
                        表单字段<i v-if="activeTabMarks.form" class="ai-studio__tab-dot" :class="`is-${activeTabMarks.form}`" />
                      </template>
                    </ElTabPane>
                    <ElTabPane v-if="activeFlow" name="flow">
                      <template #label>
                        流转<i v-if="activeTabMarks.flow" class="ai-studio__tab-dot" :class="`is-${activeTabMarks.flow}`" />
                      </template>
                    </ElTabPane>
                    <ElTabPane v-if="activePrint" name="print">
                      <template #label>
                        打印模板<i v-if="activeTabMarks.print" class="ai-studio__tab-dot" :class="`is-${activeTabMarks.print}`" />
                      </template>
                    </ElTabPane>
                    <ElTabPane v-if="hasDataFactoryTab" name="data_flow">
                      <template #label>
                        数据工厂<i v-if="activeTabMarks.data_flow" class="ai-studio__tab-dot" :class="`is-${activeTabMarks.data_flow}`" />
                      </template>
                    </ElTabPane>
                  </template>
                </ElTabs>
                <ElButton v-if="swarmReturnable" size="small" text type="primary" class="shrink-0" @click="swarmHidden = false">
                  返回生成看板
                </ElButton>
              </template>
            </div>

            <!-- 正在工作的专家：规划目录、逐张生成时都看得到是谁在做 -->
            <AgentsStrip :agents="agents" />

            <div v-if="planPending" class="ai-studio__plan-bar shrink-0" role="status">
              <span>有一版方案等你确认，<b>系统还没改</b>。右边看到的仍是现在的样子。</span>
              <ElButton size="small" type="primary" plain :disabled="busy" @click="studio.openPlanPreview()">
                查看原型图
              </ElButton>
            </div>

            <div class="relative min-h-0 flex flex-1 overflow-hidden">
              <!-- E05 P2-1：额度不足别停在「生成中」—— 说清原因、摆出原需求、给「去套餐中心 / 再试一次」 -->
              <div v-if="mainState === 'quota'" class="m-auto max-w-560px p-6">
                <ElResult icon="warning" title="AI 额度不足，这一步没有执行" :sub-title="quotaBlocked">
                  <template #extra>
                    <p v-if="session?.intent_text" class="mb-3 whitespace-pre-wrap text-left text-13px text-[var(--el-text-color-regular)]">
                      你的需求：{{ session.intent_text }}
                    </p>
                    <ElButton type="primary" @click="goPlanCenter">去套餐中心</ElButton>
                    <ElButton @click="retryAfterQuota">再试一次</ElButton>
                    <ElButton v-if="session?.intent_text" text @click="copyIntent">复制需求</ElButton>
                  </template>
                </ElResult>
              </div>

              <!-- 还没说需求：行业示例，点一块填进左边输入框 -->
              <ExamplesBoard
                v-else-if="mainState === 'blank'"
                class="min-w-0 flex-1"
                :picked="pickedExample"
                @pick="onPickExample"
                @experts="openDock('experts')"
              >
                <template #hint>
                  <MarketAiHint :text="pickedPrompt" />
                </template>
              </ExamplesBoard>

              <WaitingStage
                v-else-if="mainState === 'waiting' || mainState === 'loading'"
                class="ai-studio__enter min-w-0 flex-1"
                :busy="busy"
                :activity-label="activityLabel"
                :progress-text="progressText"
                :hint="waitingHint"
                :progress="pipelineProgress"
              />

              <!--
                生成过程中：蜂群看板。表单、审批流、数据工厂是一个 worker 一张小卡，
                光标去树上点一下再回来画；打印模板是几个光标一起画同一张纸。后端先
                做完也要把欠的画完才收场。用户点了栏目就让位。
              -->
              <SwarmBoard
                v-else-if="mainState === 'swarm'"
                ref="boardRef"
                :workers="swarm.workers"
                :now="swarm.now.value"
                :scene="swarm.scene.value"
                :stage="swarm.stage.value"
                :acts="swarm.acts.value"
                :print="swarm.print.value"
                :generated-count="swarm.generatedCount.value"
                :queued-count="swarm.queuedCount.value"
                :eta-text="swarm.etaText.value"
                :backend-done="swarm.backendDone.value"
                :stoppable="activity === 'running' && !studio.stopping.value"
                :closing="swarmClosing"
                @stop="studio.stop"
                @skip="swarm.skip"
                @open="onOpenSwarmCard"
              />

              <div v-else class="min-w-0 flex flex-col flex-1 overflow-hidden">
                <div class="ai-reveal min-h-0 flex-1 overflow-hidden" :class="{ 'is-revealing': revealing }">
                  <PageCanvas
                    v-if="activeTab === 'page'"
                    :page="activePage"
                    :form-names="columnNames"
                    :selected="selection.kind === 'column' && selection.ids.includes(activeColumnKey)"
                    @select="onSelectPage"
                  />

                  <FormCanvas
                    v-else-if="activeTab === 'form'"
                    :document="activeForm"
                    :failure="view?.field_failures?.[activeColumnKey] ?? ''"
                    :selected-ids="selection.kind === 'field' ? selection.ids : []"
                    :field-type-labels="fieldTypeLabels"
                    :form-names="columnNames"
                    @select="onSelectFields"
                  />

                  <FlowCanvas
                    v-else-if="activeTab === 'flow'"
                    :flow="activeFlow"
                    :fields="activeForm?.fieldSchema ?? []"
                    :form-name="activeColumn?.name ?? ''"
                    :selected-ids="
                      selection.kind === 'flow_node' || selection.kind === 'flow_branch'
                        ? selection.ids
                        : []
                    "
                    @select="onSelectFlow"
                  />

                  <PrintCanvas
                    v-else-if="activeTab === 'print'"
                    :template="activePrint"
                    :index="activePrintIndex"
                    :session-id="sessionId"
                    :fields="activeForm?.fieldSchema ?? []"
                    :form-name="activeColumn?.name ?? ''"
                    :selected="selection.kind === 'print' && selection.ids.includes(activeColumnKey)"
                    @select="onSelectPrint"
                  />

                  <DataFlowCanvas
                    v-else-if="activeTab === 'data_flow' && activeDataFlows.length"
                    :flows="activeDataFlows"
                    :session-id="sessionId"
                    :selected-flow-code="selection.kind === 'data_flow' ? selection.flowCode : ''"
                    :selected-node-ids="selection.kind === 'data_flow' ? selection.ids : []"
                    @select="onSelectDataFlow"
                  />

                  <!--
                    一条也没建出来时，退回列蓝本的建议。多半是缺字段（没有「到期日」
                    就没法做到期预警），所以只摆着，等用户开口说要。
                  -->
                  <div
                    v-else-if="activeTab === 'data_flow'"
                    class="h-full overflow-y-auto p-3 text-13px"
                  >
                    <p class="m-0 mb-3 text-[var(--el-text-color-secondary)] leading-relaxed">
                      按同行常见做法，建议围绕这张单据做下面这些统计和预警，这一版还没建出来。
                      要哪一个可以在左边直接说。
                    </p>

                    <div v-if="activeReport?.reports.length" class="mb-3">
                      <div class="mb-1.5 font-600">建议的报表</div>
                      <ul class="m-0 pl-5 leading-7">
                        <li v-for="(item, index) in activeReport.reports" :key="index">{{ item }}</li>
                      </ul>
                    </div>

                    <div v-if="activeReport?.alerts.length">
                      <div class="mb-1.5 font-600">建议的预警</div>
                      <ul class="m-0 pl-5 leading-7">
                        <li v-for="(item, index) in activeReport.alerts" :key="index">{{ item }}</li>
                      </ul>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <!-- 光标层盖在树和看板上面，六个光标在这上面飞 -->
          <SwarmCursors
            v-if="swarmVisible && !swarmClosing"
            :workers="swarm.workers"
            :resolve="resolveCursor"
            :container="stageRef"
          />
        </section>
      </div>
    </template>

    <!--
      同步顺利时走一条不打断人的通知（见 use-studio 的 sync）。这个弹窗只留给
      「有改动没落地」：那是他必须知道、也必须能重试的事。
    -->
    <ElDialog
      :model-value="lastSync !== null"
      title="有改动没能同步到系统"
      width="520px"
      @update:model-value="lastSync = null"
    >
      <ElAlert v-if="lastSync?.errors.length" type="error" :closable="false" show-icon>
        <template #title>{{ lastSync.errors.length }} 处失败</template>
        <ul class="m-0 pl-4 leading-6">
          <li v-for="(message, index) in lastSync.errors" :key="index">{{ message }}</li>
        </ul>
      </ElAlert>

      <template v-if="lastSync?.changes.length">
        <div class="mb-1.5 mt-3 text-13px font-600">已经落地的部分</div>
        <ul class="m-0 pl-5 text-13px leading-7">
          <li v-for="(change, index) in lastSync.changes" :key="index">{{ change }}</li>
        </ul>
      </template>

      <template #footer>
        <ElButton type="primary" :loading="busy" @click="studio.sync()">重试</ElButton>
        <ElButton @click="lastSync = null">知道了</ElButton>
      </template>
    </ElDialog>

    <!-- 附件、资料、小工具、记忆、规则、专家、版本都在这里 -->
    <Dock
      v-if="session"
      ref="dockRef"
      :studio="studio"
      :tool-picker="toolPicker"
      :avoid="dockAvoid"
      @quote="onQuoteAttachment"
      @use-tool="onUseTool"
    />

    <ExtBuildDialog
      v-if="extBuild && session"
      :key="`${extBuild.key}-${extBuild.template ?? ''}`"
      v-model:visible="extBuild.open"
      origin="studio"
      :studio-session-id="session.id"
      :template-key="extBuild.template"
      :initial-text="extBuild.text"
      @published="onExtPublished"
    />
  </div>
</template>

<!-- 发布确认框是 ElMessageBox 挂到 body 上渲染的，scoped 样式够不着，所以单开一段全局样式 -->
<style lang="scss">
.ai-studio__publish-confirm {
  p {
    margin: 0 0 12px;
    line-height: 1.6;
  }

  .el-checkbox {
    height: auto;
    align-items: flex-start;
    white-space: normal;
  }

  .el-checkbox__label {
    line-height: 1.6;
    white-space: normal;
  }
}
</style>

<style scoped lang="scss">
/*
 * 工作台自己的一套色阶。
 *
 * 不直接用 --el-border-color-lighter 之类散落在各处，是因为这一页的分区特别多
 * （对话 / 树 / 页签 / 画布 / 检视），线的深浅一旦各处不一致，整页看上去就脏。
 * 定义在根上，子组件按继承拿得到。
 */
.ai-studio {
  --ai-line: var(--el-border-color-lighter);
  --ai-chat-bg: var(--el-bg-color);
  --ai-accent-soft: var(--el-color-primary-light-9);
  --ai-shadow: 0 1px 2px rgb(0 0 0 / 4%);

  background: var(--el-bg-color-page);
}

.ai-studio__header {
  border-bottom: 1px solid var(--ai-line);
  background: var(--el-bg-color);
}

.ai-studio__divider {
  width: 1px;
  height: 16px;
  background: var(--el-border-color);
}

/*
 * 对话和主内容三七分。
 *
 * 用百分比而不是固定像素：屏幕越宽，AI 写的那段话就越不该被挤成一根细长条。
 * 下限 360px 是给笔记本留的余地 —— 再窄气泡里的表单名和字段名就要折行了。
 */
.ai-studio__chat {
  flex: 0 0 30%;
  min-width: 360px;
  border-right: 1px solid var(--ai-line);
}

/* 贴在顶栏下面的一条，所以不要圆角，只留一条底边把它和主内容分开 */
.ai-studio__gap {
  border-radius: 0;
  border-bottom: 1px solid var(--ai-line);

  :deep(.el-alert__content) {
    display: flex;
    align-items: center;
  }
}

.ai-studio__gap-body {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.ai-studio__gap-line {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px;
}

.ai-studio__gap-detail {
  font-size: 12px;
  line-height: 1.7;

  ul {
    margin: 2px 0 0;
    padding-left: 18px;
    list-style: disc;
  }
}

/* H2：自检清单横条 */
.ai-studio__issues {
  border-bottom: 1px solid var(--ai-line);
  background: var(--el-color-warning-light-9);
  font-size: 13px;

  &.is-error {
    background: var(--el-color-danger-light-9);
  }
}

.ai-studio__issues-bar {
  display: flex;
  width: 100%;
  align-items: center;
  gap: 2px;
  padding: 6px 16px;
  border: 0;
  background: none;
  text-align: left;
  color: var(--el-text-color-regular);
  cursor: pointer;
}

.ai-studio__issues-dot {
  width: 8px;
  height: 8px;
  margin-right: 6px;
  border-radius: 50%;
  background: var(--el-color-warning);

  .is-error & {
    background: var(--el-color-danger);
  }
}

.ai-studio__issues-soft {
  color: var(--el-text-color-secondary);
}

.ai-studio__issues-toggle {
  margin-left: auto;
  color: var(--el-color-primary);
}

.ai-studio__issues-list {
  max-height: 220px;
  overflow-y: auto;
  padding: 0 16px 8px;
}

.ai-studio__issues-group + .ai-studio__issues-group {
  margin-top: 6px;
}

.ai-studio__issues-name {
  font-weight: 600;
  line-height: 24px;
}

.ai-studio__issues-item {
  display: flex;
  width: 100%;
  gap: 6px;
  align-items: flex-start;
  padding: 3px 6px;
  border: 0;
  border-radius: 4px;
  background: none;
  font-size: 12px;
  line-height: 1.6;
  text-align: left;
  color: var(--el-text-color-regular);
  cursor: pointer;

  &:hover:not(:disabled) {
    background: rgb(0 0 0 / 4%);
  }

  &:disabled {
    cursor: default;
  }
}

.ai-studio__issues-level {
  flex-shrink: 0;
  padding: 0 5px;
  border-radius: 3px;
  color: #fff;
  background: var(--el-color-warning);

  .is-error > & {
    background: var(--el-color-danger);
  }
}

.ai-studio__issues-tab {
  flex-shrink: 0;
  padding: 0 4px;
  border-radius: 3px;
  background: var(--el-fill-color);
  color: var(--el-text-color-secondary);
}

.ai-studio__issues-hint {
  margin-left: 6px;
  color: var(--el-text-color-secondary);
}

/* 页签上的问题点 */
.ai-studio__tab-dot {
  display: inline-block;
  width: 6px;
  height: 6px;
  margin-left: 4px;
  border-radius: 50%;
  vertical-align: super;

  &.is-error {
    background: var(--el-color-danger);
  }

  &.is-warning {
    background: var(--el-color-warning);
  }
}

.ai-studio__stage {
  background: var(--el-bg-color-page);
}

/* 计划模式：有一版方案等确认（和原型的待确认横条同色） */
.ai-studio__plan-bar {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 16px;
  border-bottom: 1px solid #fcd34d;
  background: #fffbeb;
  color: #b45309;
  font-size: 13px;

  span {
    flex: 1;
  }
}

.ai-studio__tree {
  width: 220px;
  border-right: 1px solid var(--ai-line);
  background: var(--el-bg-color);
}

.ai-studio__tabbar {
  height: 40px;
  border-bottom: 1px solid var(--ai-line);
  background: var(--el-bg-color);
}

.ai-studio__experts {
  display: inline-flex;
  min-width: 0;
  max-width: 300px;
  align-items: center;
  gap: 5px;
  height: 24px;
  padding: 0 10px;
  font-size: 12px;
  color: var(--el-text-color-regular);
  cursor: pointer;
  border: 1px solid var(--el-border-color);
  border-radius: 12px;
  background: transparent;

  &:hover {
    color: var(--el-color-primary);
    border-color: var(--el-color-primary-light-5);
  }

  &:focus-visible {
    outline: 2px solid var(--el-color-primary-light-5);
  }
}

/* 示例收起、进度出来的那一下：淡入，不跳 */
.ai-studio__enter {
  animation: ai-studio-enter 0.28s ease-out;
}

@keyframes ai-studio-enter {
  from {
    opacity: 0;
  }
}

/*
 * 揭示动画：刚做好的表单 / 审批流 / 打印模板从上到下显露出来，
 * 前沿是一道蓝到紫的光带。只动 1.2 秒，动完什么都不留。
 */
.ai-reveal {
  position: relative;

  &.is-revealing {
    > * {
      animation: ai-reveal-clip 1.2s cubic-bezier(0.22, 1, 0.36, 1) both;
    }

    /* 跟在前沿后面的光晕 */
    &::after {
      content: '';
      position: absolute;
      top: -160px;
      right: 0;
      left: 0;
      z-index: 5;
      height: 160px;
      pointer-events: none;
      background: linear-gradient(
        180deg,
        rgb(64 158 255 / 0%) 0%,
        rgb(64 158 255 / 16%) 40%,
        rgb(139 92 246 / 30%) 80%,
        rgb(139 92 246 / 0%) 100%
      );
      animation: ai-reveal-wave 1.2s cubic-bezier(0.22, 1, 0.36, 1) both;
    }

    /* 前沿那条亮线 */
    &::before {
      content: '';
      position: absolute;
      top: 0;
      right: 0;
      left: 0;
      z-index: 6;
      height: 2px;
      pointer-events: none;
      background: linear-gradient(90deg, #409eff, #8b5cf6, #409eff);
      box-shadow: 0 0 18px 4px rgb(120 100 255 / 55%);
      animation: ai-reveal-edge 1.2s cubic-bezier(0.22, 1, 0.36, 1) both;
    }
  }
}

@keyframes ai-reveal-clip {
  from {
    clip-path: inset(0 0 100% 0);
  }

  to {
    clip-path: inset(0 0 0 0);
  }
}

@keyframes ai-reveal-wave {
  from {
    top: -160px;
  }

  to {
    top: 100%;
  }
}

@keyframes ai-reveal-edge {
  from {
    top: 0;
    opacity: 1;
  }

  90% {
    opacity: 1;
  }

  to {
    top: 100%;
    opacity: 0;
  }
}

.ai-studio__tabs {
  :deep(.el-tabs__header) {
    margin: 0;
  }

  :deep(.el-tabs__nav-wrap::after) {
    display: none;
  }

  :deep(.el-tabs__item) {
    height: 40px;
    font-size: 13px;
  }
}

/* 表单预览的底色和标签色在运行时组件里写死成浅色，暗色下这里换回来；只管工作台，不动发布后的表单页 */
html.dark .ai-studio__stage {
  :deep(.cube-form-preview-shell) {
    background-color: var(--el-bg-color) !important;
  }

  :deep(.cube-form-preview-shell .el-form-item__label) {
    color: var(--el-text-color-primary) !important;
  }
}

/* 窄屏：名字留得住，「位子专家」几个字先收起来（悬停和抽屉里有全称） */
@media (max-width: 1100px) {
  .ai-studio__experts {
    flex-shrink: 0;
    max-width: 150px;
  }

  .ai-studio__experts-unit {
    display: none;
  }

  /* 三栏并排后剩不下多少宽度：控件属性挪到表单下面，别把表单挤成一条 */
  .ai-studio__stage :deep(.ai-form-canvas) {
    flex-direction: column;
  }

  .ai-studio__stage :deep(.ai-form-canvas__inspector) {
    width: 100%;
    height: 34%;
    border-top: 1px solid var(--ai-line);
    border-left: none;
  }
}

/* 手机上看一眼进度、回一句话：一屏对话、一屏目录和画布，左右滑；顶栏只留名字和发布 */
@media (max-width: 760px) {
  .ai-studio__header {
    > :deep(.el-tag),
    > .ai-studio__divider,
    > .ai-studio__experts,
    :deep(.ai-quota-badge) {
      display: none;
    }

    :deep(.sys-title) {
      min-width: 60px;
      flex-shrink: 1;
    }

    > .ml-auto {
      flex-shrink: 0;
    }
  }

  .ai-studio__body {
    overflow-x: auto;
    scroll-snap-type: x mandatory;
  }

  /* 右边露出一条边，看得出还能往左滑 */
  .ai-studio__chat {
    min-width: 0;
    flex-basis: calc(100vw - 20px);
    scroll-snap-align: start;
  }

  .ai-studio__stage {
    min-width: 100vw;
    scroll-snap-align: end;
  }

  .ai-studio__tree {
    width: 150px;
  }

  /* 说明栏排到看板下面，别把看板挤成一条 */
  .ai-studio__stage :deep(.ai-page) {
    flex-direction: column;
  }

  .ai-studio__stage :deep(.ai-page__main) {
    flex: none;
  }

  .ai-studio__stage :deep(.ai-page__inspector) {
    width: 100%;
  }
}
</style>
