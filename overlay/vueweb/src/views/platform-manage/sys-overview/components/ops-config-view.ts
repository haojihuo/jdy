/**
 * 平台后台 W4：功能配置总览的前端纯函数（不引 vue，node:test 可直接跑：npx tsx --test …/ops-config-view.test.ts）。
 * 页面只渲染接口给的字段；密钥项只显示「已配置 / 未配置」，接口本来也不给值。
 */
import type { OpsKey, OpsModule, OpsProbe, OpsSnapshot, OpsSnapshotState, OpsStatus } from '@/service/api/ops-config';

export type TagType = 'success' | 'warning' | 'danger' | 'info' | 'primary';

export const STATUS_META: Record<OpsStatus, { text: string; tag: TagType; dot: string; rank: number }> = {
  red: { text: '红', tag: 'danger', dot: '#f56c6c', rank: 0 },
  yellow: { text: '黄', tag: 'warning', dot: '#e6a23c', rank: 1 },
  unknown: { text: '未知', tag: 'warning', dot: '#909399', rank: 2 },
  green: { text: '绿', tag: 'success', dot: '#67c23a', rank: 3 },
  off: { text: '未启用', tag: 'info', dot: '#c0c4cc', rank: 4 },
  absent: { text: '未部署', tag: 'info', dot: '#c0c4cc', rank: 5 },
  na: { text: '不涉及', tag: 'info', dot: '#dcdfe6', rank: 6 },
};

export const STATUS_ORDER: OpsStatus[] = ['red', 'yellow', 'unknown', 'green', 'off', 'absent', 'na'];

export const KIND_TEXT: Record<OpsModule['kind'], string> = {
  env: '环境配置（SSH + 脚本）',
  db: '库配置（在线改）',
  code: '代码内置（发版）',
  excluded: '本页不涉及',
};

/** 快照整体不可信时的提示；ok 返回空串（fail-closed：除 ok 外一律当「状态未知」） */
export function snapshotStateText(s: Pick<OpsSnapshot, 'state' | 'age_seconds' | 'stale_after_seconds'> | null): string {
  if (!s) return '';
  const map: Record<OpsSnapshotState, string> = {
    ok: '',
    stale: `状态未知：快照已 ${Math.floor((s.age_seconds ?? 0) / 60)} 分钟没更新（超过 ${Math.floor(s.stale_after_seconds / 60)} 分钟按未知处理）。检查服务器 /etc/cron.d/jdy2-config-status 与 /opt/jdy2/logs/config-status.log`,
    missing: '状态未知：服务器上还没有状态快照（33-config-status.sh 没装或还没跑过）',
    unreadable: '状态未知：快照读不了（权限应为 640 root:nginx）',
    invalid: '状态未知：快照格式不对',
    scan_failed: '状态未知：快照没通过网关的密钥自检，已拒绝显示（看网关日志 jdy2_ops_config.snapshot_secret_hit）',
    secret_scan_failed: '状态未知：快照生成时自检发现密钥值，已拒绝写入（看 /opt/jdy2/logs/config-status.log 里命中的键名）',
  };
  return map[s.state] ?? '状态未知';
}

/** 依赖项的显示文字：密钥只说配没配；非密钥有白名单值就给值 */
export function keyText(k: OpsKey): string {
  if (k.state === 'MISSING') return '未配置';
  if (k.state === 'EMPTY') return '空';
  if (k.secret) return '已配置';
  if (k.value !== undefined) return k.value;
  if (k.value_invalid) return '已配置（值格式不在白名单，不显示）';
  return '已配置';
}

export function keyTag(k: OpsKey): TagType {
  return k.state === 'SET' ? 'success' : 'info';
}

export function probeText(p: OpsProbe): string {
  const parts: string[] = [];
  if (p.detail) parts.push(p.detail);
  if (p.ms !== null && p.ms !== undefined && p.code) parts.push(`${p.ms} ms`);
  return parts.join(' · ') || (p.ok === null ? '没有探测' : p.ok ? '正常' : '异常');
}

export function probeTag(p: OpsProbe): TagType {
  if (p.ok === null) return 'info';
  return p.ok ? 'success' : 'danger';
}

export function switchText(m: OpsModule): string {
  if (m.switch) return `${m.switch.label} ${m.switch.on}/${m.switch.total}`;
  if (m.enabled === true) return '开';
  if (m.enabled === false) return '关';
  return '—';
}

/** 「去配置」只认站内平台页路径；别的一律不做成链接 */
export function internalLink(link: string | null | undefined): string | null {
  return typeof link === 'string' && /^\/[a-z0-9/_-]{1,100}$/.test(link) ? link : null;
}

export function sortModules(mods: OpsModule[]): OpsModule[] {
  return [...mods].sort((a, b) => (STATUS_META[a.status]?.rank ?? 9) - (STATUS_META[b.status]?.rank ?? 9));
}

export interface ModuleFilter {
  group?: string;
  status?: OpsStatus | '';
  q?: string;
}

export function filterModules(mods: OpsModule[], f: ModuleFilter): OpsModule[] {
  const q = (f.q ?? '').trim().toLowerCase();
  return mods.filter((m) => {
    if (f.group && m.group !== f.group) return false;
    if (f.status && m.status !== f.status) return false;
    if (!q) return true;
    if (m.title.toLowerCase().includes(q) || m.id.includes(q)) return true;
    return m.keys.some((k) => k.key.toLowerCase().includes(q) || k.label.toLowerCase().includes(q));
  });
}

export function modulesForPage(s: OpsSnapshot | null, page: string): OpsModule[] {
  if (!s || s.state !== 'ok') return [];
  return s.modules.filter((m) => m.page === page);
}

export function summaryOf(s: OpsSnapshot | null): { status: OpsStatus; count: number }[] {
  if (!s) return [];
  return STATUS_ORDER.map((status) => ({ status, count: s.summary?.[status] ?? 0 })).filter((x) => x.count > 0);
}

/** 7 个只读通道页（A4 §2.1 C5）。module.page 由服务器上的登记表 config-registry.json 决定 */
export interface SysPageDef {
  key: string;
  routeKey: string;
  title: string;
  intro: string;
  localIcon: string;
}

export const SYS_PAGES: SysPageDef[] = [
  { key: 'sys-overview', routeKey: 'platform-manage_sys-overview', title: '功能开关与接入状态', localIcon: 'menu-basic-settings', intro: '每个模块的开关、依赖、健康状况一屏看全。' },
  { key: 'sys-channels', routeKey: 'platform-manage_sys-channels', title: '消息与通道', localIcon: 'menu-message-push', intro: '短信、邮件、站内信 / MQTT、微信小程序与开放平台。' },
  { key: 'sys-docs', routeKey: 'platform-manage_sys-docs', title: '文档与打印', localIcon: 'menu-cube', intro: '打印转 PDF（Gotenberg）、在线文档（WPS）、单据生成（docgen）。' },
  { key: 'sys-qr-h5', routeKey: 'platform-manage_sys-qr-h5', title: '二维码与移动 H5', localIcon: 'menu-qr-code', intro: '二维码服务与扫码后进入的移动 H5。' },
  { key: 'sys-storage', routeKey: 'platform-manage_sys-storage', title: '存储与备份', localIcon: 'menu-data-factory', intro: '上传守卫、配额、磁盘剩余，以及每晚备份与异地备份。' },
  { key: 'sys-domain', routeKey: 'platform-manage_sys-domain', title: '域名与证书', localIcon: 'menu-external-org', intro: '域名、HTTPS 证书到期、入口限速与嵌入策略。' },
  { key: 'sys-guards', routeKey: 'platform-manage_sys-guards', title: '安全强制开关', localIcon: 'menu-enterprise-audit', intro: '网关与服务间口令、平台路由、数据范围、计费与授权闸门等强制开关。' },
  { key: 'sys-growth', routeKey: 'platform-manage_sys-growth', title: '注册与推广', localIcon: 'menu-external-permission', intro: '注册模式、邀请码与推荐绑定、推广视频（帧印）。' },
];

export function getSysPage(key: string): SysPageDef | undefined {
  return SYS_PAGES.find((p) => p.key === key);
}

/** 「立即探测」后轮询：新快照的生成时间晚于点按钮的时间就算到了 */
export function probeArrived(s: OpsSnapshot | null, requestedAt: number): boolean {
  return !!s && typeof s.generated_ts === 'number' && s.generated_ts >= requestedAt;
}
