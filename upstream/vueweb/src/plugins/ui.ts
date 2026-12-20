import type { App } from 'vue';
import ElementPlus, { ElCard, ElForm, ElTable } from 'element-plus';

/** global table column align */
ElTable.TableColumn.props.align = {
  type: String,
  default: 'center',
};

/** global ElCard shadow */
ElCard.props.shadow = {
  type: String,
  default: 'never',
};

/** global ElForm require asterisk position */
ElForm.props.requireAsteriskPosition = {
  type: String,
  default: 'right',
};

/** full import ElementPlus */
export const setupUI = (app: App) => {
  // 静态消息 API 和组件共用基础层级，覆盖数据工厂中 5020/5030 的自定义弹窗。
  app.use(ElementPlus, { zIndex: 6000 });
};
