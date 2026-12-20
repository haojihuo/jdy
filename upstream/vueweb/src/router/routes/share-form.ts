import type { ElegantRoute } from '@elegant-router/types';

/** 表单分享页（Phase 3-2A mock：blank 布局、免登录） */
export const shareFormRoute: ElegantRoute = {
  name: 'share-form',
  path: '/share/form/:token',
  component: 'layout.blank$view.share_form',
  props: true,
  meta: {
    // jdy2-audit: Z-175 share-form title（分享出去的填报页，浏览器标签原来显示 share-form）
    title: '表单填报',
    hideInMenu: true,
    constant: true,
  },
};
