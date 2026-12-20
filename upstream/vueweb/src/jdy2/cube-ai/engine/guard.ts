/**
 * 看着人有没有插手。浏览器给真人的操作盖了章（isTrusted），AI 发出的没有，所以不会把自己认成人。
 * 只移动鼠标、滚动、单按 Shift 这类键都不算；点在 AI 自己的窗口上也不算。
 */
import { CUBE_AI_UI_ATTR } from '../contract';

type Listener = (e: Event, kind: 'pause' | 'takeover') => void;

let listener: Listener | null = null;
/** 正拖着字段：人的这一下先吞掉。拖拽库听的是整个页面的松开，不吞就会把 AI 手里的字段就地放下 */
let dragging = false;

const LONE_KEYS = ['Shift', 'Control', 'Alt', 'Meta', 'CapsLock', 'NumLock', 'Fn', 'Process', 'Unidentified'];
const EVENTS = ['pointerdown', 'mousedown', 'pointerup', 'mouseup', 'touchstart', 'touchend', 'keydown', 'beforeinput', 'compositionstart', 'drop', 'paste'];

const inAiUi = (t: EventTarget | null) => t instanceof Element && Boolean(t.closest(`[${CUBE_AI_UI_ATTR}]`));

function onEvent(e: Event): void {
  if (!e.isTrusted || !listener) return;
  if (e.type === 'keydown' && LONE_KEYS.includes((e as KeyboardEvent).key)) return;
  const escape = e.type === 'keydown' && (e as KeyboardEvent).key === 'Escape';
  const ui = inAiUi(e.target);
  if (dragging) {
    if (!ui || e.type.endsWith('up') || e.type === 'touchend') e.stopImmediatePropagation();
    if (!ui) e.preventDefault();
  }
  if (ui && !escape) return;
  if (e.type.endsWith('up') || e.type === 'touchend') return;
  listener(e, escape ? 'pause' : 'takeover');
}

export function watchHuman(fn: Listener | null): void {
  if (fn && !listener) EVENTS.forEach((t) => window.addEventListener(t, onEvent, { capture: true, passive: false }));
  if (!fn && listener) EVENTS.forEach((t) => window.removeEventListener(t, onEvent, { capture: true }));
  listener = fn;
}

export function setDragging(on: boolean): void {
  dragging = on;
}

/** 一句大白话：他在动哪里 */
export function describe(target: EventTarget | null, labelOf: (fieldId: string) => string, selected: string): string {
  if (!(target instanceof Element)) return '你接过去了';
  const field = target.closest<HTMLElement>('[data-field-id]');
  const label = field ? labelOf(field.dataset.fieldId || '') : '';
  if (label) return `你选中了「${label}」`;
  if (target.closest('.component-properties-panel') && selected) return `你在改「${selected}」`;
  return '你接过去了';
}
