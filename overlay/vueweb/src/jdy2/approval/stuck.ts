import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '@/service/request/shared';

export interface StuckInstance {
  instance_id: number;
  initiator_id: number;
  started_at: string | null;
  /** no_branch 条件都不符合；no_approver 找不到审批人；legacy 老版本留下的、既没有当前节点也没有待办 */
  reason: 'no_branch' | 'no_approver' | 'legacy';
  node_name: string | null;
  branches: { id: string; name: string }[];
}

const url = (path: string) => `${getServiceBaseURL()}/api/v1/approval-flows/stuck${path}`;
const headers = () => ({ Authorization: getAuthorization() ?? '' });

export async function fetchStuckInstances(systemId: number, columnId: number): Promise<StuckInstance[]> {
  const res = await axios.get<{ items: StuckInstance[] }>(url(''), {
    params: { system_id: systemId, column_id: columnId },
    headers: headers(),
  });
  return res.data?.items ?? [];
}

export async function resolveStuckInstance(input: {
  systemId: number;
  instanceId: number;
  action: 'branch' | 'return';
  branchId?: string;
}): Promise<string> {
  const res = await axios.post<{ instance_status: string }>(
    url(`/${input.instanceId}/resolve`),
    { system_id: input.systemId, action: input.action, branch_id: input.branchId },
    { headers: headers() },
  );
  return res.data.instance_status;
}
