import { describe, expect, it } from 'vitest';
import type { FormPublishEffectiveAccessDto } from '@/service/api/form-publish';
import { hasPublishEffectiveAccess, isRuntimeLeafKind } from './resolve-effective-access';

describe('resolve-effective-access', () => {
  it('identifies runtime leaf kinds', () => {
    expect(isRuntimeLeafKind('form')).toBe(true);
    expect(isRuntimeLeafKind('aggregate')).toBe(true);
    expect(isRuntimeLeafKind('dashboard')).toBe(true);
    expect(isRuntimeLeafKind('group')).toBe(false);
    expect(isRuntimeLeafKind(undefined)).toBe(false);
  });

  it('treats null access as denied', () => {
    expect(hasPublishEffectiveAccess(null)).toBe(false);
    expect(hasPublishEffectiveAccess(undefined)).toBe(false);
  });

  it('allows when any can_* flag is true', () => {
    const access: FormPublishEffectiveAccessDto = {
      data_scope: null,
      created_by_user_ids: null,
      can_create: false,
      can_read: true,
      can_mutate: false,
    };
    expect(hasPublishEffectiveAccess(access)).toBe(true);
  });

  it('allows when data_scope is present even if can_* are false', () => {
    const access: FormPublishEffectiveAccessDto = {
      data_scope: 'manage_all',
      created_by_user_ids: null,
      can_create: false,
      can_read: false,
      can_mutate: false,
    };
    expect(hasPublishEffectiveAccess(access)).toBe(true);
  });

  it('denies when access payload is empty', () => {
    const access: FormPublishEffectiveAccessDto = {
      data_scope: null,
      created_by_user_ids: null,
      can_create: false,
      can_read: false,
      can_mutate: false,
    };
    expect(hasPublishEffectiveAccess(access)).toBe(false);
  });
});
