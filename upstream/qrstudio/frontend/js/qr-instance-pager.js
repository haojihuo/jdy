/** 实例弹窗：接口按 100 条一批，页面按 10 条展示。缓存只留在当前弹窗会话里。 */

export const QR_INSTANCE_PAGE_SIZE = 10;
export const QR_INSTANCE_BATCH_SIZE = 100;

const PAGES_PER_BATCH = QR_INSTANCE_BATCH_SIZE / QR_INSTANCE_PAGE_SIZE;

export function qrInstanceBatchOf(page) {
  return Math.floor((Math.max(1, page) - 1) / PAGES_PER_BATCH) + 1;
}

export function qrInstanceLastBatch(total) {
  const count = Number(total) || 0;
  if (count <= 0) return 1;
  return Math.ceil(count / QR_INSTANCE_BATCH_SIZE);
}

function pageSlice(items, page) {
  const offset = ((Math.max(1, page) - 1) % PAGES_PER_BATCH) * QR_INSTANCE_PAGE_SIZE;
  return (items || []).slice(offset, offset + QR_INSTANCE_PAGE_SIZE);
}

function isAbort(error) {
  return error?.name === "AbortError";
}

/**
 * @param {{
 *   fetchBatch: (configId: string, batch: number, ctx: { signal: AbortSignal }) => Promise<{items: any[], total: number}>,
 *   fetchSummary?: (configId: string, ctx: { signal: AbortSignal }) => Promise<{items: any[], total: number}>,
 *   onChange?: (snapshot: object) => void
 * }} options
 */
export function createQrInstancePager({ fetchBatch, fetchSummary, onChange }) {
  let summarySession = 0;
  let summaryAbort = null;
  let summary = null;
  let viewSession = 0;
  let view = null;

  function abortRequest(controller) {
    if (!controller) return;
    controller.aborted = true;
    controller.abort?.();
  }

  function abortInflight() {
    if (!view?.inflight) return;
    abortRequest(view.inflight);
    view.inflight = null;
  }

  function trimAheadRequests() {
    if (!view?.inflight) return;
    const currentBatch = qrInstanceBatchOf(view.page);
    const allowed = currentBatch + 1;
    if (view.inflight.batch !== currentBatch && view.inflight.batch !== allowed) {
      abortInflight();
    }
  }

  function snapshot() {
    if (!view) return null;
    const batch = qrInstanceBatchOf(view.page);
    const cached = view.batches.get(batch);
    return {
      configId: view.configId,
      page: view.page,
      total: view.total,
      totalKnown: Number.isFinite(view.total),
      loading: view.loading,
      error: view.error,
      pageItems: view.loading || view.error ? [] : pageSlice(cached, view.page)
    };
  }

  function emit() {
    const shown = snapshot();
    if (shown && onChange) onChange(shown);
    return shown;
  }

  function schedulePreload() {
    if (!view || view.loading || view.error) return;
    const next = qrInstanceBatchOf(view.page) + 1;
    if (next > qrInstanceLastBatch(view.total)) return;
    if (view.batches.has(next) || view.inflight) return;
    void ensureBatch(next, "preload");
  }

  function ensureBatch(batch, reason) {
    const current = view;
    if (!current) return Promise.resolve({ aborted: true });
    if (current.batches.has(batch)) {
      return Promise.resolve({ ok: true, items: current.batches.get(batch) });
    }
    if (current.inflight && current.inflight.batch === batch) {
      if (reason === "user") current.inflight.reason = "user";
      return current.inflight.promise;
    }
    if (reason === "preload" && current.inflight) return Promise.resolve({ aborted: true });
    if (reason === "user") abortInflight();

    const controller = new AbortController();
    const entry = {
      batch,
      reason,
      aborted: false,
      abort: () => controller.abort()
    };
    let request;
    try {
      request = fetchBatch(current.configId, batch, { signal: controller.signal });
    } catch (error) {
      request = Promise.reject(error);
    }
    const promise = Promise.resolve(request)
      .then(result => {
        if (entry.aborted || current.session !== viewSession || view !== current) return { aborted: true };
        const items = Array.isArray(result?.items) ? result.items : [];
        current.batches.set(batch, items);
        const total = Number(result?.total);
        if (Number.isFinite(total) && total >= 0) current.total = total;
        return { ok: true, items };
      })
      .catch(error => {
        if (entry.aborted || isAbort(error) || current.session !== viewSession || view !== current) {
          return { aborted: true };
        }
        const message = error?.message || "加载二维码实例失败";
        if (entry.reason === "user") current.lastError = message;
        return { ok: false, error: message, preload: entry.reason === "preload" };
      })
      .finally(() => {
        if (current.inflight === entry) current.inflight = null;
      });
    entry.promise = promise;
    current.inflight = entry;
    return promise;
  }

  async function showPage(page) {
    const current = view;
    if (!current) return { ignored: true };
    current.page = page;
    const batch = qrInstanceBatchOf(page);
    if (current.batches.has(batch)) {
      current.loading = false;
      current.error = "";
      trimAheadRequests();
      const shown = emit();
      schedulePreload();
      return shown;
    }
    current.loading = true;
    current.error = "";
    emit();
    const result = await ensureBatch(batch, "user");
    if (!view || current !== view || current.session !== viewSession || current.page !== page) {
      return { ignored: true };
    }
    if (!result || result.aborted) return { ignored: true };
    current.loading = false;
    if (!result.ok) {
      current.error = result.error || current.lastError || "加载二维码实例失败";
      return emit();
    }
    current.error = "";
    const shown = emit();
    schedulePreload();
    return shown;
  }

  return {
    async loadSummary(configId) {
      abortRequest(summaryAbort);
      const controller = new AbortController();
      summaryAbort = controller;
      const session = ++summarySession;
      viewSession += 1;
      abortInflight();
      view = null;
      summary = null;
      try {
        const loader = fetchSummary || ((id, ctx) => fetchBatch(id, 1, ctx));
        const result = await loader(configId, { signal: controller.signal });
        if (session !== summarySession || controller.signal.aborted) return { ignored: true };
        const items = Array.isArray(result?.items) ? result.items : [];
        const total = Number(result?.total);
        const knownTotal = Number.isFinite(total) && total >= 0 ? total : 0;
        const single = knownTotal === 1 && items.length === 1 ? items[0] : null;
        summary = { configId: String(configId), total: knownTotal, error: "", single };
        return { total: knownTotal, single, error: "" };
      } catch (error) {
        if (session !== summarySession || controller.signal.aborted || isAbort(error)) return { ignored: true };
        const message = error?.message || "加载二维码实例失败";
        summary = { configId: String(configId), total: 0, error: message, single: null };
        return { total: 0, single: null, error: message };
      }
    },

    async open(configId) {
      viewSession += 1;
      abortInflight();
      const id = String(configId);
      view = {
        session: viewSession,
        configId: id,
        total: null,
        page: 1,
        batches: new Map(),
        inflight: null,
        loading: false,
        error: "",
        lastError: ""
      };
      return showPage(1);
    },

    goTo(page) {
      return showPage(page);
    },

    close() {
      viewSession += 1;
      abortInflight();
      view = null;
    },

    clearAll() {
      abortRequest(summaryAbort);
      summaryAbort = null;
      summarySession += 1;
      summary = null;
      this.close();
    },

    snapshot
  };
}
