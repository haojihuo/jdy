import { generateUuid } from '@/utils/uuid';

export const WECHAT_OPEN_BIND_STATE_KEY = 'wechat_open_bind_oauth_state';
export const WECHAT_OPEN_LOGIN_STATE_KEY = 'wechat_open_login_oauth_state';
export const WECHAT_OPEN_MEMBER_BIND_STATE_KEY = 'wechat_open_member_bind_oauth_state';

export const WECHAT_BIND_MESSAGE_TYPE = 'wechat-open-platform-bind';
export const WECHAT_LOGIN_MESSAGE_TYPE = 'wechat-open-platform-login';
export const WECHAT_MEMBER_BIND_MESSAGE_TYPE = 'wechat-open-platform-member-bind';

export type WechatOpenOAuthPurpose = 'bind' | 'login' | 'member_bind';

const PURPOSE_META: Record<
  WechatOpenOAuthPurpose,
  { stateKey: string; messageType: string; path: string }
> = {
  bind: {
    stateKey: WECHAT_OPEN_BIND_STATE_KEY,
    messageType: WECHAT_BIND_MESSAGE_TYPE,
    path: '/user-center/wechat-bind-callback',
  },
  login: {
    stateKey: WECHAT_OPEN_LOGIN_STATE_KEY,
    messageType: WECHAT_LOGIN_MESSAGE_TYPE,
    path: '/login/wechat-callback',
  },
  member_bind: {
    stateKey: WECHAT_OPEN_MEMBER_BIND_STATE_KEY,
    messageType: WECHAT_MEMBER_BIND_MESSAGE_TYPE,
    path: '/user-center/wechat-member-bind-callback',
  },
};

export function getWechatOpenAppId(): string {
  return String(import.meta.env.VITE_WECHAT_OPEN_APP_ID ?? '').trim();
}

/** 开放平台扫码回调 origin；未配置时使用当前页面 origin */
export function getWechatOpenRedirectOrigin(): string {
  const configured = String(import.meta.env.VITE_WECHAT_OPEN_REDIRECT_ORIGIN ?? '').trim();
  if (configured) {
    return configured.replace(/\/$/, '');
  }
  return window.location.origin;
}

export function buildWechatOpenRedirectUri(purpose: WechatOpenOAuthPurpose): string {
  return `${getWechatOpenRedirectOrigin()}${PURPOSE_META[purpose].path}`;
}

/** @deprecated 使用 buildWechatOpenRedirectUri('bind') */
export function buildWechatOpenBindRedirectUri(): string {
  return buildWechatOpenRedirectUri('bind');
}

export function createWechatOpenOAuthState(purpose: WechatOpenOAuthPurpose): string {
  const state = generateUuid();
  sessionStorage.setItem(PURPOSE_META[purpose].stateKey, state);
  return state;
}

export function validateWechatOpenOAuthState(
  purpose: WechatOpenOAuthPurpose,
  state: string,
): boolean {
  const stateKey = PURPOSE_META[purpose].stateKey;
  const expected = sessionStorage.getItem(stateKey);
  sessionStorage.removeItem(stateKey);
  return Boolean(expected && expected === state);
}

export function validateWechatOpenBindState(state: string): boolean {
  return validateWechatOpenOAuthState('bind', state);
}

export function validateWechatOpenLoginState(state: string): boolean {
  return validateWechatOpenOAuthState('login', state);
}

export function getWechatOpenMessageType(purpose: WechatOpenOAuthPurpose): string {
  return PURPOSE_META[purpose].messageType;
}

/** 微信 OAuth postMessage 允许的 origin（当前页 + 配置的开放平台回调域） */
export function getWechatOpenAllowedOrigins(): string[] {
  if (typeof window === 'undefined') {
    return [];
  }
  return [...new Set([window.location.origin, getWechatOpenRedirectOrigin()])];
}

export function isWechatOpenMessageOrigin(origin: string): boolean {
  return getWechatOpenAllowedOrigins().includes(origin);
}

// jdy2-audit: Z-066 verify —— 本页发起的扫码：purpose → 发出去的 state 和二维码容器
const jdy2IssuedWechatStates = new Map<
  WechatOpenOAuthPurpose,
  { state: string; containerId: string }
>();

/**
 * 三个扫码监听器统一用这个判断「这条 postMessage 能不能信」。
 * 不是本用途的消息、state 对不上、不是二维码 iframe 发来的，一律返回 false（监听器直接忽略）。
 * 通过后这份 state 立即作废，同一条消息重放无效。
 */
export function jdy2AcceptWechatOpenMessage(
  purpose: WechatOpenOAuthPurpose,
  event: MessageEvent,
): boolean {
  if (!isWechatOpenMessageOrigin(event.origin)) return false;
  const data = event.data as { type?: string; code?: string; state?: string } | null;
  if (!data || typeof data !== 'object') return false;
  if (data.type !== PURPOSE_META[purpose].messageType || !data.code) return false;
  const issued = jdy2IssuedWechatStates.get(purpose);
  if (!issued || !data.state || String(data.state) !== issued.state) return false;
  const container = document.getElementById(issued.containerId);
  const frames = container ? Array.from(container.querySelectorAll('iframe')) : [];
  if (!frames.some((frame) => frame.contentWindow === event.source)) return false;
  jdy2IssuedWechatStates.delete(purpose);
  return true;
}

/** 从 OAuth 回调页向父窗口 / opener 发送 code（兼容配置的回调 origin） */
export function postWechatOpenOAuthMessage(
  purpose: WechatOpenOAuthPurpose,
  payload: { code: string; state: string },
): void {
  const message = {
    type: getWechatOpenMessageType(purpose),
    code: payload.code,
    state: payload.state,
  };
  // jdy2-audit: R2-25 —— 只发给本站源，不再向配置的外部回调域广播授权码
  const origins = [window.location.origin];

  if (window.parent && window.parent !== window) {
    origins.forEach((origin) => window.parent.postMessage(message, origin));
  }
  if (window.opener) {
    origins.forEach((origin) => window.opener.postMessage(message, origin));
  }
}

interface WxLoginOptions {
  self_redirect?: boolean;
  id: string;
  appid: string;
  scope: string;
  redirect_uri: string;
  state: string;
  style?: string;
  href?: string;
}

declare global {
  interface Window {
    WxLogin?: new (options: WxLoginOptions) => void;
  }
}

/**
 * 覆盖微信开放平台扫码 iframe 内部默认样式：
 * - 隐藏顶部「微信登录」标题（.impowerBox .title）
 * - 隐藏底部「使用微信扫一扫登录…」提示（.impowerBox .info）
 * - 收紧二维码尺寸与外边距，减少空白
 * iframe 内容由微信跨域提供，无法用本站 CSS 直接命中，只能通过 WxLogin 的 href 传入样式表。
 */
const WECHAT_QR_CUSTOM_STYLE = [
  '.impowerBox .title { display: none; }',
  '.impowerBox .info { display: none; }',
  '.impowerBox { width: 300px; margin: 0 auto; box-sizing: border-box; }',
  '.impowerBox .qrcode { width: 280px; height: 280px; margin: 10px auto 10px; border: none; }',
].join('\n');

/**
 * 将自定义样式编码为 data URI，供 WxLogin 的 href 使用。
 * 微信要求 href 为 https 链接或 data URI；开发环境走 http 时用 data URI 避免托管 https CSS。
 */
function buildWechatQrStyleHref(): string {
  if (typeof window === 'undefined' || typeof window.btoa !== 'function') {
    return '';
  }
  return `data:text/css;base64,${window.btoa(WECHAT_QR_CUSTOM_STYLE)}`;
}

let wxLoginScriptPromise: Promise<void> | null = null;

function loadWxLoginScript(): Promise<void> {
  if (window.WxLogin) {
    return Promise.resolve();
  }

  if (!wxLoginScriptPromise) {
    wxLoginScriptPromise = new Promise((resolve, reject) => {
      const script = document.createElement('script');
      script.src = 'https://res.wx.qq.com/connect/zh_CN/htmledition/js/wxLogin.js';
      script.async = true;
      script.onload = () => resolve();
      script.onerror = () => reject(new Error('微信登录组件加载失败'));
      document.head.appendChild(script);
    });
  }

  return wxLoginScriptPromise;
}

export async function mountWechatOpenPlatformQr(
  containerId: string,
  purpose: WechatOpenOAuthPurpose = 'login',
  options?: { state?: string },
): Promise<void> {
  const appId = getWechatOpenAppId();
  if (!appId) {
    throw new Error('未配置微信开放平台 AppId（VITE_WECHAT_OPEN_APP_ID）');
  }

  await loadWxLoginScript();

  const presetState = String(options?.state ?? '').trim();
  const state = presetState !== '' ? presetState : createWechatOpenOAuthState(purpose);
  // jdy2-audit: Z-066 remember —— 监听器收到回调消息时拿它核对（见 jdy2AcceptWechatOpenMessage）
  jdy2IssuedWechatStates.set(purpose, { state, containerId });
  if (presetState !== '') {
    sessionStorage.setItem(PURPOSE_META[purpose].stateKey, presetState);
  }
  const redirectUri = encodeURIComponent(buildWechatOpenRedirectUri(purpose));
  const container = document.getElementById(containerId);
  if (container) {
    container.innerHTML = '';
  }

  // WxLogin 构造函数会将二维码挂载到 containerId，SDK 要求使用 new 调用。
  // eslint-disable-next-line no-new -- WeChat open-platform SDK requires `new WxLogin(...)`.
  new window.WxLogin!({
    self_redirect: true,
    id: containerId,
    appid: appId,
    scope: 'snsapi_login',
    redirect_uri: redirectUri,
    state,
    style: '',
    href: buildWechatQrStyleHref(),
  });
}
