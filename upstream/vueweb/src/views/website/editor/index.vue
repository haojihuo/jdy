<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, provide, ref, toRaw, watch } from 'vue';
import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router';
import { VueDraggable } from 'vue-draggable-plus';
import {
  ElAlert,
  ElButton,
  ElDialog,
  ElDropdown,
  ElDropdownItem,
  ElDropdownMenu,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElRadioButton,
  ElRadioGroup,
  ElSwitch,
  ElTag,
  ElTooltip,
} from 'element-plus';
import {
  type LibrarySetDto,
  type PageConfig,
  type PreviewResult,
  type SectionDef,
  type SectionInstance,
  type SiteConfig,
  type SiteSectionRef,
  extractWebsiteErrorMessage,
  isWebsiteConflict,
  websiteApi,
  websiteFieldErrors,
} from '@/service/api/website';
import { currentDelegateGrant } from '@/service/api/site-delegate';
import SiteGate from '../components/site-gate.vue';
import PreviewFrame from '../components/preview-frame.vue';
import SchemaForm from '../components/schema-form/schema-form.vue';
import SourcePicker from '../components/source-picker.vue';
import AiRewrite from '../components/ai-rewrite.vue';
import AddSectionDialog from '../components/add-section-dialog.vue';
import LibrarySetDialog from '../components/library/library-set-dialog.vue';
import { LIBRARY_ALIGN_KEY, LIBRARY_PICK_KEY, type SetOptions, applyLibraryItem, applyLibrarySet, needsLeft } from '../components/library/library-view';
import { libraryItemOf } from '../components/schema-form/asset-cache';
import { fillDefaults, validateValue } from '../components/schema-form/schema-utils';
import { useWebsite } from '../components/use-website';
import {
  WEBSITE_ROUTES,
  allSectionIds,
  locateErrorPath,
  newSectionId,
  pageKeyError,
  pageNodes,
  suggestPageKey,
} from '../components/website-view';

/**
 * 企业官网 S3：页面编辑（原型画面②）。
 *   左：页面列表（增删、改名、显隐、拖动排序）+ 当前页区块列表（全站导航 / 页脚固定在首尾；中间区块拖动排序、显示隐藏、添加、删除）
 *   中：预览（POST /website/preview 带未保存的草稿 → 一次性预览地址；电脑 / 手机切换）
 *   右：当前区块参数 —— 变体切换 + 按 schema.json 自动生成的表单 + 数据来源（collection 区块）+ AI 改写
 * 保存：改动 1.5 秒后自动 PUT /website/site/config（整份配置 + revision）；服务端 422 的路径定位回字段。
 */
defineOptions({ name: 'WebsiteEditor' });

const route = useRoute();
const router = useRouter();
const { state, refresh, saveConfig, afterPageWrite, sectionDefs, hasUnpublished } = useWebsite();

// ------------------------------------------------------------------ 草稿

const draft = ref<SiteConfig | null>(null);
const pageKey = ref<string>(String(route.query.page || 'home'));
type Selection = { kind: 'section'; id: string } | { kind: 'header' } | { kind: 'footer' } | null;
const selected = ref<Selection>(null);

const saveState = ref<'saved' | 'dirty' | 'saving' | 'error' | 'invalid'>('saved');
const saveError = ref('');
const serverErrors = ref<Record<string, Record<string, string>>>({});

let tracking = false;
function resetDraft(): void {
  if (!state.config) return;
  tracking = false;
  draft.value = JSON.parse(JSON.stringify(state.config)) as SiteConfig;
  if (!draft.value.pages.some((p) => p.key === pageKey.value)) pageKey.value = draft.value.pages[0]?.key || 'home';
  const want = String(route.query.section || '');
  const page = draft.value.pages.find((p) => p.key === pageKey.value);
  if (want && page?.sections.some((s) => s.id === want)) selected.value = { kind: 'section', id: want };
  else if (!selected.value || (selected.value.kind === 'section' && !page?.sections.some((s) => s.id === (selected.value as { id: string }).id))) {
    selected.value = page?.sections[0] ? { kind: 'section', id: page.sections[0].id } : null;
  }
  undoStack.value = [];
  saveState.value = 'saved';
  nextTick(() => {
    lastSnapshot = snapshot();
    tracking = true;
  });
}

/** 自己刚保存上去的那份配置（state.config 换成它时不用重置草稿） */
let ownSaved: SiteConfig | null = null;


const page = computed<PageConfig | null>(() => draft.value?.pages.find((p) => p.key === pageKey.value) || null);
const pages = computed(() => (draft.value ? pageNodes(draft.value.pages) : []));
const pageList = computed<PageConfig[]>({
  get: () => {
    if (!draft.value) return [];
    return draft.value.pages.filter((p) => p.key !== 'home');
  },
  set: (list) => {
    reorderPages(list.map((p) => p.key));
  },
});

const sections = computed<SectionInstance[]>({
  get: () => page.value?.sections || [],
  set: (list) => {
    if (page.value) {
      page.value.sections = list;
      onChange();
    }
  },
});

const currentSection = computed<SectionInstance | null>(() => {
  const sel = selected.value;
  if (!sel || sel.kind !== 'section') return null;
  return page.value?.sections.find((s) => s.id === sel.id) || null;
});
const currentRef = computed<SiteSectionRef | SectionInstance | null>(() => {
  const sel = selected.value;
  if (!sel || !draft.value) return null;
  if (sel.kind === 'header') return draft.value.header;
  if (sel.kind === 'footer') return draft.value.footer;
  return currentSection.value;
});
const currentDef = computed<SectionDef | null>(() => (currentRef.value ? sectionDefs.value[currentRef.value.type] || null : null));

function defTitle(type: string): string {
  return sectionDefs.value[type]?.title || type;
}
function variantTitle(type: string, variant: string): string {
  return sectionDefs.value[type]?.variants.find((v) => v.key === variant)?.title || variant;
}

// ------------------------------------------------------------------ 前端预校验 + 服务端错误

const clientErrors = computed<Record<string, string>>(() => {
  const ref = currentRef.value;
  const def = currentDef.value;
  if (!ref || !def) return {};
  const out: Record<string, string> = {};
  validateValue(def.schema, ref.props).forEach((e) => {
    if (!out[e.path]) out[e.path] = e.message;
  });
  return out;
});
const selKey = computed(() => {
  const sel = selected.value;
  if (!sel) return '';
  return sel.kind === 'section' ? `${pageKey.value}/${sel.id}` : sel.kind;
});
const fieldErrors = computed<Record<string, string>>(() => ({ ...clientErrors.value, ...(serverErrors.value[selKey.value] || {}) }));

/** 整份草稿的前端预校验：有错就不发保存（免得一直撞 422），列出第一处 */
function firstClientError(cfg: SiteConfig): string {
  const check = (ref: SiteSectionRef | SectionInstance | null, where: string): string => {
    if (!ref) return '';
    const def = sectionDefs.value[ref.type];
    if (!def) return '';
    const errs = validateValue(def.schema, ref.props);
    return errs.length ? `${where}「${def.title}」：${errs[0].message}` : '';
  };
  for (const p of cfg.pages) {
    for (const s of p.sections) {
      const e = check(s, `${p.title} · `);
      if (e) return e;
    }
  }
  return check(cfg.header, '导航栏 · ') || check(cfg.footer, '页脚 · ');
}

// ------------------------------------------------------------------ 撤销

const undoStack = ref<string[]>([]);
let lastSnapshot = '';
function snapshot(): string {
  return draft.value ? JSON.stringify({ pages: draft.value.pages, header: draft.value.header, footer: draft.value.footer }) : '';
}
function undo(): void {
  const prev = undoStack.value.pop();
  if (!prev || !draft.value) return;
  const v = JSON.parse(prev) as Pick<SiteConfig, 'pages' | 'header' | 'footer'>;
  tracking = false;
  draft.value.pages = v.pages;
  draft.value.header = v.header;
  draft.value.footer = v.footer;
  lastSnapshot = prev;
  saveState.value = 'dirty'; // 换图后已经自动保存过的，撤销也要存上去（不标的话 saveNow 会当成没改动跳过）
  nextTick(() => {
    tracking = true;
    scheduleSave();
    schedulePreview();
  });
}

/** 把到目前为止的改动记成一步撤销 */
function takeSnapshot(): void {
  const now = snapshot();
  if (lastSnapshot && now !== lastSnapshot) {
    undoStack.value.push(lastSnapshot);
    if (undoStack.value.length > 30) undoStack.value.shift();
  }
  lastSnapshot = now;
}

// ------------------------------------------------------------------ 保存

let saveTimer: ReturnType<typeof setTimeout> | null = null;
let snapTimer: ReturnType<typeof setTimeout> | null = null;
let saving: Promise<boolean> | null = null;

function onChange(): void {
  if (!tracking) return;
  saveState.value = 'dirty';
  if (serverErrors.value[selKey.value]) {
    const next = { ...serverErrors.value };
    delete next[selKey.value];
    serverErrors.value = next;
  }
  if (snapTimer) clearTimeout(snapTimer);
  snapTimer = setTimeout(takeSnapshot, 600);
  scheduleSave();
  schedulePreview();
}

watch(
  () => draft.value && [draft.value.pages, draft.value.header, draft.value.footer],
  () => onChange(),
  { deep: true },
);

function scheduleSave(): void {
  if (saveTimer) clearTimeout(saveTimer);
  saveTimer = setTimeout(() => {
    saveNow();
  }, 1500);
}

async function saveNow(): Promise<boolean> {
  if (saveTimer) {
    clearTimeout(saveTimer);
    saveTimer = null;
  }
  if (!draft.value || saveState.value === 'saved') return true;
  if (saving) await saving;
  if ((saveState.value as string) === 'saved') return true; // 等待期间可能被并发保存改成 saved
  const cfg = JSON.parse(JSON.stringify(draft.value)) as SiteConfig;
  // 前端预校验只提示不拦（服务端 ConfigValidator 为准，免得两边口径差一点就存不上）
  const pre = firstClientError(cfg);
  saveState.value = 'saving';
  saving = (async () => {
    try {
      ownSaved = cfg;
      await saveConfig(cfg);
      saveState.value = JSON.stringify(cfg) === JSON.stringify(draft.value) ? 'saved' : 'dirty';
      saveError.value = pre;
      serverErrors.value = {};
      return true;
    } catch (error) {
      saveState.value = 'error';
      saveError.value = extractWebsiteErrorMessage(error, '保存失败');
      applyServerErrors(error, cfg);
      if (isWebsiteConflict(error)) {
        ElMessageBox.confirm('官网刚被其他人（或其他页面）改过。重新加载最新内容吗？本页没保存的修改会丢掉。', '内容有冲突', {
          confirmButtonText: '重新加载',
          cancelButtonText: '先不',
          type: 'warning',
        })
          .then(async () => {
            saveState.value = 'saved';
            await refresh(true);
            resetDraft();
          })
          .catch(() => undefined);
      }
      return false;
    } finally {
      saving = null;
    }
  })();
  return saving;
}

function applyServerErrors(error: unknown, cfg: SiteConfig): void {
  const list = websiteFieldErrors(error);
  if (!list.length) return;
  const map: Record<string, Record<string, string>> = {};
  list.forEach((e) => {
    const loc = locateErrorPath(e.path, cfg);
    if (!loc) return;
    const key = loc.area === 'section' ? `${loc.page}/${loc.section}` : loc.part;
    map[key] = map[key] || {};
    map[key][loc.field || '_'] = e.message;
  });
  serverErrors.value = map;
  const first = list[0] ? locateErrorPath(list[0].path, cfg) : null;
  if (first && first.area === 'section') {
    pageKey.value = first.page;
    selected.value = { kind: 'section', id: first.section };
  } else if (first && first.area === 'site' && (first.part === 'header' || first.part === 'footer')) {
    selected.value = { kind: first.part };
  }
}

const saveText = computed(() => {
  switch (saveState.value) {
    case 'saving':
      return '保存中…';
    case 'dirty':
      return '有修改，稍后自动保存';
    case 'error':
      return `保存失败：${saveError.value}`;
    case 'invalid':
      return `未保存：${saveError.value}`;
    default:
      return saveError.value ? `已保存（请检查：${saveError.value}）` : '已保存';
  }
});

// 离开前把没保存的存掉
onBeforeRouteLeave(async () => {
  if (saveState.value === 'saved') return true;
  const ok = await saveNow();
  if (ok) return true;
  try {
    await ElMessageBox.confirm(`还有修改没保存（${saveError.value}）。确定离开吗？`, '未保存', { type: 'warning', confirmButtonText: '离开', cancelButtonText: '留下' });
    return true;
  } catch {
    return false;
  }
});
function beforeUnload(e: BeforeUnloadEvent): void {
  if (saveState.value !== 'saved') {
    e.preventDefault();
    e.returnValue = '';
  }
}
window.addEventListener('beforeunload', beforeUnload);
onBeforeUnmount(() => {
  window.removeEventListener('beforeunload', beforeUnload);
  if (saveTimer) clearTimeout(saveTimer);
  if (previewTimer) clearTimeout(previewTimer);
  if (snapTimer) clearTimeout(snapTimer);
});

// ------------------------------------------------------------------ 预览

const device = ref<'pc' | 'mobile'>('pc');
const preview = ref<PreviewResult | null>(null);
const previewLoading = ref(false);
const previewError = ref('');
/** 这一页里没显示出来的数据和原因（同一句话只说一次） */
const previewNotices = computed(() => {
  const mine = (preview.value?.notices || []).filter((n) => n.page === pageKey.value);
  return [...new Set(mine.map((n) => {
    const s = sections.value.find((x) => x.id === n.section);
    return `${s ? `${defTitle(s.type)}：` : ''}${n.message}`;
  }))];
});
let previewTimer: ReturnType<typeof setTimeout> | null = null;
let previewSeq = 0;

function schedulePreview(delay = 800): void {
  if (previewTimer) clearTimeout(previewTimer);
  previewTimer = setTimeout(loadPreview, delay);
}

async function loadPreview(): Promise<void> {
  if (!draft.value) return;
  const seq = ++previewSeq;
  previewLoading.value = true;
  try {
    const api = await websiteApi();
    const res = await api.preview({ page: pageKey.value, config: JSON.parse(JSON.stringify(draft.value)) });
    if (seq !== previewSeq) return;
    preview.value = res;
    previewError.value = '';
  } catch (error) {
    if (seq !== previewSeq) return;
    previewError.value = `预览失败：${extractWebsiteErrorMessage(error)}`;
  } finally {
    if (seq === previewSeq) previewLoading.value = false;
  }
}

watch(
  () => [state.phase, pageKey.value] as const,
  ([phase]) => {
    if (phase === 'ready') schedulePreview(50);
  },
  { immediate: true },
);

function openPreviewWindow(): void {
  const r = preview.value;
  if (r?.url) {
    window.open(r.url, '_blank', 'noopener,noreferrer');
    return;
  }
  if (r?.html) {
    // 兜底（只给了 HTML）：新窗口里再套一层无脚本沙箱 iframe，内容拿不到平台的源
    const w = window.open('', '_blank');
    if (!w) return;
    w.opener = null;
    const doc = w.document;
    doc.title = '官网预览';
    const frame = doc.createElement('iframe');
    frame.setAttribute('sandbox', '');
    frame.style.cssText = 'border:0;position:fixed;inset:0;width:100%;height:100%';
    frame.srcdoc = r.html;
    doc.body.style.margin = '0';
    doc.body.appendChild(frame);
  }
}

// ------------------------------------------------------------------ 区块操作

function selectSection(id: string): void {
  selected.value = { kind: 'section', id };
}

function toggleVisible(s: SectionInstance): void {
  s.visible = !s.visible;
}

async function removeSection(s: SectionInstance): Promise<void> {
  try {
    await ElMessageBox.confirm(`删除区块「${defTitle(s.type)}」？可以用「撤销」找回。`, '删除区块', { type: 'warning', confirmButtonText: '删除', cancelButtonText: '取消' });
  } catch {
    return;
  }
  if (!page.value) return;
  const i = page.value.sections.findIndex((x) => x.id === s.id);
  page.value.sections.splice(i, 1);
  const next = page.value.sections[Math.min(i, page.value.sections.length - 1)];
  selected.value = next ? { kind: 'section', id: next.id } : null;
}

const addVisible = ref(false);
function addSection(type: string, variant: string): void {
  if (!page.value || !draft.value) return;
  if (page.value.sections.length >= 40) {
    ElMessage.warning('每页最多 40 个区块');
    return;
  }
  const def = sectionDefs.value[type];
  const keys = Object.keys(def?.schema.properties || {});
  // S2 fixture.json = {props, variant_props?:{变体:覆盖}, items?}（S1 PageService 同样取 fixture.props）；mock 里是扁平 props
  const raw = (def?.fixture && typeof def.fixture === 'object' ? def.fixture : {}) as Record<string, unknown>;
  const isObj = (v: unknown): v is Record<string, unknown> => Boolean(v) && typeof v === 'object' && !Array.isArray(v);
  const vp = isObj(raw.variant_props) && isObj(raw.variant_props[variant]) ? (raw.variant_props[variant] as Record<string, unknown>) : {};
  const fixture: Record<string, unknown> = isObj(raw.props) ? { ...raw.props, ...vp } : raw;
  const base: Record<string, unknown> = {};
  keys.forEach((k) => {
    if (k in fixture) base[k] = JSON.parse(JSON.stringify(fixture[k]));
  });
  const props = def ? (fillDefaults(def.schema, base) as Record<string, unknown>) : {};
  // 缺省补出来的空串不带进配置
  Object.keys(props).forEach((k) => {
    if (props[k] === '' || props[k] === null) delete props[k];
  });
  const sec: SectionInstance = { id: newSectionId(allSectionIds(draft.value)), type, variant, visible: true, props };
  const at = selected.value?.kind === 'section' ? page.value.sections.findIndex((s) => s.id === (selected.value as { id: string }).id) : -1;
  page.value.sections.splice(at >= 0 ? at + 1 : page.value.sections.length, 0, sec);
  selected.value = { kind: 'section', id: sec.id };
}

function setVariant(v: string): void {
  if (currentRef.value) currentRef.value.variant = v;
}

// ------------------------------------------------------------------ 平台素材（product/50）

/** 单张换图：首屏顺带补图片说明、把遮罩提到建议值（只加深不调浅），文字颜色回到「自动」 */
provide(LIBRARY_PICK_KEY, ({ item, previous, owner, name }) => {
  const sec = currentSection.value;
  if (sec?.type === 'hero' && name !== 'video') applyLibraryItem(sec.props, owner, name, item, libraryItemOf(previous)?.alt || '');
});

/** 首屏居中而图适合靠左：只提示，点了才改，能撤销 */
provide(LIBRARY_ALIGN_KEY, {
  needsLeft: (item, name) => currentSection.value?.type === 'hero' && needsLeft(currentSection.value.props, currentSection.value.variant, name, item),
  toLeft: () => {
    const sec = currentSection.value;
    if (sec?.type !== 'hero') return;
    takeSnapshot();
    sec.props.align = 'left';
    takeSnapshot();
    ElMessage.success('首屏文字已改成靠左，可以撤销');
  },
});

const setVisible = ref(false);
/** 首屏的轮播、单图才有「选一套轮播」（视频变体不用幻灯片的图） */
const canPickSet = computed(() => currentSection.value?.type === 'hero' && ['carousel', 'single'].includes(currentSection.value.variant));
const slideCount = computed(() => (Array.isArray(currentSection.value?.props.slides) ? currentSection.value.props.slides.length : 0));
function applySet(set: LibrarySetDto, opt: SetOptions): void {
  const sec = currentSection.value;
  if (!sec || !canPickSet.value) return;
  takeSnapshot(); // 之前的改动单独算一步，「撤销」一次正好退回换图之前
  const r = applyLibrarySet(sec.props, set, opt);
  const switched = sec.variant !== 'carousel';
  sec.variant = 'carousel';
  takeSnapshot();
  setVisible.value = false;
  const more = r.added ? `，新增 ${r.added} 张（文字先沿用已有的，请改成自己的）` : r.reused ? `，现有 ${r.slides} 张都保留，图片循环使用` : '';
  ElMessage.success({ message: `已换成「${set.name}」${switched ? '，样式改为轮播' : ''}${more}。标题、按钮没动，可以撤销`, duration: 5000 });
}

function applyAi(props: Record<string, unknown>): void {
  if (!currentSection.value) return;
  currentSection.value.props = props;
  ElMessage.success('已替换文案，可以继续修改或撤销');
}

const sourceModel = computed({
  get: () => currentSection.value?.source ?? null,
  set: (v) => {
    if (!currentSection.value) return;
    if (v) currentSection.value.source = v;
    else delete currentSection.value.source;
  },
});

// ------------------------------------------------------------------ 页面操作

async function switchPage(key: string): Promise<void> {
  if (key === pageKey.value) return;
  pageKey.value = key;
  const p = draft.value?.pages.find((x) => x.key === key);
  selected.value = p?.sections[0] ? { kind: 'section', id: p.sections[0].id } : null;
  router.replace({ query: { ...route.query, page: key, section: undefined } }).catch(() => undefined);
}

async function runPageOp(fn: () => Promise<void>): Promise<void> {
  const ok = await saveNow();
  if (!ok) {
    ElMessage.warning(`先处理没保存的修改：${saveError.value}`);
    return;
  }
  try {
    await fn();
    resetDraft();
    schedulePreview(50);
  } catch (error) {
    ElMessage.error(extractWebsiteErrorMessage(error));
  }
}

const pageDialog = ref<{ visible: boolean; mode: 'create' | 'edit'; key: string; title: string; path: string; seoTitle: string; seoDesc: string }>({
  visible: false,
  mode: 'create',
  key: '',
  title: '',
  path: '',
  seoTitle: '',
  seoDesc: '',
});
const pageKeyErr = computed(() => (pageDialog.value.mode === 'create' ? pageKeyError(pageDialog.value.key, pages.value.map((p) => p.key)) : ''));
const pagePathErr = computed(() => {
  const p = pageDialog.value.path.trim();
  if (pageDialog.value.key === 'home') return '';
  if (!p) return '';
  return /^[a-z0-9][a-z0-9-]{0,47}$/.test(p) ? '' : '只能用小写字母、数字和 -，最长 48 位';
});

function openCreatePage(): void {
  const key = suggestPageKey(pages.value.map((p) => p.key));
  pageDialog.value = { visible: true, mode: 'create', key, title: '', path: '', seoTitle: '', seoDesc: '' };
}
function openEditPage(p: PageConfig): void {
  pageDialog.value = {
    visible: true,
    mode: 'edit',
    key: p.key,
    title: p.title,
    path: p.path,
    seoTitle: p.seo?.title || '',
    seoDesc: p.seo?.description || '',
  };
}

async function submitPage(): Promise<void> {
  const d = pageDialog.value;
  const title = d.title.trim();
  if (!title || Array.from(title).length > 30) {
    ElMessage.warning('页面名称 1–30 字');
    return;
  }
  if (pageKeyErr.value || pagePathErr.value) return;
  if (Array.from(d.seoTitle).length > 60 || Array.from(d.seoDesc).length > 200) {
    ElMessage.warning('SEO 标题最多 60 字、描述最多 200 字');
    return;
  }
  await runPageOp(async () => {
    const api = await websiteApi();
    if (d.mode === 'create') {
      const res = await api.createPage({ key: d.key.trim(), title, ...(d.path.trim() ? { path: d.path.trim() } : {}) });
      pageKey.value = d.key.trim();
      await afterPageWrite(res);
    } else {
      const patch: { title: string; path?: string; seo: { title: string; description: string } } = { title, seo: { title: d.seoTitle.trim(), description: d.seoDesc.trim() } };
      if (d.key !== 'home' && d.path.trim()) patch.path = d.path.trim();
      const res = await api.updatePage(d.key, patch);
      await afterPageWrite(res);
    }
    pageDialog.value.visible = false;
    ElMessage.success('已保存');
  });
}

async function togglePageVisible(p: PageConfig): Promise<void> {
  await runPageOp(async () => {
    const api = await websiteApi();
    await afterPageWrite(await api.updatePage(p.key, { visible: !p.visible }));
  });
}

async function deletePage(p: PageConfig): Promise<void> {
  try {
    await ElMessageBox.confirm(`删除页面「${p.title}」和它的全部区块？导航里指向它的菜单项需要到「站点设置」里改。发布前都能从版本记录回滚。`, '删除页面', {
      type: 'warning',
      confirmButtonText: '删除',
      cancelButtonText: '取消',
    });
  } catch {
    return;
  }
  await runPageOp(async () => {
    const api = await websiteApi();
    await afterPageWrite(await api.deletePage(p.key));
    if (pageKey.value === p.key) pageKey.value = 'home';
  });
}

async function reorderPages(keys: string[]): Promise<void> {
  await runPageOp(async () => {
    const api = await websiteApi();
    await afterPageWrite(await api.reorderPages(['home', ...keys.filter((k) => k !== 'home')]));
  });
}

function onPageCommand(cmd: string, p: PageConfig): void {
  if (cmd === 'edit') openEditPage(p);
  else if (cmd === 'toggle') togglePageVisible(p);
  else if (cmd === 'delete') deletePage(p);
}

/**
 * FD7：代建模式（Q3 伙伴中心「官网代建」挂了地址改写拦截器后再加载本编辑器）下不显示 S3 自己的「发布」——
 * 发布只走代建横幅上的「提交发布申请 / 发布上线」（企业确认链路）；拦截器在编辑器挂载前装好，这里取一次即可。
 */
const delegating = Boolean(currentDelegateGrant());

async function goPublish(): Promise<void> {
  const ok = await saveNow();
  if (!ok) {
    ElMessage.warning(`先处理没保存的修改：${saveError.value}`);
    return;
  }
  router.push({ name: WEBSITE_ROUTES.publish as never }).catch(() => undefined);
}

const homePage = computed(() => draft.value?.pages.find((p) => p.key === 'home') || null);

// 放在最后：immediate 回调会用到上面声明的所有状态
watch(
  () => [state.phase, state.config] as const,
  ([phase]) => {
    if (state.config && ownSaved && toRaw(state.config) === ownSaved) return;
    if (phase === 'ready' && state.config && (!draft.value || saveState.value === 'saved')) resetDraft();
  },
  { immediate: true },
);
</script>

<template>
  <SiteGate :title="`页面编辑${page ? ` · ${page.title}` : ''}`" fill>
    <template #tags>
      <ElTag v-if="hasUnpublished" type="warning" size="small" effect="plain">有未发布的修改</ElTag>
      <span class="ed-save" :class="`ed-save--${saveState}`">{{ saveText }}</span>
    </template>
    <template #actions>
      <ElButton :disabled="undoStack.length === 0" @click="undo">撤销</ElButton>
      <ElButton :disabled="!preview" @click="openPreviewWindow">预览新窗口</ElButton>
      <ElButton v-if="!delegating" type="primary" @click="goPublish">发布</ElButton>
    </template>

    <div v-if="draft" class="ed">
      <!-- 左栏 -->
      <aside class="ed-left">
        <div class="ed-pages">
          <div class="ed-h6">
            <span>页面</span>
            <a class="ed-link" @click="openCreatePage">+ 新页面</a>
          </div>
          <div v-if="homePage" class="ed-page" :class="{ on: pageKey === 'home' }" @click="switchPage('home')">
            <span class="ed-page__name">🏠 {{ homePage.title }}</span>
            <ElDropdown trigger="click" @command="(c: string | number | object) => onPageCommand(String(c), homePage!)">
              <span class="ed-more" @click.stop>⋯</span>
              <template #dropdown>
                <ElDropdownMenu>
                  <ElDropdownItem command="edit">名称与 SEO</ElDropdownItem>
                </ElDropdownMenu>
              </template>
            </ElDropdown>
          </div>
          <VueDraggable v-model="pageList" :animation="150" handle=".ed-page__drag">
            <div v-for="p in pageList" :key="p.key" class="ed-page" :class="{ on: pageKey === p.key, off: !p.visible }" @click="switchPage(p.key)">
              <span class="ed-page__drag" title="拖动排序">⋮⋮</span>
              <span class="ed-page__name">{{ p.title }}<em v-if="!p.visible">（隐藏）</em></span>
              <ElDropdown trigger="click" @command="(c: string | number | object) => onPageCommand(String(c), p)">
                <span class="ed-more" @click.stop>⋯</span>
                <template #dropdown>
                  <ElDropdownMenu>
                    <ElDropdownItem command="edit">名称、地址与 SEO</ElDropdownItem>
                    <ElDropdownItem command="toggle">{{ p.visible ? '隐藏页面' : '显示页面' }}</ElDropdownItem>
                    <ElDropdownItem command="delete" divided>删除页面</ElDropdownItem>
                  </ElDropdownMenu>
                </template>
              </ElDropdown>
            </div>
          </VueDraggable>
        </div>

        <div class="ed-secs">
          <div class="ed-h6">
            <span>{{ page?.title || '' }} 的区块</span>
            <a class="ed-link" @click="addVisible = true">+ 添加区块</a>
          </div>
          <div v-if="draft.header" class="sec-item sec-item--fixed" :class="{ on: selected?.kind === 'header' }" @click="selected = { kind: 'header' }">
            <span class="sec-item__n">{{ defTitle(draft.header.type) }}<br /><small>{{ variantTitle(draft.header.type, draft.header.variant) }} · 全站共用</small></span>
            <span class="sec-item__fixed">固定</span>
          </div>
          <VueDraggable v-model="sections" :animation="150" handle=".sec-item__h">
            <div
              v-for="s in sections"
              :key="s.id"
              class="sec-item"
              :class="{ on: selected?.kind === 'section' && selected.id === s.id, off: !s.visible }"
              @click="selectSection(s.id)"
            >
              <span class="sec-item__h" title="拖动排序">⋮⋮</span>
              <span class="sec-item__n">
                {{ defTitle(s.type) }}<br />
                <small>{{ variantTitle(s.type, s.variant) }}<template v-if="s.source && s.source.column_id"> · 表单数据</template></small>
              </span>
              <ElTooltip :content="s.visible ? '隐藏' : '显示'" placement="top">
                <button type="button" class="sec-item__b" @click.stop="toggleVisible(s)">{{ s.visible ? '👁' : '⊘' }}</button>
              </ElTooltip>
              <ElTooltip content="删除" placement="top">
                <button type="button" class="sec-item__b sec-item__b--danger" @click.stop="removeSection(s)">✕</button>
              </ElTooltip>
            </div>
          </VueDraggable>
          <p v-if="sections.length === 0" class="ed-muted">这一页还没有区块，点「+ 添加区块」。</p>
          <div v-if="draft.footer" class="sec-item sec-item--fixed" :class="{ on: selected?.kind === 'footer' }" @click="selected = { kind: 'footer' }">
            <span class="sec-item__n">{{ defTitle(draft.footer.type) }}<br /><small>{{ variantTitle(draft.footer.type, draft.footer.variant) }} · 全站共用</small></span>
            <span class="sec-item__fixed">固定</span>
          </div>
        </div>
      </aside>

      <!-- 中栏 -->
      <main class="ed-mid">
        <div class="ed-tool">
          <ElRadioGroup v-model="device" size="small">
            <ElRadioButton value="pc">电脑</ElRadioButton>
            <ElRadioButton value="mobile">手机</ElRadioButton>
          </ElRadioGroup>
          <span class="flex-1" />
          <span class="ed-muted">主题：{{ state.catalog.themes.find((t) => t.key === draft!.theme)?.name || draft.theme }}</span>
          <ElButton size="small" text type="primary" @click="router.push({ name: WEBSITE_ROUTES.style as never })">换风格</ElButton>
          <ElButton size="small" @click="schedulePreview(0)">刷新预览</ElButton>
        </div>
        <ElAlert v-for="n in previewNotices" :key="n" class="ed-notice" type="warning" :title="n" :closable="false" show-icon />
        <PreviewFrame :result="preview" :device="device" :loading="previewLoading" :error="previewError" />
      </main>

      <!-- 右栏 -->
      <aside class="ed-right">
        <template v-if="currentRef">
          <h4>{{ defTitle(currentRef.type) }}</h4>
          <p class="ed-muted">
            <template v-if="selected?.kind === 'section'">区块 · {{ currentSection?.visible ? '显示中' : '已隐藏' }}</template>
            <template v-else>全站共用：改这里所有页面一起变</template>
          </p>
          <p v-if="!currentDef" class="ed-warn">区块目录里没有「{{ currentRef.type }}」，可能已下架。可以删掉换一个。</p>
          <template v-if="currentDef">
            <p v-if="currentDef.description" class="ed-desc">{{ currentDef.description }}</p>
            <div v-if="currentDef.variants.length > 1" class="ed-sub">样式</div>
            <div v-if="currentDef.variants.length > 1" class="ed-vars">
              <div v-for="v in currentDef.variants" :key="v.key" class="ed-var" :class="{ on: v.key === currentRef.variant }" :title="v.description" @click="setVariant(v.key)">
                {{ v.title }}
              </div>
            </div>
            <div v-if="canPickSet" class="ed-set">
              <ElButton class="w-full" type="primary" plain @click="setVisible = true">选一套轮播（平台素材）</ElButton>
              <p class="ed-muted">一次换掉整组图片，标题、副标题、按钮都保留</p>
            </div>
            <div class="ed-sub">内容与参数</div>
            <SchemaForm :key="selKey" :schema="currentDef.schema" :value="currentRef.props" :pages="pages" :errors="fieldErrors" @change="onChange" />
            <div v-if="currentSection && currentDef.collection" class="mt-8px">
              <SourcePicker v-model="sourceModel" :slots="currentDef.slots" :required="currentDef.sourceRequired" @change="onChange" />
            </div>
            <div v-if="currentSection" class="ed-ai">
              <AiRewrite :page-key="pageKey" :section="currentSection" @apply="applyAi" />
            </div>
          </template>
        </template>
        <p v-else class="ed-muted">在左边选一个区块</p>
      </aside>
    </div>

    <LibrarySetDialog v-model="setVisible" :slides="slideCount" :single="currentSection?.variant === 'single'" @apply="applySet" />
    <AddSectionDialog v-model="addVisible" :defs="state.catalog.sections" @add="addSection" />

    <ElDialog v-model="pageDialog.visible" :title="pageDialog.mode === 'create' ? '新页面' : '页面设置'" width="480px" append-to-body>
      <ElForm label-width="96px" @submit.prevent>
        <ElFormItem label="页面名称" required>
          <ElInput v-model="pageDialog.title" maxlength="30" show-word-limit placeholder="例如：关于我们" />
        </ElFormItem>
        <ElFormItem v-if="pageDialog.mode === 'create'" label="页面标识" :error="pageKeyErr">
          <ElInput v-model="pageDialog.key" maxlength="32" placeholder="英文，例如 about" />
        </ElFormItem>
        <ElFormItem v-if="pageDialog.key !== 'home'" label="访问路径" :error="pagePathErr">
          <ElInput v-model="pageDialog.path" maxlength="48" :placeholder="`留空 = ${pageDialog.key}`">
            <template #prepend>…/</template>
          </ElInput>
        </ElFormItem>
        <template v-if="pageDialog.mode === 'edit'">
          <ElFormItem label="SEO 标题">
            <ElInput v-model="pageDialog.seoTitle" maxlength="60" show-word-limit placeholder="留空用站点 SEO 标题" />
          </ElFormItem>
          <ElFormItem label="SEO 描述">
            <ElInput v-model="pageDialog.seoDesc" type="textarea" :rows="3" maxlength="200" show-word-limit />
          </ElFormItem>
        </template>
      </ElForm>
      <template #footer>
        <ElButton @click="pageDialog.visible = false">取消</ElButton>
        <ElButton type="primary" @click="submitPage">保存</ElButton>
      </template>
    </ElDialog>
  </SiteGate>
</template>

<style scoped lang="scss">
.ed {
  display: flex;
  flex: 1;
  min-height: 0;
}
.ed-left {
  width: 250px;
  flex-shrink: 0;
  border-right: 1px solid var(--el-border-color-lighter);
  display: flex;
  flex-direction: column;
  min-height: 0;
}
.ed-pages {
  padding: 12px;
  border-bottom: 1px solid var(--el-border-color-lighter);
  max-height: 40%;
  overflow-y: auto;
}
.ed-h6 {
  display: flex;
  font-size: 12px;
  color: var(--el-text-color-secondary);
  margin-bottom: 8px;
}
.ed-link {
  margin-left: auto;
  color: var(--el-color-primary);
  cursor: pointer;
}
.ed-page {
  display: flex;
  align-items: center;
  gap: 4px;
  padding: 6px 8px;
  border-radius: 6px;
  font-size: 13px;
  color: var(--el-text-color-regular);
  cursor: pointer;
  &.on {
    background: var(--el-color-primary-light-9);
    color: var(--el-color-primary);
  }
  &.off {
    opacity: 0.55;
  }
  em {
    font-style: normal;
    font-size: 12px;
  }
}
.ed-page__drag {
  cursor: grab;
  color: var(--el-text-color-placeholder);
}
.ed-page__name {
  flex: 1;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.ed-more {
  padding: 0 4px;
  color: var(--el-text-color-secondary);
  cursor: pointer;
}
.ed-secs {
  padding: 12px;
  flex: 1;
  overflow-y: auto;
}
.sec-item {
  display: flex;
  align-items: center;
  gap: 6px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  padding: 7px 8px;
  margin-bottom: 6px;
  background: var(--el-bg-color);
  font-size: 13px;
  cursor: pointer;
  small {
    color: var(--el-text-color-secondary);
    font-size: 12px;
  }
  &.on {
    border-color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
  }
  &.off {
    opacity: 0.45;
  }
}
.sec-item--fixed {
  background: var(--el-fill-color-lighter);
}
.sec-item__h {
  color: var(--el-text-color-placeholder);
  cursor: grab;
  user-select: none;
}
.sec-item__n {
  flex: 1;
  min-width: 0;
  line-height: 1.4;
}
.sec-item__fixed {
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}
.sec-item__b {
  border: 0;
  background: none;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  padding: 0 2px;
  cursor: pointer;
}
.sec-item__b--danger:hover {
  color: var(--el-color-danger);
}
.ed-mid {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  background: #eceef2;
}
.ed-tool {
  display: flex;
  gap: 8px;
  align-items: center;
  padding: 8px 14px;
  border-bottom: 1px solid var(--el-border-color-lighter);
  background: var(--el-bg-color);
}
.ed-right {
  width: 320px;
  flex-shrink: 0;
  border-left: 1px solid var(--el-border-color-lighter);
  padding: 16px;
  overflow-y: auto;
  h4 {
    font-size: 15px;
    margin-bottom: 2px;
  }
}
.ed-sub {
  margin: 14px 0 6px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.ed-desc {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  margin-top: 6px;
  line-height: 1.6;
}
.ed-vars {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.ed-var {
  border: 1px solid var(--el-border-color);
  border-radius: 6px;
  padding: 5px 10px;
  font-size: 12px;
  cursor: pointer;
  &.on {
    border-color: var(--el-color-primary);
    color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
  }
}
.ed-set {
  margin: 4px 0 10px;
  p {
    margin: 4px 0 0;
  }
}
.ed-ai {
  margin-top: 16px;
  padding-top: 14px;
  border-top: 1px solid var(--el-border-color-lighter);
}
.ed-notice {
  margin: 8px 12px 0;
  width: auto;
  flex-shrink: 0;
}
.ed-muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.ed-warn {
  font-size: 12px;
  color: var(--el-color-warning);
  margin-top: 6px;
}
.ed-save {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  max-width: 420px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.ed-save--error,
.ed-save--invalid {
  color: var(--el-color-danger);
}
.ed-save--dirty,
.ed-save--saving {
  color: var(--el-color-warning);
}
</style>
