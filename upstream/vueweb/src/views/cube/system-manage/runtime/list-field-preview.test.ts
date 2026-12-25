import { describe, expect, it } from 'vitest';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import {
  buildTabsPreviewFormSchema,
  collectFieldSubtreeSchema,
  getTabsFieldHintText,
} from './list-field-preview-utils';

function field(
  partial: Partial<PersistedFieldSchema> & Pick<PersistedFieldSchema, 'id' | 'type'>,
): PersistedFieldSchema {
  return {
    code: '',
    label: '',
    parentId: null,
    order: 0,
    visible: true,
    readonly: false,
    ...partial,
  };
}

describe('list-field-preview', () => {
  it('collects tabs subtree schema', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'tabs_1', type: 'tabs', code: 'tabs', label: '标签' }),
      field({ id: 'f_a', type: 'input_text', code: 'note_a', label: 'A', parentId: 'tabs_1' }),
      field({ id: 'f_other', type: 'input_text', code: 'other', label: '其他' }),
    ];
    const subtree = collectFieldSubtreeSchema('tabs_1', schema);
    expect(subtree.map((item) => item.id)).toEqual(['tabs_1', 'f_a']);
  });

  it('builds tabs preview form schema', () => {
    const schema: PersistedFieldSchema[] = [
      field({ id: 'tabs_1', type: 'tabs', code: 'tabs', label: '标签' }),
      field({ id: 'f_a', type: 'input_text', code: 'note_a', label: 'A', parentId: 'tabs_1' }),
    ];
    const preview = buildTabsPreviewFormSchema('tabs_1', schema, { title: '测试' });
    expect(preview?.fieldSchema?.map((item) => item.id)).toEqual(['tabs_1', 'f_a']);
    expect(preview?.formSchema).toEqual({ title: '测试' });
  });

  it('formats tabs hint text from special settings', () => {
    expect(getTabsFieldHintText({ tabs: [{ id: 'a' }, { id: 'b' }] })).toBe('查看 2 个标签页');
    expect(getTabsFieldHintText(undefined)).toBe('查看标签页');
  });
});
