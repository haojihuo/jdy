/**
 * 商品介绍富文本的白名单（F3 修复 E07 P2-3 / E08 P2-11）：纯数据 + 纯函数，便于单测；真正的清洗在 market-rich-text.ts 用 DOMPurify。
 * 介绍是服务商写的 HTML（<p>、<h3>、<ul><li>…），原来按文本显示成标签原文；这里只放排版类标签，
 * 不放 img / iframe / style / form / 任何事件属性；链接只认 https / 站内相对路径，新窗口打开并断开 opener。
 */
export const RICH_TAGS = ['p', 'br', 'h2', 'h3', 'h4', 'h5', 'ul', 'ol', 'li', 'strong', 'b', 'em', 'i', 'u', 's', 'blockquote', 'code', 'pre', 'a', 'span', 'hr', 'table', 'thead', 'tbody', 'tr', 'th', 'td'];

export const RICH_ATTRS = ['href', 'title', 'colspan', 'rowspan'];

/** 允许的链接：https:// 或站内 /path（不收 //host、javascript:、data: 等） */
export const SAFE_HREF = /^(?:https:\/\/|\/(?!\/))/i;

/** 是否像 HTML（有成对 / 自闭合的已知标签）；不像就按纯文本显示（保留换行） */
export function looksLikeHtml(text: string | null | undefined): boolean {
  if (!text) return false;
  return /<\/?(p|br|h[1-6]|ul|ol|li|strong|b|em|i|u|s|blockquote|code|pre|a|span|div|hr|table|tr|td|th)\b[^>]*>/i.test(text);
}
