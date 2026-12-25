import DOMPurify from 'dompurify';
import { RICH_ATTRS, RICH_TAGS, SAFE_HREF, looksLikeHtml } from './market-rich-text-rules';

export { looksLikeHtml };

let purifier: ReturnType<typeof DOMPurify> | null = null;

/** 单独一个实例：钩子挂在共用实例上，进过一次商品详情后，打印、AI 回答里的 http 链接也会跟着被去掉 */
function getPurifier() {
  if (purifier) return purifier;
  purifier = DOMPurify(window);
  purifier.addHook('afterSanitizeAttributes', (node) => {
    if (node.tagName === 'A') {
      const href = node.getAttribute('href') || '';
      if (!SAFE_HREF.test(href)) node.removeAttribute('href');
      node.setAttribute('target', '_blank');
      node.setAttribute('rel', 'noopener noreferrer nofollow');
    }
  });
  return purifier;
}

/** 商品介绍 → 安全 HTML（只留排版标签；脚本、事件、样式、图片、iframe 全部去掉） */
export function sanitizeMarketHtml(html: string | null | undefined): string {
  if (!html) return '';
  return getPurifier().sanitize(html, {
    ALLOWED_TAGS: RICH_TAGS,
    ALLOWED_ATTR: [...RICH_ATTRS, 'target', 'rel'],
    ALLOW_DATA_ATTR: false,
    ALLOWED_URI_REGEXP: SAFE_HREF,
  });
}
