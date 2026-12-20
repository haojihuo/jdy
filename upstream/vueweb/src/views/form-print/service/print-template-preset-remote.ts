/**
 * Remote：平台预置打印模板
 */
import { getHttpClient } from './http';
import {
  type PrintTemplatePresetDetail,
  type PrintTemplatePresetListItem,
  normalizePrintTemplatePreset,
} from './print-template-preset-types';

const API = '/api/v1/print-template-presets';

export async function listPrintTemplatePresets(
  category?: string,
): Promise<PrintTemplatePresetListItem[]> {
  const http = getHttpClient();
  const res = await http.get<{ data: PrintTemplatePresetListItem[] }>(API, {
    params: category && category !== 'all' ? { category } : undefined,
  });
  return (res.data.data ?? []).map(normalizePrintTemplatePreset);
}

export async function getPrintTemplatePreset(id: number): Promise<PrintTemplatePresetDetail> {
  const http = getHttpClient();
  const res = await http.get<PrintTemplatePresetDetail>(`${API}/${id}`);
  return {
    ...res.data,
    preset: normalizePrintTemplatePreset(res.data.preset),
  };
}
