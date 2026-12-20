/**
 * 预置模板 API 门面（mock / 远端）
 */
import { shouldUseMock } from './config';
import * as mock from './print-template-preset-mock';
import * as remote from './print-template-preset-remote';
import type {
  PrintTemplatePresetDetail,
  PrintTemplatePresetListItem,
} from './print-template-preset-types';

export type {
  PrintTemplatePresetDetail,
  PrintTemplatePresetListItem,
} from './print-template-preset-types';
export { PRESET_CATEGORY_LABELS, PRESET_SYSTEMS } from './print-template-preset-types';

function api() {
  return shouldUseMock() ? mock : remote;
}

export async function listPrintTemplatePresets(
  category?: string,
): Promise<PrintTemplatePresetListItem[]> {
  return api().listPrintTemplatePresets(category);
}

export async function getPrintTemplatePreset(id: number): Promise<PrintTemplatePresetDetail> {
  return api().getPrintTemplatePreset(id);
}
