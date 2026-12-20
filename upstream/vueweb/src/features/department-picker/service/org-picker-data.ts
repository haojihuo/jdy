import { fetchOrgDeptTree, fetchOrgMembers } from '@/service/api/org';
import { createPendingRequestCache } from '@/utils/pending-request';
import { getServiceBaseURL } from '@/utils/service';
import { localStg } from '@/utils/storage';

const sharePendingRequest = createPendingRequestCache();

/** 仅供组织选择器共享请求，按登录身份和企业隔离，不缓存已完成的数据。 */
export function shareOrgPickerRequest<T>(key: string, load: () => Promise<T>): Promise<T> {
  const context = [getServiceBaseURL(), localStg.get('token'), localStg.get('companyId')];
  return sharePendingRequest(JSON.stringify([context, key]), load);
}

export function fetchPickerOrgDeptTree(includeMemberCount = true) {
  return shareOrgPickerRequest(`tree:${includeMemberCount}`, () =>
    fetchOrgDeptTree(includeMemberCount),
  );
}

export function fetchPickerOrgMembers(params: Parameters<typeof fetchOrgMembers>[0]) {
  const key = JSON.stringify([
    'members',
    params.dept_id,
    params.keyword,
    params.permission_level,
    params.page,
    params.page_size,
    params.companyId,
  ]);
  return shareOrgPickerRequest(key, () => fetchOrgMembers(params));
}
