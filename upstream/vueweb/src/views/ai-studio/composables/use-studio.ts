import { computed, getCurrentInstance, getCurrentScope, onScopeDispose, provide, reactive, ref, shallowRef, watch } from 'vue';
import { ElMessage, ElNotification } from 'element-plus';
import { resolveAiError } from '@/service/api/ai-generator';
import { fetchAiAclMe } from '@/service/api/ai-system';
import { handleQuotaError, resolveQuotaError } from '@/service/api/ai-quota';
import {
  type AiAttachment,
  type AiResearchNote,
  type AiSessionContext,
  contextErrorMessage,
  deleteAttachment,
  fetchPastedText,
  fetchSessionContext,
  retryAttachment as retryAttachmentApi,
  uploadAttachment,
  uploadPastedText,
} from '@/service/api/ai-context';
import {
  type AiPendingAction,
  confirmPendingAction,
  fetchAction,
  fetchActions,
  rejectPendingAction,
} from '@/service/api/ai-actions';
import type {
  AiOutlineSize,
  AiStudioCaps,
  AiStudioChatOutcome,
  AiStudioChatResult,
  AiStudioChatStart,
  AiStudioEditMode,
  AiStudioEditModeValue,
  AiStudioMessage,
  AiStudioPipelineProgress,
  AiStudioPlanImpactResult,
  AiStudioPlanPreview,
  AiStudioProposal,
  AiStudioSelection,
  AiStudioSession,
  AiStudioSyncRun,
  AiStudioSyncState,
  AiStudioTurn,
  AiStudioTurnStart,
  AiStudioView,
} from '@/service/api/ai-studio';
import { useTurn } from './use-turn';
import type { TurnItem } from './use-turn';
import {
  acceptStudioProposal,
  adoptStudioRecommended,
  answerStudioClarify,
  answerStudioProposal,
  autofixStudioPipeline,
  chatStudio,
  chooseStudioExpert,
  confirmStudioStage,
  fetchStudioCaps,
  fetchStudioMessages,
  fetchStudioPendingProposal,
  fetchStudioPipelineStatus,
  fetchStudioPublishStatus,
  fetchStudioVersions,
  fetchStudioView,
  fillStudioMissing,
  generateStudioClarify,
  generateStudioOutline,
  isTurnStart,
  publishStudio,
  rejectStudioProposal,
  renameStudioSession,
  revertStudio,
  acceptExtSuggest,
  dismissExtSuggest,
  dismissStudioReview,
  fixStudioReview,
  restoreStudioReview,
  skipStudioBroken,
  seedStudioDemoData,
  clearStudioDemoData,
  fetchStudioDemoSummary,
  aiErrorCode,
  type AiStudioDemoSummary,
  startStudioPipeline,
  stopStudioPipeline,
  streamStudioPipeline,
  syncStudio,
  fetchStudioPlanImpact,
  fetchStudioPlanPreview,
  refineStudioProposal,
  resolveStudioPlanItem,
  setStudioEditMode,
} from '@/service/api/ai-studio';
import { broadcastSystemAppChanged } from '@/utils/system-app-channel';
import {
  checkFiles,
  loadUnsent,
  newClientId,
  pasteFilename,
  saveUnsent,
} from '../modules/chat/composer-rules';
import { actionState } from '../modules/chat/action-view';
import type { LocalSend } from '../modules/chat/thread';
import {
  acceptOutcome,
  editModeOf,
  mergeImpact,
  planSummaryOf,
  previewGate,
  summaryGate,
} from '../modules/plan-preview/plan-model';
import { STUDIO_AGENTS } from '../modules/swarm/swarm-seat';

/** 改动被拒 SYNC_INCOMPLETE 时的白话（和后端文案一致） */
const SYNC_INCOMPLETE_TEXT = '上次同步没完成，系统里有一部分改了、一部分没改。先点「继续同步」，再接着改。';

/** 回合跑完了但没成：原因已经写在对话里，不再弹红条 */
class TurnFailed extends Error {}

/** 正在上传 / 没传上去的本地文件 */
export interface StudioUpload {
  key: string;
  name: string;
  size: number;
  state: 'uploading' | 'failed';
  error: string;
  /** 粘贴的长文字：失败了还能放回输入框 */
  text?: string;
  file?: File;
}

export interface StudioSendInput {
  text: string;
  attachmentIds?: number[];
  model?: string;
  deepThink?: boolean;
}

const DEFAULT_EXT = ['png', 'jpg', 'jpeg', 'webp', 'pdf', 'docx', 'xlsx', 'pptx', 'txt', 'md'];

/** 能力接口没回来之前按最保守的算：小工具不提，附件等 context 接口说了算 */
const FALLBACK_CAPS: AiStudioCaps = {
  models: [{ key: 'auto', label: '自动', hint: '', deep_think: true }],
  prefs: { model: 'auto', deep_think: true },
  ai_tools: { available: false, can_create: false, reason: null },
  data: { available: false, reason: null },
  rules: { can_manage: false },
  memory: { can_manage: false },
  attachments: { enabled: true, max_file_mb: 10, max_per_message: 10, ext: DEFAULT_EXT },
};

/** 工作台当下在干什么。用它驱动界面，而不是让每个按钮各自判断一堆 phase */
export type StudioActivity =
  | 'idle'
  | 'loading'
  | 'clarifying'
  | 'outlining'
  | 'running'
  | 'modifying'
  | 'thinking'
  | 'applying'
  | 'publishing'
  | 'syncing'
  | 'routing'
  | 'filling';

const ACTIVITY_LABELS: Record<StudioActivity, string> = {
  idle: '',
  loading: '正在载入',
  clarifying: '正在理解需求',
  outlining: '正在规划目录',
  running: '正在生成',
  modifying: '正在修改',
  // 发出去之前不知道 AI 会直接改还是先出方案，所以这里不说「修改」
  thinking: '正在理解你的要求',
  applying: '正在按方案执行',
  publishing: '正在发布到系统',
  syncing: '正在同步改动',
  routing: '正在换专家',
  filling: '专家正在补齐',
};

/** 一个回合在跑时界面算哪种忙 */
const TURN_ACTIVITY: Record<string, StudioActivity> = {
  clarify: 'clarifying',
  review: 'clarifying',
  outline: 'outlining',
  chat: 'thinking',
  proposal: 'thinking',
  pipeline: 'running',
};

/** 流水线各阶段在进度条上的说法，比后端的阶段名更接近用户视角 */
const STAGE_PROGRESS: Record<string, string> = {
  fields: '正在设计表单字段',
  relations: '正在打通表单之间的关联',
  artifacts: '正在配置流转与打印模板',
  precheck: '正在自检',
  import: '准备就绪',
  done: '已完成',
};

/**
 * 工作台的全部状态与动作。
 *
 * 集中在一个 composable 里，是因为这一页所有交互最终都收敛到同一件事上：
 * 「拿到一份新蓝图，重画画布」。分散到各个组件里，每个组件都要自己记一遍
 * busy、自己刷新一次视图，很快就会出现画布和对话不同步的情况。
 */
export function useStudio(sessionId: number) {
  const view = shallowRef<AiStudioView | null>(null);
  const messages = ref<AiStudioMessage[]>([]);
  /** 桌上那份待用户决定的方案。没有就是 null */
  const proposal = ref<AiStudioProposal | null>(null);
  /** 后台流水线的进度，给等待页画阶段列表 */
  const pipelineProgress = ref<AiStudioPipelineProgress | null>(null);
  const activity = ref<StudioActivity>('idle');
  /** 流水线跑到哪一步了，给进度条用 */
  const progressText = ref('');
  const loadError = ref('');

  /**
   * 最近一次同步没能落地的部分，给「变更预览」弹窗用。
   *
   * 只在出错时才填：顺利的同步走一条不打断人的通知。只留最近一次 —— 用户关心
   * 的是「我刚才那句话落地了没有」，更早的改动在版本历史里查更合适。
   */
  const lastSync = ref<{ changes: string[]; errors: string[] } | null>(null);

  /**
   * 用户按了「停止生成」。
   *
   * 停的办法是 abort 掉那个 SSE 请求 —— 服务端在下一段开始前发现连接断了就
   * 收手。这个 ref 只是为了让退回轮询的那条路也能停。
   */
  const stopping = ref(false);
  let pipelineAbort: AbortController | null = null;

  /** 用户在画布上点中的东西 */
  const selection = reactive<{
    kind: AiStudioSelection['kind'] | null;
    formKey: string;
    /** 只有 kind='data_flow' 会用到：数据流不挂在某一张表单上，按版式 code 定位 */
    flowCode: string;
    ids: string[];
  }>({ kind: null, formKey: '', flowCode: '', ids: [] });

  const session = computed<AiStudioSession | null>(() => view.value?.session ?? null);
  const busy = computed(() => activity.value !== 'idle');

  /**
   * AI 额度不足（409 AI_QUOTA_EXCEEDED / 403 AI_NOT_IN_PLAN）时的提示文案；非空时工作台显示
   * 「去套餐中心 / 再试一次」卡片，并把原需求摆出来（E05 P2-1：别卡在「生成中」）。
   */
  const quotaBlocked = ref('');

  /** 额度错误：弹统一的「去套餐中心」对话框并记下；不是额度错误返回 false */
  function onQuotaError(error: unknown): boolean {
    const body = resolveQuotaError(error);
    if (!body) return false;
    quotaBlocked.value = body.message || (body.code === 'AI_NOT_IN_PLAN' ? '当前套餐不包含 AI 能力' : '本月 AI 额度已用完');
    handleQuotaError(error);
    return true;
  }

  /**
   * 最近一次「某一项完成」，给画布做揭示动画和自动跳转用。
   * 用 ref 而不是事件：刷新页面重放时也会走到这里，画布只认最新的那一项。
   */
  const lastItem = ref<TurnItem | null>(null);

  /**
   * 当前回合的直播状态（状态行 / 深度思考 / 逐字 JSON）。
   *
   * 卡片事件（问题卡 / 目录卡）到了就刷一次视图，不等整个回合结束 —— 目录出来之后
   * 模型还要说一句收尾的话，那几秒里用户已经可以看目录了。但都要等思考放完：
   * 思考没看到就先看到问题，是用户最不能接受的。
   */
  const turnState = useTurn(sessionId, {
    onCard: (kind, payload) => {
      if (kind === 'action') {
        void loadAction(Number(payload.action_id));
        return;
      }
      scheduleRefresh();
    },
    onItem: (item) => {
      lastItem.value = item;
      // 每完成一项就把蓝图拉一次：用户看着表单一张张长出来
      scheduleRefresh();
    },
    onProgress: (payload) => {
      if (payload && Array.isArray(payload.stages)) {
        applyProgress(payload as AiStudioPipelineProgress);
      }
    },
  });
  const { turn } = turnState;

  /** 回合跑着的时候用它最新的那条状态行当标题，比固定文案贴近正在发生的事 */
  const activityLabel = computed(() => {
    if (turn.status === 'running') {
      const running = [...turn.statusLines].reverse().find((l) => l.state === 'running');
      if (running) return running.text;
      if (turn.label) return turn.label;
    }
    return ACTIVITY_LABELS[activity.value];
  });

  const phase = computed(() => session.value?.phase ?? 'drafting');
  const published = computed(() => (session.value?.target_system_app_id ?? 0) > 0);
  /** 用户自己按停的：不是哪里坏了，后面还有没做的，给一个接着做的按钮，也别去自动修 */
  const stopped = computed(
    () =>
      session.value?.progress?.status === 'aborted' &&
      ['needs_fix', 'published'].includes(phase.value) &&
      !['import', 'done'].includes(session.value.stage),
  );
  const hasUnpublishedChanges = computed(() => session.value?.has_unpublished_changes === true);

  /** 系统已发布但还差几张报表。有值时界面上会多一个「补齐报表」的入口 */
  const publishGap = computed(() => session.value?.publish_gap ?? null);

  /** 能不能下达修改指令：后端已经算过一遍，前端别再算第二套规则 */
  const canModify = computed(() => session.value?.can_modify === true && !busy.value);

  const expert = computed(() => session.value?.expert ?? null);

  /** 目录确认之后就换不了专家了：字段基线、审批骨架、完整度规则全长在当前模块上 */
  const canSwitchExpert = computed(
    () => !busy.value && (session.value?.stage === 'intent' || session.value?.stage === 'clarify'),
  );

  const completeness = computed(() => session.value?.completeness ?? null);
  const missingItems = computed(() => completeness.value?.missing ?? []);

  /**
   * 失败时把错误弹出来并把 activity 复位。
   *
   * 每个动作都要这三行，漏掉一次的后果是界面永远卡在「正在生成」，
   * 用户只能刷新页面，所以统一包起来。
   */
  async function guard<T>(next: StudioActivity, fallback: string, work: () => Promise<T>) {
    if (busy.value) return null;

    activity.value = next;
    try {
      const out = await work();
      quotaBlocked.value = '';
      return out;
    } catch (error) {
      if (onSyncIncomplete(error)) {
        // 上次同步没完成，改动被后端拒了：原因已经说了，红条也挂上了
      } else if (!onQuotaError(error) && !(error instanceof TurnFailed)) {
        ElMessage.error(resolveAiError(error, fallback));
      }
      return null;
    } finally {
      activity.value = 'idle';
      progressText.value = '';
    }
  }

  async function refresh() {
    view.value = await fetchStudioView(sessionId);
    // 会话上带着后台进度；没在订阅时也把它画出来（刷新页面那一刻）
    if (view.value?.session?.progress) pipelineProgress.value = view.value.session.progress;
  }

  /**
   * 合并短时间内的多次刷新。
   *
   * 几十张表单并发生成，完成事件可能几百毫秒内来好几个；每个都拉一次整份视图
   * 既浪费也会让画布抖。攒 600ms 拉一次；正在拉的时候来了新的，拉完再补一次。
   */
  let refreshTimer: number | undefined;
  let refreshing = false;
  let refreshAgain = false;

  function scheduleRefresh() {
    if (refreshTimer !== undefined) return;

    refreshTimer = window.setTimeout(async () => {
      refreshTimer = undefined;

      if (refreshing) {
        refreshAgain = true;
        return;
      }

      refreshing = true;
      try {
        await refresh();
      } catch {
        // 下一次事件会再拉
      } finally {
        refreshing = false;
        if (refreshAgain) {
          refreshAgain = false;
          scheduleRefresh();
        }
      }
    }, 600);
  }

  async function refreshMessages() {
    messages.value = await fetchStudioMessages(sessionId);
    dropEchoed();
  }

  function lastMessageId(): number {
    return messages.value.reduce((max, m) => Math.max(max, m.id), 0);
  }

  async function refreshProposal() {
    proposal.value = await fetchStudioPendingProposal(sessionId);
  }

  async function reloadAll() {
    // 确认卡也一起拿：中途断线漏掉了那条通知，光有一句「请确认」却没有按钮可点
    await Promise.all([refresh(), refreshMessages(), refreshProposal(), loadActions()]);
  }

  // ---------- 回合 ----------

  /**
   * 跟着一个回合跑到头，然后把结果刷出来。
   *
   * 回合失败就抛出去，让 guard 弹红条。接口回 202 但 `turn` 是空的（旧服务端 /
   * sync 模式）就当同步调用处理，直接刷新。
   */
  async function followTurn(
    next: AiStudioTurn | null | undefined,
    baselineId: number | null = null,
  ): Promise<{ turn: AiStudioTurn | null; result: Record<string, any> | null }> {
    if (!next || next.status !== 'running') {
      await reloadAll();
      return { turn: next ?? null, result: null };
    }

    const final = await turnState.follow(next, baselineId);
    const failed = final?.status === 'failed' || (final === null && turn.status === 'failed');
    const reason = final?.message || turn.message || '生成失败';
    // done 事件的载荷在 reset 之前先拿走
    const result = turn.result;

    // 思考没放完之前，问题卡 / 目录 / 回答都不摆出来
    await turnState.settled();

    await reloadAll();
    // 落库的状态行 / 深度思考已经随消息列表回来了，直播区同一帧退场，不会闪两份
    turnState.reset(null);

    if (failed) throw new TurnFailed(reason);

    return { turn: final, result };
  }

  /** 开了回合的接口（202）统一这么收 */
  async function runTurn<T extends AiStudioTurnStart>(
    next: StudioActivity,
    fallback: string,
    start: () => Promise<T>,
  ) {
    return guard(next, fallback, async () => {
      const baselineId = lastMessageId();
      const accepted = await start();
      // started=false：后台早就有一个回合在跑，那些消息不是这次开始之后才有的
      await followTurn(accepted.turn, accepted.started ? baselineId : null);
      return accepted;
    });
  }

  /** 刷新页面回来时，后台回合还在跑就接着看 */
  async function resumeTurn(current: AiStudioSession) {
    const running = current.turn;
    if (!running || running.status !== 'running' || !running.alive) return false;

    await guard(TURN_ACTIVITY[running.kind] ?? 'modifying', '载入工作台失败', async () => {
      await followTurn(running);
      return true;
    });

    return true;
  }

  // ---------- 初次进入 ----------

  let booted = false;

  /**
   * 进入工作台。
   *
   * 新建完就跳过来的会话还停在 intent 阶段，什么都没有，这时候直接把第一轮
   * 需求拆解跑掉 —— 用户已经在弹窗里把需求说清楚了，再让他点一次「开始生成」
   * 是多余的一步。刷新页面重进时不会重复跑，因为那时已经有蓝图了。
   */
  async function bootstrap() {
    const again = booted;
    booted = true;
    activity.value = 'loading';
    void loadCaps();
    void reloadContext();
    void loadSyncState();
    try {
      await reloadAll();
      loadError.value = '';
    } catch (error) {
      loadError.value = resolveAiError(error, '载入工作台失败');
      activity.value = 'idle';
      return;
    }
    activity.value = 'idle';

    const current = session.value;
    if (!current) return;

    // 空白会话等用户先开口；首句已经发出去的，接着看后面那段回合
    if (current.stage === 'intent' && !current.turn) {
      if (!current.is_blank && current.intent_text.trim()) await runClarify();
      return;
    }

    // 充值回来点「再试一次」：上一轮停在半路的接着做
    if (again && current.turn?.status === 'failed') {
      await retryLastTurn();
      return;
    }

    // 刷新页面时接上没跑完的流水线：后台还在跑就只是订阅，不会再起一条；
    // 后台已经失联的话服务端在读接口里就把会话放出来了，这里看到的不会是 alive。
    // 不能只看 phase：目录刚确认、字段还在生成的那几分钟里相位可能还是 outlined，
    // 以 progress.alive / 流水线回合为准
    const pipelineTurn = current.turn?.kind === 'pipeline' && current.turn.status === 'running' && current.turn.alive;

    if (pipelineTurn || current.progress?.alive || current.phase === 'generating') {
      await runPipeline();
      return;
    }

    // 其他后台回合（理解需求 / 复核 / 规划目录 / 对话）还在跑：从头回放接着看
    if (await resumeTurn(current)) {
      // 回合跑完可能把会话带到了下一步（例如方案执行完接着重跑字段）
      const after = session.value;
      const pipelineNext = after?.turn?.kind === 'pipeline' && after.turn.status === 'running' && after.turn.alive;
      if (after && (pipelineNext || after.progress?.alive || after.phase === 'generating')) await runPipeline();
      return;
    }

    // 不是流水线，但会话在忙（一句修改指令 / 按方案执行还在服务端跑）：
    // 刷新回来别装作没事，等它跑完再把结果摆出来
    if (current.is_busy) {
      await waitUntilIdle();
      return;
    }

    // 发布 / 同步在网关队列里跑，刷新页面回来时接着等它跑完
    await resumePendingRun();
  }

  /**
   * 等一个同步执行的动作（修改 / 按方案执行 / 补齐）在服务端跑完。
   *
   * 这类动作是一次 HTTP 请求跑到底的，刷新页面只是浏览器这头断了，服务端照跑。
   * 这里每两秒读一次会话，status 不再是 generating 就把消息和画布刷出来。
   */
  async function waitUntilIdle() {
    const stage = session.value?.stage;
    const label: StudioActivity = stage === 'clarify' || stage === 'intent'
      ? 'clarifying'
      : stage === 'outline'
        ? 'outlining'
        : 'modifying';

    await guard(label, '载入工作台失败', async () => {
      const deadline = Date.now() + 10 * 60 * 1000;

      while (Date.now() < deadline) {
        // eslint-disable-next-line no-await-in-loop -- 就是在等服务端
        await new Promise((resolve) => {
          setTimeout(resolve, 2000);
        });

        // eslint-disable-next-line no-await-in-loop
        await refresh();

        const now = session.value;
        if (!now?.is_busy) break;

        // 等的过程中后台起了流水线（例如方案执行完接着重跑字段），换成订阅它
        if (now.progress?.alive) {
          activity.value = 'idle';
          await runPipeline();
          return true;
        }
      }

      await reloadAll();
      return true;
    });
  }

  async function resumePendingRun() {
    let status: Awaited<ReturnType<typeof fetchStudioPublishStatus>> | null = null;

    try {
      status = await fetchStudioPublishStatus(sessionId);
    } catch {
      return;
    }

    const run = status?.run;

    if (run && !run.finished) {
      const isSync = run.kind === 'sync';
      await guard(isSync ? 'syncing' : 'publishing', isSync ? '同步失败' : '发布失败', async () => {
        await waitForRun(run.id, isSync ? '正在同步' : '正在发布');
        await reloadAll();
        return true;
      });

      announce();
    }

    // 演示数据那一趟是另一条记录：刷新回来时若还在跑，也接着等
    const demo = (await fetchStudioPublishStatus(sessionId, 'demo').catch(() => null))?.run ?? null;

    if (demo && !demo.finished) {
      const result = await guard('publishing', '生成演示数据失败', async () => ({
        demo: await waitForDemoRun(demo.id - 1),
      }));

      if (result) reportDemoRun(result.demo);
    }
  }

  // ---------- 专家 ----------

  /**
   * 换一位专家，并立刻重新追问一轮。
   *
   * 不重新追问是没意义的：换专家的全部价值就在于换一套问题库和模块蓝本，
   * 留着上一位专家问出来的答案，等于换了招牌没换人。
   */
  async function chooseExpert(expertId: number | null) {
    const ok = await guard('routing', '换专家失败', async () => {
      await chooseStudioExpert(sessionId, expertId);
      await refresh();
      return true;
    });

    if (ok) await runClarify();
  }

  // ---------- 第一道确认：需求 ----------

  async function runClarify(supplement?: string) {
    const result = await runTurn('clarifying', '理解需求失败', () =>
      generateStudioClarify(sessionId, supplement),
    );

    return result !== null;
  }

  /**
   * 确认需求。
   *
   * 服务端先复核一遍答案：需求明确就在同一个回合里接着规划目录；还有不清楚的
   * 地方就出一张追问卡，用户答完再点一次确认。两种结果都在回合的事件流里直播，
   * 这里只管跟到头 —— 回合跑完以后要么目录卡出来了，要么追问卡出来了。
   *
   * 老服务端（没有回合）回的是 200 且没有 turn：那就按旧流程手动去规划目录。
   */
  async function confirmClarify(input: {
    selected_module_keys: string[];
    answers: Record<string, string[]>;
  }) {
    const accepted = await runTurn('clarifying', '确认需求失败', () =>
      answerStudioClarify(sessionId, { ...input, confirm: true }),
    );

    if (!accepted) return;

    if (!accepted.turn && session.value?.stage === 'outline' && !view.value?.columns.length) {
      await runOutline();
    }
  }

  /**
   * 全部采用专家的推荐答案。
   *
   * `confirm` 为真时顺带确认需求并直接去复核、规划目录 —— 用户点「就按你说的办」
   * 的意思显然不是「填好答案再让我看一眼」。
   */
  async function adoptRecommended(confirm: boolean) {
    const accepted = await runTurn('clarifying', '采用推荐答案失败', () =>
      adoptStudioRecommended(sessionId, confirm),
    );

    if (!accepted || !confirm) return;

    if (!accepted.turn && session.value?.stage === 'outline' && !view.value?.columns.length) {
      await runOutline();
    }
  }

  /** 再让专家追问一轮。轮数上限由后端把关，到顶了 can_ask_again 就是 false */
  async function askAgain(supplement?: string) {
    await runClarify(supplement);
  }

  // ---------- 第二道确认：目录 ----------

  async function runOutline() {
    await runTurn('outlining', '规划目录失败', () => generateStudioOutline(sessionId));
  }

  /** 目录确认卡上换规模档（精简 / 标准 / 完整）：按这一档重新规划目录 */
  async function replanOutline(size: AiOutlineSize) {
    await runTurn('outlining', '重新规划目录失败', () => generateStudioOutline(sessionId, size));
  }

  /**
   * 确认目录，之后整条流水线自己跑完。
   *
   * 这是用户在工作台里的最后一次「确认」，后面的字段、关联、审批流、打印、
   * 自检都不再打断他。
   */
  async function confirmOutline() {
    const ok = await guard('outlining', '确认目录失败', async () => {
      await confirmStudioStage(sessionId);
      await refresh();
      return true;
    });

    if (!ok) return;

    await runPipeline();
  }

  // ---------- 自动流水线 ----------

  /**
   * 一直往前推到跑完。
   *
   * 优先走 SSE：服务端连着跑，进度实时推过来。链路被缓冲或不支持时退回轮询
   * ——「进度条不动」和「根本生不出来」是两件事，不该因为前者毁掉后者。
   *
   * 这里不用 guard：失败之后必须把会话重新取一遍。服务端在跑不动的时候会把
   * 相位放回一个用户能操作的位置（退回目录确认，或者落到待修正），前端不刷
   * 就还停在「生成中」，界面上一个能点的东西都没有。
   */
  async function runPipeline() {
    if (busy.value) return;

    activity.value = 'running';
    stopping.value = false;

    try {
      progressText.value = STAGE_PROGRESS[session.value?.stage ?? ''] ?? '正在生成';

      // 先把活派到后台（已经在跑就只是拿一下当前进度），再订阅进度。
      // 刷新页面重进时也走这里：start 是幂等的，不会再起第二条流水线
      const started = await startStudioPipeline(sessionId);
      applyProgress(started.progress);

      if (started.done && started.progress?.status !== 'queued') {
        await reloadAll();
      } else if (!(await followPipelineTurn(started.session))) {
        // 老服务端没有回合：退回只看进度的那条链路
        if (!(await streamPipeline())) await pollPipeline();
      }
    } catch (error) {
      stopping.value = false;
      await reloadAll().catch(() => {});

      // 会话自己退回了目录确认那一步：界面已经把确认卡摆出来了，
      // 再补一条红色报错只会让用户以为出了两件事
      if (onQuotaError(error)) {
        // 已弹「去套餐中心」
      } else if (error instanceof TurnFailed) {
        // 原因写在对话里了
      } else if (phase.value !== 'clarified') {
        ElMessage.error(resolveAiError(error, '生成失败'));
      }

      return;
    } finally {
      activity.value = 'idle';
      progressText.value = '';
    }

    // 跑完了但没过自检：能自动修的先自动修，别拿用户不认识的错误去烦他
    await autofixLoop();
    stopping.value = false;
  }

  /** 把后台进度写到界面上；每跑完一格重画一次画布，用户能看着表单一张张长出来 */
  let lastDoneStages = -1;

  function applyProgress(progress: AiStudioPipelineProgress | null) {
    pipelineProgress.value = progress;

    if (!progress) return;

    if (!stopping.value) progressText.value = progress.message || STAGE_PROGRESS[progress.stage] || '正在生成';

    const doneStages = progress.stages.filter((s) => s.status === 'done').length;
    if (doneStages !== lastDoneStages) {
      lastDoneStages = doneStages;
      if (doneStages > 0) reloadAll().catch(() => {});
    }
  }

  /**
   * 跟着流水线的回合：状态行、阶段叙述、每张表单的 item_done、进度都从同一条事件流来。
   *
   * @returns false 表示服务端没开回合（老版本），调用方退回进度流 / 轮询
   */
  async function followPipelineTurn(current: AiStudioSession | null | undefined): Promise<boolean> {
    const running = current?.turn;
    if (!running || running.status !== 'running' || running.kind !== 'pipeline') return false;

    lastDoneStages = -1;
    const final = await turnState.follow(running);
    const failed = final?.status === 'failed' || (final === null && turn.status === 'failed');
    const reason = final?.message || turn.message || '生成失败';

    if (stopping.value) turnState.skipThinking();
    await turnState.settled();
    await reloadAll();
    turnState.reset(null);

    if (stopping.value) return true;
    if (failed) throw new TurnFailed(reason);

    return true;
  }

  /** @returns false 表示这条链路用不了，调用方该退回轮询 */
  async function streamPipeline(): Promise<boolean> {
    pipelineAbort = new AbortController();
    lastDoneStages = -1;

    try {
      const ok = await streamStudioPipeline(
        sessionId,
        {
          onProgress: ({ progress }) => applyProgress(progress),
          onDone: () => reloadAll(),
          onAborted: () => reloadAll(),
        },
        pipelineAbort.signal,
      );

      if (ok) await reloadAll();

      return ok;
    } catch (error) {
      // abort 是用户自己按的「停止」或离开页面，不是错误；后台不受影响
      if (stopping.value || pipelineAbort?.signal.aborted) return true;
      throw error;
    } finally {
      pipelineAbort = null;
    }
  }

  /**
   * 退回方案：每两秒看一次后台进度，直到它结束。
   *
   * 后台任务自己有半小时上限，这里只是等；真等不到就让用户刷新。
   */
  async function pollPipeline() {
    const deadline = Date.now() + 30 * 60 * 1000;
    lastDoneStages = -1;

    while (Date.now() < deadline) {
      if (stopping.value) return;

      // eslint-disable-next-line no-await-in-loop -- 就是在等后台
      await new Promise((resolve) => {
        setTimeout(resolve, 2000);
      });

      // eslint-disable-next-line no-await-in-loop
      const status = await fetchStudioPipelineStatus(sessionId);
      applyProgress(status.progress);

      if (status.progress?.status === 'failed') {
        // eslint-disable-next-line no-await-in-loop
        await reloadAll();
        throw new Error(status.progress.message || '生成失败');
      }

      if (status.done) {
        // eslint-disable-next-line no-await-in-loop
        await reloadAll();
        return;
      }
    }

    ElMessage.warning('等待生成超时，请刷新页面查看最新进度');
  }

  /**
   * 停止生成。后台这一段跑完就停，已经跑完的阶段留着，用户可以在版本历史里撤回。
   * 以前「断开连接 = 停止」的副作用没了，必须显式告诉服务端。
   */
  function stop() {
    if (activity.value !== 'running' || stopping.value) return;

    stopping.value = true;
    progressText.value = '做完手上这一步就停下';
    // 不掐断事件流：服务端要把手上这一步做完才停，跟到它真正收尾，
    // 否则页面会一直挂着「生成中」，也没有按钮能接着做
    stopStudioPipeline(sessionId).catch((error) => {
      stopping.value = false;
      ElMessage.error(resolveAiError(error, '没停下来，请再点一次'));
    });
    ElMessage.info('做完手上这一步就停下，随时可以接着生成');
  }

  /**
   * 自检没过就自动修一轮，修完接着往下跑。
   *
   * 上限两轮。第一轮多半能把「某张表单没生成出字段」这类偶发失败补上；两轮
   * 还在同一处失败，说明是需求本身有歧义，再重试只是重复烧 token，该让用户
   * 用一句话告诉它怎么改。
   *
   * 这里刻意不递归调 runPipeline —— 那会让 guard 的 busy 判断嵌套，也会让
   * 重试次数变成不可控的。
   */
  async function autofixLoop() {
    for (let round = 0; round < 2; round += 1) {
      if (stopping.value || stopped.value || phase.value !== 'needs_fix') return;

      // eslint-disable-next-line no-await-in-loop -- 一轮修完才知道要不要修下一轮
      const ok = await guard('running', '自动修复失败', async () => {
        progressText.value = '正在自动修复';
        await autofixStudioPipeline(sessionId);
        await reloadAll();
        return true;
      });

      if (!ok) return;

      // eslint-disable-next-line no-await-in-loop
      await guard('running', '生成失败', async () => {
        progressText.value = STAGE_PROGRESS[session.value?.stage ?? ''] ?? '正在生成';
        const started = await startStudioPipeline(sessionId);
        applyProgress(started.progress);
        if (started.done && started.progress?.status !== 'queued') {
          await reloadAll();
          return;
        }
        if (await followPipelineTurn(started.session)) return;
        if (await streamPipeline()) return;
        await pollPipeline();
      });
    }
  }

  /** 用户在「没生成好」卡片上手动点的那一轮修复 */
  async function autofix() {
    const ok = await guard('running', '自动修复失败', async () => {
      progressText.value = '正在自动修复';
      await autofixStudioPipeline(sessionId);
      await reloadAll();
      return true;
    });

    if (ok) await runPipeline();
  }

  /**
   * 让专家照行业蓝本补齐缺项。
   *
   * 后端一次只补一批，补完还剩就接着补，上限两轮 —— 和 autofixLoop 同一个
   * 道理：两轮还补不完，说明缺的那些东西客户本来就不需要，再补只是在生成
   * 没人会用的表单。
   */
  async function fillMissing() {
    for (let round = 0; round < 2; round += 1) {
      // eslint-disable-next-line no-await-in-loop -- 补完一批才知道还剩多少
      const result = await guard('filling', '补齐失败', async () => {
        progressText.value = '专家正在照蓝本补齐';
        const done = await fillStudioMissing(sessionId);
        await reloadAll();
        return done;
      });

      if (!result) return;

      if (!result.filled.length) {
        ElMessage.success('对照行业蓝本已经没有缺项了');
        return;
      }

      // eslint-disable-next-line no-await-in-loop -- 补出来的新表单要跑完字段才算数
      await runPipeline();

      if (result.remaining === 0) {
        ElMessage.success(`已补齐 ${result.filled.length} 项`);
        return;
      }
    }

    ElMessage.info('已补了两轮，剩下的可以直接告诉它该怎么改');
  }

  // ---------- 自然语言修改 ----------

  function setSelection(next: {
    kind: AiStudioSelection['kind'];
    formKey?: string;
    flowCode?: string;
    ids: string[];
  }) {
    // 选中整条数据流时是没有节点 id 的，这时靠 flowCode 定位，不能当成「什么都没选」
    const anchored = next.ids.length > 0 || (next.flowCode ?? '') !== '';
    selection.kind = anchored ? next.kind : null;
    selection.formKey = next.formKey ?? '';
    selection.flowCode = next.flowCode ?? '';
    selection.ids = [...next.ids];
  }

  function clearSelection() {
    selection.kind = null;
    selection.formKey = '';
    selection.flowCode = '';
    selection.ids = [];
  }

  function selectionPayload(): AiStudioSelection | undefined {
    return selection.kind
      ? {
          kind: selection.kind,
          formKey: selection.formKey || null,
          flowCode: selection.flowCode || null,
          ids: selection.ids,
        }
      : undefined;
  }

  // ---------- 发送 ----------

  /** 按了发送、服务端还没回执（或没发出去）的话。存在本地，刷新页面也不丢 */
  const locals = ref<LocalSend[]>(restoreUnsent());

  function restoreUnsent(): LocalSend[] {
    // 上次页面关掉时还在发的，不知道到没到：按没发出去摆着。重发带同一个编号，真到过也不会发两遍
    return loadUnsent<LocalSend>(localStorage, sessionId).map((s) =>
      s.state === 'failed' ? s : { ...s, state: 'failed', error: '页面刷新了，不确定有没有发出去' },
    );
  }

  function persistLocals() {
    saveUnsent(
      localStorage,
      sessionId,
      locals.value.filter((l) => l.state !== 'sent'),
    );
  }

  /** 已经出现在消息列表里的，本地那份就不用留了 */
  function dropEchoed() {
    const ids = new Set(messages.value.map((m) => m.client_id).filter(Boolean));
    const next = locals.value.filter(
      (l) =>
        !ids.has(l.clientId) &&
        // 老服务端不回编号：已经发到的，看到后面出现一样的话就算是它
        !(
          l.state === 'sent' &&
          messages.value.some((m) => m.role === 'user' && m.id > l.afterId && m.content.trim() === l.text)
        ),
    );
    if (next.length !== locals.value.length) {
      locals.value = next;
      persistLocals();
    }
  }

  function patchLocal(clientId: string, patch: Partial<LocalSend>) {
    locals.value = locals.value.map((l) => (l.clientId === clientId ? { ...l, ...patch } : l));
    persistLocals();
  }

  /** 能不能说话：和「能不能改系统」不是一回事，空白会话、需求还没确认时也能说 */
  const canSend = computed(
    () =>
      session.value !== null &&
      session.value.phase !== 'archived' &&
      !viewOnly.value &&
      (!busy.value || (turn.status !== 'running' && turn.revealing)),
  );

  /** 回合其实已经结束、只是字还在慢慢放：用户要说下一句了，就别再让他等 */
  async function finishReveal() {
    if (!busy.value) return;
    turnState.skipThinking();
    const deadline = Date.now() + 8000;
    while (busy.value && Date.now() < deadline) {
      // eslint-disable-next-line no-await-in-loop -- 等上一回合收尾
      await new Promise((resolve) => {
        setTimeout(resolve, 50);
      });
    }
  }

  /**
   * 对话唯一入口。
   *
   * 先在本地画出来，再等接口：用户按下发送的那一刻就要看到自己的话和「正在分析…」。
   * 发不出去时原因和「重新发送」都在气泡上，文字和附件一样不丢。
   *
   * 由后端判断这句话是首句需求、精确的小改动（直接改）、业务话（先出方案）、
   * 要动数据或规则（出确认卡）、问题，还是太含糊（反问）。
   */
  async function sendMessage(input: StudioSendInput): Promise<boolean> {
    const text = input.text.trim();
    const ids = input.attachmentIds ?? [];
    if ((!text && !ids.length) || !canSend.value) return false;

    const local: LocalSend = {
      clientId: newClientId(),
      text,
      attachments: attachments.value.filter((a) => ids.includes(a.id)),
      selection: selectionPayload() ?? null,
      model: input.model ?? 'auto',
      deepThink: input.deepThink ?? true,
      state: 'sending',
      error: '',
      createdAt: new Date().toISOString(),
      afterId: lastMessageId(),
      queued: busy.value,
    };
    locals.value = [...locals.value, local];
    persistLocals();

    if (local.queued) {
      await finishReveal();
      patchLocal(local.clientId, { queued: false, afterId: lastMessageId() });
    }
    return deliver(local);
  }

  /** 失败的气泡上点「重新发送」：内容、附件、编号都不变 */
  async function resend(clientId: string): Promise<boolean> {
    const local = locals.value.find((l) => l.clientId === clientId);
    if (!local || local.state !== 'failed' || busy.value) return false;
    patchLocal(clientId, { state: 'sending', error: '' });
    return deliver(local);
  }

  /** 不发了。附件回到输入框里 */
  function discardLocal(clientId: string): LocalSend | null {
    const local = locals.value.find((l) => l.clientId === clientId) ?? null;
    locals.value = locals.value.filter((l) => l.clientId !== clientId);
    persistLocals();
    return local;
  }

  async function deliver(local: LocalSend): Promise<boolean> {
    // 发出这句话时的模式：「先看方案」下改完不自动同步（见 afterChat）
    const planMode = planModeNow();
    if (busy.value) {
      patchLocal(local.clientId, { state: 'failed', error: '上一句还没处理完，等它结束再发' });
      return false;
    }

    let delivered = false;
    let runningElsewhere = false;

    const outcome = await guard('thinking', '处理失败', async () => {
      const baselineId = lastMessageId();
      let accepted: Awaited<ReturnType<typeof chatStudio>>;

      try {
        accepted = await chatStudio(sessionId, {
          text: local.text || undefined,
          attachment_ids: local.attachments.length ? local.attachments.map((a) => a.id) : undefined,
          selection: local.selection ?? undefined,
          model: local.model,
          deep_think: local.deepThink,
          client_id: local.clientId,
          // 计划模式：发送时顺带带上开关当前值（契约 43 · 8.1）；首次搭建等不适用的阶段不带，免得把默认值记死
          edit_mode: editModeForSend(),
        });
      } catch (error) {
        runningElsewhere = aiErrorCode(error) === 'TURN_RUNNING';
        const quota = onQuotaError(error);
        patchLocal(local.clientId, { state: 'failed', error: sendErrorText(error, quota) });
        // 原因已经写在气泡上
        throw new TurnFailed();
      }

      delivered = true;
      quotaBlocked.value = '';
      patchLocal(local.clientId, { state: 'sent' });

      const echoed = accepted.message;
      if (echoed && !messages.value.some((m) => m.id === echoed.id)) {
        messages.value = [...messages.value, { ...echoed, client_id: echoed.client_id ?? local.clientId }];
        dropEchoed();
      }
      void reloadContext();

      return settleChat(accepted, isTurnStart(accepted) && !accepted.started ? null : baselineId);
    });

    if (delivered) {
      // 跑完一轮，这句话肯定已经在消息列表里了
      locals.value = locals.value.filter((l) => l.clientId !== local.clientId);
      persistLocals();
    }
    if (outcome) await afterChat(outcome, planMode);

    // 另一个页签里正在说话：把那边的过程接过来，别让这边干等
    if (runningElsewhere) {
      await reloadAll().catch(() => undefined);
      if (session.value) await resumeTurn(session.value);
    }

    return delivered;
  }

  function sendErrorText(error: unknown, quota: boolean): string {
    if (quota) return quotaBlocked.value;
    const code = aiErrorCode(error);
    if (code === 'TURN_RUNNING') return '上一句还没处理完，等它结束再发';
    // 万一其实收到了：重发带同一个 client_id，后台认得，不会做两遍
    if (code === 'AI_SERVICE_UNREACHABLE') return 'AI 现在连不上，刚才那句没有发出去，请稍后再试。';
    if (onSyncIncomplete(error, false)) return SYNC_INCOMPLETE_TEXT;
    const status = (error as { response?: { status?: number } })?.response?.status;
    if (!status) return '网络不通，没有发出去';
    return resolveAiError(error, '没有发出去');
  }

  /** 对话框里说一句话 */
  function chat(text: string) {
    return sendMessage({ text });
  }

  /**
   * 对话类接口统一这么收：工作台回 202 + 回合，就跟着回合跑到头，把 done 事件的
   * 载荷当结论；老服务端直接回结果就用结果。两条路最后都归一成 {@link AiStudioChatOutcome}。
   */
  async function settleChat(
    accepted: AiStudioChatStart,
    baselineId: number | null,
  ): Promise<AiStudioChatOutcome> {
    if (!isTurnStart(accepted)) {
      await reloadAll();
      return {
        kind: accepted.kind,
        needs_clarification: accepted.needs_clarification,
        resume_stage: accepted.resume_stage,
        blueprint_id: accepted.blueprint_id,
        version: accepted.version,
        rejected: (accepted.rejected ?? []).map((r) => r.message),
        raw: accepted,
      };
    }

    const { result } = await followTurn(accepted.turn, baselineId);

    return {
      kind: (result?.kind as AiStudioChatOutcome['kind']) ?? '',
      needs_clarification: result?.needs_clarification === true,
      resume_stage: (result?.resume_stage as string | null) ?? null,
      blueprint_id: (result?.blueprint_id as number | null) ?? null,
      version: (result?.version as number | null) ?? null,
      rejected: Array.isArray(result?.rejected)
        ? result.rejected.map((r: unknown) =>
            typeof r === 'object' && r !== null && 'message' in r ? String((r as { message: unknown }).message) : String(r),
          )
        : [],
      raw: (result as AiStudioChatResult | null) ?? null,
    };
  }

  /**
   * 一句话改系统（不经过意图判断，直接当指令）。
   * 留着给需要「一定直接改」的调用方；对话框一律走 {@link chat}。
   */
  async function modify(instruction: string) {
    await chat(instruction);
  }

  /** 没跑完的那一轮再来一次：按它原来是在干什么重跑 */
  async function retryLastTurn() {
    const last = session.value?.turn;
    if (busy.value || !last) return;

    // 需求已经确认、卡在规划目录（会话 63：复核过了、目录那一步挂了）：重跑目录，不再回去追问
    if (last.kind === 'outline' || (session.value?.stage === 'outline' && session.value?.phase === 'clarified' && !view.value?.columns.length)) await runOutline();
    else if (last.kind === 'clarify' || last.kind === 'review') await runClarify();
    else if (last.kind === 'pipeline') await runPipeline();
    else {
      const said = [...messages.value].reverse().find((m) => m.role === 'user');
      const text = said?.content.trim() || (said?.attachments?.length ? '按我刚发的附件处理' : '');
      if (text) await sendMessage({ text });
    }
  }

  // ---------- 给界面的小状态 ----------

  const thinkingBusy = computed(() => turn.revealing);
  const agents = computed(() => turn.agents);
  if (getCurrentInstance()) provide(STUDIO_AGENTS, agents);
  const isBlank = computed(
    () =>
      session.value?.is_blank === true && !messages.value.length && !locals.value.length && !busy.value,
  );

  // ---------- 能力、附件、资料 ----------

  const caps = ref<AiStudioCaps | null>(null);
  const context = shallowRef<AiSessionContext | null>(null);
  const uploads = ref<StudioUpload[]>([]);
  /** 这次打开页面期间粘贴的原文：恢复到输入框时不用再取一趟 */
  const pastedTexts = new Map<number, string>();
  let contextTimer: number | undefined;
  let disposed = false;

  /** 这个账号只能看：输入框、发布、确认卡都收起来，别让他写了半天才被拒 */
  const viewOnly = ref(false);

  async function loadCaps() {
    // 查不到就按能改处理，真没权限服务端会拦
    fetchAiAclMe()
      .then((me) => {
        viewOnly.value = me?.can?.read === true && me.can.write === false;
      })
      .catch(() => {});
    caps.value = await fetchStudioCaps(sessionId).catch(() => caps.value ?? FALLBACK_CAPS);
  }

  const attachments = computed<AiAttachment[]>(() => context.value?.attachments ?? []);
  const research = computed<AiResearchNote[]>(() => context.value?.research ?? []);

  /** 还在输入框里的：没绑到消息上，也没挂在没发出去的气泡上 */
  const draftAttachments = computed(() => {
    const held = new Set(locals.value.flatMap((l) => l.attachments.map((a) => a.id)));
    const sent = new Set(messages.value.flatMap((m) => (m.attachments ?? []).map((a) => a.id)));
    // 老服务端没有 message_id 这一项，那时所有附件都算草稿会一直堆在输入框里，所以只认明确的 null
    return attachments.value.filter((a) => a.message_id === null && !held.has(a.id) && !sent.has(a.id));
  });

  /** 能不能传附件、为什么不能 */
  const attachmentRules = computed(() => {
    const c = (caps.value ?? FALLBACK_CAPS).attachments;
    const old = context.value?.capabilities?.attachments;
    const enabled = c.enabled && old?.enabled !== false;
    return {
      enabled,
      reason: enabled ? '' : c.reason || old?.disabled_reason || '企业已关闭附件上传',
      maxMb: c.max_file_mb || 10,
      max: c.max_per_message || 10,
      ext: c.ext?.length ? c.ext : DEFAULT_EXT,
    };
  });

  async function reloadContext() {
    window.clearTimeout(contextTimer);
    const next = await fetchSessionContext(sessionId).catch(() => null);
    if (disposed) return;
    if (next) context.value = next;

    // 还有没识别完的附件 / 没查完的资料就接着看；别的时候不轮询
    const waiting =
      attachments.value.some((a) => a.status === 'pending' || a.status === 'processing') ||
      research.value.some((n) => n.status === 'pending');
    if (waiting) contextTimer = window.setTimeout(() => void reloadContext(), 2500);
  }

  function room(): number {
    return attachmentRules.value.max - draftAttachments.value.length - uploads.value.length;
  }

  async function runUpload(item: StudioUpload) {
    try {
      const saved =
        item.text !== undefined
          ? await uploadPastedText(sessionId, item.name, item.text)
          : await uploadAttachment(sessionId, item.file as File);
      if (item.text !== undefined) pastedTexts.set(saved.id, item.text);
      const card: AiAttachment = { ...saved, message_id: saved.message_id ?? null };
      context.value = context.value
        ? { ...context.value, attachments: [...context.value.attachments.filter((a) => a.id !== card.id), card] }
        : context.value;
      uploads.value = uploads.value.filter((u) => u.key !== item.key);
    } catch (error) {
      uploads.value = uploads.value.map((u) =>
        u.key === item.key ? { ...u, state: 'failed', error: contextErrorMessage(error, '上传失败') } : u,
      );
    }
  }

  async function addUploads(items: StudioUpload[]) {
    if (!items.length) return;
    uploads.value = [...uploads.value, ...items];
    // 一个一个传：几个大文件同时读成文本会把页面卡住
    for (const item of items) {
      // eslint-disable-next-line no-await-in-loop
      await runUpload(item);
    }
    await reloadContext();
  }

  async function addFiles(files: File[]) {
    const rules = attachmentRules.value;
    if (!rules.enabled) {
      ElMessage.warning(rules.reason);
      return;
    }
    const { accepted, rejected } = checkFiles(files, {
      ext: rules.ext,
      maxMb: rules.maxMb,
      max: rules.max,
      room: room(),
    });
    if (rejected.length) {
      ElMessage.warning(rejected.slice(0, 3).join('\n') + (rejected.length > 3 ? `\n还有 ${rejected.length - 3} 个没收下` : ''));
    }
    await addUploads(
      accepted.map((file) => ({
        key: newClientId(),
        name: file.name,
        size: file.size,
        state: 'uploading',
        error: '',
        file,
      })),
    );
  }

  /** 长文字变成附件；附件用不了或放满了就返回 false，由输入框照常粘贴 */
  function addPastedText(text: string): boolean {
    if (!attachmentRules.value.enabled || room() <= 0) return false;
    void addUploads([
      {
        key: newClientId(),
        name: pasteFilename(),
        size: new TextEncoder().encode(text).length,
        state: 'uploading',
        error: '',
        text,
      },
    ]);
    return true;
  }

  async function retryUpload(key: string) {
    const item = uploads.value.find((u) => u.key === key);
    if (!item || item.state !== 'failed') return;
    uploads.value = uploads.value.map((u) => (u.key === key ? { ...u, state: 'uploading', error: '' } : u));
    await runUpload(item);
    await reloadContext();
  }

  function dropUpload(key: string) {
    uploads.value = uploads.value.filter((u) => u.key !== key);
  }

  async function retryAttachment(id: number) {
    try {
      await retryAttachmentApi(sessionId, id);
    } catch (error) {
      ElMessage.error(contextErrorMessage(error, '重试失败'));
    }
    await reloadContext();
  }

  async function removeAttachment(id: number): Promise<boolean> {
    try {
      await deleteAttachment(sessionId, id);
    } catch (error) {
      ElMessage.error(contextErrorMessage(error, '没有删掉，请再试一次'));
      return false;
    }
    if (context.value) {
      context.value = { ...context.value, attachments: attachments.value.filter((a) => a.id !== id) };
    }
    return true;
  }

  /** 粘贴转成的附件变回文字：先拿到原文再删附件，拿不到就什么都不动 */
  async function takePastedText(id: number): Promise<string | null> {
    try {
      const text = pastedTexts.get(id) ?? (await fetchPastedText(sessionId, id));
      if (!text || !(await removeAttachment(id))) return null;
      pastedTexts.delete(id);
      return text;
    } catch (error) {
      ElMessage.error(contextErrorMessage(error, '没有取回原文，请再试一次'));
      return null;
    }
  }

  async function rename(name: string): Promise<boolean> {
    const next = name.trim();
    if (!next || [...next].length > 50) {
      ElMessage.warning('名称要 1 到 50 个字');
      return false;
    }
    try {
      await renameStudioSession(sessionId, next);
      await refresh();
      announce();
      return true;
    } catch (error) {
      ElMessage.error(resolveAiError(error, '改名失败'));
      return false;
    }
  }

  if (getCurrentScope()) {
    onScopeDispose(() => {
      disposed = true;
      window.clearTimeout(contextTimer);
      window.clearTimeout(refreshTimer);
    });
  }

  // ---------- 待确认操作 ----------

  const actions = ref<AiPendingAction[]>([]);
  /** 已经点下去、还没等到回执的：双击、连点都只发一次 */
  const handling = new Set<number>();

  function putAction(action: AiPendingAction | null | undefined) {
    if (!action?.id) return;
    const rest = actions.value.filter((a) => a.id !== action.id);
    actions.value = [...rest, action].sort((a, b) => a.id - b.id);
  }

  async function loadActions() {
    const list = await fetchActions(sessionId).catch(() => null);
    if (list) actions.value = [...list].sort((a, b) => a.id - b.id);
    actions.value.filter((a) => a.status === 'executing').forEach((a) => void watchAction(a.id));
  }

  async function loadAction(id: number) {
    if (!id) return;
    putAction(await fetchAction(sessionId, id).catch(() => null));
  }

  /** 执行中的等它出结果：演示数据这类要写一会儿 */
  async function watchAction(id: number) {
    const deadline = Date.now() + 10 * 60 * 1000;
    while (!disposed && Date.now() < deadline) {
      // eslint-disable-next-line no-await-in-loop -- 就是在等后台
      await new Promise((resolve) => {
        setTimeout(resolve, 1500);
      });
      // eslint-disable-next-line no-await-in-loop
      await loadAction(id);
      if (actions.value.find((a) => a.id === id)?.status !== 'executing') return;
    }
  }

  async function handleAction(id: number, confirm: boolean) {
    const current = actions.value.find((a) => a.id === id);
    if (!current || handling.has(id) || actionState(current) !== 'pending') return;

    handling.add(id);
    if (confirm) putAction({ ...current, status: 'executing' });
    try {
      putAction(
        confirm ? await confirmPendingAction(sessionId, id) : await rejectPendingAction(sessionId, id),
      );
      if (actions.value.find((a) => a.id === id)?.status === 'executing') await watchAction(id);
      const done = actions.value.find((a) => a.id === id);
      if (confirm && done?.status === 'done') {
        announce();
        if (/^demo_/.test(done.kind)) void refreshDemoSummary();
      }
    } catch (error) {
      // 可能是另一个页签先点了，也可能请求断在半路：以服务端的状态为准，读不到就放回待确认
      const fresh = await fetchAction(sessionId, id).catch(() => null);
      putAction(fresh ?? { ...current });
      if (fresh?.status === 'executing') await watchAction(id);
      else if (!fresh || fresh.status === 'pending') {
        ElMessage.error(resolveAiError(error, confirm ? '没有执行成功，请再试一次' : '没有取消成功，请再试一次'));
      }
    } finally {
      handling.delete(id);
    }
  }

  const confirmAction = (id: number) => handleAction(id, true);
  const rejectAction = (id: number) => handleAction(id, false);

  /**
   * 对话返回之后的收尾：改了东西就把后续跑完。
   *
   * 改完可能要接着跑流水线：新增一张表单的话，字段、关联、审批流、自检都得
   * 重来一遍。后端用 resume_stage 告诉我们要不要接着跑。
   */
  async function afterChat(result: AiStudioChatOutcome, planMode = planModeNow()) {
    if (result.kind === 'accept_failed') {
      const reasons = result.rejected.slice(0, 3).join('；');
      ElMessage.warning(reasons ? `方案没能执行：${reasons}` : '方案没能执行');
      return;
    }

    // 「同意，另外……」：方案先落了（带回新版本），kind 却是追加那件事的结果（方案 / 追问 / 回答），
    // 右侧照样要按新版本走一遍
    const followUp = result.kind !== 'edit' && result.kind !== 'accepted';
    if (followUp && !result.blueprint_id) {
      // 方案卡 reloadAll 已经拉回来了；范围要留着：改进方案、同意执行都还在这个范围里
      return;
    }

    if (result.kind !== 'proposal') clearSelection();
    if (followUp) await refresh();

    if (result.needs_clarification && !followUp) return;

    // 后台回合改完会自己把流水线拉起来（刷新页面也不会丢）；同步路径由这里推。
    // 两种情况 runPipeline 都是幂等的：后台在跑就只是订阅
    if (result.resume_stage || session.value?.turn?.kind === 'pipeline') {
      await runPipeline();
    }

    // 已发布的系统：改动要推到租户库才算数，否则用户在 CUBE 里看到的还是旧的。
    // 「先看方案」模式下（契约 43 · 1，拍板 2026-12-17）：点「就这样做」只改工作台，
    // 客户点顶栏「同步到系统」才改在用系统；「直接改」保持原来的自动同步
    if (published.value && !planMode) {
      await sync();
    }
  }

  /** 此刻是不是「先看方案」：只在开关适用的阶段算数（首次搭建、流水线在跑时一律按直接改） */
  function planModeNow(): boolean {
    return editModeInfo.value?.applicable === true && editModeValue.value === 'plan';
  }

  // ---------- 计划模式「先看方案」（契约 43 · 8） ----------

  /** 服务端最近一次 PUT 回来的开关；会话刷新带回新值后以会话为准 */
  const editModeSaved = ref<AiStudioEditMode | null>(null);
  /** 点了还没回来的那一下：开关先动，失败再弹回去 */
  const editModeSwitching = ref<AiStudioEditModeValue | null>(null);
  const editModeInfo = computed(() =>
    editModeOf(editModeSaved.value, session.value?.edit_mode, caps.value?.edit_mode),
  );
  const editModeValue = computed<AiStudioEditModeValue>(
    () => editModeSwitching.value ?? editModeInfo.value?.value ?? 'direct',
  );
  watch(
    () => session.value?.edit_mode,
    (next) => {
      if (next && editModeSwitching.value === null) editModeSaved.value = null;
    },
  );

  /** 发消息时带的模式：不适用的阶段（首次搭建、流水线在跑）不带 */
  function editModeForSend(): AiStudioEditModeValue | undefined {
    return editModeInfo.value?.applicable ? editModeValue.value : undefined;
  }

  /** 点开关立即记住（按系统）；失败把开关弹回去并说一声 */
  async function setEditMode(mode: AiStudioEditModeValue) {
    const info = editModeInfo.value;
    if (!info?.applicable || editModeSwitching.value !== null || mode === editModeValue.value) return;
    editModeSwitching.value = mode;
    try {
      editModeSaved.value = await setStudioEditMode(sessionId, mode);
    } catch (error) {
      ElMessage.error(resolveAiError(error, '没切换成功，请再试一次'));
    } finally {
      editModeSwitching.value = null;
    }
  }

  /** 桌上那份方案带的计划摘要；没有计划（老方案、确认卡）是 null */
  const planSummary = computed(() => planSummaryOf(proposal.value));

  /** 原型弹窗 */
  const planView = reactive({
    open: false,
    loading: false,
    error: '',
    proposalId: 0,
    tab: 'overview',
    impactFailed: false,
  });
  const planRaw = shallowRef<AiStudioPlanPreview | null>(null);
  const planImpact = shallowRef<AiStudioPlanImpactResult | null>(null);
  const planPreview = computed(() =>
    planRaw.value ? mergeImpact(planRaw.value, planImpact.value, planView.impactFailed && !planImpact.value) : null,
  );

  /** 在原型某张单据页签里点了「我还要改」：输入框提示改成那张单，发送时走 refine 带 form_key */
  const refineTarget = ref<{ formKey: string; name: string } | null>(null);

  async function loadPlanImpact(proposalId: number) {
    planView.impactFailed = false;
    try {
      const impact = await fetchStudioPlanImpact(sessionId, proposalId);
      if (planView.proposalId === proposalId) planImpact.value = impact;
    } catch {
      if (planView.proposalId === proposalId) planView.impactFailed = true;
    }
  }

  /** 先拉原型立即画，再补数据条数和平台读回（慢的单独拉） */
  async function loadPlanPreview(proposalId: number) {
    const same = planView.proposalId === proposalId;
    planView.proposalId = proposalId;
    planView.loading = true;
    planView.error = '';
    if (!same) {
      planRaw.value = null;
      planImpact.value = null;
    }
    try {
      const preview = await fetchStudioPlanPreview(sessionId, proposalId);
      if (planView.proposalId !== proposalId) return;
      planRaw.value = preview;
      planImpact.value = null;
      void loadPlanImpact(proposalId);
    } catch (error) {
      if (planView.proposalId === proposalId) planView.error = resolveAiError(error, '原型图没打开，请再试一次');
    } finally {
      if (planView.proposalId === proposalId) planView.loading = false;
    }
  }

  async function openPlanPreview(tab = 'overview') {
    const current = proposal.value;
    if (!current || !planSummaryOf(current)) {
      ElMessage.info('这版方案已经处理过了');
      return;
    }
    planView.open = true;
    planView.tab = tab || 'overview';
    if (planView.proposalId !== current.id || !planRaw.value) await loadPlanPreview(current.id);
  }

  function closePlanPreview() {
    planView.open = false;
  }

  /** 方案换了新一版（处理会失效、我还要改、对话里改进）：弹窗开着就换成新一版，从总览看起 */
  watch(
    () => proposal.value?.id ?? 0,
    (id, before) => {
      if (id === before) return;
      if (!id || !planSummaryOf(proposal.value)) {
        planView.open = false;
        refineTarget.value = null;
        return;
      }
      if (planView.open) {
        planView.tab = 'overview';
        void loadPlanPreview(id);
      }
    },
  );

  /**
   * 「就这样做」被计划拦下（契约 43 · 5.1）：要你定的跳到那张单；系统变过的重拉原型；过期的说清楚。
   * 处理了返回 true，调用方就不再走普通的「方案没能执行」提示。
   */
  async function handlePlanBlock(result: AiStudioChatOutcome): Promise<boolean> {
    const raw = result.raw ?? null;
    const blocked = acceptOutcome(
      (raw && typeof raw === 'object' && 'kind' in raw ? raw : { kind: result.kind, rejected: [] }) as AiStudioChatResult,
    );
    if (!blocked || !blocked.code.startsWith('plan.')) return false;
    const message = result.rejected[0] ?? '';
    const current = proposal.value;

    if (blocked.code === 'plan.invalid_pending') {
      ElMessage.warning(message || '还有会失效的项要你定，系统还没改');
      planView.open = true;
      planView.tab = blocked.focusForm ?? 'overview';
      if (current) await loadPlanPreview(current.id);
      return true;
    }
    if (blocked.code === 'plan.stale') {
      ElMessage.warning(message || '系统在你看方案之后改过，请再看一眼');
      planView.open = true;
      planView.tab = 'overview';
      if (current) await loadPlanPreview(current.id);
      return true;
    }
    ElMessage.warning(message || '这版方案没能执行，系统没有改');
    if (planView.open && current) await loadPlanPreview(current.id);
    return true;
  }

  /** 我还要改：说的是某张单就带上它，句子由服务端拼 */
  async function refinePlan(text: string, formKey = '') {
    const current = proposal.value;
    if (!current || !text.trim()) return false;
    const planMode = planModeNow();
    planView.open = false;
    const result = await guard('thinking', '处理失败', () =>
      startChat(() => refineStudioProposal(sessionId, current.id, { text: text.trim(), formKey })),
    );
    refineTarget.value = null;
    if (result) await afterChat(result, planMode);
    return Boolean(result);
  }

  /** 处理会失效项：只传选了哪个办法，出下一版 */
  async function resolvePlanItem(itemId: string, choice: string) {
    const current = proposal.value;
    if (!current) return;
    const planMode = planModeNow();
    const result = await guard('thinking', '处理失败', () =>
      startChat(() => resolveStudioPlanItem(sessionId, current.id, { itemId, choice })),
    );
    if (result) await afterChat(result, planMode);
  }

  /** 方案过期：按现在的系统重新出一版 */
  async function regeneratePlan() {
    await refinePlan('系统改过了，请按现在的系统重新出一版方案');
  }

  /** 原型里点「我还要改」：关弹窗，焦点回输入框，在单据页签里点的记下是哪张 */
  function startRefine(formKey: string) {
    planView.open = false;
    const name = formKey ? (planRaw.value?.forms[formKey]?.name ?? '') : '';
    refineTarget.value = formKey && name ? { formKey, name } : null;
  }

  // ---------- 同步「要么全改要么不改」（契约 43 · 7.5 / 8.4） ----------

  /** 上次同步没完成：顶栏常驻红条 +〔继续同步〕 */
  const syncIncomplete = ref<{ phase: 'rollback' | 'delete' | null } | null>(null);
  const notifiedRuns = new Set<number>();

  function noteSyncRun(run: AiStudioSyncRun | null | undefined, fromLoad = false): AiStudioSyncState | null {
    const state = run?.sync_state ?? null;
    if (!run || !state) return null;
    syncIncomplete.value = state === 'incomplete' ? { phase: run.incomplete_phase ?? null } : null;
    if (state === 'rolled_back' && !notifiedRuns.has(run.id)) {
      // 刷新回来只提最近半小时的，别每次进来都弹
      const recent = !fromLoad || (run.finished_at && Date.now() - Date.parse(run.finished_at) < 30 * 60 * 1000);
      notifiedRuns.add(run.id);
      if (recent) {
        const reason = (run.errors ?? [])[0]?.message ?? '';
        ElNotification({
          title: '同步没成功',
          message: `正在用的系统已经退回同步前的样子${reason ? `：${reason}` : ''}。你的改动还在工作台里，可以再点「同步到系统」。`,
          type: 'warning',
          duration: 0,
          offset: 56,
        });
      }
    }
    return state;
  }

  /**
   * 改动被拒 409 SYNC_INCOMPLETE（上次同步没完成，契约 43 · 7.5）：挂上红条，说一句白话。
   * 不是这个错误返回 false。
   */
  function onSyncIncomplete(error: unknown, toast = true): boolean {
    if (aiErrorCode(error) !== 'SYNC_INCOMPLETE') return false;
    if (!syncIncomplete.value) syncIncomplete.value = { phase: null };
    if (toast) ElMessage.warning(SYNC_INCOMPLETE_TEXT);
    return true;
  }

  async function loadSyncState() {
    const status = await fetchStudioPublishStatus(sessionId, 'sync').catch(() => null);
    noteSyncRun(status?.run ?? null, true);
  }

  // ---------- 方案 ----------

  /** 这次打开页面期间处理过的方案：收成一行时好说清是执行了还是没改 */
  const settledProposals = ref<Record<number, 'accepted' | 'rejected'>>({});

  async function startChat(start: () => Promise<AiStudioChatStart>) {
    const baselineId = lastMessageId();
    const accepted = await start();
    return settleChat(accepted, isTurnStart(accepted) && !accepted.started ? null : baselineId);
  }

  /** 点选了方案里的问题答案：AI 带着答案重出一版 */
  async function answerProposal(answers: Record<string, string>) {
    const current = proposal.value;
    if (!current) return;
    const planMode = planModeNow();

    const result = await guard('thinking', '处理失败', () =>
      startChat(() => answerStudioProposal(sessionId, current.id, answers)),
    );

    if (result) await afterChat(result, planMode);
  }

  /** 同意方案：真的改蓝图，之后同一句话直接改的后续 */
  async function acceptProposal() {
    const current = proposal.value;
    if (!current) return;
    const planMode = planModeNow();

    // 计划模式：有没定的会失效项不发请求，打开原型跳到那张单（契约 43 · 8.2）
    const summary = planSummaryOf(current);
    let previewHash: string | undefined;
    if (summary) {
      const loaded = planView.proposalId === current.id ? planPreview.value : null;
      const gate = loaded ? previewGate(loaded) : summaryGate(summary);
      if (!gate.ok && gate.reason === 'invalid') {
        ElMessage.warning('还有会失效的项要你定，先选一个处理办法，系统还没改');
        await openPlanPreview(gate.focusForm ?? 'overview');
        return;
      }
      previewHash = loaded?.plan.preview_hash || summary.preview_hash || undefined;
    }

    const result = await guard('applying', '执行方案失败', () =>
      startChat(() => acceptStudioProposal(sessionId, current.id, previewHash)),
    );
    if (result && result.kind === 'accepted') settledProposals.value = { ...settledProposals.value, [current.id]: 'accepted' };

    if (result && summary && (await handlePlanBlock(result))) return;
    if (result && result.kind === 'accepted') closePlanPreview();

    if (result) await afterChat(result, planMode);
  }

  async function rejectProposal() {
    const current = proposal.value;
    if (!current) return;

    await guard('thinking', '操作失败', async () => {
      await rejectStudioProposal(sessionId, current.id);
      settledProposals.value = { ...settledProposals.value, [current.id]: 'rejected' };
      closePlanPreview();
      await reloadAll();
      return true;
    });
  }

  // ---------- 撤回 ----------

  /**
   * 撤回某一次改动：回到它之前的那一版。
   *
   * 消息上记的是这次改动「产出」的版本，直接拿它去撤回等于原地不动，要找它前面那一版。
   */
  async function undoChange(blueprintId: number) {
    const versions = await fetchStudioVersions(sessionId).catch(() => null);
    const made = versions?.find((v) => v.id === blueprintId);
    const before = (versions ?? [])
      .filter((v) => made && v.version < made.version)
      .sort((a, b) => b.version - a.version)[0];

    if (!before) {
      ElMessage.warning(versions ? '这是最早的一版，前面没有可以回到的样子' : '没有读到版本记录，请稍后再试');
      return;
    }
    await revert(before.id);
  }

  async function revert(blueprintId: number) {
    // 口径和「就这样做」一致（拍板 2026-12-17，计划模式真实试用 L5）：
    // 「先看方案」下撤回只改工作台，客户点顶栏「同步到系统」才改在用系统；「直接改」照旧自动同步
    const planMode = planModeNow();
    const ok = await guard('modifying', '撤回失败', async () => {
      await revertStudio(sessionId, blueprintId);
      await reloadAll();
      return true;
    });

    if (!ok || !published.value) return;
    if (planMode) {
      ElMessage.info('已撤回到之前的样子。正在用的系统还没变，点「同步到系统」才会更新。');
      return;
    }
    await sync();
  }

  // ---------- 检查建议 ----------

  /** 程序直接改，不扣点；存成新的一版，对话里那条能撤回。在用的系统要再点同步 */
  async function fixReview(keys: string[]) {
    const out = await guard('modifying', '没改成', async () => {
      const done = await fixStudioReview(sessionId, keys);
      await reloadAll();
      return done;
    });
    if (out && !out.fixed) ElMessage.info('这几处已经改过了');
  }

  /** 有问题的先不建；拿掉以后能不能发布以服务端重新检查的结果为准 */
  async function skipBroken() {
    const out = await guard('modifying', '没改成', async () => {
      const done = await skipStudioBroken(sessionId);
      await reloadAll();
      return done;
    });
    return Boolean(out);
  }

  async function dismissReview(keys: string[]) {
    await guard('modifying', '没记住', async () => {
      await dismissStudioReview(sessionId, keys);
      await refresh();
    });
  }

  async function restoreReview() {
    await guard('modifying', '没找回来', async () => {
      await restoreStudioReview(sessionId);
      await refresh();
    });
  }

  // ---------- 可以加的扩展 ----------

  /** 返回 trial = 企业还没有这个扩展，要先试一次；null = 没加成（原因已经提示） */
  async function acceptExt(key: string, toolId?: number) {
    return guard('modifying', '没加上', async () => {
      try {
        const done = await acceptExtSuggest(sessionId, key, toolId);
        if (done.next !== 'trial') await reloadAll();
        return done;
      } catch (error) {
        // 表单改过了、别的窗口已经加了：把卡片换成最新的，原因照常提示
        await refresh().catch(() => undefined);
        throw error;
      }
    });
  }

  async function dismissExt(key: string) {
    await guard('modifying', '没记住', async () => {
      await dismissExtSuggest(sessionId, key);
      await refresh();
    });
  }

  // ---------- 发布与同步 ----------

  /**
   * 等后台那趟落库跑完。
   *
   * 发布和同步都在网关的队列里跑，接口立刻回 202；这里每两秒看一次 run，
   * 直到它到终态。中途刷新页面也没关系：bootstrap 看到 run 还在跑会接着等。
   */
  async function waitForRun(
    runId: number,
    label: string,
    onTick?: (text: string, run: AiStudioSyncRun) => void,
  ): Promise<AiStudioSyncRun> {
    const deadline = Date.now() + 30 * 60 * 1000;
    let last: AiStudioSyncRun | null = null;

    while (Date.now() < deadline) {
      // eslint-disable-next-line no-await-in-loop -- 就是在等后台
      await new Promise((resolve) => {
        setTimeout(resolve, 2000);
      });

      // eslint-disable-next-line no-await-in-loop
      const status = await fetchStudioPublishStatus(sessionId);
      const run = status.run;

      if (!run || run.id !== runId) continue;

      last = run;
      progressText.value = run.total > 0
        ? `${label} ${run.done}/${run.total}${run.current_step ? `：${run.current_step}` : ''}`
        : label;
      onTick?.(progressText.value, run);

      if (run.finished) return run;
    }

    if (last) return last;
    throw new Error(`${label}超时，请刷新页面查看结果`);
  }

  /**
   * 等演示数据那一趟。
   *
   * 它是链在发布后面的另一条 run（kind=demo），发布刚结束时可能还没领到，
   * 所以先等它出现（最多等一分钟），再等它跑完。`afterRunId` 用来认出「这一次」
   * 而不是上一回留下的旧记录。
   */
  async function waitForDemoRun(
    afterRunId: number,
    onTick?: (text: string) => void,
  ): Promise<AiStudioSyncRun | null> {
    const appearBy = Date.now() + 60 * 1000;
    const deadline = Date.now() + 30 * 60 * 1000;
    let last: AiStudioSyncRun | null = null;

    progressText.value = '正在生成演示数据';

    while (Date.now() < deadline) {
      // eslint-disable-next-line no-await-in-loop -- 就是在等后台
      await new Promise((resolve) => {
        setTimeout(resolve, 2000);
      });

      // eslint-disable-next-line no-await-in-loop
      const status = await fetchStudioPublishStatus(sessionId, 'demo').catch(() => null);
      const run = status?.run ?? null;

      if (!run || run.id <= afterRunId) {
        if (Date.now() > appearBy) return last;
        continue;
      }

      last = run;
      progressText.value = run.total > 0
        ? `正在生成演示数据 ${Math.min(run.done, Math.max(run.total - 1, 0))}/${Math.max(run.total - 1, 0)} 张表单${run.current_step ? `：${run.current_step}` : ''}`
        : '正在生成演示数据';
      onTick?.(progressText.value);

      if (run.finished) return run;
    }

    return last;
  }

  function reportDemoRun(run: AiStudioSyncRun | null) {
    if (!run) {
      ElMessage.warning('演示数据任务没有按时开始，请稍后在菜单里再试一次');
      return;
    }

    const rows = Number(run.rows_written ?? 0);
    const stuck = Number(run.approvals_stuck ?? 0);
    const stuckNote = stuck > 0 ? `；有 ${stuck} 条流程单的审批没能自动走完，可能留在某位审批人的待办里` : '';

    if (run.status === 'succeeded') {
      ElMessage.success(`演示数据已就绪${rows ? `，共 ${rows} 条` : ''}，报表随后刷新`);
    } else if (run.status === 'partially_succeeded') {
      ElMessage.warning(`演示数据部分生成${rows ? `（${rows} 条）` : ''}，有几张表单没填上${stuckNote}，可以稍后再生成一次`);
    } else {
      ElMessage.error(run.errors?.[0]?.message ?? '演示数据没有生成成功');
    }

    announce();
    void refreshDemoSummary();
  }

  async function publish(options: { demoData?: boolean } = {}) {
    // 发布在网关队列里跑、不写事件流，用本地假回合把「正在建哪一步」用同一套样子摆出来
    const local = turnState.beginLocal('publish', '正在发布到系统');
    local.status('publish', '正在发布到系统');

    const result = await guard('publishing', '发布失败', async () => {
      const accepted = await publishStudio(sessionId, { demo_data: options.demoData === true });
      const run = accepted.run.finished
        ? (accepted.run as AiStudioSyncRun)
        : await waitForRun(accepted.run.id, '正在发布', (text) => local.status('publish', text));
      await reloadAll();

      // H2：部分成功不再先说「发布完成」—— 带硬错误时系统没发布完，常驻提示会说清差什么
      const gap = publishGap.value;
      const softOnly = run.status === 'partially_succeeded' && (!gap || (gap.kind ?? 'soft') === 'soft');
      let doneText = `还没发布完${gapCount(gap) ? `：还差 ${gapCount(gap)} 项` : ''}`;
      if (run.status === 'succeeded') doneText = '发布完成';
      else if (softOnly) doneText = '系统已发布，还差几张报表';
      local.status('publish', doneText, 'done');

      // 发布成了才会链到演示数据（后端只在全绿或只差报表时链）；这一趟还在同一个「发布中」的忙碌态里等
      let demo: AiStudioSyncRun | null | undefined;

      if (options.demoData && (run.status === 'succeeded' || softOnly)) {
        local.status('demo', '正在生成演示数据');
        demo = await waitForDemoRun(run.id, (text) => local.status('demo', text));
        local.status('demo', demo?.status === 'succeeded' ? '演示数据已就绪' : '演示数据部分生成', 'done');
      }

      return { run, demo };
    }).finally(() => {
      local.done();
      turnState.reset(null);
    });

    if (!result) return null;

    if (result.run.status === 'succeeded') {
      ElMessage.success('已发布，可以开始用了');
      announce();

      if (result.demo !== undefined) reportDemoRun(result.demo);

      return result.run;
    }

    // 只差报表的那种「部分成功」不是失败：系统已经建好并标成已发布了，
    // 说清差多少、怎么补就行，别让他去点重试 —— 额度不够，重试也撞同一面墙。
    // H2：带硬错误的部分发布也有缺口了（kind ≠ soft），顶上常驻提示列明细、给「继续发布」，这里只提一句
    if (publishGap.value) {
      const soft = (publishGap.value.kind ?? 'soft') === 'soft';
      if (soft) {
        ElMessage.warning({ message: publishGap.value.message, duration: 8000 });
        announce();
      } else {
        ElMessage.warning({ message: '还没发布完，顶上的黄条写了还差哪几项和原因，处理后点「继续发布」', duration: 6000 });
      }

      return result.run;
    }

    ElMessage.warning('发布过程中有对象没建成，请查看失败清单后重试');

    return result.run;
  }

  function gapCount(gap: AiStudioSession['publish_gap'] | undefined): number {
    return (gap?.missing ?? []).reduce((sum, m) => sum + (m.count || 0), 0);
  }

  /**
   * 告诉其它标签页这套系统变了。
   *
   * 用户常常一边在工作台里说话，一边在另一个标签页看着那套系统。不广播的话他
   * 看到的还是旧的栏目树，而他并不知道该按 F5。
   */
  function announce() {
    const appId = session.value?.target_system_app_id ?? 0;
    if (appId > 0) broadcastSystemAppChanged(appId);
  }

  /**
   * 演示数据账本统计（已有多少条）。菜单打开前 / 生成清除后刷新；
   * 拿不到（功能没开、还没发布）就当 0 条，不打扰用户。
   */
  const demoSummary = ref<AiStudioDemoSummary | null>(null);

  async function refreshDemoSummary() {
    if (!published.value) {
      demoSummary.value = null;
      return null;
    }

    demoSummary.value = await fetchStudioDemoSummary(sessionId).catch(() => null);
    return demoSummary.value;
  }

  /**
   * 已发布系统上主动生成演示数据。
   *
   * 账本里已经有演示数据时后端会拒绝（DEMO_EXISTS），避免手一抖灌两遍；这里把它
   * 变成一个明确的返回值 `'exists'`，由界面问用户「追加还是先清除」，而不是弹错。
   * 正在生成 / 清除（DEMO_BUSY）照常当错误提示。
   */
  async function seedDemoData(options: { append?: boolean } = {}): Promise<AiStudioSyncRun | 'exists' | null> {
    if (!published.value) {
      ElMessage.warning('先发布到系统，再生成演示数据');
      return null;
    }

    const before = (await fetchStudioPublishStatus(sessionId, 'demo').catch(() => null))?.run?.id ?? 0;
    let exists = false;

    const result = await guard('publishing', '生成演示数据失败', async () => {
      try {
        await seedStudioDemoData(sessionId, options);
      } catch (error) {
        if (aiErrorCode(error) === 'DEMO_EXISTS') {
          exists = true;
          return null;
        }
        throw error;
      }
      return { demo: await waitForDemoRun(before) };
    });

    if (exists) {
      await refreshDemoSummary();
      return 'exists';
    }
    if (!result) return null;

    reportDemoRun(result.demo);

    return result.demo;
  }

  /**
   * 一键清除演示数据。后端只按账本逐条核对后软删，真实数据碰不到；
   * 这里把明细说清楚：删了几条、几条本来就不在了、几条没删（核对不一致 / 上游报错）。
   */
  async function clearDemoData() {
    if (!published.value) {
      ElMessage.warning('这套系统还没有发布，没有演示数据可清');
      return null;
    }

    const result = await guard('publishing', '清除演示数据失败', async () => {
      progressText.value = '正在按账本逐条清除演示数据';
      return clearStudioDemoData(sessionId);
    });

    if (!result) return null;

    const parts: string[] = [];
    if (result.deleted > 0) parts.push(`已清除 ${result.deleted} 条`);
    if (result.gone > 0) parts.push(`${result.gone} 条此前已被删除`);
    if (result.mismatch > 0) parts.push(`${result.mismatch} 条核对不一致未删`);
    if (result.failed > 0) parts.push(`${result.failed} 条删除失败`);

    if (result.instances === 0 && result.remaining === 0) {
      ElMessage.info('账本里没有演示数据，什么都没动');
    } else if (result.remaining > 0) {
      ElMessage.warning(`${parts.join('，')}。没删掉的还留在账本里，可以稍后再清一次。`);
    } else {
      ElMessage.success(`${parts.join('，')}，真实数据未受影响，报表随后刷新`);
    }

    announce();
    void refreshDemoSummary();

    return result;
  }

  async function sync() {
    const local = turnState.beginLocal('sync', '正在同步改动');
    local.status('sync', '正在同步改动到系统');

    const result = await guard('syncing', '同步失败', async () => {
      const accepted = await syncStudio(sessionId);
      // 上次没完成、这次接着做：服务端说明一句
      if (accepted.message) local.status('sync', accepted.message);
      else if (accepted.run.resumed) local.status('sync', '接着上次没完成的同步往下做');
      const run = accepted.run.finished
        ? accepted.run
        : await waitForRun(accepted.run.id, '正在同步', (text) => local.status('sync', text));
      await reloadAll();
      local.status('sync', (run.errors ?? []).length ? '同步完成，有几处没落地' : '同步完成', 'done');
      return { run };
    }).finally(() => {
      local.done();
      turnState.reset(null);
    });

    if (!result) return null;

    const changes = result.run.changes ?? [];
    const errors = (result.run.errors ?? []).map((e) => e.message);

    announce();

    // 原子同步（契约 43 · 7）：退回了只发一条通知；没完成挂顶栏红条。老逻辑的「有改动没落地」弹窗不出
    const state = noteSyncRun(result.run);
    if (state === 'rolled_back' || state === 'incomplete') return result.run;

    // 出错才拦住人看。顺利的那些不该每改一句话就弹一次窗 ——「同步」是他
    // 说完那句话的必然后果，不是一件需要他确认的新事情
    if (errors.length) {
      lastSync.value = { changes, errors };
      ElMessage.warning('部分改动没能同步到系统，请查看变更清单');

      return result.run;
    }

    if (changes.length) {
      ElNotification({
        title: `已同步 ${changes.length} 处改动到系统`,
        message: changes.slice(0, 4).join('；') + (changes.length > 4 ? ' 等' : ''),
        type: 'success',
        duration: 4000,
        offset: 56,
      });
    }

    return result.run;
  }

  return {
    view,
    session,
    messages,
    activity,
    activityLabel,
    progressText,
    pipelineProgress,
    turn,
    lastItem,
    loadError,
    quotaBlocked,
    busy,
    stopping,
    stopped,
    lastSync,
    phase,
    published,
    hasUnpublishedChanges,
    publishGap,
    canModify,
    expert,
    canSwitchExpert,
    completeness,
    missingItems,
    selection,
    bootstrap,
    reloadAll,
    chooseExpert,
    runClarify,
    confirmClarify,
    adoptRecommended,
    askAgain,
    runOutline,
    replanOutline,
    confirmOutline,
    runPipeline,
    stop,
    autofix,
    fillMissing,
    setSelection,
    clearSelection,
    proposal,
    chat,
    modify,
    sendMessage,
    resend,
    discardLocal,
    retryLastTurn,
    canSend,
    viewOnly,
    locals,
    isBlank,
    thinkingBusy,
    skipThinking: turnState.skipThinking,
    agents,
    caps,
    attachments,
    draftAttachments,
    attachmentRules,
    uploads,
    research,
    addFiles,
    addPastedText,
    retryUpload,
    dropUpload,
    retryAttachment,
    removeAttachment,
    takePastedText,
    reloadContext,
    rename,
    actions,
    confirmAction,
    rejectAction,
    settledProposals,
    undoChange,
    answerProposal,
    acceptProposal,
    rejectProposal,
    editModeInfo,
    editModeValue,
    editModeSwitching,
    setEditMode,
    planSummary,
    planView,
    planPreview,
    openPlanPreview,
    closePlanPreview,
    loadPlanPreview,
    refineTarget,
    startRefine,
    refinePlan,
    resolvePlanItem,
    regeneratePlan,
    syncIncomplete,
    revert,
    fixReview,
    skipBroken,
    dismissReview,
    restoreReview,
    acceptExt,
    dismissExt,
    publish,
    sync,
    demoSummary,
    refreshDemoSummary,
    seedDemoData,
    clearDemoData,
  };
}

export type StudioApi = ReturnType<typeof useStudio>;
