import { type InjectionKey, computed, ref, shallowRef } from 'vue';
import {
  type CustomPageBuildError,
  type CustomPageDetail,
  CustomPageError,
  type CustomPageManifest,
  type CustomPageManifestError,
  type CustomPageSourceField,
  type CustomPageVersionDetail,
  type CustomPageVersionDto,
  createCustomPage,
  fetchCustomPage,
  fetchCustomPageCatalogSource,
  fetchCustomPageVersion,
  fetchCustomPageVersions,
  publishCustomPage,
  saveCustomPageVersion,
  unpublishCustomPage,
} from '@/service/api/custom-page';
import { describeManifest, formColumnsOf } from './manifest-words';
import { STARTER_MANIFEST, starterSource } from './starter';

/**
 * 设计工作台的状态：这个栏目的页面、它的各个版本、正在改的那一份（清单 + 源码）。
 *
 * 一版 = 一份数据清单 + 一个 Vue 单文件，两样一起存、一起编译。「代码」「清单」两个页签改的是同一份草稿，
 * 存的时候两样都带上。助手存的版本和人存的版本在同一条线上，谁后存谁就是最新。
 */

export type StudioTab = 'preview' | 'plan' | 'manifest' | 'code' | 'versions';
export type StudioPhase = 'loading' | 'ready' | 'denied' | 'invalid' | 'error';

export interface SaveOutcome {
  /** saved = 存下了（编译过没过看 built）；manifest = 清单不对没存；failed = 别的原因没存 */
  result: 'saved' | 'manifest' | 'failed';
  built: boolean;
  version: CustomPageVersionDetail | null;
  message: string;
}

function pretty(manifest: CustomPageManifest | null | undefined): string {
  return `${JSON.stringify(manifest ?? { sources: [] }, null, 2)}\n`;
}

function messageOf(error: unknown, fallback: string): string {
  return error instanceof CustomPageError ? error.message : fallback;
}

export function useStudio(input: { systemId: () => number; columnId: () => number; columnName: () => string }) {
  const phase = ref<StudioPhase>('loading');
  const phaseMessage = ref('');
  const page = ref<CustomPageDetail | null>(null);
  const versions = ref<CustomPageVersionDto[]>([]);
  /** 最新一版（带清单和源码）；一版都没有是 null */
  const head = shallowRef<CustomPageVersionDetail | null>(null);

  const codeDraft = ref('');
  const manifestDraft = ref('');
  const codeBase = ref('');
  const manifestBase = ref('');
  const saving = ref(false);
  /** 上一次存的时候服务端说清单哪里不对 */
  const manifestErrors = ref<CustomPageManifestError[]>([]);

  const activeTab = ref<StudioTab>('preview');
  /** 预览里看的是哪一版；null = 最新一版 */
  const viewingId = ref<number | null>(null);
  /** 加一就让预览重新打开 */
  const previewNonce = ref(0);
  /** 让代码页跳到第几行 */
  const jump = ref<{ line: number; column: number; nonce: number } | null>(null);
  /** 助手正在干活：这时不让手改，免得两边各存各的 */
  const assistantBusy = ref(false);

  const catalog = shallowRef(new Map<number, CustomPageSourceField[]>());
  const catalogAsked = new Set<number>();

  const codeDirty = computed(() => codeDraft.value !== codeBase.value);
  const manifestDirty = computed(() => manifestDraft.value !== manifestBase.value);
  const dirty = computed(() => codeDirty.value || manifestDirty.value);
  const hasVersion = computed(() => head.value !== null);
  /** 草稿里有内容（哪怕还没存过）：代码页、清单页可以显示编辑器了 */
  const hasDraft = computed(() => hasVersion.value || codeDraft.value.trim() !== '');

  const viewing = computed<CustomPageVersionDto | null>(() => {
    const id = viewingId.value ?? head.value?.id ?? null;
    if (id === null) return null;
    if (head.value && head.value.id === id) return head.value;
    return versions.value.find((item) => item.id === id) ?? null;
  });
  const viewingLatest = computed(() => viewingId.value === null || viewingId.value === head.value?.id);

  const publishedVersion = computed(
    () => versions.value.find((item) => item.is_published) ?? page.value?.published_version ?? null,
  );
  const isPublished = computed(
    () => page.value?.status === 'published' && Boolean(page.value?.published_version_id),
  );
  /** 线上那一版是不是最新的 */
  const publishedIsLatest = computed(
    () => isPublished.value && page.value?.published_version_id === page.value?.current_version_id,
  );

  /** 最新一版读些什么，说成人话 */
  const words = computed(() => describeManifest(head.value?.manifest, head.value?.sources ?? [], catalog.value));

  function manifestErrorText(): string {
    const text = manifestDraft.value.trim();
    if (!text) return '清单不能是空的，最少写成 { "sources": [] }';
    try {
      const parsed = JSON.parse(text);
      if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) return '清单要是一个对象：{ "sources": [ … ] }';
      return '';
    } catch (e) {
      return `不是合法的 JSON：${(e as Error).message}`;
    }
  }
  /** 清单这段 JSON 本身写得对不对（括号、逗号）；对的话是空字符串 */
  const manifestSyntaxError = computed(() => manifestErrorText());

  function takeHead(version: CustomPageVersionDetail | null, keepDraft = false) {
    head.value = version;
    const code = version?.source ?? '';
    const manifest = version ? pretty(version.manifest) : '';
    if (!keepDraft || !dirty.value) {
      codeDraft.value = code;
      manifestDraft.value = manifest;
    }
    codeBase.value = code;
    manifestBase.value = manifest;
    manifestErrors.value = [];
    if (version) loadCatalog(version.manifest).catch(() => undefined);
  }

  async function loadCatalog(manifest: CustomPageManifest) {
    const wanted = formColumnsOf(manifest).filter((id) => !catalogAsked.has(id));
    if (!wanted.length) return;
    wanted.forEach((id) => catalogAsked.add(id));
    const found = await Promise.all(
      wanted.map((id) =>
        fetchCustomPageCatalogSource(input.systemId(), input.columnId(), { form: id })
          .then((res) => [id, res.fields] as const)
          .catch(() => {
            catalogAsked.delete(id);
            return null;
          }),
      ),
    );
    const next = new Map(catalog.value);
    for (const item of found) if (item) next.set(item[0], item[1]);
    catalog.value = next;
  }

  async function loadVersions(pageId: number) {
    const [detail, list] = await Promise.all([fetchCustomPage(pageId), fetchCustomPageVersions(pageId)]);
    page.value = detail;
    versions.value = list.items;
    return detail;
  }

  /** 进工作台：栏目还没有页面就建一个，再把版本取回来 */
  async function init() {
    phase.value = 'loading';
    phaseMessage.value = '';
    const systemId = input.systemId();
    const columnId = input.columnId();
    if (!(systemId > 0) || !(columnId > 0)) {
      phase.value = 'invalid';
      phaseMessage.value = '地址不完整：不知道要设计哪个栏目。请从「栏目配置」里点「设计页面」进来。';
      return;
    }
    try {
      const created = await createCustomPage(systemId, columnId, input.columnName());
      const detail = await loadVersions(created.id);
      takeHead(detail.current_version_id ? await fetchCustomPageVersion(created.id, detail.current_version_id) : null);
      viewingId.value = null;
      phase.value = 'ready';
    } catch (error) {
      const e = error instanceof CustomPageError ? error : null;
      phaseMessage.value = messageOf(error, '工作台打不开，请稍后再试');
      if (e?.status === 403) phase.value = 'denied';
      else if (e?.code === 'PAGE_COLUMN_INVALID' || e?.code === 'PAGE_NOT_FOUND') phase.value = 'invalid';
      else phase.value = 'error';
    }
  }

  /** 版本有变（助手存了一版、发布了、撤了）：重新取一遍。手上有没保存的修改就留着 */
  async function refresh(options: { follow?: boolean } = {}) {
    const current = page.value;
    if (!current) return;
    const detail = await loadVersions(current.id);
    if (detail.current_version_id && detail.current_version_id !== head.value?.id) {
      takeHead(await fetchCustomPageVersion(current.id, detail.current_version_id), true);
      if (options.follow !== false) {
        viewingId.value = null;
        previewNonce.value += 1;
      }
    } else if (head.value) {
      // 同一版：只更新「是不是线上版」这类标记
      const same = versions.value.find((item) => item.id === head.value?.id);
      if (same) head.value = { ...head.value, is_current: same.is_current, is_published: same.is_published };
    }
  }

  /** 存一版并编译（清单和源码一起） */
  async function save(note = ''): Promise<SaveOutcome> {
    const current = page.value;
    if (!current) return { result: 'failed', built: false, version: null, message: '页面还没有准备好' };
    const syntax = manifestSyntaxError.value;
    if (syntax) return { result: 'manifest', built: false, version: null, message: `清单：${syntax}` };
    if (!codeDraft.value.trim()) return { result: 'failed', built: false, version: null, message: '页面源码不能是空的' };
    saving.value = true;
    try {
      const manifest = JSON.parse(manifestDraft.value) as CustomPageManifest;
      const version = await saveCustomPageVersion(current.id, { manifest, source: codeDraft.value, note });
      takeHead(version);
      await loadVersions(current.id);
      viewingId.value = null;
      previewNonce.value += 1;
      const built = version.build_status === 'ok';
      return {
        result: 'saved',
        built,
        version,
        message: built
          ? `已存为第 ${version.version_no} 版，编译通过`
          : `已存为第 ${version.version_no} 版，但没有编译通过（${version.build_errors.length} 处问题）`,
      };
    } catch (error) {
      const e = error instanceof CustomPageError ? error : null;
      if (e?.code === 'PAGE_MANIFEST_INVALID') {
        manifestErrors.value = e.errors.map((item) => ({
          path: String(item.path ?? ''),
          message: String(item.message ?? ''),
        }));
        return { result: 'manifest', built: false, version: null, message: e.message };
      }
      return { result: 'failed', built: false, version: null, message: messageOf(error, '没有存上，请稍后再试') };
    } finally {
      saving.value = false;
    }
  }

  /** 恢复成某一版：把那一版的内容另存成新的一版（原来的版本都留着） */
  async function restore(versionId: number): Promise<SaveOutcome> {
    const current = page.value;
    if (!current) return { result: 'failed', built: false, version: null, message: '页面还没有准备好' };
    saving.value = true;
    try {
      const old = await fetchCustomPageVersion(current.id, versionId);
      const version = await saveCustomPageVersion(current.id, {
        manifest: old.manifest,
        source: old.source,
        note: `恢复第 ${old.version_no} 版`,
      });
      takeHead(version);
      await loadVersions(current.id);
      viewingId.value = null;
      previewNonce.value += 1;
      return {
        result: 'saved',
        built: version.build_status === 'ok',
        version,
        message: `已把第 ${old.version_no} 版的内容存为第 ${version.version_no} 版`,
      };
    } catch (error) {
      return { result: 'failed', built: false, version: null, message: messageOf(error, '没有恢复成，请稍后再试') };
    } finally {
      saving.value = false;
    }
  }

  async function publish(versionId: number) {
    const current = page.value;
    if (!current) throw new CustomPageError('页面还没有准备好');
    await publishCustomPage(current.id, versionId);
    await refresh({ follow: false });
  }

  async function unpublish() {
    const current = page.value;
    if (!current) throw new CustomPageError('页面还没有准备好');
    await unpublishCustomPage(current.id);
    await refresh({ follow: false });
  }

  /** 一版都没有时「自己写」：放一份能编译的空白模板进草稿 */
  function useStarter() {
    codeDraft.value = starterSource(page.value?.name || input.columnName());
    manifestDraft.value = pretty(STARTER_MANIFEST);
  }

  /** 丢掉没保存的修改 */
  function discard() {
    codeDraft.value = codeBase.value;
    manifestDraft.value = manifestBase.value;
    manifestErrors.value = [];
  }

  function view(versionId: number | null) {
    viewingId.value = versionId !== null && versionId === head.value?.id ? null : versionId;
    previewNonce.value += 1;
    activeTab.value = 'preview';
  }

  /** 去代码页的某一行（编译出错的那一行） */
  function gotoLine(error: Pick<CustomPageBuildError, 'line' | 'column'>) {
    activeTab.value = 'code';
    if (error.line && error.line > 0) {
      jump.value = { line: error.line, column: error.column && error.column > 0 ? error.column : 1, nonce: Date.now() };
    }
  }

  return {
    systemId: input.systemId,
    columnId: input.columnId,
    phase,
    phaseMessage,
    page,
    versions,
    head,
    codeDraft,
    manifestDraft,
    codeDirty,
    manifestDirty,
    dirty,
    hasVersion,
    hasDraft,
    saving,
    manifestErrors,
    manifestSyntaxError,
    activeTab,
    viewingId,
    viewing,
    viewingLatest,
    previewNonce,
    jump,
    assistantBusy,
    publishedVersion,
    isPublished,
    publishedIsLatest,
    words,
    catalog,
    init,
    refresh,
    save,
    restore,
    publish,
    unpublish,
    useStarter,
    discard,
    view,
    gotoLine,
    loadCatalog,
  };
}

export type Studio = ReturnType<typeof useStudio>;
export const studioKey: InjectionKey<Studio> = Symbol('customPageStudio');

/** 把接口给的时间（ISO，或者「2026-12-06 17:45:33」这种北京时间）显示成「12-06 17:45」（北京时间） */
export function shortTime(value: string | null | undefined): string {
  if (!value) return '';
  const text = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/.test(value) ? `${value.replace(' ', 'T')}+08:00` : value;
  const date = new Date(text);
  if (Number.isNaN(date.getTime())) return value;
  const parts = new Intl.DateTimeFormat('zh-CN', {
    timeZone: 'Asia/Shanghai',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    hour12: false,
  }).formatToParts(date);
  const pick = (type: string) => parts.find((p) => p.type === type)?.value ?? '';
  return `${pick('month')}-${pick('day')} ${pick('hour')}:${pick('minute')}`;
}

/** 「2026-12-06 17:45:33」（北京时间）→ 毫秒时间戳；认不出来回 0 */
export function beijingMs(value: string | null | undefined): number {
  if (!value) return 0;
  const text = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/.test(value) ? `${value.replace(' ', 'T')}+08:00` : value;
  const ms = new Date(text).getTime();
  return Number.isNaN(ms) ? 0 : ms;
}

/** 这一版是谁存的：助手存的写「页面助手」，人存的写名字（接口没给名字时，自己写「我」，别人写成员号） */
export function authorText(
  version: Pick<CustomPageVersionDto, 'origin' | 'created_by' | 'created_by_name'>,
  myUserId: string,
): string {
  if (version.origin === 'ai') return '页面助手';
  if (version.created_by_name) return version.created_by_name;
  if (!version.created_by) return '';
  return String(version.created_by) === myUserId ? '我' : `成员 #${version.created_by}`;
}

/** 多少秒 → 「45 秒」「2 分 10 秒」 */
export function spanText(seconds: number): string {
  const s = Math.max(0, Math.round(seconds));
  if (s < 60) return `${s} 秒`;
  const m = Math.floor(s / 60);
  const rest = s % 60;
  return rest ? `${m} 分 ${rest} 秒` : `${m} 分`;
}
