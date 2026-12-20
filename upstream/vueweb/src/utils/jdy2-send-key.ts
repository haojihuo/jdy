/**
 * AI 对话输入框统一的发送快捷键：
 * 回车 / Shift+回车 = 换行；Ctrl+回车 = 发送（Windows、苹果都认），苹果上 ⌘+回车 也发送。
 * 输入法正在拼字时（isComposing / keyCode 229）任何回车都不发送。
 */
export type SendKeyEvent = Pick<KeyboardEvent, 'key' | 'shiftKey' | 'isComposing' | 'keyCode'> &
  Partial<Pick<KeyboardEvent, 'ctrlKey' | 'metaKey' | 'altKey'>>;

export function isSendKey(e: SendKeyEvent): boolean {
  if (e.key !== 'Enter' || e.isComposing || e.keyCode === 229) return false;
  if (e.shiftKey || e.altKey) return false;
  return Boolean(e.ctrlKey || e.metaKey);
}

export function isApplePlatform(): boolean {
  if (typeof navigator === 'undefined') return false;
  const nav = navigator as Navigator & { userAgentData?: { platform?: string } };
  const p = nav.userAgentData?.platform || nav.platform || nav.userAgent || '';
  return /mac|iphone|ipad|ipod/i.test(p);
}

/** 输入框下方那行灰色提示 */
export function sendKeyHint(apple: boolean = isApplePlatform()): string {
  return apple ? '回车换行，⌘/Ctrl+回车发送' : '回车换行，Ctrl+回车发送';
}

/** 给 @keydown 用：是发送键就拦下默认动作并执行 fn；其余（回车换行）照常 */
export function trySend(e: Event, fn: () => unknown): void {
  if (e instanceof KeyboardEvent && isSendKey(e)) {
    e.preventDefault();
    fn();
  }
}
