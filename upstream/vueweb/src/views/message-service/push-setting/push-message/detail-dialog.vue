<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { useResizeObserver } from '@vueuse/core';
import { ElMessage } from 'element-plus';
import { ArrowLeft } from '@element-plus/icons-vue';
import StandardDialog from '@/components/common/standard-dialog.vue';
import {
  formatPersonDisplayName,
  lookupDisplayName,
  resolveCompanyPersonNameMap,
} from '../../shared/resolve-send-record-display-names';
import {
  type RepeatRuleFields,
  formatRepeatEndTimeSummary,
  formatRepeatSendTimeSummary,
  isRepeatCycleActive,
} from '../../shared/repeat-rule';
import {
  computeNextRepeatSendTime,
  describeCrontabRepeatMapping,
} from '../../shared/repeat-schedule';
import {
  enterpriseRecipientDedupeKey,
  summarizeBatchReadStats,
} from '../../shared/batch-recipient-stats';
import {
  defaultEnterprisePersonKey,
  mapSendRecordsToBuiltBatches,
} from '../../shared/send-record-batches';
import SendTimePastHint from '../../shared/send-time-past-hint.vue';
import { resolveOneShotStatusDisplay } from '../../shared/one-shot-status';
import {
  type CompanyInboxDeliveryOutcome,
  summarizeCompanyInboxDelivery,
} from '../../shared/company-inbox-delivery-outcome';
import { verifyCompanyImmediateSendRecords } from '../../shared/company-immediate-send-records';
import { getImmediateSendEvidence } from '../../shared/immediate-send-evidence';
import { isSendTimeInPast } from '../../shared/send-time';
import {
  type SendRecordItem,
  companyTaskMessageToListItem,
  fetchCompanyMessageTaskDetail,
  fetchCompanySendRecordDetailByTask,
  isSendRecordFlagOn,
  pickSendRecordResult,
  pickSendRecordTarget,
  resolveCompanyCid,
} from '../../api';
import { loadTaskSendRecords } from '../../shared/load-task-send-records';
import {
  type EnterpriseSendSummaryContext,
  buildEnterpriseSendSummary,
  pickSendRecordProcessedTime,
} from '../../shared/send-record-row-display';
import { pickRenderedSendRecordBody } from '../../shared/rendered-send-record-body';
import {
  type ServiceAccountResult,
  isServiceAccountOnlyRecord,
  markAmbiguousServiceAccountHistory,
  pickServiceAccountResult,
} from '../../shared/company-service-account-record';
import { resolveNeedConfirmFromFields } from '../../shared/need-confirm';
import { resolveSendRecordConfirmStatus } from '../../shared/send-record-confirm-status';
import {
  clearCompanyImmediateSendPending,
  getCompanyImmediateSendPendingExpectation,
  hasCompanyImmediateSendPending,
} from './immediate-send-pending';
import type { PushLevel, RemindType } from './push-message-form-types';
import { REMIND_TYPE_HINTS, formDatetimeRepeatLabel } from './push-message-form-types';
import {
  dtoToReceiveScope,
  extractFilterConditionsFromTaskDto,
  parseEnterpriseSendtype,
} from './company-message-meta';
import { loadScenarioFormDisplayFields } from './scenario-fields-loader';
import {
  findDeletedScenarioFieldIds,
  firstScenarioId,
  formatScenarioTemplateForDisplay,
  isScenarioDateTaskType,
  isScenarioFormDeletedError,
  summarizeDeletedScenarioFields,
} from './scenario-integrity';
import { type PushFilterConditionDisplay, getFilterOperatorLabel } from './push-display-utils';
import { isFilterChoiceType, resolveFilterChoiceOptionLabel } from './filter-condition-utils';
import {
  hydrateCompanyPushTaskListItem,
  maskUnresolvedReceiveScopeOnItem,
} from './hydrate-company-push-display';
import { formatDepartmentNames, formatMemberNames } from './receive-scope';
import TipCircle from './tip-circle.vue';
import type { PushTaskListItem, PushTaskStatus } from './push-task-list-types';

export type { PushTaskListItem, PushTaskStatus } from './push-task-list-types';

defineOptions({ name: 'PushMessageDetailDialog' });

export type PushBatchRecipientReadStatus = 'read' | 'unread' | 'pending' | 'failed' | 'none';
export type PushBatchRecipientConfirmStatus = 'confirmed' | 'unconfirmed' | 'none';

export interface PushBatchRecipientItem {
  id: string;
  enterprise: string;
  adminId?: string;
  receiveRole: string;
  /** 发送时正文快照；null=历史未留存，undefined=接口未返回 */
  sendContent?: string | null;
  /** 服务号结果与站内信已读互不混用。 */
  serviceAccount?: ServiceAccountResult | null;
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
  /** 预计触发时间（确定信息） */
  expectedTime: string;
  /** pending=待发送；missed=已过设定时间不会再发；cancelled=已取消 */
  status: 'pending' | 'missed' | 'cancelled';
  /** 状态说明，不含接收人猜测 */
  statusDesc: string;
}

export interface PushTaskDetailItem {
  id: string;
  title: string;
  taskNo: string;
  level: PushLevel;
  contentType: string;
  remindType?: RemindType;
  remindTypeLabel: string;
  businessScenarioLabel: string;
  messageContent: string;
  /** 正文 {{field_id}} → 字段标题，详情给用户看字段名 */
  contentFieldMap?: Record<string, string>;
  receiveMethod: string;
  receiveScopeSummary: string;
  fixedReceiveScopeSummary: string;
  dynamicReceiveScopeSummary: string;
  sendLogicSummary: string;
  filterConditionsSummary: string;
  filterConditions: PushFilterConditionDisplay[];
  operator: string;
  imageUrl: string;
  imagePosition: 'above' | 'below' | '';
  triggerSource: string;
  clickAction: string;
  clickActionUrl: string;
  scheduleMode: string;
  businessTimeSummary: string;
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
  readCount: number;
  unreadCount: number;
  taskStatus: PushTaskStatus;
  sentBatches: PushTaskBatchItem[];
  nextBatch: PushTaskNextBatch | null;
  receiveEnterpriseCount: number;
  enterprise: string;
  receiveRoles: string[];
  /** A：计划发送时间；B/C 通常为空 */
  sendTime: string;
  nextSendTime?: string;
}

function resolveRecordStatusRemark(readStatus: PushBatchRecipientReadStatus): string {
  if (readStatus === 'read') return '已阅读';
  if (readStatus === 'pending') return '等待发送';
  if (readStatus === 'failed') return '发送失败';
  return '已发送';
}

function mapRecordStatus(
  record: SendRecordItem,
  requiresConfirm: boolean,
): {
  readStatus: PushBatchRecipientReadStatus;
  confirmStatus: PushBatchRecipientConfirmStatus;
  remark: string;
} {
  const result = pickSendRecordResult(record);
  const statusNum = Number(record.status);
  const lower = result.toLowerCase();

  let readStatus: PushBatchRecipientReadStatus = 'unread';
  if (Number.isFinite(statusNum)) {
    if (statusNum === 1) readStatus = 'read';
    else if (statusNum === 0) readStatus = 'unread';
    else if (statusNum === 2) readStatus = 'failed';
  }
  if (result.includes('已读') || result.includes('已阅读') || lower.includes('read')) {
    readStatus = 'read';
  }
  if (result.includes('待发送') || result.includes('等待发送')) readStatus = 'pending';
  if (result.includes('失败') || lower.includes('fail') || lower.includes('error')) {
    readStatus = 'failed';
  }
  // 收件箱 markread 写 used；以此为准，避免详情仍显示未读
  if (isSendRecordFlagOn(record.used)) readStatus = 'read';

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

function recordToRecipient(options: {
  record: SendRecordItem;
  index: number;
  nameById?: Map<string, string>;
  summaryCtx?: EnterpriseSendSummaryContext;
  requiresConfirm?: boolean;
}): PushBatchRecipientItem {
  const { record, index, nameById, summaryCtx, requiresConfirm } = options;
  const target = pickSendRecordTarget(record);
  const parts = target
    .split(/[丨|/｜]/)
    .map((x) => x.trim())
    .filter(Boolean);
  const mapped = mapRecordStatus(record, Boolean(requiresConfirm));
  const serviceOnly = isServiceAccountOnlyRecord(record);
  // 企业端：目标多为人员；adminid 优先解析姓名，禁止裸数字当接收人
  const adminId = String(record.adminid ?? '').trim();
  let recipientName =
    lookupDisplayName(nameById, adminId) ||
    lookupDisplayName(nameById, parts[0]) ||
    parts[0] ||
    target ||
    '-';
  if (/^\d+$/.test(recipientName)) {
    recipientName = formatPersonDisplayName(nameById, recipientName);
  }
  const sendContent = pickRenderedSendRecordBody(record);
  return {
    id: String(record.recordid ?? record.id ?? `rec-${index + 1}`),
    enterprise: recipientName,
    adminId: adminId || undefined,
    receiveRole: buildEnterpriseSendSummary(summaryCtx ?? {}, record),
    sendContent,
    serviceAccount: pickServiceAccountResult(record),
    readStatus: serviceOnly ? 'none' : mapped.readStatus,
    confirmStatus: serviceOnly ? 'none' : mapped.confirmStatus,
    remark: serviceOnly ? '仅服务号' : mapped.remark,
    processedAt: pickSendRecordProcessedTime(record),
  };
}

function mapSendRecordsToBatches(
  records: SendRecordItem[],
  options: {
    nameById?: Map<string, string>;
    summaryCtx?: EnterpriseSendSummaryContext;
    requiresConfirm?: boolean;
  } = {},
): PushTaskBatchItem[] {
  const { nameById, summaryCtx, requiresConfirm } = options;
  const batches = mapSendRecordsToBuiltBatches({
    records,
    // 新记录按后端的发送批次精确归组；没有 batch_id 的历史记录才按时间兜底。
    groupByBatchId: true,
    getPersonKey: defaultEnterprisePersonKey,
    dedupeKey: enterpriseRecipientDedupeKey,
    subject: '人',
    mapRecipient: (item, i) =>
      recordToRecipient({ record: item, index: i, nameById, summaryCtx, requiresConfirm }),
  }) as PushTaskBatchItem[];
  return markAmbiguousServiceAccountHistory(batches).map((batch) => ({
    ...batch,
    status: batch.recipients.some((row) => row.serviceAccount?.status === 'pending')
      ? 'sending'
      : batch.status,
    statusDesc: batch.recipients.some(
      (row) => row.serviceAccount?.status === 'failed' || row.serviceAccount?.status === 'partial',
    )
      ? '存在服务号发送失败'
      : batch.statusDesc,
  }));
}

function summarizeRecipientsFromBatches(sentBatches: PushTaskBatchItem[]) {
  const recipients = sentBatches.flatMap((item) => item.recipients);
  return {
    enterpriseCount: recipients.length,
    readCount: recipients.filter((item) => item.readStatus === 'read').length,
    unreadCount: recipients.filter((item) => item.readStatus === 'unread').length,
    recipientCount: recipients.length,
  };
}

function resolveSettingDetailNextBatch(item: PushTaskListItem): PushTaskNextBatch | null {
  if (item.taskStatus === 'disabled') return null;
  // B/C：触发看表单日期 / 新提交，不是 crontab 墙上时钟；勿用占位 cron 算「下次预计」
  if (item.remindType === 'on_submit' || item.remindType === 'form_datetime') return null;

  const repeatFields = {
    repeatCycle: item.repeatCycle,
    repeatSendTime: item.repeatSendTime ?? '09:00',
    repeatWeekday: item.repeatWeekday ?? 5,
    repeatMonthDay: item.repeatMonthDay ?? 15,
    repeatEndDate: item.repeatEndDate ?? '',
    repeatEndWeek: item.repeatEndWeek ?? '',
    repeatEndMonth: item.repeatEndMonth ?? '',
  };
  const computedNext = isRepeatCycleActive(item.repeatCycle)
    ? computeNextRepeatSendTime(repeatFields)
    : null;

  if (computedNext) {
    return {
      expectedTime: computedNext,
      status: 'pending',
      statusDesc: '到点由服务端按当时配置发送；动态接收人按当时单据取值',
    };
  }

  if (item.taskStatus === 'pending' && !isRepeatCycleActive(item.repeatCycle)) {
    const expected = item.fixedSendTime || item.sendTime;
    if (!expected) return null;
    // 已过点的一次性启用任务：视为已完成，不再展示「已过期不会再发」
    if (isSendTimeInPast(expected)) return null;
    return {
      expectedTime: expected,
      status: 'pending',
      statusDesc: '到点由服务端触发；接收人名单到点按配置计算',
    };
  }

  return null;
}

function buildSettingRepeatFields(item: PushTaskListItem) {
  return {
    fixedSendTime: item.fixedSendTime ?? item.sendTime,
    repeatCycle: item.repeatCycle,
    repeatSendTime: item.repeatSendTime ?? '09:00',
    repeatWeekday: item.repeatWeekday ?? 5,
    repeatMonthDay: item.repeatMonthDay ?? 15,
    repeatEndDate: item.repeatEndDate ?? '',
    repeatEndWeek: item.repeatEndWeek ?? '',
    repeatEndMonth: item.repeatEndMonth ?? '',
  };
}

function resolveRemindTypeLabel(item: PushTaskListItem): string {
  if (item.remindTypeLabel) return item.remindTypeLabel;
  if (item.remindType === 'on_submit') return '新数据提交时提醒';
  if (item.remindType === 'form_datetime') return '表单日期提醒';
  if (item.remindType === 'custom_time') return '自定义时间提醒';
  return '自定义时间提醒';
}

function buildSettingContentFields(item: PushTaskListItem, receiveScopeSummary: string) {
  const remindTypeLabel = resolveRemindTypeLabel(item);
  return {
    title: item.title,
    taskNo: item.taskNo,
    level: item.level,
    contentType: remindTypeLabel,
    remindTypeLabel,
    businessScenarioLabel: item.businessScenarioLabel?.trim() ?? '',
    messageContent: item.messageContent,
    contentFieldMap: item.contentFieldMap ? { ...item.contentFieldMap } : undefined,
    receiveMethod: item.receiveMethod,
    receiveScopeSummary,
    fixedReceiveScopeSummary: item.fixedReceiveScopeSummary ?? '未配置',
    dynamicReceiveScopeSummary: item.dynamicReceiveScopeSummary ?? '未配置',
    sendLogicSummary: item.sendLogicSummary ?? receiveScopeSummary,
    filterConditionsSummary: item.filterConditionsSummary ?? '未设置条件，所有单据均可触发',
    filterConditions: item.filterConditions ?? [],
    imageUrl: item.imageUrl ?? '',
    imagePosition: item.imagePosition ?? '',
  };
}

function buildSettingDeliveryFields(item: PushTaskListItem) {
  const clickAction = item.clickAction ?? '无跳转';

  return {
    triggerSource: item.triggerSource ?? '企业公告手动发布',
    clickAction,
    clickActionUrl: item.clickActionUrl ?? '',
    scheduleMode: item.scheduleMode ?? '按固定时间发送',
    businessTimeSummary: item.businessTimeSummary ?? '',
    pushChannels: item.pushChannels ?? ['站内信'],
    confirmMechanism: item.confirmMechanism ?? '不要求确认',
    operator: item.operator?.trim() || '—',
  };
}

function buildPushTaskDetail(
  item: PushTaskListItem,
  sentBatches: PushTaskBatchItem[],
): PushTaskDetailItem {
  const receiveScopeSummary = item.receiveScopeSummary;
  const fromRecords = summarizeRecipientsFromBatches(sentBatches);
  const hasRecords = fromRecords.recipientCount > 0;

  return {
    id: item.id,
    remindType: item.remindType,
    ...buildSettingContentFields(item, receiveScopeSummary),
    ...buildSettingDeliveryFields(item),
    ...buildSettingRepeatFields(item),
    readCount: hasRecords ? fromRecords.readCount : 0,
    unreadCount: hasRecords ? fromRecords.unreadCount : 0,
    taskStatus: item.taskStatus,
    sentBatches,
    nextBatch: resolveSettingDetailNextBatch(item),
    receiveEnterpriseCount: hasRecords ? fromRecords.enterpriseCount : 0,
    enterprise: receiveScopeSummary,
    receiveRoles: [receiveScopeSummary],
    sendTime: item.sendTime || '',
    nextSendTime: item.nextSendTime,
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
const activeBatch = ref<PushTaskBatchItem | null>(null);
const detailLoading = ref(false);
/** 配置已出、发送记录仍在拉：阅读统计区单独转圈，避免数字突然蹦出 */
const sendRecordsLoading = ref(false);
const sendRecordsError = ref('');
const detailInboxDeliveryOutcome = ref<CompanyInboxDeliveryOutcome>();
const scenarioIntegrityWarning = ref('');
const deletedFieldIds = ref<string[]>([]);
const deletedFilterFieldIds = ref<string[]>([]);
const deletedDateField = ref(false);
/** 发送结果默认折叠，避免与发布配置抢视线 */
const sendResultExpanded = ref(false);
let detailLoadToken = 0;

const localDetailMockLoaders = import.meta.glob('./push-task-list.mock.local.ts');

function isLocalMockListItem(item: PushTaskListItem) {
  return String(item.id || '').startsWith('local-mock-');
}

async function loadLocalMockBatches(id: string): Promise<PushTaskBatchItem[]> {
  const loader = localDetailMockLoaders['./push-task-list.mock.local.ts'];
  if (!loader) return [];
  const mod = (await loader()) as {
    mockBatchesById?: Record<string, PushTaskBatchItem[]>;
  };
  return mod.mockBatchesById?.[id] ?? [];
}

function resolveDetailCompanyCid(): string | undefined {
  try {
    return resolveCompanyCid();
  } catch {
    return undefined;
  }
}

async function fetchSettingTaskSendRecords(taskId: string) {
  const cid = resolveDetailCompanyCid();
  const recordRes = await fetchCompanySendRecordDetailByTask({ id: taskId, cid });
  return {
    records: recordRes.data?.list ?? [],
    total: recordRes.data?.total,
    errorMessage: recordRes.error?.message,
  };
}

function reconcileImmediatePending(taskId: string, records: SendRecordItem[]) {
  const cid = resolveDetailCompanyCid();
  if (!cid) return;
  const expected = getCompanyImmediateSendPendingExpectation(cid, taskId);
  if (!expected) return;
  const verified = verifyCompanyImmediateSendRecords({ ...expected, records });
  if (verified.channelStates) clearCompanyImmediateSendPending(cid, taskId);
}

async function requestPushTaskDetail(item: PushTaskListItem): Promise<{
  listItem: PushTaskListItem;
  detail: PushTaskDetailItem;
  rawTask?: Record<string, unknown>;
}> {
  if (isLocalMockListItem(item)) {
    const batches = await loadLocalMockBatches(item.id);
    return {
      listItem: item,
      detail: buildPushTaskDetail(item, batches),
    };
  }

  const detailRes = await fetchCompanyMessageTaskDetail(item.id);
  if (detailRes.error) {
    throw detailRes.error;
  }

  const dto = detailRes.data;
  const mapped = dto ? companyTaskMessageToListItem(dto) : item;
  const listItem = dto ? await hydrateCompanyPushTaskListItem(dto, mapped) : item;

  return {
    listItem,
    detail: buildPushTaskDetail(listItem, []),
    rawTask: dto ? (dto as unknown as Record<string, unknown>) : undefined,
  };
}

// eslint-disable-next-line complexity -- 旧任务的系统/表单 ID 存在多种兼容字段
async function checkTaskScenarioIntegrity(rawTask: Record<string, unknown>, token: number) {
  const { meta } = parseEnterpriseSendtype(String(rawTask.sendtype || ''));
  const receiveScope = dtoToReceiveScope(
    rawTask as unknown as Parameters<typeof dtoToReceiveScope>[0],
    meta,
  );
  const systemId = firstScenarioId(
    rawTask.systemid,
    rawTask.systemId,
    rawTask.system_id,
    meta?.systemId,
  );
  const columnId = firstScenarioId(
    rawTask.projectid,
    rawTask.projectId,
    rawTask.project_id,
    meta?.columnId,
  );
  if (!systemId || !columnId) {
    scenarioIntegrityWarning.value = '任务缺少关联表单，已失效；请复用并重新配置。';
    return;
  }
  try {
    const fields = await loadScenarioFormDisplayFields(systemId, columnId, { force: true });
    if (token !== detailLoadToken) return;
    const filterIds = extractFilterConditionsFromTaskDto({
      sendtype: String(rawTask.sendtype || ''),
      condition: rawTask.condition,
      conditiontype: String(rawTask.conditiontype || ''),
      filter_rules: rawTask.filter_rules,
      filterRules: rawTask.filterRules,
    }).map((item) => item.fieldKey);
    const dateId = isScenarioDateTaskType(rawTask.types)
      ? String(
          rawTask.datefield ||
            rawTask.dateField ||
            rawTask.date_field ||
            meta?.businessTimeFieldKey ||
            '',
        )
      : '';
    deletedFieldIds.value = findDeletedScenarioFieldIds(
      {
        content: String(rawTask.content || ''),
        selectedFieldIds: meta?.businessFieldKeys,
        dateFieldId: dateId,
        filterFieldIds: filterIds,
        memberFieldIds: receiveScope.formMemberFields.map((item) => item.fieldKey),
      },
      fields,
    );
    deletedFilterFieldIds.value = filterIds;
    deletedDateField.value = deletedFieldIds.value.includes(dateId);
    if (deletedFieldIds.value.length) {
      const summary = summarizeDeletedScenarioFields(deletedFieldIds.value);
      const stateHint =
        String(rawTask.status || '') === '停用' ? '任务已停用' : '任务不可用，请确认停用状态';
      scenarioIntegrityWarning.value = `${summary}，${stateHint}。请复用并重新配置。`;
    }
  } catch (error) {
    if (token !== detailLoadToken) return;
    scenarioIntegrityWarning.value = isScenarioFormDeletedError(error)
      ? '表单不可用（可能已删除）：请核实表单状态及任务是否停用。历史发送记录仍可查看。'
      : '暂无法核验表单或字段状态，请稍后重试；不能据此判断表单已删除。';
  }
}

async function loadTaskDetail(item: PushTaskListItem) {
  detailLoadToken += 1;
  const token = detailLoadToken;
  scenarioIntegrityWarning.value = '';
  deletedFieldIds.value = [];
  deletedFilterFieldIds.value = [];
  deletedDateField.value = false;
  detailLoading.value = true;
  sendRecordsLoading.value = true;
  sendRecordsError.value = '';
  detailInboxDeliveryOutcome.value = undefined;
  // 展开发送结果，加载态可见，避免数字突然蹦出
  sendResultExpanded.value = true;
  // 列表行先出配置；接收范围若仍是 ID 则先遮罩，等 hydrate 后再换人名
  task.value = buildPushTaskDetail(maskUnresolvedReceiveScopeOnItem(item), []);
  // 配置区立刻可见，勿等详情接口/名册把整页挡住转圈
  detailLoading.value = false;

  try {
    const namesPromise = resolveCompanyPersonNameMap().catch(() => undefined);
    const { listItem, rawTask } = await requestPushTaskDetail(item);
    if (token !== detailLoadToken) return;
    task.value = buildPushTaskDetail(listItem, task.value?.sentBatches ?? []);
    if (rawTask && listItem.remindType !== 'custom_time') {
      checkTaskScenarioIntegrity(rawTask, token).catch(() => undefined);
    }

    const [recordResult, nameById] = await Promise.all([
      loadTaskSendRecords(() => fetchSettingTaskSendRecords(listItem.id), {
        onSlow: () => {
          if (token === detailLoadToken) {
            ElMessage.info('发送记录加载较慢，请稍候…');
          }
        },
      }),
      namesPromise,
    ]);
    if (token !== detailLoadToken) return;

    if (recordResult.errorMessage && !recordResult.records.length) {
      sendRecordsError.value = recordResult.errorMessage;
      ElMessage.warning(`${recordResult.errorMessage}，可点击重试`);
      return;
    }
    sendRecordsError.value = '';
    if (recordResult.errorMessage) {
      ElMessage.warning(recordResult.errorMessage);
    }

    const summaryCtx: EnterpriseSendSummaryContext = {
      remindType: listItem.remindType,
      businessScenarioLabel: listItem.businessScenarioLabel,
      businessTimeSummary: listItem.businessTimeSummary,
      content: listItem.messageContent,
    };
    const sentBatches = mapSendRecordsToBatches(recordResult.records, {
      nameById,
      summaryCtx,
      requiresConfirm: resolveNeedConfirmFromFields({
        confirmMechanism: listItem.confirmMechanism,
      }),
    });
    detailInboxDeliveryOutcome.value = summarizeCompanyInboxDelivery(
      recordResult.records,
      recordResult.total,
    );
    reconcileImmediatePending(item.id, recordResult.records);
    task.value = buildPushTaskDetail(listItem, sentBatches);
  } catch (err) {
    if (token !== detailLoadToken) return;
    const msg = err instanceof Error ? err.message : '详情加载失败，请稍后重试';
    ElMessage.error(msg);
  } finally {
    if (token === detailLoadToken) {
      detailLoading.value = false;
      sendRecordsLoading.value = false;
    }
  }
}

async function retrySendRecordsLoad() {
  const item = props.listItem;
  if (!item || !task.value || sendRecordsLoading.value) return;
  const token = detailLoadToken;
  sendRecordsLoading.value = true;
  sendRecordsError.value = '';
  try {
    const listItem = task.value;
    const [recordResult, nameById] = await Promise.all([
      loadTaskSendRecords(() => fetchSettingTaskSendRecords(item.id)),
      resolveCompanyPersonNameMap().catch(() => undefined),
    ]);
    if (token !== detailLoadToken) return;
    if (recordResult.errorMessage && !recordResult.records.length) {
      sendRecordsError.value = recordResult.errorMessage;
      ElMessage.warning(`发送结果刷新失败：${recordResult.errorMessage}`);
      return;
    }
    sendRecordsError.value = '';
    const summaryCtx: EnterpriseSendSummaryContext = {
      remindType: listItem.remindType,
      businessScenarioLabel: listItem.businessScenarioLabel,
      businessTimeSummary: listItem.businessTimeSummary,
      content: listItem.messageContent,
    };
    const sentBatches = mapSendRecordsToBatches(recordResult.records, {
      nameById,
      summaryCtx,
      requiresConfirm: resolveNeedConfirmFromFields({
        confirmMechanism: listItem.confirmMechanism,
      }),
    });
    detailInboxDeliveryOutcome.value = summarizeCompanyInboxDelivery(
      recordResult.records,
      recordResult.total,
    );
    reconcileImmediatePending(item.id, recordResult.records);
    task.value = buildPushTaskDetail(
      { ...item, ...listItem, id: item.id } as PushTaskListItem,
      sentBatches,
    );
    if (activeBatch.value) {
      activeBatch.value =
        sentBatches.find((batch) => batch.id === activeBatch.value?.id) ??
        sentBatches.find((batch) => batch.index === activeBatch.value?.index) ??
        null;
    }
  } catch (err) {
    if (token === detailLoadToken) {
      const message = err instanceof Error ? err.message : '发送结果刷新失败';
      sendRecordsError.value = message;
      ElMessage.warning(message);
    }
  } finally {
    if (token === detailLoadToken) sendRecordsLoading.value = false;
  }
}

function resetDetailState() {
  detailLoadToken += 1;
  detailLoading.value = false;
  sendRecordsLoading.value = false;
  sendRecordsError.value = '';
  task.value = null;
  sendResultExpanded.value = false;
}

const LEVEL_LABELS: Record<PushLevel, string> = {
  normal: '普通',
  important: '重要',
  urgent: '紧急',
};

/** 已发送批次内实际只有已读/未读（及可选未确认）；待发送/失败几乎无数据，不占筛选项 */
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
  failed: '失败',
  none: '—',
};

const CONFIRM_STATUS_LABELS: Record<PushBatchRecipientConfirmStatus, string> = {
  confirmed: '已确认',
  unconfirmed: '未确认',
  none: '-',
};

const view = ref<DetailView>('detail');
const batchFilter = ref<BatchFilterKey>('all');
const batchPersonSearch = ref('');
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
      // 弹窗高度动画后再量一次，避免首屏只剩约 5 行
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

const requiresConfirm = computed(() => {
  if (!task.value) return false;
  return resolveNeedConfirmFromFields({ confirmMechanism: task.value.confirmMechanism });
});

const hasInboxRecords = computed(() =>
  batchesWithRecipients.value.some((batch) =>
    batch.recipients.some((row) => row.readStatus !== 'none'),
  ),
);

const showServiceAccountColumn = computed(() =>
  Boolean(
    task.value?.pushChannels.includes('服务号') ||
      batchesWithRecipients.value.some((batch) =>
        batch.recipients.some((row) => row.serviceAccount),
      ),
  ),
);

/** 仅「恰好已发送 1 批」时顶栏展示阅读统计；未发送不展示空卡片，多批挂在批次卡上 */
const showReadStats = computed(() => {
  if (!task.value) return false;
  return sentBatchCount.value === 1;
});

const showUnconfirmedStat = computed(() => requiresConfirm.value && hasInboxRecords.value);

const batchFilterOptions = computed(() => {
  if (activeBatch.value?.recipients.every((row) => row.readStatus === 'none')) {
    return BATCH_FILTER_OPTIONS.filter((item) => item.key === 'all');
  }
  if (!requiresConfirm.value) {
    return BATCH_FILTER_OPTIONS.filter((item) => item.key !== 'unconfirmed');
  }
  return BATCH_FILTER_OPTIONS;
});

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

const scheduleDisplaySummary = computed(() => {
  const summary = task.value?.businessTimeSummary || '';
  if (!deletedDateField.value) return summary;
  const id = deletedFieldIds.value.find((key) => summary.includes(key));
  const label = id ? String(task.value?.contentFieldMap?.[id] || '').trim() : '';
  const name = label && label !== id ? `${label}（字段已删除）` : '日期字段已删除';
  return id ? summary.replace(id, name) : `${name} · ${summary}`;
});

/**
 * 顶栏时间摘要：按 A/B/C 展示正确语义，不再误标「更新时间」。
 * A → 计划发送 / 下次预计；B → 提醒规则；C → 新建提交时。
 */
const scheduleHeroMeta = computed(() => {
  if (!task.value) return null;
  const remindType = task.value.remindType;
  if (remindType === 'on_submit') {
    return { label: '触发方式', value: '新建提交时' };
  }
  if (remindType === 'form_datetime') {
    const bits = [
      scheduleDisplaySummary.value,
      task.value.repeatCycle && task.value.repeatCycle !== '不重复'
        ? formDatetimeRepeatLabel(task.value.repeatCycle)
        : '',
    ].filter(Boolean);
    return { label: '提醒规则', value: bits.join(' · ') || '—' };
  }
  // custom_time / 未知：优先下次预计，否则计划发送时间
  if (task.value.nextBatch?.expectedTime) {
    return { label: '下次预计', value: task.value.nextBatch.expectedTime };
  }
  if (task.value.nextSendTime) {
    return { label: '下次预计', value: task.value.nextSendTime };
  }
  const plan = task.value.fixedSendTime || task.value.sendTime;
  if (plan) return { label: '计划发送时间', value: plan };
  return null;
});

const readStatsSummary = computed(() => {
  if (!task.value) {
    return {
      enterpriseCount: 0,
      readCount: 0,
      unreadCount: 0,
      unconfirmedCount: 0,
    };
  }

  const recipients = getBatchesWithRecipients().flatMap((item) => item.recipients);
  if (!recipients.length) {
    return {
      enterpriseCount: task.value.receiveEnterpriseCount,
      readCount: task.value.readCount,
      unreadCount: task.value.unreadCount,
      unconfirmedCount: 0,
    };
  }

  return {
    enterpriseCount: recipients.length,
    readCount: recipients.filter((item) => item.readStatus === 'read').length,
    unreadCount: recipients.filter((item) => item.readStatus === 'unread').length,
    unconfirmedCount: recipients.filter((item) => item.confirmStatus === 'unconfirmed').length,
  };
});

/** 是否有可展示的发送结果（阅读统计或批次） */
const hasSendResultContent = computed(() => showReadStats.value || showBatchCards.value);

const sendResultSummaryText = computed(() => {
  if (sendRecordsLoading.value) return '发送记录加载中…';
  if (sendRecordsError.value && hasSendResultContent.value) {
    return '结果刷新失败，当前显示上次加载结果';
  }
  if (sendRecordsError.value && !hasSendResultContent.value) {
    return `${sendRecordsError.value}（可展开重试）`;
  }
  if (!task.value || !hasSendResultContent.value) return '暂无发送记录';
  // 批次按时间升序；「最近」取最后一批
  const latest = (task.value.sentBatches[task.value.sentBatches.length - 1]?.sendTime || '').trim();
  const latestPart = latest && latest !== '—' ? `最近 ${latest} · ` : '';
  const readPart = hasInboxRecords.value
    ? ` · 已读 ${readStatsSummary.value.readCount} · 未读 ${readStatsSummary.value.unreadCount}`
    : '';
  const servicePart = showServiceAccountColumn.value ? ' · 服务号结果见明细' : '';
  if (showBatchCards.value) {
    return `${latestPart}共 ${task.value.sentBatches.length} 批${readPart}${servicePart}`;
  }
  return `${latestPart}接收人 ${readStatsSummary.value.enterpriseCount}${readPart}${servicePart}`;
});

const canOpenReadStatsDetail = computed(() => getBatchesWithRecipients().length > 0);

/** 多批时挂在每张批次卡上的阅读数（接收人用去重人数；多触发时另见 targetScope） */
function getBatchReadStats(batch: PushTaskBatchItem) {
  const recipients = batch.recipients || [];
  if (recipients.length > 0) {
    const stats = summarizeBatchReadStats(recipients, enterpriseRecipientDedupeKey);
    return {
      enterpriseCount: stats.recipientCount,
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

const crontabRepeatMappingHint = computed(() =>
  // jdy2-repeat: no mapping hint —— 表单日期提醒已按真实周期调度
  task.value && task.value.remindType !== 'form_datetime'
    ? describeCrontabRepeatMapping(task.value.repeatCycle)
    : '',
);

const levelTagClass = computed(() => {
  if (!task.value) return '';
  if (task.value.level === 'urgent') return 'message-push-tag--urgent';
  if (task.value.level === 'important') return 'message-push-tag--important';
  return 'message-push-tag--normal';
});

/** 详情已拉到的发送记录人数，与列表同一套「是否已发出」证据 */
const detailSendRecordCount = computed(() => {
  if (!task.value) return 0;
  return (task.value.sentBatches || []).reduce((n, b) => n + (b.recipients?.length || 0), 0);
});

const detailStatusRecordCount = computed(() =>
  sendRecordsLoading.value || sendRecordsError.value ? undefined : detailSendRecordCount.value,
);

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
    remindType: task.value.remindType,
    readCount: task.value.readCount,
    sendRecordCount: detailStatusRecordCount.value,
    sendEvidenceError: Boolean(sendRecordsError.value),
    inboxDeliveryOutcome: detailInboxDeliveryOutcome.value,
    immediateSentCount: getImmediateSendEvidence(task.value.id),
    immediatePending: hasCompanyImmediateSendPending(
      resolveDetailCompanyCid() || '',
      task.value.id,
    ),
    serviceAccountRequested: task.value.pushChannels.includes('服务号'),
  });
});

const taskStatusTagClass = computed(() => {
  if (!taskStatusDisplay.value) return '';
  return `message-push-task-detail__status--${taskStatusDisplay.value.classSuffix}`;
});

const taskStatusDisplayLabel = computed(() => taskStatusDisplay.value?.label || '');

const filteredBatchRecipients = computed(() => {
  if (!activeBatch.value) return [];
  const keyword = batchPersonSearch.value.trim().toLocaleLowerCase();
  const list = keyword
    ? activeBatch.value.recipients.filter((item) =>
        item.enterprise.toLocaleLowerCase().includes(keyword),
      )
    : activeBatch.value.recipients;
  if (batchFilter.value === 'read') {
    return list.filter((item) => item.readStatus === 'read');
  }
  if (batchFilter.value === 'unread') {
    return list.filter((item) => item.readStatus === 'unread');
  }
  if (batchFilter.value === 'unconfirmed') {
    return list.filter((item) => item.confirmStatus === 'unconfirmed');
  }
  return list;
});

const batchTotal = computed(() => filteredBatchRecipients.value.length);

const pagedBatchRecipients = computed(() => {
  const start = (batchPage.value - 1) * batchPageSize.value;
  return filteredBatchRecipients.value.slice(start, start + batchPageSize.value);
});

const batchTableHeight = computed(() => Math.max(120, Math.floor(batchTableWrapHeight.value)));

const dialogTitle = computed(() => {
  if (view.value === 'batch' && activeBatch.value) {
    return `第 ${activeBatch.value.index} 批推送详情`;
  }
  return '推送清单详情';
});

const dialogWidth = computed(() => (view.value === 'batch' ? '1200px' : '960px'));

const DETAIL_DIALOG_TOP = '4vh';

const dialogTop = DETAIL_DIALOG_TOP;

function resetView() {
  view.value = 'detail';
  activeBatch.value = null;
  batchFilter.value = 'all';
  batchPersonSearch.value = '';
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

function getBusinessScenarioLabel(label: string) {
  return label.trim() ? label : '—';
}

function formatFilterOperator(operator: string) {
  return getFilterOperatorLabel(operator);
}

function filterOperatorNeedsValue(operator: string) {
  return operator !== 'empty' && operator !== 'not_empty';
}

function formatFilterValue(condition: PushFilterConditionDisplay) {
  if (!filterOperatorNeedsValue(condition.operator)) return '—';
  if (condition.operator === 'between') {
    const start = condition.value?.trim();
    const end = condition.valueEnd?.trim();
    if (start && end) return `${start} 至 ${end}`;
    return start || end || '—';
  }

  const fieldType = condition.fieldType || '';
  if (fieldType.includes('member')) {
    return formatMemberNames(condition.memberRefs ?? []) || '未选择';
  }
  if (fieldType.includes('department')) {
    return formatDepartmentNames(condition.departmentRefs ?? []) || '未选择';
  }
  if (isFilterChoiceType(fieldType)) {
    return resolveFilterChoiceOptionLabel(condition.value, condition.specialSettings) || '—';
  }
  return condition.value || '—';
}

const isCustomContent = computed(() => {
  // 优先用详情已 hydrate 的任务（含 filterConditions），避免仍拿列表行旧 remindType
  const item = task.value ?? props.listItem;
  if (!item) return false;
  if (item.remindType) return item.remindType !== 'custom_time';
  return item.contentType === 'custom';
});

/** 正文模板是任务配置，不因发送记录异步加载而变成另一段内容。 */
const detailMessageBody = computed(() => {
  const current = task.value;
  if (!current) return '';
  return formatScenarioTemplateForDisplay(current.messageContent, deletedFieldIds.value, {
    scenarioLabel: current.businessScenarioLabel,
    fieldLabelById: current.contentFieldMap,
  });
});

const isDynamicScenarioMessage = computed(() => {
  const remindType = task.value?.remindType;
  return remindType === 'on_submit' || remindType === 'form_datetime';
});

const detailContentLabel = computed(() => (isDynamicScenarioMessage.value ? '正文模板' : '正文'));

const sendContentColumnLabel = computed(() => {
  return isDynamicScenarioMessage.value ? '发送内容' : '发送摘要';
});

const isBusinessScheduleMode = computed(() => {
  if (!task.value) return false;
  return task.value.remindType === 'form_datetime';
});

const isOnSubmitRemind = computed(() => {
  const item = props.listItem;
  if (item?.remindType === 'on_submit') return true;
  return task.value?.remindType === 'on_submit';
});

const triggerModeLabel = computed(() => {
  if (isOnSubmitRemind.value) return '新建提交时';
  if (isBusinessScheduleMode.value) return '按表单日期字段提醒';
  const mode = task.value?.scheduleMode || '';
  if (mode === 'fixed' || mode === 'business') {
    return mode === 'business' ? '按表单日期字段提醒' : '按固定时间发送';
  }
  return mode || '按固定时间发送';
});

function isScopeValueEmpty(value: string) {
  return !value || value === '未配置' || value === '未配置，需先选业务场景';
}

const receiveScopeDisplayRows = computed(() => {
  if (!task.value) return [];
  const isCustom = isCustomContent.value;
  const rows: Array<{ label: string; value: string; empty?: boolean }> = [
    {
      label: '固定接收人',
      value: task.value.fixedReceiveScopeSummary,
      empty: isScopeValueEmpty(task.value.fixedReceiveScopeSummary),
    },
  ];
  if (!isCustom) {
    return rows;
  }
  rows.push({
    label: '动态接收人',
    value: task.value.dynamicReceiveScopeSummary,
    empty: isScopeValueEmpty(task.value.dynamicReceiveScopeSummary),
  });
  if (task.value.filterConditions.length) {
    rows.push({
      label: '提醒条件',
      value: task.value.filterConditionsSummary,
    });
  }
  return rows;
});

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

function getBatchesWithRecipients(): PushTaskBatchItem[] {
  if (!task.value) return [];
  return task.value.sentBatches.filter((item) => item.recipients.length > 0);
}

function openBatchDetail(batch: PushTaskBatchItem, filter: BatchFilterKey = 'all') {
  activeBatch.value = batch;
  view.value = 'batch';
  batchFilter.value = filter === 'unconfirmed' && !requiresConfirm.value ? 'all' : filter;
  batchPersonSearch.value = '';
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
      <ElAlert
        v-if="scenarioIntegrityWarning && view === 'detail'"
        type="warning"
        :closable="false"
        show-icon
        :title="scenarioIntegrityWarning"
      />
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
              <span
                class="message-push-task-detail__status"
                :class="taskStatusTagClass"
                :title="
                  taskStatusDisplayLabel === '已执行' ? '服务号结果请查看发送详情' : undefined
                "
              >
                {{ taskStatusDisplayLabel }}
              </span>
              <span v-if="scheduleHeroMeta" class="message-push-task-detail__hero-time">
                <span class="message-push-task-detail__hero-time-label">
                  {{ scheduleHeroMeta.label }}
                </span>
                {{ scheduleHeroMeta.value }}
              </span>
            </div>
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
            </div>
          </section>

          <section class="message-push-task-detail__section">
            <div class="message-push-task-detail__section-head">
              <h4 class="message-push-task-detail__section-title">2. 消息内容</h4>
            </div>
            <div class="message-push-task-detail__grid message-push-task-detail__grid--2">
              <div>
                <p class="message-push-task-detail__item-label">
                  <span class="message-push-label-with-tip">
                    提醒类型
                    <TipCircle
                      v-if="task.remindType && REMIND_TYPE_HINTS[task.remindType]"
                      :content="REMIND_TYPE_HINTS[task.remindType]"
                    />
                  </span>
                </p>
                <p class="message-push-task-detail__item-value">
                  {{ task.remindTypeLabel || task.contentType }}
                </p>
              </div>
              <div v-if="isCustomContent">
                <p class="message-push-task-detail__item-label">业务场景</p>
                <p class="message-push-task-detail__item-value">
                  {{ getBusinessScenarioLabel(task.businessScenarioLabel) }}
                </p>
              </div>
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
              />
            </div>
            <div class="message-push-task-detail__content-block">
              <p class="message-push-task-detail__item-label">{{ detailContentLabel }}</p>
              <div class="message-push-task-detail__content">
                {{ detailMessageBody }}
              </div>
              <p
                v-if="detailContentLabel === '正文模板'"
                class="message-push-task-detail__item-hint"
              >
                实际发送内容请在下方发送记录中查看。
              </p>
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
              />
            </div>
          </section>

          <section class="message-push-task-detail__section">
            <div class="message-push-task-detail__section-head">
              <h4 class="message-push-task-detail__section-title">3. 接收范围</h4>
            </div>
            <div class="message-push-task-detail__scope-panel">
              <div
                v-for="row in receiveScopeDisplayRows"
                :key="row.label"
                class="message-push-task-detail__scope-row"
              >
                <span class="message-push-task-detail__scope-label">{{ row.label }}</span>
                <span
                  class="message-push-task-detail__scope-value"
                  :class="{ 'is-empty': row.empty }"
                >
                  {{ row.value }}
                </span>
              </div>
            </div>
            <div
              v-if="isCustomContent && task.filterConditions.length"
              class="message-push-task-detail__filter-panel"
            >
              <p class="message-push-task-detail__filter-title">筛选条件明细</p>
              <div class="message-push-task-detail__filter-table">
                <div class="message-push-task-detail__filter-head">
                  <span>字段</span>
                  <span>运算符</span>
                  <span>筛选值</span>
                </div>
                <div
                  v-for="(condition, index) in task.filterConditions"
                  :key="index"
                  class="message-push-task-detail__filter-row"
                >
                  <span class="message-push-task-detail__filter-field">
                    {{
                      deletedFieldIds.includes(deletedFilterFieldIds[index] || '')
                        ? `${condition.fieldLabel}（字段已删除）`
                        : condition.fieldLabel
                    }}
                  </span>
                  <span class="message-push-task-detail__filter-operator">
                    {{ formatFilterOperator(condition.operator) }}
                  </span>
                  <span class="message-push-task-detail__filter-value">
                    {{ formatFilterValue(condition) }}
                  </span>
                </div>
              </div>
            </div>
            <div v-else-if="isCustomContent" class="message-push-task-detail__filter-empty">
              未设置提醒条件：所有单据均可触发。
            </div>
          </section>

          <section class="message-push-task-detail__section">
            <div class="message-push-task-detail__section-head">
              <h4 class="message-push-task-detail__section-title">4. 发送设置</h4>
            </div>
            <div class="message-push-task-detail__grid message-push-task-detail__grid--auto">
              <div>
                <p class="message-push-task-detail__item-label">触发方式</p>
                <p class="message-push-task-detail__item-value">{{ triggerModeLabel }}</p>
              </div>
              <div v-if="isBusinessScheduleMode">
                <p class="message-push-task-detail__item-label">提醒规则</p>
                <p class="message-push-task-detail__item-value">
                  {{ scheduleDisplaySummary || '—' }}
                </p>
                <p v-if="task.businessScenarioLabel" class="message-push-task-detail__item-hint">
                  数据来源：{{ task.businessScenarioLabel }}
                </p>
              </div>
              <div v-if="isBusinessScheduleMode">
                <p class="message-push-task-detail__item-label">重复类型</p>
                <p class="message-push-task-detail__item-value">
                  {{ formDatetimeRepeatLabel(task.repeatCycle) }}
                </p>
                <p v-if="crontabRepeatMappingHint" class="message-push-task-detail__item-hint">
                  {{ crontabRepeatMappingHint }}
                </p>
              </div>
              <div v-if="isBusinessScheduleMode && isRepeatCycleActive(task.repeatCycle)">
                <p class="message-push-task-detail__item-label">结束提醒时间</p>
                <p class="message-push-task-detail__item-value">
                  {{ task.repeatEndDate || '—' }}
                </p>
              </div>
              <div>
                <p class="message-push-task-detail__item-label">推送渠道</p>
                <p class="message-push-task-detail__item-value">
                  {{ task.pushChannels.join('、') }}
                </p>
              </div>
              <div>
                <p class="message-push-task-detail__item-label">确认机制</p>
                <p class="message-push-task-detail__item-value">
                  {{ getConfirmMechanismLabel(task.confirmMechanism) }}
                </p>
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
            <div class="message-push-task-detail__grid message-push-task-detail__grid--auto">
              <div v-if="!isBusinessScheduleMode && !isOnSubmitRemind">
                <p class="message-push-task-detail__item-label">重复规则</p>
                <p class="message-push-task-detail__item-value">{{ task.repeatCycle }}</p>
                <p v-if="crontabRepeatMappingHint" class="message-push-task-detail__item-hint">
                  {{ crontabRepeatMappingHint }}
                </p>
              </div>
              <div v-if="!isBusinessScheduleMode && !isOnSubmitRemind && !showRepeatScheduleFields">
                <p class="message-push-task-detail__item-label">固定发送时间</p>
                <p class="message-push-task-detail__item-value">{{ task.fixedSendTime || '—' }}</p>
                <SendTimePastHint
                  :value="task.fixedSendTime"
                  :task-status="task.taskStatus"
                  :remind-type="task.remindType"
                  :repeat-cycle="task.repeatCycle"
                  :send-record-count="detailStatusRecordCount"
                  :immediate-sent-count="getImmediateSendEvidence(task.id)"
                />
              </div>
              <div v-if="!isBusinessScheduleMode && !isOnSubmitRemind && showRepeatScheduleFields">
                <p class="message-push-task-detail__item-label">发送时间</p>
                <p class="message-push-task-detail__item-value">
                  {{ formatRepeatSendTimeSummary(getRepeatRuleFields(task)) }}
                </p>
              </div>
              <div v-if="!isBusinessScheduleMode && !isOnSubmitRemind && showRepeatScheduleFields">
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
                        ? '设定时间已过，不会再发送'
                        : '仅展示发送时间；接收人名单到点由服务端按配置计算'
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
                  <p class="message-push-task-detail__item-label">状态</p>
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
                <div class="message-push-task-detail__next-batch-desc">
                  <p class="message-push-task-detail__item-label">说明</p>
                  <p
                    class="message-push-task-detail__item-value"
                    :class="{
                      'message-push-task-detail__item-value--warning':
                        task.nextBatch.status === 'cancelled' ||
                        task.nextBatch.status === 'missed' ||
                        task.nextBatch.statusDesc.includes('已过'),
                    }"
                  >
                    {{ task.nextBatch.statusDesc }}
                  </p>
                </div>
              </div>
            </div>
          </section>

          <section
            class="message-push-task-detail__section message-push-task-detail__section--result"
          >
            <button
              type="button"
              class="message-push-task-detail__result-toggle"
              :aria-expanded="sendResultExpanded"
              @click="sendResultExpanded = !sendResultExpanded"
            >
              <span class="message-push-task-detail__result-toggle-main">
                <h4 class="message-push-task-detail__section-title">5. 发送结果</h4>
                <span
                  class="message-push-task-detail__section-meta message-push-task-detail__section-meta--muted"
                >
                  {{ sendResultSummaryText }}
                </span>
              </span>
              <span class="message-push-task-detail__result-toggle-action">
                {{ sendResultExpanded ? '收起' : '展开' }}
              </span>
            </button>

            <div v-if="sendResultExpanded" class="message-push-task-detail__result-body">
              <div
                v-if="sendRecordsLoading"
                class="message-push-task-detail__result-loading"
                aria-live="polite"
              >
                <span class="message-push-task-detail__result-loading-spinner" />
                <span>正在加载发送结果…</span>
              </div>
              <p
                v-else-if="sendRecordsError && !hasSendResultContent"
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
              </p>
              <p v-else-if="!hasSendResultContent" class="message-push-task-detail__result-empty">
                暂无发送记录。配置核对请看上方内容；发送后可在此查看阅读与批次。
              </p>

              <template v-else>
                <p
                  v-if="sendRecordsError"
                  class="message-push-task-detail__result-stale-warning"
                  role="alert"
                >
                  结果刷新失败，当前显示上次加载结果：{{ sendRecordsError }}
                </p>
                <div v-if="showReadStats" class="message-push-task-detail__result-block">
                  <div class="message-push-task-detail__section-head">
                    <h4 class="message-push-task-detail__section-title">
                      {{ hasInboxRecords ? '阅读统计' : '发送统计' }}
                    </h4>
                    <span
                      class="message-push-task-detail__section-meta message-push-task-detail__section-meta--muted"
                    >
                      点击卡片查看详情
                    </span>
                  </div>
                  <div
                    class="message-push-task-detail__stats"
                    :class="{
                      'message-push-task-detail__stats--with-unconfirmed': showUnconfirmedStat,
                    }"
                  >
                    <button
                      type="button"
                      class="message-push-task-detail__stat-card message-push-task-detail__stat-card--clickable"
                      :disabled="!canOpenReadStatsDetail"
                      title="点击查看接收人明细"
                      @click="openReadStatsDetail('all')"
                    >
                      <p class="message-push-task-detail__stat-label">接收人</p>
                      <p
                        class="message-push-task-detail__stat-value message-push-task-detail__stat-value--enterprise"
                      >
                        {{ readStatsSummary.enterpriseCount }}
                      </p>
                      <p class="message-push-task-detail__stat-hint">查看详情</p>
                    </button>
                    <button
                      v-if="hasInboxRecords"
                      type="button"
                      class="message-push-task-detail__stat-card message-push-task-detail__stat-card--clickable"
                      :disabled="!canOpenReadStatsDetail || readStatsSummary.readCount <= 0"
                      title="点击查看已读明细"
                      @click="openReadStatsDetail('read')"
                    >
                      <p class="message-push-task-detail__stat-label">已读</p>
                      <p
                        class="message-push-task-detail__stat-value message-push-task-detail__stat-value--read"
                      >
                        {{ readStatsSummary.readCount }}
                      </p>
                      <p class="message-push-task-detail__stat-hint">查看详情</p>
                    </button>
                    <button
                      v-if="hasInboxRecords"
                      type="button"
                      class="message-push-task-detail__stat-card message-push-task-detail__stat-card--clickable"
                      :disabled="!canOpenReadStatsDetail || readStatsSummary.unreadCount <= 0"
                      title="点击查看未读明细"
                      @click="openReadStatsDetail('unread')"
                    >
                      <p class="message-push-task-detail__stat-label">未读</p>
                      <p
                        class="message-push-task-detail__stat-value message-push-task-detail__stat-value--unread"
                      >
                        {{ readStatsSummary.unreadCount }}
                      </p>
                      <p class="message-push-task-detail__stat-hint">查看详情</p>
                    </button>
                    <button
                      v-if="showUnconfirmedStat"
                      type="button"
                      class="message-push-task-detail__stat-card message-push-task-detail__stat-card--clickable"
                      :disabled="!canOpenReadStatsDetail || readStatsSummary.unconfirmedCount <= 0"
                      title="点击查看未确认明细"
                      @click="openReadStatsDetail('unconfirmed')"
                    >
                      <p class="message-push-task-detail__stat-label">未确认</p>
                      <p
                        class="message-push-task-detail__stat-value message-push-task-detail__stat-value--unconfirmed"
                      >
                        {{ readStatsSummary.unconfirmedCount }}
                      </p>
                      <p class="message-push-task-detail__stat-hint">查看详情</p>
                    </button>
                  </div>
                </div>

                <div v-if="showBatchCards" class="message-push-task-detail__result-block">
                  <div class="message-push-task-detail__batch-block">
                    <div class="message-push-task-detail__section-head">
                      <h4 class="message-push-task-detail__section-title">发送批次</h4>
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
                          <span class="message-push-task-detail__batch-card-tag">
                            {{
                              batch.recipients.some(
                                (row) => row.serviceAccount?.status === 'pending',
                              )
                                ? '服务号待回执'
                                : batch.status === 'sending'
                                  ? '发送中'
                                  : '已触发'
                            }}
                          </span>
                        </div>
                        <p class="message-push-task-detail__batch-card-time">
                          {{ batch.sendTime }}
                        </p>
                        <p class="message-push-task-detail__batch-card-scope">
                          {{ batch.targetScope }}
                        </p>
                        <p
                          v-if="batch.statusDesc && batch.statusDesc !== '发送记录'"
                          class="message-push-task-detail__batch-card-scope"
                        >
                          {{ batch.statusDesc }}
                        </p>
                        <p class="message-push-task-detail__batch-card-stats">
                          接收人 {{ getBatchReadStats(batch).enterpriseCount }}
                          <template
                            v-if="batch.recipients.some((row) => row.readStatus !== 'none')"
                          >
                            · 已读 {{ getBatchReadStats(batch).readCount }} · 未读
                            {{ getBatchReadStats(batch).unreadCount }}
                          </template>
                          <template
                            v-if="
                              showUnconfirmedStat &&
                              batch.recipients.some((row) => row.readStatus !== 'none')
                            "
                          >
                            · 待确认 {{ getBatchReadStats(batch).unconfirmedCount }}
                          </template>
                          <template v-if="showServiceAccountColumn">· 服务号结果见明细</template>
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
                </div>
              </template>
            </div>
          </section>
        </div>

        <div
          v-else-if="!detailLoading && view === 'batch' && activeBatch"
          key="batch"
          class="message-push-task-detail__batch-panel"
        >
          <p
            v-if="sendRecordsError"
            class="message-push-task-detail__result-stale-warning"
            role="alert"
          >
            结果刷新失败，当前显示上次加载结果：{{ sendRecordsError }}
          </p>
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
              v-model="batchPersonSearch"
              class="message-push-task-detail__batch-search"
              clearable
              placeholder="搜索接收人姓名"
              aria-label="搜索接收人姓名"
              @update:model-value="batchPage = 1"
            />
            <p v-if="activeBatch?.targetScope" class="message-push-task-detail__batch-filter-meta">
              {{ activeBatch.targetScope }}
              <template v-if="activeBatch.statusDesc && activeBatch.statusDesc !== '发送记录'">
                · {{ activeBatch.statusDesc }}
              </template>
            </p>
            <ElButton size="small" :loading="sendRecordsLoading" @click="retrySendRecordsLoad">
              刷新结果
            </ElButton>
          </div>

          <div ref="batchTableWrapRef" class="message-push-task-detail__batch-table-wrap">
            <ElTable
              :data="pagedBatchRecipients"
              stripe
              fit
              :height="batchTableHeight"
              class="list-table message-push-batch-detail-table"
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
              <ElTableColumn
                label="接收人"
                prop="enterprise"
                min-width="160"
                align="left"
                header-align="left"
              >
                <template #default="{ row }">
                  <span class="message-push-batch-detail-table__enterprise">
                    {{ row.enterprise }}
                  </span>
                </template>
              </ElTableColumn>
              <ElTableColumn
                :label="sendContentColumnLabel"
                :prop="isDynamicScenarioMessage ? 'sendContent' : 'receiveRole'"
                min-width="220"
                align="left"
                header-align="left"
                show-overflow-tooltip
              >
                <template #default="{ row }">
                  {{
                    isDynamicScenarioMessage
                      ? row.sendContent === undefined
                        ? '接口未返回正文快照'
                        : row.sendContent === null
                          ? row.readStatus === 'none'
                            ? '仅服务号发送，正文快照未提供'
                            : '历史正文未留存'
                          : row.sendContent || '正文为空'
                      : row.receiveRole
                  }}
                </template>
              </ElTableColumn>
              <ElTableColumn
                v-if="showServiceAccountColumn"
                label="服务号"
                min-width="150"
                align="left"
                header-align="left"
              >
                <template #default="{ row }">
                  <span
                    class="message-push-batch-detail-table__service-status"
                    :class="`message-push-batch-detail-table__service-status--${row.serviceAccount?.status || 'none'}`"
                  >
                    {{ row.serviceAccount?.label || '—' }}
                  </span>
                  <span
                    v-if="row.serviceAccount?.error"
                    class="message-push-batch-detail-table__service-error"
                    :title="row.serviceAccount.error"
                  >
                    {{ row.serviceAccount.error }}
                  </span>
                </template>
              </ElTableColumn>
              <ElTableColumn
                :label="showServiceAccountColumn ? '站内信已读' : '阅读状态'"
                prop="readStatus"
                min-width="100"
                align="center"
                header-align="center"
              >
                <template #default="{ row }">
                  <span
                    class="message-push-task-detail__cell-status"
                    :class="`message-push-task-detail__cell-status--${row.readStatus}`"
                  >
                    {{ getReadStatusLabel(row.readStatus) }}
                  </span>
                </template>
              </ElTableColumn>
              <ElTableColumn
                v-if="requiresConfirm"
                label="确认状态"
                prop="confirmStatus"
                min-width="100"
                align="center"
                header-align="center"
              >
                <template #default="{ row }">
                  {{ getConfirmStatusLabel(row.confirmStatus) }}
                </template>
              </ElTableColumn>
              <ElTableColumn
                label="说明"
                prop="remark"
                min-width="140"
                align="left"
                header-align="left"
                show-overflow-tooltip
              />
              <ElTableColumn prop="processedAt" min-width="180" align="left" header-align="left">
                <template #header>
                  <span class="message-push-label-with-tip">
                    {{ requiresConfirm ? '已读/确认时间' : '已读时间' }}
                    <TipCircle
                      :content="
                        requiresConfirm
                          ? '已确认优先显示确认时间；已读显示已读时间；未读为「-」。'
                          : '已读显示阅读时间；未读为「-」。本任务不要求确认。'
                      "
                    />
                  </span>
                </template>
                <template #default="{ row }">
                  <span class="message-push-batch-detail-table__time">{{ row.processedAt }}</span>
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
        <span class="message-push-task-detail__batch-pager-total">共 {{ batchTotal }} 条</span>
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
</template>

<style scoped lang="scss">
@use '../styles.scss';

.message-push-label-with-tip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.message-push-task-detail__result-stale-warning {
  flex-shrink: 0;
  margin: 0 0 12px;
  padding: 8px 12px;
  border: 1px solid #f3d19e;
  border-radius: 6px;
  color: #946200;
  font-size: 12px;
  line-height: 18px;
  background: #fdf6ec;
}

.message-push-batch-detail-table__service-status {
  color: #667085;

  &--pending {
    color: #d48806;
  }

  &--sent {
    color: #389e0d;
  }

  &--failed {
    color: #cf1322;
  }

  &--partial {
    color: #d48806;
  }
}

.message-push-batch-detail-table__service-error {
  display: block;
  overflow: hidden;
  color: #cf1322;
  font-size: 12px;
  text-overflow: ellipsis;
  white-space: nowrap;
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
    margin-bottom: 4vh;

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
