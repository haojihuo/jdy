import type {
  AssetDto,
  JsonSchema,
  OverviewDto,
  PageConfig,
  PublishProblem,
  SectionDef,
  SiteConfig,
  SiteDto,
  ThemeDef,
  VersionDto,
  WebsiteApi,
  WriteResult,
} from '@/service/api/website';

/**
 * 企业官网 S3：前端假后端（只在 WEBSITE_API_MODE = 'mock' 或本机 localStorage jdy2_website_api=mock 时加载）。
 * 口径照 S1-接口 §2 / §8；数据存 localStorage（jdy2_website_mock），清掉即回到「未开通」。
 * 预览返回自己拼的 HTML（全部文字转义），只为看页面结构，不代表 S2 的真实外观。
 */

const KEY = 'jdy2_website_mock';

interface MockDb {
  site: SiteDto;
  config: SiteConfig;
  versions: VersionDto[];
  assets: AssetDto[];
}

const LINK = { type: 'string', title: '链接', maxLength: 500, format: 'link', description: '本站页面或 http(s) 地址' } as JsonSchema;
const IMG = (title: string): JsonSchema => ({ type: 'string', title, maxLength: 500, format: 'image' });

function def(type: string, title: string, category: string, variants: [string, string][], schema: JsonSchema, extra: Partial<SectionDef> = {}): SectionDef {
  return {
    type,
    title,
    description: schema.description || '',
    category,
    variants: variants.map(([key, t]) => ({ key, title: t })),
    schema: { type: 'object', ...schema },
    fixture: null,
    collection: false,
    sourceRequired: false,
    slots: {},
    siteLevel: null,
    owner: 'platform',
    price_mode: 'free',
    status: 'listed',
    ...extra,
  };
}

const SECTIONS: SectionDef[] = [
  def('navbar', '导航栏', '结构', [['bar', '通栏'], ['float', '透明悬浮'], ['center', '居中 logo']], {
    properties: { phone: { type: 'string', title: '右侧电话', maxLength: 30, format: 'phone' }, button: { type: 'object', title: '右侧按钮', properties: { text: { type: 'string', title: '按钮文字', maxLength: 8 }, link: LINK } } },
  }, { siteLevel: 'header' }),
  def('footer', '页脚', '结构', [['simple', '简洁'], ['columns', '多列']], {
    properties: { about: { type: 'string', title: '公司简介', maxLength: 200, format: 'textarea' }, show_contact: { type: 'boolean', title: '显示联系方式', default: true }, qr_image: IMG('二维码') },
  }, { siteLevel: 'footer' }),
  def('hero', '首屏大图', '展示', [['carousel', '轮播'], ['single', '单图 + 标语'], ['video', '视频背景']], {
    description: '页面最上方的大图区',
    required: ['slides'],
    properties: {
      slides: { type: 'array', title: '幻灯片', minItems: 1, maxItems: 6, items: { type: 'object', title: '幻灯片', required: ['title'], properties: { image: IMG('背景图'), title: { type: 'string', title: '标题', maxLength: 40 }, subtitle: { type: 'string', title: '副标题', maxLength: 120 }, button: { type: 'object', title: '按钮', properties: { text: { type: 'string', title: '按钮文字', maxLength: 12 }, link: LINK } } } } },
      height: { type: 'integer', title: '高度（像素）', minimum: 300, maximum: 800, default: 520, 'x-widget': 'slider' },
      align: { type: 'string', title: '文字位置', enum: ['left', 'center'], 'x-enumNames': ['居左', '居中'], default: 'left' },
      autoplay: { type: 'boolean', title: '自动播放', default: true },
    },
  }),
  def('stats', '数据亮点', '展示', [['row', '横排数字'], ['icon', '带图标']], {
    properties: { items: { type: 'array', title: '亮点', minItems: 3, maxItems: 6, items: { type: 'object', title: '亮点', properties: { number: { type: 'string', title: '数字', maxLength: 10 }, unit: { type: 'string', title: '单位', maxLength: 6 }, label: { type: 'string', title: '说明', maxLength: 20 } } } } },
  }),
  def('service_grid', '服务宫格', '展示', [['icon4', '图标四列'], ['side', '左图右文'], ['card', '卡片悬浮']], {
    properties: { title: { type: 'string', title: '区块标题', maxLength: 30 }, columns: { type: 'integer', title: '每行几个', enum: [2, 3, 4], default: 4 }, items: { type: 'array', title: '服务项', maxItems: 8, items: { type: 'object', title: '服务项', properties: { icon: { type: 'string', title: '图标', format: 'icon', maxLength: 40 }, name: { type: 'string', title: '名称', maxLength: 20 }, desc: { type: 'string', title: '简介', maxLength: 60 }, link: LINK } } } },
  }),
  def('intro', '图文介绍', '展示', [['left', '左图右文'], ['right', '右图左文'], ['full', '通栏']], {
    properties: { title: { type: 'string', title: '标题', maxLength: 30 }, body: { type: 'string', title: '正文', format: 'richtext', maxLength: 2000 }, image: IMG('图片') },
  }),
  def('case_wall', '案例墙', '内容', [['grid', '网格卡片'], ['scroll', '横向滚动']], {
    properties: { title: { type: 'string', title: '标题', maxLength: 40 }, show_logo: { type: 'boolean', title: '显示客户 logo' } },
  }, { collection: true, slots: { title: { title: '案例名称', type: 'text', required: true }, image: { title: '封面图', type: 'image', required: false }, date: { title: '日期', type: 'date', required: false } } }),
  def('news_list', '新闻列表', '内容', [['list', '图文列表'], ['card', '卡片'], ['feature', '左大右小']], {
    properties: { title: { type: 'string', title: '标题', maxLength: 40 }, show_date: { type: 'boolean', title: '显示日期', default: true } },
  }, { collection: true, slots: { title: { title: '标题', type: 'text', required: true }, date: { title: '日期', type: 'date', required: false }, summary: { title: '摘要', type: 'text', required: false }, body: { title: '正文', type: 'richtext', required: false } } }),
  def('lead_form', '留言 / 预约', '互动', [['single', '单列'], ['side', '左信息右表单']], {
    properties: { title: { type: 'string', title: '标题', maxLength: 30 }, tip: { type: 'string', title: '提交后提示', maxLength: 60 } },
  }),
  def('cta', '号召横幅', '互动', [['band', '通栏背景']], {
    properties: { title: { type: 'string', title: '标题', maxLength: 30 }, button: { type: 'object', title: '按钮', properties: { text: { type: 'string', title: '按钮文字', maxLength: 12 }, link: LINK } } },
  }),
];

const THEMES: ThemeDef[] = [
  { key: 'steady-blue', name: '稳重蓝', description: '深蓝主色 + 橙色点缀，适合安评、职卫、检测机构', is_default: true, dark: false, swatches: ['#1F5FBF', '#F29B30', '#fff', '#f4f7fb'], defaults: { primary: '#1F5FBF', accent: '#F29B30', font: 'sans' }, fonts: [{ key: 'sans', title: '黑体' }, { key: 'serif', title: '宋体' }], owner: 'platform', price_mode: 'free', status: 'listed' },
  { key: 'tech-dark', name: '科技深色', description: '深色背景 + 青色高光，适合制造、科技企业', is_default: false, dark: true, swatches: ['#00B3C7', '#7C5CFF', '#0d1117', '#161b22'], defaults: { primary: '#00B3C7', accent: '#7C5CFF', font: 'sans' }, fonts: [{ key: 'sans', title: '黑体' }], owner: 'platform', price_mode: 'free', status: 'listed' },
  { key: 'clean-white', name: '简约白', description: '大留白、细线条，适合通用企业', is_default: false, dark: false, swatches: ['#111827', '#2563EB', '#fff', '#f9fafb'], defaults: { primary: '#111827', accent: '#2563EB', font: 'sans' }, fonts: [{ key: 'sans', title: '黑体' }, { key: 'rounded', title: '圆体' }], owner: 'platform', price_mode: 'free', status: 'listed' },
];

function seed(): MockDb {
  return {
    site: { id: 1, slug: 'haichuan', status: 'draft', offline: false, maintenance: false, review_status: 'none', review_reason: null, published_version: null, published_at: null, revision: 1, url: `${location.origin}/site/haichuan/`, has_unpublished_changes: true },
    config: {
      schema: 1,
      theme: 'steady-blue',
      brand: { name: '海川安全评价', logo: '', primary: '#1F5FBF', accent: '#F29B30', font: 'sans' },
      nav: [{ title: '首页', link: 'page:home' }, { title: '业务范围', link: 'page:services' }, { title: '资讯中心', link: 'page:news' }, { title: '联系我们', link: 'page:contact' }],
      header: { type: 'navbar', variant: 'bar', props: { phone: '022-0000 0000', button: { text: '预约', link: 'page:contact' } } },
      footer: { type: 'footer', variant: 'columns', props: { about: '专业安全评价与职业卫生技术服务', show_contact: true, qr_image: '' } },
      info: { company: '海川安全卫生评价有限公司', address: '天津市滨海新区示例路 1 号', phone: '022-0000 0000', email: 'service@example.cn', icp: '', police: '', wechat_qr: '', lat: null, lng: null, copyright: '' },
      seo: { title: '海川安全评价', keywords: '安全评价,职业卫生', description: '海川安全卫生评价有限公司，提供安全评价、职业卫生检测与评价服务。' },
      analytics: null,
      lead_form: null,
      pages: [
        { key: 'home', title: '首页', path: '', visible: true, seo: null, sections: [
          { id: 's1', type: 'hero', variant: 'carousel', visible: true, props: { height: 520, align: 'left', autoplay: true, slides: [{ image: 'static:themes/steady-blue/hero.jpg', title: '专业评价 守护安全', subtitle: '安全评价 · 职业卫生 · 检测检验', button: { text: '了解业务', link: 'page:services' } }] } },
          { id: 's2', type: 'stats', variant: 'row', visible: true, props: { items: [{ number: '15', unit: '年', label: '行业经验' }, { number: '3000', unit: '+', label: '服务企业' }, { number: '98', unit: '%', label: '客户满意度' }] } },
          { id: 's3', type: 'service_grid', variant: 'icon4', visible: true, props: { title: '我们的服务', columns: 4, items: [{ icon: 'shield', name: '安全评价', desc: '预评价、验收评价、现状评价', link: 'page:services' }, { icon: 'lab', name: '职业卫生', desc: '检测、评价、防护设施', link: 'page:services' }] } },
          { id: 's4', type: 'news_list', variant: 'feature', visible: true, props: { title: '资讯中心', show_date: true }, source: null },
          { id: 's5', type: 'cta', variant: 'band', visible: true, props: { title: '需要一份合规体检？', button: { text: '立即预约', link: 'page:contact' } } },
        ] },
        { key: 'services', title: '业务范围', path: 'services', visible: true, seo: null, sections: [{ id: 's6', type: 'intro', variant: 'left', visible: true, props: { title: '业务范围', body: '<p>覆盖安全评价、职业卫生全流程。</p>', image: '' } }] },
        { key: 'news', title: '资讯中心', path: 'news', visible: true, seo: null, sections: [{ id: 's7', type: 'news_list', variant: 'list', visible: true, props: { title: '资讯中心', show_date: true }, source: null }] },
        { key: 'contact', title: '联系我们', path: 'contact', visible: true, seo: null, sections: [{ id: 's8', type: 'lead_form', variant: 'side', visible: true, props: { title: '预约咨询', tip: '提交后 1 个工作日内回电' } }] },
      ],
    },
    versions: [],
    assets: [{ id: 'demo1', url: `data:image/svg+xml;utf8,${encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="160" height="100"><rect width="160" height="100" fill="#1F5FBF"/></svg>')}`, name: '示例.png', kind: 'image' }],
  };
}

function load(): MockDb | null {
  try {
    const raw = localStorage.getItem(KEY);
    return raw ? (JSON.parse(raw) as MockDb) : null;
  } catch {
    return null;
  }
}

function save(db: MockDb): void {
  localStorage.setItem(KEY, JSON.stringify(db));
}

function clone<T>(v: T): T {
  return JSON.parse(JSON.stringify(v)) as T;
}

function fail(status: number, code: string, message: string, data: unknown = null): never {
  const err = new Error(message) as Error & { response: { status: number; data: unknown } };
  err.response = { status, data: { code, message, data } };
  throw err;
}

function db(): MockDb {
  const d = load();
  if (!d) fail(404, 'SITE_NOT_FOUND', '还没有开通官网');
  return d;
}

function bump(d: MockDb, revision: number): WriteResult {
  if (revision !== d.site.revision) fail(409, 'SITE_REVISION_CONFLICT', '官网刚被其他人改过', { revision: d.site.revision });
  d.site.revision += 1;
  d.site.has_unpublished_changes = true;
  save(d);
  return { revision: d.site.revision, site: clone(d.site) };
}

function esc(v: unknown): string {
  return String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c] as string);
}

function validate(config: SiteConfig): void {
  const errors: { path: string; code: string; message: string }[] = [];
  config.pages.forEach((p, i) =>
    p.sections.forEach((s, j) => {
      const d = SECTIONS.find((x) => x.type === s.type);
      if (!d || d.siteLevel) errors.push({ path: `pages[${i}].sections[${j}].type`, code: 'unknown_section', message: `未知区块 ${s.type}` });
      Object.entries(s.props).forEach(([k, v]) => {
        const ps = d?.schema.properties?.[k];
        if (!ps) errors.push({ path: `pages[${i}].sections[${j}].props.${k}`, code: 'unknown_key', message: `未知参数 ${k}` });
        else if (typeof v === 'string' && ps.maxLength && Array.from(v.replace(/<[^>]*>/g, '')).length > ps.maxLength) {
          errors.push({ path: `pages[${i}].sections[${j}].props.${k}`, code: 'too_long', message: `${ps.title || k}：最多 ${ps.maxLength} 字` });
        }
      });
    }),
  );
  if (errors.length) fail(422, 'SITE_INVALID', errors[0].message, { errors });
}

function renderHtml(config: SiteConfig, pageKey: string, theme?: string): string {
  const page: PageConfig | undefined = config.pages.find((p) => p.key === pageKey) || config.pages[0];
  const t = THEMES.find((x) => x.key === (theme || config.theme)) || THEMES[0];
  const primary = /^#[0-9a-f]{3,8}$/i.test(config.brand.primary) ? config.brand.primary : t.defaults.primary;
  const accent = /^#[0-9a-f]{3,8}$/i.test(config.brand.accent) ? config.brand.accent : t.defaults.accent;
  const bg = t.dark ? '#0d1117' : '#fff';
  const fg = t.dark ? '#e6edf3' : '#1f2329';
  const nav = config.nav.map((n) => `<span>${esc(n.title)}</span>`).join('');
  const secs = (page?.sections || [])
    .filter((s) => s.visible)
    .map((s) => {
      const d = SECTIONS.find((x) => x.type === s.type);
      const p = s.props as Record<string, unknown>;
      const title = esc(p.title ?? (Array.isArray(p.slides) && p.slides[0] ? (p.slides[0] as Record<string, unknown>).title : '') ?? '');
      const src = s.source && s.source.column_id ? `<p class="m">数据来自表单 #${esc(s.source.column_id)}，${esc(s.source.limit ?? 6)} 条</p>` : '';
      const body = s.type === 'hero' ? 'hero' : 'blk';
      return `<section class="${body}"><small>${esc(d?.title || s.type)} · ${esc(s.variant)}</small><h2>${title || esc(d?.title || '')}</h2>${src}</section>`;
    })
    .join('');
  return `<!doctype html><html><head><meta charset="utf-8"><title>${esc(page?.title)}</title><style>
body{margin:0;font-family:-apple-system,"PingFang SC",sans-serif;background:${bg};color:${fg}}
header{display:flex;gap:20px;align-items:center;padding:16px 40px;border-bottom:1px solid #8883}header b{color:${primary};margin-right:auto}
section{padding:48px 40px;border-bottom:1px dashed #8883}section small{color:${accent}}section h2{margin:6px 0}
.hero{background:linear-gradient(120deg,${primary},${accent});color:#fff;min-height:220px}.m{opacity:.7;font-size:13px}
footer{padding:28px 40px;background:#1f2329;color:#ccc;font-size:13px}@media(max-width:768px){header,section,footer{padding-left:16px;padding-right:16px}header span{display:none}}
</style></head><body><header><b>${esc(config.brand.name)}</b>${nav}</header>${secs}<footer>${esc(config.info.company)} ｜ ${esc(config.info.icp || 'ICP 备案号未填写')} ｜ 演示预览（mock）</footer></body></html>`;
}

export function createMockWebsiteApi(): WebsiteApi {
  return {
    async getSite() {
      const d = load();
      if (!d) {
        // 演示：第一次进来直接给一个起好的站（S4 向导未接入时也能看编辑器）
        const s = seed();
        save(s);
        return { site: clone(s.site), config: clone(s.config) };
      }
      return { site: clone(d.site), config: clone(d.config) };
    },
    async saveConfig(config, revision) {
      const d = db();
      validate(config);
      const r = bump(d, revision);
      d.config = clone(config);
      save(d);
      return r;
    },
    async patchSettings(patch, revision) {
      const d = db();
      const r = bump(d, revision);
      d.config = { ...d.config, ...clone(patch) } as SiteConfig;
      save(d);
      return { ...r, config: clone(d.config) };
    },
    async getCatalog() {
      return { sections: clone(SECTIONS), themes: clone(THEMES) };
    },
    async createPage(input) {
      const d = db();
      if (d.config.pages.some((p) => p.key === input.key)) fail(422, 'SITE_INVALID', '已有同名页面', { errors: [{ path: 'key', code: 'duplicate', message: '已有同名页面' }] });
      d.config.pages.push({ key: input.key, title: input.title, path: input.path || input.key, visible: true, seo: null, sections: [] });
      return { ...bump(d, d.site.revision), config: clone(d.config) };
    },
    async updatePage(key, patch) {
      const d = db();
      const p = d.config.pages.find((x) => x.key === key);
      if (!p) fail(404, 'PAGE_NOT_FOUND', '页面不存在');
      Object.assign(p, clone(patch));
      return { ...bump(d, d.site.revision), config: clone(d.config) };
    },
    async deletePage(key) {
      const d = db();
      if (key === 'home') fail(422, 'SITE_INVALID', '首页不能删除');
      d.config.pages = d.config.pages.filter((p) => p.key !== key);
      return { ...bump(d, d.site.revision), config: clone(d.config) };
    },
    async reorderPages(keys) {
      const d = db();
      d.config.pages.sort((a, b) => keys.indexOf(a.key) - keys.indexOf(b.key));
      return { ...bump(d, d.site.revision), config: clone(d.config) };
    },
    async preview(req) {
      const d = db();
      const config = req.config || d.config;
      return { html: renderHtml(config, req.page || 'home') };
    },
    async publishCheck() {
      const d = db();
      const problems: PublishProblem[] = [];
      if (!d.config.info.icp.trim()) problems.push({ code: 'icp_missing', message: 'ICP 备案号未填写', path: 'info.icp', level: 'fail' });
      const usesLead = d.config.pages.some((p) => p.sections.some((s) => s.type === 'lead_form' && s.visible));
      if (usesLead && !d.config.lead_form) problems.push({ code: 'lead_form_unbound', message: '页面里有留言区块，但还没绑定接收留言的表单', path: 'lead_form', level: 'fail' });
      return { ok: !problems.some((p) => p.level === 'fail'), problems };
    },
    async publish(note) {
      const d = db();
      if (!d.config.info.icp.trim()) fail(422, 'SITE_INVALID', '发布前请先填写 ICP 备案号', { errors: [{ path: 'info.icp', code: 'required', message: 'ICP 备案号必填' }] });
      d.versions.forEach((v) => {
        if (v.status === 'live') v.status = 'superseded';
      });
      const version = (d.versions[0]?.version || 0) + 1;
      const v: VersionDto = { version, status: 'live', note, created_at: new Date().toISOString(), published_at: new Date().toISOString(), operator: '我', config: clone(d.config) };
      d.versions.unshift(v);
      Object.assign(d.site, { status: 'published', published_version: version, published_at: v.published_at, has_unpublished_changes: false });
      save(d);
      return clone({ ...v, config: null });
    },
    async unpublish() {
      const d = db();
      d.site.status = 'unpublished';
      save(d);
    },
    async versions() {
      return db().versions.map((v) => ({ ...v, config: null }));
    },
    async version(v) {
      const found = db().versions.find((x) => x.version === v);
      if (!found) fail(404, 'VERSION_NOT_FOUND', '版本不存在');
      return clone(found);
    },
    async rollback(v, reason) {
      const d = db();
      const target = d.versions.find((x) => x.version === v);
      if (!target) fail(404, 'VERSION_NOT_FOUND', '版本不存在');
      d.versions.forEach((x) => {
        if (x.status === 'live') x.status = 'superseded';
      });
      target.status = 'live';
      target.note = `${target.note}（回滚：${reason}）`;
      Object.assign(d.site, { status: 'published', published_version: v, published_at: new Date().toISOString() });
      save(d);
      return clone({ ...target, config: null });
    },
    async checkSlug(slug) {
      if (['www', 'admin', 'api', 'taken'].includes(slug)) return { available: false, reason: '已被占用或是保留词' };
      return { available: true };
    },
    async changeSlug(slug) {
      const d = db();
      const old = d.site.slug;
      d.site.slug = slug;
      d.site.url = (d.site.url || '').replace(`/site/${old}/`, `/site/${slug}/`);
      return bump(d, d.site.revision);
    },
    async overview(): Promise<OverviewDto> {
      const d = db();
      const days = Array.from({ length: 7 }, (_, i) => {
        const day = new Date(Date.now() - (6 - i) * 86400000).toISOString().slice(0, 10);
        return { day, pv: d.site.published_version ? 20 + ((i * 37) % 50) : 0, uv: d.site.published_version ? 10 + ((i * 17) % 20) : 0 };
      });
      return {
        url: d.site.url,
        status: d.site.status,
        offline: d.site.offline,
        maintenance: d.site.maintenance,
        review_status: d.site.review_status,
        review_reason: d.site.review_reason,
        published_version: d.site.published_version,
        published_at: d.site.published_at,
        visits: days,
        visits_7d: days.reduce((a, x) => a + x.pv, 0),
        leads_total: d.site.published_version ? 12 : 0,
        leads_7d: d.site.published_version ? 3 : 0,
      };
    },
    async uploadAsset(file) {
      const d = db();
      const url = await new Promise<string>((resolve) => {
        const r = new FileReader();
        r.onload = () => resolve(String(r.result || ''));
        r.readAsDataURL(file);
      });
      const a: AssetDto = { id: `m${Date.now().toString(36)}`, url: url.length < 400_000 ? url : '', name: file.name, kind: file.type.startsWith('image/') ? 'image' : 'file' };
      d.assets.unshift(a);
      save(d);
      return a;
    },
    async listAssets() {
      return clone(db().assets);
    },
    // 假后端没有平台素材库
    async libraryFacets() {
      return { total: { items: 0, sets: 0 }, styles: [], industries: [], colors: [] };
    },
    async libraryItems() {
      return { items: [], total: 0, page: 1 };
    },
    async librarySets() {
      return { items: [], total: 0, page: 1 };
    },
    async libraryResolve() {
      return [];
    },
    async librarySource() {
      return { type: '', page: '', file: '', author: '', license: '', license_url: '' };
    },
    async aiRewrite(req) {
      const out = clone(req.props);
      const touch = (v: unknown): unknown => {
        if (typeof v === 'string' && v && !/^(page:|asset:|lib:|static:|https?:|#)/.test(v) && !/^#[0-9a-f]{3,8}$/i.test(v)) {
          return req.mode === 'concise' ? v.slice(0, Math.max(4, Math.ceil(v.length * 0.7))) : `${v}（${{ professional: '专业版', qualification: '资质齐全', cases: '案例丰富', custom: '按要求', concise: '' }[req.mode]}）`;
        }
        if (Array.isArray(v)) return v.map(touch);
        if (v && typeof v === 'object') return Object.fromEntries(Object.entries(v).map(([k, x]) => [k, touch(x)]));
        return v;
      };
      return { props: touch(out) as Record<string, unknown>, points_used: 2 };
    },
  };
}
