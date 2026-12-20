/**
 * 光标怎么飞。
 *
 * 不用 CSS offset-path：目标点在飞的途中会动（树滚动、窗口缩放、卡片换内容），
 * 用 requestAnimationFrame 自己插值，每一帧都重新问一次「终点现在在哪」，
 * 光标永远落在真实位置上，而不是飞向起飞时记下的那个坐标。
 */

export interface Point {
  x: number;
  y: number;
}

/** 两点之间弯一下的三次贝塞尔：控制点往垂直方向偏，偏多少看距离 */
function bezierPoint(from: Point, to: Point, t: number): Point {
  const dx = to.x - from.x;
  const dy = to.y - from.y;
  const dist = Math.hypot(dx, dy);
  // 弧度封顶，短距离基本走直线，长距离才划一道弧
  const bulge = Math.min(dist * 0.25, 90);
  // 垂直方向的单位向量；水平飞时往上弯，比往下弯更像「抬手去点」
  const nx = dist ? -dy / dist : 0;
  const ny = dist ? dx / dist : -1;
  const sign = ny > 0 ? -1 : 1;

  const c1: Point = { x: from.x + dx * 0.3 + nx * bulge * sign, y: from.y + dy * 0.3 + ny * bulge * sign };
  const c2: Point = { x: from.x + dx * 0.7 + nx * bulge * sign, y: from.y + dy * 0.7 + ny * bulge * sign };

  const mt = 1 - t;
  const a = mt * mt * mt;
  const b = 3 * mt * mt * t;
  const c = 3 * mt * t * t;
  const d = t * t * t;

  return {
    x: a * from.x + b * c1.x + c * c2.x + d * to.x,
    y: a * from.y + b * c1.y + c * c2.y + d * to.y,
  };
}

/** 飞多久：近的 0.45 秒起步，远的最多 0.9 秒 */
export function flyDurationMs(from: Point, to: Point): number {
  const dist = Math.hypot(to.x - from.x, to.y - from.y);
  return Math.round(Math.min(900, Math.max(450, 450 + dist * 0.6)));
}

/** easeOutQuint：起步快、落点慢，像手停稳 */
function ease(t: number): number {
  return 1 - (1 - t) ** 5;
}

export interface Flight {
  cancel(): void;
}

/**
 * 从 from 飞到 resolveTo() 给出的点；每帧回调当前位置，落地后调 onArrive。
 *
 * resolveTo 返回 null 时（目标还没渲染出来）光标停在原地等，等到为止 ——
 * 不会飞到 (0,0) 去。from 为 null 是「第一次出现」：等到目标就直接落在上面。
 */
export interface FlyOptions {
  from: Point | null;
  resolveTo: () => Point | null;
  onFrame: (p: Point) => void;
  onArrive: () => void;
  /**
   * 最多飞多久。赶进度时一步只有几十毫秒，按距离算出来的时长会让光标一直落在
   * 画笔后面；给了它，光标就跟得上自己画的东西。
   */
  maxMs?: number;
}

export function fly({ from, resolveTo, onFrame, onArrive, maxMs }: FlyOptions): Flight {
  let raf = 0;
  let start = 0;
  let duration = 0;
  let cancelled = false;

  const step = (now: number) => {
    if (cancelled) return;
    const to = resolveTo();
    if (!to) {
      raf = requestAnimationFrame(step);
      return;
    }
    if (!from) {
      onFrame(to);
      onArrive();
      return;
    }
    if (!start) {
      start = now;
      duration = flyDurationMs(from, to);
      if (maxMs && maxMs > 0) duration = Math.min(duration, Math.max(60, maxMs));
    }
    const t = Math.min(1, (now - start) / duration);
    onFrame(bezierPoint(from, to, ease(t)));
    if (t < 1) {
      raf = requestAnimationFrame(step);
    } else {
      onArrive();
    }
  };

  raf = requestAnimationFrame(step);

  return {
    cancel() {
      cancelled = true;
      cancelAnimationFrame(raf);
    },
  };
}

/** 一个 DOMRect 的中心，换算成相对某个容器的坐标 */
export function centerOf(rect: DOMRect, container: DOMRect): Point {
  return {
    x: rect.left + rect.width / 2 - container.left,
    y: rect.top + rect.height / 2 - container.top,
  };
}

/** 用户关了动效，就不飞光标、不逐字段画 */
export function prefersReducedMotion(): boolean {
  return typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches === true;
}
