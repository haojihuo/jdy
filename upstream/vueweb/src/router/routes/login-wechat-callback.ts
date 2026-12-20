import type { ElegantRoute } from '@elegant-router/types';

/** 微信开放平台扫码登录 OAuth 回调页（WxLogin iframe 内跳转，blank 布局） */
export const loginWechatCallbackRoute: ElegantRoute = {
  name: 'login-wechat-callback',
  path: '/login/wechat-callback',
  component: 'layout.blank$view.login_wechat-callback',
  meta: {
    title: 'login-wechat-callback',
    hideInMenu: true,
    constant: true,
  },
};
