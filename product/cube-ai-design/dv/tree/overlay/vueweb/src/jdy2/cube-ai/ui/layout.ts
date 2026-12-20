import type { CubeAiTargetRect } from '../contract';

/** 悬浮窗摆在哪。全是算数，不碰页面，方便单测 */

export interface Size {
  width: number;
  height: number;
}

export interface Point {
  left: number;
  top: number;
}

export type Area = CubeAiTargetRect;

const GAP = 16;
/** 离 AI 要点的地方至少留这么宽 */
const CLEAR = 12;

export function clampPoint(p: Point, size: Size, area: Area): Point {
  const maxLeft = area.left + Math.max(0, area.width - size.width);
  const maxTop = area.top + Math.max(0, area.height - size.height);
  return {
    left: Math.round(Math.min(Math.max(p.left, area.left), maxLeft)),
    top: Math.round(Math.min(Math.max(p.top, area.top), maxTop)),
  };
}

export function covers(p: Point, size: Size, target: Area): boolean {
  return (
    p.left < target.left + target.width + CLEAR &&
    p.left + size.width > target.left - CLEAR &&
    p.top < target.top + target.height + CLEAR &&
    p.top + size.height > target.top - CLEAR
  );
}

/**
 * 默认位置：对话窗在右下，设计器里让开右侧属性栏（rightReserve）；细条在底部正中。
 */
export function homeOf(kind: 'window' | 'strip', size: Size, area: Area, rightReserve = 0): Point {
  const bottom = area.top + area.height - size.height - GAP;
  if (kind === 'strip') {
    return clampPoint({ left: area.left + (area.width - size.width) / 2, top: bottom }, size, area);
  }
  return clampPoint({ left: area.left + area.width - size.width - GAP - rightReserve, top: bottom }, size, area);
}

/** 挡住了就换个地方：先横着躲，再换到上边。都躲不开就留在原地 */
export function dodge(current: Point, size: Size, area: Area, target: Area): Point {
  if (!covers(current, size, target)) return current;
  const left = area.left + GAP;
  const right = area.left + area.width - size.width - GAP;
  const top = area.top + GAP;
  const bottom = area.top + area.height - size.height - GAP;
  const beside = [target.left - size.width - CLEAR - GAP, target.left + target.width + CLEAR + GAP].filter(
    (x) => x >= area.left && x + size.width <= area.left + area.width,
  );
  const spots: Point[] = [
    ...beside.map((x) => ({ left: x, top: current.top })),
    { left: current.left, top },
    { left: current.left, top: bottom },
    { left, top: bottom },
    { left: right, top: bottom },
    { left, top },
    { left: right, top },
  ].map((p) => clampPoint(p, size, area));
  return spots.find((p) => !covers(p, size, target)) ?? current;
}
