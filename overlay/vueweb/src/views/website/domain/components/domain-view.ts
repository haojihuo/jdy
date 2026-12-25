/**
 * 官网自有域名：企业端页面的纯函数（不引 vue / element，node:test 可直接跑）。
 */
export type TagType = 'success' | 'warning' | 'danger' | 'info' | 'primary';

const STATUS: Record<string, { text: string; type: TagType }> = {
  pending_txt: { text: '等你加验证记录', type: 'warning' },
  verified: { text: '已验证，等开通', type: 'primary' },
  cdn_creating: { text: '正在开通', type: 'primary' },
  pending_cname: { text: '等你加解析', type: 'warning' },
  cert_issuing: { text: '正在办证书', type: 'primary' },
  active: { text: '已生效', type: 'success' },
  failed: { text: '没成功', type: 'danger' },
  suspended: { text: '已停用', type: 'danger' },
  removing: { text: '正在解绑', type: 'info' },
  removed: { text: '已解绑', type: 'info' },
};

export function domainStatusMeta(status: string): { text: string; type: TagType } {
  return STATUS[status] ?? { text: status || '未知', type: 'info' };
}

/** 接口建议 15 秒拉一次；都稳定了就不拉。返回毫秒，0 = 不用 */
export function pollInterval(items: { status: string }[]): number {
  return items.some((d) => ['pending_txt', 'verified', 'cdn_creating', 'pending_cname', 'cert_issuing', 'removing'].includes(d.status)) ? 15_000 : 0;
}

/** 粘贴进来的网址 → 域名：去协议、路径、首尾空白和末尾的点。只做整理，不判断对错 */
export function tidyDomain(raw: string): string {
  return raw
    .trim()
    .replace(/^[a-z][a-z0-9+.-]*:\/\//i, '')
    .replace(/[/?#].*$/, '')
    .replace(/\.$/, '')
    .toLowerCase();
}

/** 前端先拦明显填错的；最终以后端为准 */
export function domainError(raw: string): string {
  const d = tidyDomain(raw);
  if (!d) return '请填写域名';
  if (/\s/.test(d)) return '域名里不能有空格';
  if (d.includes('*')) return '不支持带 * 的域名，请填具体的，例如 www.example.com';
  if (d.includes(':')) return '不要带端口号，只填域名';
  if (/^\d{1,3}(\.\d{1,3}){3}$/.test(d)) return '这是 IP 地址，请填域名，例如 www.example.com';
  if (!d.includes('.')) return '域名不完整，例如 www.example.com';
  if (d.length > 253 || d.split('.').some((p) => !p || p.length > 63 || p.startsWith('-') || p.endsWith('-'))) return '域名格式不对，请检查有没有多打或少打字符';
  if (!/^[\p{L}\p{N}.-]+$/u.test(d)) return '域名里有不能用的字符，请检查';
  return '';
}

/** 备案号：例如 京ICP备12345678号-1。只看格式，不代表核实 */
export function icpFormatError(raw: string): string {
  const s = raw.replace(/\s+/g, '');
  if (!s) return '请填写备案号';
  return /^\p{Script=Han}ICP(备|证)[A-Za-z0-9]{4,20}号(-\d{1,4})?$/iu.test(s) ? '' : '备案号格式不对，例如 京ICP备12345678号-1';
}

export function formatDay(v: string | null | undefined): string {
  if (!v) return '—';
  const d = new Date(v.includes('T') ? v : v.replace(' ', 'T'));
  if (Number.isNaN(d.getTime())) return v;
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`;
}

/** 去哪里加解析：只写不会错的大方向，菜单名可能随服务商改版变化 */
export const DNS_GUIDES: { key: string; name: string; steps: string[] }[] = [
  { key: 'aliyun', name: '阿里云（万网）', steps: ['用买域名的账号登录阿里云控制台', '搜索并打开「云解析 DNS」', '在域名列表里点你的域名，进入解析设置', '点「添加记录」，把上面的内容逐项粘贴进去，保存'] },
  { key: 'tencent', name: '腾讯云（DNSPod）', steps: ['用买域名的账号登录腾讯云控制台', '搜索并打开「云解析 DNS」或 DNSPod', '点你的域名，进入解析记录', '点「添加记录」，把上面的内容逐项粘贴进去，保存'] },
  { key: 'huawei', name: '华为云', steps: ['登录华为云控制台，打开「云解析服务 DNS」', '在公网域名里点你的域名', '点「添加记录集」，把上面的内容逐项填进去，保存'] },
  { key: 'other', name: '其他服务商 / 不知道在哪', steps: ['想一想域名是在哪里买的，登录那个网站', '找「域名管理」里的「解析」或「DNS」', '找不到就把这一页截图发给卖你域名的客服，说「请帮我加这条解析记录」'] },
];

/** 不能绑新域名时怎么说；feature_not_in_plan / quota_zero 给「看套餐」入口 */
export function closedText(reason: string | null, fallback: string | null): { title: string; tip: string; plan: boolean } {
  const m: Record<string, { title: string; tip: string; plan: boolean }> = {
    switch_off: { title: '自有域名功能还没开放', tip: '开放后就能在这里绑自己的域名。现在官网用平台地址一样能访问。', plan: false },
    platform_off: { title: '平台暂时关闭了自有域名', tip: '现在不能绑新域名。需要的话请联系平台客服。', plan: false },
    not_configured: { title: '平台还没准备好自有域名', tip: '平台正在配置，配好后就能绑。急用请联系平台客服。', plan: false },
    feature_not_in_plan: { title: '当前套餐不包含企业官网', tip: '升级套餐后就能绑自己的域名。', plan: true },
    quota_zero: { title: '当前套餐不能绑自有域名', tip: '升级套餐后就能绑自己的域名。', plan: true },
  };
  return m[reason ?? ''] ?? { title: fallback || '现在不能绑自有域名', tip: '需要的话请联系平台客服。', plan: false };
}

/** 出错后客户该做什么 */
export function errorAdvice(action: string, retryable: boolean): string {
  if (action === 'fix_dns') return '请按下面的内容检查解析，改好后点「立即检测」。';
  if (action === 'retry') return '点「重试」再来一次。';
  if (action === 'wait_platform') return '这一步要平台处理，你不用做什么。';
  if (action === 'contact') return '这一步你自己改不了，请联系平台客服，把上面的提示发给他们。';
  return retryable ? '点「重试」再来一次。' : '请联系平台客服，把上面的提示发给他们。';
}
