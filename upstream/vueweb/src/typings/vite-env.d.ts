/**
 * Namespace Env
 *
 * It is used to declare the type of the import.meta object
 */
declare namespace Env {
  /** The router history mode */
  type RouterHistoryMode = 'hash' | 'history' | 'memory';

  /** Interface for import.meta */
  // eslint-disable-next-line @typescript-eslint/no-shadow
  interface ImportMeta extends ImportMetaEnv {
    /** The base url of the application */
    readonly VITE_BASE_URL: string;
    /** The title of the application */
    readonly VITE_APP_TITLE: string;
    /** The description of the application */
    readonly VITE_APP_DESC: string;
    /** The router history mode */
    readonly VITE_ROUTER_HISTORY_MODE?: RouterHistoryMode;
    /** The prefix of generated icon components */
    readonly VITE_ICON_PREFIX: 'icon';
    /**
     * The prefix of the local icon
     *
     * This prefix is start with the icon prefix
     */
    readonly VITE_ICON_LOCAL_PREFIX: 'icon-local';
    /** backend service base url */
    readonly VITE_API_BASE_URL: string;
    /** AI 后端（系统模板 / form_designer chat）独立 base url */
    readonly VITE_AI_API_BASE_URL?: string;
    /** @deprecated 请使用 VITE_AI_API_BASE_URL */
    readonly VITE_LLM_CUSTOMER_SERVICE_URL?: string;
    /** Crontab 定时任务服务 base url（消息推送自动触发） */
    readonly VITE_CRONTAB_API_BASE_URL?: string;
    /** 站内信 MQTT：true / 1 开启 */
    readonly VITE_MQTT_ENABLED?: string;
    readonly VITE_MQTT_URL?: string;
    readonly VITE_MQTT_USERNAME?: string;
    readonly VITE_MQTT_PASSWORD?: string;
    /** 表单接口统一口径：`X-Company-Id` = 公司id（请求头，默认 1） */
    readonly VITE_FORMS_COMPANY_ID?: string;
    /** 数据工厂 API 网关前缀（如 `/api/v1/data-factory`） */
    readonly VITE_DF_API_PREFIX?: string;
    /** 数据工厂应用 ID */
    readonly VITE_DF_APP_ID?: string;
    /**
     * success code of backend service
     *
     * when the code is received, the request is successful
     */
    readonly VITE_SERVICE_SUCCESS_CODE: string;
    /**
     * logout codes of backend service
     *
     * when the code is received, the user will be logged out and redirected to login page
     *
     * use "," to separate multiple codes
     */
    readonly VITE_SERVICE_LOGOUT_CODES: string;
    /**
     * modal logout codes of backend service
     *
     * when the code is received, the user will be logged out by displaying a modal
     *
     * use "," to separate multiple codes
     */
    readonly VITE_SERVICE_MODAL_LOGOUT_CODES: string;
    /**
     * token expired codes of backend service
     *
     * when the code is received, it will refresh the token and resend the request
     *
     * use "," to separate multiple codes
     */
    readonly VITE_SERVICE_EXPIRED_TOKEN_CODES: string;
    /**
     * The auth route mode
     *
     * - Static: the auth routes is generated in front-end
     * - Dynamic: the auth routes is generated in back-end
     */
    readonly VITE_AUTH_ROUTE_MODE: 'static' | 'dynamic';
    /**
     * The home route key
     *
     * It only has effect when the auth route mode is static, if the route mode is dynamic, the home route key is
     * defined in the back-end
     */
    readonly VITE_ROUTE_HOME: import('@elegant-router/types').LastLevelRouteKey;
    /** Whether to build with sourcemap */
    readonly VITE_SOURCE_MAP?: CommonType.YesOrNo;
    /** Used to differentiate storage across different domains */
    readonly VITE_STORAGE_PREFIX?: string;
    /** Whether to automatically detect updates after configuring application packaging */
    readonly VITE_AUTOMATICALLY_DETECT_UPDATE?: CommonType.YesOrNo;
    /** The launch editor */
    readonly VITE_DEVTOOLS_LAUNCH_EDITOR?: import('vite-plugin-vue-devtools').VitePluginVueDevToolsOptions['launchEditor'];
    /** vite build outDir, relative to project root（见 `.env` 中 `VITE_BUILD_OUT_DIR`） */
    readonly VITE_BUILD_OUT_DIR?: string;
    /** apifox token（可选） */
    readonly VITE_APIFOX_TOKEN?: string;
    /** 微信公众号网页授权 AppId */
    readonly VITE_WECHAT_OA_APP_ID?: string;
    readonly VITE_WECHAT_OA_OAUTH_SCOPE?: string;
    /** 微信开放平台网站应用 AppId（PC 扫码绑定） */
    readonly VITE_WECHAT_OPEN_APP_ID?: string;
    /** 扫码绑定 redirect_uri 的 origin，须与开放平台授权回调域一致 */
    readonly VITE_WECHAT_OPEN_REDIRECT_ORIGIN?: string;
    /** 高德地图 Web 端 (JS API) Key */
    readonly VITE_AMAP_KEY?: string;
    /** 高德地图安全密钥 securityJsCode（JS API 2.0 必填） */
    readonly VITE_AMAP_SECURITY_CODE?: string;
  }
}

interface ImportMeta {
  readonly env: Env.ImportMeta;
}
