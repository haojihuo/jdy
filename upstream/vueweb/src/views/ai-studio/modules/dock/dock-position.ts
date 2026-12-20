/**
 * 悬浮球摆在哪：纯计算，不碰 DOM，方便测。
 *
 * 记住的不是像素，是「靠哪边 + 在屏幕高度的几分之几」—— 换一块屏幕、把窗口拉小，
 * 按比例重算一次就还在看得见的地方。
 */

export interface DockSpot {
  side: 'left' | 'right';
  /** 球心在视口高度上的比例，0~1 */
  ratio: number;
}

export interface Box {
  left: number;
  top: number;
  right: number;
  bottom: number;
}

export interface Viewport {
  width: number;
  height: number;
}

export const BALL_SIZE = 44;
/** 离屏幕边的距离 */
export const EDGE_GAP = 12;
/** 顶栏 56px，再让一点 */
export const TOP_GAP = 68;
/** 和要避开的东西之间留的缝 */
const AVOID_GAP = 8;

export const DEFAULT_SPOT: DockSpot = { side: 'right', ratio: 0.7 };

function clamp(value: number, min: number, max: number) {
  return Math.min(Math.max(value, min), Math.max(min, max));
}

/** 存的东西可能是旧版本、可能被人手改坏：认不出来就用默认位置 */
export function parseSpot(raw: string | null | undefined): DockSpot {
  if (!raw) return { ...DEFAULT_SPOT };
  try {
    const value = JSON.parse(raw) as Partial<DockSpot> | null;
    const ratio = Number(value?.ratio);
    if ((value?.side === 'left' || value?.side === 'right') && Number.isFinite(ratio)) {
      return { side: value.side, ratio: clamp(ratio, 0, 1) };
    }
  } catch {
    // 落到默认
  }
  return { ...DEFAULT_SPOT };
}

/** 拖动中：跟着手走，但不许出屏幕 */
export function clampToViewport(x: number, y: number, viewport: Viewport, size = BALL_SIZE) {
  return {
    x: clamp(x, 0, viewport.width - size),
    y: clamp(y, 0, viewport.height - size),
  };
}

/** 松手：球心在左半边就吸左边，否则吸右边 */
export function spotFromDrop(x: number, y: number, viewport: Viewport, size = BALL_SIZE): DockSpot {
  return {
    side: x + size / 2 < viewport.width / 2 ? 'left' : 'right',
    ratio: viewport.height > 0 ? clamp((y + size / 2) / viewport.height, 0, 1) : DEFAULT_SPOT.ratio,
  };
}

/**
 * 记住的位置 → 这一刻该画在哪。
 *
 * avoid 是不能盖住的区域（对话输入框和发送按钮）。压住了就挪到它上面或下面离得最近的
 * 空处；实在没有空处（窗口小得离谱）就留在可见范围里，好过不见了。
 */
export function resolvePosition(
  spot: DockSpot,
  viewport: Viewport,
  avoid: Box[] = [],
  size = BALL_SIZE,
): { x: number; y: number } {
  const x = clamp(
    spot.side === 'left' ? EDGE_GAP : viewport.width - size - EDGE_GAP,
    0,
    viewport.width - size,
  );

  const minY = Math.min(TOP_GAP, Math.max(0, viewport.height - size));
  const maxY = Math.max(minY, viewport.height - size - EDGE_GAP);
  const wanted = clamp(spot.ratio * viewport.height - size / 2, minY, maxY);

  const blocking = avoid.filter(
    (box) => box.right > box.left && box.bottom > box.top && x < box.right && x + size > box.left,
  );
  const hits = (y: number) =>
    blocking.some((box) => y < box.bottom + AVOID_GAP && y + size > box.top - AVOID_GAP);

  if (!hits(wanted)) return { x, y: wanted };

  const spots = blocking
    .flatMap((box) => [box.top - AVOID_GAP - size, box.bottom + AVOID_GAP])
    .filter((y) => y >= minY && y <= maxY && !hits(y))
    .sort((a, b) => Math.abs(a - wanted) - Math.abs(b - wanted));

  return { x, y: spots[0] ?? wanted };
}

/** 键盘挪球：上下按 5% 走，左右换边 */
export function nudge(spot: DockSpot, key: string): DockSpot | null {
  switch (key) {
    case 'ArrowUp':
      return { ...spot, ratio: clamp(spot.ratio - 0.05, 0.05, 0.95) };
    case 'ArrowDown':
      return { ...spot, ratio: clamp(spot.ratio + 0.05, 0.05, 0.95) };
    case 'ArrowLeft':
      return { ...spot, side: 'left' };
    case 'ArrowRight':
      return { ...spot, side: 'right' };
    default:
      return null;
  }
}
