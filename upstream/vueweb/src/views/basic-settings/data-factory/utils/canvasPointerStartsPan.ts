type ClosestTarget = {
  closest(selector: string): unknown;
};

/**
 * A blank-canvas press starts a pan and, if the pointer barely moves, places a node.
 * Nodes, edge lines, and the zoom toolbar are excluded before that gesture begins.
 */
export function canvasPointerStartsPan(target: ClosestTarget | null): boolean {
  if (!target) return false;
  if (target.closest('.node')) return false;
  if (target.closest('.canvas__edge-line')) return false;
  if (target.closest('.canvas__tools')) return false;
  return true;
}
