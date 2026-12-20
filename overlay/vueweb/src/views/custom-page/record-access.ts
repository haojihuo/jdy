import type { AxiosError } from 'axios';
import { getFormDefinitionSchema, getFormInstanceDetail } from '@/service/api/form-designer';
import { getCachedApprovalDefinitionId, loadApprovalFormSchema } from '@/views/approval-app/utils/form-display';
import type { FormSchema } from '@/views/form-designer/types/schema';

/**
 * 自定义页面里「点一行看这条记录」：先用访问者自己的身份问一遍平台——这张表单他看不看得到、这条记录在不在。
 * 看得到才开查看窗口；看不到只给一句提示。页面能列出这条记录不等于这个人能打开它：
 * 页面上的数据是按页面的数据清单给的，记录的详情是按表单自己的权限给的。
 */

export interface RecordTarget {
  systemId: number;
  columnId: number;
  recordId: string;
  definitionId: number;
  title: string;
  schema: FormSchema;
}

export type RecordProbe =
  | { result: 'ok'; schema: FormSchema; definitionId: number }
  | { result: 'denied' | 'missing' | 'failed' };

function statusOf(error: unknown): number {
  return (error as AxiosError)?.response?.status ?? 0;
}

function classify(status: number, whenNotFound: 'denied' | 'missing'): 'denied' | 'missing' | 'failed' {
  if (status === 401 || status === 403) return 'denied';
  if (status === 404 || status === 422) return whenNotFound;
  return 'failed';
}

export async function probeRecord(systemId: number, columnId: number, recordId: string): Promise<RecordProbe> {
  const schema = await loadApprovalFormSchema(systemId, columnId);
  if (!schema) {
    // 取不到表单结构：再问一次只为了知道原因（没权限 / 表单没了，还是网络的事）
    try {
      await getFormDefinitionSchema({ system_id: systemId, column_id: columnId });
      return { result: 'failed' };
    } catch (error) {
      return { result: classify(statusOf(error), 'denied') };
    }
  }
  const definitionId = getCachedApprovalDefinitionId(systemId, columnId);
  if (definitionId <= 0) return { result: 'failed' };
  try {
    const detail = await getFormInstanceDetail({
      definition_id: definitionId,
      mongo_instance_id: recordId,
      system_id: systemId,
      column_id: columnId,
    });
    return { result: 'ok', schema, definitionId: Number(detail.definition_id) || definitionId };
  } catch (error) {
    return { result: classify(statusOf(error), 'missing') };
  }
}
