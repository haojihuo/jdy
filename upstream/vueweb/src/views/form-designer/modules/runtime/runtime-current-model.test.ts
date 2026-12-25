import { computed, ref } from 'vue';
import { describe, expect, it } from 'vitest';
import { applyCurrentModelUpdates, isNestedRuntimeContext } from './utils/current-model';

describe('runtime current model', () => {
  it('detects nested context when current differs from root', () => {
    const root = ref<Record<string, unknown>>({ name: 'root' });
    const row = ref<Record<string, unknown>>({ name: 'row' });

    expect(isNestedRuntimeContext(row, root)).toBe(true);
    expect(isNestedRuntimeContext(root, root)).toBe(false);
    expect(isNestedRuntimeContext(null, root)).toBe(false);
  });

  it('applyCurrentModelUpdates merges into root model at root context', () => {
    const root = ref<Record<string, unknown>>({ name: 'old' });

    applyCurrentModelUpdates(root, root, { name: 'new', extra: 'filled' });

    expect(root.value).toEqual({ name: 'new', extra: 'filled' });
  });

  it('treats RuntimeField computed context as root when it wraps the same object', () => {
    const root = ref<Record<string, unknown>>({ select_field: null, mapped_field: '' });
    const current = computed(() => root.value);

    expect(isNestedRuntimeContext(current, root)).toBe(false);

    applyCurrentModelUpdates(current, root, {
      select_field: { mongoInstanceId: '001' },
      mapped_field: '食品bbb',
    });

    expect(root.value).toEqual({
      select_field: { mongoInstanceId: '001' },
      mapped_field: '食品bbb',
    });
  });

  it('applyCurrentModelUpdates updates row in place without polluting root keys in subform', () => {
    const root = ref<Record<string, unknown>>({
      subform_id: [{ select_field: 'old', mapped_field: 'row-old' }],
      mapped_field: 'root-value',
      untouched: 'keep',
    });
    const row = computed(
      () => (root.value.subform_id as Record<string, unknown>[])[0] as Record<string, unknown>,
    );

    applyCurrentModelUpdates(row, root, {
      select_field: { id: '001', name: 'picked' },
      mapped_field: 'row-new',
    });

    const rows = root.value.subform_id as Record<string, unknown>[];
    expect(rows[0]?.select_field).toEqual({ id: '001', name: 'picked' });
    expect(rows[0]?.mapped_field).toBe('row-new');
    expect(root.value.mapped_field).toBe('root-value');
    expect(root.value.untouched).toBe('keep');
  });
});
