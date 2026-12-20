import type { ElegantRoute } from '@elegant-router/types';

/** 微信开放平台扫码绑定 OAuth 回调页（iframe 内跳转，blank 布局） */
export const wechatBindCallbackRoute: ElegantRoute = {
  name: 'wechat-bind-callback',
  path: '/user-center/wechat-bind-callback',
  component: 'layout.blank$view.user-center_wechat-bind-callback',
  meta: {
    title: 'wechat-bind-callback',
    hideInMenu: true,
    constant: true,
  },
};

/** 管理员代成员绑定微信 OAuth 回调页 */
export const wechatMemberBindCallbackRoute: ElegantRoute = {
  name: 'wechat-member-bind-callback',
  path: '/user-center/wechat-member-bind-callback',
  component: 'layout.blank$view.user-center_wechat-member-bind-callback',
  meta: {
    title: 'wechat-member-bind-callback',
    hideInMenu: true,
    constant: true,
  },
};

/** 企业服务号成员绑定 OAuth 回调页（与扫码登录绑定分离） */
export const weixinOaBindCallbackRoute: ElegantRoute = {
  name: 'weixin-oa-bind-callback',
  path: '/user-center/weixin-oa-bind-callback',
  component: 'layout.blank$view.user-center_weixin-oa-bind-callback',
  meta: {
    title: 'weixin-oa-bind-callback',
    hideInMenu: true,
    constant: true,
  },
};
