import type { FormDesignerDisplayFieldItem } from '@/service/api/form-designer';
import type { TaskMessageDTO } from '../../api/message-task';
import { fetchCompanyMessageTaskDetail } from '../../api';
import {
  dtoToReceiveScope,
  extractFilterConditionsFromTaskDto,
  parseEnterpriseSendtype,
} from './company-message-meta';
import { loadScenarioFormDisplayFields } from './scenario-fields-loader';
import {
  findDeletedScenarioFieldIds,
  firstScenarioId,
  isScenarioDateTaskType,
  isScenarioFormDeletedError,
  summarizeDeletedScenarioFields,
} from './scenario-integrity';

/** 启用前必须拿任务详情；列表后台巡检可复用携带完整元信息的列表数据。 */
// eslint-disable-next-line complexity -- 兼容历史任务的系统/表单 ID 和多种字段引用来源
export async function validateExistingScenarioTask(
  taskId: string,
  loadFields: (systemId: number, columnId: number) => Promise<FormDesignerDisplayFieldItem[]> = (
    systemId,
    columnId,
  ) => loadScenarioFormDisplayFields(systemId, columnId, { force: true }),
  listDto?: TaskMessageDTO,
): Promise<string | null> {
  // 新任务的 sendtype meta 含字段、筛选和动态接收人；旧任务或残缺列表仍查详情。
  let dto = listDto;
  if (
    !dto ||
    !parseEnterpriseSendtype(String(dto.sendtype || '')).meta ||
    typeof dto.content !== 'string'
  ) {
    const detail = await fetchCompanyMessageTaskDetail(taskId);
    if (detail.error || !detail.data) {
      throw new Error('暂时无法核验任务配置，请稍后重试');
    }
    dto = detail.data;
  }
  const task = dto as unknown as Record<string, unknown>;
  const { meta } = parseEnterpriseSendtype(String(task.sendtype || ''));
  const receiveScope = dtoToReceiveScope(dto, meta);
  const systemId = firstScenarioId(task.systemid, task.systemId, task.system_id, meta?.systemId);
  const columnId = firstScenarioId(task.projectid, task.projectId, task.project_id, meta?.columnId);
  if (!systemId || !columnId) return '任务缺少关联表单，已失效；请复用任务并重新配置';

  let fields;
  try {
    fields = await loadFields(systemId, columnId);
  } catch (error) {
    if (isScenarioFormDeletedError(error)) {
      return '关联表单已删除，任务已失效；请复用任务并重新配置';
    }
    throw new Error('暂时无法核验关联表单，请稍后重试');
  }
  const filterIds = extractFilterConditionsFromTaskDto({
    sendtype: String(task.sendtype || ''),
    condition: task.condition,
    conditiontype: String(task.conditiontype || ''),
    filter_rules: task.filter_rules,
    filterRules: task.filterRules,
  }).map((item) => item.fieldKey);
  const missing = findDeletedScenarioFieldIds(
    {
      content: String(task.content || ''),
      selectedFieldIds: meta?.businessFieldKeys,
      dateFieldId: isScenarioDateTaskType(task.types)
        ? String(
            task.datefield || task.dateField || task.date_field || meta?.businessTimeFieldKey || '',
          )
        : '',
      filterFieldIds: filterIds,
      memberFieldIds: receiveScope.formMemberFields.map((item) => item.fieldKey),
    },
    fields,
  );
  if (!missing.length) return null;
  return `${summarizeDeletedScenarioFields(missing)}，无法启用；请复用并重新配置`;
}
