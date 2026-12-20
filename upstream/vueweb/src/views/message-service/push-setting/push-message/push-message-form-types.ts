import type { MemberFieldRef } from '@/views/form-designer/utils/member-field-utils';
import type { DepartmentFieldRef } from '@/views/form-designer/utils/department-field-utils';
import type {
  BusinessTimeOffsetMode,
  BusinessTimeOffsetUnit,
  ReceiveScopeState,
} from './receive-scope';

export type PushLevel = 'normal' | 'important' | 'urgent';
/** @deprecated 兼容 crontab contenttype；以 remindType 为准 */
export type PushContentType = 'text' | 'custom';
/** 提醒类型：A 自定义时间 / B 表单日期字段 / C 新数据提交 */
export type RemindType = 'custom_time' | 'form_datetime' | 'on_submit';
/** 提醒条件：任意数据 / 满足筛选 */
export type RemindConditionMode = 'any' | 'match';
export type DialogMode = 'create' | 'reuse';

export interface FilterCondition {
  id: string;
  fieldKey: string;
  fieldLabel: string;
  fieldType: string;
  operator: string;
  value: string;
  valueEnd?: string;
  memberRefs: MemberFieldRef[];
  departmentRefs: DepartmentFieldRef[];
  specialSettings?: Record<string, unknown>;
}

export interface PushMessageForm {
  title: string;
  level: PushLevel;
  /** 提醒类型（产品入口） */
  remindType: RemindType;
  /** 落 crontab contenttype；由 remindType 同步 */
  contentType: PushContentType;
  systemId: number | null;
  columnId: number | null;
  businessScenarioLabel: string;
  businessFieldKeys: string[];
  /** 正文 {{field_id}} → 字段标题，仅供回显；取值用 field_id */
  contentFieldMap: Record<string, string>;
  content: string;
  imageUrl: string;
  imagePosition: 'above' | 'below';
  receiveScope: ReceiveScopeState;
  filterConditions: FilterCondition[];
  /** B/C：任意数据 | 满足条件 */
  remindConditionMode: RemindConditionMode;
  triggerSource: string;
  clickAction: string;
  clickActionUrl: string;
  scheduleMode: string;
  businessTimeFieldKey: string;
  businessTimeFieldLabel: string;
  businessTimeOffsetMode: BusinessTimeOffsetMode;
  businessTimeOffsetValue: number;
  businessTimeOffsetUnit: BusinessTimeOffsetUnit;
  pushChannels: string[];
  confirmMechanism: string;
  fixedSendTime: string;
  repeatCycle: string;
  repeatSendTime: string;
  repeatWeekday: number;
  repeatMonthDay: number;
  repeatEndDate: string;
  repeatEndWeek: string;
  repeatEndMonth: string;
}

export const LEVEL_LABELS: Record<PushLevel, string> = {
  normal: '普通',
  important: '重要',
  urgent: '紧急',
};

export const LEVEL_HINTS: Record<PushLevel, string> = {
  normal: '普通消息默认弱提醒，可不要求确认。',
  important: '重要消息加强提醒，建议要求确认已读。',
  urgent: '紧急消息优先展示，建议要求确认已读。',
};

export const CONTENT_TYPE_OPTIONS = [
  { label: '纯文字', value: 'text' as const },
  { label: '自定义正文', value: 'custom' as const },
];

export const CONTENT_TYPE_HINTS: Record<PushContentType, string> = {
  text: '纯文字只发送标题和正文。',
  custom: '自定义正文支持变量；业务场景里勾选字段并确认后写入正文，发送时按每条单据替换。',
};

export const REMIND_TYPE_OPTIONS = [
  { label: '自定义时间提醒', value: 'custom_time' as const },
  { label: '表单日期提醒', value: 'form_datetime' as const },
  { label: '新数据提交时提醒', value: 'on_submit' as const },
];

export const REMIND_TYPE_HINTS: Record<RemindType, string> = {
  custom_time: '按设定的日期时间发送，可设置重复。',
  form_datetime:
    '按每条单据的日期字段到点发送，不是点保存就立刻推。\n「当前」= 字段上的那个时间点；只有日期没有时分时会按当天 0 点算，白天再保存容易已过点不发。\n想新增后马上通知，请选「新数据提交时提醒」。\n须先启用任务再提交单据；存量不会自动补挂。',
  on_submit: '新建提交成功时发送；修改已有单据不会触发。',
};

export const REMIND_CONDITION_MODE_OPTIONS = [
  { label: '任意数据', value: 'any' as const },
  { label: '满足条件的数据', value: 'match' as const },
];

/** B 类型重复：存盘值保持短文案，展示用完整说法 */
export const FORM_DATETIME_REPEAT_OPTIONS = [
  { value: '不重复', label: '只提醒一次' },
  { value: '每天', label: '每天提醒一次' },
  { value: '每周', label: '每周提醒一次' },
  { value: '每两周', label: '每两周提醒一次' },
  { value: '每月', label: '每月提醒一次' },
  { value: '每年', label: '每年提醒一次' },
] as const;

export type FormDatetimeRepeatCycle = (typeof FORM_DATETIME_REPEAT_OPTIONS)[number]['value'];

export const FORM_DATETIME_REPEAT_VALUES = FORM_DATETIME_REPEAT_OPTIONS.map(
  (item) => item.value,
) as FormDatetimeRepeatCycle[];

export function formDatetimeRepeatLabel(cycle: string): string {
  return FORM_DATETIME_REPEAT_OPTIONS.find((item) => item.value === cycle)?.label ?? cycle;
}

export function remindTypeToContentType(
  remindType: RemindType | null | undefined,
): PushContentType {
  return remindType === 'custom_time' || !remindType ? 'text' : 'custom';
}

export function resolveRemindTypeFromLegacy(params: {
  remindType?: RemindType | string | null;
  contentType?: PushContentType | string | null;
  scheduleMode?: string | null;
}): RemindType | null {
  if (
    params.remindType === 'custom_time' ||
    params.remindType === 'form_datetime' ||
    params.remindType === 'on_submit'
  ) {
    return params.remindType;
  }
  // meta 写了非法 remindType：不要静默当成 B
  if (typeof params.remindType === 'string' && params.remindType.trim() !== '') {
    return null;
  }
  if (params.contentType === 'text') return 'custom_time';
  if (params.scheduleMode === 'business') return 'form_datetime';
  // 旧自定义正文任务（无 remindType）按表单日期兼容
  if (params.contentType === 'custom') return 'form_datetime';
  return null;
}

export function remindTypeLabelOf(remindType: RemindType | null | undefined): string {
  if (!remindType) return '未知类型';
  return REMIND_TYPE_OPTIONS.find((item) => item.value === remindType)?.label ?? '未知类型';
}

export const IMAGE_POSITION_OPTIONS = [
  { label: '正文上方', value: 'above' as const },
  { label: '正文下方', value: 'below' as const },
];

export const TRIGGER_SOURCE_LABEL = '企业公告手动发布';

/** 企业端自定义时间：默认空，由用户填写；勿沿用平台维护类示例文案 */
export const PLAIN_TEXT_DEFAULT_CONTENT = '';

/** 自定义正文问候（与字段无关） */
export const CUSTOM_TEXT_FIXED_GREETING = '您好，';

/**
 * B/C 默认正文：紧凑一句。
 * - 系统/表单只作出处
 * - B：有事项需关注；提醒日期与其它字段均「字段名：{{field_id}}」
 * - C：有新提交；勾选字段均作「字段名：{{field_id}}」
 */
export const CUSTOM_TEXT_FIXED_HEADER =
  '您好，【{{系统名称}}】「{{表单名称}}」有事项需关注，请及时处理。';

export const CUSTOM_TEXT_FIXED_FOOTER = '请进入系统查看并处理。';

/** 旧版结尾句，插入字段时兼容已保存正文 */
export const CUSTOM_TEXT_FIXED_FOOTER_LEGACY = '请及时进入系统查看并处理。';

export const SYSTEM_LOCKED_VARIABLES = new Set(['系统名称', '表单名称']);

/** 业务场景文案「系统 / 表单」拆成两端名称 */
export function parseBusinessScenarioParts(label: string | undefined | null): {
  systemName: string;
  formName: string;
} {
  const raw = String(label || '').trim();
  if (!raw) return { systemName: '', formName: '' };
  const parts = raw
    .split(/\s*\/\s*/)
    .map((item) => item.trim())
    .filter(Boolean);
  return {
    systemName: parts[0] || '',
    formName: parts.slice(1).join(' / ') || '',
  };
}

/** 编辑器 chip：锁定变量有场景时显示具体名，存盘仍是 {{系统名称}}/{{表单名称}} */
export function resolveLockedVariableDisplayLabel(
  variableName: string,
  scenarioLabel: string | undefined | null,
): string {
  const name = variableName.trim();
  const { systemName, formName } = parseBusinessScenarioParts(scenarioLabel);
  if (name === '系统名称' && systemName) return systemName;
  if (name === '表单名称' && formName) return formName;
  return `{{${name}}}`;
}

/** 详情/预览：把正文里的系统/表单占位换成已选场景名 */
export function resolveScenarioPlaceholdersInContent(
  content: string,
  scenarioLabel: string | undefined | null,
): string {
  const text = String(content || '');
  if (!text) return text;
  const { systemName, formName } = parseBusinessScenarioParts(scenarioLabel);
  let next = text;
  if (systemName) {
    next = next.replaceAll('{{系统名称}}', systemName);
  }
  if (formName) {
    next = next.replaceAll('{{表单名称}}', formName);
  }
  return next;
}

export const GRADE_TO_LEVEL: Record<string, PushLevel> = {
  high: 'urgent',
  urgent: 'urgent',
  medium: 'important',
  important: 'important',
  normal: 'normal',
  low: 'normal',
};

export const SCHEDULE_MODE_OPTIONS = [
  { label: '按固定时间发送', value: 'fixed' },
  { label: '按业务时间发送', value: 'business' },
];

export const CLICK_ACTION_OPTIONS = [
  { label: '无跳转', value: '无跳转' },
  { label: '跳转', value: '跳转' },
];

export const CONFIRM_MECHANISM_OPTIONS = [
  { label: '不要求确认', value: '不要求确认' },
  { label: '要求确认已读', value: '要求确认已读' },
];
