import {
  DASHBOARD_GRID_COLUMNS,
  DASHBOARD_GRID_GAP,
  DASHBOARD_GRID_ROW_HEIGHT,
  type DashboardWidget,
  type DashboardWidgetPosition,
} from '../types/schema';

export const DASHBOARD_ROW_UNIT = DASHBOARD_GRID_ROW_HEIGHT + DASHBOARD_GRID_GAP;

export interface DashboardLayoutSnapshotItem {
  widgetId: string;
  position: DashboardWidgetPosition;
}

function clampNumber(value: number, min: number, max: number): number {
  return Math.min(max, Math.max(min, value));
}

export function clampPosition(position: DashboardWidgetPosition): DashboardWidgetPosition {
  const w = Math.max(1, Math.min(DASHBOARD_GRID_COLUMNS, Math.trunc(position.w)));
  const h = Math.max(1, Math.trunc(position.h));
  const x = Math.max(0, Math.min(DASHBOARD_GRID_COLUMNS - w, Math.trunc(position.x)));
  const y = Math.max(0, Math.trunc(position.y));
  return { x, y, w, h };
}

export function hasOverlap(a: DashboardWidgetPosition, b: DashboardWidgetPosition): boolean {
  return a.x < b.x + b.w && a.x + a.w > b.x && a.y < b.y + b.h && a.y + a.h > b.y;
}

export function hasHorizontalOverlap(
  a: DashboardWidgetPosition,
  b: DashboardWidgetPosition,
): boolean {
  return a.x < b.x + b.w && a.x + a.w > b.x;
}

export function canPlaceWidget(
  widgets: Array<Pick<DashboardWidget, 'widgetId' | 'position'>>,
  position: DashboardWidgetPosition,
  ignoreWidgetId = '',
): boolean {
  return !widgets.some((widget) => {
    if (ignoreWidgetId && widget.widgetId === ignoreWidgetId) return false;
    return hasOverlap(position, widget.position);
  });
}

export function hasCollision(
  widgets: DashboardWidget[],
  candidate: DashboardWidgetPosition,
  ignoreWidgetId?: string,
): boolean {
  return !canPlaceWidget(widgets, clampPosition(candidate), ignoreWidgetId ?? '');
}

export function findAvailablePosition(input: {
  widgets: Array<Pick<DashboardWidget, 'widgetId' | 'position'>>;
  preferred: DashboardWidgetPosition;
  ignoreWidgetId?: string;
}): DashboardWidgetPosition {
  const ignoreWidgetId = input.ignoreWidgetId ?? '';
  const width = clampNumber(Math.trunc(input.preferred.w), 1, DASHBOARD_GRID_COLUMNS);
  const height = Math.max(1, Math.trunc(input.preferred.h));
  const normalized = {
    x: clampNumber(Math.trunc(input.preferred.x), 0, DASHBOARD_GRID_COLUMNS - width),
    y: Math.max(0, Math.trunc(input.preferred.y)),
    w: width,
    h: height,
  };
  if (canPlaceWidget(input.widgets, normalized, ignoreWidgetId)) return normalized;

  const maxBottom = input.widgets.reduce((max, widget) => {
    if (widget.widgetId === ignoreWidgetId) return max;
    return Math.max(max, widget.position.y + widget.position.h);
  }, normalized.y + normalized.h);

  const candidates: Array<{
    position: DashboardWidgetPosition;
    distance: number;
    leftPenalty: number;
    belowPenalty: number;
  }> = [];

  for (let y = 0; y <= maxBottom + 20; y += 1) {
    for (let x = 0; x <= DASHBOARD_GRID_COLUMNS - width; x += 1) {
      const position = { x, y, w: width, h: height };
      if (canPlaceWidget(input.widgets, position, ignoreWidgetId)) {
        candidates.push({
          position,
          distance: Math.abs(x - normalized.x) + Math.abs(y - normalized.y),
          leftPenalty: x < normalized.x ? 1 : 0,
          belowPenalty: y < normalized.y ? 2 : 0,
        });
      }
    }
  }

  candidates.sort((a, b) => {
    const scoreA = a.distance + a.leftPenalty + a.belowPenalty;
    const scoreB = b.distance + b.leftPenalty + b.belowPenalty;
    if (scoreA !== scoreB) return scoreA - scoreB;
    if (a.position.y !== b.position.y) return a.position.y - b.position.y;
    return a.position.x - b.position.x;
  });

  return candidates[0]?.position ?? normalized;
}

export function findFirstFit(
  widgets: DashboardWidget[],
  size: Pick<DashboardWidgetPosition, 'w' | 'h'>,
  preferred?: Partial<Pick<DashboardWidgetPosition, 'x' | 'y'>>,
): DashboardWidgetPosition {
  return findAvailablePosition({
    widgets,
    preferred: {
      x: preferred?.x ?? 0,
      y: preferred?.y ?? 0,
      w: size.w,
      h: size.h,
    },
  });
}

export function layoutSnapshotFromWidgets(
  widgets: Array<Pick<DashboardWidget, 'widgetId' | 'position'>>,
): DashboardLayoutSnapshotItem[] {
  return widgets.map((widget) => ({
    widgetId: widget.widgetId,
    position: { ...widget.position },
  }));
}

export function layoutSnapshotMap(
  snapshot: DashboardLayoutSnapshotItem[],
): Map<string, DashboardWidgetPosition> {
  return new Map(snapshot.map((item) => [item.widgetId, { ...item.position }]));
}

export function layoutsAreSame(
  nextPositions: Map<string, DashboardWidgetPosition>,
  snapshotMap: Map<string, DashboardWidgetPosition>,
): boolean {
  return Array.from(nextPositions.entries()).every(([widgetId, position]) => {
    const original = snapshotMap.get(widgetId);
    if (!original) return false;
    return (
      original.x === position.x &&
      original.y === position.y &&
      original.w === position.w &&
      original.h === position.h
    );
  });
}

export function applyLayoutSnapshot(
  widgets: DashboardWidget[],
  snapshotMap: Map<string, DashboardWidgetPosition>,
): void {
  for (const widget of widgets) {
    const original = snapshotMap.get(widget.widgetId);
    if (original) widget.position = { ...original };
  }
}

export function applyLayoutPositions(
  widgets: DashboardWidget[],
  positions: Map<string, DashboardWidgetPosition>,
): void {
  for (const widget of widgets) {
    const next = positions.get(widget.widgetId);
    if (next) widget.position = { ...next };
  }
}

export function resolveDragLayoutPreview(input: {
  dragWidgetId: string;
  targetPosition: DashboardWidgetPosition;
  layoutSource: DashboardLayoutSnapshotItem[];
}): Map<string, DashboardWidgetPosition> {
  const widgets = input.layoutSource
    .map((widget) => ({
      widgetId: widget.widgetId,
      position: { ...widget.position },
    }))
    .sort((a, b) => {
      if (a.widgetId === input.dragWidgetId) return -1;
      if (b.widgetId === input.dragWidgetId) return 1;
      return a.position.y - b.position.y || a.position.x - b.position.x;
    });

  const positions = new Map<string, DashboardWidgetPosition>();
  const placed: Array<Pick<DashboardWidget, 'widgetId' | 'position'>> = [];

  for (const widget of widgets) {
    const basePosition =
      widget.widgetId === input.dragWidgetId ? input.targetPosition : widget.position;
    let nextPosition = { ...basePosition };
    let guard = 0;
    while (guard < 200) {
      let blocker: Pick<DashboardWidget, 'widgetId' | 'position'> | undefined;
      for (const item of placed) {
        if (hasOverlap(nextPosition, item.position)) {
          blocker = item;
          break;
        }
      }
      if (!blocker) break;
      nextPosition = {
        ...nextPosition,
        y: blocker.position.y + blocker.position.h,
      };
      guard += 1;
    }
    positions.set(widget.widgetId, nextPosition);
    placed.push({ widgetId: widget.widgetId, position: nextPosition });
  }

  return positions;
}

export function compactLayoutPositionsUpward(input: {
  positions: Map<string, DashboardWidgetPosition>;
  lockedWidgetId?: string;
  snapshotMap?: Map<string, DashboardWidgetPosition>;
  originPosition?: DashboardWidgetPosition | null;
  targetPosition?: DashboardWidgetPosition | null;
}): Map<string, DashboardWidgetPosition> {
  const lockedWidgetId = input.lockedWidgetId ?? '';
  const snapshotMap = input.snapshotMap ?? new Map<string, DashboardWidgetPosition>();
  const originPosition = input.originPosition ?? null;
  const targetPosition = input.targetPosition ?? null;
  const lockedPosition = lockedWidgetId ? input.positions.get(lockedWidgetId) : null;
  const placed: Array<Pick<DashboardWidget, 'widgetId' | 'position'>> = [];
  const compacted = new Map<string, DashboardWidgetPosition>();

  if (lockedWidgetId && lockedPosition) {
    const locked = { ...lockedPosition, y: Math.max(0, lockedPosition.y) };
    compacted.set(lockedWidgetId, locked);
    placed.push({ widgetId: lockedWidgetId, position: locked });
  }

  Array.from(input.positions.entries())
    .filter(([widgetId]) => widgetId !== lockedWidgetId)
    .sort((a, b) => a[1].y - b[1].y || a[1].x - b[1].x)
    .forEach(([widgetId, position]) => {
      const originalPosition = snapshotMap.get(widgetId) || position;
      let nextPosition = { ...position, y: Math.max(0, position.y) };
      let lowerBound = originalPosition.y;
      if (
        originPosition &&
        hasHorizontalOverlap(originalPosition, originPosition) &&
        originalPosition.y >= originPosition.y
      ) {
        lowerBound = Math.min(lowerBound, originPosition.y);
      }
      if (
        targetPosition &&
        hasHorizontalOverlap(originalPosition, targetPosition) &&
        position.y > originalPosition.y
      ) {
        lowerBound = Math.min(lowerBound, originalPosition.y);
      }
      lowerBound = clampNumber(Math.min(lowerBound, nextPosition.y), 0, nextPosition.y);
      for (let y = lowerBound; y <= nextPosition.y; y += 1) {
        const candidate = { ...nextPosition, y };
        if (!placed.some((item) => hasOverlap(candidate, item.position))) {
          nextPosition = candidate;
          break;
        }
      }
      compacted.set(widgetId, nextPosition);
      placed.push({ widgetId, position: nextPosition });
    });

  return compacted;
}

export function previewMoveLayout(input: {
  dragWidgetId: string;
  targetPosition: DashboardWidgetPosition;
  layoutSnapshot: DashboardLayoutSnapshotItem[];
  snapshotMap: Map<string, DashboardWidgetPosition>;
  originPosition: DashboardWidgetPosition;
}): Map<string, DashboardWidgetPosition> {
  // 拖动预览只处理组件碰撞，不自动压缩用户刻意保留的空白区域。
  return resolveDragLayoutPreview({
    dragWidgetId: input.dragWidgetId,
    targetPosition: input.targetPosition,
    layoutSource: input.layoutSnapshot,
  });
}

/** 调整大小：以快照为基准放置新尺寸，碰撞的组件依次下移让位。 */
export function previewResizeLayout(input: {
  resizeWidgetId: string;
  targetPosition: DashboardWidgetPosition;
  layoutSnapshot: DashboardLayoutSnapshotItem[];
}): Map<string, DashboardWidgetPosition> {
  return resolveDragLayoutPreview({
    dragWidgetId: input.resizeWidgetId,
    targetPosition: input.targetPosition,
    layoutSource: input.layoutSnapshot,
  });
}

export function calcCanvasRows(widgets: DashboardWidget[], minRows = 36): number {
  const bottom = widgets.reduce((max, widget) => {
    return Math.max(max, widget.position.y + widget.position.h);
  }, 0);
  return Math.max(minRows, bottom + 6);
}

export function rowsToPx(rows: number): number {
  if (rows <= 0) return 0;
  return rows * DASHBOARD_GRID_ROW_HEIGHT + (rows - 1) * DASHBOARD_GRID_GAP;
}
