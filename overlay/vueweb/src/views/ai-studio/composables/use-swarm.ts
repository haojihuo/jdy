import { type Ref, computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import type {
  AiApprovalFlowSummary,
  AiColumn,
  AiFormDocument,
  AiPrintTemplateSummary,
} from '@/service/api/ai-generator';
import type {
  AiStudioDataFlowDetail,
  AiStudioDataFlowSummary,
  AiStudioProgressItem,
} from '@/service/api/ai-studio';
import type { TemplateData } from '@/views/form-print/editor/types';
import { type SheetCell, buildSheetModel, paintableCells } from '../modules/print-sheet-model';
import { type GraphSketch, flowGraphOf, reportGraphOf } from '../modules/swarm/swarm-graph';
import { type Sketch, drawIntervalMs, sketchOf } from '../modules/swarm/swarm-sketch';
import { prefersReducedMotion } from '../modules/swarm/swarm-paths';

/**
 * 蜂群看板的导演。
 *
 * 一场生成分四个节目，按顺序演：表单 → 审批流 → 打印模板 → 数据工厂。
 *
 * - 表单：六个 worker 各认领一张，光标去目录树点一下，回到自己的小卡上等；结果
 *   到了按真实字段一笔一笔画出来，打勾，再认领下一张。
 * - 审批流、数据工厂：也是一个 worker 一张卡，各画各的节点和连线。
 * - 打印模板：一次只画一份，几个光标同时在同一张纸上画，各管一片格子。
 *
 * 后端比动画快是常态（一百张表单后端几十秒就回来了）。所以动画不跟着后端的阶段
 * 走，而是自己记账：后端每报一项就记一笔，上一个节目没画完不开下一个，后端全做完
 * 了也要把欠的画完才收场。欠得多就画得快，但一张都不跳。
 *
 * 画的都是真东西（字段、节点、格子都取自生成结果），只有节奏是前端编排的。
 */

export const SWARM_MAX_WORKERS = 6;

/** 六种颜色，避开红色（留给失败）；和工作台的蓝紫主色系兼容 */
export const SWARM_COLORS = ['#409eff', '#8b5cf6', '#10b981', '#f59e0b', '#06b6d4', '#ec4899'];

export type SwarmPhase = 'idle' | 'seeking' | 'thinking' | 'drawing' | 'done' | 'failed';

/** 四个节目 */
export type SwarmAct = 'fields' | 'flows' | 'prints' | 'reports';

/** 台上现在是什么：某个节目，或者幕间（动画画完了，在等后端） */
export type SwarmScene = SwarmAct | 'wait';

export type CursorTarget =
  | { kind: 'home' }
  | { kind: 'tree'; key: string }
  | { kind: 'block'; blockId: string }
  | { kind: 'cell'; cellKey: string }
  | { kind: 'check' };

export interface SwarmWorker {
  index: number;
  color: string;
  phase: SwarmPhase;
  /** 手上这件活属于哪个节目 */
  act: SwarmAct;
  /** 正在做（或刚做完）的那张表单的栏目 key；审批流、打印、数据工厂是它们挂的那张表单 */
  key: string;
  name: string;
  /** 审批流 / 打印 / 数据工厂那一件的标识；表单用不上 */
  jobId: string;
  /** 这一轮从什么时候开始等，thinking 阶段的计时从这里算 */
  startedAt: number;
  /** 表单的草图 */
  sketch: Sketch | null;
  /** 审批流 / 数据工厂的草图 */
  graph: GraphSketch | null;
  /** 画到第几步、一共几步（表单是字段，流程是节点，打印是格子） */
  drawn: number;
  total: number;
  failure: string;
  /** 光标现在该去哪 */
  target: CursorTarget;
  /** 目标每变一次加一，光标层据此起飞 */
  hop: number;
  /** 最近一次「点到树上」的时刻，光标层据此画涟漪 */
  clickAt: number;
  /** 现在一步多少毫秒；光标飞一趟不能比这更久，否则跟不上自己画的东西。0 = 不限 */
  pace: number;
  /** 光标名牌上写什么（正在画的字段 / 节点 / 格子）；空着就写名字 */
  tag: string;
}

/** 正在被几个光标一起画的那份打印模板 */
export interface SwarmPrint {
  id: string;
  key: string;
  name: string;
  formName: string;
  /** 第几份 / 共几份 */
  position: number;
  count: number;
  phase: 'opening' | 'painting' | 'done' | 'failed';
  data: TemplateData | null;
  /** 格子 key → 画它的 worker 的颜色 */
  painted: Record<string, string>;
  cells: number;
  paintedCount: number;
}

export interface SwarmActState {
  act: SwarmAct;
  label: string;
  total: number;
  done: number;
  state: 'todo' | 'now' | 'done';
}

/**
 * 按「画到哪了」算的进度：对话框里的进度条、顶上的阶段条用它，不用后端的数。
 * 后端做完 100 张、台上才画到第 57 张，这里就是 57。
 */
export interface SwarmProgress {
  /** 0~99 */
  percent: number;
  /** 现在演到哪个节目；幕间是 wait（这时台上没东西在画，说什么由后端的进度定） */
  scene: SwarmScene;
  /** 「正在画什么」；幕间为空 */
  label: string;
  /** 这个节目画到第几件，如 57/100；幕间为空 */
  counter: string;
  /** 刚画完的那一件的名字 */
  recent: string;
  /** 画完了几张表单 */
  forms: number;
}

export type SwarmDemoSpeed = '' | 'slow' | 'fast';

export interface UseSwarmOptions {
  columns: Ref<AiColumn[]>;
  forms: Ref<Record<string, AiFormDocument> | undefined>;
  failures: Ref<Record<string, string> | undefined>;
  items: Ref<AiStudioProgressItem[] | undefined>;
  flows: Ref<AiApprovalFlowSummary[] | undefined>;
  prints: Ref<AiPrintTemplateSummary[] | undefined>;
  reports: Ref<AiStudioDataFlowSummary[] | undefined>;
  /** 后端的流水线正在跑（含排队） */
  running: Ref<boolean>;
  /** 后端现在跑到哪一格：fields / relations / artifacts / precheck */
  stage: Ref<string>;
  /** 后端自己报的总进度 0~100：画的进度不会跑到它前面去 */
  percent?: Ref<number | undefined>;
  /** 后端「审批流 / 打印 / 数据工厂」那一格做了多少，0~1 */
  making?: Ref<number>;
  /** 按 print_templates 里的下标拉整张网格 */
  loadPrint: (index: number) => Promise<TemplateData>;
  /** 按 data_flows 里的下标拉整张图 */
  loadReport: (index: number) => Promise<AiStudioDataFlowDetail>;
  /** 光标要去树上点某一行了：让树把那一行滚进可视区 */
  onSeek?: (key: string) => void;
  /** 演示模式：不碰生成接口，拿这套系统已有的东西按假节奏回放，调动画用 */
  demo?: Ref<SwarmDemoSpeed>;
}

type ArtifactKind = 'flow' | 'print' | 'report';

interface Job {
  /** kind:栏目 key:同一张表单下的第几个 —— 蓝图重排了下标也认得出是不是同一件 */
  id: string;
  kind: ArtifactKind;
  key: string;
  name: string;
  formName: string;
  /** 在蓝图那个数组里的下标，拉全量内容要用 */
  index: number;
}

const ARTIFACT_KINDS: ArtifactKind[] = ['flow', 'print', 'report'];
const ACT_OF_KIND: Record<ArtifactKind, SwarmAct> = { flow: 'flows', print: 'prints', report: 'reports' };
const ACT_LABELS: Record<SwarmAct, string> = {
  fields: '表单',
  flows: '审批流',
  prints: '打印模板',
  reports: '数据工厂',
};
/** 看板顶条和对话框进度条上写的「正在画什么」，两处同一句 */
export const SWARM_SCENE_TITLES: Record<SwarmScene, string> = {
  fields: '设计表单字段',
  flows: '画审批流',
  prints: '画打印模板',
  reports: '画数据工厂',
  wait: '等后面的内容',
};

/**
 * 进度条的一百格怎么分。
 *
 * 表单 62 格（和后端 `PipelineProgress::WEIGHTS` 的字段那一格一样），按画完几张走。
 * 表单画完以后分两种情况：
 * - 后端还在做审批流 / 打印 / 数据工厂，台上没东西可画（幕间）：跟着后端走 18 格
 *   （关联 6 + 产物 12），到 80；
 * - 后端做好了：从当时停的地方到 99，按审批流 / 打印 / 数据工厂画完几件走。
 * 后端比动画快的时候根本没有幕间，那 18 格就不单独走，全留给画 —— 不然表单一画完
 * 进度条会凭空跳一截，后面画一两分钟却只剩十几格可走。
 */
const SHARE = { fields: 62, relations: 6, making: 12 };

/** 后端几个阶段的先后；不认识的（目录确认等）都算在字段之前 */
const STAGE_RANK: Record<string, number> = { fields: 0, relations: 1, artifacts: 2, precheck: 3 };

/** 光标飞到树上再飞回来要多久；第 i 个 worker 多等 i × 120ms，免得齐步走 */
const SEEK_MS = 700;
const SEEK_STAGGER_MS = 120;
/** 打勾之后停多久再认领下一张 */
const DONE_HOLD_MS = 900;
const CLAIM_DELAY_MS = 300;
/** 失败的卡亮多久再让出来 */
const FAIL_HOLD_MS = 1800;
/** 后端说做好了但蓝图一直没拉回来：等这么久就不等了 */
const CONTENT_TIMEOUT_MS = 8000;
/** 打印模板那张纸换上来要一点时间，等它摆好再落笔 */
const SHEET_SETTLE_MS = 320;
/** 画着一份打印模板的时候，提前去取后面几份 */
const PRINT_PREFETCH = 2;
/** 打印模板、数据工厂的内容要另取；这么久没回来就不干等（网络偶尔会卡住一个请求） */
const LOAD_TIMEOUT_MS = 8000;

function isFormColumn(column: AiColumn): boolean {
  return column.node_type === 'form' || column.node_type === 'flow_form';
}

function isArtifactKind(kind: string): kind is ArtifactKind {
  return kind === 'flow' || kind === 'print' || kind === 'report';
}

function clamp(value: number, lo: number, hi: number): number {
  return Math.min(hi, Math.max(lo, value));
}

/** 欠得越多画得越快：返回各种停顿要乘的系数。再快也不跳，每一件都画 */
function tempoFor(backlog: number, tiers: [number, number]): number {
  if (backlog > tiers[1] * 3) return 0.3;
  if (backlog > tiers[1]) return 0.42;
  if (backlog > tiers[0]) return 0.65;
  return 1;
}

export function useSwarm(opts: UseSwarmOptions) {
  const reduced = prefersReducedMotion();

  /** 不做逐步动画：用户关了动效，或者这个标签页在后台（后台定时器一秒才走一下，逐步画会拖到天荒地老） */
  function instant(): boolean {
    return reduced || (typeof document !== 'undefined' && document.visibilityState === 'hidden');
  }

  /** 这一场演出开着（从流水线开跑，到欠的全画完） */
  const live = ref(false);
  const scene = ref<SwarmScene>('wait');
  /** 这一场已经上过台了：之后的幕间也留在看板上，不来回切真画布 */
  const staged = ref(false);

  const workers = reactive<SwarmWorker[]>([]);
  const print = ref<SwarmPrint | null>(null);

  /** 后端报过结果的表单：key → 成没成。自己记，不指望进度里的清单一直全（它只留最近 300 条） */
  const results = reactive(new Map<string, boolean>());
  /** 已经画过（或不必再画）的表单 */
  const playedForms = reactive(new Set<string>());
  /** 后端报过「做好了」的审批流 / 打印 / 数据工厂，按挂的表单记 */
  const announced = reactive<Record<ArtifactKind, Set<string>>>({
    flow: new Set(),
    print: new Set(),
    report: new Set(),
  });
  const announcedAt: Record<ArtifactKind, number> = { flow: 0, print: 0, report: 0 };
  const playedJobs = reactive(new Set<string>());

  /** 结果到了但当时没有 worker 闲着的表单，排队等画 */
  const replayQueue: string[] = [];
  const timers = new Map<number, number>();
  let sceneTimer: number | undefined;
  /** 正在画的那份打印模板还没收尾 */
  let printBusy = false;
  /** 提前去取的打印模板：画着这一份，后面两份已经在路上，换纸时不用干等 */
  const printLoads = new Map<string, Promise<TemplateData | null>>();
  /** 内容迟迟没取回来、先让到最后再画的打印模板 */
  const deferredPrints = new Set<string>();
  /** 每开一场加一：晚到的异步结果发现对不上就作废 */
  let generation = 0;

  /** 每秒跳一下，给卡片上的计时用 */
  const now = ref(Date.now());
  let clock: number | undefined;

  let activatedAt = 0;
  /** 开场时后端已经做完几张；之后多出来的才算进速度 */
  let resultsAtStart = 0;

  // ---------- 后端那一侧（演示模式下是个假后端） ----------

  const demoItems = ref<AiStudioProgressItem[]>([]);
  const demoRunning = ref(false);
  const demoStage = ref('fields');
  let demoTimer: number | undefined;

  const demoOn = computed(() => (opts.demo?.value ?? '') !== '');

  const feedItems = computed<AiStudioProgressItem[]>(() =>
    demoOn.value ? demoItems.value : opts.items.value ?? [],
  );
  const feedRunning = computed(() => (demoOn.value ? demoRunning.value : opts.running.value));
  const feedStage = computed(() => (demoOn.value ? demoStage.value : opts.stage.value));

  function stageRank(): number {
    return STAGE_RANK[feedStage.value] ?? -1;
  }

  /** 后端还可能再报表单 */
  const fieldsOpen = computed(() => feedRunning.value && stageRank() <= STAGE_RANK.fields);
  /** 后端还可能再报审批流 / 打印 / 数据工厂 */
  const artifactsOpen = computed(() => feedRunning.value && stageRank() <= STAGE_RANK.artifacts);

  /** 把后端报上来的记一笔 */
  function absorb() {
    feedItems.value.forEach((item) => {
      const kind = item.kind ?? 'form';
      if (kind === 'form') {
        if (results.get(item.key) !== item.ok) results.set(item.key, item.ok);
      } else if (isArtifactKind(kind) && !announced[kind].has(item.key)) {
        announced[kind].add(item.key);
        announcedAt[kind] = Date.now();
      }
    });
  }

  // ---------- 派生数据 ----------

  const formColumns = computed(() => opts.columns.value.filter(isFormColumn));

  function nameOf(key: string): string {
    return opts.columns.value.find((c) => c.key === key)?.name ?? key;
  }

  function hasContent(key: string): boolean {
    if (demoOn.value) return false;
    return Boolean(opts.forms.value?.[key]);
  }

  /** 后端报过的审批流 / 打印 / 数据工厂，对到蓝图里的哪一条 */
  const jobs = computed<Record<ArtifactKind, Job[]>>(() => {
    const sources: Record<ArtifactKind, Array<{ column_key: string; form_name: string; name?: string }>> = {
      flow: opts.flows.value ?? [],
      print: opts.prints.value ?? [],
      report: opts.reports.value ?? [],
    };
    const out: Record<ArtifactKind, Job[]> = { flow: [], print: [], report: [] };

    ARTIFACT_KINDS.forEach((kind) => {
      const seen = new Map<string, number>();
      sources[kind].forEach((entry, index) => {
        const key = entry.column_key;
        if (!announced[kind].has(key)) return;
        const nth = seen.get(key) ?? 0;
        seen.set(key, nth + 1);
        out[kind].push({
          id: `${kind}:${key}:${nth}`,
          kind,
          key,
          name: (kind === 'flow' ? '' : entry.name) || entry.form_name || nameOf(key),
          formName: entry.form_name || nameOf(key),
          index,
        });
      });
    });

    return out;
  });

  function assignedKeys(): Set<string> {
    const set = new Set<string>();
    for (const w of workers) {
      if (w.act === 'fields' && w.key && w.phase !== 'idle' && w.phase !== 'failed') set.add(w.key);
    }
    return set;
  }

  function assignedJobs(): Set<string> {
    const set = new Set<string>();
    for (const w of workers) {
      if (w.jobId && w.phase !== 'idle') set.add(w.jobId);
    }
    if (print.value && printBusy) set.add(print.value.id);
    return set;
  }

  function pendingJobs(kind: ArtifactKind): Job[] {
    const taken = assignedJobs();
    const list = jobs.value[kind].filter((job) => !playedJobs.has(job.id) && !taken.has(job.id));
    if (kind !== 'print' || !deferredPrints.size) return list;
    // 让过一回的排在最后
    return [
      ...list.filter((job) => !deferredPrints.has(job.id)),
      ...list.filter((job) => deferredPrints.has(job.id)),
    ];
  }

  /** 后端说做好了、蓝图里还没见到的：刚报完的那一小会儿会这样，等一下就有 */
  function unmaterialized(): boolean {
    const at = Date.now();
    return ARTIFACT_KINDS.some((kind) => {
      if (at - announcedAt[kind] > CONTENT_TIMEOUT_MS) return false;
      const present = new Set(jobs.value[kind].map((job) => job.key));
      return [...announced[kind]].some((key) => !present.has(key));
    });
  }

  /** 还没人领、也没结果的表单，按树的顺序 */
  function candidates(): string[] {
    if (!fieldsOpen.value) return [];
    const taken = assignedKeys();
    return formColumns.value
      .map((c) => c.key)
      .filter((key) => !results.has(key) && !taken.has(key) && !playedForms.has(key) && !hasContent(key));
  }

  /** 结果到了、还没画、也没人在画的表单（后端的完成顺序和认领顺序对不上，或者后端比动画快） */
  function unclaimedResults(): string[] {
    const taken = assignedKeys();
    return formColumns.value
      .map((c) => c.key)
      .filter(
        (key) =>
          results.has(key) && !playedForms.has(key) && !taken.has(key) && !replayQueue.includes(key),
      );
  }

  function fieldsPending(): boolean {
    return replayQueue.length > 0 || unclaimedResults().length > 0 || candidates().length > 0;
  }

  /**
   * 表单节目开几个 worker：按这一趟要做的表单数封顶 6 个。
   * 补生成（只重做两三张失败的）时就只开两三张卡，不摆一排「等待下一张」。
   */
  const workerCount = computed(() => {
    const pending = formColumns.value.filter((c) => !hasContent(c.key) || results.has(c.key)).length;
    return clamp(pending, 1, SWARM_MAX_WORKERS);
  });

  /** 这一趟要做的表单、画完了的表单 */
  const formTotal = computed(
    () => formColumns.value.filter((c) => results.has(c.key) || !hasContent(c.key)).length,
  );
  const formDrawn = computed(() => formColumns.value.filter((c) => playedForms.has(c.key)).length);
  /** 后端已经回来的表单数 */
  const generatedCount = computed(() => formColumns.value.filter((c) => results.has(c.key)).length);

  const queuedCount = computed(() => {
    const taken = assignedKeys();
    return formColumns.value.filter(
      (c) => !results.has(c.key) && !taken.has(c.key) && !playedForms.has(c.key) && !hasContent(c.key),
    ).length;
  });

  const acts = computed<SwarmActState[]>(() => {
    const count = (kind: ArtifactKind) => ({
      total: jobs.value[kind].length,
      done: jobs.value[kind].filter((job) => playedJobs.has(job.id)).length,
    });
    const rows: Array<{ act: SwarmAct; total: number; done: number }> = [
      { act: 'fields', total: formTotal.value, done: formDrawn.value },
      { act: 'flows', ...count('flow') },
      { act: 'prints', ...count('print') },
      { act: 'reports', ...count('report') },
    ];
    return rows.map((row) => {
      let state: SwarmActState['state'] = 'todo';
      if (scene.value === row.act) state = 'now';
      else if (row.total > 0 && row.done >= row.total) state = 'done';
      return { ...row, label: ACT_LABELS[row.act], state };
    });
  });

  /** 正在被哪个 worker 做：树上用它的颜色点一下 */
  const workingKeys = computed<Record<string, string>>(() => {
    const map: Record<string, string> = {};
    if (!live.value) return map;
    for (const w of workers) {
      if (w.key && (w.phase === 'seeking' || w.phase === 'thinking' || w.phase === 'drawing')) {
        if (!map[w.key]) map[w.key] = w.color;
      }
    }
    return map;
  });

  /** 这一场里画完了的表单：树上的勾跟着动画打，而不是跟着后端打 */
  const drawnKeys = computed(() =>
    formColumns.value
      .filter((c) => playedForms.has(c.key) && results.get(c.key) !== false)
      .map((c) => c.key),
  );

  /** 台上有东西可看；刚开场还没轮到任何节目时不占画布 */
  const hasWork = computed(() => live.value && (scene.value !== 'wait' || staged.value));

  /** 后端已经不跑了，动画还在补 */
  const backendDone = computed(() => !feedRunning.value);

  const etaText = computed(() => {
    // 依赖 now，让它每秒重算
    const at = now.value;
    if (!fieldsOpen.value) return '';
    const remaining = formTotal.value - generatedCount.value;
    const observed = generatedCount.value - resultsAtStart;
    if (remaining <= 0 || observed < 2 || !activatedAt) return '';
    const perSec = observed / Math.max(1, (at - activatedAt) / 1000);
    if (perSec <= 0) return '';
    const seconds = remaining / perSec;
    if (seconds < 60) return '不到 1 分钟';
    return `约 ${Math.ceil(seconds / 60)} 分钟`;
  });

  // ---------- 按「画到哪了」算的进度 ----------

  /** 后端「审批流 / 打印 / 数据工厂」那一格做了多少 */
  const makingPart = computed(() => {
    if (!artifactsOpen.value) return 1;
    if (stageRank() < STAGE_RANK.artifacts) return 0;
    return demoOn.value ? 0 : clamp(opts.making?.value ?? 0, 0, 1);
  });

  /** 审批流 / 打印 / 数据工厂画了多少。后端还没报的时候是 0；报完了一件都没有算画完 */
  const drawingPart = computed(() => {
    // 依赖 now：「刚报的还没拉回来」是按时间判的，得每秒重看
    const at = now.value;
    const rows = acts.value.filter((row) => row.act !== 'fields');
    const total = rows.reduce((n, row) => n + row.total, 0);
    if (total > 0) return rows.reduce((n, row) => n + row.done, 0) / total;
    return at > 0 && !artifactsOpen.value && !unmaterialized() ? 1 : 0;
  });

  /** 表单都画完了（这一趟没有要做的表单也算） */
  const formsDrawn = computed(
    () => !fieldsOpen.value && (formTotal.value === 0 || formDrawn.value >= formTotal.value),
  );

  /** 表单画完以后，后端「关联 + 产物」那 18 格做了多少格 */
  const madeShare = computed(() => {
    const relations = !feedRunning.value || stageRank() > STAGE_RANK.relations ? SHARE.relations : 0;
    return relations + SHARE.making * makingPart.value;
  });

  /** 幕间里陪着后端走过的格数。没等过（后端一直比动画快）就是 0 */
  const waitedShare = ref(0);

  /** 每调度一轮看一眼：现在是不是在幕间等后端 */
  function sampleWait() {
    if (scene.value !== 'wait' || !formsDrawn.value) return;
    if (madeShare.value > waitedShare.value) waitedShare.value = madeShare.value;
  }

  const rawPercent = computed(() => {
    let percent: number;

    if (formsDrawn.value) {
      const base = SHARE.fields + waitedShare.value;
      // 后端那一格还没做完时没东西可画，停在 base 上
      percent = base + (99 - base) * (makingPart.value >= 1 ? drawingPart.value : 0);
    } else {
      percent = formTotal.value > 0 ? (SHARE.fields * formDrawn.value) / formTotal.value : 0;
    }

    // 画的不会比做的还靠前
    const backend = demoOn.value ? undefined : opts.percent?.value;
    if (feedRunning.value && backend !== undefined) percent = Math.min(percent, backend);

    return clamp(Math.floor(percent), 0, 99);
  });

  /** 这一场里到过的最高点：分母变了（蓝图又刷回来几件）进度条也不往回退 */
  const peakPercent = ref(0);
  /** 刚画完的那一件 */
  const lastDrawn = ref('');

  watch(rawPercent, (value) => {
    if (live.value && value > peakPercent.value) peakPercent.value = value;
  });

  const progress = computed<SwarmProgress | null>(() => {
    if (!live.value) return null;

    const current = scene.value;
    const row = acts.value.find((item) => item.act === current);

    return {
      percent: Math.max(peakPercent.value, rawPercent.value),
      scene: current,
      label: row ? SWARM_SCENE_TITLES[current] : '',
      counter: row && row.total > 0 ? `${Math.min(row.done, row.total)}/${row.total}` : '',
      recent: lastDrawn.value,
      forms: drawnKeys.value.length,
    };
  });

  // ---------- 计时器 ----------

  function clearTimer(worker: SwarmWorker) {
    const id = timers.get(worker.index);
    if (id !== undefined) {
      window.clearTimeout(id);
      timers.delete(worker.index);
    }
  }

  function setTimer(worker: SwarmWorker, ms: number, fn: () => void) {
    clearTimer(worker);
    timers.set(
      worker.index,
      window.setTimeout(() => {
        timers.delete(worker.index);
        fn();
      }, ms),
    );
  }

  function setSceneTimer(ms: number, fn: () => void) {
    window.clearTimeout(sceneTimer);
    sceneTimer = window.setTimeout(() => {
      sceneTimer = undefined;
      fn();
    }, ms);
  }

  function clearAllTimers() {
    for (const id of timers.values()) window.clearTimeout(id);
    timers.clear();
    window.clearTimeout(sceneTimer);
    sceneTimer = undefined;
  }

  // ---------- worker ----------

  function blankWorker(index: number): SwarmWorker {
    return {
      index,
      color: SWARM_COLORS[index % SWARM_COLORS.length],
      phase: 'idle',
      act: 'fields',
      key: '',
      name: '',
      jobId: '',
      startedAt: 0,
      sketch: null,
      graph: null,
      drawn: 0,
      total: 0,
      failure: '',
      target: { kind: 'home' },
      hop: 0,
      clickAt: 0,
      pace: 0,
      tag: '',
    };
  }

  function retarget(worker: SwarmWorker, target: CursorTarget) {
    worker.target = target;
    worker.hop += 1;
  }

  function reset(worker: SwarmWorker) {
    clearTimer(worker);
    worker.phase = 'idle';
    worker.key = '';
    worker.name = '';
    worker.jobId = '';
    worker.startedAt = 0;
    worker.sketch = null;
    worker.graph = null;
    worker.drawn = 0;
    worker.total = 0;
    worker.failure = '';
    worker.pace = 0;
    worker.tag = '';
    retarget(worker, { kind: 'home' });
  }

  /** 手上这件活开工：共用的那几样先填好 */
  function assign(worker: SwarmWorker, work: { act: SwarmAct; key: string; name: string; jobId?: string }) {
    clearTimer(worker);
    worker.act = work.act;
    worker.key = work.key;
    worker.name = work.name;
    worker.jobId = work.jobId ?? '';
    worker.startedAt = Date.now();
    worker.sketch = null;
    worker.graph = null;
    worker.drawn = 0;
    worker.total = 0;
    worker.failure = '';
    worker.pace = 0;
    worker.tag = '';
  }

  /** 去树上点一下要多久 */
  function seekMs(worker: SwarmWorker, tempo: number): number {
    return instant() ? 0 : (SEEK_MS + worker.index * SEEK_STAGGER_MS) * tempo;
  }

  /** 画完：记账、打勾、停一下、让出来 */
  function complete(worker: SwarmWorker, tempo: number) {
    clearTimer(worker);
    if (worker.act === 'fields') playedForms.add(worker.key);
    else if (worker.jobId) playedJobs.add(worker.jobId);
    if (worker.name) lastDrawn.value = worker.name;
    worker.phase = 'done';
    worker.pace = 0;
    worker.tag = '';
    retarget(worker, { kind: 'check' });
    setTimer(worker, DONE_HOLD_MS * tempo, () => {
      reset(worker);
      setTimer(worker, CLAIM_DELAY_MS * tempo, tick);
    });
  }

  // ---------- 节目一：表单 ----------

  function fieldsTempo(): number {
    const tempo = tempoFor(replayQueue.length, [4, 12]);
    // 后端这一段已经收工了，剩下的都是欠的，别再慢慢画
    return fieldsOpen.value ? tempo : Math.min(tempo, 0.65);
  }

  /** 认领一张表单：光标去树上点一下，再回卡上等 */
  function claimForm(worker: SwarmWorker, key: string) {
    assign(worker, { act: 'fields', key, name: nameOf(key) });
    worker.phase = 'seeking';
    retarget(worker, { kind: 'tree', key });
    opts.onSeek?.(key);

    setTimer(worker, seekMs(worker, fieldsTempo()), () => {
      worker.clickAt = Date.now();
      worker.phase = 'thinking';
      retarget(worker, { kind: 'home' });
      // 结果早就在了（回放的那些）就直接画
      tick();
    });
  }

  function drawForm(worker: SwarmWorker) {
    const form = opts.forms.value?.[worker.key];
    if (!form) {
      // 结果先到、蓝图还没拉回来：等 view 刷新再来；等太久就算了
      if (!timers.has(worker.index)) {
        setTimer(worker, CONTENT_TIMEOUT_MS, () => complete(worker, fieldsTempo()));
      }
      return;
    }

    clearTimer(worker);
    const sketch = sketchOf(form.fieldSchema);
    const n = sketch.blocks.length;
    const tempo = fieldsTempo();
    worker.sketch = sketch;
    worker.phase = 'drawing';
    worker.drawn = 0;
    worker.total = n;

    if (instant() || n === 0) {
      worker.drawn = n;
      complete(worker, tempo);
      return;
    }

    const interval = Math.max(36, drawIntervalMs(n) * tempo);
    worker.pace = interval;
    const step = () => {
      if (worker.phase !== 'drawing') return;
      worker.drawn += 1;
      const block = sketch.blocks[worker.drawn - 1];
      if (block) {
        worker.tag = block.label;
        retarget(worker, { kind: 'block', blockId: block.id });
      }
      if (worker.drawn >= n) setTimer(worker, 320 * tempo, () => complete(worker, tempo));
      else setTimer(worker, interval, step);
    };
    setTimer(worker, interval, step);
  }

  function failForm(worker: SwarmWorker, message: string) {
    clearTimer(worker);
    playedForms.add(worker.key);
    worker.phase = 'failed';
    worker.failure = message || '这张表单没有生成成功';
    retarget(worker, { kind: 'check' });
    setTimer(worker, FAIL_HOLD_MS * fieldsTempo(), () => {
      reset(worker);
      tick();
    });
  }

  function tickFields() {
    // 1. 等结果的：到了就画；后端这一段已经收工还没等到的，不等了
    workers
      .filter((w) => w.act === 'fields' && w.key && w.phase === 'thinking')
      .forEach((w) => {
        const ok = results.get(w.key);
        if (ok === true) {
          drawForm(w);
        } else if (ok === false) {
          failForm(w, opts.failures.value?.[w.key] ?? (demoOn.value ? '（演示）这张没生成成功' : ''));
        } else if (!fieldsOpen.value) {
          reset(w);
        }
      });

    // 2. 结果到了但没人领的，排进回放队列
    replayQueue.push(...unclaimedResults());

    // 3. 闲着的：先消化回放队列，再认领还没开始的
    while (workers.length < workerCount.value) workers.push(blankWorker(workers.length));
    const pool = candidates();
    for (const w of workers.filter((x) => x.phase === 'idle')) {
      const next = replayQueue.shift() ?? pool.shift();
      if (!next) break;
      claimForm(w, next);
    }
  }

  // ---------- 节目二、四：审批流、数据工厂（一个 worker 一张卡） ----------

  function drawGraph(worker: SwarmWorker, graph: GraphSketch, tempo: number) {
    const n = graph.nodes.length;
    worker.graph = graph;
    worker.phase = 'drawing';
    worker.drawn = 0;
    worker.total = n;

    if (instant() || n === 0) {
      worker.drawn = n;
      complete(worker, tempo);
      return;
    }

    const interval = Math.max(60, clamp(2200 / n, 120, 260) * tempo);
    worker.pace = interval;
    const step = () => {
      if (worker.phase !== 'drawing') return;
      worker.drawn += 1;
      const node = graph.nodes[worker.drawn - 1];
      if (node) {
        worker.tag = node.title;
        retarget(worker, { kind: 'block', blockId: node.id });
      }
      if (worker.drawn >= n) setTimer(worker, 360 * tempo, () => complete(worker, tempo));
      else setTimer(worker, interval, step);
    };
    setTimer(worker, interval, step);
  }

  function claimJob(worker: SwarmWorker, job: Job, tempo: number) {
    const gen = generation;
    assign(worker, { act: ACT_OF_KIND[job.kind], key: job.key, name: job.name, jobId: job.id });
    worker.phase = 'seeking';
    retarget(worker, { kind: 'tree', key: job.key });
    opts.onSeek?.(job.key);

    let graph: GraphSketch | null = null;
    let arrived = false;
    let started = false;
    const go = () => {
      if (started || gen !== generation || worker.jobId !== job.id) return;
      if (!arrived || !graph) return;
      started = true;
      drawGraph(worker, graph, tempo);
    };

    // 数据工厂的整张图要另拉；拉不回来（或迟迟不回来）就按摘要画个大概，不让这张卡卡住
    const summary = job.kind === 'report' ? opts.reports.value?.[job.index] : undefined;

    if (job.kind === 'flow') {
      graph = flowGraphOf(opts.flows.value?.[job.index]?.flow?.nodes ?? []);
    } else {
      opts
        .loadReport(job.index)
        .then(
          (detail) => reportGraphOf(detail, summary),
          () => reportGraphOf(null, summary),
        )
        .then((drawn) => {
          if (started) return;
          graph = drawn;
          go();
        });
    }

    setTimer(worker, seekMs(worker, tempo), () => {
      worker.clickAt = Date.now();
      worker.phase = 'thinking';
      retarget(worker, { kind: 'home' });
      arrived = true;
      go();
      if (started) return;
      setTimer(worker, LOAD_TIMEOUT_MS, () => {
        if (started) return;
        graph = reportGraphOf(null, summary);
        go();
      });
    });
  }

  function tickJobs(kind: ArtifactKind) {
    const pool = pendingJobs(kind);
    const tempo = tempoFor(pool.length, [4, 12]);
    for (const w of workers.filter((x) => x.phase === 'idle')) {
      const job = pool.shift();
      if (!job) break;
      claimJob(w, job, tempo);
    }
  }

  // ---------- 节目三：打印模板（几个光标画同一份） ----------

  function endPrint(state: SwarmPrint) {
    playedJobs.add(state.id);
    if (state.phase === 'done') lastDrawn.value = state.name;
    printLoads.delete(state.id);
    deferredPrints.delete(state.id);
    printBusy = false;
    workers.forEach(reset);
    tick();
  }

  /** 把一份模板的格子分给几个 worker，一起落笔 */
  function paintPrint(state: SwarmPrint, cells: SheetCell[], tempo: number) {
    // 欠得多的时候一份只给一秒多；平常慢慢画，看得清谁在画哪一片
    const budget = 2800 * tempo;
    // 格子少就少派几个，免得六个光标抢三个格子
    const active = clamp(Math.ceil(cells.length / 2), 1, workers.length);
    const size = Math.ceil(cells.length / active);
    const step = clamp(budget / size, 40, 170);
    const still = instant();

    const settle = () => {
      if (workers.some((w) => w.phase === 'drawing' || w.phase === 'thinking' || w.phase === 'seeking')) return;
      state.phase = 'done';
      setSceneTimer(DONE_HOLD_MS * tempo, () => endPrint(state));
    };

    workers.forEach((worker, i) => {
      // 按阅读顺序切成连着的几段：每个 worker 管从上到下的一片
      const chunk = cells.slice(i * size, (i + 1) * size);
      if (!chunk.length) {
        reset(worker);
        return;
      }

      worker.total = chunk.length;
      worker.drawn = 0;
      worker.pace = step;

      const stroke = () => {
        worker.phase = 'drawing';
        const batch = still ? chunk : [chunk[worker.drawn]];
        batch.forEach((cell) => {
          state.painted[cell.key] = worker.color;
          state.paintedCount += 1;
          worker.drawn += 1;
        });
        const last = batch[batch.length - 1];
        worker.tag = last.text.length > 10 ? `${last.text.slice(0, 10)}…` : last.text;
        retarget(worker, { kind: 'cell', cellKey: last.key });

        if (worker.drawn >= chunk.length) {
          worker.phase = 'done';
          worker.tag = '';
          settle();
        } else {
          setTimer(worker, step, stroke);
        }
      };

      setTimer(worker, still ? 0 : Math.max(160, SHEET_SETTLE_MS * tempo) + i * 70 * tempo, stroke);
    });
  }

  /** 取一份模板的内容；取过（或正在取）的不再发第二遍，取不回来算空 */
  function loadPrintOnce(job: Job): Promise<TemplateData | null> {
    let load = printLoads.get(job.id);
    if (!load) {
      load = opts.loadPrint(job.index).then(
        (loaded) => loaded,
        () => null,
      );
      printLoads.set(job.id, load);
    }
    return load;
  }

  function runPrint(job: Job) {
    const gen = generation;
    const all = jobs.value.print;
    const tempo = tempoFor(pendingJobs('print').length, [3, 10]);

    printBusy = true;
    const state = reactive<SwarmPrint>({
      id: job.id,
      key: job.key,
      name: job.name,
      formName: job.formName,
      position: all.findIndex((j) => j.id === job.id) + 1,
      count: all.length,
      phase: 'opening',
      data: null,
      painted: {},
      cells: 0,
      paintedCount: 0,
    });
    print.value = state;

    while (workers.length < SWARM_MAX_WORKERS) workers.push(blankWorker(workers.length));
    workers.forEach((worker) => {
      assign(worker, { act: 'prints', key: job.key, name: job.name, jobId: job.id });
      worker.phase = 'thinking';
      retarget(worker, { kind: 'home' });
    });

    // 领头的那个去树上点一下，其余的在纸边上等
    const lead = workers[0];
    lead.phase = 'seeking';
    retarget(lead, { kind: 'tree', key: job.key });
    opts.onSeek?.(job.key);

    let data: TemplateData | null | undefined;
    let arrived = false;
    /** 这一回已经有了下文（开画、说没取回来、或者让到后面去了），晚到的事不再接着办 */
    let settled = false;
    const stale = () => settled || gen !== generation || print.value !== state;

    const fail = () => {
      settled = true;
      state.phase = 'failed';
      workers.forEach(reset);
      setSceneTimer(FAIL_HOLD_MS * tempo, () => endPrint(state));
    };

    const go = () => {
      if (stale() || !arrived || data === undefined) return;

      const cells = data ? paintableCells(buildSheetModel(data)) : [];
      if (!data || !cells.length) {
        // 这份没拉回来（或是空的）：说一声就过，不拦着后面的
        fail();
        return;
      }

      settled = true;
      state.data = data;
      state.cells = cells.length;
      state.phase = 'painting';
      paintPrint(state, cells, tempo);
    };

    // 内容迟迟不回来：头一回先让到最后（请求留着，轮到时多半已经回来了），再不来才说没取回来
    const giveUp = () => {
      if (stale()) return;
      if (deferredPrints.has(job.id)) {
        fail();
        return;
      }
      settled = true;
      deferredPrints.add(job.id);
      printBusy = false;
      workers.forEach(reset);
      tick();
    };

    loadPrintOnce(job).then((loaded) => {
      data = loaded;
      go();
    });
    setSceneTimer(LOAD_TIMEOUT_MS, giveUp);
    // 后面两份先取着
    pendingJobs('print')
      .filter((next) => next.id !== job.id)
      .slice(0, PRINT_PREFETCH)
      .forEach(loadPrintOnce);

    setTimer(lead, instant() ? 0 : SEEK_MS * tempo, () => {
      lead.clickAt = Date.now();
      lead.phase = 'thinking';
      retarget(lead, { kind: 'home' });
      arrived = true;
      go();
    });
  }

  function tickPrints() {
    if (printBusy) return;
    const job = pendingJobs('print')[0];
    if (job) runPrint(job);
  }

  // ---------- 调度 ----------

  function tickScene() {
    if (scene.value === 'fields') tickFields();
    else if (scene.value === 'flows') tickJobs('flow');
    else if (scene.value === 'reports') tickJobs('report');
    else if (scene.value === 'prints') tickPrints();
  }

  /** 接下来该演什么：前面的节目没画完，后面的不开 */
  function nextScene(): SwarmScene | 'end' {
    if (fieldsPending()) return 'fields';
    if (pendingJobs('flow').length) return 'flows';
    if (pendingJobs('print').length) return 'prints';
    if (pendingJobs('report').length) return 'reports';
    // 后端还会再报东西，或者刚报的还没拉回来：幕间
    if (fieldsOpen.value || artifactsOpen.value || unmaterialized()) return 'wait';
    return 'end';
  }

  function enter(next: SwarmScene) {
    clearAllTimers();
    scene.value = next;
    print.value = null;
    printBusy = false;
    workers.splice(0, workers.length);

    if (next === 'wait') return;
    staged.value = true;

    let count = SWARM_MAX_WORKERS;
    if (next === 'fields') count = workerCount.value;
    else if (next === 'flows') count = clamp(pendingJobs('flow').length, 1, SWARM_MAX_WORKERS);
    else if (next === 'reports') count = clamp(pendingJobs('report').length, 1, SWARM_MAX_WORKERS);
    for (let i = 0; i < count; i += 1) workers.push(blankWorker(i));

    tickScene();
  }

  function stopDemo() {
    if (demoTimer !== undefined) {
      window.clearInterval(demoTimer);
      demoTimer = undefined;
    }
    demoRunning.value = false;
  }

  /** 收场。卡片留着不清 —— 看板要带着最后的样子收拢，下次开场再重建 */
  function finish() {
    if (!live.value) return;
    live.value = false;
    generation += 1;
    clearAllTimers();
    printBusy = false;
    printLoads.clear();
    deferredPrints.clear();
    if (clock !== undefined) {
      window.clearInterval(clock);
      clock = undefined;
    }
    stopDemo();
  }

  /**
   * 调度一轮。幂等，随便调：后端报了新东西、蓝图刷新了、某个 worker 画完了、
   * 每秒的时钟，都来这里走一趟。
   */
  function tick() {
    if (!live.value) return;

    sampleWait();
    tickScene();
    if (printBusy || workers.some((w) => w.phase !== 'idle')) return;

    const next = nextScene();
    if (next === 'end') finish();
    else if (next !== scene.value) enter(next);
  }

  // ---------- 演示模式的假后端 ----------

  /**
   * 按自己的节奏报结果，不看动画画到哪了 —— 真后端就是这样。fast 档故意比动画
   * 快得多，用来看「后端先做完，动画接着把欠的画完」。
   */
  function startDemo() {
    stopDemo();
    const fast = opts.demo?.value === 'fast';
    const [lo, hi] = fast ? [250, 900] : [5000, 16000];
    const gap = fast ? 900 : 2500;
    const queue = formColumns.value.map((c) => c.key);
    const flight = new Map<string, number>();
    let phaseAt = 0;

    demoItems.value = [];
    demoStage.value = 'fields';
    demoRunning.value = true;

    const announce = (): AiStudioProgressItem[] => {
      const groups: Array<[ArtifactKind, Array<{ column_key: string; form_name: string; name?: string }>]> = [
        ['flow', opts.flows.value ?? []],
        ['print', opts.prints.value ?? []],
        ['report', opts.reports.value ?? []],
      ];
      return groups.flatMap(([kind, list]) =>
        list.map((entry) => ({
          stage: 'artifacts',
          key: entry.column_key,
          name: entry.name || entry.form_name,
          ok: true,
          kind,
        })),
      );
    };

    demoTimer = window.setInterval(() => {
      const at = Date.now();

      if (demoStage.value === 'fields') {
        const out: AiStudioProgressItem[] = [];
        for (const [key, due] of [...flight]) {
          if (due <= at) {
            flight.delete(key);
            out.push({ stage: 'fields', key, name: nameOf(key), ok: Math.random() > 0.05, kind: 'form' });
          }
        }
        while (flight.size < SWARM_MAX_WORKERS && queue.length) {
          flight.set(queue.shift() as string, at + lo + Math.random() * (hi - lo));
        }
        if (out.length) demoItems.value = [...demoItems.value, ...out];
        if (!flight.size && !queue.length) {
          demoStage.value = 'relations';
          phaseAt = at;
        }
        return;
      }

      if (at - phaseAt < gap) return;
      phaseAt = at;

      if (demoStage.value === 'relations') {
        demoStage.value = 'artifacts';
      } else if (demoStage.value === 'artifacts') {
        demoItems.value = [...demoItems.value, ...announce()];
        demoStage.value = 'precheck';
      } else {
        stopDemo();
      }
    }, 200);
  }

  // ---------- 开场 ----------

  function start() {
    clearAllTimers();
    if (clock !== undefined) window.clearInterval(clock);
    generation += 1;

    results.clear();
    playedForms.clear();
    playedJobs.clear();
    ARTIFACT_KINDS.forEach((kind) => {
      announced[kind].clear();
      announcedAt[kind] = 0;
    });
    replayQueue.length = 0;
    printLoads.clear();
    deferredPrints.clear();
    peakPercent.value = 0;
    waitedShare.value = 0;
    lastDrawn.value = '';
    workers.splice(0, workers.length);
    print.value = null;
    printBusy = false;
    staged.value = false;
    scene.value = 'wait';

    if (demoOn.value) startDemo();

    // 刷新回来：开场前就做好了的不再重画，直接算过
    absorb();
    for (const key of results.keys()) playedForms.add(key);
    ARTIFACT_KINDS.forEach((kind) => jobs.value[kind].forEach((job) => playedJobs.add(job.id)));
    resultsAtStart = generatedCount.value;
    activatedAt = Date.now();

    live.value = true;
    clock = window.setInterval(() => {
      now.value = Date.now();
      tick();
    }, 1000);

    tick();
  }

  /** 流水线开跑（或带着演示参数进来）就开场；之后后端停不停都不关，画完才收 */
  const armed = computed(
    () => opts.columns.value.length > 0 && (demoOn.value || opts.running.value),
  );

  watch(
    armed,
    (on, was) => {
      if (on && !was) start();
    },
    { immediate: true },
  );

  // 后端报了新东西、蓝图刷新了、阶段变了：记账，调度一轮
  watch(
    () =>
      [
        feedItems.value,
        feedRunning.value,
        feedStage.value,
        opts.forms.value,
        opts.failures.value,
        opts.columns.value,
        opts.flows.value,
        opts.prints.value,
        opts.reports.value,
      ] as const,
    () => {
      if (!live.value) return;
      absorb();
      tick();
    },
  );

  onBeforeUnmount(finish);

  return {
    live,
    scene,
    stage: feedStage,
    workers,
    print,
    acts,
    workingKeys,
    drawnKeys,
    hasWork,
    backendDone,
    progress,
    generatedCount,
    queuedCount,
    etaText,
    now,
    reduced,
    /** 不看了：剩下的不画，直接收场 */
    skip: finish,
  };
}
