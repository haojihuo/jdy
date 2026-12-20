import type { Ref } from 'vue';

/**
 * jdy2-audit: Z-025 写死系统 iframe 的沙箱开关与消息通道（运行页 view、原型预览页 preview 共用）。
 *
 * 背景：/hs/{slug}/ 和平台同源，生成出来的页面（AI 写的，可能被提示注入）能直接读平台的 localStorage，
 * 也就是能拿到登录 token。根治是换独立子域；本轮的缓解是给 iframe 加 sandbox 且不给 allow-same-origin，
 * 让里面的文档变成「不透明源」，读不到平台的存储。
 *
 * 为什么做成构建期开关、默认不开：
 *   不透明源下，已部署系统里的 base-kit 会整体失效 —— 它的会话 cookie 是 SameSite=Strict，
 *   接口请求变成跨源后带不上；它和父页的 postMessage 两边都写死了「只认同源」。
 *   这些要 hardsys 的 base-kit 和控制面先改（F 包）并把已部署的系统重新生成，才能打开。
 *   打开方式：构建前在 .env.local 写 VITE_HS_IFRAME_SANDBOX=on。
 *
 * 父页这一侧已经两种模式都能用：收消息时认「本站源」或「不透明源（字符串 'null'）」，
 * 并且必须是自己这个 iframe 发来的（ev.source 比对，别的窗口冒充不了）；
 * 发消息时对不透明源只能用 '*'（发的只有主题色、角色、路由，不含任何凭证）。
 */
const SANDBOX_ON = String(import.meta.env.VITE_HS_IFRAME_SANDBOX ?? '').trim().toLowerCase() === 'on';

/** 绑到 <iframe :sandbox>；undefined 时 Vue 不输出这个属性（即不启用沙箱） */
export const hsFrameSandbox: string | undefined = SANDBOX_ON
  ? 'allow-scripts allow-forms allow-popups allow-downloads allow-modals'
  : undefined;

export function createHsFrameChannel(frameRef: Ref<HTMLIFrameElement | null>) {
  // 即使这里没开沙箱，/hs/ 的响应头也可能带 CSP sandbox（F 包的缓解），文档同样是不透明源；
  // 所以不靠开关判断，而是看 iframe 实际发来的消息源
  let opaque = SANDBOX_ON;

  return {
    /** 这条消息是不是自己这个 iframe 发来的 */
    accepts(ev: MessageEvent): boolean {
      const frame = frameRef.value;
      if (!frame || ev.source !== frame.contentWindow) return false;
      if (ev.origin === window.location.origin) {
        opaque = SANDBOX_ON;
        return true;
      }
      if (ev.origin === 'null') {
        opaque = true;
        return true;
      }
      return false;
    },
    post(msg: Record<string, unknown>): void {
      frameRef.value?.contentWindow?.postMessage(msg, opaque ? '*' : window.location.origin);
    },
  };
}
