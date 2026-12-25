import { describe, expect, it } from 'vitest';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import {
  getRuntimeOptions,
  isRuntimeOptionColorEnabled,
  resolveRuntimeOptionLabelStyle,
  resolveRuntimeOptionLabelStyleByValue,
} from './options';

function makeChoiceField(overrides: Partial<FieldSchema> = {}): FieldSchema {
  return {
    id: 'field_choice',
    label: '选项字段',
    type: 'multi_select',
    span: '1/3',
    spanCustomized: false,
    required: false,
    readonly: false,
    visible: true,
    description: '',
    subformWidth: 'standard',
    tabId: null,
    specialSettings: {
      enableOptionColor: true,
      options: [
        { label: '选项1', value: '选项1', color: '#f56c6c' },
        { label: '选项2', value: '选项2', color: '#e6a23c' },
      ],
    },
    children: [],
    ...overrides,
  };
}

describe('runtime options helpers', () => {
  it('reads runtime options with normalized value fallback', () => {
    const field = makeChoiceField({
      specialSettings: {
        options: [{ label: '选项1' }],
      },
    });

    expect(getRuntimeOptions(field)).toEqual([{ label: '选项1', value: '选项1' }]);
  });

  it('resolves option color styles by index and value', () => {
    const field = makeChoiceField();

    expect(isRuntimeOptionColorEnabled(field)).toBe(true);
    expect(resolveRuntimeOptionLabelStyle(field, 0)).toEqual({ color: '#f56c6c' });
    expect(resolveRuntimeOptionLabelStyleByValue(field, '选项2')).toEqual({ color: '#e6a23c' });
  });
});
