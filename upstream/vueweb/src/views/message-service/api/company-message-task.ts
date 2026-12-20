import dayjs from 'dayjs';
import {
  normalizeCompanyPushChannels,
  toCrontabCompanyPushChannels,
} from '../shared/company-service-account-record';
import type {
  FilterCondition,
  PushContentType,
  PushLevel,
  PushMessageForm,
} from '../push-setting/push-message/push-message-form-types';
import {
  remindTypeToContentType,
  resolveRemindTypeFromLegacy,
  resolveScenarioPlaceholdersInContent,
} from '../push-setting/push-message/push-message-form-types';
import type {
  PushTaskStatus,
  PushTaskListItem as SettingPushTaskListItem,
} from '../push-setting/push-message/push-task-list-types';
import { computeNextRepeatSendTime } from '../shared/repeat-schedule';
import {
  normalizeActionUrlForSave,
  resolveClickActionUrlForRequest,
} from '../shared/action-url-policy';
import {
  buildServiceAccountLink,
  getOriginalServiceAccountLink,
} from '../shared/service-account-link';
import {
  buildEnterpriseSendtype,
  dtoToReceiveScope,
  extractFilterConditionsFromTaskDto,
  formatStructuredSendmanids,
  parseEnterpriseSendtype,
  resolveRemindConditionModeFromTaskDto,
} from '../push-setting/push-message/company-message-meta';
import {
  buildFilterConditionsSummary,
  buildPushTaskDisplayFields,
  buildSendLogicSummary,
} from '../push-setting/push-message/push-display-utils';
import {
  type ReceiveScopeState,
  buildReceiveTargets,
  normalizeBusinessTimeOffsetUnit,
} from '../push-setting/push-message/receive-scope';
import { pickTaskCreatedAt, pickTaskOperator } from '../shared/task-created-at';
import { buildOneShotCronScheduleFields } from '../shared/send-time';
import { resolvePushLevel } from '../shared/push-level';
import { type TaskMessageDTO, resolveImageUrl } from './message-task';
import {
  companyCrontabRequest,
  companyCrontabRequestWithRetry,
  getCrontabBaseURL,
} from './crontab';

export type { TaskMessageDTO as CompanyTaskMessageDTO };
export type CompanyPushTaskListItem = SettingPushTaskListItem;

/**
 * 企业端提醒类型（crontab apidoc，与平台 push/auto 枚举不同）。
 * A→auto / B→form / C→data
 */
export type CompanyMessageTypes = 'auto' | 'form' | 'data';

/** 与 crontab apidoc 企业端 sendmantype 对齐（拼写 specifial 为远端约定） */
export type CompanySendManType = 'all' | 'organization' | 'specifial' | 'form';

/** addcompanymessage 请求体（对齐 crontab 企业端；扩展字段见 apidoc） */
export interface AddCompanyMessageRequest {
  title: string;
  /** 企业端：auto | form | data */
  types?: CompanyMessageTypes;
  level?: string;
  contentType?: string;
  content?: string;
  imageUr1?: string;
  imagePosition?: string;
  repeatCycle?: string;
  confirmMechanism?: string;
  pushMethods?: string | string[];
  clickAetionWrl?: string;
  receiveTargets?: string;
  /** 到点拉人策略：all / organization / specifial / form（form 仅 types=form） */
  sendmantype?: CompanySendManType;
  /** organization 时部门 ID，多部门逗号分隔 */
  sendmandeptid?: string;
  sendmanids?: string;
  /** 表单成员字段 key，逗号分隔（动态接收人） */
  formMemberFieldKeys?: string;
  sendtime?: string;
  sendmonth?: string;
  sendday?: string;
  sendhour?: string;
  sendminute?: string;
  /** 每周：cron 星期（0/7=周日，1–6=周一至周六） */
  sendweek?: string;
  repeatend?: string;
  sendtype?: string;
  /** 系统 ID（业务场景）；兼容 systemId / system_id */
  systemid?: string;
  /** 栏目 ID（业务场景）；兼容 projectId / project_id */
  projectid?: string;
  /** types=form：日期/日期时间字段 key */
  datefield?: string;
  /** types=form：local=当前 / before=之前 / after=之后 */
  compare?: string;
  /** types=form：偏移数字 */
  comparenum?: string;
  /** types=form：minute | hour | day */
  comparerate?: string;
  /** types=form：anyone | condition */
  conditiontype?: string;
  /** types=form：提醒条件 JSON（建议下发字符串，避免远端丢对象字段） */
  condition?: string | Record<string, unknown>;
  /**
   * 筛选规则 / 动态成员字段合写（crontab 现网常把 formMemberFieldKeys 落在 filter_rules）。
   * 同时保留 filterRules 对象与 filter_rules 字符串双写。
   */
  filterRules?: EnterpriseFilterRulesPayload & { formMemberFieldKeys?: string[] };
  /** 与 filterRules 同内容的 JSON 字符串，兼容只读 snake_case 列 */
  filter_rules?: string;
}

/** UI remindType → crontab types */
export function remindTypeToCompanyTypes(
  remindType: PushMessageForm['remindType'],
): CompanyMessageTypes {
  if (remindType === 'form_datetime') return 'form';
  if (remindType === 'on_submit') return 'data';
  return 'auto';
}

export function companyTypesToRemindType(
  types: string | undefined,
): PushMessageForm['remindType'] | undefined {
  const t = (types || '').trim().toLowerCase();
  if (t === 'form' || t === '表单日期提醒') return 'form_datetime';
  if (t === 'data' || t === '新数据提交') return 'on_submit';
  if (t === 'auto' || t === '自定义时间提醒') return 'custom_time';
  return undefined;
}

/** 与需求文档对齐的 filterRules 形状；供后端上线后双写 */
export interface EnterpriseFilterRulesPayload {
  systemId: number | null;
  columnId: number | null;
  businessScenarioLabel: string;
  logic: 'and';
  conditions: Array<{
    fieldKey: string;
    fieldLabel: string;
    fieldType: string;
    operator: string;
    value: string;
    valueEnd?: string;
    memberIds: string[];
    departmentIds: string[];
  }>;
}

function sanitizeStoredBusinessScenarioLabel(raw: string | undefined | null): string {
  const text = String(raw || '').trim();
  if (!text) return '';
  // 禁止把「栏目#9 / 系统#25」写进 filterRules，详情/复用会永久脏标签
  if (/栏目#\d+/u.test(text) || /系统#\d+/u.test(text)) return '';
  if (text === 'text' || text === 'custom') return '';
  return text;
}

/** 从表单生成 filterRules；创建任务时写入请求体，供 crontab 与 send 公式共用 */
export function buildEnterpriseFilterRulesPayload(
  form: PushMessageForm,
): EnterpriseFilterRulesPayload {
  return {
    systemId: form.systemId,
    columnId: form.columnId,
    businessScenarioLabel: sanitizeStoredBusinessScenarioLabel(form.businessScenarioLabel),
    logic: 'and',
    conditions: form.filterConditions.map((item: FilterCondition) => ({
      fieldKey: item.fieldKey,
      fieldLabel: item.fieldLabel,
      fieldType: item.fieldType,
      operator: item.operator,
      value: item.value,
      valueEnd: item.valueEnd,
      memberIds: (item.memberRefs ?? [])
        .map((ref: FilterCondition['memberRefs'][number]) => String(ref.id ?? '').trim())
        .filter(Boolean),
      departmentIds: (item.departmentRefs ?? [])
        .map((ref: FilterCondition['departmentRefs'][number]) => String(ref.id ?? '').trim())
        .filter(Boolean),
    })),
  };
}

/** 有筛选行时强制 match，避免 UI 状态与条件数组脱节导致写成 anyone */
function withEffectiveRemindCondition(form: PushMessageForm): PushMessageForm {
  if (form.filterConditions.length > 0 && form.remindConditionMode !== 'match') {
    return { ...form, remindConditionMode: 'match' };
  }
  return form;
}

/** @deprecated 使用 extractFilterConditionsFromTaskDto；保留导出兼容 */
export function extractCompanyTaskFilterConditions(dto: TaskMessageDTO): FilterCondition[] {
  return extractFilterConditionsFromTaskDto(dto);
}

export function resolveCompanyTaskRemindConditionMode(
  dto: TaskMessageDTO,
  conditions: FilterCondition[],
): 'any' | 'match' {
  return resolveRemindConditionModeFromTaskDto(dto, conditions);
}

export interface UpdateCompanyStatusRequest {
  id: string;
  /** 远端只认「启用」「停用」，勿传「已启用/已停用」 */
  status: '启用' | '停用';
}

/** 写入 addcompanymessage.level：与收件箱 level 枚举对齐，勿再写 high/medium（会被落成 important） */
const LEVEL_TO_GRADE: Record<PushLevel, string> = {
  urgent: 'urgent',
  important: 'important',
  normal: 'normal',
};

const SENDMAN_TO_RECEIVE_METHOD: Record<string, string> = {
  all_staff: 'all_staff',
  org_tree: 'org_tree',
  role_permission: 'form_designer',
  form_designer: 'form_designer',
  specified_users: 'specified_users',
  super_admin_only: 'form_designer',
  super_admin_and_admin: 'form_designer',
};

function dtoStatusToTaskStatus(status: string): PushTaskStatus {
  const s = (status || '').trim();
  if (s === '停用' || s === '已停用' || s.includes('停用')) return 'disabled';
  if (s === '启用' || s === '已启用' || (s.includes('启用') && !s.includes('停用'))) {
    return 'pending';
  }
  if (s.includes('发送中')) return 'sending';
  if (s.includes('已发送') || s.includes('完成')) return 'sent';
  // 空值或未知枚举：不要伪装成「待发送」
  return 'unknown';
}

function countIds(idsStr: string): number {
  if (!idsStr) return 0;
  return idsStr.split(',').filter(Boolean).length;
}

function mapImagePosition(raw: string): 'above' | 'below' | undefined {
  if (raw === 'top') return 'above';
  if (raw === 'bottom') return 'below';
  return undefined;
}

function buildRepeatFields(repeat: string, dto: TaskMessageDTO) {
  const h = (dto.sendhour || '09').padStart(2, '0');
  const m = (dto.sendminute || '00').padStart(2, '0');
  return {
    repeatCycle: repeat,
    repeatSendTime: `${h}:${m}`,
    repeatWeekday: repeat === '每周' ? Number(dto.sendweek || dto.sendday) || 5 : 5,
    repeatMonthDay: repeat === '每月' ? Number(dto.sendday) || 15 : 15,
    repeatEndDate: repeat === '每天' ? dto.repeatend || '' : '',
    repeatEndWeek: repeat === '每周' ? dto.repeatend || '' : '',
    repeatEndMonth: repeat === '每月' ? dto.repeatend || '' : '',
    fixedSendTime: repeat === '不重复' ? dto.repeatend || dto.sendtime || '' : undefined,
  };
}

function deriveNextSendTime(dto: TaskMessageDTO, repeat: string): string | undefined {
  if (repeat === '不重复') return undefined;
  return computeNextRepeatSendTime(buildRepeatFields(repeat, dto)) ?? undefined;
}

function deriveSubStatus(
  dto: TaskMessageDTO,
  taskStatus: PushTaskStatus,
): CompanyPushTaskListItem['subStatus'] {
  const repeat = dto.repeat || '不重复';
  if (taskStatus === 'sent' && repeat !== '不重复') return 'recurring';
  const confirmPending = countIds(dto.confirmendids) > 0 && dto.confirm?.includes('确认');
  if (taskStatus === 'sent' && confirmPending) return 'pending_confirm';
  return undefined;
}

function resolveReceiveMethod(dto: TaskMessageDTO): string {
  if (dto.sendman?.includes(',')) return dto.sendman;
  return SENDMAN_TO_RECEIVE_METHOD[dto.sendman] ?? dto.sendman ?? 'all_staff';
}

function resolveDisplayRepeatCycle(
  remindType: CompanyPushTaskListItem['remindType'],
  crontabRepeat: string,
  meta: ReturnType<typeof parseEnterpriseSendtype>['meta'],
): string {
  if (remindType === 'form_datetime' && meta?.formRepeatCycle) return meta.formRepeatCycle;
  if (remindType === 'custom_time' && meta?.uiRepeatCycle) return meta.uiRepeatCycle;
  return crontabRepeat;
}

function resolveTaskClickActionUrl(raw: string | undefined): string {
  const url = raw || '';
  const origin = typeof window === 'undefined' ? '' : window.location.origin;
  const original = getOriginalServiceAccountLink(url, origin);
  return original ? normalizeActionUrlForSave(original).value : url;
}

function resolveCompanySendUrl(form: PushMessageForm): string {
  const url = resolveClickActionUrlForRequest(form.clickAction, form.clickActionUrl);
  if (!url || !form.pushChannels.includes('服务号')) return url;
  const bridge = buildServiceAccountLink(url, window.location.origin);
  if (!bridge) throw new Error('服务号跳转链接无效，请检查跳转地址');
  return bridge;
}

/** 企业端 TaskMessageDTO → 列表项 */
export function companyTaskMessageToListItem(dto: TaskMessageDTO): CompanyPushTaskListItem {
  const { meta } = parseEnterpriseSendtype(dto.sendtype || '');
  const crontabRepeat = dto.repeat || '不重复';
  const taskStatus = dtoStatusToTaskStatus(dto.status);
  const receiveMethod = resolveReceiveMethod(dto);
  const readCount = countIds(dto.readend);
  const confirmCount = countIds(dto.confirmendids);
  const display = buildPushTaskDisplayFields(dto);
  const remindType = display.remindType;
  const displayRepeat = resolveDisplayRepeatCycle(remindType, crontabRepeat, meta);
  const repeatFields = buildRepeatFields(displayRepeat, dto);
  const isCustomTime = remindType === 'custom_time';
  const filterConditions = extractCompanyTaskFilterConditions(dto);
  const filterConditionDisplay = filterConditions.map((item) => ({
    fieldLabel: item.fieldLabel,
    fieldType: item.fieldType,
    operator: item.operator,
    value: item.value,
    valueEnd: item.valueEnd,
    memberRefs: item.memberRefs,
    departmentRefs: item.departmentRefs,
    specialSettings: item.specialSettings,
  }));
  const remindConditionMode = resolveCompanyTaskRemindConditionMode(dto, filterConditions);

  return {
    id: String(dto.id ?? ''),
    title: dto.title || '',
    taskNo: `TASK-${dto.id}`,
    contentType: (dto.contenttype === 'custom' ? 'custom' : 'text') as PushContentType,
    remindType,
    remindTypeLabel: display.remindTypeLabel,
    remindConditionMode,
    businessScenarioLabel: display.businessScenarioLabel || '',
    receiveMethod,
    receiveScopeSummary: display.receiveScopeSummary,
    fixedReceiveScopeSummary: display.fixedReceiveScopeSummary,
    dynamicReceiveScopeSummary: display.dynamicReceiveScopeSummary,
    sendLogicSummary: buildSendLogicSummary(dtoToReceiveScope(dto, meta), filterConditionDisplay),
    filterConditionsSummary: buildFilterConditionsSummary(filterConditionDisplay),
    filterConditions: filterConditionDisplay,
    triggerSource: '企业公告手动发布',
    pushChannels: normalizeCompanyPushChannels(dto.sendstyle),
    clickAction: dto.sendurl ? '跳转' : '无跳转',
    clickActionUrl: resolveTaskClickActionUrl(dto.sendurl),
    scheduleMode: display.scheduleMode,
    businessTimeSummary: display.businessTimeSummary,
    ...repeatFields,
    // jdy2-repeat: list end time
    ...(remindType === 'form_datetime' && displayRepeat !== '不重复'
      ? { repeatEndDate: dto.repeatend || '', repeatEndWeek: '', repeatEndMonth: '' }
      : {}),
    fixedSendTime: isCustomTime ? repeatFields.fixedSendTime : undefined,
    imageUrl: resolveImageUrl(dto.image || ''),
    imagePosition: mapImagePosition(dto.imageposition),
    confirmMechanism: dto.confirm || '不要求确认',
    level: resolvePushLevel(dto.sendgrade, (dto as TaskMessageDTO & { level?: string }).level),
    readCount,
    unreadCount: 0,
    taskStatus,
    subStatus: isCustomTime ? deriveSubStatus(dto, taskStatus) : undefined,
    nextSendTime: isCustomTime ? deriveNextSendTime(dto, displayRepeat) : undefined,
    sendTime: isCustomTime ? dto.sendtime || '' : '',
    createdAt: pickTaskCreatedAt(dto as TaskMessageDTO & Record<string, unknown>),
    operator: pickTaskOperator(dto as TaskMessageDTO & Record<string, unknown>) || undefined,
    messageContent: dto.content || '',
    contentFieldMap: display.contentFieldMap,
    sendResult: confirmCount > 0 ? `已确认 ${confirmCount} 人` : '',
  };
}

function parseTimeHM(time: string): [string, string] {
  const parts = (time || '00:00').split(':');
  return [parts[0] || '00', parts[1] || '00'];
}

function collectScheduleFields(form: PushMessageForm): Record<string, string> {
  // B/C：真实触发在 meta；crontab 仍需合法时间字段才能建任务
  if (form.remindType === 'on_submit' || form.scheduleMode === 'business') {
    const placeholder = dayjs().add(10, 'year').format('YYYY-MM-DD HH:mm:ss');
    const m = placeholder.match(/^(\d{4})-(\d{2})-(\d{2})\s+(\d{2}):(\d{2})/);
    if (!m) return { sendtime: placeholder, repeatend: placeholder };
    return {
      sendtime: placeholder,
      repeatend: placeholder,
      sendmonth: String(Number(m[2])),
      sendday: String(Number(m[3])),
      sendhour: m[4],
      sendminute: m[5],
      sendweek: '*',
    };
  }

  // crontab 仅认每天/每周/每月；每两周→每周、每年→每月（真实周期在 sendtype meta.uiRepeatCycle）
  let cycle = form.repeatCycle;
  if (form.repeatCycle === '每两周') cycle = '每周';
  else if (form.repeatCycle === '每年') cycle = '每月';

  if (cycle === '不重复') {
    const dt = form.fixedSendTime;
    if (!dt) return {};
    return buildOneShotCronScheduleFields(dt);
  }

  const [hour, minute] = parseTimeHM(form.repeatSendTime);

  if (cycle === '每天') {
    return {
      sendhour: hour,
      sendminute: minute,
      sendday: '*',
      sendmonth: '*',
      sendweek: '*',
      repeatend: form.repeatEndDate,
    };
  }

  if (cycle === '每周') {
    return {
      sendhour: hour,
      sendminute: minute,
      sendday: '*',
      sendmonth: '*',
      /** crontab：sendweek → cron t_week；「每两周」仅存 meta，cron 先按每周落 */
      sendweek: String(form.repeatWeekday),
      repeatend: form.repeatEndWeek || form.repeatEndDate,
    };
  }

  if (cycle === '每月') {
    return {
      sendhour: hour,
      sendminute: minute,
      sendday: String(form.repeatMonthDay),
      sendmonth: '*',
      sendweek: '*',
      // 每年落成每月时，结束日可能在 repeatEndDate（B 表单日期）
      repeatend: form.repeatEndMonth || form.repeatEndDate,
    };
  }

  return {};
}

/**
 * 映射 crontab 企业端 sendmantype。
 * 全员优先；B(form)/C(data) 仅表单成员字段时用 form；否则 organization → specifial。
 */
export function resolveCompanySendManType(
  scope: ReceiveScopeState,
  options?: { companyTypes?: CompanyMessageTypes },
): CompanySendManType {
  if (scope.allStaff) return 'all';
  const formOnlyTypes = options?.companyTypes === 'form' || options?.companyTypes === 'data';
  if (formOnlyTypes && scope.formDesigner && scope.formMemberFields.length > 0) {
    return 'form';
  }
  if (scope.orgTree && scope.recipientDepartments.length > 0) return 'organization';
  return 'specifial';
}

export function resolveCompanySendManDeptId(scope: ReceiveScopeState): string {
  if (!(scope.orgTree && scope.recipientDepartments.length)) return '';
  return scope.recipientDepartments
    .map((item: ReceiveScopeState['recipientDepartments'][number]) => String(item.id ?? '').trim())
    .filter(Boolean)
    .join(',');
}

function resolveFormMemberFieldKeys(scope: ReceiveScopeState): string {
  return scope.formMemberFields
    .map((item) => String(item.fieldKey ?? '').trim())
    .filter(Boolean)
    .join(',');
}

/** UI「当前」→ crontab compare=local */
function mapBusinessOffsetToCompare(mode: PushMessageForm['businessTimeOffsetMode']): string {
  if (mode === 'current') return 'local';
  return mode;
}

function buildCompanyConditionPayload(form: PushMessageForm): Record<string, unknown> {
  return {
    logic: 'and',
    conditions: form.filterConditions.map((item: FilterCondition) => ({
      fieldKey: item.fieldKey,
      fieldLabel: item.fieldLabel,
      fieldType: item.fieldType,
      operator: item.operator,
      value: item.value,
      valueEnd: item.valueEnd,
      memberIds: (item.memberRefs ?? [])
        .map((ref: FilterCondition['memberRefs'][number]) => String(ref.id ?? '').trim())
        .filter(Boolean),
      departmentIds: (item.departmentRefs ?? [])
        .map((ref: FilterCondition['departmentRefs'][number]) => String(ref.id ?? '').trim())
        .filter(Boolean),
    })),
  };
}

function resolveSendManIds(form: PushMessageForm): string {
  return formatStructuredSendmanids(form);
}

function resolveReceiveTargets(form: PushMessageForm): string {
  return buildReceiveTargets(form.receiveScope);
}

function readDtoSystemId(dto: TaskMessageDTO): number | null {
  const raw =
    (dto as TaskMessageDTO & { systemid?: string; systemId?: string; system_id?: string })
      .systemid ??
    (dto as TaskMessageDTO & { systemId?: string }).systemId ??
    (dto as TaskMessageDTO & { system_id?: string }).system_id;
  if (raw === undefined || raw === null || String(raw).trim() === '') return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
}

function readDtoProjectId(dto: TaskMessageDTO): number | null {
  const raw =
    (dto as TaskMessageDTO & { projectid?: string; projectId?: string; project_id?: string })
      .projectid ??
    (dto as TaskMessageDTO & { projectId?: string }).projectId ??
    (dto as TaskMessageDTO & { project_id?: string }).project_id;
  if (raw === undefined || raw === null || String(raw).trim() === '') return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
}

/** 企业 DTO → 复用表单（尽可能还原接收范围、业务场景、筛选、定时） */
// eslint-disable-next-line complexity -- 复用字段映射分支较多，保持单函数便于对照 DTO
export function companyDtoToReuseForm(
  dto: TaskMessageDTO,
  defaults: {
    plainTextDefaultContent: string;
    triggerSourceLabel: string;
    gradeToLevel: Record<string, PushLevel>;
  },
): Partial<PushMessageForm> {
  const { businessScenarioLabel, meta } = parseEnterpriseSendtype(dto.sendtype || '');
  const repeat = dto.repeat || '不重复';
  const h = (dto.sendhour || '09').padStart(2, '0');
  const m = (dto.sendminute || '00').padStart(2, '0');
  const contentType = (dto.contenttype === 'custom' ? 'custom' : 'text') as PushContentType;
  const scheduleMode = meta?.scheduleMode ?? 'fixed';
  const remindType =
    companyTypesToRemindType(dto.types) ??
    resolveRemindTypeFromLegacy({
      remindType: meta?.remindType,
      contentType,
      scheduleMode,
    }) ??
    'custom_time';

  const scenarioLabel = (() => {
    const raw = (businessScenarioLabel || '').trim();
    if (!raw || raw === 'text' || raw === 'custom') return '';
    return raw;
  })();

  return {
    title: dto.title || '',
    level: resolvePushLevel(
      dto.sendgrade,
      (dto as TaskMessageDTO & { level?: string }).level,
      defaults.gradeToLevel[dto.sendgrade],
    ),
    remindType,
    contentType: remindTypeToContentType(remindType),
    systemId: meta?.systemId ?? readDtoSystemId(dto),
    columnId: meta?.columnId ?? readDtoProjectId(dto),
    businessScenarioLabel: scenarioLabel,
    businessFieldKeys: meta?.businessFieldKeys ? [...meta.businessFieldKeys] : [],
    contentFieldMap: meta?.contentFieldMap ? { ...meta.contentFieldMap } : {},
    content: dto.content || defaults.plainTextDefaultContent,
    imageUrl: dto.image || '',
    imagePosition: dto.imageposition === 'top' ? 'above' : 'below',
    receiveScope: dtoToReceiveScope(dto, meta),
    filterConditions: extractCompanyTaskFilterConditions(dto),
    remindConditionMode: resolveCompanyTaskRemindConditionMode(
      dto,
      extractCompanyTaskFilterConditions(dto),
    ),
    triggerSource: defaults.triggerSourceLabel,
    clickAction: dto.sendurl ? '跳转' : '无跳转',
    clickActionUrl: resolveTaskClickActionUrl(dto.sendurl),
    scheduleMode: remindType === 'form_datetime' ? 'business' : 'fixed',
    businessTimeFieldKey:
      meta?.businessTimeFieldKey ||
      (dto as TaskMessageDTO & { datefield?: string }).datefield ||
      '',
    businessTimeFieldLabel: meta?.businessTimeFieldLabel ?? '',
    businessTimeOffsetMode:
      meta?.businessTimeOffsetMode ??
      (() => {
        const compare = String(
          (dto as TaskMessageDTO & { compare?: string }).compare || '',
        ).toLowerCase();
        if (compare === 'local' || compare === 'current') return 'current' as const;
        if (compare === 'after') return 'after' as const;
        if (compare === 'before') return 'before' as const;
        return 'before' as const;
      })(),
    businessTimeOffsetValue: (() => {
      if (typeof meta?.businessTimeOffsetValue === 'number') return meta.businessTimeOffsetValue;
      const n = Number((dto as TaskMessageDTO & { comparenum?: string }).comparenum);
      return Number.isFinite(n) && n > 0 ? n : 5;
    })(),
    businessTimeOffsetUnit: normalizeBusinessTimeOffsetUnit(
      meta?.businessTimeOffsetUnit ??
        (dto as TaskMessageDTO & { comparerate?: string }).comparerate ??
        'minute',
    ),
    pushChannels: normalizeCompanyPushChannels(dto.sendstyle),
    confirmMechanism: dto.confirm || '不要求确认',
    fixedSendTime: repeat === '不重复' ? dto.repeatend || dto.sendtime || '' : '',
    // B：formRepeatCycle；A：uiRepeatCycle（每两周/每年）优先于 crontab 映射值
    repeatCycle:
      remindType === 'form_datetime' && meta?.formRepeatCycle
        ? meta.formRepeatCycle
        : meta?.uiRepeatCycle || repeat,
    repeatSendTime: `${h}:${m}`,
    repeatWeekday:
      repeat === '每周' || repeat === '每两周' ? Number(dto.sendweek || dto.sendday) || 5 : 5,
    repeatMonthDay: repeat === '每月' ? Number(dto.sendday) || 15 : 15,
    repeatEndDate: resolveReuseRepeatEndDate({
      remindType,
      meta,
      crontabRepeat: repeat,
      dtoRepeatEnd: dto.repeatend || '',
    }),
    repeatEndWeek: repeat === '每周' ? dto.repeatend || '' : '',
    repeatEndMonth: repeat === '每月' ? dto.repeatend || '' : '',
  };
}

function resolveReuseRepeatEndDate(params: {
  remindType: ReturnType<typeof resolveRemindTypeFromLegacy>;
  meta: ReturnType<typeof parseEnterpriseSendtype>['meta'];
  crontabRepeat: string;
  dtoRepeatEnd: string;
}): string {
  if (params.remindType === 'form_datetime' && params.meta?.formRepeatEndDate) {
    return params.meta.formRepeatEndDate;
  }
  // jdy2-repeat: reuse end time
  if (params.remindType === 'form_datetime') {
    return params.crontabRepeat === '不重复' ? '' : params.dtoRepeatEnd;
  }
  if (params.crontabRepeat === '每天' || params.crontabRepeat === '每两周') {
    return params.dtoRepeatEnd;
  }
  return '';
}

function resolveCrontabRepeatCycle(form: PushMessageForm): string {
  if (form.remindType === 'form_datetime') return form.repeatCycle; // jdy2-repeat: real cycle
  if (form.remindType !== 'custom_time') return '不重复';
  if (form.repeatCycle === '每年') return '每月';
  if (form.repeatCycle === '每两周') return '每周';
  return form.repeatCycle;
}

function applyCompanyFormTypeFields(
  body: AddCompanyMessageRequest,
  form: PushMessageForm,
  companyTypes: CompanyMessageTypes,
): void {
  if (companyTypes === 'auto') {
    Object.assign(body, collectScheduleFields(form));
    return;
  }

  // B/C 筛选条件都写顶栏：现网常不回传 sendtype，只靠 meta 会丢
  const useCondition = form.remindConditionMode === 'match' && form.filterConditions.length > 0;
  body.conditiontype = useCondition ? 'condition' : 'anyone';
  if (useCondition) {
    body.condition = JSON.stringify(buildCompanyConditionPayload(form));
  }

  if (companyTypes !== 'form') return;
  body.datefield = form.businessTimeFieldKey || undefined;
  body.compare = mapBusinessOffsetToCompare(form.businessTimeOffsetMode);
  body.comparenum = String(form.businessTimeOffsetValue ?? '');
  body.comparerate = form.businessTimeOffsetUnit;
  if (form.repeatCycle !== '不重复') body.repeatend = form.repeatEndDate; // jdy2-repeat: end time
}

/** 企业表单 → addcompanymessage（对齐 crontab types / systemid / projectid / form 字段） */
export function companyFormToAddRequest(form: PushMessageForm): AddCompanyMessageRequest {
  const effectiveForm = withEffectiveRemindCondition(form);
  const scope = effectiveForm.receiveScope;
  const companyTypes = remindTypeToCompanyTypes(effectiveForm.remindType);
  const sendmantype = resolveCompanySendManType(scope, { companyTypes });
  const sendmandeptid = resolveCompanySendManDeptId(scope);
  const formMemberFieldKeys = resolveFormMemberFieldKeys(scope);
  const useCondition =
    effectiveForm.remindConditionMode === 'match' && effectiveForm.filterConditions.length > 0;
  const filterRulesPayload = {
    ...buildEnterpriseFilterRulesPayload(effectiveForm),
    ...(formMemberFieldKeys
      ? {
          formMemberFieldKeys: formMemberFieldKeys
            .split(',')
            .map((item) => item.trim())
            .filter(Boolean),
        }
      : {}),
  };

  const body: AddCompanyMessageRequest = {
    title: effectiveForm.title,
    types: companyTypes,
    level: LEVEL_TO_GRADE[effectiveForm.level] ?? 'normal',
    contentType: remindTypeToContentType(effectiveForm.remindType),
    // 系统/表单名在创建时落成明文；字段 {{id}} 仍留给 forms 按单据替换
    content: resolveScenarioPlaceholdersInContent(
      effectiveForm.content,
      effectiveForm.businessScenarioLabel,
    ),
    imageUr1: effectiveForm.imageUrl,
    imagePosition: effectiveForm.imagePosition === 'above' ? 'top' : 'bottom',
    repeatCycle: resolveCrontabRepeatCycle(effectiveForm),
    confirmMechanism: effectiveForm.confirmMechanism,
    pushMethods: toCrontabCompanyPushChannels(effectiveForm.pushChannels),
    clickAetionWrl: resolveCompanySendUrl(effectiveForm),
    receiveTargets: resolveReceiveTargets(effectiveForm),
    sendmantype,
    sendmanids: resolveSendManIds(effectiveForm),
    sendtype: buildEnterpriseSendtype({
      ...effectiveForm,
      contentType: remindTypeToContentType(effectiveForm.remindType),
    }),
  };

  if (typeof effectiveForm.systemId === 'number') {
    body.systemid = String(effectiveForm.systemId);
  }
  if (typeof effectiveForm.columnId === 'number') {
    body.projectid = String(effectiveForm.columnId);
  }
  if (formMemberFieldKeys) {
    body.formMemberFieldKeys = formMemberFieldKeys;
  }
  // 条件或动态字段任一存在就双写 filterRules / filter_rules，避免 crontab 只留 formMemberFieldKeys
  if (useCondition || formMemberFieldKeys) {
    body.filterRules = filterRulesPayload;
    body.filter_rules = JSON.stringify(filterRulesPayload);
  }
  if (sendmandeptid) {
    body.sendmandeptid = sendmandeptid;
  }

  applyCompanyFormTypeFields(body, effectiveForm, companyTypes);
  return body;
}

export function fetchCompanyMessageTaskList() {
  // apidoc：企业列表不支持按 types 筛选，传 push 无效且可能误导；只带 cid（拦截器注入）
  // 列表偶发 504/超时：自动短重试一次，减少「打开页就要手点重试」
  return companyCrontabRequestWithRetry<TaskMessageDTO[]>(
    {
      url: `${getCrontabBaseURL()}/Api.companymessagelist`,
      method: 'post',
      data: {},
    },
    { retries: 1, delayMs: 800 },
  );
}

export function addCompanyMessageTask(data: AddCompanyMessageRequest) {
  return companyCrontabRequest<string>({
    url: `${getCrontabBaseURL()}/Api.addcompanymessage`,
    method: 'post',
    data,
  });
}

export function fetchCompanyMessageTaskDetail(id: string) {
  return companyCrontabRequest<TaskMessageDTO>({
    url: `${getCrontabBaseURL()}/Api.companymessagedetail`,
    method: 'post',
    data: { id },
  });
}

export function deleteCompanyMessageTask(data: { id: string }) {
  return companyCrontabRequest<string>({
    url: `${getCrontabBaseURL()}/Api.delcompanymessage`,
    method: 'post',
    data,
  });
}

export function updateCompanyMessageTaskStatus(data: UpdateCompanyStatusRequest) {
  return companyCrontabRequest<string>({
    url: `${getCrontabBaseURL()}/Api.updatecompanystatus`,
    method: 'post',
    data,
  });
}
