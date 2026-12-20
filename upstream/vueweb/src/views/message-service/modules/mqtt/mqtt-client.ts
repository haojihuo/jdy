import { type Ref, ref } from 'vue';
import mqtt, { type IClientOptions, type MqttClient as MqttJsClient } from 'mqtt';
import { handleMqttMessage } from './mqtt-handler';

/**
 * 浏览器站内信：WSS 订阅 `admin/push/{adminid}`（见 crontab apidoc MQTT 说明）。
 * TCP 1883 仅服务端；浏览器必须用 WebSocket。
 */
// jdy2-audit: Z-169 static env —— 只把这里列出的键打进产物（动态下标会把全部 VITE_* 整包带进去）
const JDY2_MQTT_ENV: Record<string, unknown> = {
  VITE_MQTT_ENABLED: import.meta.env.VITE_MQTT_ENABLED,
  VITE_MQTT_URL: import.meta.env.VITE_MQTT_URL,
};

function readEnv(key: string, fallback = ''): string {
  const value = JDY2_MQTT_ENV[key];
  return typeof value === 'string' ? value.trim() : fallback;
}

function isMqttEnabled(): boolean {
  const raw = readEnv('VITE_MQTT_ENABLED', 'false').toLowerCase();
  return raw === 'true' || raw === '1';
}

/** 仅开发环境打日志，线上控制台保持干净 */
function mqttDevLog(level: 'log' | 'warn' | 'error', ...args: unknown[]): void {
  if (!import.meta.env.DEV) return;
  // eslint-disable-next-line no-console
  console[level](...args);
}

/** 供铃铛 / 消息中心展示轻量状态，不弹骚扰 Toast */
export type MqttRuntimeStatus = 'disabled' | 'connecting' | 'connected' | 'error' | 'offline';

/** 未发起 connect 前不要显示 connecting（审查 P2-UX-01） */
export const mqttRuntimeStatus: Ref<MqttRuntimeStatus> = ref(
  isMqttEnabled() ? 'offline' : 'disabled',
);

function setMqttRuntimeStatus(next: MqttRuntimeStatus) {
  mqttRuntimeStatus.value = next;
}

export function mqttRuntimeHint(status: MqttRuntimeStatus = mqttRuntimeStatus.value): string {
  switch (status) {
    case 'disabled':
      return '新消息提醒未开启';
    case 'connecting':
      return '正在连接…';
    case 'connected':
      return '';
    case 'error':
      return '暂时无法接收新消息提醒，可稍后刷新重试';
    case 'offline':
      return '未连接，登录后将自动重试';
    default:
      return '';
  }
}

export const MQTT_CONFIG = {
  get enabled() {
    return isMqttEnabled();
  },
  get url() {
    // jdy2-audit: Z-170 mqtt url —— 不再回退到写死的外部地址；为空时 connect() 自己会跳过
    return readEnv('VITE_MQTT_URL');
  },
  get username() {
    // jdy2-audit: Z-005 mqtt username —— 共享订阅账号不进前端包（原因见 overlay/patches.d/70-frontend.mjs）
    return '';
  },
  get password() {
    // jdy2-audit: Z-005 mqtt password —— 同上，口令不进前端包
    return '';
  },
};

function createClientId(): string {
  return `message-service_${Date.now()}_${Math.random().toString(36).slice(2, 8)}`;
}

/** apidoc：adminid 仅字母、数字、下划线、连字符 */
export function sanitizeAdminPushId(userId: string): string {
  return userId.trim().replace(/[^a-zA-Z0-9_-]/g, '');
}

// jdy2-audit: R3-07 state —— 连续重连失败的次数；连上后清零
let jdy2MqttReconnects = 0;
const JDY2_MQTT_MAX_RECONNECTS = 6;
const JDY2_MQTT_BASE_PERIOD_MS = 5000;
const JDY2_MQTT_MAX_PERIOD_MS = 5 * 60 * 1000;

export class MqttClient {
  private client: MqttJsClient | null = null;
  private pendingTopic: string | null = null;
  private subscribedTopic: string | null = null;
  /** 连接成功（含重连）时回调；后写覆盖前写，避免重复 init 叠多层 */
  private onConnectedHook: (() => void) | null = null;

  onConnected(hook: () => void): void {
    this.onConnectedHook = hook;
  }

  connect(topic?: string): void {
    if (!MQTT_CONFIG.enabled) {
      setMqttRuntimeStatus('disabled');
      return;
    }
    if (!MQTT_CONFIG.url) {
      mqttDevLog('warn', '[mqtt] VITE_MQTT_URL 未配置，跳过连接');
      setMqttRuntimeStatus('error');
      return;
    }

    if (topic) {
      this.pendingTopic = topic;
    }

    if (this.client) {
      this.subscribePending();
      return;
    }

    setMqttRuntimeStatus('connecting');

    const options: IClientOptions = {
      clientId: createClientId(),
      reconnectPeriod: 5000,
      clean: true,
    };
    if (MQTT_CONFIG.username) options.username = MQTT_CONFIG.username;
    if (MQTT_CONFIG.password) options.password = MQTT_CONFIG.password;

    this.client = mqtt.connect(MQTT_CONFIG.url, options);
    jdy2MqttReconnects = 0; // jdy2-audit: R3-07 new client

    this.client.on('connect', () => {
      // jdy2-audit: R3-07 connected —— 连上了：失败计数清零，重连间隔恢复
      jdy2MqttReconnects = 0;
      if (this.client) this.client.options.reconnectPeriod = JDY2_MQTT_BASE_PERIOD_MS;
      mqttDevLog('log', '[mqtt] connected', MQTT_CONFIG.url);
      setMqttRuntimeStatus('connected');
      this.subscribePending();
      // 重连后补拉收件箱：MQTT qos0 离线会丢推送，站内信以列表接口为准
      try {
        this.onConnectedHook?.();
      } catch {
        /* ignore */
      }
    });

    this.client.on('reconnect', () => {
      // jdy2-audit: R3-07 backoff —— 退避 + 上限；到上限就彻底停，不再占连接（站内信由兜底轮询继续刷新）
      jdy2MqttReconnects += 1;
      if (this.client) {
        if (jdy2MqttReconnects > JDY2_MQTT_MAX_RECONNECTS) {
          this.client.end(true);
          this.client = null;
          this.subscribedTopic = null;
          setMqttRuntimeStatus('error');
          return;
        }
        this.client.options.reconnectPeriod = Math.min(
          JDY2_MQTT_BASE_PERIOD_MS * 2 ** jdy2MqttReconnects,
          JDY2_MQTT_MAX_PERIOD_MS,
        );
      }
      mqttDevLog('log', '[mqtt] reconnecting');
      setMqttRuntimeStatus('connecting');
    });

    this.client.on('error', (error) => {
      mqttDevLog('error', '[mqtt] error', error);
      setMqttRuntimeStatus('error');
    });

    this.client.on('offline', () => {
      mqttDevLog('log', '[mqtt] offline');
      setMqttRuntimeStatus('offline');
    });

    this.client.on('message', (receivedTopic, payload) => {
      handleMqttMessage(payload, receivedTopic, this.pendingTopic);
    });
  }

  disconnect(): void {
    this.pendingTopic = null;
    this.subscribedTopic = null;
    if (!this.client) {
      setMqttRuntimeStatus(MQTT_CONFIG.enabled ? 'offline' : 'disabled');
      return;
    }
    this.client.end(true);
    this.client = null;
    setMqttRuntimeStatus(MQTT_CONFIG.enabled ? 'offline' : 'disabled');
  }

  private subscribePending(): void {
    if (!this.client || !this.pendingTopic) return;
    const topic = this.pendingTopic;

    if (this.subscribedTopic && this.subscribedTopic !== topic) {
      this.client.unsubscribe(this.subscribedTopic, (err) => {
        if (err) mqttDevLog('warn', '[mqtt] unsubscribe failed', this.subscribedTopic, err);
      });
      this.subscribedTopic = null;
    }

    this.client.subscribe(topic, { qos: 0 }, (err) => {
      if (err) {
        mqttDevLog('error', '[mqtt] subscribe failed', topic, err);
        setMqttRuntimeStatus('error');
        return;
      }
      this.subscribedTopic = topic;
      mqttDevLog('log', '[mqtt] subscribed', topic);
    });
  }
}

export const mqttClient = new MqttClient();
