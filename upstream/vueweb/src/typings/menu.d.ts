/** 后端 `/api/v1/users/menu` 返回的菜单结构 */
declare namespace App {
  namespace Menu {
    interface Item {
      /** Must match `RouteKey` / route `name` for navigation */
      routeKey: string;
      i18nKey?: App.I18n.I18nKey;
      /** Shown when `i18nKey` is omitted */
      title?: string;
      icon?: string;
      localIcon?: string;
      iconFontSize?: number;
      children?: Item[];
    }

    interface Config {
      menus: Item[];
    }
  }
}
