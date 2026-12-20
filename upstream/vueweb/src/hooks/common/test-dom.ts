import { Window } from 'happy-dom';

/** 在导入 Vue / Element Plus 之前调用，让 isClient 判断为浏览器环境。 */
export function installTestDom(): void {
  if ('happyDOM' in globalThis) return;

  const win = new Window({ url: 'http://localhost/', width: 1280, height: 800 });
  const target = globalThis as unknown as Record<string, unknown>;
  const source = win as unknown as Record<string, unknown>;
  // Node 自带的 Event 和 happy-dom 不是同一个类，必须换成当前窗口的实现。
  const domKeys = [
    'Event',
    'CustomEvent',
    'MouseEvent',
    'KeyboardEvent',
    'FocusEvent',
    'PointerEvent',
    'InputEvent',
    'UIEvent',
    'HTMLElement',
    'Element',
    'Node',
    'Document',
    'DocumentFragment',
    'SVGElement',
    'MutationObserver',
    'ResizeObserver',
    'requestAnimationFrame',
    'cancelAnimationFrame',
    'getComputedStyle',
    'navigator',
  ];

  for (const key of domKeys) {
    if (source[key] !== undefined) {
      try {
        target[key] = source[key];
      } catch {
        // 个别宿主属性不可写时跳过。
      }
    }
  }

  for (const key of Object.getOwnPropertyNames(win)) {
    const reserved = key === 'window' || key === 'globalThis' || key === 'self' || key in target;
    if (!reserved) {
      try {
        target[key] = source[key];
      } catch {
        // 只补当前环境没有的浏览器 API。
      }
    }
  }

  target.window = win;
  target.document = win.document;
  target.self = win;
  target.happyDOM = win.happyDOM;
}
