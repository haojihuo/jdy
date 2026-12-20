/**
 * visited is the current recursion path, not a seen-set for the whole preview.
 * A node already on the path is a cycle and stays there. Otherwise it is
 * registered for the callback and always removed, including early return and throw.
 */
export function withPreviewVisit<T>(
  visited: Set<string>,
  nodeId: string,
  build: () => T,
  onCycle: () => T,
): T {
  if (visited.has(nodeId)) return onCycle();
  visited.add(nodeId);
  try {
    return build();
  } finally {
    visited.delete(nodeId);
  }
}
