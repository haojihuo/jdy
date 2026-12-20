import 'vue-router';

declare module 'vue-router' {
  interface RouteMeta {
    /**
     * Title of the route
     *
     * It can be used in document title
     */
    title: string;
    /**
     * I18n key of the route
     *
     * It's used in i18n, if it is set, the title will be ignored
     */
    i18nKey?: App.I18n.I18nKey | null;
    /** Whether to cache the route */
    keepAlive?: boolean | undefined;
    /**
     * Is constant route
     *
     * when it is set to true, there will be no login verification and no permission verification to access the route
     */
    constant?: boolean | undefined;
    /**
     * Local icon
     *
     * In "src/assets/svg-icon"
     */
    localIcon?: string;
    /** Icon size. width and height are the same. */
    iconFontSize?: number;
    /** Router order */
    order?: number | undefined;
    /** The outer link of the route */
    href?: string | null;
    /** Whether to hide the route in the menu */
    hideInMenu?: boolean | undefined;
    /**
     * The menu key will be activated when entering the route
     *
     * The route is not in the menu
     *
     * @example
     *   the route is "user_detail", if it is set to "user_list", the menu "user_list" will be activated
     */
    activeMenu?: import('@elegant-router/types').RouteKey | undefined;
    /**
     * By default, the same route path will use one tab, even with different query, if set true, the route with
     * different query will use different tabs
     */
    multiTab?: boolean | undefined;
    /** If set, the route will be fixed in tabs, and the value is the order of fixed tabs */
    fixedIndexInTab?: number | undefined;
    /** if set query parameters, it will be automatically carried when entering the route */
    query?: { key: string; value: string }[] | null;
    /**
     * 仅当 GET /users/menu 成功且菜单树包含本路由，或 activeMenu 指向的同一业务叶子时才允许进入。
     * 父级菜单 key 不会自动放开子页面。空菜单是合法的无授权结果。
     * 请求失败、尚未加载时不能放行。全量目录不得当作授权。
     */
    requiresServerMenu?: boolean | undefined;
    /**
     * 仅当 GET /weixin/access 返回 edit 时允许进入。
     * 管理员权限未勾选微信服务、以及普通员工，进入 403。
     */
    requiresWechatService?: boolean | undefined;
    /**
     * 仅当 GET /form-designer/maintain-access 返回 edit 时允许进入。
     * 未勾选表单设计器维护/发布，以及非管理员，进入 403。
     */
    requiresFormDesignerMaintain?: boolean | undefined;
  }
}
