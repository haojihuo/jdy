import { pickTaskMessageIdFromRow, resolveNeedConfirmFromRow } from '../../shared/need-confirm';
import {
  applyPlatformPushScope,
  parsePlatformPushScopeFromRow,
  requiresPlatformPushScope,
} from '../../shared/platform-push-scope';
import { collectPushLevelCandidates, resolvePushLevel } from '../../shared/push-level';
import { applyTaskConfirmToInboxMessages } from '../../shared/task-confirm-lookup';
import { readMessageImagePosition } from '../../shared/message-image-position';
import { normalizeAutoTemplateContent } from '../../api/auto-message';
import { useMessageStore } from '../../stores/message';
import type { MessageItem } from '../../types/message';
import { showNotification } from '../notification/notification';

function createMessageId(): string {
  return `msg_${Date.now()}_${Math.random().toString(36).slice(2, 9)}`;
}

function pickString(value: unknown): string | undefined {
  if (typeof value === 'string' && value.trim()) {
    return value.trim();
  }

  if (typeof value === 'number' && Number.isFinite(value)) {
    return String(value);
  }

  return undefined;
}

function decodePayload(payload: unknown): string {
  if (typeof payload === 'string') {
    return payload.trim();
  }

  if (payload instanceof Uint8Array) {
    return new TextDecoder().decode(payload).trim();
  }

  if (payload && typeof payload === 'object' && 'toString' in payload) {
    return String(payload).trim();
  }

  return '';
}

function parsePayload(payload: unknown): Record<string, unknown> | null {
  const text = decodePayload(payload);
  if (!text) return null;

  try {
    const parsed: unknown = JSON.parse(text);
    if (typeof parsed === 'object' && parsed !== null && !Array.isArray(parsed)) {
      return parsed as Record<string, unknown>;
    }
  } catch {
    // publish.php 可能直接推纯文本正文
  }

  return null;
}

function isPackageAutoToken(value: string): boolean {
  return value === 'package_expiry' || value === 'package_grace';
}

function looksLikePlatformPackagePush(title: string, content: string): boolean {
  return (
    /套餐(到期|宽限)/.test(title) ||
    /【津点云平台】/.test(content) ||
    /套餐(即将到期|已进入宽限)/.test(content)
  );
}

function originFromCid(cid: string | undefined): MessageItem['origin'] {
  if (cid && cid !== '0') return 'company';
  if (cid === '0') return 'platform';
  return undefined;
}

function originFromSource(source: string): MessageItem['origin'] {
  if (source.includes('平台')) return 'platform';
  if (source.includes('企业')) return 'company';
  return undefined;
}

function pickMqttTypes(data: Record<string, unknown>): string {
  return (pickString(data.types) || pickString(data.type) || '').toLowerCase();
}

function pickMqttAutotypes(data: Record<string, unknown>): string {
  return (
    pickString(data.autotypes) ||
    pickString(data.autoTypes) ||
    pickString(data.autotype) ||
    ''
  ).toLowerCase();
}

function resolveMqttOrigin(data: Record<string, unknown>): MessageItem['origin'] {
  const originRaw = (pickString(data.origin) || '').toLowerCase();
  if (originRaw === 'platform' || originRaw === 'company') return originRaw;
  // 平台自动推送执行时 cid 常为企业 ID，仍归平台分类
  if (isPackageAutoToken(pickMqttAutotypes(data))) return 'platform';
  const types = pickMqttTypes(data);
  if (isPackageAutoToken(types) || types === 'push') return 'platform';
  if (types === 'data' || types === 'form') return 'company';
  if (
    types === 'auto' &&
    looksLikePlatformPackagePush(pickString(data.title) || '', pickString(data.content) || '')
  ) {
    return 'platform';
  }
  return (
    originFromCid(pickString(data.cid) || pickString(data.company_id)) ??
    originFromSource(pickString(data.source) || '')
  );
}

function resolveMqttSource(data: Record<string, unknown>, origin: MessageItem['origin']): string {
  const explicit = pickString(data.source);
  if (explicit) return explicit;
  if (origin === 'platform') return '平台推送';
  if (origin === 'company') return '企业推送';
  return '站内信';
}

function pickStableRecordId(data: Record<string, unknown>): string | undefined {
  return (
    pickString(data.recordid) ??
    pickString(data.recordId) ??
    pickString(data.id) ??
    pickString(data.event_id) ??
    pickString(data.eventId) ??
    pickString(data.message_id) ??
    pickString(data.messageId)
  );
}

function isMqttPackageAuto(data: Record<string, unknown>, title: string): boolean {
  const autotypes = (
    pickString(data.autotypes) ||
    pickString(data.autoTypes) ||
    pickString(data.autotype) ||
    ''
  ).toLowerCase();
  if (autotypes === 'package_expiry' || autotypes === 'package_grace') return true;
  return title === '套餐到期提醒' || title === '套餐宽限提醒';
}

function resolveMqttRecordCid(
  data: Record<string, unknown>,
  stableId: string | undefined,
): string | undefined {
  const cid =
    pickString(data.cid) ||
    pickString(data.company_id) ||
    pickString(data.companyId) ||
    pickString(data.enterprise_id) ||
    pickString(data.enterpriseId) ||
    pickString(data.target_cid) ||
    pickString(data.targetCid);
  if (cid && cid !== '0') return cid;
  const m = /^(\d+)[_-]/.exec(stableId ?? '');
  return m?.[1] && m[1] !== '0' ? m[1] : undefined;
}

function buildMqttStructuredMessage(
  data: Record<string, unknown>,
  text: string,
  now: string,
): MessageItem {
  const stableId = pickStableRecordId(data);
  if (!stableId && import.meta.env.DEV) {
    // eslint-disable-next-line no-console -- 开发期排查 MQTT 缺 id
    console.warn('[mqtt] payload 缺少 recordid/id，将用内容指纹去重', data);
  }

  const origin = resolveMqttOrigin(data);
  const title = pickString(data.title) ?? '新消息';
  const rawContent = pickString(data.content) ?? text;
  const isPackageAuto = isMqttPackageAuto(data, title);
  const content =
    isPackageAuto || /\{\{|\}\}|24\s*小时未确认|未确认处理/.test(rawContent)
      ? normalizeAutoTemplateContent(rawContent) || rawContent
      : rawContent;

  const item: MessageItem = {
    id: stableId ?? createMessageId(),
    type: pickString(data.type) ?? 'system',
    title,
    content,
    source: resolveMqttSource(data, origin),
    origin,
    level: resolvePushLevel(...collectPushLevelCandidates(data)),
    imageUrl: pickString(data.imageUrl) ?? pickString(data.image),
    imagePosition: readMessageImagePosition(data),
    read: false,
    needConfirm: isPackageAuto ? false : resolveNeedConfirmFromRow(data),
    confirmed: false,
    sendTime: pickString(data.sendTime) ?? pickString(data.createdAt) ?? now,
    actionUrl:
      pickString(data.actionUrl) ||
      pickString(data.action_url) ||
      pickString(data.sendurl) ||
      undefined,
    recordCid: resolveMqttRecordCid(data, stableId),
    taskMessageId: pickTaskMessageIdFromRow(data) || undefined,
    platformPushScopeRequired: requiresPlatformPushScope(data, origin),
  };
  return item.platformPushScopeRequired
    ? applyPlatformPushScope(item, parsePlatformPushScopeFromRow(data))
    : item;
}

function toMessageItem(payload: unknown): MessageItem | null {
  const text = decodePayload(payload);
  if (!text) return null;

  const data = parsePayload(payload);
  const now = new Date().toISOString();

  if (!data) {
    return {
      id: createMessageId(),
      type: 'system',
      title: '新消息',
      content: text,
      source: '站内信',
      level: 'normal',
      read: false,
      needConfirm: false,
      confirmed: false,
      sendTime: now,
    };
  }

  return buildMqttStructuredMessage(data, text, now);
}

/**
 * @param topic 实际收到的主题；若传入 expectedTopic 则必须一致，否则丢弃（审查 P1-TOPIC）
 */
export function handleMqttMessage(
  payload: unknown,
  topic?: string,
  expectedTopic?: string | null,
): void {
  if (expectedTopic && topic && topic !== expectedTopic) {
    if (import.meta.env.DEV) {
      // eslint-disable-next-line no-console -- 开发期排查错主题
      console.warn('[mqtt] 忽略非本订阅主题的消息', { topic, expectedTopic });
    }
    return;
  }

  const message = toMessageItem(payload);
  if (!message) return;

  const messageStore = useMessageStore();
  const sessionGeneration = messageStore.getMessageSessionGeneration();
  const deliver = (next: MessageItem) => {
    const added = messageStore.addMessage(next, sessionGeneration);
    if (added) showNotification(next);
  };

  // 先按任务补目标企业，再入当前登录企业收件箱，避免 A 的指定推送弹到 B
  applyTaskConfirmToInboxMessages([message])
    .then((rows) => deliver(rows[0] || message))
    .catch(() => deliver(message));
}
