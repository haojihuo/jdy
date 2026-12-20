import { computed, onBeforeUnmount, reactive, ref } from 'vue';
import {
  HS_PIPELINE_BUSY,
  HS_PM_BUSY,
  HS_PROTO_BUSY,
  type HsCompleteness,
  type HsPipelineStatus,
  type HsProtoStatus,
  type HsPmEvent,
  type HsPmMessage,
  type HsPmOverview,
  type HsPmSession,
  type HsPmStats,
  type HsPmStatus,
  type HsResearchCardView,
  fetchHsPm,
  fetchHsPmEvents,
  fetchHsPmMessages,
  fetchHsResearch,
} from '@/service/api/hardsys';

/**
 * 工作台的状态源：一次全量（/pm + /pm/messages + /pm/research），之后轮询 /pm/events?after= 做增量。
 * 没用 SSE 是为了不碰 nginx（红线），忙时 2s、闲时 6s。
 */

export interface HsLogLine {
  id: number;
  level: string;
  text: string;
  at: string | null;
}

const EMPTY_STATS: HsPmStats = {
  sources: 0,
  standards: 0,
  competitors: 0,
  practices: 0,
  searches: 0,
  reads: 0,
  questions: 0,
  answered: 0,
  thinking_ms: 0,
  prompt_tokens: 0,
  completion_tokens: 0,
  completeness: 0,
};

export function usePm(systemId: () => number) {
  const overview = ref<HsPmOverview | null>(null);
  const session = ref<HsPmSession | null>(null);
  const status = ref<HsPmStatus | null>(null);
  const stats = reactive<HsPmStats>({ ...EMPTY_STATS });
  const completeness = ref<HsCompleteness | null>(null);
  const messages = ref<HsPmMessage[]>([]);
  const cards = ref<HsResearchCardView[]>([]);
  const logs = ref<HsLogLine[]>([]);
  const lastEventId = ref(0);
  const loading = ref(false);
  const error = ref<string | null>(null);
  /** 右侧 Tab 需要刷新的信号：report / requirements / plan / prototype 的版本号，变了就重新拉 */
  const signals = reactive({ report: 0, requirements: 0, plan: 0, question: 0, prototype: 0, pipeline: 0 });
  /** 第 4 批：当前流水线的进度（来自 pipeline 事件） */
  const pipeline = reactive<{ id: number | null; version: number; status: HsPipelineStatus | null; step: string; stepStatus: string; progress: number | null; message: string; error: string | null; versionId: number | null }>({
    id: null,
    version: 0,
    status: null,
    step: '',
    stepStatus: '',
    progress: null,
    message: '',
    error: null,
    versionId: null,
  });
  /** 第 3 批：当前原型的进度（来自 prototype 事件） */
  const proto = reactive<{ id: number | null; version: number; status: string | null; step: string; progress: number | null; avg: number | null; error: string | null }>({
    id: null,
    version: 0,
    status: null,
    step: '',
    progress: null,
    avg: null,
    error: null,
  });

  const busy = computed(() => !!status.value && HS_PM_BUSY.includes(status.value));
  const protoBusy = computed(() => !!proto.status && HS_PROTO_BUSY.includes(proto.status as HsProtoStatus));
  const pipelineBusy = computed(() => !!pipeline.status && HS_PIPELINE_BUSY.includes(pipeline.status));
  const hasSession = computed(() => !!session.value);

  let timer: ReturnType<typeof setTimeout> | null = null;
  let polling = false;
  let disposed = false;

  function setStats(next: Partial<HsPmStats>) {
    Object.assign(stats, next);
  }

  function upsertCard(card: HsResearchCardView) {
    const i = cards.value.findIndex((c) => c.id === card.id);
    if (i >= 0) cards.value.splice(i, 1, { ...cards.value[i], ...card });
    else cards.value.push(card);
  }

  function applyEvent(e: HsPmEvent) {
    const p = e.payload as Record<string, any>;
    switch (e.type) {
      case 'status':
        status.value = p.status as HsPmStatus;
        if (session.value) session.value.status = p.status;
        break;
      case 'stats':
        setStats(p as Partial<HsPmStats>);
        break;
      case 'log':
        logs.value.push({ id: e.id, level: String(p.level ?? 'info'), text: String(p.text ?? ''), at: e.created_at });
        if (logs.value.length > 600) logs.value.splice(0, logs.value.length - 600);
        break;
      case 'message':
        if (!messages.value.some((m) => m.id === p.id)) {
          messages.value.push({
            id: Number(p.id),
            role: p.role,
            kind: p.kind,
            content: p.content ?? null,
            meta: p.meta ?? null,
            created_at: p.created_at ?? e.created_at,
          });
        }
        break;
      case 'research':
        if (p.card) upsertCard(p.card as HsResearchCardView);
        break;
      case 'report':
        signals.report += 1;
        if (overview.value) overview.value.report = { id: Number(p.id), version: Number(p.version) };
        break;
      case 'requirements':
        signals.requirements += 1;
        if (typeof p.completeness === 'number') {
          stats.completeness = p.completeness;
          if (completeness.value) completeness.value.completeness = p.completeness;
        }
        break;
      case 'question': {
        signals.question += 1;
        const m = messages.value.find((x) => x.kind === 'question' && x.meta?.question_id === p.question_id);
        if (m && m.meta) {
          m.meta = { ...m.meta, status: p.status, answer: p.answer ?? m.meta.answer };
        }
        break;
      }
      case 'plan':
        signals.plan += 1;
        break;
      case 'prototype': {
        const id = Number(p.id);
        // 只跟最新一版（版本号更大的覆盖旧的）
        if (proto.id === null || id >= proto.id) {
          proto.id = id;
          proto.version = Number(p.version ?? proto.version);
          proto.status = String(p.status ?? proto.status ?? '');
          if (typeof p.step === 'string') proto.step = p.step;
          if (typeof p.progress === 'number') proto.progress = p.progress;
          if (typeof p.avg === 'number') proto.avg = p.avg;
          proto.error = typeof p.error === 'string' ? p.error : null;
        }
        signals.prototype += 1;
        break;
      }
      case 'pipeline': {
        const id = Number(p.run_id);
        // 只跟最新一次 run
        if (pipeline.id === null || id >= pipeline.id) {
          pipeline.id = id;
          pipeline.version = Number(p.version ?? pipeline.version);
          if (typeof p.status === 'string') pipeline.status = p.status as HsPipelineStatus;
          if (typeof p.step === 'string') pipeline.step = p.step;
          pipeline.stepStatus = typeof p.step_status === 'string' ? p.step_status : '';
          if (typeof p.progress === 'number') pipeline.progress = p.progress;
          if (typeof p.message === 'string') pipeline.message = p.message;
          pipeline.error = typeof p.error === 'string' ? p.error : null;
          if (typeof p.version_id === 'number') pipeline.versionId = p.version_id;
        }
        signals.pipeline += 1;
        break;
      }
      default:
        break;
    }
  }

  async function loadAll() {
    loading.value = true;
    error.value = null;
    try {
      const ov = await fetchHsPm(systemId());
      overview.value = ov;
      session.value = ov.session;
      status.value = ov.session?.status ?? null;
      completeness.value = ov.completeness ?? null;
      if (ov.prototype) {
        proto.id = ov.prototype.id;
        proto.version = ov.prototype.version;
        proto.status = ov.prototype.status;
        proto.avg = ov.prototype.avg;
        proto.error = ov.prototype.error;
        proto.step = '';
        proto.progress = null;
      } else {
        Object.assign(proto, { id: null, version: 0, status: null, step: '', progress: null, avg: null, error: null });
      }
      signals.prototype += 1;
      if (ov.pipeline) {
        pipeline.id = ov.pipeline.id;
        pipeline.version = ov.pipeline.version;
        pipeline.status = ov.pipeline.status as HsPipelineStatus;
        pipeline.step = ov.pipeline.step;
        pipeline.stepStatus = '';
        pipeline.progress = null;
        pipeline.message = ov.pipeline.message ?? '';
        pipeline.error = ov.pipeline.error;
        pipeline.versionId = ov.current_version?.id ?? null;
      } else {
        Object.assign(pipeline, { id: null, version: 0, status: null, step: '', stepStatus: '', progress: null, message: '', error: null, versionId: null });
      }
      signals.pipeline += 1;
      if (ov.session) {
        setStats(ov.session.stats);
        lastEventId.value = ov.last_event_id ?? 0;
        const [m, r] = await Promise.all([fetchHsPmMessages(systemId()), fetchHsResearch(systemId())]);
        messages.value = m.items;
        cards.value = r.cards;
        // 日志只保留增量（历史日志从 last_event_id 之后开始），避免首屏拉几千条
        logs.value = [];
        signals.report += 1;
        signals.requirements += 1;
        signals.plan += 1;
      } else {
        messages.value = [];
        cards.value = [];
        logs.value = [];
        lastEventId.value = 0;
      }
    } catch (err) {
      error.value = (err as Error)?.message || '加载失败';
    } finally {
      loading.value = false;
    }
  }

  async function pollOnce() {
    if (polling || disposed || !session.value) return;
    polling = true;
    try {
      const r = await fetchHsPmEvents(systemId(), lastEventId.value);
      for (const e of r.items) applyEvent(e);
      if (r.items.length) lastEventId.value = r.last_event_id;
      status.value = r.status;
      if (session.value) session.value.status = r.status;
      setStats(r.stats);
    } catch {
      // 网络抖动：下次再试
    } finally {
      polling = false;
    }
  }

  function schedule() {
    if (disposed) return;
    if (timer) clearTimeout(timer);
    timer = setTimeout(async () => {
      await pollOnce();
      schedule();
    }, busy.value || protoBusy.value || pipelineBusy.value ? 2000 : 6000);
  }

  function start() {
    disposed = false;
    schedule();
  }

  function stop() {
    disposed = true;
    if (timer) clearTimeout(timer);
    timer = null;
  }

  /** 做了写操作后立刻拉一次，不用等下一个周期 */
  async function nudge() {
    await pollOnce();
    schedule();
  }

  onBeforeUnmount(stop);

  return {
    overview,
    session,
    status,
    stats,
    completeness,
    messages,
    cards,
    logs,
    lastEventId,
    loading,
    error,
    signals,
    busy,
    proto,
    protoBusy,
    pipeline,
    pipelineBusy,
    hasSession,
    loadAll,
    start,
    stop,
    nudge,
  };
}

export type PmState = ReturnType<typeof usePm>;
