import type { FormSchema, PersistedFieldSchema } from '@/views/form-designer/types/schema';

export function collectFieldSubtreeSchema(
  rootFieldId: string,
  fieldSchema: PersistedFieldSchema[],
): PersistedFieldSchema[] {
  const idSet = new Set<string>([rootFieldId]);
  let expanded = true;
  while (expanded) {
    expanded = false;
    for (const field of fieldSchema) {
      const parentId = field.parentId;
      if (parentId && idSet.has(String(parentId)) && !idSet.has(field.id)) {
        idSet.add(field.id);
        expanded = true;
      }
    }
  }
  return fieldSchema.filter((field) => idSet.has(field.id));
}

export function buildTabsPreviewFormSchema(
  tabsFieldId: string,
  fieldSchema: PersistedFieldSchema[],
  formSchema?: FormSchema['formSchema'],
): FormSchema | null {
  const subtree = collectFieldSubtreeSchema(tabsFieldId, fieldSchema);
  if (!subtree.length) return null;
  return {
    fieldSchema: subtree,
    formSchema: formSchema ?? {},
  };
}

export function getTabsFieldHintText(specialSettings: Record<string, unknown> | undefined): string {
  const raw = specialSettings?.tabs;
  if (!Array.isArray(raw) || !raw.length) return '查看标签页';
  const count = raw.filter((item) => item && typeof item === 'object').length;
  return count > 1 ? `查看 ${count} 个标签页` : '查看标签页';
}
