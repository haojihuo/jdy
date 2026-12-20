import { generateUuid } from '@/utils/uuid';

const WECHAT_BIND_STATE_KEY = 'wechat_bind_oauth_state';

export function getWechatOaAppId(): string {
  return String(import.meta.env.VITE_WECHAT_OA_APP_ID ?? '').trim();
}

export function getWechatOaOAuthScope(): string {
  return String(import.meta.env.VITE_WECHAT_OA_OAUTH_SCOPE ?? 'snsapi_userinfo').trim();
}

export function buildWechatBindRedirectUri(): string {
  return `${window.location.origin}/user-center/personal-center`;
}

export function startWechatBindOAuth(): void {
  const appId = getWechatOaAppId();
  if (!appId) {
    throw new Error('未配置微信公众号 AppId（VITE_WECHAT_OA_APP_ID）');
  }

  const state = generateUuid();
  sessionStorage.setItem(WECHAT_BIND_STATE_KEY, state);

  const redirectUri = encodeURIComponent(buildWechatBindRedirectUri());
  const scope = encodeURIComponent(getWechatOaOAuthScope());
  const url =
    `https://open.weixin.qq.com/connect/oauth2/authorize?appid=${encodeURIComponent(appId)}` +
    `&redirect_uri=${redirectUri}&response_type=code&scope=${scope}&state=${encodeURIComponent(state)}#wechat_redirect`;

  window.location.href = url;
}

export function consumeWechatBindCallback(searchParams: URLSearchParams): { code: string } | null {
  const code = searchParams.get('code')?.trim();
  const state = searchParams.get('state')?.trim();
  if (!code || !state) {
    return null;
  }

  const expected = sessionStorage.getItem(WECHAT_BIND_STATE_KEY);
  sessionStorage.removeItem(WECHAT_BIND_STATE_KEY);

  if (!expected || expected !== state) {
    throw new Error('微信授权 state 校验失败，请重新发起绑定');
  }

  return { code };
}

export function clearWechatBindCallbackQuery(router: {
  replace: (location: { path: string }) => void;
}): void {
  router.replace({ path: '/user-center/personal-center' });
}
