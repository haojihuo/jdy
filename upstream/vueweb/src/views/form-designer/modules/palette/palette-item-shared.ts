import type { FieldCatalogItem } from '../../types/schema';

export interface PaletteItemProps {
  item: FieldCatalogItem;
}

export interface PaletteItemEmits {
  add: [item: FieldCatalogItem];
}
