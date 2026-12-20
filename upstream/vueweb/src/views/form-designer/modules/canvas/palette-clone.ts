import type { FieldCatalogItem, FieldSchema } from '../../types/schema';
import { newFieldId } from '../../types/schema';
import { getDefaultSpecialSettings } from '../../utils/schema-state';

export function cloneFromPaletteItem(item: FieldCatalogItem): FieldSchema {
  const specialSettings = getDefaultSpecialSettings(item.type);
  return {
    id: newFieldId(),
    label: item.label,
    type: item.type,
    span: item.span,
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings,
    children: [],
  };
}
