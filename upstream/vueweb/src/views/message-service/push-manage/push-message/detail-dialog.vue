<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { useResizeObserver } from '@vueuse/core';
import { ElMessage } from 'element-plus';
import { ArrowLeft } from '@element-plus/icons-vue';
import { fetchPlatformCustomerAccounts } from '@/service/api/platform-customers';
import StandardDialog from '@/components/common/standard-dialog.vue';
import {
  formatUnresolvedEnterpriseIds,
  lookupDisplayName,
  peekPlatformCompanyNamesCsv,
  resolvePlatformCompanyNameMap,
  resolvePlatformCompanyNamesCsv,
} from '../../shared/resolve-send-record-display-names';
import {
  type SpecifiedCompanyRoster,
  buildSpecifiedCompanyRoster,
  pickPlatformRecordCompanyName,
  pickPlatformRecordRecipientName,
  pickPlatformRecordTargetCompanyIds,
} from '../../shared/platform-send-record-identity';
import {
  type RepeatRuleFields,
  formatRepeatEndTimeSummary,
  formatRepeatSendTimeSummary,
  isRepeatCycleActive,
} from '../../shared/repeat-rule';
import { computeNextRepeatSendTime } from '../../shared/repeat-schedule';
import {
  platformRecipientDedupeKey,
  summarizeBatchReadStats,
} from '../../shared/batch-recipient-stats';
import {
  type PlatformSendRecordSummary,
  flattenPlatformGroupedUsers,
  formatPlatformCompanyRole,
  formatPlatformDeliveryCount,
} from '../../shared/platform-grouped-send-record';
import {
  type PlatformBatchCompanyIdentity,
  type PlatformBatchEnterpriseRow,
  enterpriseRowNeedsExpand,
  filterPlatformBatchRecipients,
  formatEnterpriseAccountScope,
  formatEnterpriseReadSummary,
  formatEnterpriseRoleScope,
  groupPlatformBatchRecipientsByEnterprise,
} from '../../shared/platform-batch-recipient-rows';
import {
  defaultPlatformPersonKey,
  mapSendRecordsToBuiltBatches,
} from '../../shared/send-record-batches';
import SendTimePastHint from '../../shared/send-time-past-hint.vue';
import { resolveOneShotStatusDisplay } from '../../shared/one-shot-status';
import { getImmediateSendEvidence } from '../../shared/immediate-send-evidence';
import { isSendTimeInPast } from '../../shared/send-time';
import {
  type SendRecordItem,
  type TaskMessageDTO,
  fetchMessageTaskDetail,
  fetchPlatformGroupedSendRecordDetailByTask,
  isSendRecordFlagOn,
  parsePlatformEnterpriseNamesFromSendtype,
  pickSendRecordId,
  pickSendRecordResult,
  taskMessageToListItem,
} from '../../api';
import {
  buildPlatformSendSummary,
  pickSendRecordProcessedTime,
} from '../../shared/send-record-row-display';
import TipCircle from '../../shared/tip-circle.vue';
import { resolveNeedConfirmFromFields } from '../../shared/need-confirm';
import { resolveSendRecordConfirmStatus } from '../../shared/send-record-confirm-status';
import { loadTaskSendRecords } from '../../shared/load-task-send-records';
import type { PushLevel } from './add-dialog.vue';

defineOptions({ name: 'PushMessageDetailDialog' });

export type PushTaskStatus = 'sent' | 'sending' | 'pending' | 'disabled' | 'unknown';

export interface PushTaskListItem {
  id: string;
  title: string;
  taskNo: string;
  enterprise: string;
  enterpriseIds?: string;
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
  sendRecordCount?: number;
  sendEvidenceError?: boolean;
  sendTime: string;
  /** 创建时间（展示/排序；无则空，排序回退任务 id） */
  createdAt?: string;
  /** 创建人/操作人（详情展示） */
  operator?: string;
  messageContent: string;
  sendResult: string;
}

export type PushBatchRecipientReadStatus = 'read' | 'unread' | 'pending' | 'failed' | 'skipped';
export type PushBatchRecipientConfirmStatus = 'confirmed' | 'unconfirmed' | 'none';

export interface PushBatchRecipientItem {
  id: string;
  enterprise: string;
  /** 发送记录明确标注的目标企业，可能是一人命中多家。 */
  targetCompanyIds?: string[];
  targetCompanyNames?: Record<string, string>;
  /** 同一账号在各企业的身份，不等同于本条投递的目标企业。 */
  associatedCompanies?: PlatformBatchCompanyIdentity[];
  /** 后端账号显示名，不保证是真实姓名。 */
  accountName: string;
  /** 接收对象：优先人员姓名；可附带角色；禁止裸露数字 id */
  receiveRole: string;
  /** 平台 user_id，批次去重与账号核对使用。 */
  adminId?: string;
  /** 平台端发送摘要：仅正文，不含业务场景 */
  sendSummary: string;
  readStatus: PushBatchRecipientReadStatus;
  confirmStatus: PushBatchRecipientConfirmStatus;
  remark: string;
  processedAt: string;
}

export interface PushTaskBatchItem {
  id: string;
  index: number;
  sendTime: string;
  targetScope: string;
  status: 'sent' | 'sending' | 'pending';
  statusDesc: string;
  recipients: PushBatchRecipientItem[];
}

export interface PushTaskNextBatch {
  expectedTime: string;
  targetScope: string;
  status: 'pending' | 'missed' | 'cancelled';
  statusDesc: string;
}

export interface PushTaskDetailItem {
  id: string;
  title: string;
  taskNo: string;
  enterprise: string;
  enterpriseIds?: string;
  receiveRoles: string[];
  triggerSource: string;
  level: PushLevel;
  readCount: number;
  unreadCount: number;
  taskStatus: PushTaskStatus;
  sendTime: string;
  messageContent: string;
  pushScene: string;
  receiveScope: string;
  receiveTarget: string;
  contentType: string;
  clickAction: string;
  clickActionUrl: string;
  pushMethods: string[];
  confirmMechanism: string;
  imageUrl: string;
  imagePosition: string;
  fixedSendTime: string;
  repeatCycle: string;
  repeatSendTime: string;
  repeatWeekday: number;
  repeatMonthDay: number;
  repeatEndDate: string;
  repeatEndWeek: string;
  repeatEndMonth: string;
  sentBatches: PushTaskBatchItem[];
  nextBatch: PushTaskNextBatch | null;
  receiveEnterpriseCount: number;
  /** 指定企业时的公司名称（详情内联展示） */
  receiveEnterpriseNames?: string;
  /** 创建人/操作人 */
  operator: string;
}

function countEnterpriseIds(ids?: string): number {
  if (!ids) return 0;
  return ids.split(',').filter(Boolean).length;
}

function mapContentType(raw?: string): string {
  if (!raw) return '纯文字';
  if (raw === 'text') return '纯文字';
  if (raw === 'html' || raw === 'rich') return '图文';
  return raw;
}

function resolveRecordStatusRemark(readStatus: PushBatchRecipientReadStatus): string {
  if (readStatus === 'read') return '已阅读';
  if (readStatus === 'failed') return '发送失败';
  if (readStatus === 'skipped') return '已跳过';
  if (readStatus === 'pending') return '等待发送';
  return '已发送';
}

function isIdentifiedEnterprise(name: string): boolean {
  const value = String(name || '').trim();
  return Boolean(
    value && value !== '-' && !value.startsWith('未知企业') && value !== '目标企业待核实',
  );
}

function countIdentifiedEnterprises(recipients: PushBatchRecipientItem[]): number {
  const keys = new Set<string>();
  for (const item of recipients) {
    if (item.targetCompanyIds?.length) {
      item.targetCompanyIds.forEach((id) => keys.add(`id:${id}`));
    } else if (isIdentifiedEnterprise(item.enterprise)) {
      keys.add(`name:${item.enterprise}`);
    }
  }
  return keys.size;
}

function formatBatchTargetScope(recipients: PushBatchRecipientItem[]): string {
  const stats = summarizeBatchReadStats(recipients, platformRecipientDedupeKey);
  const missingIdentity = recipients.filter((item) => !item.adminId).length;
  if (missingIdentity) {
    return `本批 ${stats.recordCount} 条投递记录 · ${missingIdentity} 条缺少账号 ID，去重账号数待核实`;
  }
  if (stats.recordCount === stats.uniqueCount) return `本批 ${stats.recordCount} 条投递消息`;
  return `本批 ${stats.recordCount} 条投递消息，涉及 ${stats.uniqueCount} 个账号`;
}

function mapRecordStatus(
  record: SendRecordItem,
  requiresConfirm: boolean,
): {
  readStatus: PushBatchRecipientReadStatus;
  confirmStatus: PushBatchRecipientConfirmStatus;
  remark: string;
} {
  const result = String(record.error || pickSendRecordResult(record)).trim();
  const statusNum = Number(record.status);
  const lower = result.toLowerCase();

  let readStatus: PushBatchRecipientReadStatus = 'unread';
  if (Number.isFinite(statusNum)) {
    if (statusNum === 1) readStatus = 'read';
    else if (statusNum === 0) readStatus = 'unread';
    else if (statusNum === 2) readStatus = 'pending';
  }
  if (result.includes('已读') || result.includes('已阅读') || lower.includes('read'))
    readStatus = 'read';
  if (result.includes('待发送') || result.includes('等待发送')) readStatus = 'pending';
  // 收件箱 markread 写 used；以此为准，避免详情仍显示未读
  if (isSendRecordFlagOn(record.used)) readStatus = 'read';
  if (record.status === 'failed' || result.includes('失败')) readStatus = 'failed';
  if (record.status === 'skipped') readStatus = 'skipped';

  const confirmStatus = resolveSendRecordConfirmStatus({
    requiresConfirm,
    confirmend: record.confirmend,
    result,
    readStatus,
  });

  return {
    readStatus,
    confirmStatus,
    remark: result || resolveRecordStatusRemark(readStatus),
  };
}

function looksLikeEnterpriseId(value: string): boolean {
  return /^\d{1,12}$/.test(value.trim());
}

// eslint-disable-next-line complexity -- 发送记录字段兼容多形态回填
function recordToRecipient(
  record: SendRecordItem,
  index: number,
  ctx?: {
    companyNameById?: Map<string, string>;
    fallbackRole?: string;
    /** 任务正文，供发送摘要 */
    messageContent?: string;
    requiresConfirm?: boolean;
    currentRoster?: SpecifiedCompanyRoster | null;
  },
): PushBatchRecipientItem {
  const target = String(record.receive_target || record.receivetarget || '').trim();
  const parts = target
    .split(/[丨|/｜]/)
    .map((x) => x.trim())
    .filter(Boolean);
  const mapped = mapRecordStatus(record, Boolean(ctx?.requiresConfirm));
  const targetCompanyIds = pickPlatformRecordTargetCompanyIds(record);
  const targetCompanyNames = Object.fromEntries(
    targetCompanyIds.map((id) => [
      id,
      lookupDisplayName(ctx?.companyNameById, id) || `企业 ID ${id}`,
    ]),
  );
  const rawAdminId = String(record.adminid ?? '').trim();
  const adminId =
    /^\d+$/.test(rawAdminId) && Number(rawAdminId) > 0 ? String(Number(rawAdminId)) : '';
  const companyNameById = ctx?.companyNameById;
  const matchesConfiguredCompany =
    !targetCompanyIds.length ||
    (targetCompanyIds.length === 1 && targetCompanyIds[0] === ctx?.currentRoster?.companyId);
  const currentRoster =
    matchesConfiguredCompany && adminId && ctx?.currentRoster?.userIds.has(adminId)
      ? ctx.currentRoster
      : null;

  // 平台库 cid=0 不是目标企业；优先用记录明确返回的目标企业快照或 ID。
  const enterprise =
    pickPlatformRecordCompanyName(record) ||
    targetCompanyIds
      .map((id) => lookupDisplayName(companyNameById, id) || `企业 ID ${id}`)
      .filter(Boolean)
      .join('、') ||
    currentRoster?.companyName ||
    '目标企业待核实';

  // 不拿当前登录企业的成员名册或全平台账号表猜历史收件人。
  const roleLabel = String(record.recipient_role || ctx?.fallbackRole || '').trim();
  let personLabel = pickPlatformRecordRecipientName(record);
  if (!personLabel && parts[1] && !looksLikeEnterpriseId(parts[1])) {
    personLabel = parts[1];
  }
  if (!personLabel && currentRoster) personLabel = currentRoster.namesByUserId.get(adminId) || '';
  let receiveRole = personLabel || '收件人姓名待核实';
  if (personLabel && roleLabel && !personLabel.includes(roleLabel)) {
    receiveRole = `${personLabel} · ${roleLabel}`;
  }
  const associatedCompanies = (record.associated_companies || []).map((company) => ({
    id: String(company.company_id),
    name:
      String(company.company_name || '').trim() ||
      lookupDisplayName(companyNameById, company.company_id) ||
      `企业 ID ${company.company_id}`,
    role: formatPlatformCompanyRole(company.role),
    accountName: String(company.user_name || '').trim() || personLabel,
    isTarget: targetCompanyIds.includes(String(company.company_id)),
  }));

  return {
    id: pickSendRecordId(record) || `rec-${index + 1}`,
    enterprise,
    targetCompanyIds,
    targetCompanyNames,
    associatedCompanies,
    adminId: adminId || undefined,
    accountName: personLabel,
    receiveRole,
    sendSummary: buildPlatformSendSummary(ctx?.messageContent, record),
    readStatus: mapped.readStatus,
    confirmStatus: mapped.confirmStatus,
    remark: mapped.remark,
    processedAt: pickSendRecordProcessedTime(record),
  };
}

/** 按发送时间归批；同刻多人重复再拆成第 N 批 */
function mapSendRecordsToBatches(
  records: SendRecordItem[],
  ctx?: {
    companyNameById?: Map<string, string>;
    fallbackRole?: string;
    messageContent?: string;
    requiresConfirm?: boolean;
    currentRoster?: SpecifiedCompanyRoster | null;
  },
): PushTaskBatchItem[] {
  const batches = mapSendRecordsToBuiltBatches({
    records,
    getPersonKey: defaultPlatformPersonKey,
    dedupeKey: platformRecipientDedupeKey,
    groupByBatchId: true,
    warnOnRepeatedAccounts: false,
    subject: '接收对象',
    mapRecipient: (item, i) => recordToRecipient(item, i, ctx),
  }) as PushTaskBatchItem[];
  // 平台批次卡补充企业名，便于区分跨公司同批
  return batches.map((batch) => ({
    ...batch,
    targetScope: formatBatchTargetScope(batch.recipients),
    statusDesc: batch.recipients.some((item) => !item.adminId)
      ? '发送记录缺少收件人 ID，无法核对实际人数'
      : batch.statusDesc,
  }));
}

function resolveManageDetailNextBatch(item: PushTaskListItem): PushTaskDetailItem['nextBatch'] {
  if (item.taskStatus === 'disabled') return null;

  const repeatFields = buildManageRepeatFields(item);
  const computedNext = isRepeatCycleActive(item.repeatCycle)
    ? computeNextRepeatSendTime(repeatFields)
    : null;

  if (computedNext) {
    return {
      expectedTime: computedNext,
      targetScope: item.enterprise,
      status: 'pending',
      statusDesc: '等待定时任务自动触发',
    };
  }

  if (item.taskStatus === 'pending' && !isRepeatCycleActive(item.repeatCycle)) {
    const expected = item.fixedSendTime || item.sendTime;
    if (!expected) return null;
    // 已过点的一次性启用任务：视为已完成，不再展示「已过期不会再发」吓人文案
    if (isSendTimeInPast(expected)) return null;
    return {
      expectedTime: expected,
      targetScope: item.enterprise,
      status: 'pending',
      statusDesc: '等待定时任务自动触发',
    };
  }

  return null;
}

function buildManageRepeatFields(item: PushTaskListItem) {
  return {
    repeatCycle: item.repeatCycle,
    repeatSendTime: item.repeatSendTime ?? '09:00',
    repeatWeekday: item.repeatWeekday ?? 5,
    repeatMonthDay: item.repeatMonthDay ?? 15,
    repeatEndDate: item.repeatEndDate ?? '',
    repeatEndWeek: item.repeatEndWeek ?? '',
    repeatEndMonth: item.repeatEndMonth ?? '',
  };
}

function summarizeRecipientsFromBatches(sentBatches: PushTaskBatchItem[]) {
  const recipients = sentBatches.flatMap((item) => item.recipients);
  return {
    enterpriseCount: countIdentifiedEnterprises(recipients),
    readCount: recipients.filter((item) => item.readStatus === 'read').length,
    unreadCount: recipients.filter((item) => item.readStatus === 'unread').length,
    recipientCount: recipients.length,
  };
}

function resolveDetailEnterpriseIds(
  item: PushTaskListItem,
  dto?: TaskMessageDTO | null,
): string | undefined {
  const fromItem = String(item.enterpriseIds || '').trim();
  if (fromItem) return fromItem;
  if (!dto || dto.sendcompany === 'all') return undefined;
  const fromDto = String(dto.sendcompanyids || '').trim();
  return fromDto || undefined;
}

function resolvePlannedEnterpriseCount(
  item: PushTaskListItem,
  dto?: TaskMessageDTO | null,
): number {
  if (item.enterprise === '全部企业') {
    return countEnterpriseIds(dto?.sendcompanyids) || 0;
  }
  return countEnterpriseIds(item.enterpriseIds);
}

function buildManageDetailContentFields(
  item: PushTaskListItem,
  dto?: TaskMessageDTO | null,
): Pick<
  PushTaskDetailItem,
  | 'messageContent'
  | 'pushScene'
  | 'receiveScope'
  | 'receiveTarget'
  | 'contentType'
  | 'clickAction'
  | 'clickActionUrl'
  | 'pushMethods'
  | 'confirmMechanism'
  | 'imageUrl'
  | 'imagePosition'
  | 'fixedSendTime'
  | 'operator'
> {
  return {
    messageContent: (dto?.content ?? item.messageContent ?? '').trim(),
    pushScene: '平台公告',
    receiveScope: item.enterprise,
    receiveTarget: item.receiveRoles.join('、'),
    contentType: mapContentType(dto?.contenttype),
    clickAction: item.clickAction ?? '无跳转',
    clickActionUrl: item.clickActionUrl ?? '',
    pushMethods: item.pushMethods?.length ? item.pushMethods : ['站内信'],
    confirmMechanism: item.confirmMechanism ?? '不要求确认',
    imageUrl: item.imageUrl ?? '',
    imagePosition: item.imagePosition ?? '',
    fixedSendTime: item.fixedSendTime ?? item.sendTime,
    operator: item.operator?.trim() || '—',
  };
}

const sendRecordSummary = ref<PlatformSendRecordSummary | null>(null);

function buildPushTaskDetail(
  item: PushTaskListItem,
  sentBatches: PushTaskBatchItem[],
  dto?: TaskMessageDTO | null,
): PushTaskDetailItem {
  const fromRecords = summarizeRecipientsFromBatches(sentBatches);
  // 有发送记录时以记录为准；从未发出则已读/未读必须为 0（不要用 dto.readend 脏数据）
  const hasRecords = fromRecords.recipientCount > 0;
  const enterpriseIds = resolveDetailEnterpriseIds(item, dto);
  const namesFromSendtype = parsePlatformEnterpriseNamesFromSendtype(dto?.sendtype, enterpriseIds);

  return {
    id: item.id,
    title: item.title,
    taskNo: item.taskNo,
    enterprise: item.enterprise,
    enterpriseIds,
    receiveRoles: item.receiveRoles,
    triggerSource: item.triggerSource ?? '平台手动发布',
    level: item.level,
    readCount: sendRecordSummary.value?.read ?? (hasRecords ? fromRecords.readCount : 0),
    unreadCount: sendRecordSummary.value?.unread ?? (hasRecords ? fromRecords.unreadCount : 0),
    taskStatus: item.taskStatus,
    sendTime: item.sendTime,
    ...buildManageDetailContentFields(item, dto),
    ...buildManageRepeatFields(item),
    sentBatches,
    nextBatch: resolveManageDetailNextBatch(item),
    receiveEnterpriseCount: hasRecords
      ? fromRecords.enterpriseCount
      : resolvePlannedEnterpriseCount(item, dto),
    receiveEnterpriseNames: namesFromSendtype || undefined,
  };
}

async function resolveEnterpriseNames(idsCsv?: string): Promise<string> {
  return resolvePlatformCompanyNamesCsv(idsCsv);
}

async function requestPushTaskDetail(item: PushTaskListItem): Promise<{
  detail: PushTaskDetailItem;
  listItem: PushTaskListItem;
}> {
  const detailRes = await fetchMessageTaskDetail(item.id);
  if (detailRes.error) {
    throw detailRes.error;
  }

  const dto = detailRes.data;
  const listItem = dto ? taskMessageToListItem(dto) : item;
  return {
    detail: buildPushTaskDetail(listItem, [], dto),
    listItem,
  };
}

async function fetchManageTaskSendRecords(taskId: string) {
  const recordRes = await fetchPlatformGroupedSendRecordDetailByTask({ id: taskId });
  return {
    records: flattenPlatformGroupedUsers(recordRes.data?.list ?? []),
    total: recordRes.data?.total,
    summary: recordRes.data?.summary,
    errorMessage: recordRes.error?.message,
  };
}

type DetailView = 'detail' | 'batch';
type BatchFilterKey = 'all' | 'read' | 'unread' | 'unconfirmed';

const visible = defineModel<boolean>({ required: true });
const dialogFullscreen = ref(false);

const props = defineProps<{
  listItem: PushTaskListItem | null;
}>();

const task = ref<PushTaskDetailItem | null>(null);
const detailLoading = ref(false);
const sendRecordsLoading = ref(false);
const sendRecordsError = ref('');
const recipientNamesWarning = ref('');
const enterpriseNamesLoading = ref(false);
let detailLoadToken = 0;

function applyEnterpriseNames(token: number, names: string) {
  if (token !== detailLoadToken || !task.value || !names) return;
  task.value = {
    ...task.value,
    receiveEnterpriseNames: names,
  };
}

function namesFromSentBatches(batches: PushTaskBatchItem[]): string {
  const names = [
    ...new Set(
      batches
        .flatMap((b) => b.recipients)
        .map((r) => String(r.enterprise || '').trim())
        .filter(isIdentifiedEnterprise),
    ),
  ];
  return names.join('、');
}

/** 详情主文案：优先公司名；解析失败不露裸 ID */
const receiveEnterpriseDisplay = computed(() => {
  if (!task.value) return '—';
  if (task.value.receiveScope === '全部企业') return '全部企业';
  if (task.value.receiveEnterpriseNames) return task.value.receiveEnterpriseNames;
  if (enterpriseNamesLoading.value) return '企业名称加载中…';
  const unresolved = formatUnresolvedEnterpriseIds(task.value.enterpriseIds);
  if (unresolved) return unresolved;
  const scope = String(task.value.receiveScope || '').trim();
  if (scope && /^\d+(\s*[,，、]\s*\d+)*$/.test(scope)) {
    return formatUnresolvedEnterpriseIds(scope.replace(/[，、]/g, ',')) || '未知企业';
  }
  return scope || '—';
});

async function loadTaskDetail(item: PushTaskListItem) {
  detailLoadToken += 1;
  const token = detailLoadToken;
  const idsForNames = String(item.enterpriseIds || '').trim();
  const cachedNames = peekPlatformCompanyNamesCsv(idsForNames);

  detailLoading.value = true;
  sendRecordsLoading.value = true;
  sendRecordsError.value = '';
  recipientNamesWarning.value = '';
  sendRecordSummary.value = null;
  task.value = buildPushTaskDetail(item, []);
  enterpriseNamesLoading.value = Boolean(idsForNames && !cachedNames);

  const earlyNamesPromise = idsForNames
    ? resolveEnterpriseNames(idsForNames)
        .then((names) => {
          applyEnterpriseNames(token, names);
          return names;
        })
        .catch(() => '')
    : Promise.resolve('');

  try {
    await hydrateTaskDetail({ token, item, idsForNames, earlyNamesPromise, cachedNames });
  } catch (err) {
    if (token !== detailLoadToken) return;
    enterpriseNamesLoading.value = false;
    sendRecordsLoading.value = false;
    sendRecordsError.value = '';
    const msg = err instanceof Error ? err.message : '详情加载失败，请稍后重试';
    ElMessage.error(msg);
  } finally {
    if (token === detailLoadToken) detailLoading.value = false;
  }
}

async function resolveNamesForDetailIds(ctx: {
  token: number;
  idsForNames: string;
  idsFromDetail: string;
  earlyNamesPromise: Promise<string>;
}): Promise<string> {
  const { token, idsForNames, idsFromDetail, earlyNamesPromise } = ctx;
  if (!idsFromDetail) return '';
  if (idsFromDetail === idsForNames) {
    const resolved = await earlyNamesPromise;
    if (token === detailLoadToken) enterpriseNamesLoading.value = false;
    return (
      peekPlatformCompanyNamesCsv(idsFromDetail) ||
      resolved ||
      task.value?.receiveEnterpriseNames ||
      ''
    );
  }
  enterpriseNamesLoading.value = true;
  resolveEnterpriseNames(idsFromDetail)
    .then((names) => applyEnterpriseNames(token, names))
    .catch(() => undefined)
    .finally(() => {
      if (token === detailLoadToken) enterpriseNamesLoading.value = false;
    });
  return peekPlatformCompanyNamesCsv(idsFromDetail) || task.value?.receiveEnterpriseNames || '';
}

function mergeSendRecordsIntoTask(
  token: number,
  sentBatches: PushTaskBatchItem[],
  fromRecords: ReturnType<typeof summarizeRecipientsFromBatches>,
) {
  if (!task.value) return;
  const hasRecords = fromRecords.recipientCount > 0;
  const fallbackNames =
    task.value.receiveEnterpriseNames || namesFromSentBatches(sentBatches) || '';
  if (fallbackNames && !task.value.receiveEnterpriseNames) {
    applyEnterpriseNames(token, fallbackNames);
  }
  task.value = {
    ...task.value,
    sentBatches,
    readCount: sendRecordSummary.value?.read ?? (hasRecords ? fromRecords.readCount : 0),
    unreadCount: sendRecordSummary.value?.unread ?? (hasRecords ? fromRecords.unreadCount : 0),
    receiveEnterpriseCount: hasRecords
      ? fromRecords.enterpriseCount
      : task.value.receiveEnterpriseCount,
    receiveEnterpriseNames: task.value.receiveEnterpriseNames || fallbackNames || undefined,
  };
  enterpriseNamesLoading.value = false;
}

async function buildSendRecordCompanyContext(params: {
  records: SendRecordItem[];
  taskEnterpriseIds: string;
}): Promise<{
  companyNameById: Map<string, string>;
  currentRoster: SpecifiedCompanyRoster | null;
  namesWarning?: string;
}> {
  const fromRecords = params.records.flatMap((record) =>
    pickPlatformRecordTargetCompanyIds(record),
  );
  const associatedIds = params.records.flatMap((record) =>
    (record.associated_companies || []).map((company) => String(company.company_id)),
  );
  const companyIds = [
    ...new Set([
      ...params.taskEnterpriseIds
        .split(',')
        .map((s) => s.trim())
        .filter((id) => id && Number(id) > 0),
      ...fromRecords,
      ...associatedIds,
    ]),
  ];
  const companyNameById = new Map<string, string>();
  let namesWarning = '';
  try {
    // 仅按任务/记录中的明确企业 ID 批量查名称，不对每家企业请求账号表。
    const names = await resolvePlatformCompanyNameMap(companyIds);
    names.forEach((name, id) => {
      if (name) companyNameById.set(id, name);
    });
    const unresolvedCount = companyIds.filter((id) => !companyNameById.has(id)).length;
    if (unresolvedCount) namesWarning = `${unresolvedCount} 家企业的名称未能解析`;
  } catch (error) {
    const reason = error instanceof Error ? error.message : '客户目录读取失败';
    namesWarning = `${reason}；企业名称未能完整解析`;
  }
  let currentRoster: SpecifiedCompanyRoster | null = null;
  const configuredIds = params.taskEnterpriseIds
    .split(',')
    .map((id) => id.trim())
    .filter(Boolean);
  if (
    configuredIds.length === 1 &&
    /^\d+$/.test(configuredIds[0]!) &&
    Number(configuredIds[0]) > 0 &&
    params.records.some((record) => Number(record.adminid) > 0)
  ) {
    try {
      // 指定单家企业只查一次账号表；不跨全平台遍历，也不把当前名单称为历史快照。
      const accounts = await fetchPlatformCustomerAccounts(Number(configuredIds[0]));
      currentRoster = buildSpecifiedCompanyRoster(params.taskEnterpriseIds, accounts);
      if (currentRoster && !currentRoster.companyName) {
        currentRoster.companyName = companyNameById.get(currentRoster.companyId) || '';
      }
    } catch (error) {
      const reason = error instanceof Error ? error.message : '账号表读取失败';
      namesWarning = [namesWarning, `指定企业当前账号核对失败：${reason}`]
        .filter(Boolean)
        .join('；');
    }
  }
  const rosterMatched = params.records.filter((record) => {
    if (
      pickPlatformRecordRecipientName(record) ||
      pickPlatformRecordTargetCompanyIds(record).length
    )
      return false;
    const adminId = Number(record.adminid);
    return currentRoster?.namesByUserId.has(String(adminId)) ?? false;
  }).length;
  if (rosterMatched) {
    namesWarning = [
      namesWarning,
      `${rosterMatched} 条记录按任务指定企业与当前账号表匹配了姓名和公司；此信息不是发送时快照`,
    ]
      .filter(Boolean)
      .join('；');
  }
  const missingCompany = params.records.filter(
    (record) =>
      !pickPlatformRecordTargetCompanyIds(record).length && !pickPlatformRecordCompanyName(record),
  ).length;
  const missingPerson = params.records.filter(
    (record) => !pickPlatformRecordRecipientName(record),
  ).length;
  if (missingCompany || missingPerson) {
    namesWarning = [
      namesWarning,
      `${missingCompany} 条记录缺实际目标企业快照、${missingPerson} 条缺收件人姓名快照；当前账号匹配仅供核对，发送时身份仍需发送接口补充`,
    ]
      .filter(Boolean)
      .join('；');
  }

  return {
    companyNameById,
    currentRoster,
    namesWarning,
  };
}

async function applyLoadedSendRecords(params: {
  token: number;
  records: SendRecordItem[];
  summary?: PlatformSendRecordSummary;
  taskEnterpriseIds: string;
}) {
  if (params.token !== detailLoadToken || !task.value) return;
  sendRecordSummary.value = params.summary ?? null;
  const companyCtx = await buildSendRecordCompanyContext({
    records: params.records,
    taskEnterpriseIds: params.taskEnterpriseIds,
  });
  if (params.token !== detailLoadToken || !task.value) return;
  recipientNamesWarning.value = companyCtx.namesWarning || '';
  const sentBatches = mapSendRecordsToBatches(params.records, {
    companyNameById: companyCtx.companyNameById,
    currentRoster: companyCtx.currentRoster,
    messageContent: task.value.messageContent,
    requiresConfirm: resolveNeedConfirmFromFields({
      confirmMechanism: task.value.confirmMechanism,
    }),
  });
  mergeSendRecordsIntoTask(params.token, sentBatches, summarizeRecipientsFromBatches(sentBatches));
}

async function hydrateTaskDetail(ctx: {
  token: number;
  item: PushTaskListItem;
  idsForNames: string;
  earlyNamesPromise: Promise<string>;
  cachedNames?: string;
}) {
  const { token, item, idsForNames, earlyNamesPromise, cachedNames } = ctx;
  const { detail, listItem } = await requestPushTaskDetail(item);
  if (token !== detailLoadToken) return;

  const idsFromDetail = String(detail.enterpriseIds || idsForNames).trim();
  const earlyNames = await resolveNamesForDetailIds({
    token,
    idsForNames,
    idsFromDetail,
    earlyNamesPromise,
  });
  if (token !== detailLoadToken) return;

  // 先挂配置并结束整页 loading；发送记录异步补齐，避免平台详情被记录接口拖超时
  task.value = {
    ...detail,
    receiveEnterpriseNames: earlyNames || cachedNames || detail.receiveEnterpriseNames || undefined,
    sentBatches: [],
  };
  if (token === detailLoadToken) detailLoading.value = false;

  try {
    const recordResult = await loadTaskSendRecords(() => fetchManageTaskSendRecords(listItem.id), {
      onSlow: () => {
        if (token === detailLoadToken) {
          ElMessage.info('发送记录加载较慢，请稍候…');
        }
      },
    });
    if (token !== detailLoadToken || !task.value) return;

    if (recordResult.errorMessage && !recordResult.records.length) {
      sendRecordsError.value = recordResult.errorMessage;
      ElMessage.warning(`${recordResult.errorMessage}，可点击重试`);
      return;
    }
    sendRecordsError.value = '';
    if (recordResult.errorMessage) {
      ElMessage.warning(recordResult.errorMessage);
    }

    await applyLoadedSendRecords({
      token,
      records: recordResult.records,
      summary: recordResult.summary,
      taskEnterpriseIds: idsFromDetail || idsForNames,
    });
  } finally {
    if (token === detailLoadToken) sendRecordsLoading.value = false;
  }
}

async function retrySendRecordsLoad() {
  const item = props.listItem;
  if (!item || !task.value || sendRecordsLoading.value) return;
  const token = detailLoadToken;
  sendRecordsLoading.value = true;
  sendRecordsError.value = '';
  try {
    const recordResult = await loadTaskSendRecords(() => fetchManageTaskSendRecords(item.id));
    if (token !== detailLoadToken || !task.value) return;
    if (recordResult.errorMessage && !recordResult.records.length) {
      sendRecordsError.value = recordResult.errorMessage;
      return;
    }
    sendRecordsError.value = '';
    await applyLoadedSendRecords({
      token,
      records: recordResult.records,
      summary: recordResult.summary,
      taskEnterpriseIds: String(task.value.enterpriseIds || '').trim(),
    });
  } finally {
    if (token === detailLoadToken) sendRecordsLoading.value = false;
  }
}

function resetDetailState() {
  detailLoadToken += 1;
  detailLoading.value = false;
  sendRecordsLoading.value = false;
  sendRecordsError.value = '';
  sendRecordSummary.value = null;
  enterpriseNamesLoading.value = false;
  task.value = null;
}

const LEVEL_LABELS: Record<PushLevel, string> = {
  normal: '普通',
  important: '重要',
  urgent: '紧急',
};

/** 已发送批次内实际只有已读/未读（及可选未确认）；待发送几乎无数据，不占筛选项 */
const BATCH_FILTER_OPTIONS: Array<{ key: BatchFilterKey; label: string }> = [
  { key: 'all', label: '全部' },
  { key: 'read', label: '已读' },
  { key: 'unread', label: '未读' },
  { key: 'unconfirmed', label: '未确认' },
];

const READ_STATUS_LABELS: Record<PushBatchRecipientReadStatus, string> = {
  read: '已读',
  unread: '未读',
  pending: '待发送',
  failed: '发送失败',
  skipped: '已跳过',
};

const CONFIRM_STATUS_LABELS: Record<PushBatchRecipientConfirmStatus, string> = {
  confirmed: '已确认',
  unconfirmed: '未确认',
  none: '-',
};

const view = ref<DetailView>('detail');
const activeBatch = ref<PushTaskBatchItem | null>(null);
const batchFilter = ref<BatchFilterKey>('all');
const batchCompanySearch = ref('');
const batchPage = ref(1);
const batchPageSize = ref(10);
/** 详情页「已发送批次」卡片列表分页（与批次内接收人分页分开） */
const sentBatchListPage = ref(1);
const sentBatchListPageSize = ref(10);
const batchTableWrapRef = ref<HTMLElement | null>(null);
const batchTableWrapHeight = ref(420);

useResizeObserver(batchTableWrapRef, (entries) => {
  const height = entries[0]?.contentRect.height ?? 0;
  if (height > 0) batchTableWrapHeight.value = height;
});

function syncBatchTableHeight() {
  const measure = () => {
    const height = batchTableWrapRef.value?.clientHeight ?? 0;
    if (height > 0) batchTableWrapHeight.value = height;
  };
  nextTick(() => {
    requestAnimationFrame(() => {
      measure();
      window.setTimeout(measure, 80);
    });
  });
}

watch(dialogFullscreen, syncBatchTableHeight);
watch(
  () => view.value,
  (nextView) => {
    if (nextView === 'batch') syncBatchTableHeight();
  },
);

const batchesWithRecipients = computed(() => {
  if (!task.value) return [];
  return task.value.sentBatches.filter((item) => item.recipients.length > 0);
});

const sentBatchCount = computed(() => batchesWithRecipients.value.length);

const hasDetailImage = computed(() => Boolean(task.value?.imageUrl));

const detailImagePreviewList = computed(() => {
  const imageUrl = task.value?.imageUrl?.trim();
  return imageUrl ? [imageUrl] : [];
});

const showRepeatScheduleFields = computed(() => {
  if (!task.value) return false;
  return isRepeatCycleActive(task.value.repeatCycle);
});

function getRepeatRuleFields(source: RepeatRuleFields) {
  return {
    repeatCycle: source.repeatCycle,
    repeatSendTime: source.repeatSendTime,
    repeatWeekday: source.repeatWeekday,
    repeatMonthDay: source.repeatMonthDay,
    repeatEndDate: source.repeatEndDate,
    repeatEndWeek: source.repeatEndWeek,
    repeatEndMonth: source.repeatEndMonth,
  };
}

const requiresConfirm = computed(() => {
  if (!task.value) return false;
  return resolveNeedConfirmFromFields({ confirmMechanism: task.value.confirmMechanism });
});

/** 恰好发过 1 批：顶栏展示阅读统计 */
const showReadStats = computed(() => Boolean(task.value && sentBatchCount.value === 1));

/** 发过 2 批及以上：用批次卡片承载各自阅读统计 */
const showBatchCards = computed(() => Boolean(task.value && sentBatchCount.value > 1));

/** 批次卡片：最新发送在前，避免周期/多次触发时先看到最早一批 */
const sentBatchesNewestFirst = computed(() => {
  if (!task.value) return [];
  return [...task.value.sentBatches].sort((a, b) => b.index - a.index);
});

const sentBatchListTotal = computed(() => sentBatchesNewestFirst.value.length);

const pagedSentBatches = computed(() => {
  const start = (sentBatchListPage.value - 1) * sentBatchListPageSize.value;
  return sentBatchesNewestFirst.value.slice(start, start + sentBatchListPageSize.value);
});

const showSentBatchListPager = computed(
  () => showBatchCards.value && sentBatchListTotal.value > sentBatchListPageSize.value,
);

/** 尚未发送 / 还有下一触发点：只展示预计发送，不展示空的阅读统计 */
const showNextBatchBlock = computed(() => Boolean(task.value?.nextBatch));

const showSendResultSection = computed(
  () =>
    Boolean(task.value) &&
    Boolean(
      sendRecordsLoading.value ||
        sendRecordsError.value ||
        Boolean(sendRecordSummary.value) ||
        sentBatchCount.value > 0 ||
        showNextBatchBlock.value,
    ),
);

const showUnconfirmedStat = computed(() => requiresConfirm.value);

const batchFilterOptions = computed(() => {
  if (!requiresConfirm.value) {
    return BATCH_FILTER_OPTIONS.filter((item) => item.key !== 'unconfirmed');
  }
  return BATCH_FILTER_OPTIONS;
});

function getBatchesWithRecipients(): PushTaskBatchItem[] {
  if (!task.value) return [];
  return task.value.sentBatches.filter((item) => item.recipients.length > 0);
}

const deliveryCountLabel = computed(() => {
  const summary = sendRecordSummary.value;
  if (!summary) return '';
  return `发送结果：${formatPlatformDeliveryCount(summary)}`;
});

function getBatchReadStats(batch: PushTaskBatchItem) {
  const recipients = batch.recipients || [];
  if (recipients.length > 0) {
    const stats = summarizeBatchReadStats(recipients, platformRecipientDedupeKey);
    return {
      enterpriseCount: countIdentifiedEnterprises(recipients) || '待核实',
      recordCount: stats.recordCount,
      uniqueCount: stats.uniqueCount,
      readCount: stats.readCount,
      unreadCount: stats.unreadCount,
      unconfirmedCount: stats.unconfirmedCount,
    };
  }
  return {
    enterpriseCount: batch.status === 'sent' ? (task.value?.receiveEnterpriseCount ?? 0) : 0,
    recordCount: 0,
    uniqueCount: 0,
    readCount: 0,
    unreadCount: 0,
    unconfirmedCount: 0,
  };
}

/** 有发送记录即可进入按企业人员明细（人名已解析，不展示裸 id） */
const canOpenReadStatsDetail = computed(() => getBatchesWithRecipients().length > 0);

const readStatsSummary = computed(() => {
  if (!task.value) {
    return {
      enterpriseCount: 0,
      deliveryCount: 0,
      readCount: 0,
      unreadCount: 0,
      unconfirmedCount: 0,
    };
  }

  const recipients = getBatchesWithRecipients().flatMap((item) => item.recipients);
  const summary = sendRecordSummary.value;
  if (!recipients.length) {
    return {
      enterpriseCount: summary?.target_companies || '待核实',
      deliveryCount: summary?.success_deliveries ?? 0,
      readCount: summary?.read ?? 0,
      unreadCount: summary?.unread ?? 0,
      unconfirmedCount: 0,
    };
  }

  return {
    enterpriseCount: summary?.target_companies || '待核实',
    deliveryCount: summary?.success_deliveries ?? recipients.length,
    readCount: summary?.read ?? recipients.filter((item) => item.readStatus === 'read').length,
    unreadCount:
      summary?.unread ?? recipients.filter((item) => item.readStatus === 'unread').length,
    unconfirmedCount: recipients.filter((item) => item.confirmStatus === 'unconfirmed').length,
  };
});

const levelTagClass = computed(() => {
  if (!task.value) return '';
  if (task.value.level === 'urgent') return 'message-push-tag--urgent';
  if (task.value.level === 'important') return 'message-push-tag--important';
  return 'message-push-tag--normal';
});

/** 详情已拉到的发送记录人数，与列表同一套「是否已发出」证据 */
const detailSendRecordCount = computed(() => {
  if (!task.value) return 0;
  if (sendRecordSummary.value) return sendRecordSummary.value.success_deliveries;
  return (task.value.sentBatches || []).reduce((n, b) => n + (b.recipients?.length || 0), 0);
});

const taskStatusDisplay = computed(() => {
  if (!task.value) return null;
  return resolveOneShotStatusDisplay({
    taskStatus: task.value.taskStatus,
    repeatCycle: task.value.repeatCycle,
    fixedSendTime: task.value.fixedSendTime,
    sendTime: task.value.sendTime,
    repeatSendTime: task.value.repeatSendTime,
    repeatWeekday: task.value.repeatWeekday,
    repeatMonthDay: task.value.repeatMonthDay,
    repeatEndDate: task.value.repeatEndDate,
    repeatEndWeek: task.value.repeatEndWeek,
    repeatEndMonth: task.value.repeatEndMonth,
    readCount: task.value.readCount,
    sendRecordCount: detailSendRecordCount.value,
    immediateSentCount: getImmediateSendEvidence(task.value.id),
  });
});

const taskStatusTagClass = computed(() => {
  if (!taskStatusDisplay.value) return '';
  return `message-push-task-detail__status--${taskStatusDisplay.value.classSuffix}`;
});

const taskStatusDisplayLabel = computed(() => taskStatusDisplay.value?.label || '');

type PushBatchEnterpriseRow = PlatformBatchEnterpriseRow<PushBatchRecipientItem>;

const filteredBatchRecipients = computed(() => {
  if (!activeBatch.value) return [];
  let list = [...activeBatch.value.recipients];
  if (batchFilter.value === 'read') {
    list = list.filter((item) => item.readStatus === 'read');
  } else if (batchFilter.value === 'unread') {
    list = list.filter((item) => item.readStatus === 'unread');
  } else if (batchFilter.value === 'unconfirmed') {
    list = list.filter((item) => item.confirmStatus === 'unconfirmed');
  }
  return filterPlatformBatchRecipients(list, batchCompanySearch.value);
});

/** 主表按企业；已读/未读筛选项仍按上方投递条数过滤。 */
const filteredBatchEnterprises = computed(() =>
  groupPlatformBatchRecipientsByEnterprise(filteredBatchRecipients.value),
);

const batchTotal = computed(() => filteredBatchEnterprises.value.length);

const pagedBatchRecipients = computed(() => {
  const start = (batchPage.value - 1) * batchPageSize.value;
  return filteredBatchEnterprises.value.slice(start, start + batchPageSize.value);
});

function primaryEnterpriseAccount(row: PushBatchEnterpriseRow) {
  return row.accounts[0];
}

const enterpriseAccountsVisible = ref(false);
const enterpriseAccountsRow = ref<PushBatchEnterpriseRow | null>(null);
const enterpriseAccountsPage = ref(1);
const enterpriseAccountsPageSize = ref(10);

const pagedEnterpriseAccounts = computed(() => {
  const accounts = enterpriseAccountsRow.value?.accounts || [];
  const start = (enterpriseAccountsPage.value - 1) * enterpriseAccountsPageSize.value;
  return accounts.slice(start, start + enterpriseAccountsPageSize.value);
});

function openEnterpriseAccounts(row: PushBatchEnterpriseRow) {
  enterpriseAccountsRow.value = row;
  enterpriseAccountsPage.value = 1;
  enterpriseAccountsVisible.value = true;
}

function closeEnterpriseAccounts() {
  enterpriseAccountsVisible.value = false;
  enterpriseAccountsRow.value = null;
}

function enterpriseCommonField(
  row: PushBatchEnterpriseRow,
  pick: (item: PushBatchRecipientItem) => string,
  empty = '—',
): string {
  const first = primaryEnterpriseAccount(row)?.source;
  if (!first) return empty;
  if (!enterpriseRowNeedsExpand(row)) return pick(first) || empty;
  const values = [
    ...new Set(row.accounts.map((account) => pick(account.source) || '').filter(Boolean)),
  ];
  if (!values.length) return empty;
  return values.length === 1 ? values[0]! : empty;
}

function enterpriseReadSummary(row: PushBatchEnterpriseRow): string {
  return formatEnterpriseReadSummary(row, (account) => account.source.readStatus === 'read');
}

function enterpriseReadStatusClass(row: PushBatchEnterpriseRow): string {
  if (!enterpriseRowNeedsExpand(row)) {
    return primaryEnterpriseAccount(row)?.source.readStatus || 'unread';
  }
  const hasUnread = row.accounts.some((account) => account.source.readStatus !== 'read');
  const hasRead = row.accounts.some((account) => account.source.readStatus === 'read');
  if (hasUnread && !hasRead) return 'unread';
  if (hasRead && !hasUnread) return 'read';
  return 'pending';
}

const batchTableHeight = computed(() => Math.max(120, Math.floor(batchTableWrapHeight.value)));

const dialogTitle = computed(() => {
  if (view.value === 'batch' && activeBatch.value) {
    return `第 ${activeBatch.value.index} 批推送详情`;
  }
  return '推送清单详情';
});

const dialogWidth = computed(() => (view.value === 'batch' ? '1200px' : '960px'));

const dialogTop = computed(() => (view.value === 'batch' ? '5vh' : '6vh'));

function resetView() {
  view.value = 'detail';
  activeBatch.value = null;
  batchFilter.value = 'all';
  batchCompanySearch.value = '';
  batchPage.value = 1;
  batchPageSize.value = 10;
  sentBatchListPage.value = 1;
  sentBatchListPageSize.value = 10;
}

function handleSentBatchListPageSizeChange() {
  sentBatchListPage.value = 1;
}

function getConfirmMechanismLabel(mechanism: string) {
  if (mechanism === '二次确认') return '要求确认已读';
  return mechanism;
}

async function handleCopyUrl(url: string) {
  try {
    await navigator.clipboard.writeText(url);
    ElMessage.success('已复制跳转地址');
  } catch {
    ElMessage.error('复制失败，请手动复制');
  }
}

function openBatchDetail(batch: PushTaskBatchItem, filter: BatchFilterKey = 'all') {
  activeBatch.value = batch;
  view.value = 'batch';
  batchFilter.value = filter === 'unconfirmed' && !requiresConfirm.value ? 'all' : filter;
  batchCompanySearch.value = '';
  batchPage.value = 1;
}

function buildAggregateBatch(): PushTaskBatchItem | null {
  if (!task.value) return null;

  const batches = getBatchesWithRecipients();
  if (!batches.length) return null;

  const latestBatch = batches.reduce(
    (latest, item) => (item.index > latest.index ? item : latest),
    batches[0],
  );

  return {
    ...latestBatch,
    id: `${latestBatch.id}-aggregate`,
    recipients: batches.flatMap((item) => item.recipients),
    statusDesc: batches.length > 1 ? '全部已发送批次接收记录' : latestBatch.statusDesc,
  };
}

function openReadStatsDetail(filter: BatchFilterKey = 'all') {
  const batch = buildAggregateBatch();
  if (!batch) {
    ElMessage.info('暂无发送明细，请稍后刷新');
    return;
  }
  openBatchDetail(batch, filter);
}

function backToDetail() {
  resetView();
}

function handleFilterChange(key: BatchFilterKey) {
  batchFilter.value = key;
  batchPage.value = 1;
}

function handleBatchPageSizeChange() {
  batchPage.value = 1;
}

function getReadStatusLabel(status: PushBatchRecipientReadStatus) {
  return READ_STATUS_LABELS[status];
}

function getConfirmStatusLabel(status: PushBatchRecipientConfirmStatus) {
  return CONFIRM_STATUS_LABELS[status];
}

watch(
  () => visible.value,
  (open) => {
    if (!open) {
      resetView();
      resetDetailState();
    }
  },
);

watch(
  () => [visible.value, props.listItem?.id] as const,
  ([open, id], previous) => {
    const prevOpen = previous?.[0];
    const prevId = previous?.[1];
    if (!open || !id || !props.listItem) return;
    // 避免 visible / listItem 分两次赋值时重复拉详情
    if (open === prevOpen && id === prevId) return;
    if (id !== prevId) resetView();
    loadTaskDetail(props.listItem).catch(() => undefined);
  },
);
</script>

<template>
  <StandardDialog
    v-model="visible"
    v-model:fullscreen="dialogFullscreen"
    :title="dialogTitle"
    :width="dialogWidth"
    :top="dialogTop"
    class="message-push-task-detail-dialog"
    :class="{ 'message-push-task-detail-dialog--batch': view === 'batch' }"
    :footer-align="view === 'batch' && activeBatch ? 'space-between' : 'right'"
    destroy-on-close
  >
    <template v-if="view === 'batch' && activeBatch" #title>
      <div class="message-push-task-detail__batch-title">
        <ElButton
          class="cube-subview-back-btn message-push-task-detail__back-btn"
          @click="backToDetail"
        >
          <ElIcon class="message-push-task-detail__back-btn-icon">
            <ArrowLeft />
          </ElIcon>
          返回详情
        </ElButton>
        <h2 class="message-push-task-detail__batch-title-text">
          第 {{ activeBatch.index }} 批推送详情
        </h2>
      </div>
    </template>

    <div class="message-push-task-detail-body">
      <Transition name="message-push-detail-mask">
        <div
          v-if="detailLoading"
          class="message-push-task-detail-loading"
          aria-busy="true"
          aria-live="polite"
        >
          <div class="message-push-task-detail-loading__content">
            <span class="message-push-task-detail-loading__spinner" aria-hidden="true" />
            <span class="message-push-task-detail-loading__text">加载中...</span>
          </div>
        </div>
      </Transition>

      <Transition name="message-push-detail-content">
        <div
          v-if="!detailLoading && view === 'detail' && task"
          key="detail"
          class="message-push-task-detail"
        >
          <header class="message-push-task-detail__hero">
            <h3 class="message-push-task-detail__hero-title">{{ task.title }}</h3>
            <div class="message-push-task-detail__hero-meta">
              <span class="message-push-task-detail__status" :class="taskStatusTagClass">
                {{ taskStatusDisplayLabel }}
              </span>
              <span v-if="task.sendTime" class="message-push-task-detail__hero-time">
                <span class="message-push-task-detail__hero-time-label">更新时间</span>
                {{ task.sendTime }}
              </span>
            </div>
            <p
              v-if="!sendRecordsLoading && deliveryCountLabel"
              class="message-push-task-detail__section-meta"
            >
              {{ deliveryCountLabel }}
            </p>
          </header>

          <section class="message-push-task-detail__section">
            <div class="message-push-task-detail__section-head">
              <h4 class="message-push-task-detail__section-title">1. 基础信息</h4>
            </div>
            <div class="message-push-task-detail__grid message-push-task-detail__grid--2">
              <div>
                <p class="message-push-task-detail__item-label">推送级别</p>
                <p class="message-push-task-detail__item-value">
                  <span class="message-push-tag" :class="levelTagClass">
                    {{ LEVEL_LABELS[task.level] }}
                  </span>
                </p>
              </div>
              <div>
                <p class="message-push-task-detail__item-label">内容类型</p>
                <p class="message-push-task-detail__item-value">{{ task.contentType }}</p>
              </div>
            </div>
          </section>

          <section class="message-push-task-detail__section">
            <div class="message-push-task-detail__section-head">
              <h4 class="message-push-task-detail__section-title">2. 消息内容</h4>
            </div>
            <div
              v-if="hasDetailImage && task.imagePosition === 'above'"
              class="message-push-task-detail__image-block"
            >
              <p class="message-push-task-detail__item-label">封面图（正文上方）</p>
              <ElImage
                :src="task.imageUrl"
                :alt="`${task.title}封面图`"
                :preview-src-list="detailImagePreviewList"
                fit="contain"
                class="message-push-task-detail__image"
                preview-teleported
              >
                <template #placeholder>
                  <div class="message-push-task-detail__image-state" role="status">
                    <span
                      class="message-push-task-detail__result-loading-spinner"
                      aria-hidden="true"
                    />
                    <span>图片加载中…</span>
                  </div>
                </template>
                <template #error>
                  <div
                    class="message-push-task-detail__image-state message-push-task-detail__image-state--error"
                  >
                    图片加载失败
                  </div>
                </template>
              </ElImage>
            </div>
            <div class="message-push-task-detail__content-block">
              <p class="message-push-task-detail__item-label">正文</p>
              <div class="message-push-task-detail__content">{{ task.messageContent }}</div>
            </div>
            <div
              v-if="hasDetailImage && task.imagePosition === 'below'"
              class="message-push-task-detail__image-block"
            >
              <p class="message-push-task-detail__item-label">封面图（正文下方）</p>
              <ElImage
                :src="task.imageUrl"
                :alt="`${task.title}封面图`"
                :preview-src-list="detailImagePreviewList"
                fit="contain"
                class="message-push-task-detail__image"
                preview-teleported
              >
                <template #placeholder>
                  <div class="message-push-task-detail__image-state" role="status">
                    <span
                      class="message-push-task-detail__result-loading-spinner"
                      aria-hidden="true"
                    />
                    <span>图片加载中…</span>
                  </div>
                </template>
                <template #error>
                  <div
                    class="message-push-task-detail__image-state message-push-task-detail__image-state--error"
                  >
                    图片加载失败
                  </div>
                </template>
              </ElImage>
            </div>
          </section>

          <section class="message-push-task-detail__section">
            <div class="message-push-task-detail__section-head">
              <h4 class="message-push-task-detail__section-title">3. 接收范围</h4>
            </div>
            <div class="message-push-task-detail__config-panel">
              <div class="message-push-task-detail__grid message-push-task-detail__grid--2">
                <div>
                  <p class="message-push-task-detail__item-label">接收企业</p>
                  <p class="message-push-task-detail__item-value">
                    <span class="message-push-task-detail__enterprise-names">
                      {{ receiveEnterpriseDisplay }}
                    </span>
                    <span
                      v-if="
                        task.receiveScope !== '全部企业' &&
                        task.receiveEnterpriseNames &&
                        task.enterpriseIds
                      "
                      class="message-push-task-detail__enterprise-meta"
                    >
                      （{{ task.enterpriseIds.split(',').filter(Boolean).length }} 家）
                    </span>
                  </p>
                </div>
                <div>
                  <p class="message-push-task-detail__item-label">接收对象</p>
                  <p class="message-push-task-detail__item-value">{{ task.receiveTarget }}</p>
                </div>
              </div>
            </div>
          </section>

          <section class="message-push-task-detail__section">
            <div class="message-push-task-detail__section-head">
              <h4 class="message-push-task-detail__section-title">4. 发送设置</h4>
            </div>
            <div class="message-push-task-detail__config-panel">
              <div class="message-push-task-detail__grid message-push-task-detail__grid--3">
                <div>
                  <p class="message-push-task-detail__item-label">推送方式</p>
                  <p class="message-push-task-detail__item-value">
                    {{ task.pushMethods.join('、') }}
                  </p>
                </div>
                <div>
                  <p class="message-push-task-detail__item-label">确认机制</p>
                  <p class="message-push-task-detail__item-value">
                    {{ getConfirmMechanismLabel(task.confirmMechanism) }}
                  </p>
                </div>
                <div>
                  <p class="message-push-task-detail__item-label">重复规则</p>
                  <p class="message-push-task-detail__item-value">{{ task.repeatCycle }}</p>
                </div>
                <div v-if="!showRepeatScheduleFields">
                  <p class="message-push-task-detail__item-label">固定发送时间</p>
                  <p class="message-push-task-detail__item-value">
                    {{ task.fixedSendTime || '—' }}
                  </p>
                  <SendTimePastHint
                    :value="task.fixedSendTime"
                    :task-status="task.taskStatus"
                    :repeat-cycle="task.repeatCycle"
                    :send-record-count="detailSendRecordCount"
                    :immediate-sent-count="getImmediateSendEvidence(task.id)"
                  />
                </div>
                <div v-if="showRepeatScheduleFields">
                  <p class="message-push-task-detail__item-label">发送时间</p>
                  <p class="message-push-task-detail__item-value">
                    {{ formatRepeatSendTimeSummary(getRepeatRuleFields(task)) }}
                  </p>
                </div>
                <div v-if="showRepeatScheduleFields">
                  <p class="message-push-task-detail__item-label">结束时间</p>
                  <p class="message-push-task-detail__item-value">
                    {{ formatRepeatEndTimeSummary(getRepeatRuleFields(task)) }}
                  </p>
                  <SendTimePastHint
                    :repeat-cycle="task.repeatCycle"
                    :repeat-send-time="task.repeatSendTime"
                    :repeat-weekday="task.repeatWeekday"
                    :repeat-month-day="task.repeatMonthDay"
                    :repeat-end-date="task.repeatEndDate"
                    :repeat-end-week="task.repeatEndWeek"
                    :repeat-end-month="task.repeatEndMonth"
                  />
                </div>
              </div>
              <div class="message-push-task-detail__click-action-row">
                <p class="message-push-task-detail__item-label">点击后打开</p>
                <p class="message-push-task-detail__item-value">
                  {{ task.clickAction }}
                  <template v-if="task.clickAction === '跳转' && task.clickActionUrl">
                    ：
                    <span class="message-push-task-detail__click-action-url">
                      {{ task.clickActionUrl }}
                    </span>
                    <button
                      type="button"
                      class="message-push-task-detail__copy-btn"
                      @click="handleCopyUrl(task.clickActionUrl)"
                    >
                      复制
                    </button>
                  </template>
                </p>
              </div>
            </div>
          </section>

          <section v-if="showSendResultSection" class="message-push-task-detail__section">
            <div class="message-push-task-detail__section-head">
              <h4 class="message-push-task-detail__section-title">5. 阅读统计</h4>
              <button
                v-if="!sendRecordsLoading && canOpenReadStatsDetail"
                type="button"
                class="message-push-task-detail__section-link"
                @click="openReadStatsDetail('all')"
              >
                点击查看详情
              </button>
            </div>
            <p class="message-push-task-detail__section-meta">
              <template v-if="showReadStats">
                本次已投递消息 {{ readStatsSummary.deliveryCount }} 条，其中已读
                {{ readStatsSummary.readCount }} 条、未读 {{ readStatsSummary.unreadCount }} 条。
              </template>
              <template v-else>已读和未读按实际消息条数统计，不按企业或账号身份行数统计。</template>
            </p>
            <p
              v-if="recipientNamesWarning"
              role="alert"
              class="message-push-task-detail__result-empty"
            >
              {{ recipientNamesWarning }}
            </p>
            <div
              v-if="sendRecordsLoading"
              class="message-push-task-detail__result-loading"
              aria-live="polite"
            >
              <span class="message-push-task-detail__result-loading-spinner" />
              <span>正在加载发送结果…</span>
            </div>
            <div
              v-else-if="sendRecordsError && !canOpenReadStatsDetail"
              class="message-push-task-detail__result-empty"
            >
              {{ sendRecordsError }}。
              <button
                type="button"
                class="message-push-task-detail__section-link"
                @click="retrySendRecordsLoad"
              >
                重试
              </button>
            </div>
            <div
              v-else-if="showReadStats"
              class="message-push-task-detail__stats"
              :class="{ 'message-push-task-detail__stats--with-unconfirmed': showUnconfirmedStat }"
            >
              <div
                class="message-push-task-detail__stat-card"
                :class="{
                  'message-push-task-detail__stat-card--clickable': canOpenReadStatsDetail,
                }"
                @click="canOpenReadStatsDetail && openReadStatsDetail('all')"
              >
                <p class="message-push-task-detail__stat-label">涉及企业</p>
                <button
                  type="button"
                  class="message-push-task-detail__stat-value-btn message-push-task-detail__stat-value-btn--enterprise"
                  :disabled="!canOpenReadStatsDetail"
                  @click.stop="openReadStatsDetail('all')"
                >
                  {{ readStatsSummary.enterpriseCount || (recipientNamesWarning ? '待核实' : 0) }}
                </button>
              </div>
              <div
                class="message-push-task-detail__stat-card"
                :class="{
                  'message-push-task-detail__stat-card--clickable':
                    canOpenReadStatsDetail && readStatsSummary.readCount > 0,
                }"
                @click="
                  canOpenReadStatsDetail &&
                  readStatsSummary.readCount > 0 &&
                  openReadStatsDetail('read')
                "
              >
                <p class="message-push-task-detail__stat-label">已读消息</p>
                <button
                  type="button"
                  class="message-push-task-detail__stat-value-btn message-push-task-detail__stat-value-btn--read"
                  :disabled="!canOpenReadStatsDetail || readStatsSummary.readCount <= 0"
                  @click.stop="openReadStatsDetail('read')"
                >
                  {{ readStatsSummary.readCount }}
                </button>
              </div>
              <div
                class="message-push-task-detail__stat-card"
                :class="{
                  'message-push-task-detail__stat-card--clickable':
                    canOpenReadStatsDetail && readStatsSummary.unreadCount > 0,
                }"
                @click="
                  canOpenReadStatsDetail &&
                  readStatsSummary.unreadCount > 0 &&
                  openReadStatsDetail('unread')
                "
              >
                <p class="message-push-task-detail__stat-label">未读消息</p>
                <button
                  type="button"
                  class="message-push-task-detail__stat-value-btn message-push-task-detail__stat-value-btn--unread"
                  :disabled="!canOpenReadStatsDetail || readStatsSummary.unreadCount <= 0"
                  @click.stop="openReadStatsDetail('unread')"
                >
                  {{ readStatsSummary.unreadCount }}
                </button>
              </div>
              <div
                v-if="showUnconfirmedStat"
                class="message-push-task-detail__stat-card"
                :class="{
                  'message-push-task-detail__stat-card--clickable':
                    canOpenReadStatsDetail && readStatsSummary.unconfirmedCount > 0,
                }"
                @click="
                  canOpenReadStatsDetail &&
                  readStatsSummary.unconfirmedCount > 0 &&
                  openReadStatsDetail('unconfirmed')
                "
              >
                <p class="message-push-task-detail__stat-label">未确认</p>
                <button
                  type="button"
                  class="message-push-task-detail__stat-value-btn message-push-task-detail__stat-value-btn--unconfirmed"
                  :disabled="!canOpenReadStatsDetail || readStatsSummary.unconfirmedCount <= 0"
                  @click.stop="openReadStatsDetail('unconfirmed')"
                >
                  {{ readStatsSummary.unconfirmedCount }}
                </button>
              </div>
            </div>
          </section>

          <section v-if="showBatchCards" class="message-push-task-detail__section">
            <div class="message-push-task-detail__batch-block">
              <div class="message-push-task-detail__section-head">
                <h4 class="message-push-task-detail__section-title">已发送批次</h4>
                <span class="message-push-task-detail__section-meta">
                  共 {{ sentBatchListTotal }} 批，最新在前，点击查看明细
                </span>
              </div>
              <div class="message-push-task-detail__batch-cards">
                <button
                  v-for="batch in pagedSentBatches"
                  :key="batch.id"
                  type="button"
                  class="message-push-task-detail__batch-card"
                  @click="openBatchDetail(batch)"
                >
                  <div class="message-push-task-detail__batch-card-head">
                    <span class="message-push-task-detail__batch-card-title">
                      第 {{ batch.index }} 批
                    </span>
                    <span class="message-push-task-detail__batch-card-tag">已发送</span>
                  </div>
                  <p class="message-push-task-detail__batch-card-time">{{ batch.sendTime }}</p>
                  <p class="message-push-task-detail__batch-card-scope">{{ batch.targetScope }}</p>
                  <p
                    v-if="batch.statusDesc && batch.statusDesc !== '发送记录'"
                    class="message-push-task-detail__batch-card-scope"
                  >
                    {{ batch.statusDesc }}
                  </p>
                  <p class="message-push-task-detail__batch-card-stats">
                    涉及企业 {{ getBatchReadStats(batch).enterpriseCount }} · 投递消息
                    {{ getBatchReadStats(batch).recordCount }} 条 · 已读
                    {{ getBatchReadStats(batch).readCount }} 条 · 未读
                    {{ getBatchReadStats(batch).unreadCount }}
                    <template v-if="showUnconfirmedStat">
                      · 待确认 {{ getBatchReadStats(batch).unconfirmedCount }}
                    </template>
                  </p>
                </button>
              </div>
              <footer
                v-if="showSentBatchListPager"
                class="message-push-task-detail__batch-list-pager"
                aria-label="批次列表分页"
              >
                <ElPagination
                  v-model:current-page="sentBatchListPage"
                  v-model:page-size="sentBatchListPageSize"
                  :total="sentBatchListTotal"
                  :page-sizes="[10, 20, 50]"
                  layout="total, sizes, prev, pager, next"
                  background
                  size="small"
                  data-jdy2="jdy2-audit: Z-184"
                  @size-change="handleSentBatchListPageSizeChange"
                />
              </footer>
            </div>
          </section>

          <section
            v-if="showNextBatchBlock && task.nextBatch"
            class="message-push-task-detail__section"
          >
            <div
              class="message-push-task-detail__next-batch"
              :class="{
                'message-push-task-detail__next-batch--cancelled':
                  task.nextBatch.status === 'cancelled' || task.nextBatch.status === 'missed',
              }"
            >
              <div class="message-push-task-detail__section-head">
                <h4 class="message-push-task-detail__section-title">
                  {{ showRepeatScheduleFields ? '下一批预计发送' : '本次预计发送' }}
                </h4>
                <span
                  class="message-push-task-detail__section-meta"
                  :class="
                    task.nextBatch.status === 'cancelled' || task.nextBatch.status === 'missed'
                      ? 'message-push-task-detail__section-meta--warning'
                      : 'message-push-task-detail__section-meta--muted'
                  "
                >
                  {{
                    task.nextBatch.status === 'cancelled'
                      ? '下次发送已取消'
                      : task.nextBatch.status === 'missed'
                        ? '已过设定时间，不会再发送'
                        : showRepeatScheduleFields
                          ? '尚未发送，以下为预计信息'
                          : '一次性任务，以下为预计发送信息'
                  }}
                </span>
              </div>
              <div class="message-push-task-detail__next-batch-grid">
                <div>
                  <p class="message-push-task-detail__item-label">预计时间</p>
                  <p class="message-push-task-detail__item-value">
                    {{ task.nextBatch.expectedTime }}
                  </p>
                </div>
                <div>
                  <p class="message-push-task-detail__item-label">接收范围</p>
                  <p class="message-push-task-detail__item-value">
                    {{ task.nextBatch.targetScope }}
                  </p>
                </div>
                <div>
                  <p class="message-push-task-detail__item-label">当前状态</p>
                  <p
                    class="message-push-task-detail__item-value"
                    :class="{
                      'message-push-task-detail__item-value--warning':
                        task.nextBatch.status === 'cancelled' || task.nextBatch.status === 'missed',
                    }"
                  >
                    {{
                      task.nextBatch.status === 'cancelled'
                        ? '已取消'
                        : task.nextBatch.status === 'missed'
                          ? '已过期'
                          : '待发送'
                    }}
                  </p>
                </div>
                <div>
                  <p class="message-push-task-detail__item-label">状态说明</p>
                  <p
                    class="message-push-task-detail__item-value"
                    :class="{
                      'message-push-task-detail__item-value--warning':
                        task.nextBatch.status === 'cancelled' ||
                        task.nextBatch.statusDesc.includes('已过'),
                    }"
                  >
                    {{ task.nextBatch.statusDesc }}
                  </p>
                </div>
              </div>
            </div>
          </section>
        </div>

        <div
          v-else-if="!detailLoading && view === 'batch' && activeBatch"
          key="batch"
          class="message-push-task-detail__batch-panel"
        >
          <div class="message-push-task-detail__batch-filter">
            <div class="message-push-task-detail__batch-filter-tabs" role="tablist">
              <button
                v-for="item in batchFilterOptions"
                :key="item.key"
                type="button"
                role="tab"
                class="message-push-task-detail__batch-filter-tab"
                :class="{
                  'message-push-task-detail__batch-filter-tab--active': batchFilter === item.key,
                }"
                :aria-selected="batchFilter === item.key"
                @click="handleFilterChange(item.key)"
              >
                {{ item.label }}
              </button>
            </div>
            <ElInput
              v-model="batchCompanySearch"
              class="message-push-task-detail__batch-search"
              clearable
              placeholder="搜索企业或账号"
              aria-label="搜索企业或账号"
              @update:model-value="batchPage = 1"
            />
            <p class="message-push-task-detail__batch-filter-meta">
              主表按企业一行；多家接收账号点「查看账号」分页查看。上方已读/未读按投递条数统计。
            </p>
          </div>

          <div ref="batchTableWrapRef" class="message-push-task-detail__batch-table-wrap">
            <ElTable
              :data="pagedBatchRecipients"
              stripe
              fit
              :height="batchTableHeight"
              class="list-table message-push-batch-detail-table"
              row-key="displayKey"
              header-row-class-name="list-table__header"
              empty-text="暂无接收记录"
            >
              <ElTableColumn
                type="index"
                label="序号"
                width="58"
                align="center"
                header-align="center"
                :index="(index) => (batchPage - 1) * batchPageSize + index + 1"
              />
              <ElTableColumn label="匹配企业" min-width="185" align="left" header-align="left">
                <template #default="{ row }">
                  <span class="message-push-batch-detail-table__enterprise">
                    {{ (row as PushBatchEnterpriseRow).companyName }}
                  </span>
                </template>
              </ElTableColumn>
              <ElTableColumn label="接收账号" min-width="170" align="left" header-align="left">
                <template #default="{ row }">
                  <template v-if="!enterpriseRowNeedsExpand(row as PushBatchEnterpriseRow)">
                    <span>
                      {{
                        primaryEnterpriseAccount(row as PushBatchEnterpriseRow)?.accountName ||
                        '账号显示名未提供'
                      }}
                    </span>
                    <small
                      v-if="primaryEnterpriseAccount(row as PushBatchEnterpriseRow)?.adminId"
                      class="message-push-batch-detail-table__account-id"
                    >
                      用户 ID
                      {{ primaryEnterpriseAccount(row as PushBatchEnterpriseRow)?.adminId }}
                    </small>
                  </template>
                  <span v-else>
                    {{ formatEnterpriseAccountScope(row as PushBatchEnterpriseRow) }}
                  </span>
                </template>
              </ElTableColumn>
              <ElTableColumn label="企业内角色" min-width="110" align="left" header-align="left">
                <template #default="{ row }">
                  {{ formatEnterpriseRoleScope(row as PushBatchEnterpriseRow) }}
                </template>
              </ElTableColumn>
              <ElTableColumn
                label="发送摘要"
                min-width="190"
                align="left"
                header-align="left"
                show-overflow-tooltip
              >
                <template #default="{ row }">
                  {{
                    enterpriseCommonField(row as PushBatchEnterpriseRow, (item) => item.sendSummary)
                  }}
                </template>
              </ElTableColumn>
              <ElTableColumn label="阅读状态" min-width="120" align="center" header-align="center">
                <template #default="{ row }">
                  <span
                    class="message-push-task-detail__cell-status"
                    :class="`message-push-task-detail__cell-status--${enterpriseReadStatusClass(row as PushBatchEnterpriseRow)}`"
                  >
                    {{ enterpriseReadSummary(row as PushBatchEnterpriseRow) }}
                  </span>
                </template>
              </ElTableColumn>
              <ElTableColumn
                v-if="requiresConfirm"
                label="确认状态"
                min-width="100"
                align="center"
                header-align="center"
              >
                <template #default="{ row }">
                  {{
                    enterpriseCommonField(row as PushBatchEnterpriseRow, (item) =>
                      getConfirmStatusLabel(item.confirmStatus),
                    )
                  }}
                </template>
              </ElTableColumn>
              <ElTableColumn
                label="账号投递结果"
                min-width="120"
                align="left"
                header-align="left"
                show-overflow-tooltip
              >
                <template #default="{ row }">
                  {{
                    enterpriseCommonField(
                      row as PushBatchEnterpriseRow,
                      (item) => item.remark || '—',
                    )
                  }}
                </template>
              </ElTableColumn>
              <ElTableColumn min-width="155" align="left" header-align="left">
                <template #header>
                  <span class="message-push-label-with-tip">
                    {{ requiresConfirm ? '已读/确认时间' : '已读时间' }}
                    <TipCircle
                      content="单账号直接显示时间；多账号请点「查看账号」。未读为「-」。"
                    />
                  </span>
                </template>
                <template #default="{ row }">
                  <span class="message-push-batch-detail-table__time">
                    {{
                      enterpriseRowNeedsExpand(row as PushBatchEnterpriseRow)
                        ? '—'
                        : enterpriseCommonField(
                            row as PushBatchEnterpriseRow,
                            (item) => item.processedAt || '-',
                          )
                    }}
                  </span>
                </template>
              </ElTableColumn>
              <ElTableColumn
                label="操作"
                width="100"
                align="center"
                header-align="center"
                fixed="right"
              >
                <template #default="{ row }">
                  <ElButton
                    v-if="enterpriseRowNeedsExpand(row as PushBatchEnterpriseRow)"
                    link
                    type="primary"
                    @click="openEnterpriseAccounts(row as PushBatchEnterpriseRow)"
                  >
                    查看账号
                  </ElButton>
                  <span v-else>—</span>
                </template>
              </ElTableColumn>
            </ElTable>
          </div>
        </div>

        <div
          v-else-if="!detailLoading && !task"
          key="empty"
          class="message-push-task-detail__empty"
        >
          暂无详情数据
        </div>
      </Transition>
    </div>

    <template v-if="!detailLoading && view === 'batch' && activeBatch" #footer>
      <footer class="message-push-task-detail__batch-pager" aria-label="分页">
        <span class="message-push-task-detail__batch-pager-total">
          显示 {{ batchTotal }} 家企业 · 本筛 {{ filteredBatchRecipients.length }} / 本批
          {{ activeBatch.recipients.length }} 条投递
        </span>
        <ElPagination
          v-model:current-page="batchPage"
          v-model:page-size="batchPageSize"
          :total="batchTotal"
          :page-sizes="[10, 20, 50, 100]"
          layout="sizes, prev, pager, next, jumper"
          background
          @size-change="handleBatchPageSizeChange"
        />
      </footer>
    </template>
  </StandardDialog>

  <StandardDialog
    v-model="enterpriseAccountsVisible"
    :title="`${enterpriseAccountsRow?.companyName || '企业'} · 接收账号`"
    width="920px"
    top="8vh"
    @closed="closeEnterpriseAccounts"
  >
    <div class="message-push-enterprise-accounts">
      <p class="message-push-enterprise-accounts__meta">
        共 {{ enterpriseAccountsRow?.accounts.length || 0 }} 个接收账号
        <template v-if="enterpriseAccountsRow">
          · {{ enterpriseReadSummary(enterpriseAccountsRow) }}
        </template>
      </p>
      <ElTable
        :data="pagedEnterpriseAccounts"
        stripe
        border
        max-height="420"
        row-key="deliveryId"
        empty-text="暂无账号"
        class="message-push-enterprise-accounts__table"
      >
        <ElTableColumn
          type="index"
          label="序号"
          width="58"
          align="center"
          :index="(index) => (enterpriseAccountsPage - 1) * enterpriseAccountsPageSize + index + 1"
        />
        <ElTableColumn label="接收账号" min-width="160">
          <template #default="{ row }">
            <span>{{ row.accountName || '账号显示名未提供' }}</span>
            <small v-if="row.adminId" class="message-push-batch-detail-table__account-id">
              用户 ID {{ row.adminId }}
            </small>
          </template>
        </ElTableColumn>
        <ElTableColumn label="企业内角色" min-width="110" show-overflow-tooltip>
          <template #default="{ row }">{{ row.role || '待核实' }}</template>
        </ElTableColumn>
        <ElTableColumn label="阅读状态" width="100" align="center">
          <template #default="{ row }">
            <span
              class="message-push-task-detail__cell-status"
              :class="`message-push-task-detail__cell-status--${row.source.readStatus}`"
            >
              {{ getReadStatusLabel(row.source.readStatus) }}
            </span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="账号投递结果" min-width="120" show-overflow-tooltip>
          <template #default="{ row }">{{ row.source.remark || '—' }}</template>
        </ElTableColumn>
        <ElTableColumn
          :label="requiresConfirm ? '已读/确认时间' : '已读时间'"
          min-width="160"
          show-overflow-tooltip
        >
          <template #default="{ row }">
            <span class="message-push-batch-detail-table__time">
              {{ row.source.processedAt || '—' }}
            </span>
          </template>
        </ElTableColumn>
      </ElTable>
      <div class="message-push-enterprise-accounts__pager">
        <ElPagination
          v-model:current-page="enterpriseAccountsPage"
          v-model:page-size="enterpriseAccountsPageSize"
          :total="enterpriseAccountsRow?.accounts.length || 0"
          :page-sizes="[10, 20, 50]"
          layout="sizes, prev, pager, next"
          background
        />
      </div>
    </div>
  </StandardDialog>
</template>

<style scoped lang="scss">
@use '../styles.scss';

.message-push-label-with-tip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.message-push-enterprise-accounts__meta {
  margin: 0 0 12px;
  color: #667085;
  font-size: 13px;
  line-height: 20px;
}

.message-push-enterprise-accounts__pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 12px;
}
</style>

<style lang="scss">
@use '../../styles/push-task-detail-loading.scss';

.el-overlay-dialog:has(.message-push-task-detail-dialog) {
  overflow: hidden !important;
}

.message-push-task-detail-dialog.standard-dialog.el-dialog {
  display: flex;
  flex-direction: column;
  overflow: hidden;

  .el-dialog__body {
    flex: 1;
    min-height: 0;
    overflow: hidden;
  }

  &:not(.message-push-task-detail-dialog--batch) .el-dialog__body {
    padding: 0 20px 20px;
    overflow-y: auto;
  }

  &:not(.is-fullscreen) {
    width: min(960px, calc(100vw - 48px)) !important;
    max-height: calc(100vh - 14vh);
    margin-right: auto;
    margin-left: auto;

    &.message-push-task-detail-dialog--batch {
      width: min(1200px, calc(100vw - 48px)) !important;
      height: min(860px, calc(100vh - 6vh)) !important;
      max-height: calc(100vh - 6vh);
    }
  }

  &.message-push-task-detail-dialog--batch {
    .el-dialog__header {
      margin-right: 0;
      padding: 14px 20px;
      border-bottom: none;
    }

    .el-dialog__body {
      display: flex;
      flex-direction: column;
      padding: 0;
      overflow: hidden;
    }

    .el-dialog__footer {
      padding: 8px 20px 16px;
      border-top: none;
    }

    .standard-dialog__footer {
      width: 100%;
    }
  }

  &.is-fullscreen {
    height: 100% !important;
    max-height: none;
    margin: 0 !important;

    .el-dialog__body {
      flex: 1;
      min-height: 0;
      max-height: none;
      overflow: hidden;
    }

    &:not(.message-push-task-detail-dialog--batch) .el-dialog__body {
      overflow-y: auto;
    }
  }
}

.message-push-task-detail-dialog .standard-dialog__title {
  flex: 1;
  min-width: 0;
  overflow: visible;
  white-space: normal;
}

.message-push-task-detail-dialog--batch .message-push-batch-detail-table.el-table {
  &::before,
  &::after,
  .el-table__inner-wrapper::before,
  .el-table__inner-wrapper::after,
  .el-table__border-left-patch,
  .el-table__border-right-patch,
  .el-table__border-bottom-patch {
    display: none;
  }

  .el-table__header th.el-table__cell {
    height: 40px;
    padding: 0;
    border-top: 1px solid #e6eaf0;
    border-right: 1px solid #e6eaf0;
    border-bottom: 1px solid #e6eaf0;
    color: #667085;
    font-size: 13px;
    font-weight: 500;
    background: #f5f7fa;
  }

  .el-table__header th.el-table__cell:first-child {
    border-left: 1px solid #e6eaf0;
  }

  .el-table__header th.el-table__cell .cell {
    padding: 0 16px;
    line-height: 40px;
  }

  .el-table__body td.el-table__cell {
    height: 48px;
    padding: 0;
    border-right: 1px solid #e6eaf0;
    border-bottom: 1px solid #e6eaf0;
    color: #303133;
    font-size: 13px;
  }

  .el-table__body td.el-table__cell:first-child {
    border-left: 1px solid #e6eaf0;
  }

  .el-table__body td.el-table__cell .cell {
    padding: 0 16px;
    line-height: 20px;
  }

  .el-table__body tr.el-table__row--striped td.el-table__cell {
    background: #fbfcfe;
  }

  .el-table__body tr:hover > td.el-table__cell {
    background: #f5f9ff;
  }
}
</style>
