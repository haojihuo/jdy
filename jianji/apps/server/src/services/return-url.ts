import { ApiError } from '../util';

/**
 * 编辑器发布后跳回调用方的地址校验（return_url）。
 *  - 只接受白名单 origin（EDITOR_RETURN_ORIGINS）下的 http/https 地址，防止编辑链接被拿来做开放跳转；
 *  - 不允许带用户名密码、不允许 fragment 以外的脚本协议；
 *  - 长度上限 1024。
 * 白名单为空时一律拒绝（调用方不传 return_url 则不受影响）。
 */
export function checkReturnUrl(raw: string, origins: string[]): string {
  if (raw.length > 1024) throw new ApiError(422, 'return_url_invalid', 'return_url 太长');
  let u: URL;
  try {
    u = new URL(raw);
  } catch {
    throw new ApiError(422, 'return_url_invalid', 'return_url 不是合法地址');
  }
  if ((u.protocol !== 'https:' && u.protocol !== 'http:') || u.username || u.password) {
    throw new ApiError(422, 'return_url_invalid', 'return_url 只支持 http/https 地址');
  }
  if (!origins.includes(u.origin)) {
    throw new ApiError(422, 'return_url_not_allowed', `return_url 的来源 ${u.origin} 不在白名单内（EDITOR_RETURN_ORIGINS）`);
  }
  return u.toString();
}

/** 跳回时附带模板与版本，调用方据此直接「同步版本」 */
export function withPublishParams(returnUrl: string, templateId: string, version: number | null): string {
  const u = new URL(returnUrl);
  u.searchParams.set('zy_template', templateId);
  if (version) u.searchParams.set('zy_version', String(version));
  return u.toString();
}
