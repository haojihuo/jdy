// jdy2-partner-W4: delegate boot import —— 必须是第一个 import：一加载就包 axios.create（早于任何模块级实例），并负责委托标签页的 token 恢复
import { bootDelegateSession } from '@/components/delegation/delegate-boot';
import { bootSupportSession } from '@/components/support-view/support-boot'; // jdy2-admin: Y3 boot import
import { createApp } from 'vue';
import './plugins/assets';
import '@wangeditor/editor/dist/css/style.css';
import {
  setupAppVersionNotification,
  setupDayjs,
  setupLoading,
  setupNProgress,
  setupUI,
} from './plugins';
import { setupStore } from './store';
import { setupRouter } from './router';
import { setupI18n } from './locales';
import App from './App.vue';
import { setupJdy2ErrorHandler } from './utils/jdy2-error-message'; // jdy2-audit: Z-178 import

async function setupApp() {
  setupLoading();

  setupNProgress();

  setupDayjs();

  const app = createApp(App);

  // jdy2-audit: Z-178 error handler：组件里没捕获的异常只写控制台，界面给统一中文提示，不显示英文原文
  setupJdy2ErrorHandler(app);

  setupUI(app);

  setupStore(app);

  await setupRouter(app);

  setupI18n(app);

  setupAppVersionNotification();

  app.mount('#app');
}

// jdy2-partner-W4: boot before setup —— 委托标签页先把内存里的委托 token 准备好（新进入 / 刷新恢复），非委托标签页立即返回
// jdy2-admin: Y3 boot before setup —— 代查看标签页先换 / 恢复只读 token（只放内存），非代查看标签页立即返回
bootSupportSession()
  .then(() => bootDelegateSession())
  .finally(() => setupApp());
