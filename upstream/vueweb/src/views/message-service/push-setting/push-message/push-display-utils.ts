import type { TaskMessageDTO } from '../../api/message-task';
import { isFilterChoiceType, resolveFilterChoiceOptionLabel } from './filter-condition-utils';
import {
  type EnterprisePushMeta,
  dtoToReceiveScope,
  extractFilterConditionsFromTaskDto,
  parseEnterpriseSendtype,
  resolveRemindConditionModeFromTaskDto,
} from './company-message-meta';
import {
  type RemindType,
  remindTypeLabelOf,
  resolveRemindTypeFromLegacy,
} from './push-message-form-types';
import {
  BUSINESS_TIME_OFFSET_MODE_OPTIONS,
  BUSINESS_TIME_OFFSET_UNIT_OPTIONS,
  type BusinessTimeOffsetMode,
  type ReceiveScopeState,
  formatDepartmentNames,
  formatMemberNames,
  hasDynamicReceiveScope,
  hasFixedReceiveScope,
  normalizeBusinessTimeOffsetUnit,
  resolveDynamicReceiveScopeSummary,
  resolveFixedReceiveScopeSummary,
  resolveReceiveScopeSummary,
} from './receive-scope';

function resolveRemindTypeFromCompanyDto(dto: TaskMessageDTO): RemindType | null {
  const t = String(dto.types || '')
    .trim()
    .toLowerCase();
  if (t === 'form' || t === '表单日期提醒') return 'form_datetime';
  if (t === 'data' || t === '新数据提交') return 'on_submit';
  if (t === 'auto' || t === '自定义时间提醒') return 'custom_time';
  return null;
}

function sanitizeBusinessScenarioLabel(label: string): string {
  const text = label.trim();
  if (!text || text === 'text' || text === 'custom') return '';
  if (/栏目#\d+/u.test(text) || /系统#\d+/u.test(text)) return '';
  return text;
}

function readDtoFormSchedule(dto: TaskMessageDTO): {
  datefield: string;
  compare: string;
  comparenum: string;
  comparerate: string;
} {
  const ext = dto as TaskMessageDTO & {
    datefield?: string;
    compare?: string;
    comparenum?: string;
    comparerate?: string;
  };
  return {
    datefield: String(ext.datefield || '').trim(),
    compare: String(ext.compare || '')
      .trim()
      .toLowerCase(),
    comparenum: String(ext.comparenum || '').trim(),
    comparerate: String(ext.comparerate || '').trim(),
  };
}

function mapCompareToOffsetMode(compare: string): BusinessTimeOffsetMode {
  if (compare === 'local' || compare === 'current') return 'current';
  if (compare === 'after') return 'after';
  return 'before';
}

export interface PushFilterConditionDisplay {
  fieldLabel: string;
  fieldType?: string;
  operator: string;
  value: string;
  valueEnd?: string;
  memberRefs?: Array<{ id?: string | number; name?: string }>;
  departmentRefs?: Array<{ id?: string | number; name?: string }>;
  specialSettings?: Record<string, unknown>;
}

export interface PushTaskDisplayFields {
  receiveScopeSummary: string;
  fixedReceiveScopeSummary: string;
  dynamicReceiveScopeSummary: string;
  filterConditionsSummary: string;
  sendLogicSummary: string;
  filterConditions: PushFilterConditionDisplay[];
  scheduleMode: string;
  businessTimeSummary: string;
  businessScenarioLabel?: string;
  remindType?: RemindType;
  remindTypeLabel: string;
  remindConditionMode?: 'any' | 'match';
  contentFieldMap?: Record<string, string>;
}

const FILTER_OPERATOR_LABELS: Record<string, string> = {
  eq: '等于',
  ne: '不等于',
  in: '等于任意一个',
  not_in: '不等于任意一个',
  contains: '包含',
  not_contains: '不包含',
  gt: '大于',
  gte: '大于等于',
  lt: '小于',
  lte: '小于等于',
  between: '范围为',
  empty: '为空',
  not_empty: '不为空',
};

function isFilterMemberType(fieldType?: string) {
  return fieldType === 'member' || fieldType === 'member_picker' || fieldType === 'member_multi';
}

function isFilterDepartmentType(fieldType?: string) {
  return (
    fieldType === 'department' ||
    fieldType === 'department_picker' ||
    fieldType === 'department_multi'
  );
}

function isFilterRangeOperator(operator: string) {
  return operator === 'between';
}

function filterOperatorNeedsValue(operator: string) {
  return operator !== 'empty' && operator !== 'not_empty';
}

export function summarizeFilterConditionForDisplay(condition: PushFilterConditionDisplay) {
  const op = FILTER_OPERATOR_LABELS[condition.operator] || condition.operator;
  if (!filterOperatorNeedsValue(condition.operator)) {
    return `${condition.fieldLabel} ${op}`;
  }
  if (isFilterRangeOperator(condition.operator)) {
    return `${condition.fieldLabel} ${op} ${condition.value} 至 ${condition.valueEnd || ''}`;
  }
  if (isFilterMemberType(condition.fieldType)) {
    const names = formatMemberNames(condition.memberRefs ?? []);
    return `${condition.fieldLabel} ${op} ${names || '未选择'}`;
  }
  if (isFilterDepartmentType(condition.fieldType)) {
    const names = formatDepartmentNames(condition.departmentRefs ?? []);
    return `${condition.fieldLabel} ${op} ${names || '未选择'}`;
  }
  if (isFilterChoiceType(condition.fieldType || '')) {
    const label = resolveFilterChoiceOptionLabel(condition.value, condition.specialSettings);
    return `${condition.fieldLabel} ${op} ${label || '未选择'}`;
  }
  return `${condition.fieldLabel} ${op} ${condition.value}`;
}

export function buildFilterConditionsSummary(
  conditions: PushFilterConditionDisplay[],
  emptyLabel = '未设置条件，所有单据均可触发',
) {
  if (!conditions.length) return emptyLabel;
  return conditions.map(summarizeFilterConditionForDisplay).join('；');
}

export function buildSendLogicSummary(
  receiveScope: ReceiveScopeState,
  filterConditions: PushFilterConditionDisplay[],
) {
  const filterSummary = buildFilterConditionsSummary(filterConditions);
  const hasFilter = filterConditions.length > 0;
  const dynamicFields = receiveScope.formMemberFields.map((item) => item.fieldLabel).join('、');
  const fixedNames: string[] = [];
  if (receiveScope.allStaff) fixedNames.push('企业全员');
  if (receiveScope.orgTree && receiveScope.recipientDepartments.length) {
    fixedNames.push(formatDepartmentNames(receiveScope.recipientDepartments));
  }
  if (receiveScope.specifiedUsers && receiveScope.recipientMembers.length) {
    fixedNames.push(formatMemberNames(receiveScope.recipientMembers));
  }

  const hasFixed = hasFixedReceiveScope(receiveScope);
  const hasDynamic = hasDynamicReceiveScope(receiveScope);

  if (hasFilter && hasDynamic && hasFixed) {
    return `当单据满足「${filterSummary}」时，通知固定接收人（${fixedNames.join('、')}），并从命中单据读取「${dynamicFields}」字段（同人自动去重）`;
  }
  if (hasFilter && hasDynamic) {
    return `当单据满足「${filterSummary}」时，从命中单据读取「${dynamicFields}」字段作为接收人`;
  }
  if (hasFilter && hasFixed) {
    return `当单据满足「${filterSummary}」时，通知固定接收人（${fixedNames.join('、')}）`;
  }
  if (hasDynamic && hasFixed) {
    return `通知固定接收人（${fixedNames.join('、')}），并从业务单据读取「${dynamicFields}」字段（同人自动去重）`;
  }
  if (hasDynamic) {
    return `从业务单据读取「${dynamicFields}」字段作为接收人`;
  }
  if (hasFixed) {
    return `按固定接收人发送（${fixedNames.join('、')}）`;
  }
  return '未配置接收范围';
}

export function buildBusinessTimeSummary(
  meta: Pick<
    EnterprisePushMeta,
    | 'businessTimeFieldLabel'
    | 'businessTimeFieldKey'
    | 'businessTimeOffsetMode'
    | 'businessTimeOffsetValue'
    | 'businessTimeOffsetUnit'
  >,
) {
  const fieldLabel = meta.businessTimeFieldLabel || meta.businessTimeFieldKey || '';
  if (!fieldLabel) return '';
  if (meta.businessTimeOffsetMode === 'current') {
    return `${fieldLabel} · 当前`;
  }
  const modeLabel =
    BUSINESS_TIME_OFFSET_MODE_OPTIONS.find((item) => item.value === meta.businessTimeOffsetMode)
      ?.label ?? '之前';
  const unitLabel =
    BUSINESS_TIME_OFFSET_UNIT_OPTIONS.find((item) => item.value === meta.businessTimeOffsetUnit)
      ?.label ?? '天';
  return `${fieldLabel} ${modeLabel} ${meta.businessTimeOffsetValue} ${unitLabel}`;
}

function resolveFormDatetimeOffsetValue(
  meta: EnterprisePushMeta | null | undefined,
  formFields: ReturnType<typeof readDtoFormSchedule> | null,
): number {
  if (typeof meta?.businessTimeOffsetValue === 'number') return meta.businessTimeOffsetValue;
  const fromDto = Number(formFields?.comparenum);
  if (Number.isFinite(fromDto) && fromDto > 0) return fromDto;
  return 5;
}

function resolveFormDatetimeScheduleDisplay(
  meta: EnterprisePushMeta | null | undefined,
  dto?: TaskMessageDTO,
): { scheduleMode: string; businessTimeSummary: string } {
  const formFields = dto ? readDtoFormSchedule(dto) : null;
  return {
    scheduleMode: '按表单日期字段提醒',
    businessTimeSummary: buildBusinessTimeSummary({
      businessTimeFieldLabel: meta?.businessTimeFieldLabel || '',
      businessTimeFieldKey: meta?.businessTimeFieldKey || formFields?.datefield || '',
      businessTimeOffsetMode:
        meta?.businessTimeOffsetMode ?? mapCompareToOffsetMode(formFields?.compare || 'before'),
      businessTimeOffsetValue: resolveFormDatetimeOffsetValue(meta, formFields),
      businessTimeOffsetUnit: normalizeBusinessTimeOffsetUnit(
        meta?.businessTimeOffsetUnit ?? formFields?.comparerate ?? 'minute',
      ),
    }),
  };
}

function resolveRemindScheduleDisplay(
  remindType: RemindType | null | undefined,
  meta: EnterprisePushMeta | null | undefined,
  dto?: TaskMessageDTO,
): { scheduleMode: string; businessTimeSummary: string } {
  if (!remindType) {
    return { scheduleMode: '—', businessTimeSummary: '' };
  }
  if (remindType === 'on_submit') {
    return { scheduleMode: '新数据提交时', businessTimeSummary: '' };
  }
  if (remindType === 'form_datetime') {
    return resolveFormDatetimeScheduleDisplay(meta, dto);
  }
  return { scheduleMode: '按固定时间发送', businessTimeSummary: '' };
}

export function buildPushTaskDisplayFields(dto: TaskMessageDTO): PushTaskDisplayFields {
  const { meta, businessScenarioLabel } = parseEnterpriseSendtype(dto.sendtype || '');
  const receiveScope = dtoToReceiveScope(dto, meta);
  const filterConditionsRaw = extractFilterConditionsFromTaskDto(dto);
  const filterConditions = filterConditionsRaw.map((item) => ({
    fieldLabel: item.fieldLabel,
    fieldType: item.fieldType,
    operator: item.operator,
    value: item.value,
    valueEnd: item.valueEnd,
    memberRefs: [...item.memberRefs],
    departmentRefs: [...item.departmentRefs],
    specialSettings: item.specialSettings ? { ...item.specialSettings } : undefined,
  }));
  const contentType = dto.contenttype === 'custom' ? 'custom' : 'text';
  const rawTypes = String(dto.types || '').trim();
  const fromCompanyTypes = resolveRemindTypeFromCompanyDto(dto);
  // types 有值但无法识别 → 未知；勿默认成「自定义时间」误导运营
  let remindType: RemindType | null = null;
  if (fromCompanyTypes) {
    remindType = fromCompanyTypes;
  } else if (!rawTypes) {
    remindType =
      resolveRemindTypeFromLegacy({
        remindType: meta?.remindType,
        contentType,
        scheduleMode: meta?.scheduleMode,
      }) ?? null;
  }
  const remindTypeLabel = remindTypeLabelOf(remindType);
  const { scheduleMode, businessTimeSummary } = resolveRemindScheduleDisplay(remindType, meta, dto);

  return {
    receiveScopeSummary: resolveReceiveScopeSummary(receiveScope),
    fixedReceiveScopeSummary: resolveFixedReceiveScopeSummary(receiveScope),
    dynamicReceiveScopeSummary: resolveDynamicReceiveScopeSummary(receiveScope),
    filterConditionsSummary: buildFilterConditionsSummary(filterConditions),
    sendLogicSummary: buildSendLogicSummary(receiveScope, filterConditions),
    filterConditions,
    scheduleMode,
    businessTimeSummary,
    businessScenarioLabel: sanitizeBusinessScenarioLabel(businessScenarioLabel),
    remindType: remindType ?? undefined,
    remindTypeLabel,
    remindConditionMode: resolveRemindConditionModeFromTaskDto(dto, filterConditionsRaw),
    contentFieldMap: meta?.contentFieldMap ? { ...meta.contentFieldMap } : undefined,
  };
}

export function getFilterOperatorLabel(operator: string) {
  return FILTER_OPERATOR_LABELS[operator] ?? operator;
}
