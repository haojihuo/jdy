/**
 * 80a-element-locale.mjs —— FD8 F5：Element Plus 全局中文（E04 P-08、E10 P2-9）。
 *
 * 现象：问卷发布、敏感词 / 外链规则删除等确认框按钮显示英文 Cancel / OK。
 * 原因：App.vue 的 <ElConfigProvider :locale> 只对组件树里的组件生效；ElMessageBox / ElMessageBox.confirm
 *      这类函数式调用另起一个 vnode，挂在 app._context 上，拿不到组件级 provide，于是回落到默认英文。
 * 修法：setupUI 里 app.use(ElementPlus, { …, locale: zhCn })，Element Plus 会在 app 级 provide 全局配置，
 *      函数式弹窗（MessageBox / Message / Notification）都继承到中文。界面切到英文时组件树里仍由 ElConfigProvider 覆盖。
 *
 * 清单（vueweb/src 下）：
 *   plugins/ui.ts    +1 行 import zh-cn 语言包；app.use(ElementPlus) 的选项加 locale
 */

export default function elementLocalePatches(ctx) {
  const { vueweb, path, patch, patchReplaceAll } = ctx;
  if (!vueweb) return;

  const file = path.join(vueweb, 'src', 'plugins', 'ui.ts');

  patch({
    file,
    marker: 'jdy2-fd8: F5 element-plus zh-cn import',
    anchor: "import ElementPlus, { ElCard, ElForm, ElTable } from 'element-plus';",
    insert:
      "\n// jdy2-fd8: F5 element-plus zh-cn import（函数式确认框 / 消息也用中文）\nimport jdy2ElZhCn from 'element-plus/dist/locale/zh-cn.mjs';",
  });

  patchReplaceAll({
    file,
    marker: 'jdy2-fd8: F5 element-plus global locale',
    search: '  app.use(ElementPlus, { zIndex: 6000 });',
    replacement:
      '  // jdy2-fd8: F5 element-plus global locale（app 级 provide，ElMessageBox.confirm 等函数式调用不再是英文 Cancel/OK）\n  app.use(ElementPlus, { zIndex: 6000, locale: jdy2ElZhCn });',
    expect: 1,
  });
}
