/**
 * jdy2：富文本内容的统一白名单（安全整改 S05-03）。凡是把「别人写的 HTML」交给编辑器或 v-html 之前都过它。
 *
 * 为什么要在交给编辑器「之前」：wangEditor 解析内容时直接 innerHTML 到活页面的 div 上，<img onerror> 当场就执行，
 * 事后再改内容已经晚了。登录凭证在 localStorage 里，执行一次就等于交出账号。
 *
 * 规则（三份保持一致：本文件、mobile-h5/utils/core/rich-html.js、服务端 RichHtmlSanitizer.php）：
 *   - 标签、属性、CSS 属性、链接协议全部白名单，解析交给 DOMPurify，不用正则去「找坏东西」；
 *   - 地址不合规或为空的链接整个去掉、只留文字（不能只去掉地址，否则编辑器里一点就刷新页面）；
 *   - 第三方视频 iframe 只留列出的播放器域名，input 只留待办的复选框；
 *   - 属性值里的双引号要处理掉：编辑器取内容时把 src / alt / poster / 链接原样拼进 HTML（不转义），
 *     值里带引号的「安全」属性会在那一步变成真的事件属性（第二次成形）；
 *   - 什么都没去掉时原样返回传入的字符串，一个字都不变：编辑器是双向绑定的，变了会来回触发更新。
 */
import DOMPurify from 'dompurify';

const words = (s: string) => new Set(s.trim().split(/\s+/));

const TAGS = words(`
  p br hr span div h1 h2 h3 h4 h5 h6 strong b em i u s del ins strike sub sup small big mark font center tt kbd samp var abbr cite q
  address time wbr blockquote pre code ul ol li dl dt dd table caption colgroup col thead tbody tfoot tr td th a img figure figcaption
  video audio source iframe input section article header footer main aside nav details summary ruby rt rp bdi bdo
`);

const GLOBAL_ATTRS = words('style title align dir lang width height class data-w-e-type data-w-e-is-void data-w-e-is-inline');
const CELL = 'colspan rowspan valign nowrap bgcolor scope headers';
const TAG_ATTRS: Record<string, Set<string>> = {
  a: words('href target rel'),
  img: words('src alt data-href border hspace vspace loading referrerpolicy'),
  table: words('border cellpadding cellspacing bgcolor bordercolor frame rules summary'),
  thead: words('valign bgcolor'),
  tbody: words('valign bgcolor'),
  tfoot: words('valign bgcolor'),
  tr: words('valign bgcolor'),
  td: words(CELL),
  th: words(CELL),
  col: words('span valign'),
  colgroup: words('span valign'),
  ol: words('start type reversed'),
  ul: words('type'),
  li: words('value type'),
  font: words('color size face'),
  hr: words('size color noshade'),
  video: words('src poster controls loop muted autoplay preload playsinline webkit-playsinline controlslist'),
  audio: words('src controls loop muted autoplay preload'),
  source: words('src type media'),
  iframe: words('src scrolling border frameborder framespacing allowfullscreen marginwidth marginheight'),
  input: words('type checked disabled'),
  details: words('open'),
  time: words('datetime'),
};

const ALL_ATTRS = [...new Set([...GLOBAL_ATTRS, ...Object.values(TAG_ATTRS).flatMap((s) => [...s])])];

const CSS_PROPS = words(`
  color opacity visibility display float clear direction unicode-bidi writing-mode vertical-align
  background background-color background-image background-size background-position background-repeat background-clip background-origin
  font font-size font-family font-weight font-style font-variant font-stretch line-height letter-spacing word-spacing word-break word-wrap
  overflow-wrap line-break white-space hyphens tab-size quotes
  text-align text-align-last text-decoration text-decoration-line text-decoration-color text-decoration-style text-decoration-thickness
  text-indent text-transform text-overflow text-shadow text-underline-offset text-emphasis text-justify text-wrap
  width height min-width min-height max-width max-height aspect-ratio object-fit object-position box-sizing box-shadow
  overflow overflow-x overflow-y margin margin-top margin-right margin-bottom margin-left margin-block margin-inline
  margin-block-start margin-block-end margin-inline-start margin-inline-end
  padding padding-top padding-right padding-bottom padding-left padding-block padding-inline padding-inline-start padding-inline-end
  outline outline-width outline-style outline-color outline-offset
  list-style list-style-type list-style-position table-layout caption-side empty-cells
  flex flex-direction flex-wrap flex-flow flex-grow flex-shrink flex-basis order justify-content align-items align-self align-content gap row-gap column-gap
  columns column-count column-width page-break-before page-break-after page-break-inside break-before break-after break-inside orphans widows
  -webkit-text-size-adjust -webkit-text-stroke -webkit-text-stroke-width -webkit-tap-highlight-color font-variant-ligatures font-variant-caps
  font-variant-numeric font-variant-east-asian font-variant-alternates font-variant-position font-feature-settings font-kerning font-optical-sizing
  font-size-adjust font-variation-settings text-decoration-skip-ink text-rendering
`);
const QUOTED_CSS = words('font font-family background background-image quotes font-feature-settings font-variation-settings');

/** 允许嵌入的视频播放器域名（完全相等才算） */
export const RICH_IFRAME_HOSTS = words(`
  player.bilibili.com www.bilibili.com v.qq.com player.youku.com open.iqiyi.com www.ixigua.com open.douyin.com player.vimeo.com
  www.youtube.com www.youtube-nocookie.com
`);

const SIZE = /^(?:auto|\d{1,5}(?:\.\d{1,4})?(?:px|%|em|rem|vw|vh|pt|cm|mm|in)?)$/i;

function schemeOf(raw: string): string | null {
  // eslint-disable-next-line no-control-regex
  const url = raw.replace(/[\u0000-\u0020\u007F-\u00A0\u200B-\u200F\u2028\u2029\uFEFF]/g, '');
  const m = /^([a-z][a-z0-9+.-]*):/i.exec(url);
  return m ? m[1].toLowerCase() : null;
}

function urlOk(raw: string, kind: 'link' | 'image' | 'media'): boolean {
  const scheme = schemeOf(raw);
  if (scheme === null || scheme === 'http' || scheme === 'https') return true;
  if (kind === 'link') return scheme === 'mailto' || scheme === 'tel';
  if (scheme === 'blob') return true;
  if (scheme !== 'data') return false;
  return kind === 'image' ? /^\s*data:image\//i.test(raw) : /^\s*data:(?:video|audio)\//i.test(raw);
}

/**
 * 解码之后仍然长得像「引号 / 冒号 / 换行」实体的文字（原文写了两层编码，如 &amp;colon;）：
 * 编辑器把值原样拼回 HTML 后会再被解一层，变成真的冒号或引号
 */
const ENTITY_AGAIN = /&(?=#x?[0-9a-f]|(?:colon|tab|newline);|quot(?![a-z0-9=]))/gi;

/** 网址里的引号和尖括号换成百分号写法（意思不变），免得被编辑器原样拼进 HTML 时截断属性 */
function encodeUrl(url: string): string {
  return url.replace(/["<>`]/g, (c) => `%${c.charCodeAt(0).toString(16).toUpperCase()}`).replace(ENTITY_AGAIN, '%26');
}

function iframeOk(raw: string): boolean {
  // eslint-disable-next-line no-control-regex
  if (!raw || /[\u0000-\u0020\\"<>]/.test(raw)) return false;
  try {
    const u = new URL(raw, 'https://jdy2.invalid/');
    return (u.protocol === 'https:' || u.protocol === 'http:') && !u.username && !u.password && !u.port && RICH_IFRAME_HOSTS.has(u.hostname);
  } catch {
    return false;
  }
}

/** 按分号拆声明；引号、括号里的分号不算 */
function splitDeclarations(css: string): string[] {
  const out: string[] = [];
  let quote = '';
  let depth = 0;
  let from = 0;
  for (let i = 0; i < css.length; i += 1) {
    const c = css[i];
    if (quote) {
      if (c === quote) quote = '';
    } else if (c === '"' || c === "'") quote = c;
    else if (c === '(') depth += 1;
    else if (c === ')') depth = Math.max(0, depth - 1);
    else if (c === ';' && depth === 0) {
      out.push(css.slice(from, i));
      from = i + 1;
    }
  }
  // 引号或括号没配对：后半段归属说不清，不要
  if (!quote && depth === 0) out.push(css.slice(from));
  else out.push('\\');
  return out;
}

function declarationOk(decl: string): boolean {
  const at = decl.indexOf(':');
  if (at < 0) return false;
  const prop = decl.slice(0, at).trim().toLowerCase();
  const value = decl.slice(at + 1).trim();
  if (prop === 'position') return /^(?:static|relative)$/i.test(value);
  if (!CSS_PROPS.has(prop) && !/^(?:border(?:-[a-z]+)*|mso-[a-z-]+)$/.test(prop)) return false;
  // eslint-disable-next-line no-control-regex
  if (/[\\<>{}@`\u0000-\u0008\u000E-\u001F]|\/\*|expression|javascript:|vbscript:/i.test(value)) return false;
  if (value.includes('"') && !QUOTED_CSS.has(prop)) return false;
  const rest = value.replace(/url\(\s*(?:"([^"]*)"|'([^']*)'|([^"'()\s]*))\s*\)/gi, (whole, a, b, c) =>
    urlOk(a ?? b ?? c ?? '', 'image') ? '' : whole,
  );
  if (/url\s*\(|image-set|&/i.test(rest)) return false;
  return true;
}

function cleanStyle(css: string): string {
  const decls = splitDeclarations(css).filter((d) => d.trim());
  const kept = decls.filter(declarationOk);
  return kept.length === decls.length ? css : kept.map((d) => `${d.trim()};`).join(' ');
}

/** 返回处理后的属性值；null = 去掉这个属性 */
function cleanAttr(tag: string, name: string, value: string): string | null {
  if (!GLOBAL_ATTRS.has(name) && !TAG_ATTRS[tag]?.has(name)) return null;
  switch (name) {
    case 'style':
      return cleanStyle(value) || (value.trim() ? null : value);
    case 'class': {
      const kept = value.split(/\s+/).filter((c) => /^(?:language|lang|w-e|hljs|token)(?:-[\w+#-]+)?$/.test(c));
      if (!kept.length) return value.trim() ? null : value;
      return kept.length === value.split(/\s+/).length ? value : kept.join(' ');
    }
    case 'href':
      return urlOk(value, 'link') ? encodeUrl(value) : null;
    case 'src':
      if (tag === 'iframe') return iframeOk(value) ? value : null;
      return urlOk(value, tag === 'img' ? 'image' : 'media') ? encodeUrl(value) : null;
    case 'poster':
      return urlOk(value, 'image') ? encodeUrl(value) : null;
    case 'data-href': {
      // 编辑器读它时会先 decodeURIComponent 一遍，所以按解码后的值判断；解不开的会让编辑器报错，也不要
      try {
        const decoded = decodeURIComponent(value);
        return /["<>]/.test(decoded) || decoded.search(ENTITY_AGAIN) >= 0 || !urlOk(decoded, 'link') || !urlOk(value, 'link') ? null : value;
      } catch {
        return null;
      }
    }
    case 'alt':
      return value.replace(/"/g, "'").replace(ENTITY_AGAIN, '');
    case 'title':
      return value;
    case 'target':
      return /^_(?:blank|self|parent|top)$/i.test(value) || value === '' ? value : null;
    case 'width':
    case 'height':
      return value === '' || SIZE.test(value.trim()) ? value : null;
    default:
      return /["<>]/.test(value) || value.search(ENTITY_AGAIN) >= 0 ? null : value;
  }
}

/** 浏览器和 DOMPurify 认地址前会先去掉的空白 */
// eslint-disable-next-line no-control-regex
const URL_SPACE = /[\u0000-\u0020\u007F-\u00A0\u1680\u180E\u2000-\u200F\u2028\u2029\u205F\u3000\uFEFF]/g;

/**
 * 链接清理后还有没有能点的地址。没有的（weixin://、javascript:、空地址）整个 <a> 去掉、只留文字：
 * 光去掉 href 的话，编辑器会重新写成 <a href="">，一点就刷新页面、丢掉没保存的内容
 */
function linkUsable(raw: string | null): boolean {
  const href = raw === null ? null : cleanAttr('a', 'href', raw);
  if (href === null) return false;
  const bare = href.replace(URL_SPACE, '');
  return bare !== '' && CONFIG.ALLOWED_URI_REGEXP.test(bare);
}

type Purifier = ReturnType<typeof DOMPurify>;
let purifier: Purifier | null = null;

/** 单独一个实例：钩子挂在共用实例上会影响别处（打印、AI 回答），别处的钩子也会影响这里 */
function getPurifier(): Purifier {
  if (purifier) return purifier;
  const p = DOMPurify(window);
  p.addHook('uponSanitizeElement', (node, data) => {
    const el = node as Element;
    if (data.tagName === 'iframe' && !iframeOk(el.getAttribute('src') ?? '')) el.parentNode?.removeChild(el);
    if (data.tagName === 'input' && (el.getAttribute('type') ?? '').toLowerCase() !== 'checkbox') el.parentNode?.removeChild(el);
    // 每个 <a> 都重新设一次：不在白名单的标签，DOMPurify 去掉标签、留下并继续检查里面的内容
    if (data.tagName === 'a') data.allowedTags.a = linkUsable(el.getAttribute('href'));
  });
  p.addHook('uponSanitizeAttribute', (node, data) => {
    const next = cleanAttr(node.nodeName.toLowerCase(), data.attrName, data.attrValue);
    if (next === null) data.keepAttr = false;
    else data.attrValue = next;
  });
  purifier = p;
  return p;
}

const CONFIG = {
  ALLOWED_TAGS: [...TAGS, '#text'],
  ALLOWED_ATTR: ALL_ATTRS,
  ALLOW_DATA_ATTR: false,
  ALLOW_ARIA_ATTR: false,
  // 协议由上面的钩子按标签判断，这里只是再兜一层
  ALLOWED_URI_REGEXP: /^(?:(?:https?|mailto|tel|blob):|[^a-z]|[a-z+.-]+(?:[^a-z+.\-:]|$))/i,
};

const TAIL = '<wbr>';

let last: { input: string; output: string } | null = null;

/** 清理一段富文本。没有需要去掉的东西时，返回值和传入的字符串完全相同。 */
export function jdy2SanitizeRichHtml(html: unknown): string {
  const input = String(html ?? '');
  if (!input.includes('<')) return input;
  if (last?.input === input) return last.output;
  let output: string;
  try {
    const p = getPurifier();
    if (!p.isSupported) throw new Error('DOMPurify unsupported');
    const cleaned = String(p.sanitize(input, CONFIG));
    // 在不会执行、不会加载的 <template> 里原样解析一遍再写出来：和清理结果一致，说明一样都没去掉
    const tpl = document.createElement('template');
    // 末尾加一个记号再比：内容停在没写完的标签上（<img src=x onerror=…，没有 >）时，单独解析什么都没有，
    // 可编辑器会在前后拼上 <div></div>，标签就补全了。记号没有原样留在最后，就说明停在半截，不能原样返回
    tpl.innerHTML = input + TAIL;
    output = tpl.innerHTML === cleaned + TAIL ? input : cleaned;
  } catch {
    // 清理不了就当纯文字显示，绝不把原文交出去
    output = input.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }
  last = { input, output };
  return output;
}
