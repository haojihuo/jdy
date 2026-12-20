import { computed, reactive } from 'vue';
import {
  type SectionDef,
  type SiteConfig,
  type SiteDto,
  type SiteSettingsPatch,
  type ThemeDef,
  type WebsiteCatalog,
  type WriteResult,
  extractWebsiteErrorMessage,
  isWebsiteFeatureMissing,
  websiteApi,
} from '@/service/api/website';

/**
 * 企业官网 S3：六个页面共用的站点状态（模块级单例；切菜单不重复拉，进页面时按需刷新）。
 *   phase: loading → ready | not-opened（引导进 S4 向导）| no-plan（f_website 未开通）| error
 * 站点 = GET /website/site 的 {site, config}；写操作都带 revision（乐观锁），回来的 revision 记回 site。
 */
export type WebsitePhase = 'idle' | 'loading' | 'ready' | 'not-opened' | 'no-plan' | 'error';

interface WebsiteState {
  phase: WebsitePhase;
  error: string;
  site: SiteDto | null;
  config: SiteConfig | null;
  catalog: WebsiteCatalog;
  catalogLoaded: boolean;
  loadedAt: number;
  /** 本次会话里保存过、还没发布（S1 没给 has_unpublished_changes 时的粗估） */
  dirtySincePublish: boolean;
}

const state = reactive<WebsiteState>({
  phase: 'idle',
  error: '',
  site: null,
  config: null,
  catalog: { sections: [], themes: [] },
  catalogLoaded: false,
  loadedAt: 0,
  dirtySincePublish: false,
});

let inflight: Promise<void> | null = null;

async function loadCatalog(force = false): Promise<void> {
  if (state.catalogLoaded && !force) return;
  const api = await websiteApi();
  state.catalog = await api.getCatalog();
  state.catalogLoaded = true;
}

/** 拉站点 + 目录。15 秒内不重复拉（force 强制）。 */
async function refresh(force = false): Promise<void> {
  if (inflight) return inflight;
  if (!force && state.phase === 'ready' && Date.now() - state.loadedAt < 15_000) return;
  inflight = (async () => {
    if (state.phase !== 'ready') state.phase = 'loading';
    state.error = '';
    try {
      const api = await websiteApi();
      const bundle = await api.getSite();
      if (!bundle) {
        state.site = null;
        state.config = null;
        state.phase = 'not-opened';
        return;
      }
      state.site = bundle.site;
      state.config = bundle.config;
      await loadCatalog(force);
      state.phase = 'ready';
      state.loadedAt = Date.now();
    } catch (error) {
      if (isWebsiteFeatureMissing(error)) {
        state.phase = 'no-plan';
      } else {
        state.phase = 'error';
        state.error = extractWebsiteErrorMessage(error, '官网信息加载失败');
      }
    } finally {
      inflight = null;
    }
  })();
  return inflight;
}

/** 写操作回来后：记 revision；带了 site / config 就换上（keepConfig = 编辑器自己持有草稿，不覆盖） */
function applyWrite(res: WriteResult, keepConfig = false): void {
  if (res.site && state.site) state.site = { ...state.site, ...res.site };
  else if (res.site) state.site = res.site;
  if (res.revision !== null && state.site) state.site.revision = res.revision;
  if (res.config && !keepConfig) state.config = res.config;
  state.dirtySincePublish = true;
  if (state.site) state.site.has_unpublished_changes = true;
}

async function saveConfig(config: SiteConfig): Promise<void> {
  const api = await websiteApi();
  const res = await api.saveConfig(config, state.site?.revision ?? 0);
  applyWrite(res, true);
  state.config = config;
}

/** 站点级段（风格、导航、页头页脚、信息、SEO、统计、留言表单）部分保存 */
async function patchSettings(patch: SiteSettingsPatch): Promise<void> {
  const api = await websiteApi();
  const res = await api.patchSettings(patch, state.site?.revision ?? 0);
  applyWrite(res);
  if (!res.config && state.config) state.config = { ...state.config, ...patch } as SiteConfig;
}

/** 页面增删改排序：服务端改完再整份拉一次（配置与 revision 都以服务端为准） */
async function afterPageWrite(res: WriteResult): Promise<void> {
  applyWrite(res);
  await refresh(true);
}

export function useWebsite() {
  const sectionDefs = computed<Record<string, SectionDef>>(() => {
    const map: Record<string, SectionDef> = {};
    state.catalog.sections.forEach((d) => {
      map[d.type] = d;
    });
    return map;
  });
  const themeDefs = computed<Record<string, ThemeDef>>(() => {
    const map: Record<string, ThemeDef> = {};
    state.catalog.themes.forEach((t) => {
      map[t.key] = t;
    });
    return map;
  });
  const pageKeys = computed(() => (state.config ? state.config.pages.map((p) => p.key) : []));
  const hasUnpublished = computed(() => Boolean(state.site?.has_unpublished_changes || state.dirtySincePublish || (state.site && !state.site.published_version)));
  return { state, refresh, loadCatalog, saveConfig, patchSettings, afterPageWrite, applyWrite, sectionDefs, themeDefs, pageKeys, hasUnpublished };
}

/** 发布 / 回滚成功后调用：清掉「有未发布修改」 */
export function markPublished(): void {
  state.dirtySincePublish = false;
  if (state.site) state.site.has_unpublished_changes = false;
}
