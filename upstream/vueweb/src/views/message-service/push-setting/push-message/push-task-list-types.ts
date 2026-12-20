import type { CompanyInboxDeliveryOutcome } from '../../shared/company-inbox-delivery-outcome';
import type {
  PushContentType,
  PushLevel,
  RemindConditionMode,
  RemindType,
} from './push-message-form-types';
import type { PushFilterConditionDisplay } from './push-display-utils';

export type PushTaskStatus = 'sent' | 'sending' | 'pending' | 'disabled' | 'unknown';

/** 企业端消息推送列表行（配置页 / API 转换共用） */
export interface PushTaskListItem {
  id: string;
  title: string;
  taskNo: string;
  contentType: PushContentType;
  remindType?: RemindType;
  remindTypeLabel?: string;
  remindConditionMode?: RemindConditionMode;
  businessScenarioLabel?: string;
  receiveMethod: string;
  receiveScopeSummary: string;
  fixedReceiveScopeSummary?: string;
  dynamicReceiveScopeSummary?: string;
  sendLogicSummary?: string;
  filterConditionsSummary?: string;
  triggerSource: string;
  pushChannels?: string[];
  clickAction?: string;
  clickActionUrl?: string;
  scheduleMode?: string;
  businessTimeSummary?: string;
  repeatCycle: string;
  repeatSendTime?: string;
  repeatWeekday?: number;
  repeatMonthDay?: number;
  repeatEndDate?: string;
  repeatEndWeek?: string;
  repeatEndMonth?: string;
  fixedSendTime?: string;
  filterConditions?: PushFilterConditionDisplay[];
  operator?: string;
  imageUrl?: string;
  imagePosition?: 'above' | 'below';
  confirmMechanism: string;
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
  messageContent: string;
  /** 正文 {{field_id}} → 字段标题，详情回显用 */
  contentFieldMap?: Record<string, string>;
  sendResult: string;
  /** 发送记录条数（列表补齐后用于区分已发送/已过期） */
  sendRecordCount?: number;
  inboxDeliveryOutcome?: CompanyInboxDeliveryOutcome;
  /** 发送记录查询失败 */
  sendEvidenceError?: boolean;
}
