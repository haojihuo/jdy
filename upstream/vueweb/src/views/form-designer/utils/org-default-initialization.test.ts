import { nextTick } from 'vue';
import { describe, expect, it } from 'vitest';
import { createOrgDefaultInitialization } from './org-default-initialization';

describe('default initialization mask', () => {
  it('waits for all defaults and the Vue update after the last value is filled', async () => {
    const state = createOrgDefaultInitialization();
    expect(state.initializing.value).toBe(false);
    const finishMember = state.begin();
    const finishDepartment = state.begin();
    finishMember();
    await nextTick();
    expect(state.initializing.value).toBe(true);
    finishDepartment();
    expect(state.initializing.value).toBe(true);
    await nextTick();
    expect(state.initializing.value).toBe(false);
  });

  it('handles repeated completion and an overlapping reopen without releasing new tasks', async () => {
    const state = createOrgDefaultInitialization();
    const finishOld = state.begin();
    finishOld();
    finishOld();
    const finishNew = state.begin();
    await nextTick();
    expect(state.initializing.value).toBe(true);
    finishOld();
    await nextTick();
    expect(state.initializing.value).toBe(true);
    finishNew();
    await nextTick();
    expect(state.initializing.value).toBe(false);
  });
});
