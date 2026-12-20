/** 入口（ai-locked）：装 Element Plus、Pinia、路由，先拉 /api/me 再挂载。 */
import { createApp } from 'vue';
import { createPinia } from 'pinia';
import ElementPlus from 'element-plus';
import zhCn from 'element-plus/es/locale/lang/zh-cn';
import * as Icons from '@element-plus/icons-vue';
import 'element-plus/dist/index.css';
import 'element-plus/theme-chalk/dark/css-vars.css';
import './hs/theme.css';

import App from './App.vue';
import { router } from './router';
import { installHs, useHsStore, bridge, applyTheme } from './hs';
import { setProtoRole } from './hs/proto';

const app = createApp(App);
const pinia = createPinia();
app.use(pinia);
app.use(ElementPlus, { locale: zhCn });
for (const [name, comp] of Object.entries(Icons)) app.component(`Icon${name}`, comp);
installHs(app);

const store = useHsStore();
store
  .load()
  .catch(() => {
    /* App.vue 会展示错误态 */
  })
  .finally(() => {
    app.use(router);
    router.afterEach((to) => bridge.route(to.fullPath));
    bridge.on((m) => {
      if (m.type === 'hs:theme') applyTheme(m.theme);
      if (m.type === 'hs:navigate' && m.path) router.push(m.path);
      if (m.type === 'hs:role' && setProtoRole(m.role)) {
        // 原型模式切角色：重拉身份（权限 / 菜单变了），当前页没权限就回第一个能进的菜单
        void store.load().then(() => {
          const r = router.currentRoute.value;
          const need = r.meta.permission as string | undefined;
          if (need && !need.split('|').some((p) => store.can(p))) router.replace(store.menus[0]?.path ?? '/');
        });
      }
    });
    app.mount('#app');
    bridge.ready(store.me?.system.slug ?? '');
  });
