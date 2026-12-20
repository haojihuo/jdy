import { computed, ref } from 'vue';
import { defineStore } from 'pinia';
import {
  type MyMessageAttentionFilter,
  type MyMessageBadge,
  type MyMessageOriginFilter,
  fetchMyInboxMessages,
  fetchMyMessageBadge,
  fetchMyMessageList,
  fetchScopedOriginTotals,
  isMyMessageMutationSuccess,
  markMyMessagesConfirm,
  markMyMessagesRead,
  matchMessageOrigin,
} from '../api';
import { messageBelongsToCompanyInbox } from '../shared/inbox-company-filter';
import { type MessageItem, isMessageAttentionPending, isMessageSettled } from '../types/message';
import { clearTaskConfirmLookupCache } from '../shared/task-confirm-lookup';

export type InboxListQuery = {
  page: number;
  pageSize: number;
  origin: MyMessageOriginFilter;
  attention: MyMessageAttentionFilter;
  days?: number;
  keyword?: string;
};

const DEFAULT_QUERY: InboxListQuery = {
  page: 1,
  pageSize: 20,
  origin: 'all',
  attention: 'all',
};

/** 全部已读：按 unread_only 服务端分页拉取未读 id 的上限 */
const INBOX_MARK_ALL_MAX_PAGES = 40;
const INBOX_MARK_ALL_PAGE_SIZE = 50;

/** 未读 / 待确认页签：本地列表在 markread 后需按 attention 裁掉已处理行 */
function needsClientAttentionFilter(attention: MyMessageAttentionFilter): boolean {
  return attention === 'unread_only' || attention === 'pending_confirm';
}

function matchClientAttention(message: MessageItem, attention: MyMessageAttentionFilter): boolean {
  if (attention === 'unread_only') return !message.read;
  if (attention === 'pending_confirm') return Boolean(message.needConfirm && !message.confirmed);
  if (attention === 'unsettled') return !isMessageSettled(message);
  return true;
}

export const useMessageStore = defineStore('messageServiceMessage', () => {
  /** 当前页列表：Api.mymessagelist 单页 + 本会话 MQTT 增量（仅第 1 页合并） */
  const messages = ref<MessageItem[]>([]);
  const inboxLoading = ref(false);
  const inboxLoaded = ref(false);
  const inboxError = ref('');
  const inboxTotal = ref(0);
  const inboxQuery = ref<InboxListQuery>({ ...DEFAULT_QUERY });
  const originTotals = ref({ all: 0, platform: 0, company: 0 });
  /** 铃铛 / 全局：Api.mymessagebadge */
  const serverBadge = ref<MyMessageBadge | null>(null);
  /**
   * 消息中心页签红点：按左侧来源拆开（list total：unsettled / unread_only / pending_confirm）。
   * platform/company 为 null 表示尚未按来源拉取，UI 应回退全局 badge，避免切侧栏红点被置 0。
   */
  const originBadges = ref<{
    all: MyMessageBadge;
    platform: MyMessageBadge | null;
    company: MyMessageBadge | null;
  } | null>(null);
  let loadToken = 0;
  /** 最近一次发起收件箱拉取的时间戳；MQTT 重连用来避免与页面 onMounted 叠请求 */
  const lastInboxFetchAt = ref(0);
  let lastInboxContext: { adminId: string; companyCid?: string | number | null } = {
    adminId: '',
  };
  let messageSessionGeneration = 0;

  /** 登录时先确定企业，MQTT 可能早于消息中心页面加载。 */
  function setMessageSession(adminId: string, companyCid?: string | number | null): void {
    messageSessionGeneration += 1;
    lastInboxContext = { adminId, companyCid };
  }

  function getMessageSessionGeneration(): number {
    return messageSessionGeneration;
  }
  /** 本会话 MQTT 插入的 id（含稳定 recordid），刷新首页时合并，避免只靠 msg_ 前缀漏掉 */
  const mqttSessionIds = new Set<string>();

  function invalidateInboxScanCache(): void {
    // 兼容旧调用点；全量扫描缓存已移除
  }

  function emptyBadge(): MyMessageBadge {
    return { attention: 0, pendingConfirm: 0, unreadOnly: 0 };
  }

  function badgeFromMessages(items: MessageItem[]): MyMessageBadge {
    return {
      attention: items.filter(isMessageAttentionPending).length,
      pendingConfirm: items.filter((item) => item.needConfirm && !item.confirmed).length,
      unreadOnly: items.filter((item) => !item.read).length,
    };
  }

  async function loadCompleteScopedMessages(params: {
    companyCid?: string | number | null;
    days?: number;
    keyword?: string;
  }): Promise<MessageItem[] | null> {
    if (!Number(params.companyCid)) return null;
    const res = await fetchMyInboxMessages({
      companyCid: params.companyCid,
      page: 1,
      pageSize: 50,
      origin: 'all',
      attention: 'all',
      days: params.days,
      keyword: params.keyword,
      fullScan: true,
    });
    return res.scopedComplete ? res.messages : null;
  }

  function applyScopedOriginBadges(items: MessageItem[], allBadge: MyMessageBadge): void {
    originBadges.value = {
      all: allBadge,
      platform: badgeFromMessages(items.filter((item) => matchMessageOrigin(item, 'platform'))),
      company: badgeFromMessages(items.filter((item) => matchMessageOrigin(item, 'company'))),
    };
  }

  function applyGlobalBadge(badge: MyMessageBadge): void {
    serverBadge.value = badge;
    const prev = originBadges.value;
    originBadges.value = {
      all: badge,
      platform: prev?.platform ?? null,
      company: prev?.company ?? null,
    };
  }

  const badgeCount = computed(() => serverBadge.value?.attention ?? 0);

  const unreadCount = badgeCount;

  function applyBadgeDelta(delta: MyMessageBadge, message?: MessageItem): void {
    const clamp = (n: number) => Math.max(0, n);
    const prev = serverBadge.value ?? emptyBadge();
    serverBadge.value = {
      attention: clamp(prev.attention + delta.attention),
      pendingConfirm: clamp(prev.pendingConfirm + delta.pendingConfirm),
      unreadOnly: clamp(prev.unreadOnly + delta.unreadOnly),
    };
    const base = originBadges.value ?? { all: emptyBadge(), platform: null, company: null };
    const bump = (b: MyMessageBadge | null): MyMessageBadge => {
      const src = b ?? emptyBadge();
      return {
        attention: clamp(src.attention + delta.attention),
        pendingConfirm: clamp(src.pendingConfirm + delta.pendingConfirm),
        unreadOnly: clamp(src.unreadOnly + delta.unreadOnly),
      };
    };
    let originKey: 'platform' | 'company' | null = null;
    if (message) {
      if (matchMessageOrigin(message, 'platform')) originKey = 'platform';
      else if (matchMessageOrigin(message, 'company')) originKey = 'company';
    }
    // 分来源角标仅在已拉取过时扣/加，避免从 null 凭空造出「假 0」覆盖未加载态
    originBadges.value = {
      all: bump(base.all),
      platform:
        originKey === 'platform' && base.platform !== null ? bump(base.platform) : base.platform,
      company: originKey === 'company' && base.company !== null ? bump(base.company) : base.company,
    };
  }

  function bumpServerBadgeForNewMessage(message: MessageItem): void {
    if (!isMessageAttentionPending(message)) return;
    // 重算未完成时保留上一轮角标并可累加，避免清空后 MQTT 来了铃铛不涨
    applyBadgeDelta(
      {
        attention: 1,
        pendingConfirm: message.needConfirm && !message.confirmed ? 1 : 0,
        unreadOnly: message.read ? 0 : 1,
      },
      message,
    );
  }

  /** 已读/确认后立刻扣角标，不再干等 mymessagebadge 往返 */
  function optimisticBadgeAfterStateChange(
    message: MessageItem,
    prev: { read: boolean; confirmed: boolean },
    next: { read: boolean; confirmed: boolean },
  ): MyMessageBadge {
    const before: MessageItem = { ...message, read: prev.read, confirmed: prev.confirmed };
    const after: MessageItem = { ...message, read: next.read, confirmed: next.confirmed };
    const delta: MyMessageBadge = {
      attention: isMessageAttentionPending(before) && !isMessageAttentionPending(after) ? -1 : 0,
      pendingConfirm:
        Boolean(before.needConfirm && !before.confirmed) && !(after.needConfirm && !after.confirmed)
          ? -1
          : 0,
      unreadOnly: !before.read && after.read ? -1 : 0,
    };
    if (delta.attention || delta.pendingConfirm || delta.unreadOnly) {
      applyBadgeDelta(delta, message);
    }
    return delta;
  }

  function revertBadgeDelta(delta: MyMessageBadge, message: MessageItem): void {
    if (!delta.attention && !delta.pendingConfirm && !delta.unreadOnly) return;
    applyBadgeDelta(
      {
        attention: -delta.attention,
        pendingConfirm: -delta.pendingConfirm,
        unreadOnly: -delta.unreadOnly,
      },
      message,
    );
  }

  /** 套餐到期/宽限等：只进入目标企业收件箱（无归属不展示，防串公司） */
  function isMessageForCurrentCompany(message: MessageItem): boolean {
    return messageBelongsToCompanyInbox(message, lastInboxContext.companyCid);
  }

  function bumpOriginTotalsForInsert(message: MessageItem): void {
    if (matchMessageOrigin(message, 'platform')) {
      originTotals.value = {
        ...originTotals.value,
        platform: originTotals.value.platform + 1,
        all: originTotals.value.all + 1,
      };
      return;
    }
    if (matchMessageOrigin(message, 'company')) {
      originTotals.value = {
        ...originTotals.value,
        company: originTotals.value.company + 1,
        all: originTotals.value.all + 1,
      };
    }
  }

  /** 未读/待确认页签：已读或确认后从当前页移除，并扣减底栏 total */
  function pruneMessagesNotMatchingAttention(): void {
    const attention = inboxQuery.value.attention;
    if (!needsClientAttentionFilter(attention)) return;
    const before = messages.value.length;
    messages.value = messages.value.filter((item) => matchClientAttention(item, attention));
    const removed = before - messages.value.length;
    if (removed > 0) {
      inboxTotal.value = Math.max(0, inboxTotal.value - removed);
    }
  }

  function syncInboxTotalWithOriginsWhenAll(): void {
    const q = inboxQuery.value;
    if (q.origin === 'all' && q.attention === 'all' && originTotals.value.all > 0) {
      inboxTotal.value = originTotals.value.all;
    }
  }

  /** 当前筛选下是否应出现在列表（角标仍可更新） */
  function matchesInboxQuery(message: MessageItem): boolean {
    const q = inboxQuery.value;
    if (q.origin === 'platform' && !matchMessageOrigin(message, 'platform')) return false;
    if (q.origin === 'company' && !matchMessageOrigin(message, 'company')) return false;
    if (!matchClientAttention(message, q.attention)) return false;
    if (q.keyword?.trim()) {
      const kw = q.keyword.trim().toLowerCase();
      const hay = `${message.title}\n${message.content}\n${message.source || ''}`.toLowerCase();
      if (!hay.includes(kw)) return false;
    }
    if (q.days && q.days > 0) {
      const ms = Date.parse(message.sendTime);
      if (Number.isFinite(ms) && Date.now() - ms > q.days * 24 * 60 * 60 * 1000) return false;
    }
    return true;
  }

  function isLocalOnlyMessageId(id: string): boolean {
    return id.startsWith('msg_');
  }

  function upsertMessage(message: MessageItem): 'inserted' | 'updated' | 'skipped' {
    const index = messages.value.findIndex((item) => item.id === message.id);
    if (index >= 0) {
      const prev = messages.value[index];
      messages.value[index] = {
        ...prev,
        ...message,
        read: prev.read || message.read,
        confirmed: prev.confirmed || message.confirmed,
        // 以本次映射为准（列表已按任务 confirm 校正）；缺省 true 不再在 resolve 阶段抬档
        needConfirm: Boolean(message.needConfirm),
        taskMessageId: message.taskMessageId || prev.taskMessageId,
      };
      return 'updated';
    }

    // 仅无稳定 id 的本地条才按内容指纹去重；周期同文案合法多条不能丢
    if (isLocalOnlyMessageId(message.id)) {
      const fingerprint = `${message.title}\n${message.content}`;
      const nowMs = Date.parse(message.sendTime) || Date.now();
      const duplicate = messages.value.some((item) => {
        if (`${item.title}\n${item.content}` !== fingerprint) return false;
        const itemMs = Date.parse(item.sendTime) || 0;
        return Math.abs(nowMs - itemMs) <= 120_000;
      });
      if (duplicate) {
        return 'skipped';
      }
    }

    messages.value.unshift(message);
    return 'inserted';
  }

  /** MQTT 增量：列表仅在第 1 页且匹配筛选时插入；否则只更新角标 */
  function addMessage(message: MessageItem, sessionGeneration?: number): boolean {
    if (
      !lastInboxContext.adminId ||
      (sessionGeneration !== undefined && sessionGeneration !== messageSessionGeneration)
    ) {
      return false;
    }
    if (!isMessageForCurrentCompany(message)) return false;

    // 新消息使扫描缓存失效，避免切分类/全部已读仍用旧池
    invalidateInboxScanCache();

    const canShowInList = inboxQuery.value.page === 1 && matchesInboxQuery(message);
    if (!canShowInList) {
      bumpServerBadgeForNewMessage(message);
      return false;
    }

    const result = upsertMessage(message);
    if (result === 'inserted') {
      mqttSessionIds.add(message.id);
      bumpOriginTotalsForInsert(message);
      if (inboxQuery.value.origin === 'all' && inboxQuery.value.attention === 'all') {
        syncInboxTotalWithOriginsWhenAll();
      } else {
        inboxTotal.value += 1;
      }
      bumpServerBadgeForNewMessage(message);
    }
    return result === 'inserted';
  }

  function replaceInboxMessages(next: MessageItem[], mergeMqtt: boolean): void {
    for (const row of next) {
      mqttSessionIds.delete(row.id);
    }
    if (!mergeMqtt) {
      messages.value = next;
      return;
    }
    const mqttOnly = messages.value.filter(
      (item) =>
        !next.some((row) => row.id === item.id) &&
        (mqttSessionIds.has(item.id) || item.id.startsWith('msg_')),
    );
    const merged = [...next];
    for (const item of mqttOnly) {
      if (!merged.some((row) => row.id === item.id)) {
        merged.unshift(item);
      }
    }
    merged.sort((a, b) => (Date.parse(b.sendTime) || 0) - (Date.parse(a.sendTime) || 0));
    messages.value = merged;
  }

  async function readListTotalOnly(params: {
    origin: MyMessageOriginFilter;
    attention: MyMessageAttentionFilter;
    companyCid?: string | number | null;
    days?: number;
    keyword?: string;
  }): Promise<number> {
    const cid = params.companyCid;
    const res = await fetchMyMessageList({
      ...(cid && params.origin !== 'platform' ? { cid } : {}),
      page: 1,
      page_size: 1,
      origin: params.origin,
      attention: params.attention,
      ...(params.days && params.days > 0 ? { days: params.days } : {}),
      ...(params.keyword?.trim() ? { keyword: params.keyword.trim() } : {}),
    });
    if (res.error || !res.data) return 0;
    const total = Number(res.data.total);
    return Number.isFinite(total) ? total : 0;
  }

  async function fetchOriginScopedBadge(params: {
    origin: MyMessageOriginFilter;
    companyCid?: string | number | null;
    days?: number;
    keyword?: string;
  }): Promise<MyMessageBadge> {
    const [attention, pendingConfirm, unreadOnly] = await Promise.all([
      readListTotalOnly({ ...params, attention: 'unsettled' }),
      readListTotalOnly({ ...params, attention: 'pending_confirm' }),
      readListTotalOnly({ ...params, attention: 'unread_only' }),
    ]);
    return { attention, pendingConfirm, unreadOnly };
  }

  /**
   * 角标权威：默认只打 Api.mymessagebadge（1 次）。
   * 分来源页签红点按需拉（切到平台/企业时），首屏不再 6× page_size=1。
   */
  async function refreshOriginTabBadges(params: {
    token: number;
    companyCid?: string | number | null;
    days?: number;
    keyword?: string;
  }): Promise<void> {
    const scoped = await loadCompleteScopedMessages(params);
    if (params.token !== loadToken) return;
    if (scoped) {
      applyScopedOriginBadges(scoped, badgeFromMessages(scoped));
      return;
    }
    const [platform, company] = await Promise.all([
      fetchOriginScopedBadge({
        origin: 'platform',
        companyCid: params.companyCid,
        days: params.days,
        keyword: params.keyword,
      }),
      fetchOriginScopedBadge({
        origin: 'company',
        companyCid: params.companyCid,
        days: params.days,
        keyword: params.keyword,
      }),
    ]);
    if (params.token !== loadToken) return;
    originBadges.value = {
      all: serverBadge.value ?? emptyBadge(),
      platform,
      company,
    };
  }

  async function verifyCurrentCompanyBadge(params: {
    token: number;
    companyCid?: string | number | null;
    skip?: boolean;
  }): Promise<void> {
    if (params.skip || !(Number(params.companyCid) > 0)) return;
    const scoped = await loadCompleteScopedMessages({ companyCid: params.companyCid });
    if (params.token !== loadToken || !scoped) return;
    const verified = badgeFromMessages(scoped);
    applyGlobalBadge(verified);
    applyScopedOriginBadges(scoped, verified);
  }

  async function refreshServerBadge(options?: {
    token?: number;
    companyCid?: string | number | null;
    days?: number;
    keyword?: string;
    /** 列表响应里附带的全局 badge，可先灌上 */
    listBadge?: MyMessageBadge;
    /** 为 true 时额外刷平台+企业页签红点（默认 false，避免进页卡顿） */
    refreshOrigins?: boolean;
    /** 页面刚完成企业范围核对时避免重复拉取同一份列表。 */
    skipScopedCheck?: boolean;
  }): Promise<void> {
    const token = options?.token ?? loadToken;
    const companyCid = options?.companyCid ?? lastInboxContext.companyCid;
    const days = options?.days ?? inboxQuery.value.days;
    const keyword = options?.keyword ?? inboxQuery.value.keyword;
    const listBadge = options?.listBadge;

    if (listBadge) applyGlobalBadge(listBadge);

    const badgeRes = await fetchMyMessageBadge({ cid: companyCid });
    if (token !== loadToken) return;
    if (!badgeRes.error && badgeRes.data) applyGlobalBadge(badgeRes.data);
    else if (!serverBadge.value && listBadge) applyGlobalBadge(listBadge);

    await verifyCurrentCompanyBadge({ token, companyCid, skip: options?.skipScopedCheck });
    if (token !== loadToken) return;

    if (options?.refreshOrigins === true) {
      await refreshOriginTabBadges({ token, companyCid, days, keyword });
    }
  }

  /** 切到平台/企业侧栏时补齐该来源的未读/待确认红点（各 3 次 page_size=1） */
  async function ensureOriginFilterBadge(origin: MyMessageOriginFilter): Promise<void> {
    if (origin === 'all') return;
    // 不跟 loadToken：与 reloadInbox 并行时 token 会被抬高，否则永远写不进分来源角标
    const companyCid = lastInboxContext.companyCid;
    const days = inboxQuery.value.days;
    const keyword = inboxQuery.value.keyword;
    const scoped = await loadCompleteScopedMessages({ companyCid, days, keyword });
    if (scoped) {
      const next = badgeFromMessages(scoped.filter((item) => matchMessageOrigin(item, origin)));
      const base = originBadges.value ?? {
        all: serverBadge.value ?? emptyBadge(),
        platform: null,
        company: null,
      };
      originBadges.value = { ...base, [origin]: next };
      return;
    }
    const next = await fetchOriginScopedBadge({ origin, companyCid, days, keyword });
    const base = originBadges.value ?? {
      all: serverBadge.value ?? emptyBadge(),
      platform: null,
      company: null,
    };
    originBadges.value = {
      ...base,
      all: serverBadge.value ?? base.all,
      [origin]: next,
    };
  }

  /** 全部已读：按 unread_only 服务端分页收集未读 id */
  async function collectUnreadMessagesForMarkAll(params: {
    adminId: string;
    companyCid?: string | number | null;
    origin: MyMessageOriginFilter;
    days?: number;
    keyword?: string;
    token: number;
  }): Promise<{ items: MessageItem[]; finished: boolean; errors: string[] }> {
    const items: MessageItem[] = [];
    const seen = new Set<string>();
    const errors: string[] = [];
    /* eslint-disable no-await-in-loop -- 串行翻未读页 */
    for (let page = 1; page <= INBOX_MARK_ALL_MAX_PAGES; page += 1) {
      const res = await fetchMyInboxMessages({
        adminId: params.adminId,
        companyCid: params.companyCid,
        page,
        pageSize: INBOX_MARK_ALL_PAGE_SIZE,
        origin: params.origin,
        attention: 'unread_only',
        days: params.days,
        keyword: params.keyword,
      });
      if (params.token !== loadToken) {
        return { items, finished: false, errors };
      }
      if (res.errors.length) {
        errors.push(...res.errors);
        return { items, finished: false, errors };
      }
      for (const row of res.messages) {
        if (!row.read && !seen.has(row.id)) {
          seen.add(row.id);
          items.push(row);
        }
      }
      const rawCount = typeof res.rawCount === 'number' ? res.rawCount : res.messages.length;
      const apiTotal = typeof res.apiTotal === 'number' ? res.apiTotal : res.total;
      if (rawCount === 0) return { items, finished: true, errors };
      if (Number.isFinite(apiTotal) && page * INBOX_MARK_ALL_PAGE_SIZE >= apiTotal) {
        return { items, finished: true, errors };
      }
      if (rawCount < INBOX_MARK_ALL_PAGE_SIZE) return { items, finished: true, errors };
      if (page === INBOX_MARK_ALL_MAX_PAGES) {
        errors.push('未读较多，仅处理了部分消息，请稍后再次全部已读');
        return { items, finished: false, errors };
      }
    }
    /* eslint-enable no-await-in-loop */
    return { items, finished: false, errors };
  }

  function countOriginsFromMessages(items: MessageItem[]): {
    platform: number;
    company: number;
  } {
    let platform = 0;
    let company = 0;
    for (const item of items) {
      if (matchMessageOrigin(item, 'platform')) platform += 1;
      else if (matchMessageOrigin(item, 'company')) company += 1;
    }
    return { platform, company };
  }

  /** 侧栏 totals 失效时，用已加载收件箱本地归类，避免「全部有数、分类全 0」 */
  function syncOriginTotalsFromInbox(allFallback?: number, seed?: MessageItem[]): void {
    const items = seed?.length ? seed : messages.value;
    const counted = countOriginsFromMessages(items);
    if (counted.platform === 0 && counted.company === 0) return;
    originTotals.value = {
      all: allFallback && allFallback > 0 ? allFallback : items.length,
      platform: counted.platform,
      company: counted.company,
    };
  }

  function applyOriginCounts(
    all: number,
    counted: { platform: number; company: number },
    seedLen: number,
  ): void {
    // 信任接口 all；勿 Math.max(inboxTotal)——列表 total 常虚高会把侧栏从 52 抬到 59
    originTotals.value = {
      all: all > 0 ? all : seedLen,
      platform: counted.platform,
      company: counted.company,
    };
  }

  /** 接口 origin 未实现时：用本地种子 / 再拉一页 all 归类 */
  async function resolveOriginTotalsWhenApiBlank(params: {
    all: number;
    base: {
      companyCid?: string | number | null;
      attention: InboxListQuery['attention'];
      days?: number;
      keyword?: string;
    };
    localSeed: MessageItem[];
  }): Promise<boolean> {
    const { all, base, localSeed } = params;
    const fromSeed = countOriginsFromMessages(localSeed);
    if (fromSeed.platform > 0 || fromSeed.company > 0) {
      applyOriginCounts(all, fromSeed, localSeed.length);
      return true;
    }
    const pageRes = await fetchMyInboxMessages({
      ...base,
      page: 1,
      pageSize: Math.min(50, Math.max(all, 10)),
      origin: 'all',
    });
    const counted = countOriginsFromMessages(pageRes.messages);
    if (counted.platform > 0 || counted.company > 0) {
      originTotals.value = {
        all,
        platform: counted.platform,
        company: counted.company,
      };
      return true;
    }
    if (messages.value.length) {
      syncOriginTotalsFromInbox(all);
      return true;
    }
    originTotals.value = { all, platform: 0, company: 0 };
    return true;
  }

  function mergeApiOriginWithLocal(params: {
    all: number;
    platform: number;
    company: number;
    localSeed: MessageItem[];
  }): void {
    const { all, platform, company, localSeed } = params;
    let nextPlatform = platform;
    let nextCompany = company;
    if ((platform === 0 || company === 0) && localSeed.length) {
      const local = countOriginsFromMessages(localSeed);
      if (platform === 0 && local.platform > 0) nextPlatform = local.platform;
      if (company === 0 && local.company > 0) nextCompany = local.company;
    }
    const summed = nextPlatform + nextCompany;
    originTotals.value = {
      all: summed > 0 ? summed : all || localSeed.length,
      platform: nextPlatform,
      company: nextCompany,
    };
  }

  async function refreshOriginTotals(
    companyCid?: string | number | null,
    seedMessages?: MessageItem[],
  ): Promise<void> {
    // 侧栏三数必须与列表同一企业可见口径（attention=all，勿跟未读/待确认页签）。
    // 禁止再拉「不带企业过滤的平台 total」——那会把别家/不可见条算进侧栏（15 vs 列表 4/0）。
    const base = {
      companyCid,
      attention: 'all' as InboxListQuery['attention'],
      days: inboxQuery.value.days,
      keyword: inboxQuery.value.keyword,
    };
    const localSeed = seedMessages?.length ? seedMessages : messages.value;
    try {
      const { all, platform, company } = await fetchScopedOriginTotals(base);
      if (all > 0 && platform === 0 && company === 0) {
        await resolveOriginTotalsWhenApiBlank({ all, base, localSeed });
        return;
      }
      if (all === 0 && platform === 0 && company === 0 && localSeed.length) {
        syncOriginTotalsFromInbox(localSeed.length, localSeed);
        return;
      }
      mergeApiOriginWithLocal({ all, platform, company, localSeed });
      if (
        originTotals.value.platform === 0 &&
        originTotals.value.company === 0 &&
        localSeed.length
      ) {
        syncOriginTotalsFromInbox(all || localSeed.length, localSeed);
      }
    } catch {
      if (localSeed.length) {
        syncOriginTotalsFromInbox(localSeed.length, localSeed);
      }
    }
  }

  /** 后端 origin 筛选未生效时：空列表则拉 all 再本地过滤 */
  async function resolveOriginFilterFallback(params: {
    adminId: string;
    companyCid?: string | number | null;
    query: InboxListQuery;
    pageRes: { messages: MessageItem[]; total: number };
    token: number;
  }): Promise<{ messages: MessageItem[]; total: number }> {
    const { adminId, companyCid, query: q, pageRes, token } = params;
    let listMessages = pageRes.messages;
    let listTotal = pageRes.total;
    if (
      (q.origin === 'platform' || q.origin === 'company') &&
      listMessages.length === 0 &&
      listTotal === 0
    ) {
      const origin = q.origin;
      const allRes = await fetchMyInboxMessages({
        adminId,
        companyCid,
        page: 1,
        pageSize: 50,
        origin: 'all',
        attention: q.attention,
        days: q.days,
        keyword: q.keyword,
      });
      if (token !== loadToken) return { messages: listMessages, total: listTotal };
      const filtered = allRes.messages.filter((item) => matchMessageOrigin(item, origin));
      if (filtered.length > 0 || allRes.messages.length > 0) {
        listMessages = filtered;
        listTotal = filtered.length;
      }
    }
    return { messages: listMessages, total: listTotal };
  }

  async function fetchInboxPageBundle(params: {
    adminId: string;
    companyCid?: string | number | null;
    query: InboxListQuery;
    token: number;
  }) {
    const { adminId, companyCid, query: q, token } = params;
    const pageRes = await fetchMyInboxMessages({
      adminId,
      companyCid,
      page: q.page,
      pageSize: q.pageSize,
      origin: q.origin,
      attention: q.attention,
      days: q.days,
      keyword: q.keyword,
    }).then((res) => ({
      ...res,
      collectedForOrigin: [] as MessageItem[],
      collectedTotal: 0,
    }));
    if (token !== loadToken) return null;

    let fallback = await resolveOriginFilterFallback({
      adminId,
      companyCid,
      query: q,
      pageRes,
      token,
    });
    if (token !== loadToken) return null;

    // 服务端分页：本页再按来源收紧（防接口 origin 串条）；总数仍用侧栏 scoped total
    if ((q.origin === 'platform' || q.origin === 'company') && fallback.messages.length) {
      const origin = q.origin;
      const filtered = fallback.messages.filter((item) => matchMessageOrigin(item, origin));
      if (filtered.length !== fallback.messages.length) {
        fallback = { messages: filtered, total: fallback.total };
      }
    }

    return { pageRes, fallback, useClientFilter: false };
  }

  /** 底栏「共 N 条」与侧栏当前分类同一套 scoped total */
  function applyScopedInboxTotal(query: InboxListQuery, fallbackTotal: number): void {
    if (query.attention !== 'all' || query.keyword?.trim()) {
      inboxTotal.value = fallbackTotal;
      return;
    }
    if (query.origin === 'platform') {
      inboxTotal.value = originTotals.value.platform;
    } else if (query.origin === 'company') {
      inboxTotal.value = originTotals.value.company;
    } else if (originTotals.value.all > 0) {
      inboxTotal.value = originTotals.value.all;
    } else {
      inboxTotal.value = fallbackTotal;
    }
    syncInboxTotalWithOriginsWhenAll();
  }

  async function resolveVerifiedInboxSummary(params: {
    adminId: string;
    companyCid?: string | number | null;
    query: InboxListQuery;
    pageRes: {
      scopedComplete?: boolean;
      scopedBadge?: MyMessageBadge;
      rawCount?: number;
    };
    visibleMessages: MessageItem[];
  }): Promise<{ badge?: MyMessageBadge; messages?: MessageItem[] }> {
    const { query: q, pageRes } = params;
    if (q.keyword?.trim() || q.days) return {};
    if (
      q.origin === 'all' &&
      q.attention === 'all' &&
      pageRes.scopedComplete &&
      pageRes.scopedBadge
    ) {
      return { badge: pageRes.scopedBadge, messages: params.visibleMessages };
    }
    if (
      q.page !== 1 ||
      !pageRes.scopedComplete ||
      !pageRes.rawCount ||
      params.visibleMessages.length
    ) {
      return {};
    }
    // 未读页为空而服务端原始记录非空：查完整的小范围列表复核，绝不按单页猜全局红点。
    const allRes = await fetchMyInboxMessages({
      adminId: params.adminId,
      companyCid: params.companyCid,
      page: 1,
      pageSize: 50,
      origin: 'all',
      attention: 'all',
      fullScan: true,
    });
    return allRes.scopedComplete && allRes.scopedBadge
      ? { badge: allRes.scopedBadge, messages: allRes.messages }
      : {};
  }

  async function refreshInboxBadge(params: {
    token: number;
    companyCid?: string | number | null;
    query: InboxListQuery;
    listBadge?: MyMessageBadge;
    shouldRefreshOrigins: boolean;
    verifiedBadge?: MyMessageBadge;
  }): Promise<void> {
    const { token, companyCid, query: q } = params;
    if (params.shouldRefreshOrigins || !serverBadge.value) {
      await refreshServerBadge({
        token,
        companyCid,
        days: q.days,
        keyword: q.keyword,
        listBadge: params.listBadge,
        refreshOrigins: false,
        skipScopedCheck: Boolean(params.verifiedBadge),
      });
    } else if (params.listBadge) {
      applyGlobalBadge(params.listBadge);
    }
    if (params.verifiedBadge && token === loadToken) applyGlobalBadge(params.verifiedBadge);
  }

  async function finalizeInboxTotalsAndBadge(params: {
    adminId: string;
    companyCid?: string | number | null;
    token: number;
    query: InboxListQuery;
    refreshOrigins?: boolean;
    pageRes: {
      messages: MessageItem[];
      total: number;
      errors: string[];
      badge?: MyMessageBadge;
      scopedComplete?: boolean;
      scopedBadge?: MyMessageBadge;
      rawCount?: number;
      collectedForOrigin: MessageItem[];
      collectedTotal: number;
    };
    fallback: { messages: MessageItem[]; total: number };
    useClientFilter: boolean;
  }): Promise<boolean> {
    const { companyCid, token, query: q, pageRes, fallback } = params;
    replaceInboxMessages(fallback.messages, q.page === 1);
    inboxLoaded.value = true;
    if (pageRes.errors.length) {
      inboxError.value = pageRes.errors.join('；');
    }

    const shouldRefreshOrigins =
      params.refreshOrigins === true ||
      (params.refreshOrigins !== false && q.page === 1 && !q.keyword?.trim());

    if (shouldRefreshOrigins) {
      await refreshOriginTotals(companyCid, fallback.messages);
      if (token !== loadToken) return false;
    }

    const verified = await resolveVerifiedInboxSummary({
      adminId: params.adminId,
      companyCid,
      query: q,
      pageRes,
      visibleMessages: fallback.messages,
    });
    if (token !== loadToken) return false;
    if (verified.messages) {
      const counted = countOriginsFromMessages(verified.messages);
      originTotals.value = { all: verified.messages.length, ...counted };
    }

    applyScopedInboxTotal(q, fallback.total);
    if (token === loadToken) inboxLoading.value = false;

    await refreshInboxBadge({
      token,
      companyCid,
      query: q,
      listBadge: pageRes.badge,
      shouldRefreshOrigins,
      verifiedBadge: verified.badge,
    });
    return token === loadToken && pageRes.errors.length === 0;
  }

  async function loadInboxFromServer(options: {
    adminId: string;
    companyCid?: string | number | null;
    query?: Partial<InboxListQuery>;
    /** 是否同步侧栏来源 total（略增请求，默认仅首页且无 keyword 时） */
    refreshOrigins?: boolean;
  }): Promise<boolean> {
    const adminId = options.adminId.trim();
    if (!adminId) {
      inboxError.value = '未登录用户，无法拉取收件箱';
      return false;
    }

    lastInboxContext = { adminId, companyCid: options.companyCid };

    if (options.query) {
      inboxQuery.value = {
        ...inboxQuery.value,
        ...options.query,
        page: Math.max(1, options.query.page ?? inboxQuery.value.page),
        pageSize: Math.max(10, Math.min(options.query.pageSize ?? inboxQuery.value.pageSize, 50)),
      };
    }

    loadToken += 1;
    const token = loadToken;
    inboxLoading.value = true;
    inboxError.value = '';
    lastInboxFetchAt.value = Date.now();
    const q = inboxQuery.value;

    try {
      const bundle = await fetchInboxPageBundle({
        adminId,
        companyCid: options.companyCid,
        query: q,
        token,
      });
      if (!bundle) return false;
      return finalizeInboxTotalsAndBadge({
        adminId,
        companyCid: options.companyCid,
        token,
        query: q,
        refreshOrigins: options.refreshOrigins,
        ...bundle,
      });
    } catch (error) {
      if (token !== loadToken) return false;
      inboxError.value = error instanceof Error ? error.message : '收件箱加载失败';
      return false;
    } finally {
      if (token === loadToken) inboxLoading.value = false;
    }
  }

  async function markRead(id: string): Promise<boolean> {
    const item = messages.value.find((message) => message.id === id);
    if (!item) return false;
    if (item.read) return true;

    const prev = { read: item.read, confirmed: item.confirmed };
    // 先乐观已读 + 扣角标，详情/铃铛立刻跟上；失败再回滚
    item.read = true;
    const badgeDelta = optimisticBadgeAfterStateChange(item, prev, {
      read: true,
      confirmed: prev.confirmed,
    });

    if (isLocalOnlyMessageId(id)) {
      invalidateInboxScanCache();
      pruneMessagesNotMatchingAttention();
      return true;
    }

    const res = await markMyMessagesRead([id]);
    if (res.error || !isMyMessageMutationSuccess(res.data)) {
      item.read = false;
      revertBadgeDelta(badgeDelta, item);
      return false;
    }
    invalidateInboxScanCache();
    pruneMessagesNotMatchingAttention();
    // 后台校准即可，勿挡住 UI
    refreshServerBadge({ refreshOrigins: false }).catch(() => undefined);
    return true;
  }

  async function markConfirmed(id: string): Promise<boolean> {
    const item = messages.value.find((message) => message.id === id);
    if (!item) return false;
    if (item.confirmed && item.read) return true;

    const prev = { read: item.read, confirmed: item.confirmed };
    item.read = true;
    item.confirmed = true;
    const badgeDelta = optimisticBadgeAfterStateChange(item, prev, {
      read: true,
      confirmed: true,
    });

    if (isLocalOnlyMessageId(id)) {
      invalidateInboxScanCache();
      pruneMessagesNotMatchingAttention();
      return true;
    }

    const res = await markMyMessagesConfirm([id]);
    if (res.error || !isMyMessageMutationSuccess(res.data)) {
      item.read = prev.read;
      item.confirmed = prev.confirmed;
      revertBadgeDelta(badgeDelta, item);
      return false;
    }
    invalidateInboxScanCache();
    pruneMessagesNotMatchingAttention();
    refreshServerBadge({ refreshOrigins: false }).catch(() => undefined);
    return true;
  }

  /**
   * 全部已读：当前左侧分类 + 时间/关键字筛选范围内跨页未读（不代替确认已读）。
   * 未读 id 走 attention=unread_only 服务端分页，不再全量扫 all。
   */
  async function markAllRead(): Promise<{ ok: number; fail: number; incomplete?: boolean }> {
    const adminId = lastInboxContext.adminId.trim();
    if (!adminId) return { ok: 0, fail: 0 };

    const token = loadToken;
    const q = inboxQuery.value;
    const collected = await collectUnreadMessagesForMarkAll({
      adminId,
      companyCid: lastInboxContext.companyCid,
      origin: q.origin,
      days: q.days,
      keyword: q.keyword,
      token,
    });
    if (token !== loadToken) return { ok: 0, fail: 0 };

    if (!collected.finished && collected.errors.length) {
      inboxError.value = collected.errors.join('；');
    }

    const targets = collected.items;
    if (!targets.length) return { ok: 0, fail: 0, incomplete: !collected.finished };

    const mqttOnly = targets.filter((message) => isLocalOnlyMessageId(message.id));
    const persisted = targets.filter((message) => !isLocalOnlyMessageId(message.id));

    for (const message of mqttOnly) {
      message.read = true;
    }

    let markedPersisted = 0;
    const chunkSize = 50;
    /* eslint-disable no-await-in-loop -- 分批 markread */
    for (let i = 0; i < persisted.length; i += chunkSize) {
      const chunk = persisted.slice(i, i + chunkSize);
      const res = await markMyMessagesRead(chunk.map((message) => message.id));
      if (res.error || !isMyMessageMutationSuccess(res.data)) {
        await refreshServerBadge({ refreshOrigins: false });
        return { ok: mqttOnly.length + markedPersisted, fail: persisted.length - markedPersisted };
      }
      for (const message of chunk) {
        message.read = true;
      }
      markedPersisted += chunk.length;
    }
    /* eslint-enable no-await-in-loop */

    const markedIds = new Set(targets.map((item) => item.id));
    for (const message of messages.value) {
      if (markedIds.has(message.id)) message.read = true;
    }

    pruneMessagesNotMatchingAttention();
    await refreshServerBadge({ refreshOrigins: false });
    return { ok: mqttOnly.length + markedPersisted, fail: 0, incomplete: !collected.finished };
  }

  function clearMessages(): void {
    loadToken += 1;
    messages.value = [];
    inboxLoaded.value = false;
    inboxError.value = '';
    inboxTotal.value = 0;
    inboxQuery.value = { ...DEFAULT_QUERY };
    originTotals.value = { all: 0, platform: 0, company: 0 };
    serverBadge.value = null;
    originBadges.value = null;
    invalidateInboxScanCache();
    mqttSessionIds.clear();
    lastInboxContext = { adminId: '' };
    messageSessionGeneration += 1;
    clearTaskConfirmLookupCache();
  }

  return {
    messages,
    inboxLoading,
    inboxLoaded,
    lastInboxFetchAt,
    inboxError,
    inboxTotal,
    inboxQuery,
    originTotals,
    serverBadge,
    originBadges,
    badgeCount,
    unreadCount,
    isMessageSettled,
    addMessage,
    getMessageSessionGeneration,
    setMessageSession,
    upsertMessage,
    loadInboxFromServer,
    ensureOriginFilterBadge,
    markRead,
    markConfirmed,
    markAllRead,
    clearMessages,
    refreshServerBadge,
  };
});
