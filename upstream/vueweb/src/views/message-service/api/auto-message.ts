/**
 * 平台自动消息（types=auto）
 *
 * - package_expiry / package_grace：平台端接 crontab（启用时 updatestatus 重建 timingtask + cron）
 * - Api.rebuildpackageexpiry 留给网关续费/改套餐后调用；前端保存勿同步等待（会扫全客户）
 */

import {
  extractCrontabCreatedId,
  getCrontabMutationFailureMessage,
  isCrontabMutationSuccess,
} from './crontab';
import {
  type AddMessageRequest,
  type AutoMessageAutotype,
  type TaskMessageDTO,
  addMessageChangeRecord,
  addMessageTask,
  deleteMessageTask,
  fetchMessageChangeRecordList,
  fetchMessageTaskList,
  normalizeMessageChangeRecordList,
  rebuildPackageExpiry,
  updateMessageTaskStatus,
} from './message-task';

export type WireableAutoAutotype = 'package_expiry' | 'package_grace';

export type AutoRuleAutotype = WireableAutoAutotype;

export interface AutoRuleField {
  key: string;
  label: string;
  value: string;
  options: string[];
  controlType?: 'select' | 'time' | 'readonly';
}

export interface AutoTriggerRuleModel {
  /** 本地稳定键 */
  id: AutoRuleAutotype;
  remoteId: string | null;
  title: string;
  description: string;
  enabled: boolean;
  fields: AutoRuleField[];
  templateContent: string;
  autotypes: AutoRuleAutotype;
  /** 远端正文仍含旧占位/24h 文案，需保存后 cron 才会用新正文 */
  remoteContentStale?: boolean;
}

const RECEIVE_LABEL_TO_API: Record<string, string> = {
  '超级管理员 + 管理员': 'super_admin_and_admin',
  仅超级管理员: 'super_admin_only',
};

const RECEIVE_API_TO_LABEL: Record<string, string> = {
  super_admin_and_admin: '超级管理员 + 管理员',
  super_admin_only: '仅超级管理员',
  all_staff: '企业全员',
};

const GRACE_FREQ_TO_REPEAT: Record<string, string> = {
  每天提醒: '每天',
  '每 2 天提醒': '每2天',
  '每 3 天提醒': '每3天',
  '仅宽限期最后 1 天提醒': '不重复',
};

const REPEAT_TO_GRACE_FREQ: Record<string, string> = {
  每天: '每天提醒',
  每2天: '每 2 天提醒',
  每3天: '每 3 天提醒',
  不重复: '仅宽限期最后 1 天提醒',
};

function defaultExpiryFields(): AutoRuleField[] {
  return [
    {
      key: 'triggerNode',
      label: '触发节点',
      // 多数试用/免费套餐仅 15 天，「到期前 30 天」对短周期套餐不会触发；默认改 15/7/1，仍保留 30/7/1 可选
      value: '到期前 15 / 7 / 1 天',
      options: ['到期前 15 / 7 / 1 天', '到期前 30 / 7 / 1 天', '仅到期前 7 / 1 天'],
    },
    {
      key: 'receiveTargets',
      label: '接收对象',
      value: '仅超级管理员',
      options: ['仅超级管理员', '超级管理员 + 管理员'],
    },
    {
      key: 'pushChannels',
      label: '推送渠道',
      value: '站内信',
      options: ['站内信'],
    },
    {
      key: 'clickAction',
      label: '点击后打开',
      value: '无跳转',
      options: [],
      controlType: 'readonly',
    },
  ];
}

function defaultGraceFields(): AutoRuleField[] {
  return [
    {
      key: 'triggerCondition',
      label: '触发条件',
      value: '到期后仍处于宽限期内',
      options: [],
      controlType: 'readonly',
    },
    {
      key: 'graceDays',
      label: '宽限天数',
      value: '按套餐配置读取',
      options: [],
      controlType: 'readonly',
    },
    {
      key: 'graceFrequency',
      label: '宽限频率',
      value: '每天提醒',
      options: ['每天提醒', '每 2 天提醒', '每 3 天提醒', '仅宽限期最后 1 天提醒'],
    },
    {
      key: 'reminderTime',
      label: '固定提醒时间',
      value: '09:00',
      options: [],
      controlType: 'time',
    },
    {
      key: 'receiveTargets',
      label: '接收对象',
      value: '仅超级管理员',
      options: ['仅超级管理员', '超级管理员 + 管理员'],
    },
    {
      key: 'pushChannels',
      label: '推送渠道',
      value: '站内信',
      options: ['站内信'],
    },
  ];
}

/** 平台自动消息规则模板 */
export const AUTO_RULE_TEMPLATES: AutoTriggerRuleModel[] = [
  {
    id: 'package_expiry',
    remoteId: null,
    title: '套餐到期提醒',
    description: '按企业套餐到期日提前提醒（到点发站内信，保存配置不会立刻推送）。',
    enabled: false,
    fields: defaultExpiryFields(),
    templateContent: '【津点云平台】\n您的企业套餐即将到期，请及时处理续费。',
    autotypes: 'package_expiry',
  },
  {
    id: 'package_grace',
    remoteId: null,
    title: '套餐宽限提醒',
    description: '进入宽限期后按设定频率提醒（到点发，保存配置不会立刻推送）。',
    enabled: false,
    fields: defaultGraceFields(),
    templateContent: '【津点云平台】\n您的企业套餐已进入宽限期，请及时完成续费或充值。',
    autotypes: 'package_grace',
  },
];

function fieldValue(fields: AutoRuleField[], key: string, fallback = ''): string {
  return fields.find((f) => f.key === key)?.value ?? fallback;
}

function setFieldValue(fields: AutoRuleField[], key: string, value: string) {
  const target = fields.find((f) => f.key === key);
  if (target) target.value = value;
}

function isEnabledStatus(status: string): boolean {
  const s = (status || '').trim();
  return s === '启用' || s === '已启用' || (s.includes('启用') && !s.includes('停用'));
}

/** 自动消息正文：清洗历史花括号占位与未实现的「24小时再提醒」等表述 */
export function normalizeAutoTemplateContent(content: string): string {
  let raw = String(content || '');
  if (!raw.trim()) return raw;
  raw = raw
    .replace(/\{\{\s*platformName\s*\}\}/gi, '津点云平台')
    .replace(/\{\{\s*enterpriseName\s*\}\}/gi, '您的企业')
    .replace(/企业：您的企业\n?/g, '')
    // 产品未接「未确认再提醒」能力，历史文案一律去掉，避免误导
    .replace(/[^\S\n]*未确认处理[：:][^\n]*/g, '')
    .replace(/[^\S\n]*24\s*小时未确认[^\n]*/gi, '')
    .replace(/\n{3,}/g, '\n\n')
    .trim();
  return raw;
}

function pad2(n: string | number): string {
  return String(n ?? '0').padStart(2, '0');
}

function parseReminderTime(dto: TaskMessageDTO): string {
  return `${pad2(dto.sendhour || '9')}:${pad2(dto.sendminute || '0')}`;
}

function parseGraceFrequency(dto: TaskMessageDTO): string {
  const fromRepeat = REPEAT_TO_GRACE_FREQ[dto.repeat || ''];
  if (fromRepeat) return fromRepeat;
  const raw = (dto.triggercondition || '').trim();
  if (raw.includes('每 2 天') || raw.includes('每2天')) return '每 2 天提醒';
  if (raw.includes('每 3 天') || raw.includes('每3天')) return '每 3 天提醒';
  if (raw.includes('最后')) return '仅宽限期最后 1 天提醒';
  return '每天提醒';
}

function applyWiredDto(rule: AutoTriggerRuleModel, dto: TaskMessageDTO) {
  rule.remoteId = String(dto.id);
  rule.enabled = isEnabledStatus(dto.status);
  const rawContent = String(dto.content || rule.templateContent || '');
  const normalized = normalizeAutoTemplateContent(rawContent);
  // 远端历史正文若带花括号占位，回显前收成固定文案；与远端不一致则提示需再保存
  rule.templateContent = normalized;
  rule.remoteContentStale = Boolean(rawContent.trim()) && normalized !== rawContent.trim();
  if (dto.title) rule.title = dto.title;

  if (rule.autotypes === 'package_expiry') {
    if (dto.triggercondition) setFieldValue(rule.fields, 'triggerNode', dto.triggercondition);
    setFieldValue(
      rule.fields,
      'receiveTargets',
      RECEIVE_API_TO_LABEL[dto.sendman] ?? '仅超级管理员',
    );
    const channel = (dto.sendstyle || '站内信').split(',')[0] || '站内信';
    setFieldValue(rule.fields, 'pushChannels', channel);
    return;
  }

  if (rule.autotypes === 'package_grace') {
    setFieldValue(rule.fields, 'graceFrequency', parseGraceFrequency(dto));
    setFieldValue(rule.fields, 'reminderTime', parseReminderTime(dto));
    setFieldValue(
      rule.fields,
      'receiveTargets',
      RECEIVE_API_TO_LABEL[dto.sendman] ?? '仅超级管理员',
    );
    const channel = (dto.sendstyle || '站内信').split(',')[0] || '站内信';
    setFieldValue(rule.fields, 'pushChannels', channel);
  }
}

/** 是否有规则远端正文仍是旧占位（需保存才更新 cron 发出的文案） */
export function hasStaleAutoRemoteContent(rules: AutoTriggerRuleModel[]): boolean {
  return rules.some((rule) => Boolean(rule.remoteContentStale && rule.remoteId));
}

/** 远端自动任务合并进模板 */
export function mergeAutoRulesFromRemote(list: TaskMessageDTO[]): AutoTriggerRuleModel[] {
  const byType = new Map<string, TaskMessageDTO>();
  for (const item of list || []) {
    const key = String(item.autotypes || '').trim();
    if (key === 'package_expiry' || key === 'package_grace') {
      const current = byType.get(key);
      if (!current || Number(item.id) > Number(current.id)) byType.set(key, item);
    }
  }

  return AUTO_RULE_TEMPLATES.map((tpl) => {
    const rule: AutoTriggerRuleModel = {
      ...structuredClone(tpl),
      fields: structuredClone(tpl.fields),
    };
    const dto = byType.get(rule.autotypes);
    if (dto) applyWiredDto(rule, dto);
    return rule;
  });
}

export function buildAutoAddRequest(rule: AutoTriggerRuleModel): AddMessageRequest {
  const base: AddMessageRequest = {
    title: rule.title,
    types: 'auto',
    autotypes: rule.autotypes,
    // 与收件箱枚举对齐；勿再写 medium（会被落成 important，且与「紧急」高档混淆）
    level: 'important',
    enterpriseScope: 'all',
    contentType: 'text',
    content: normalizeAutoTemplateContent(rule.templateContent),
    imageUr1: '',
    imagePosition: 'top',
    confirmMechanism: '不要求确认',
    pushMethods: ['站内信'],
    sendmonth: '*',
    sendday: '*',
    sendhour: '9',
    sendminute: '0',
    repeatCycle: '每天',
    repeatend: '',
  };

  if (rule.autotypes === 'package_expiry') {
    const receiveLabel = fieldValue(rule.fields, 'receiveTargets', '仅超级管理员');
    const channel = fieldValue(rule.fields, 'pushChannels', '站内信');
    return {
      ...base,
      triggercondition: fieldValue(rule.fields, 'triggerNode', '到期前 15 / 7 / 1 天'),
      receiveTargets: RECEIVE_LABEL_TO_API[receiveLabel] ?? 'super_admin_only',
      pushMethods: [channel],
      clickAetionWrl: '',
    };
  }

  const freq = fieldValue(rule.fields, 'graceFrequency', '每天提醒');
  const time = fieldValue(rule.fields, 'reminderTime', '09:00');
  const [hh = '09', mm = '00'] = time.split(':');
  const receiveLabel = fieldValue(rule.fields, 'receiveTargets', '仅超级管理员');
  const channel = fieldValue(rule.fields, 'pushChannels', '站内信');
  return {
    ...base,
    triggercondition: `到期后仍处于宽限期内|${freq}`,
    receiveTargets: RECEIVE_LABEL_TO_API[receiveLabel] ?? 'super_admin_only',
    pushMethods: [channel],
    repeatCycle: GRACE_FREQ_TO_REPEAT[freq] ?? '每天',
    sendhour: String(Number(hh) || 9),
    sendminute: String(Number(mm) || 0),
    clickAetionWrl: '',
  };
}

export function fetchAutoMessageTaskList() {
  return fetchMessageTaskList('auto');
}

async function resolveCreatedId(
  addData: unknown,
  autotypes: AutoMessageAutotype,
  excludeRemoteId?: string | null,
): Promise<string | null> {
  const newId = extractCrontabCreatedId(addData);
  if (newId) return newId;

  const listRes = await fetchAutoMessageTaskList();
  if (listRes.error || !Array.isArray(listRes.data)) return null;

  const hits = listRes.data.filter((item) => String(item.autotypes) === autotypes);
  const candidates = excludeRemoteId
    ? hits.filter((item) => String(item.id) !== String(excludeRemoteId))
    : hits;

  if (!candidates.length) return null;
  if (candidates.length === 1 && candidates[0]?.id) return String(candidates[0].id);

  // 多条时取 id 最大的一条（通常为新建），仍排除旧 id
  const newest = candidates.reduce((a, b) => (Number(a.id) >= Number(b.id) ? a : b));
  return newest?.id ? String(newest.id) : null;
}

/**
 * 保存自动规则：远端无独立 update。
 * 先新建再删旧，避免「旧已删、新失败」导致规则空窗（审查 P1-AUTO-01）。
 *
 * 启用（updatestatus）会按 expires_at 重建全量企业排期，可能数十秒。
 * 因此「创建成功」后立即返回 remoteId，把启用/删旧放到 postSave 后台跑，避免保存按钮转圈半天。
 */
export async function saveAutoMessageRule(rule: AutoTriggerRuleModel): Promise<{
  remoteId: string | null;
  error: Error | null;
  /** 启用 + 删旧；保存按钮勿 await，后台执行即可 */
  postSave?: () => Promise<Error | null>;
  /** 是否需要后台启用（用于文案提示） */
  needsEnableSync?: boolean;
}> {
  const wasEnabled = rule.enabled;
  const requestBody = buildAutoAddRequest(rule);
  const previousId = rule.remoteId;

  const addRes = await addMessageTask(requestBody);
  if (addRes.error) return { remoteId: previousId, error: addRes.error };
  if (!isCrontabMutationSuccess(addRes.data)) {
    return {
      remoteId: previousId,
      error: new Error(getCrontabMutationFailureMessage(addRes.data, '保存自动规则失败')),
    };
  }

  const newId = await resolveCreatedId(addRes.data, rule.autotypes, previousId);
  if (!newId) {
    return {
      remoteId: previousId,
      error: new Error('创建成功但未返回任务 id，旧规则未改动，请刷新列表后重试'),
    };
  }

  // 不在此同步调 rebuildpackageexpiry / 也不阻塞等待 updatestatus(启用)
  const postSave = async (): Promise<Error | null> => {
    if (wasEnabled) {
      const statusRes = await updateMessageTaskStatus({ id: newId, status: '启用' });
      if (statusRes.error) {
        return new Error(
          `配置已保存（id=${newId}），但启用排期失败：${statusRes.error.message}。旧规则可能仍在，请手动处理`,
        );
      }
      if (!isCrontabMutationSuccess(statusRes.data)) {
        return new Error(
          getCrontabMutationFailureMessage(
            statusRes.data,
            `配置已保存（id=${newId}），但启用排期失败。旧规则可能仍在，请手动处理`,
          ),
        );
      }
    }

    if (previousId && previousId !== newId) {
      const delRes = await deleteMessageTask({ id: previousId });
      if (delRes.error || !isCrontabMutationSuccess(delRes.data)) {
        return new Error('配置已保存，但旧规则删除失败，请到推送清单手动删除重复的旧自动规则');
      }
    }
    return null;
  };

  return {
    remoteId: newId,
    error: null,
    postSave,
    needsEnableSync: wasEnabled,
  };
}

/** 启停：若尚无远端任务则先创建再启停 */
export async function toggleAutoMessageRule(
  rule: AutoTriggerRuleModel,
  enable: boolean,
): Promise<{ remoteId: string | null; error: Error | null }> {
  let remoteId = rule.remoteId;

  if (!remoteId) {
    const addRes = await addMessageTask(buildAutoAddRequest({ ...rule, enabled: false }));
    if (addRes.error) return { remoteId: null, error: addRes.error };
    if (!isCrontabMutationSuccess(addRes.data)) {
      return {
        remoteId: null,
        error: new Error(getCrontabMutationFailureMessage(addRes.data, '创建自动规则失败')),
      };
    }
    remoteId = await resolveCreatedId(addRes.data, rule.autotypes);
    if (!remoteId) return { remoteId: null, error: new Error('创建成功但未返回任务 id') };
  }

  const statusRes = await updateMessageTaskStatus({
    id: remoteId,
    status: enable ? '启用' : '停用',
  });
  if (statusRes.error) return { remoteId, error: statusRes.error };
  if (!isCrontabMutationSuccess(statusRes.data)) {
    return {
      remoteId,
      error: new Error(
        getCrontabMutationFailureMessage(statusRes.data, enable ? '启用失败' : '停用失败'),
      ),
    };
  }

  // 启用时 updatestatus 已重建 package_expiry 排期；勿再同步 rebuildpackageexpiry（会扫全客户卡死 UI）

  return { remoteId, error: null };
}

export {
  addMessageChangeRecord,
  fetchMessageChangeRecordList,
  normalizeMessageChangeRecordList,
  rebuildPackageExpiry,
};
export type { AutoMessageAutotype, TaskMessageDTO };
