// import { dateEnUS, dateZhCN, enUS, zhCN } from 'naive-ui';
import zhCn from 'element-plus/dist/locale/zh-cn.mjs';
import en from 'element-plus/dist/locale/en.mjs';

type ElementPlusLocale = typeof zhCn;

/** Element Plus 与项目 `App.I18n.LangType` 对齐的语言包映射 */
export const UILocales: Record<App.I18n.LangType, ElementPlusLocale> = {
  'zh-CN': zhCn,
  'en-US': en,
};

// export const naiveDateLocales: Record<App.I18n.LangType, NDateLocale> = {
//   'zh-CN': dateZhCN,
//   'en-US': dateEnUS
// };
