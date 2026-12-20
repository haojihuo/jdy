/// <reference types="vite/client" />

declare module '*.vue' {
  import type { DefineComponent } from 'vue';
  const component: DefineComponent<Record<string, unknown>, Record<string, unknown>, unknown>;
  export default component;
}

declare module 'element-plus/es/locale/lang/zh-cn' {
  const locale: Record<string, unknown>;
  export default locale;
}

import 'vue-router';
declare module 'vue-router' {
  interface RouteMeta {
    /** 进入页面需要的权限点（a|b 任一） */
    permission?: string;
    title?: string;
  }
}
