import type { InjectionKey } from 'vue';

/** 设计器预览抽屉内字段值（键为 field.id，与 relationConfig.sourceFieldKey 一致） */
export type DesignerPreviewModel = Record<string, unknown>;

export const designerPreviewModelKey: InjectionKey<DesignerPreviewModel> =
  Symbol('designerPreviewModel');
