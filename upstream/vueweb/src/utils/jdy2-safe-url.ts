/**
 * jdy2：用户可控地址的统一把关（审计 Z-030 / Z-066 / Z-105 / Z-106 / Z-108 / Z-172）。
 *
 * 为什么单独放一个文件：平台 token 放在 localStorage，任何一处把 `javascript:` 之类地址
 * 交给 window.open / a.href / iframe.src / v-html 都等于交出账号。各处自己写正则容易漏，
 * 所以只留这一份白名单，上游文件由 overlay/patches.d/70-frontend.mjs 接进来。
 *
 * 规则是「白名单」而不是「黑名单」：只认 http / https / blob 和同源相对路径，其余一律拒绝。
 */
import DOMPurify from 'dompurify';

/** 去掉浏览器解析地址时会忽略的字符（制表、换行、首尾控制字符），防止 `java\nscript:` 这类绕过 */
function normalizeUrlInput(raw: unknown): string {
  // eslint-disable-next-line no-control-regex
  return String(raw ?? '').replace(/[\u0000-\u001F\u007F]/g, '').trim();
}

function schemeOf(url: string): string | null {
  const m = /^([a-z][a-z0-9+.-]*):/i.exec(url);
  return m ? m[1].toLowerCase() : null;
}

/**
 * 能不能交给 window.open / a.href。
 * 放行：http、https、blob（本页生成的下载地址）、同源相对路径（/a、./a、a、?a、#a）。
 * 拒绝：javascript / data / vbscript / file 等一切其它协议，以及 `//host` 这种协议相对地址
 * （它会跟着当前协议跳到任意外域，调用方要的是「站内相对路径」）。
 */
export function jdy2IsSafeUrl(raw: unknown): boolean {
  const url = normalizeUrlInput(raw);
  if (!url) return false;
  // 反斜杠在浏览器里等同于斜杠：`/\host`、`\\host` 也是协议相对地址
  if (/^[\\/]{2}/.test(url)) return false;
  const scheme = schemeOf(url);
  if (scheme === null) return true;
  return scheme === 'http' || scheme === 'https' || scheme === 'blob';
}

/** 只认 http / https 绝对地址（调研来源链接等「一定是外部网页」的场合） */
export function jdy2IsHttpUrl(raw: unknown): boolean {
  const url = normalizeUrlInput(raw);
  const scheme = schemeOf(url);
  if (scheme !== 'http' && scheme !== 'https') return false;
  try {
    // eslint-disable-next-line no-new
    new URL(url);
    return true;
  } catch {
    return false;
  }
}

/**
 * 代替裸的 window.open(url)。地址不在白名单里就不打开，返回 false 让调用方自己提示。
 * 一律带 noopener：新窗口拿不到 window.opener，也就动不了本页。
 */
export function safeOpenUrl(raw: unknown, target = '_blank'): boolean {
  const url = normalizeUrlInput(raw);
  if (!jdy2IsSafeUrl(url)) return false;
  window.open(url, target, 'noopener,noreferrer');
  return true;
}

/** 拼进 HTML 属性 / 文本前的完整转义（只换引号是不够的，`<`、`&` 也能把属性截断） */
export function jdy2EscapeHtml(raw: unknown): string {
  return String(raw ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

/**
 * v-html 之前的最后一道净化。配置跟上游打印模块（print-value-formatter.ts 的 sanitizeHtml）保持一致，
 * 另外把链接协议收紧到 http / https / mailto / tel / 相对路径；图片允许 data:image（富文本里粘贴的图）。
 * 已经净化过的内容再过一遍结果不变，所以可以放心叠在现有净化后面。
 */
export function jdy2SanitizeHtml(html: unknown): string {
  const input = String(html ?? '');
  if (!input) return '';
  try {
    return DOMPurify.sanitize(input, {
      USE_PROFILES: { html: true },
      FORBID_TAGS: ['iframe', 'object', 'embed', 'form', 'input', 'script', 'style'],
      ALLOW_DATA_ATTR: false,
      // 比 DOMPurify 默认值少了 ftp / callto / sms / cid / xmpp / matrix；img 的 data: 图片仍由 DOMPurify 自己按标签放行
      ALLOWED_URI_REGEXP: /^(?:(?:https?|mailto|tel|blob):|[^a-z]|[a-z+.\-]+(?:[^a-z+.\-:]|$))/i,
    });
  } catch {
    // DOMPurify 不可用（极旧浏览器）时宁可不显示富文本，也不把原文交给 v-html
    return jdy2EscapeHtml(input);
  }
}

/** 富文本里哪些属性会被浏览器当成地址去加载 / 跳转 */
const URL_ATTRS = ['href', 'src', 'xlink:href', 'action', 'formaction', 'poster', 'data'];

function isSafeRichTextAttrUrl(attr: string, value: string): boolean {
  const url = normalizeUrlInput(value);
  if (!url) return true;
  const scheme = schemeOf(url);
  if (scheme === null) return true;
  if (scheme === 'http' || scheme === 'https' || scheme === 'blob') return true;
  if (attr === 'href') return scheme === 'mailto' || scheme === 'tel';
  // 粘贴进富文本的图片 / 视频封面是 data:image，放行；data:text/html 之类不放
  if (attr === 'src' || attr === 'poster') return /^data:(?:image|video|audio)\//i.test(url);
  return false;
}

/**
 * 富文本（wangEditor）内容里危险地址的定点清除（Z-172）。
 * 已停用：富文本一律改用 ./jdy2-rich-html 的 jdy2SanitizeRichHtml（S05-03），这里只为方便回退而保留，不要再引用。
 *
 * 为什么不整段过 DOMPurify：编辑器对 v-model 是双向的，整段重排后的 HTML 和编辑器自己吐出来的
 * 不一定逐字相同，会来回触发更新。这里只在「确实有危险地址」时才改字符串，改完就不再命中，
 * 没有危险地址时原样返回（绝大多数情况），不会改动用户内容，也不会形成循环。
 */
export function jdy2NeutralizeHtmlLinks(html: unknown): string {
  const input = String(html ?? '');
  // 快速路径：没有冒号协议也没有事件属性，就不解析
  // （data:image / video / audio 是粘贴进来的媒体，属于正常内容，不算命中，免得每次输入都去解析几 MB 的 base64）
  const compact = input.replace(/\s+/g, '');
  // 属性值里的实体会被浏览器解码（java&#115;cript:），所以带数字实体 / &colon; 的也走慢路径，按解码后的值判断
  const suspicious =
    /(?:javascript|vbscript|file):|data:(?!image\/|video\/|audio\/)/i.test(compact) ||
    /&#|&colon;|&tab;|&newline;/i.test(input) ||
    /[\s/"']on[a-z]+\s*=/i.test(input); // R2-23：<svg/onload=…> 这种前面不是空白的写法也要命中
  if (!suspicious) {
    return input;
  }
  if (typeof document === 'undefined') return input;
  const tpl = document.createElement('template');
  tpl.innerHTML = input;
  let dirty = false;
  tpl.content.querySelectorAll('*').forEach((el) => {
    Array.from(el.attributes).forEach((attr) => {
      const name = attr.name.toLowerCase();
      if (name.startsWith('on')) {
        el.removeAttribute(attr.name);
        dirty = true;
        return;
      }
      if (URL_ATTRS.includes(name) && !isSafeRichTextAttrUrl(name, attr.value)) {
        el.removeAttribute(attr.name);
        dirty = true;
      }
    });
    const tag = el.tagName.toLowerCase();
    if (tag === 'script' || tag === 'iframe' || tag === 'object' || tag === 'embed') {
      el.remove();
      dirty = true;
    }
  });
  return dirty ? tpl.innerHTML : input;
}

/**
 * iframe 容器页（上游 /iframe-page/:url）能不能加载这个地址（Z-030）。
 * 只认 https，且主机在白名单里：本站，加上构建时 VITE_IFRAME_PAGE_ALLOWED_HOSTS 列出的主机（逗号分隔，可写 *.example.com）。
 * 默认白名单只有本站，等于「外部地址一律不嵌」；javascript: / data: 之类根本过不了 https 这一关。
 */
export function jdy2IsAllowedIframePageUrl(raw: unknown): boolean {
  const input = normalizeUrlInput(raw);
  if (!input) return false;
  let parsed: URL;
  try {
    parsed = new URL(input);
  } catch {
    return false;
  }
  if (parsed.protocol !== 'https:') return false;
  if (parsed.username || parsed.password) return false;
  // R2-24：本站这一项比完整的源（协议 + 主机 + 端口），同一台机器别的端口上的服务不算本站
  if (typeof window !== 'undefined' && window.location.protocol === 'https:' && parsed.origin === window.location.origin) {
    return true;
  }
  const host = parsed.hostname.toLowerCase();
  const allowed = String(import.meta.env.VITE_IFRAME_PAGE_ALLOWED_HOSTS ?? '')
    .split(',')
    .map((s) => s.trim().toLowerCase())
    .filter(Boolean);
  // 白名单里的外部主机只认默认端口（443），要嵌别的端口请把服务挂到 443 的路径下
  if (parsed.port && parsed.port !== '443') return false;
  return allowed.some((rule) => {
    if (rule.startsWith('*.')) return host.endsWith(rule.slice(1)) && host.length > rule.length - 1;
    return host === rule;
  });
}
