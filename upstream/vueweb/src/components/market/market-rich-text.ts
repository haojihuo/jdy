import DOMPurify from 'dompurify';
import { RICH_ATTRS, RICH_TAGS, SAFE_HREF, looksLikeHtml } from './market-rich-text-rules';

export { looksLikeHtml };

let hooked = false;

function ensureHook() {
  if (hooked) return;
  hooked = true;
  DOMPurify.addHook('afterSanitizeAttributes', (node) => {
    if (node.tagName === 'A') {
      const href = node.getAttribute('href') || '';
      if (!SAFE_HREF.test(href)) node.removeAttribute('href');
      node.setAttribute('target', '_blank');
      node.setAttribute('rel', 'noopener noreferrer nofollow');
    }
  });
}

/** 商品介绍 → 安全 HTML（只留排版标签；脚本、事件、样式、图片、iframe 全部去掉） */
export function sanitizeMarketHtml(html: string | null | undefined): string {
  if (!html) return '';
  ensureHook();
  return DOMPurify.sanitize(html, {
    ALLOWED_TAGS: RICH_TAGS,
    ALLOWED_ATTR: [...RICH_ATTRS, 'target', 'rel'],
    ALLOW_DATA_ATTR: false,
    ALLOWED_URI_REGEXP: SAFE_HREF,
  });
}
