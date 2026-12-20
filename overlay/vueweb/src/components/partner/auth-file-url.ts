/**
 * 需要登录才能读的站内文件地址判定（F3 修复 E08 P1-2）：纯函数，便于单测。
 * 伙伴体系的文件代理 /api/v1/partner/files/{id}（Logo、资质证书、案例图、合作附件、会话图片）按「查看企业」判权、加水印，
 * 浏览器 <img src> / <a href> 直连不带 Authorization → 401。这类地址要带 token 取成 blob 再展示，不能改成公开地址。
 */
const AUTH_PREFIXES = ['/api/v1/partner/files/'];

/** 是否是需要带登录凭证读取的站内地址（只认同源相对路径，绝对地址 / 协议相对地址一律否） */
export function needsAuthFetch(url: unknown): url is string {
  if (typeof url !== 'string' || !url.startsWith('/') || url.startsWith('//')) return false;
  return AUTH_PREFIXES.some((p) => url.startsWith(p)) && !url.includes('..');
}

/** 直接可放进 <img src> 的地址：https、站内相对路径、blob:；其余（javascript:、data:、http:）一律丢掉 */
export function safeDirectSrc(url: unknown): string {
  if (typeof url !== 'string' || !url) return '';
  if (url.startsWith('blob:') || url.startsWith('https://')) return url;
  if (url.startsWith('/') && !url.startsWith('//')) return url;
  return '';
}
