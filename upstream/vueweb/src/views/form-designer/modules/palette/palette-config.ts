import type { FieldCatalogItem, FieldType } from '../../types/schema';
import { FIELD_CATALOG } from '../../types/schema';

export type PaletteGroupKey = 'common' | 'org' | 'advanced';

export interface PaletteGroup {
  key: PaletteGroupKey;
  title: string;
  items: FieldCatalogItem[];
}

const PALETTE_GROUP_META: Record<PaletteGroupKey, { title: string; types: FieldType[] }> = {
  common: {
    title: '常用字段',
    types: [
      'input_text',
      'textarea',
      'number',
      'date_time',
      'date_range',
      'radio',
      'checkbox',
      'select',
      'multi_select',
    ],
  },
  org: {
    title: '组织架构',
    types: ['member_picker', 'member_multi', 'department_picker', 'department_multi'],
  },
  advanced: {
    title: '高级字段',
    types: [
      'subform',
      'select_data',
      'query',
      'attachment',
      'image_upload',
      'rich_text',
      'divider',
      'serial_number',
      'tabs',
    ],
  },
};

const catalogByType = new Map<FieldType, FieldCatalogItem>(
  FIELD_CATALOG.map((item) => [item.type, item]),
);

function getCatalogItem(type: FieldType): FieldCatalogItem {
  const found = catalogByType.get(type);
  if (found) return found;
  return {
    label: type,
    type,
    span: '1/3',
  };
}

export const PALETTE_GROUPS: PaletteGroup[] = (
  Object.keys(PALETTE_GROUP_META) as PaletteGroupKey[]
).map((key) => ({
  key,
  title: PALETTE_GROUP_META[key].title,
  items: PALETTE_GROUP_META[key].types.map(getCatalogItem),
}));

export function filterPaletteGroups(groups: PaletteGroup[], keyword: string): PaletteGroup[] {
  const normalized = keyword.trim().toLowerCase();
  if (!normalized) return groups;
  return groups
    .map((group) => ({
      ...group,
      items: group.items.filter((item) => item.label.toLowerCase().includes(normalized)),
    }))
    .filter((group) => group.items.length > 0);
}
