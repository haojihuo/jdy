// 自检规则用到的名单。改了这里要同步 docs/sdk.md 的「不能用的写法」一节和 test/ 里的用例。

/** 页面只能从这几个地方引入；值是运行时里对应的全局变量（见 runtime/）。 */
export const ALLOWED_IMPORTS = {
  vue: 'Vue',
  echarts: 'echarts',
  'page-sdk': 'PageSDK',
  'page-kit': 'PageKit',
};

/**
 * 不管出现在哪（变量名、对象的属性名、方括号里的字符串）都不行的名字。
 * 页面要数据只能找 sdk，这些是绕开 sdk 往外连、现拼代码执行、往页面里塞原始 HTML 的写法。
 */
export const FORBIDDEN_NAMES = {
  fetch: '不能自己发请求，取数用 sdk.query()',
  XMLHttpRequest: '不能自己发请求，取数用 sdk.query()',
  WebSocket: '不能自己建连接，要定时更新用 sdk.autoRefresh()',
  EventSource: '不能自己建连接，要定时更新用 sdk.autoRefresh()',
  sendBeacon: '不能自己发请求',
  RTCPeerConnection: '不能自己建连接',
  webkitRTCPeerConnection: '不能自己建连接',
  Worker: '不能起后台线程',
  SharedWorker: '不能起后台线程',
  importScripts: '不能加载外面的脚本',
  eval: '不能执行现拼出来的代码',
  Function: '不能执行现拼出来的代码（new Function）',
  innerHTML: '不能直接写 HTML，用模板',
  outerHTML: '不能直接写 HTML，用模板',
  insertAdjacentHTML: '不能直接写 HTML，用模板',
  createContextualFragment: '不能直接写 HTML，用模板',
};

/**
 * 不能直接拿来用的全局对象（当作变量引用时才算；`row.document` 这种属性名不算）。
 * 页面是一个 Vue 组件，界面用模板和组件库，别的事找 sdk。
 */
export const FORBIDDEN_GLOBALS = {
  window: '不能直接用 window，界面用模板和 page-kit 的组件，别的事用 sdk',
  globalThis: '不能直接用 globalThis',
  self: '不能直接用 self（它就是 window）',
  document: '不能直接操作 document，界面用模板和 page-kit 的组件',
  navigator: '不能用 navigator',
  localStorage: '不能用 localStorage，页面里存不了东西',
  sessionStorage: '不能用 sessionStorage，页面里存不了东西',
  indexedDB: '不能用 indexedDB，页面里存不了东西',
};

/** 模板里不能出现的标签。 */
export const FORBIDDEN_TAGS = new Set(['script', 'iframe', 'frame', 'frameset', 'object', 'embed', 'link', 'meta', 'base', 'form', 'style']);

/** 值是网址的属性：不能写站外地址、不能写 javascript:。 */
export const URL_ATTRS = new Set(['src', 'href', 'srcset', 'poster', 'action', 'formaction', 'data', 'xlink:href']);

/**
 * 第一个参数是数据源名字的调用：sdk.query('x') / sdk.fields('x') / useQuery('x')。
 * sdk.open({ source: 'x', record }) 的 source 也是数据源的名字，查法不一样（看对象里的那一项），写在 check.mjs 的 checkOpenCall。
 */
export const SOURCE_METHODS = new Set(['query', 'fields']);
export const SOURCE_FUNCTIONS = new Set(['useQuery']);
