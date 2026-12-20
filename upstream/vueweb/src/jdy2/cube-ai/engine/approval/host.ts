/** 动作库对鼠标的要求，是 engine/types.ts 里 Hand 的一部分，引擎的实现可以直接传进来 */
export interface AiHand {
  /** 把鼠标移过去点一下。人插手时抛错；目标被挡住时抛错 */
  click: (el: HTMLElement) => Promise<void>;
  /** 清空后逐字输入，最后失焦 */
  type: (el: HTMLInputElement | HTMLTextAreaElement, text: string, opt?: { blur?: boolean }) => Promise<void>;
  /** 人插手了就抛错 */
  checkpoint: () => void;
  sleep: (ms: number) => Promise<void>;
}

export interface ApprovalContext {
  hand: AiHand;
  /** 代号 → 真实编号，整次搭建共用一份；刷新后由回执里的 refs 拼回来。null = 有过，但被删掉或撤销了，不再搭 */
  refs: Record<string, string | null>;
  /** AI 写过的值，同上，由回执里的 written 拼回来 */
  written: Record<string, string>;
  /** 左侧菜单点不到（收起、没有这个菜单）时换页用 */
  push: (path: string) => Promise<unknown>;
  /**
   * 落库动作的唯一通道：先领凭证（transport.ticket，base 是版本编号），领到才执行 act，
   * act 期间发出的写请求带上凭证，结束就摘掉。领不到要抛错，act 不会执行。不许提前领、不许重复用。
   */
  withTicket: <T>(base: number | null, act: () => Promise<T>) => Promise<T>;
}
