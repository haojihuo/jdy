/**
 * 「某套系统的结构变了」这件事的跨标签页广播。
 *
 * AI 工作台是独立标签页打开的，用户一边在工作台里说「加个付款方式字段」，一边
 * 在另一个标签页里看着那套系统。改动同步进租户库之后，那个标签页拿的还是旧的
 * 栏目树和旧的侧栏菜单 —— 不广播的话他只能自己按 F5，而他并不知道该按。
 *
 * BroadcastChannel 不会把消息投给发送方自己，所以工作台那一页不会被自己的广播
 * 惊动（它本来就会重新载入一次）。老浏览器里 BroadcastChannel 不在，退回 localStorage
 * 的 storage 事件 —— 同一个 key 写两次相同的值不会触发事件，所以带上时间戳。
 */

const CHANNEL_NAME = 'cube:system-app';
const STORAGE_KEY = 'cube:system-app:changed';

export interface SystemAppChangedEvent {
  /** 变动的那套系统在租户库里的 system_apps.id */
  appId: number;
  /** 谁改的，目前只有 AI 工作台会广播 */
  source: 'ai-studio';
  at: number;
}

function supportsChannel(): boolean {
  return typeof BroadcastChannel === 'function';
}

export function broadcastSystemAppChanged(
  appId: number,
  source: SystemAppChangedEvent['source'] = 'ai-studio',
): void {
  if (!appId || appId <= 0) return;

  const payload: SystemAppChangedEvent = { appId, source, at: Date.now() };

  if (supportsChannel()) {
    const channel = new BroadcastChannel(CHANNEL_NAME);
    channel.postMessage(payload);
    channel.close();
    return;
  }

  try {
    localStorage.setItem(STORAGE_KEY, JSON.stringify(payload));
  } catch {
    // 隐私模式下写不了就算了：广播失败最坏的结果是用户自己刷新一次
  }
}

/** @returns 取消监听 */
export function onSystemAppChanged(handler: (event: SystemAppChangedEvent) => void): () => void {
  if (supportsChannel()) {
    const channel = new BroadcastChannel(CHANNEL_NAME);
    channel.onmessage = (event: MessageEvent<SystemAppChangedEvent>) => {
      if (event.data?.appId) handler(event.data);
    };

    return () => channel.close();
  }

  const onStorage = (event: StorageEvent) => {
    if (event.key !== STORAGE_KEY || !event.newValue) return;

    try {
      const payload = JSON.parse(event.newValue) as SystemAppChangedEvent;
      if (payload?.appId) handler(payload);
    } catch {
      // 广播内容坏了就当没收到
    }
  };

  window.addEventListener('storage', onStorage);

  return () => window.removeEventListener('storage', onStorage);
}
