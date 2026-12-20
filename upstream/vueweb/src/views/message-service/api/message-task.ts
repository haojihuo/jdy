import { computeNextRepeatSendTime } from '../shared/repeat-schedule';
import {
  formatNowForTaskCreatedAt,
  pickTaskCreatedAt,
  pickTaskOperator,
  resolveCurrentOperatorName,
} from '../shared/task-created-at';
import { resolveClickActionUrlForRequest } from '../shared/action-url-policy';
import { resolvePushLevel } from '../shared/push-level';
import {
  PLATFORM_SENDTYPE_META,
  parsePlatformEnterpriseNamesFromSendtype,
} from '../shared/platform-sendtype';
import { normalizeMessageChangeRecordList } from '../shared/message-change-record-list';
import {
  type CrontabResponse,
  crontabRequest,
  crontabRequestWithRetry,
  getCrontabBaseURL,
} from './crontab';

export { normalizeMessageChangeRecordList } from '../shared/message-change-record-list';

export {
  parsePlatformEnterpriseNamesFromSendtype,
  parsePlatformPushTargetCompanies,
} from '../shared/platform-sendtype';

export type PushLevel = 'normal' | 'important' | 'urgent';

// ---------------------------------------------------------------------------
// 后端 DTO（与 crontab 服务 TaskMessage 表一一对应）
// ---------------------------------------------------------------------------

export type MessageTaskTypes = 'push' | 'auto';

export type AutoMessageAutotype =
  | 'package_expiry'
  | 'package_grace'
  | 'enterprise_auth_result'
  | 'package_activated';

export interface TaskMessageDTO {
  id: string;
  title: string;
  types?: MessageTaskTypes | string;
  autotypes?: AutoMessageAutotype | string;
  triggercondition?: string;
  sendtype: string;
  sendgrade: string;
  sendcompany: string;
  sendcompanyids: string;
  sendman: string;
  sendmanids: string;
  contenttype: string;
  content: string;
  image: string;
  imageposition: string;
  repeat: string;
  repeatend: string;
  readend: string;
  confirm: string;
  confirmendids: string;
  status: string;
  sendstyle: string;
  sendurl: string;
  sendtime: string;
  sendmonth: string;
  sendday: string;
  sendhour: string;
  sendminute: string;
  /** 每周：cron 星期；缺省时回退读 sendday（历史前端曾误写星期到 sendday） */
  sendweek?: string;
  isdel: string;
}

/** addmessage 请求体（后端接受 camelCase，内部映射到 DTO 字段） */
export interface AddMessageRequest {
  title: string;
  types?: MessageTaskTypes;
  autotypes?: AutoMessageAutotype;
  triggercondition?: string;
  level?: string;
  enterpriseScope?: string;
  enterpriseIds?: string;
  receiveTargets?: string;
  /**
   * @deprecated 平台任务由 crontab 按企业范围和接收规则展开；创建请求不再提交此字段。
   */
  sendmanids?: string;
  contentType?: string;
  content?: string;
  imageUr1?: string;
  imagePosition?: string;
  repeatCycle?: string;
  confirmMechanism?: string;
  /** 远端 OpenAPI 为 array；须传数组，后端不读 sendstyle */
  pushMethods?: string | string[];
  clickAetionWrl?: string;
  sendtime?: string;
  sendmonth?: string;
  sendday?: string;
  sendhour?: string;
  sendminute?: string;
  sendweek?: string;
  repeatend?: string;
  /**
   * 平台指定企业时写入公司名快照（详情跨环境也能显示），
   * 形如：`平台公告::__meta={encodeURIComponent(JSON)}`
   */
  sendtype?: string;
}

export type PlatformPushEnterpriseSnap = { id: string; name: string };

/** 创建时把勾选公司名写入 sendtype，详情优先读这份快照 */
export function buildPlatformSendtype(params: {
  enterpriseScope: string;
  enterprises: PlatformPushEnterpriseSnap[];
}): string {
  const enterprises =
    params.enterpriseScope === 'specified'
      ? params.enterprises
          .map((item) => ({
            id: String(item.id || '').trim(),
            name: String(item.name || '').trim(),
          }))
          .filter((item) => item.id && item.name)
      : [];
  const operator = resolveCurrentOperatorName();
  const meta = {
    version: 1,
    kind: 'platform_push',
    createdAt: formatNowForTaskCreatedAt(),
    ...(operator ? { operator } : {}),
    enterprises,
  };
  return `平台公告${PLATFORM_SENDTYPE_META}${encodeURIComponent(JSON.stringify(meta))}`;
}

export interface MessageChangeRecordDTO {
  recordid: string;
  taskmessage_id: string;
  admins: string;
  adminid: string;
  content: string;
  timer: string;
  status: string;
  isdel?: string;
}

export interface AddMessageChangeRecordRequest {
  id: string;
  admins: string;
  adminid: string;
  content: string;
  status?: string;
}

/**
 * updatestatus 请求体。
 * 远端只认「启用」「停用」；传「已启用/已停用」会被当成非法值并强制改回「停用」。
 */
export interface UpdateStatusRequest {
  id: string;
  status: '启用' | '停用';
}

// ---------------------------------------------------------------------------
// 前端页面模型（PushTaskListItem 沿用页面已有接口，不修改 detail-dialog.vue）
// ---------------------------------------------------------------------------

export type PushTaskStatus = 'sent' | 'sending' | 'pending' | 'disabled' | 'unknown';

export interface PushTaskListItem {
  id: string;
  title: string;
  taskNo: string;
  enterprise: string;
  enterpriseIds?: string;
  /** 指定企业任务创建时保存的真实企业名；不包含列表接收范围和企业数量。 */
  enterpriseNamesSnapshot?: string;
  receiveRoles: string[];
  repeatCycle: string;
  repeatSendTime?: string;
  repeatWeekday?: number;
  repeatMonthDay?: number;
  repeatEndDate?: string;
  repeatEndWeek?: string;
  repeatEndMonth?: string;
  fixedSendTime?: string;
  imageUrl?: string;
  imagePosition?: string;
  clickAction?: string;
  clickActionUrl?: string;
  pushMethods?: string[];
  confirmMechanism: string;
  triggerSource?: string;
  level: PushLevel;
  readCount: number;
  unreadCount: number;
  taskStatus: PushTaskStatus;
  subStatus?: 'pending_confirm' | 'recurring' | 'next_cancelled';
  nextSendTime?: string;
  sentBatchCount?: number;
  sendTime: string;
  /** 创建时间（展示/排序；无则空，排序回退任务 id） */
  createdAt?: string;
  /** 创建人/操作人（详情展示；来自 sendtype 快照） */
  operator?: string;
  messageContent: string;
  sendResult: string;
  /** 发送记录条数（列表补齐后用于区分已发送/已过期） */
  sendRecordCount?: number;
  /** 发送记录查询失败 */
  sendEvidenceError?: boolean;
}

// ---------------------------------------------------------------------------
// DTO → 页面模型 转换
// ---------------------------------------------------------------------------

const SENDMAN_TO_ROLES: Record<string, string[]> = {
  super_admin_only: ['仅超级管理员'],
  super_admin_and_admin: ['超级管理员 + 管理员'],
  all_staff: ['企业全员'],
};

export function resolveImageUrl(rawPath: string): string {
  if (!rawPath) return '';
  if (rawPath.startsWith('http')) return rawPath;
  const base = getCrontabBaseURL().replace(/\/web\/?$/, '');
  const normalized = rawPath.replace(/^\.\.\//, '/');
  return `${base}${normalized.startsWith('/') ? '' : '/'}${normalized}`;
}

function dtoStatusToTaskStatus(status: string): PushTaskStatus {
  const s = (status || '').trim();
  // 远端库值是「启用 / 停用」（也可能偶发带「已」前缀）
  if (s === '停用' || s === '已停用' || s.includes('停用')) return 'disabled';
  if (s === '启用' || s === '已启用' || (s.includes('启用') && !s.includes('停用'))) {
    return 'pending';
  }
  if (s.includes('发送中')) return 'sending';
  if (s.includes('已发送') || s.includes('完成')) return 'sent';
  return 'unknown';
}

function buildEnterpriseDisplay(dto: TaskMessageDTO): string {
  if (dto.sendcompany === 'all' || !dto.sendcompanyids) return '全部企业';
  const namesFromSnap = parsePlatformEnterpriseNamesFromSendtype(dto.sendtype, dto.sendcompanyids);
  if (namesFromSnap) return namesFromSnap;
  const count = dto.sendcompanyids.split(',').filter(Boolean).length;
  return `指定企业（${count} 家）`;
}

function countIds(idsStr: string): number {
  if (!idsStr) return 0;
  return idsStr.split(',').filter(Boolean).length;
}

function mapImagePosition(raw: string): string {
  if (raw === 'top') return 'above';
  if (raw === 'bottom') return 'below';
  return raw || '';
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
  const fields = buildRepeatFields(repeat, dto);
  return computeNextRepeatSendTime(fields) ?? undefined;
}

function deriveSubStatus(
  dto: TaskMessageDTO,
  taskStatus: PushTaskStatus,
): PushTaskListItem['subStatus'] {
  const repeat = dto.repeat || '不重复';
  if (taskStatus === 'sent' && repeat !== '不重复') return 'recurring';
  return undefined;
}

/** 后端 TaskMessageDTO → 前端 PushTaskListItem */
export function taskMessageToListItem(dto: TaskMessageDTO): PushTaskListItem {
  const readCount = countIds(dto.readend);
  const confirmCount = countIds(dto.confirmendids);
  const repeat = dto.repeat || '不重复';
  const taskStatus = dtoStatusToTaskStatus(dto.status);

  return {
    id: dto.id,
    title: dto.title || '',
    taskNo: `TASK-${dto.id}`,
    enterprise: buildEnterpriseDisplay(dto),
    enterpriseIds: dto.sendcompany !== 'all' ? dto.sendcompanyids : undefined,
    enterpriseNamesSnapshot:
      dto.sendcompany !== 'all'
        ? parsePlatformEnterpriseNamesFromSendtype(dto.sendtype, dto.sendcompanyids)
        : undefined,
    receiveRoles: SENDMAN_TO_ROLES[dto.sendman] ?? [dto.sendman || '未知'],
    ...buildRepeatFields(repeat, dto),
    imageUrl: resolveImageUrl(dto.image || ''),
    imagePosition: mapImagePosition(dto.imageposition),
    clickAction: dto.sendurl ? '跳转' : '无跳转',
    clickActionUrl: dto.sendurl || '',
    pushMethods: dto.sendstyle ? dto.sendstyle.split(',').filter(Boolean) : ['站内信'],
    confirmMechanism: dto.confirm || '不要求确认',
    level: resolvePushLevel(dto.sendgrade, (dto as TaskMessageDTO & { level?: string }).level),
    readCount,
    unreadCount: 0,
    taskStatus,
    subStatus: deriveSubStatus(dto, taskStatus),
    nextSendTime: deriveNextSendTime(dto, repeat),
    sendTime: dto.sendtime || '',
    createdAt: pickTaskCreatedAt(dto as TaskMessageDTO & Record<string, unknown>),
    operator: pickTaskOperator(dto as TaskMessageDTO & Record<string, unknown>) || undefined,
    messageContent: dto.content || '',
    sendResult: confirmCount > 0 ? `已确认 ${confirmCount} 人` : '',
  };
}

// ---------------------------------------------------------------------------
// 页面表单 → 后端请求体 转换
// ---------------------------------------------------------------------------

export interface PageFormToAddOptions {
  title: string;
  level: PushLevel;
  enterpriseScope: string;
  enterpriseIds: string[];
  /** 指定企业时的公司名（与 enterpriseIds 对应，写入 sendtype 快照） */
  enterpriseNames?: string[];
  receiveTargets: string;
  contentType: string;
  content: string;
  imageUrl: string;
  imagePosition: string;
  repeatCycle: string;
  confirmMechanism: string;
  pushMethods: string[];
  clickAction: string;
  clickActionUrl: string;
}

/** 写入 addmessage.level：与收件箱 level 枚举对齐（urgent/important/normal） */
const LEVEL_TO_GRADE: Record<PushLevel, string> = {
  urgent: 'urgent',
  important: 'important',
  normal: 'normal',
};

/** 前端表单 → addmessage 请求体 */
export function pageFormToAddRequest(form: PageFormToAddOptions): AddMessageRequest {
  const enterprises = form.enterpriseIds.map((id, index) => ({
    id,
    name: String(form.enterpriseNames?.[index] || '').trim(),
  }));
  return {
    title: form.title,
    /** 推送清单显式声明，避免依赖服务端默认值变更 */
    types: 'push',
    level: LEVEL_TO_GRADE[form.level] ?? 'normal',
    enterpriseScope: form.enterpriseScope,
    enterpriseIds: form.enterpriseIds.join(','),
    receiveTargets: form.receiveTargets,
    contentType: form.contentType,
    content: form.content,
    imageUr1: form.imageUrl,
    imagePosition: form.imagePosition === 'above' ? 'top' : 'bottom',
    repeatCycle: form.repeatCycle,
    confirmMechanism: form.confirmMechanism,
    pushMethods: [...form.pushMethods],
    clickAetionWrl: resolveClickActionUrlForRequest(form.clickAction, form.clickActionUrl),
    sendtype: buildPlatformSendtype({
      enterpriseScope: form.enterpriseScope,
      enterprises,
    }),
  };
}

// ---------------------------------------------------------------------------
// API 请求函数
// ---------------------------------------------------------------------------

/** 消息任务列表（返回 TaskMessageDTO 数组）；`types=push` 推送清单 / `types=auto` 自动消息 */
export function fetchMessageTaskList(types: MessageTaskTypes = 'push') {
  return crontabRequestWithRetry<TaskMessageDTO[]>(
    {
      url: `${getCrontabBaseURL()}/Api.messagelist`,
      method: 'post',
      data: { types },
      headers: { 'Content-Type': 'application/json' },
    },
    { retries: 1, delayMs: 800 },
  );
}

/** 新增消息任务 */
export function addMessageTask(data: AddMessageRequest) {
  return crontabRequest<string>({
    url: `${getCrontabBaseURL()}/Api.addmessage`,
    method: 'post',
    data,
    headers: { 'Content-Type': 'application/json' },
  });
}

/** 查询消息任务详情 */
export function fetchMessageTaskDetail(id: string) {
  return crontabRequest<TaskMessageDTO>({
    url: `${getCrontabBaseURL()}/Api.messagedetail`,
    method: 'post',
    data: { id },
    headers: { 'Content-Type': 'application/json' },
  });
}

/** 删除消息任务（软删除） */
export function deleteMessageTask(data: { id: string }) {
  return crontabRequest<string>({
    url: `${getCrontabBaseURL()}/Api.delmessage`,
    method: 'post',
    data,
    headers: { 'Content-Type': 'application/json' },
  });
}

/** 启用/停用消息任务 */
export function updateMessageTaskStatus(data: UpdateStatusRequest) {
  return crontabRequest<string>({
    url: `${getCrontabBaseURL()}/Api.updatestatus`,
    method: 'post',
    data,
    headers: { 'Content-Type': 'application/json' },
  });
}

/**
 * 按各客户当前 expires_at 重建已启用的 package_expiry 排期（timingtask + cron）。
 * 请求体可空；须 Bearer。成功形如 `{ ok:true, tasks:1, jobs:6 }`。
 * 主调用方：平台网关 extend-period / change-plan；前端在改触发节点并启用后也可补调。
 * @see https://crontab.jdyclouds.com/apidoc.html#/%E5%B9%B3%E5%8F%B0%E7%AB%AF-%E4%BB%BB%E5%8A%A1%E8%B0%83%E5%BA%A6/rebuildPackageExpiry
 */
export function rebuildPackageExpiry() {
  return crontabRequest<{ ok?: boolean; tasks?: number; jobs?: number; error?: string }>({
    url: `${getCrontabBaseURL()}/Api.rebuildpackageexpiry`,
    method: 'post',
    data: {},
    headers: { 'Content-Type': 'application/json' },
  });
}

/** 按任务 ID 查看变更记录（自动规则会跨版本合并） */
export async function fetchMessageChangeRecordList(
  id: string,
): Promise<CrontabResponse<MessageChangeRecordDTO[]>> {
  const res = await crontabRequest<unknown>({
    url: `${getCrontabBaseURL()}/Api.messagechangerecordlist`,
    method: 'post',
    data: { id },
    headers: { 'Content-Type': 'application/json' },
  });
  if (res.error) return { data: null, error: res.error };
  return {
    data: normalizeMessageChangeRecordList(res.data) as MessageChangeRecordDTO[],
    error: null,
  };
}

/** 新增变更记录 */
export function addMessageChangeRecord(data: AddMessageChangeRecordRequest) {
  return crontabRequest<string>({
    url: `${getCrontabBaseURL()}/Api.addmessagechangerecord`,
    method: 'post',
    data,
    headers: { 'Content-Type': 'application/json' },
  });
}
