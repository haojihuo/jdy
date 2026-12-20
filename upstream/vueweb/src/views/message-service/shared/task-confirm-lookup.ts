/**
 * 用推送任务列表的 confirm 校正收件箱 needConfirm。
 * 收件箱行常缺 confirm 原文、只带 need_confirm 默认 true。
 */
import { fetchCompanyMessageTaskList } from '../api/company-message-task';
import { fetchMessageTaskDetail, fetchMessageTaskList } from '../api/message-task';
import type { MessageItem } from '../types/message';
import { resolveNeedConfirmFromFields } from './need-confirm';
import { normalizeMessageImagePosition, readMessageImagePosition } from './message-image-position';
import { applyPlatformPushScope } from './platform-push-scope';
import { parsePlatformPushTargetCompanies, parsePlatformSendtypeMeta } from './platform-sendtype';

type TaskLookupMeta = {
  types: string;
  confirm: string;
  sendcompany: string;
  sendcompanyids: string;
  sendtype: string;
  imageposition: string;
};

type ConfirmLookup = {
  byId: Map<string, TaskLookupMeta>;
  byTitle: Map<string, TaskLookupMeta[]>;
  at: number;
};

const TTL_MS = 60_000;
let companyCache: { cid: string; lookup: ConfirmLookup } | null = null;
let platformCache: ConfirmLookup | null = null;
const platformDetailCache = new Map<string, { meta: TaskLookupMeta | null; at: number }>();
const platformDetailPending = new Map<string, Promise<TaskLookupMeta | null>>();
let lookupGeneration = 0;

/** 退出或切换账号后不能沿用上一会话的任务接收范围。 */
export function clearTaskConfirmLookupCache(): void {
  lookupGeneration += 1;
  companyCache = null;
  platformCache = null;
  platformDetailCache.clear();
  platformDetailPending.clear();
}

function readTaskMeta(row: Record<string, unknown>): TaskLookupMeta {
  const types = String(row.types ?? row.type ?? '')
    .trim()
    .toLowerCase();
  return {
    types,
    confirm: String(row.confirm ?? '').trim(),
    sendcompany: String(row.sendcompany ?? row.sendCompany ?? '').trim(),
    sendcompanyids: String(row.sendcompanyids ?? row.sendCompanyIds ?? '').trim(),
    sendtype: String(row.sendtype ?? row.sendType ?? '').trim(),
    imageposition: readMessageImagePosition(row) || '',
  };
}

function buildLookup(rows: object[]): ConfirmLookup {
  const byId = new Map<string, TaskLookupMeta>();
  const byTitle = new Map<string, TaskLookupMeta[]>();
  for (const item of rows) {
    const row = item as Record<string, unknown>;
    const id = String(row.id ?? '').trim();
    const title = String(row.title ?? '').trim();
    const meta = readTaskMeta(row);
    if (id) byId.set(id, meta);
    if (title) {
      const list = byTitle.get(title) ?? [];
      list.push(meta);
      byTitle.set(title, list);
    }
  }
  return { byId, byTitle, at: Date.now() };
}

function lookupFresh(lookup: ConfirmLookup | null): boolean {
  return Boolean(lookup && Date.now() - lookup.at < TTL_MS);
}

async function loadCompanyLookup(cid: string): Promise<ConfirmLookup> {
  if (companyCache?.cid === cid && lookupFresh(companyCache.lookup)) {
    return companyCache.lookup;
  }
  const generation = lookupGeneration;
  const res = await fetchCompanyMessageTaskList();
  const list = !res.error && Array.isArray(res.data) ? res.data : [];
  const lookup = buildLookup(list);
  if (generation === lookupGeneration) companyCache = { cid, lookup };
  return lookup;
}

async function loadPlatformLookup(): Promise<ConfirmLookup> {
  if (lookupFresh(platformCache)) return platformCache as ConfirmLookup;
  const generation = lookupGeneration;
  const [pushRes, autoRes] = await Promise.all([
    fetchMessageTaskList('push'),
    fetchMessageTaskList('auto'),
  ]);
  const list = [
    ...(!pushRes.error && Array.isArray(pushRes.data) ? pushRes.data : []),
    ...(!autoRes.error && Array.isArray(autoRes.data) ? autoRes.data : []),
  ];
  const lookup = buildLookup(list);
  if (generation === lookupGeneration) platformCache = lookup;
  return lookup;
}

function hasResolvedPlatformScope(meta: TaskLookupMeta | undefined): boolean {
  if (!meta) return false;
  const scope = parsePlatformPushTargetCompanies(meta);
  return scope.allCompanies || scope.companyIds.length > 0;
}

/** 列表没有目标企业时，按明确的任务 ID 补详情；结果缓存，避免每次刷新都逐条请求。 */
function loadPlatformTaskDetailMeta(id: string): Promise<TaskLookupMeta | null> {
  const cached = platformDetailCache.get(id);
  if (cached && Date.now() - cached.at < TTL_MS) return Promise.resolve(cached.meta);
  const pending = platformDetailPending.get(id);
  if (pending) return pending;
  const generation = lookupGeneration;
  const request = fetchMessageTaskDetail(id)
    .then((res) => {
      const meta =
        !res.error && res.data
          ? readTaskMeta(res.data as unknown as Record<string, unknown>)
          : null;
      if (generation === lookupGeneration) platformDetailCache.set(id, { meta, at: Date.now() });
      return meta;
    })
    .catch(() => {
      if (generation === lookupGeneration) {
        platformDetailCache.set(id, { meta: null, at: Date.now() });
      }
      return null;
    })
    .finally(() => {
      if (platformDetailPending.get(id) === request) platformDetailPending.delete(id);
    });
  platformDetailPending.set(id, request);
  return request;
}

function resolveTaskMeta(lookup: ConfirmLookup, message: MessageItem): TaskLookupMeta | undefined {
  const taskId = String(message.taskMessageId || '').trim();
  // 已给出任务 ID 却查不到时，不用相同标题的另一任务猜目标企业。
  if (taskId) return lookup.byId.get(taskId);
  const title = String(message.title || '').trim();
  if (!title) return undefined;
  const metas = lookup.byTitle.get(title);
  if (!metas?.length) return undefined;
  if (metas.length === 1) return metas[0];
  return undefined;
}

function applyTaskMetaToInboxMessage(
  message: MessageItem,
  meta: TaskLookupMeta | undefined,
): MessageItem {
  if (!meta) return message;
  let next = message;
  const autoType = meta.types.toLowerCase();
  const isPackageAutoTask =
    autoType === 'auto' || autoType === 'package_expiry' || autoType === 'package_grace';
  // 到期/宽限规则的 sendcompany=all 是扫描范围，并非单条消息的广播范围。
  const isPlatformPushTask =
    !isPackageAutoTask &&
    (meta.types === 'push' ||
      Boolean(meta.sendcompany || meta.sendcompanyids) ||
      parsePlatformSendtypeMeta(meta.sendtype).kind === 'platform_push');
  if (isPlatformPushTask && (message.origin === 'platform' || message.recordCid === '0')) {
    const hasTaskScope = Boolean(meta.sendcompany || meta.sendcompanyids || meta.sendtype);
    next = applyPlatformPushScope(
      next,
      parsePlatformPushTargetCompanies({
        sendcompany: meta.sendcompany,
        sendcompanyids: meta.sendcompanyids,
        sendtype: meta.sendtype,
      }),
      hasTaskScope,
    );
  }
  const imagePosition = normalizeMessageImagePosition(meta.imageposition);
  if (!next.imagePosition && imagePosition) next = { ...next, imagePosition };
  if (!meta.confirm) return next;
  const needConfirm = resolveNeedConfirmFromFields({ confirm: meta.confirm });
  return needConfirm === next.needConfirm ? next : { ...next, needConfirm };
}

/**
 * 按任务配置覆盖收件箱 needConfirm，并补上平台推送的目标企业。
 */
export async function applyTaskConfirmToInboxMessages(
  messages: MessageItem[],
  options?: { companyCid?: string | number | null },
): Promise<MessageItem[]> {
  if (!messages.length) return messages;

  // 只有明确是平台条才去拉 Api.messagelist(push/auto)；企业消息不要误触发这两枪
  const needCompany = messages.some(
    (item) => item.origin === 'company' || (item.recordCid && item.recordCid !== '0'),
  );
  const needPlatform = messages.some(
    (item) => item.origin === 'platform' || item.recordCid === '0',
  );

  const cid = String(options?.companyCid ?? '').trim();
  const [companyLookup, platformLookup] = await Promise.all([
    needCompany && cid ? loadCompanyLookup(cid).catch(() => null) : Promise.resolve(null),
    needPlatform ? loadPlatformLookup().catch(() => null) : Promise.resolve(null),
  ]);

  const platformDetails = new Map<string, TaskLookupMeta | null>();
  if (needPlatform) {
    const missingIds = [
      ...new Set(
        messages
          .filter((message) => message.platformPushScopeRequired && message.taskMessageId)
          .map((message) => String(message.taskMessageId).trim())
          .filter((id) => id && !hasResolvedPlatformScope(platformLookup?.byId.get(id))),
      ),
    ];
    // 收件箱页最多 50 条；仅缺目标的任务才补详情，并限制并发，避免打满接口。
    const loadAt = async (index: number): Promise<void> => {
      const id = missingIds[index];
      if (!id) return;
      platformDetails.set(id, await loadPlatformTaskDetailMeta(id));
      await loadAt(index + 4);
    };
    const workers = Array.from({ length: Math.min(4, missingIds.length) }, (_, worker) =>
      loadAt(worker),
    );
    await Promise.all(workers);
  }

  return messages.map((message) => {
    const lookup =
      message.origin === 'platform' || message.recordCid === '0'
        ? platformLookup
        : (companyLookup ?? platformLookup);
    const taskId = String(message.taskMessageId || '').trim();
    const detailMeta =
      message.platformPushScopeRequired && taskId ? platformDetails.get(taskId) : null;
    const listMeta = lookup ? resolveTaskMeta(lookup, message) : undefined;
    return applyTaskMetaToInboxMessage(
      message,
      detailMeta && hasResolvedPlatformScope(detailMeta) ? detailMeta : listMeta,
    );
  });
}
