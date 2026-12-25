import { describe, expect, it } from 'vitest';
import type { FieldSchema } from '@/views/form-designer/types/schema';
import {
  isRuntimeReadonlyMode,
  isRuntimeViewMode,
  resolveRuntimeFieldDisabled,
  resolveRuntimeFieldReadonly,
} from './types';

function makeField(readonly = false): Pick<FieldSchema, 'readonly'> {
  return { readonly };
}

describe('isRuntimeViewMode', () => {
  it('only view is view mode', () => {
    expect(isRuntimeViewMode('view')).toBe(true);
    expect(isRuntimeViewMode('preview')).toBe(false);
    expect(isRuntimeViewMode('create')).toBe(false);
    expect(isRuntimeViewMode('edit')).toBe(false);
  });
});

describe('isRuntimeReadonlyMode', () => {
  it('matches view mode only', () => {
    expect(isRuntimeReadonlyMode('view')).toBe(true);
    expect(isRuntimeReadonlyMode('preview')).toBe(false);
    expect(isRuntimeReadonlyMode('create')).toBe(false);
    expect(isRuntimeReadonlyMode('edit')).toBe(false);
  });
});

describe('resolveRuntimeFieldReadonly', () => {
  it('create + field.readonly=false => readonly=false', () => {
    expect(resolveRuntimeFieldReadonly('create', makeField(false))).toBe(false);
  });

  it('create + field.readonly=true => readonly=true', () => {
    expect(resolveRuntimeFieldReadonly('create', makeField(true))).toBe(true);
  });

  it('view + field.readonly=false => readonly=true', () => {
    expect(resolveRuntimeFieldReadonly('view', makeField(false))).toBe(true);
  });

  it('preview + field.readonly=false => readonly=false', () => {
    expect(resolveRuntimeFieldReadonly('preview', makeField(false))).toBe(false);
  });

  it('edit + field.readonly=false => readonly=false', () => {
    expect(resolveRuntimeFieldReadonly('edit', makeField(false))).toBe(false);
  });
});

describe('resolveRuntimeFieldDisabled', () => {
  it('matches readonly resolution', () => {
    expect(resolveRuntimeFieldDisabled('create', makeField(false))).toBe(false);
    expect(resolveRuntimeFieldDisabled('create', makeField(true))).toBe(true);
    expect(resolveRuntimeFieldDisabled('view', makeField(false))).toBe(true);
    expect(resolveRuntimeFieldDisabled('preview', makeField(false))).toBe(false);
    expect(resolveRuntimeFieldDisabled('edit', makeField(false))).toBe(false);
  });
});
