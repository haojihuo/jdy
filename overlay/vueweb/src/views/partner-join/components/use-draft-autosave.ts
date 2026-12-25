import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { onBeforeRouteLeave, onBeforeRouteUpdate } from 'vue-router';
import { ElMessage, ElMessageBox } from 'element-plus';
import {
  PartnerFlowError,
  fetchNodePage,
  newIdempotencyKey,
  partnerErrorText,
  saveNodeDraft,
  saveNodeDraftOnExit,
} from '@/service/api/partner-flow';

/**
 * 入驻申请的自动保存：停手 3 秒、一直在输入时每 15 秒、切步骤 / 离开页面前各存一次。
 *
 * 规矩：
 *   - 只有后端回了「存好了」才显示已保存；没网、超时、登录失效都明说没存上，并自动重试；
 *   - 后端按版本号（rev）判断有没有别人先存过，被拒就停下来让人选，不自动覆盖；
 *   - 内容只在内存和后端，不写浏览器本地（里面有联系方式、证照）。
 */
export type DraftState = 'idle' | 'dirty' | 'saving' | 'saved' | 'offline' | 'failed' | 'conflict' | 'closed';

export interface DraftDiff {
  label: string;
  mine: string;
  theirs: string;
}

const IDLE_MS = 3_000;
const MAX_WAIT_MS = 15_000;
const RETRY_MS = [5_000, 15_000, 30_000, 60_000];

/** 当前打开的那个可填写页面；申请详情页的「刷新」等操作先问它存好没有 */
let active: { leave: () => Promise<boolean> } | null = null;
export async function leaveDraft(): Promise<boolean> {
  return active ? active.leave() : true;
}

interface Options {
  no: string;
  page: Api.PartnerFlow.NodePage;
  enabled: boolean;
  payload: () => Record<string, unknown>;
  /** 把另一份内容填进页面（选「用对方的」时） */
  apply: (data: Record<string, any>) => void;
  /** 拆成「名称 → 显示文字」，对比两份内容用 */
  describe: (data: Record<string, any>) => Record<string, string>;
  /** 有文件正在上传 */
  uploading?: () => boolean;
}

export function useDraftAutosave(o: Options) {
  const runId = o.page.run_id;
  const clientId = newIdempotencyKey();
  const text = () => JSON.stringify(o.payload());

  let rev = o.page.rev;
  let saved = text();
  let running: Promise<boolean> | null = null;
  let idle: ReturnType<typeof setTimeout> | null = null;
  let retry: ReturnType<typeof setTimeout> | null = null;
  let tries = 0;
  let dirtySince = 0;
  let stopped = !o.enabled;

  const state = ref<DraftState>(o.page.draft_saved_at ? 'saved' : 'idle');
  const savedAt = ref<string | null>(o.page.draft_saved_at ?? null);
  /** 打开页面时就有的旧草稿，和本次刚存的说法不同 */
  const fresh = ref(false);
  const reason = ref('');
  const other = ref<{ by: string | null; at: string | null }>({ by: null, at: null });
  const diffs = ref<DraftDiff[]>([]);
  const comparing = ref(false);
  let theirs: Api.PartnerFlow.NodePage | null = null;

  const dirty = () => !stopped && text() !== saved;
  const blocked = () => state.value === 'conflict' || state.value === 'closed';

  function clearTimers() {
    if (idle) clearTimeout(idle);
    if (retry) clearTimeout(retry);
    idle = null;
    retry = null;
  }

  function schedule() {
    if (stopped || blocked()) return;
    if (!dirty()) return;
    if (!dirtySince) dirtySince = Date.now();
    if (state.value === 'idle' || state.value === 'saved') state.value = 'dirty';
    if (idle) clearTimeout(idle);
    idle = setTimeout(() => void flush(), Math.max(0, Math.min(IDLE_MS, dirtySince + MAX_WAIT_MS - Date.now())));
  }

  /** 返回 true = 已停下（冲突 / 不能再办），不用重试 */
  function onError(e: unknown) {
    const err = e instanceof PartnerFlowError ? e : null;
    if (err?.code === 'STATE_CONFLICT' && (err.data as { state?: string } | null)?.state === 'STALE_REV') {
      state.value = 'conflict';
      other.value = { by: null, at: ((err.data as { saved_at?: string | null }).saved_at ?? null) as string | null };
      void loadTheirs();
      return;
    }
    if (err && (err.code === 'STATE_CONFLICT' || err.status === 403 || err.status === 404)) {
      state.value = 'closed';
      reason.value = err.code === 'STATE_CONFLICT' ? '这一步已经被提交，或申请状态变了' : partnerErrorText(err, '没有办理权限');
      return;
    }
    const status = err?.status ?? (e as { response?: { status?: number } } | null)?.response?.status;
    if (!status) {
      state.value = 'offline';
      reason.value = '';
    } else {
      state.value = 'failed';
      reason.value = status === 401 ? '登录已失效，请在新标签页重新登录后点「重试」' : partnerErrorText(e, '服务器没有响应');
    }
    if (retry) clearTimeout(retry);
    retry = setTimeout(() => void flush(), RETRY_MS[Math.min(tries, RETRY_MS.length - 1)]);
    tries += 1;
  }

  async function run(): Promise<boolean> {
    clearTimers();
    // 存的过程中又改了，就接着存，直到和页面一致
    while (dirty()) {
      if (blocked()) return false;
      const snap = text();
      dirtySince = 0;
      state.value = 'saving';
      try {
        const r = await saveNodeDraft(o.no, runId, JSON.parse(snap), rev, clientId);
        rev = r?.rev ?? rev;
        saved = snap;
        tries = 0;
        fresh.value = true;
        savedAt.value = r?.saved_at ?? null;
      } catch (e) {
        onError(e);
        return false;
      }
    }
    // 改了又改回去：没有新东西要存，状态回到原来的
    if (!stopped && !blocked()) state.value = fresh.value || savedAt.value ? 'saved' : 'idle';
    return !blocked();
  }

  /** 立刻存；返回 true = 页面内容和后端一致 */
  async function flush(): Promise<boolean> {
    if (stopped) return true;
    if (running) {
      await running;
      return dirty() ? flush0() : !blocked();
    }
    return flush0();
  }
  function flush0(): Promise<boolean> {
    if (blocked()) return Promise.resolve(false);
    if (!running) {
      running = run().finally(() => {
        running = null;
      });
    }
    return running;
  }

  // ---------------- 两个人同时填 ----------------

  async function loadTheirs() {
    comparing.value = true;
    try {
      const p = await fetchNodePage(o.no, runId);
      if (!p.editable) {
        state.value = 'closed';
        reason.value = '这一步已经被提交，或申请状态变了';
        return;
      }
      theirs = p;
      other.value = { by: p.draft_saved_by ?? null, at: p.draft_saved_at ?? other.value.at };
      const a = o.describe(o.payload());
      const b = o.describe((p.data ?? {}) as Record<string, any>);
      diffs.value = [...new Set([...Object.keys(a), ...Object.keys(b)])]
        .filter((k) => (a[k] ?? '') !== (b[k] ?? ''))
        .map((k) => ({ label: k, mine: a[k] || '（空）', theirs: b[k] || '（空）' }));
      reason.value = '';
    } catch (e) {
      theirs = null;
      reason.value = partnerErrorText(e, '对方保存的内容没有取到');
    } finally {
      comparing.value = false;
    }
  }

  async function useTheirs() {
    if (!theirs) return;
    rev = theirs.rev;
    o.apply((theirs.data ?? {}) as Record<string, any>);
    await nextTick();
    saved = text();
    savedAt.value = theirs.draft_saved_at ?? null;
    fresh.value = false;
    state.value = 'saved';
  }

  /** 看过对方的内容后明确覆盖；这中间又有人存过的话，后端还会再拒一次 */
  async function useMine() {
    if (!theirs) return;
    rev = theirs.rev;
    saved = '';
    state.value = 'dirty';
    await flush();
  }

  // ---------------- 离开 ----------------

  async function leave(): Promise<boolean> {
    if (stopped) return true;
    if (o.uploading?.()) {
      if (!(await ask('文件还在上传，现在离开这个文件就没有了。', '等上传完', '仍然离开'))) return false;
    }
    if (await flush()) return true;
    if (!dirty() && state.value !== 'conflict') return true;
    if (!(await ask('你刚才填的内容还没有保存上，现在离开会丢失。', '留在这里', '仍然离开'))) return false;
    stop();
    return true;
  }

  async function ask(msg: string, stay: string, go: string): Promise<boolean> {
    try {
      await ElMessageBox.confirm(msg, '内容还没保存', { confirmButtonText: go, cancelButtonText: stay, type: 'warning', closeOnClickModal: false });
      return true;
    } catch {
      return false;
    }
  }

  function stop() {
    stopped = true;
    clearTimers();
  }

  /** 提交前先把草稿存平，拿到最新版本号；存不上就不提交 */
  async function beforeSubmit(): Promise<{ ok: boolean; rev: number | undefined }> {
    if (o.uploading?.()) {
      ElMessage.warning('文件还在上传，请等上传完再提交');
      return { ok: false, rev };
    }
    if (await flush()) return { ok: true, rev };
    ElMessage.warning(state.value === 'conflict' ? '这份申请刚被别人改过，请先选用哪一份' : '内容还没有保存上，请稍后再提交');
    return { ok: false, rev };
  }

  /** 提交时被告知版本不对（有人刚存过）：转到「选哪一份」；返回 true = 已处理 */
  function submitFailed(e: unknown): boolean {
    if (!(e instanceof PartnerFlowError) || e.code !== 'STATE_CONFLICT' || !o.enabled) return false;
    onError(e);
    return blocked();
  }

  const onVisible = () => {
    if (document.visibilityState === 'hidden' && dirty()) void flush();
  };
  const onOnline = () => {
    if (dirty()) void flush();
  };
  const onUnload = (e: BeforeUnloadEvent) => {
    if (!dirty() && !o.uploading?.()) return;
    void flush();
    e.preventDefault();
    e.returnValue = '';
  };
  // 真的要关了：请求交给浏览器在后台发完。发没发成看不到，所以前面已经弹过「离开网站？」
  const onHide = () => {
    if (dirty() && !blocked()) saveNodeDraftOnExit(o.no, runId, o.payload(), rev, clientId);
  };

  onMounted(async () => {
    active = handle;
    if (!o.enabled) return;
    // 有些输入组件一挂上就把空值规整一下，这不算用户改的
    await nextTick();
    if (state.value === 'idle' || state.value === 'saved') saved = text();
    document.addEventListener('visibilitychange', onVisible);
    window.addEventListener('online', onOnline);
    window.addEventListener('beforeunload', onUnload);
    window.addEventListener('pagehide', onHide);
  });
  watch(text, schedule);
  onBeforeRouteLeave(() => leave());
  onBeforeRouteUpdate(() => leave());

  onBeforeUnmount(() => {
    document.removeEventListener('visibilitychange', onVisible);
    window.removeEventListener('online', onOnline);
    window.removeEventListener('beforeunload', onUnload);
    window.removeEventListener('pagehide', onHide);
    if (active === handle) active = null;
    // 正常离开前已经存过；没走到离开检查的（例如整块被换掉）在这里补一次，存不上要说
    if (dirty()) {
      void flush().then((ok) => {
        stop();
        if (!ok) ElMessage.error({ message: '入驻申请里刚填的内容没有保存上，请回去检查', duration: 8000, showClose: true });
      });
    } else clearTimers();
  });

  const handle = { leave };
  return {
    state,
    savedAt,
    fresh,
    reason,
    other,
    diffs,
    comparing,
    canChoose: computed(() => state.value === 'conflict' && !comparing.value && !reason.value),
    flush,
    loadTheirs,
    useTheirs,
    useMine,
    beforeSubmit,
    submitFailed,
    stop,
  };
}

export type DraftAutosave = ReturnType<typeof useDraftAutosave>;
