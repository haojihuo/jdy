/**
 * Mock：平台打印模板（ERP 常用单据版式）
 */
import { PLATFORM_PRESET_CATALOG } from './seed-platform-presets';
import {
  type PrintTemplatePresetDetail,
  type PrintTemplatePresetListItem,
  normalizePrintTemplatePreset,
} from './print-template-preset-types';

const COVER = '#e8eaed';

function buildMockPresets(): Array<
  PrintTemplatePresetListItem & { data: Record<string, unknown> }
> {
  return PLATFORM_PRESET_CATALOG.map((spec, i) =>
    normalizePrintTemplatePreset({
      id: i + 1,
      code: `preset_${i + 1}`,
      name: spec.name,
      category: spec.category,
      description: spec.description,
      cover_color: COVER,
      sort_order: i + 1,
      data: spec.build() as unknown as Record<string, unknown>,
    }),
  );
}

let cache: ReturnType<typeof buildMockPresets> | null = null;
function all() {
  if (!cache) cache = buildMockPresets();
  return cache;
}

export async function listPrintTemplatePresets(
  category?: string,
): Promise<PrintTemplatePresetListItem[]> {
  const list = all();
  const filtered =
    !category || category === 'all' ? list : list.filter((p) => p.category === category);
  return filtered.map(({ data: _d, ...rest }) => rest);
}

export async function getPrintTemplatePreset(id: number): Promise<PrintTemplatePresetDetail> {
  const item = all().find((p) => p.id === id);
  if (!item) throw new Error('平台模板不存在');
  const { data, ...preset } = item;
  return { preset, data };
}
