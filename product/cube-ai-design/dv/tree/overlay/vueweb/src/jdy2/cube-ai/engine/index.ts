/** AI 鼠标引擎的出口。悬浮窗只从这里拿东西 */
import { useDesignerState } from '@/views/form-designer/composables/use-designer-state';
import type { CubeAiEngine } from '../contract';
import { approvalPack } from './approval/pack';
import { createEngine } from './engine';
import { flat, formPack, pushRoute } from './form-pack';
import { allPacks, registerActions } from './registry';

export { registerActions } from './registry';
export type { ActionPack, CubeBatch, CubeReceipt, CubeStep, Hand, StepContext, StepOutcome } from './types';

registerActions(formPack);
registerActions(approvalPack);

let engine: CubeAiEngine | null = null;

export function getCubeAiEngine(): CubeAiEngine {
  engine ??= createEngine({
    push: pushRoute,
    labelOf: (id) => flat().find((f) => f.id === id)?.label ?? '',
    selectedLabel: () => useDesignerState().selectedField.value?.label ?? '',
  });
  return engine;
}

/** 现在这一页上要点的东西都还在不在。查不了的页面（没打开设计器）当作没问题 */
export function selfCheck(): boolean {
  return allPacks().every((p) => p.selfCheck?.() !== false);
}
