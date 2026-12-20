/** 动作库登记处。引擎只认这里登记过的前缀，别的一律拒绝 */
import type { ActionPack } from './types';

const packs = new Map<string, ActionPack>();

export function registerActions(pack: ActionPack): void {
  pack.prefixes.forEach((p) => packs.set(p, pack));
}

export function packOf(action: string): ActionPack | undefined {
  return packs.get(action.slice(0, action.indexOf('.') + 1));
}

export const allPacks = (): ActionPack[] => [...new Set(packs.values())];
