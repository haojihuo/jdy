import { ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import {
  type PrintTemplateData,
  type PrintTemplateListItem,
  createPrintTemplate,
  deletePrintTemplate,
  getPrintTemplate,
  listPrintTemplates,
  peekPrintTemplateDetailCache,
  setDefaultPrintTemplate,
  updatePrintTemplate,
} from '@/views/form-print/service/print-template';
import * as printTemplateMock from '@/views/form-print/service/print-template-mock';
import * as printTemplateRemote from '@/views/form-print/service/print-template-remote';
import {
  canForceMockFallback,
  clearMockFallback,
  forceMockFallback,
  shouldUseMock,
} from '@/views/form-print/service/config';
import { apiErrorMessage } from '@/views/form-print/service/http';
import {
  isRequestTimeoutError,
  messagePrintTemplateListFailed,
} from '@/views/form-print/service/user-facing-messages';
import type { SubformRegionV2, TemplateData } from '../types';
import {
  SHEET_DEFAULTS,
  isLegacySubformRegion,
  makeCell,
  makeDefaultPaper,
  makeDefaultPrintOptions,
  makeSubformRegionId,
} from '../types';
import { validateBeforeSave } from '../utils/template-data-validate';
import {
  cloneTemplateKeepingImageRefs,
  expandTemplateFromHistory,
  hasUnresolvedHeavyDataTokens,
} from '../utils/history-image-stash';
import {
  type PlaceholderFieldSource,
  syncTemplateLabelsFromSchema,
} from '../utils/resolve-placeholder-binding';
import type { useSheetState } from './use-sheet-state';

/** 空白模板数据（新建用，避免直接拷贝当前画布导致「每个模板长一样」） */
export function createEmptyTemplateData(): TemplateData {
  return {
    cells: Array.from({ length: SHEET_DEFAULTS.rows }, () =>
      Array.from({ length: SHEET_DEFAULTS.cols }, () => makeCell()),
    ),
    rowHeights: Array.from({ length: SHEET_DEFAULTS.rows }, () => SHEET_DEFAULTS.defaultRowHeight),
    colWidths: Array.from({ length: SHEET_DEFAULTS.cols }, () => SHEET_DEFAULTS.defaultColWidth),
    merges: [],
    printOptions: makeDefaultPrintOptions(),
    paper: makeDefaultPaper(),
    repeatRows: [],
    pageHeader: undefined,
    pageFooter: undefined,
    subformRegions: [],
  };
}

export function useSheetPersist(
  sheet: ReturnType<typeof useSheetState>,
  systemId?: number,
  columnId?: number,
  /** 载入模板后按当前表单 schema 同步 {{占位}} / binding.fieldLabel（解决改名后进编辑器仍显示旧标题） */
  getFields?: () => PlaceholderFieldSource[] | null | undefined,
) {
  const loading = ref(false);
  const saving = ref(false);
  const templateId = ref<number | null>(null);
  const templateName = ref('默认模板');
  const templateList = ref<PrintTemplateListItem[]>([]);
  /** 相对上次成功保存是否有未落盘修改 */
  const dirty = ref(false);
  /** 最近一次成功同步到服务器的本地时间（展示用） */
  const lastSyncedAt = ref<number | null>(null);

  const storageKey = `print-tpl-${systemId ?? 0}-${columnId ?? 0}`;
  let autoSaveTimer: ReturnType<typeof setTimeout> | null = null;
  let lastAutoSaveFailureNoticeAt = 0;
  const AUTO_SAVE_PREF_KEY = 'print-template-autosave-enabled';
  const autoSaveEnabled = ref(
    (() => {
      try {
        const v = localStorage.getItem(AUTO_SAVE_PREF_KEY);
        if (v === null) return true;
        return v !== '0' && v !== 'false';
      } catch {
        return true;
      }
    })(),
  );
  let saveChain: Promise<void> = Promise.resolve();
  /** 已删除的模板 ID：队列中后续保存任务应跳过，避免删后复活 */
  const deletedTemplateIds = new Set<number>();
  /** 详情 404 / 文档缺失：列表里还有行但打不开，避免反复 GET */
  const missingDetailIds = new Set<number>();

  function missingStorageKey(): string {
    return `print-tpl-missing-v1-${systemId ?? 0}-${columnId ?? 0}`;
  }

  function restoreMissingDetailIds(): void {
    try {
      const raw = sessionStorage.getItem(missingStorageKey());
      if (!raw) return;
      const ids = JSON.parse(raw) as unknown;
      if (!Array.isArray(ids)) return;
      for (const id of ids) {
        const n = Number(id);
        if (Number.isFinite(n) && n > 0) missingDetailIds.add(n);
      }
    } catch {
      /* ignore */
    }
  }

  function persistMissingDetailIds(): void {
    try {
      sessionStorage.setItem(missingStorageKey(), JSON.stringify([...missingDetailIds]));
    } catch {
      /* ignore */
    }
  }

  function rememberMissingDetail(id: number): void {
    missingDetailIds.add(id);
    persistMissingDetailIds();
    // 失效 id 不要再作为「上次打开」优先打开
    try {
      if (readLastOpenedId() === id) {
        sessionStorage.removeItem(lastOpenedKey());
      }
    } catch {
      /* ignore */
    }
  }

  function forgetMissingDetail(id: number): void {
    missingDetailIds.delete(id);
    persistMissingDetailIds();
  }

  function dropMissingFromList(list: PrintTemplateListItem[]): PrintTemplateListItem[] {
    restoreMissingDetailIds();
    if (!missingDetailIds.size) return list;
    return list.filter((t) => !missingDetailIds.has(t.id));
  }

  function lastOpenedKey(): string {
    return `print-tpl-last-opened-v1-${systemId ?? 0}-${columnId ?? 0}`;
  }

  function readLastOpenedId(): number | null {
    try {
      const n = Number(sessionStorage.getItem(lastOpenedKey()));
      return Number.isFinite(n) && n > 0 ? n : null;
    } catch {
      return null;
    }
  }

  function writeLastOpenedId(id: number): void {
    try {
      sessionStorage.setItem(lastOpenedKey(), String(id));
    } catch {
      /* ignore */
    }
  }

  /** 详情 data 短缓存：重命名可免再 GET 整包（本地 PUT 仍要求带 data） */
  const detailDataCache = new Map<number, PrintTemplateData>();
  let listFetchedAt = 0;
  let listRefreshFailLogged = false;
  const LIST_TTL_MS = 20_000;
  /** 并发 refreshList 合并为一次请求，避免网关抖动时叠多个 25s 超时 */
  let listRefreshInflight: Promise<void> | null = null;
  /** 防止 Strict Mode / 快速进出页导致 loadDefault 并发，重复迁移出多条「默认模板」 */
  let loadDefaultInflight: Promise<void> | null = null;
  /**
   * 保存世代：手动保存会抬升，使队列里过期的 quiet 自动保存跳过 PUT，
   * 避免「自动保存还在写 + 再点保存」连打两次、按钮转很久。
   */
  let saveGeneration = 0;
  /** 离开打印页后禁止再弹保存类 Toast（异步保存可能晚于路由离开） */
  let sessionActive = true;

  function notifySuccess(message: string): void {
    if (!sessionActive) return;
    ElMessage.success(message);
  }

  function notifyWarning(message: string | { message: string; duration?: number }): void {
    if (!sessionActive) return;
    if (typeof message === 'string') ElMessage.warning(message);
    else ElMessage.warning(message);
  }

  function notifyError(message: string): void {
    if (!sessionActive) return;
    ElMessage.error(message);
  }

  function deepCloneTemplateData(data: PrintTemplateData): PrintTemplateData {
    // 详情缓存/模板切换不应 structuredClone 或 JSON.stringify 大图。
    return cloneTemplateKeepingImageRefs(
      data as unknown as TemplateData,
    ) as unknown as PrintTemplateData;
  }

  /** 对照底图仅编辑器可见，dataUrl 可达数 MB；上传时去掉，避免 PUT 极慢 */
  function stripReferenceBackgroundForCloud(data: PrintTemplateData): PrintTemplateData {
    const bg = data.referenceBackground;
    if (!bg?.dataUrl) return data;
    return {
      ...data,
      referenceBackground: {
        ...bg,
        dataUrl: '',
      },
    };
  }

  function migratedFlagKey(): string {
    return `print-tpl-migrated-v1-${systemId ?? 0}-${columnId ?? 0}`;
  }

  function markLocalDraftMigrated(): void {
    try {
      localStorage.setItem(migratedFlagKey(), '1');
    } catch {
      /* ignore */
    }
  }

  function hasLocalDraftMigrated(): boolean {
    try {
      return localStorage.getItem(migratedFlagKey()) === '1';
    } catch {
      return false;
    }
  }

  function cacheDetailData(
    id: number,
    data: PrintTemplateData,
    opts?: { alreadyCloned?: boolean },
  ): void {
    if (opts?.alreadyCloned) {
      detailDataCache.set(id, data);
      return;
    }
    try {
      detailDataCache.set(id, deepCloneTemplateData(data));
    } catch {
      detailDataCache.set(id, data);
    }
  }

  function patchListName(id: number, name: string): void {
    const item = templateList.value.find((t) => t.id === id);
    if (item) item.name = name;
  }

  function patchListDefault(id: number): void {
    for (const t of templateList.value) {
      t.is_default = t.id === id;
    }
  }

  function hasValidScope(): boolean {
    return (systemId ?? 0) > 0 && (columnId ?? 0) > 0;
  }

  function markDirty(): void {
    dirty.value = true;
  }

  function clearDirty(): void {
    dirty.value = false;
  }

  function cancelScheduledAutoSave(): void {
    if (autoSaveTimer) {
      clearTimeout(autoSaveTimer);
      autoSaveTimer = null;
    }
  }

  function disposePersistSession(): void {
    sessionActive = false;
    cancelScheduledAutoSave();
    saveGeneration += 1;
    try {
      ElMessage.closeAll();
    } catch {
      // ignore
    }
  }

  /**
   * 离开当前模板前：有未保存修改则询问是否保存。
   * @returns false 表示用户取消或保存失败，中止后续操作
   */
  async function confirmLeaveCurrent(opts?: { reason?: string }): Promise<boolean> {
    if (!dirty.value) return true;

    const reason = opts?.reason ?? '切换模板';
    try {
      await ElMessageBox.confirm(
        `「${templateName.value}」还有未保存的修改，${reason}前是否保存？`,
        '未保存的修改',
        {
          type: 'warning',
          distinguishCancelAndClose: true,
          confirmButtonText: '保存',
          cancelButtonText: '不保存',
          closeOnClickModal: false,
        },
      );
    } catch (action) {
      if (action === 'cancel') {
        clearDirty();
        cancelScheduledAutoSave();
        return true;
      }
      return false;
    }

    // 与工具栏「保存」同一路径：有转圈与失败提示；勿 quiet，否则失败像点了没反应
    try {
      return await save({ quiet: false });
    } catch {
      notifyError('保存失败，请稍后重试');
      return false;
    }
  }

  async function refreshList(opts?: { force?: boolean }): Promise<void> {
    if (!hasValidScope()) return;
    if (!opts?.force && templateList.value.length > 0 && Date.now() - listFetchedAt < LIST_TTL_MS) {
      return;
    }
    if (listRefreshInflight) {
      await listRefreshInflight;
      return;
    }

    const previous = templateList.value;
    listRefreshInflight = (async () => {
      try {
        const list = await listPrintTemplates(systemId!, columnId!);
        templateList.value = dropMissingFromList(list);
        listFetchedAt = Date.now();
        clearMockFallback();
        listRefreshFailLogged = false;
        // 不预取全部详情：坏模板（MySQL 有、Mongo 无）会刷一串 404
      } catch (e: unknown) {
        if (!listRefreshFailLogged) {
          console.warn('[Persist] refreshList failed:', e);
          listRefreshFailLogged = true;
        }
        // 远端失败 → 开发环境可临时 Mock；生产已登录禁止静默当生产存储
        if (!shouldUseMock() && canForceMockFallback()) {
          forceMockFallback();
          try {
            const mockList = await printTemplateMock.listPrintTemplates(systemId!, columnId!);
            // Mock 对本栏目为空时，不要冲掉刚才还能看到的远端列表
            if (mockList.length > 0 || previous.length === 0) {
              templateList.value = dropMissingFromList(mockList);
            } else {
              templateList.value = previous;
            }
            listFetchedAt = Date.now();
            notifyWarning({
              message:
                '打印模板服务暂不可用，模板暂存本机。修复后请点「重试连接远端」。预览「演示数据」仍可用。',
              duration: 6000,
            });
            return;
          } catch (mockErr: unknown) {
            console.warn('[Persist] mock refreshList failed:', mockErr);
          }
        }
        // 超时/瞬时失败：用 warning，不要红字「模板不可用」吓用户；有缓存列表则静默保留
        const notice = messagePrintTemplateListFailed(e, {
          productionNoLocal: !canForceMockFallback(),
        });
        if (previous.length > 0 && isRequestTimeoutError(e)) {
          // 已有列表时超时：静默保留，避免重复刷控制台
        } else {
          notifyWarning({ message: notice.message, duration: 5000 });
        }
        // 请求失败时保留上次列表，避免弹窗突然变成「共 0 个」
        templateList.value = previous;
      } finally {
        listRefreshInflight = null;
      }
    })();

    await listRefreshInflight;
  }

  /**
   * 清除强制 Mock，重新请求网关；成功则切回远端。
   */
  async function retryRemoteConnection(): Promise<boolean> {
    if (!hasValidScope()) {
      notifyWarning('缺少 systemId/columnId，无法连接打印服务');
      return false;
    }
    clearMockFallback();
    loading.value = true;
    try {
      const list = await printTemplateRemote.listPrintTemplates(systemId!, columnId!);
      templateList.value = list;
      notifySuccess('已连接打印模板服务');

      const currentId = templateId.value;
      if (currentId != null && list.some((t) => t.id === currentId)) {
        await loadById(currentId, { skipConfirm: true, quiet: true });
      } else {
        const target = list.find((t) => t.is_default) ?? list[0];
        if (target) {
          await loadById(target.id, { skipConfirm: true, quiet: true });
        } else {
          sheet.resetToEmpty();
          templateId.value = null;
          templateName.value = '默认模板';
          clearDirty();
        }
      }
      return true;
    } catch (e: unknown) {
      forceMockFallback();
      notifyError(`仍无法连接打印服务：${apiErrorMessage(e)}`);
      try {
        templateList.value = await printTemplateMock.listPrintTemplates(systemId!, columnId!);
      } catch {
        templateList.value = [];
      }
      return false;
    } finally {
      loading.value = false;
    }
  }

  async function loadDefault(): Promise<void> {
    if (loadDefaultInflight) {
      await loadDefaultInflight;
      return;
    }

    loadDefaultInflight = (async () => {
      if (!hasValidScope()) {
        loadFromLocalStorage();
        clearDirty();
        return;
      }

      loading.value = true;
      try {
        // 打开页必须打最新列表，避免 TTL/并发下误判「没有模板」又迁出一条
        await refreshList({ force: true });

        // 进入页优先打开「默认」模板；上次打开仅作回退（避免坏模板 id 挡住默认）
        const defaultTpl = templateList.value.find((t) => t.is_default);
        const lastId = readLastOpenedId();
        const lastTpl =
          lastId != null && !missingDetailIds.has(lastId)
            ? templateList.value.find((t) => t.id === lastId)
            : undefined;
        const target = defaultTpl ?? lastTpl ?? templateList.value[0];

        if (target) {
          // 最多试 2 个：默认 → 上次打开/另一条；禁止扫全表
          const candidates: typeof templateList.value = [target];
          const second =
            (lastTpl && lastTpl.id !== target.id ? lastTpl : null) ??
            templateList.value.find((t) => t.id !== target.id && !missingDetailIds.has(t.id)) ??
            null;
          if (second) candidates.push(second);

          let opened = false;
          for (const cand of candidates) {
            if (missingDetailIds.has(cand.id)) continue;
            const ok = await loadById(cand.id, { skipConfirm: true, quiet: true });
            if (ok) {
              opened = true;
              break;
            }
          }
          markLocalDraftMigrated();
          if (!opened) {
            // 有列表但全部打不开：保持空画布且不要带着失效 id 去保存
            sheet.resetToEmpty();
            templateId.value = null;
            templateName.value = target.name || '默认模板';
            clearDirty();
          }
        } else {
          const migrated = await tryMigrateFromLocalStorage();
          if (!migrated) {
            sheet.resetToEmpty();
            templateId.value = null;
            templateName.value = '默认模板';
          }
          clearDirty();
        }
      } catch (e: unknown) {
        console.warn('[Persist] loadDefault failed:', e);
        if (!shouldUseMock() && canForceMockFallback()) {
          forceMockFallback();
          notifyWarning('模板服务暂不可用，已临时改为仅存本机。可稍后「重试连接远端」。');
          try {
            await refreshList({ force: true });
            const target = templateList.value.find((t) => t.is_default) ?? templateList.value[0];
            if (target) {
              await loadById(target.id, { skipConfirm: true, quiet: true });
              return;
            }
          } catch {
            /* fall through */
          }
        } else if (!shouldUseMock() && !canForceMockFallback()) {
          const notice = messagePrintTemplateListFailed(e, { productionNoLocal: true });
          notifyWarning({ message: notice.message, duration: 5000 });
        }
        loadFromLocalStorage();
        clearDirty();
      } finally {
        loading.value = false;
      }
    })();

    try {
      await loadDefaultInflight;
    } finally {
      loadDefaultInflight = null;
    }
  }

  async function enqueueSaveTask<T>(task: () => Promise<T>): Promise<T> {
    let result!: T;
    let failed: unknown;
    const run = async () => {
      try {
        result = await task();
        failed = undefined;
      } catch (e) {
        failed = e;
      }
    };
    // 无论成功失败都接上链，避免一次异常/未捕获导致后续保存永久卡住
    saveChain = saveChain.then(run, run);
    await saveChain;
    if (failed !== undefined) throw failed;
    return result;
  }

  async function flushSave(): Promise<boolean> {
    cancelScheduledAutoSave();
    if (!hasValidScope() || !templateId.value) return true;
    if (!dirty.value) return true;
    return save({ quiet: true });
  }

  function applyLoadedTemplate(id: number, name: string, data: PrintTemplateData): void {
    const tplData = cloneTemplateKeepingImageRefs(
      data as unknown as TemplateData,
    ) as unknown as PrintTemplateData;
    migrateSubformRegions(tplData as unknown as Record<string, unknown>);
    templateId.value = id;
    templateName.value = name;
    deletedTemplateIds.delete(id);
    cacheDetailData(id, tplData);
    writeLastOpenedId(id);
    sheet.restoreData(tplData);
    // hydrate 之后立刻按 schema 同步标题；仅靠 fields watch 会因「字段先到、模板后到」漏同步
    const labelSynced = syncTemplateLabelsFromSchema(
      sheet.state.cells,
      sheet.state.subformRegions,
      getFields?.() ?? [],
    );
    clearDirty();
    if (labelSynced > 0) {
      markDirty();
      scheduleAutoSave();
    }
  }

  /** 后台刷新详情缓存，不打断当前画布；短缓存未过期则跳过，避免本地 3–6s 重复打详情 */
  function refreshDetailInBackground(id: number): void {
    if (missingDetailIds.has(id) || deletedTemplateIds.has(id)) return;
    if (peekPrintTemplateDetailCache(id, systemId)) return;
    void getPrintTemplate(id, systemId)
      .then((detail) => {
        if (detail?.data && typeof detail.data === 'object') {
          missingDetailIds.delete(id);
          forgetMissingDetail(id);
          cacheDetailData(id, detail.data);
        }
      })
      .catch((e: unknown) => {
        const status = (e as { response?: { status?: number } })?.response?.status;
        if (status === 404) {
          rememberMissingDetail(id);
          // 列表有元数据、Mongo 文档已丢：从侧栏列表摘掉，避免一直点开 404
          templateList.value = templateList.value.filter((t) => t.id !== id);
        }
      });
  }

  async function loadById(
    id: number,
    opts?: { skipConfirm?: boolean; quiet?: boolean },
  ): Promise<boolean> {
    if (!hasValidScope()) return false;

    // 已是当前打开的模板：不再重复拉详情（「打开此模板」点当前项时最卡）
    if (templateId.value === id) {
      return true;
    }

    if (missingDetailIds.has(id)) {
      if (!opts?.quiet) {
        notifyWarning('该模板数据已缺失，请选用其它模板或新建');
      }
      return false;
    }

    if (!opts?.skipConfirm) {
      const ok = await confirmLeaveCurrent({ reason: '切换模板' });
      if (!ok) return false;
    }

    cancelScheduledAutoSave();

    const listName = templateList.value.find((t) => t.id === id)?.name?.trim() || '打印模板';
    const cached = detailDataCache.get(id);
    if (cached) {
      const checked = validateBeforeSave(cached);
      if (!checked.ok) {
        detailDataCache.delete(id);
        if (!opts?.quiet) {
          notifyError(`缓存模板校验失败：${checked.errors[0] || '结构无效'}`);
        }
        // 清缓存后继续走远端 GET
      } else {
        if (checked.warnings.length && !opts?.quiet) {
          console.warn('[Persist] template warnings:', checked.warnings);
          const mergeWarns = checked.warnings.filter(
            (w) => w.includes('已移除') && w.includes('merges'),
          );
          if (mergeWarns.length) {
            notifyWarning(
              `已按较新合并保留，清理了 ${mergeWarns.length} 处交叉合并记录（旧模板兼容）`,
            );
          }
        }
        applyLoadedTemplate(id, listName, checked.data as PrintTemplateData);
        refreshDetailInBackground(id);
        return true;
      }
    }

    loading.value = true;
    try {
      const detail = await getPrintTemplate(id, systemId);
      // quiet 也校验：只是不弹 toast，避免坏结构进画布再被自动保存写回
      const checked = validateBeforeSave(detail.data);
      if (!checked.ok) {
        if (!opts?.quiet) {
          notifyError(`模板数据校验失败：${checked.errors[0] || '结构无效'}`);
        } else {
          console.warn(`[Persist] skip invalid template #${id}:`, checked.errors[0]);
        }
        return false;
      }
      if (checked.warnings.length && !opts?.quiet) {
        console.warn('[Persist] template warnings:', checked.warnings);
        const mergeWarns = checked.warnings.filter(
          (w) => w.includes('已移除') && w.includes('merges'),
        );
        if (mergeWarns.length) {
          notifyWarning(
            `已按较新合并保留，清理了 ${mergeWarns.length} 处交叉合并记录（旧模板兼容）`,
          );
        } else if (checked.warnings.length) {
          notifyWarning(checked.warnings[0]!);
        }
      }
      missingDetailIds.delete(id);
      forgetMissingDetail(id);
      applyLoadedTemplate(
        detail.template.id,
        detail.template.name || listName,
        checked.data as PrintTemplateData,
      );
      return true;
    } catch (e: any) {
      const status = e?.response?.status;
      if (status === 404) {
        rememberMissingDetail(id);
        templateList.value = templateList.value.filter((t) => t.id !== id);
        detailDataCache.delete(id);
        if (templateId.value === id) {
          templateId.value = null;
        }
        // 自动打开/探测坏模板时不弹黄条，避免页面还在加载就连弹提示
        if (!opts?.quiet) {
          notifyWarning(`模板「${listName}」在服务器上已不完整，已从列表移除`);
        } else {
          console.warn(`[Persist] skip broken template #${id} (${listName})`);
        }
      } else if (!opts?.quiet) {
        notifyError(`加载模板失败：${e?.response?.data?.message || e?.message || '未知错误'}`);
      }
      return false;
    } finally {
      loading.value = false;
    }
  }

  async function save(opts?: { quiet?: boolean; skipValidate?: boolean }): Promise<boolean> {
    // 点保存 / 自动保存触发时先清掉定时器，避免和队列里的请求打架
    cancelScheduledAutoSave();

    if (!hasValidScope()) {
      const ok = saveToLocalStorage();
      if (ok) {
        clearDirty();
        if (!opts?.quiet) notifySuccess('已保存到本地');
      } else if (!opts?.quiet) {
        notifyError('本地保存失败（存储已满或不可用）');
      }
      return ok;
    }

    const quiet = Boolean(opts?.quiet);
    // 自动保存：无脏数据直接跳过
    if (quiet && !dirty.value) return true;
    // 手动保存：自动保存刚写完且无新改动 → 不必再 PUT 一遍（体感「转很久」的主因之一）
    if (!quiet && templateId.value && !dirty.value) {
      notifySuccess('已是最新');
      return true;
    }

    // 入队前拍快照：切模板时画布会变，不能等队列跑起来再 clone
    const lockedId = templateId.value;
    const lockedName = templateName.value;
    if (lockedId != null && deletedTemplateIds.has(lockedId)) {
      return false;
    }

    const generation = ++saveGeneration;
    // cloneData 已深拷贝；勿再 JSON 拷一遍（含 base64 大图时很慢）
    const rawData = sheet.cloneData() as unknown as PrintTemplateData;
    // 自动保存也跑结构校验，避免把破坏性错误写到远端；完整提示仍留给手动保存
    const skipValidate = opts?.skipValidate === true;
    if (!skipValidate) {
      const checked = validateBeforeSave(rawData);
      if (!checked.ok) {
        // 本机仍落草稿，远端阻断
        saveToLocalStorage();
        if (!quiet) {
          notifyError(`保存前校验失败：${checked.errors[0] || '结构无效'}`);
        } else {
          const now = Date.now();
          if (now - lastAutoSaveFailureNoticeAt >= 10_000) {
            lastAutoSaveFailureNoticeAt = now;
            notifyWarning({
              message: `自动保存已跳过：${checked.errors[0] || '结构无效'}（本机草稿已保留）`,
              duration: 6000,
            });
          }
        }
        return false;
      }
      if (checked.warnings.length && !quiet) {
        console.warn('[Persist] save warnings:', checked.warnings);
      }
    }
    // 本机缓存保留完整画布（含对照底图）；上传云端时去掉底图 dataUrl，显著减小 PUT
    const data = rawData;
    if (lockedId) cacheDetailData(lockedId, data, { alreadyCloned: true });
    const cloudData = stripReferenceBackgroundForCloud(data);

    // 手动保存：入队前就亮转圈，避免队列排队时按钮无反馈
    if (!quiet) saving.value = true;

    return enqueueSaveTask(async () => {
      // 已被更新的保存请求取代（常见：自动保存排队后用户点了「保存模板」）
      if (quiet && generation !== saveGeneration) {
        return true;
      }
      if (!quiet) saving.value = true;
      try {
        if (lockedId) {
          await updatePrintTemplate(lockedId, { name: lockedName, data: cloudData }, systemId);
          cacheDetailData(lockedId, data, { alreadyCloned: true });
        } else {
          // 无 id：强制刷列表再同名 update，避免 TTL 内漏掉服务端已有同名模板而重复 create
          await refreshList({ force: true });
          if (generation !== saveGeneration && quiet) return true;
          const sameName = lockedName && templateList.value.find((t) => t.name === lockedName);
          if (sameName) {
            await updatePrintTemplate(sameName.id, { name: lockedName, data: cloudData }, systemId);
            if (templateId.value == null) templateId.value = sameName.id;
            cacheDetailData(sameName.id, data, { alreadyCloned: true });
          } else {
            const res = await createPrintTemplate({
              system_id: systemId!,
              column_id: columnId!,
              name: lockedName || '默认模板',
              data: cloudData,
            });
            if (templateId.value == null) templateId.value = res.id;
            if (templateId.value) cacheDetailData(templateId.value, data, { alreadyCloned: true });
            markLocalDraftMigrated();
          }
        }

        // 仅最新一代清 dirty，避免过期 quiet 把后续编辑标成已同步
        if (generation === saveGeneration) {
          clearDirty();
          lastSyncedAt.value = Date.now();
        }
        if (!quiet) {
          // 先结束转圈再 toast / 刷列表，避免列表慢时按钮一直 loading
          saving.value = false;
          notifySuccess('已保存到服务器');
          listFetchedAt = 0;
          void refreshList({ force: true });
        }
        return true;
      } catch (e: unknown) {
        const status = (e as { response?: { status?: number } })?.response?.status;
        const msg = apiErrorMessage(e);
        const localDraftSaved = quiet ? preserveFailedAutoSave() : false;
        if (status === 404 && lockedId) {
          // 模板已被删或 Mongo 文档缺失：清掉失效 id，避免自动保存/手动保存反复卡在同一错误
          if (templateId.value === lockedId) {
            templateId.value = null;
          }
          notifyError(
            `保存失败：模板 #${lockedId} 在服务器上不存在（可能已删）。请再点一次保存以新建，或从「我的模板」重新打开。`,
          );
        } else if (localDraftSaved) {
          // 自动保存失败已经落本机草稿，保留 dirty；不再额外弹红色错误提示。
        } else if (/timeout|超时|ECONNABORTED/i.test(msg)) {
          notifyError('保存超时，请稍后重试。当前画布仍可预览。');
        } else {
          notifyError(`保存失败：${msg}`);
        }
        return false;
      } finally {
        if (!quiet) saving.value = false;
      }
    });
  }

  async function saveAs(
    name: string,
    importData?: TemplateData | PrintTemplateData,
    opts?: { quiet?: boolean; successMessage?: string; skipConfirm?: boolean },
  ): Promise<number | null> {
    if (!hasValidScope()) return null;

    if (!opts?.skipConfirm) {
      const ok = await confirmLeaveCurrent({ reason: '创建新模板' });
      if (!ok) return null;
    }

    return enqueueSaveTask(async () => {
      saving.value = true;
      try {
        let data = cloneTemplateKeepingImageRefs(
          (importData ?? createEmptyTemplateData()) as unknown as TemplateData,
        ) as unknown as PrintTemplateData;
        if (importData) {
          const checked = validateBeforeSave(importData);
          if (!checked.ok) {
            notifyError(`模板校验失败：${checked.errors[0] || '结构无效'}`);
            return null;
          }
          data = cloneTemplateKeepingImageRefs(
            checked.data as unknown as TemplateData,
          ) as unknown as PrintTemplateData;
        }
        const res = await createPrintTemplate({
          system_id: systemId!,
          column_id: columnId!,
          name,
          data,
        });
        templateId.value = res.id;
        templateName.value = name;
        migrateSubformRegions(data);
        sheet.restoreData(data as unknown as TemplateData);
        clearDirty();
        lastSyncedAt.value = Date.now();
        if (!opts?.quiet) {
          saving.value = false;
          notifySuccess(opts?.successMessage ?? `已保存到「我的打印模板」：${name}`);
        }
        listFetchedAt = 0;
        void refreshList({ force: true });
        return res.id;
      } catch (e: unknown) {
        notifyError(`创建失败：${apiErrorMessage(e)}`);
        return null;
      } finally {
        saving.value = false;
      }
    });
  }

  async function remove(id: number): Promise<void> {
    if (!hasValidScope()) return;
    if (templateId.value === id) {
      cancelScheduledAutoSave();
    }
    // 与保存同一队列，避免自动保存在删除后把旧快照写回
    await enqueueSaveTask(async () => {
      try {
        deletedTemplateIds.add(id);
        await deletePrintTemplate(id, systemId);
        if (templateId.value === id) {
          templateId.value = null;
          templateName.value = '默认模板';
          sheet.resetToEmpty();
          clearDirty();
        }
        await refreshList();
        notifySuccess('已删除');
      } catch (e: any) {
        deletedTemplateIds.delete(id);
        notifyError(`删除失败：${e?.response?.data?.message || e?.message || '未知错误'}`);
      }
    });
  }

  async function markDefault(id: number): Promise<void> {
    if (!hasValidScope()) return;
    try {
      await setDefaultPrintTemplate(id, systemId);
      patchListDefault(id);
      listFetchedAt = 0;
      void refreshList({ force: true });
      notifySuccess('已设为默认');
    } catch (e: any) {
      notifyError(`操作失败：${e?.response?.data?.message || e?.message || '未知错误'}`);
    }
  }

  /** 仅改名称，不改画布数据 */
  async function rename(id: number, name: string): Promise<boolean> {
    if (!hasValidScope()) return false;
    const next = name.trim();
    if (!next) {
      notifyWarning('模板名称不能为空');
      return false;
    }
    if (next.length > 128) {
      notifyWarning('模板名称不能超过 128 个字符');
      return false;
    }
    return enqueueSaveTask(async () => {
      try {
        // print-service 的 PUT 要求带完整 data；优先用当前画布 / 详情缓存，避免再 GET 等 3～6 秒
        let data: PrintTemplateData | undefined;
        if (templateId.value === id) {
          data = sheet.cloneData() as PrintTemplateData;
          cacheDetailData(id, data, { alreadyCloned: true });
        } else {
          data = detailDataCache.get(id);
          if (!data) {
            const detail = await getPrintTemplate(id, systemId);
            if (!detail?.data || typeof detail.data !== 'object') {
              throw new Error('模板数据不存在，无法重命名');
            }
            data = detail.data;
            cacheDetailData(id, data);
          }
        }
        await updatePrintTemplate(id, { name: next, data }, systemId);
        if (templateId.value === id) {
          templateName.value = next;
        }
        patchListName(id, next);
        listFetchedAt = 0;
        void refreshList({ force: true });
        notifySuccess('已重命名');
        return true;
      } catch (e: any) {
        notifyError(`重命名失败：${apiErrorMessage(e)}`);
        return false;
      }
    });
  }

  function setAutoSaveEnabled(enabled: boolean): void {
    autoSaveEnabled.value = enabled;
    try {
      localStorage.setItem(AUTO_SAVE_PREF_KEY, enabled ? '1' : '0');
    } catch {
      // ignore
    }
    if (!enabled) {
      cancelScheduledAutoSave();
    }
  }

  function scheduleAutoSave(): void {
    markDirty();
    if (!autoSaveEnabled.value) return;
    cancelScheduledAutoSave();
    autoSaveTimer = setTimeout(() => {
      autoSaveTimer = null;
      if (hasValidScope() && templateId.value) {
        void save({ quiet: true });
      } else if (saveToLocalStorage()) {
        // 尚无云端模板 ID：只落本机草稿，保持 dirty，避免被当成「已同步」
      }
    }, 1200);
  }

  function reset(): void {
    cancelScheduledAutoSave();
    templateId.value = null;
    templateName.value = '默认模板';
    sheet.resetToEmpty();
    clearLocalStorage();
    clearDirty();
  }

  // ---------- localStorage fallback ----------

  function saveToLocalStorage(): boolean {
    try {
      // 历史栈 token 只存在当前 JS 进程，不能写入跨刷新草稿；草稿必须保存可独立恢复的完整图片。
      localStorage.setItem(storageKey, JSON.stringify(sheet.cloneData()));
      return true;
    } catch {
      return false;
    }
  }

  /** beforeunload 等同步路径：立刻写本机草稿，不依赖远端 PUT */
  function persistLocalDraftSync(): boolean {
    if (!dirty.value) return true;
    return saveToLocalStorage();
  }

  /**
   * 远端自动保存失败时仍保留当前画布，避免网关/Mongo 短暂抖动造成编辑内容丢失。
   * dirty 不在这里清除，等远端真正成功后再标记为已同步。
   */
  function preserveFailedAutoSave(): boolean {
    const ok = saveToLocalStorage();
    if (!ok) return false;
    const now = Date.now();
    // 自动保存可能连续失败，限频提示避免遮挡编辑器。
    if (now - lastAutoSaveFailureNoticeAt >= 10_000) {
      lastAutoSaveFailureNoticeAt = now;
      notifyWarning({
        message: '服务器暂时无法保存，当前修改已保留在本机草稿；连接恢复后请再次保存。',
        duration: 6000,
      });
    }
    return true;
  }

  function loadFromLocalStorage(): boolean {
    try {
      const raw = localStorage.getItem(storageKey);
      if (!raw) return false;
      const data = expandTemplateFromHistory(JSON.parse(raw) as TemplateData);
      if (hasUnresolvedHeavyDataTokens(data)) {
        // 兼容旧版本已经写入的、刷新后无法还原的历史 token，避免把 token 当图片地址继续保存。
        localStorage.removeItem(storageKey);
        return false;
      }
      migrateSubformRegions(data);
      sheet.restoreData(data);
      return true;
    } catch {
      return false;
    }
  }

  function clearLocalStorage(): void {
    localStorage.removeItem(storageKey);
  }

  async function tryMigrateFromLocalStorage(): Promise<boolean> {
    try {
      const raw = localStorage.getItem(storageKey);
      if (!raw) return false;

      // 本栏目曾经迁过：清掉残留草稿，禁止再次 create「默认模板」
      if (hasLocalDraftMigrated()) {
        localStorage.removeItem(storageKey);
        return false;
      }

      // 再确认远端/Mock 列表确实为空，避免并发下误建
      await refreshList({ force: true });
      if (templateList.value.length > 0) {
        localStorage.removeItem(storageKey);
        const target = templateList.value.find((t) => t.is_default) ?? templateList.value[0]!;
        await loadById(target.id, { skipConfirm: true, quiet: true });
        markLocalDraftMigrated();
        return true;
      }

      const data = expandTemplateFromHistory(JSON.parse(raw) as TemplateData);
      if (hasUnresolvedHeavyDataTokens(data)) {
        localStorage.removeItem(storageKey);
        return false;
      }
      migrateSubformRegions(data);
      sheet.restoreData(data);

      const res = await createPrintTemplate({
        system_id: systemId!,
        column_id: columnId!,
        name: '默认模板',
        data: data as unknown as PrintTemplateData,
      });

      templateId.value = res.id;
      templateName.value = '默认模板';
      localStorage.removeItem(storageKey);
      markLocalDraftMigrated();
      await refreshList({ force: true });
      clearDirty();
      return true;
    } catch {
      return false;
    }
  }

  function migrateSubformRegions(data: any): void {
    if (!data.subformRegions?.length) return;
    const migrated: SubformRegionV2[] = [];
    for (const sr of data.subformRegions) {
      if (!isLegacySubformRegion(sr)) {
        const v2 = sr as SubformRegionV2;
        if (!v2.dataRangeMode) v2.dataRangeMode = 'all';
        if (!v2.pageBreakMode) v2.pageBreakMode = 'auto';
        if (v2.repeatHeaderOnNewPage === undefined) v2.repeatHeaderOnNewPage = true;
        if (v2.preventRowSplit === undefined) v2.preventRowSplit = true;

        // 修复旧模板子表硬编码宽高（100/28）→ 继承主表对应位置
        const mainColWidths = data.colWidths as number[] | undefined;
        const mainRowHeights = data.rowHeights as number[] | undefined;
        if (v2.colWidths?.every((w) => w === 100) && mainColWidths) {
          v2.colWidths = Array.from(
            { length: v2.spanCols },
            (_, j) => mainColWidths[v2.anchorCol + j] ?? 80,
          );
        }
        if (v2.rowHeights?.every((h) => h === 28) && mainRowHeights) {
          v2.rowHeights = Array.from(
            { length: v2.spanRows },
            (_, i) => mainRowHeights[v2.anchorRow + i] ?? 24,
          );
        }

        migrated.push(v2);
        continue;
      }
      const legacy = sr as {
        subformFieldCode: string;
        subformLabel: string;
        headerRowIndex?: number;
        dataRowRange: { start: number; end: number };
        columnRange: { start: number; end: number };
      };
      const spanRows = legacy.dataRowRange.end - legacy.dataRowRange.start + 1;
      const spanCols = legacy.columnRange.end - legacy.columnRange.start + 1;
      migrated.push({
        id: makeSubformRegionId(),
        mode: 'single',
        displayDirection: 'row',
        showHeaders: false,
        tables: [
          {
            subformFieldId: legacy.subformFieldCode,
            subformFieldCode: legacy.subformFieldCode,
            subformLabel: legacy.subformLabel,
            isPrimary: true,
          },
        ],
        cells: Array.from({ length: spanRows }, () =>
          Array.from({ length: spanCols }, () => makeCell()),
        ),
        rowHeights: Array(spanRows).fill(24),
        colWidths: Array(spanCols).fill(80),
        merges: [],
        anchorRow: legacy.dataRowRange.start,
        anchorCol: legacy.columnRange.start,
        spanRows,
        spanCols,
        dataRangeMode: 'all',
        pageBreakMode: 'auto',
        repeatHeaderOnNewPage: true,
        preventRowSplit: true,
      });
    }
    data.subformRegions = migrated;
  }

  return {
    loading,
    saving,
    dirty,
    lastSyncedAt,
    templateId,
    templateName,
    templateList,
    loadDefault,
    loadById,
    save,
    saveAs,
    remove,
    markDefault,
    rename,
    scheduleAutoSave,
    cancelScheduledAutoSave,
    disposePersistSession,
    autoSaveEnabled,
    setAutoSaveEnabled,
    flushSave,
    persistLocalDraftSync,
    confirmLeaveCurrent,
    markDirty,
    clearDirty,
    reset,
    refreshList,
    retryRemoteConnection,
    migrateSubformRegions,
  };
}
