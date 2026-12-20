/**
 * 登录后初始化消息服务：MQTT 订阅 + 铃铛角标。
 * 首页只需 mymessagebadge；列表由消息中心页拉取，避免进首页连打 list。
 */
import { useMessageStore } from '../../stores/message';
import { mqttClient, sanitizeAdminPushId } from './mqtt-client';
import { startJdy2BadgePoll, stopJdy2BadgePoll } from './jdy2-badge-poll';

/** 登录瞬间 connect + onConnected 会各触发一次；合并成短窗内一次，减轻 crontab 压力 */
const INBOX_REFRESH_DEBOUNCE_MS = 800;
/** 距上次列表拉取过近则跳过 MQTT 补拉，避免与消息中心 onMounted 叠成两次相同 list */
const INBOX_RELOAD_MIN_GAP_MS = 8_000;
let inboxRefreshTimer: ReturnType<typeof setTimeout> | null = null;
/** 当前会话绑定的用户，防止退出后旧定时器仍用旧 adminId 拉收件箱 */
let activeAdminId = '';

/** 退出/切号：取消待执行的收件箱刷新，避免串账号 */
export function disposeMessageService(): void {
  if (inboxRefreshTimer) {
    clearTimeout(inboxRefreshTimer);
    inboxRefreshTimer = null;
  }
  stopJdy2BadgePoll();
  activeAdminId = '';
}

export function initMessageService(userId: string, companyCid?: string | number | null): void {
  const adminId = sanitizeAdminPushId(userId);
  if (!adminId) return;

  disposeMessageService();
  activeAdminId = adminId;

  const messageStore = useMessageStore();
  messageStore.setMessageSession(adminId, companyCid);
  const refreshInbox = () => {
    if (inboxRefreshTimer) clearTimeout(inboxRefreshTimer);
    inboxRefreshTimer = setTimeout(() => {
      inboxRefreshTimer = null;
      if (activeAdminId !== adminId) return;
      // 任意页：铃铛只打 badge（1 次）
      messageStore.refreshServerBadge({ companyCid, refreshOrigins: false }).catch(() => undefined);
      // 未进过消息中心 / 正在拉 / 刚拉过：不叠 list（交给页面 onMounted）
      if (!messageStore.inboxLoaded || messageStore.inboxLoading) return;
      if (Date.now() - messageStore.lastInboxFetchAt < INBOX_RELOAD_MIN_GAP_MS) return;
      // 重连补拉当前筛选；不再扫侧栏三 origin
      messageStore
        .loadInboxFromServer({
          adminId,
          companyCid,
          refreshOrigins: false,
        })
        .catch(() => undefined);
    }, INBOX_REFRESH_DEBOUNCE_MS);
  };

  // 连上（含重连）刷新铃铛；列表仅在已进过收件箱时节流补拉
  mqttClient.onConnected(refreshInbox);
  mqttClient.connect(`admin/push/${adminId}`);
  refreshInbox();
  startJdy2BadgePoll(refreshInbox);
}

export {
  mqttClient,
  mqttRuntimeStatus,
  mqttRuntimeHint,
  type MqttRuntimeStatus,
} from './mqtt-client';
