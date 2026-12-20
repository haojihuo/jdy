import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fetchOrgDeptTree, fetchOrgMembers } from '@/service/api/org';
import {
  fetchPickerOrgDeptTree,
  fetchPickerOrgMembers,
  shareOrgPickerRequest,
} from './org-picker-data';

const session = vi.hoisted(() => ({ token: 'token-a', companyId: 1 }));
vi.mock('@/utils/storage', () => ({
  localStg: { get: (key: keyof typeof session) => session[key] },
}));
vi.mock('@/utils/service', () => ({ getServiceBaseURL: () => '/api' }));
vi.mock('@/service/api/org', () => ({ fetchOrgDeptTree: vi.fn(), fetchOrgMembers: vi.fn() }));

describe('organization picker request sharing', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    session.token = 'token-a';
    session.companyId = 1;
  });

  it('shares a pending tree request but refreshes after completion', async () => {
    vi.mocked(fetchOrgDeptTree).mockResolvedValue([]);
    await Promise.all([fetchPickerOrgDeptTree(false), fetchPickerOrgDeptTree(false)]);
    expect(fetchOrgDeptTree).toHaveBeenCalledTimes(1);
    await fetchPickerOrgDeptTree(false);
    expect(fetchOrgDeptTree).toHaveBeenCalledTimes(2);
  });

  it('shares identical member queries and separates server filters and pages', async () => {
    vi.mocked(fetchOrgMembers).mockResolvedValue({ items: [], total: 0, page: 1, page_size: 100 });
    await Promise.all([
      fetchPickerOrgMembers({ page: 1, page_size: 100 }),
      fetchPickerOrgMembers({ page_size: 100, page: 1 }),
      fetchPickerOrgMembers({ page: 2, page_size: 100 }),
      fetchPickerOrgMembers({ page: 1, page_size: 100, permission_level: 'admin' }),
      fetchPickerOrgMembers({ page: 1, page_size: 100, keyword: '张' }),
      fetchPickerOrgMembers({ page: 1, page_size: 100, companyId: 2 }),
    ]);
    expect(fetchOrgMembers).toHaveBeenCalledTimes(5);
  });

  it('isolates company and login changes while old requests are pending', async () => {
    const load = vi.fn(async () => []);
    const first = shareOrgPickerRequest('identity', load);
    session.companyId = 2;
    const second = shareOrgPickerRequest('identity', load);
    session.token = 'token-b';
    const third = shareOrgPickerRequest('identity', load);
    await Promise.all([first, second, third]);
    expect(load).toHaveBeenCalledTimes(3);
  });

  it('releases failures so the next request can retry', async () => {
    vi.mocked(fetchOrgDeptTree).mockRejectedValueOnce(new Error('network')).mockResolvedValue([]);
    await expect(fetchPickerOrgDeptTree(false)).rejects.toThrow('network');
    await expect(fetchPickerOrgDeptTree(false)).resolves.toEqual([]);
    expect(fetchOrgDeptTree).toHaveBeenCalledTimes(2);
  });
});
