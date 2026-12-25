import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { isUserFacingText } from '@/utils/jdy2-error-message';
import { getAuthorization } from '../request/shared';

/**
 * 公众号绑定向导接口（契约 product/31 第 6 节，前缀 /api/v1/weixin/bind）。
 * 所有失败都先转成 BindProblem（哪里不对 / 去哪改），页面只显示它，不显示接口原文。
 */

export type BindAccountKind = 'service' | 'subscription' | 'unsure';
export type BindStep = 1 | 2 | 3 | 4 | 5 | 'done';

export interface WeixinBindDto {
  company_id: number;
  company_name: string | null;
  h5_url: string;
  server_ips: string[];
  auth_domain: string;
  appid: string | null;
  appsecret_set: boolean;
  account_kind?: BindAccountKind | null;
  step: BindStep;
  steps: {
    account: boolean;
    credentials: boolean;
    domain: boolean;
    menu: boolean;
    login: boolean;
  };
  menu_mode: 'default' | 'manual' | null;
  menu_published_at: string | null;
  has_menu_backup: boolean;
  login_enabled: boolean;
  version: number;
}

/** 公众号菜单的一项。微信的写法（sub_button）和我们自己的写法（children）都认 */
export interface BindMenuItem {
  name: string;
  url: string;
  children: BindMenuItem[];
}

export interface BindMenuDto {
  current: BindMenuItem[];
  preview: BindMenuItem[];
  readable: boolean;
  /** 现在这份就是我们发布的：不用问「要不要替换」 */
  is_ours: boolean;
  /** readable=false 时，为什么读不到 */
  error: BindProblem | null;
}

export interface BindTicketDto {
  ticket: string;
  url: string;
  expires_in: number;
}

export type BindTicketStatus = 'waiting' | 'scanned' | 'success' | 'failed' | 'expired';

export interface BindTicketStatusDto {
  status: BindTicketStatus;
  message?: string | null;
  action?: string | null;
  code?: string | null;
}

/** 给用户看的错误：message = 哪里不对，action = 去哪改，ip = 要加进白名单的地址（有才显示复制） */
export class BindProblem extends Error {
  code: string;
  action: string;
  ip: string;
  status: number;

  constructor(input: {
    code?: string;
    message: string;
    action?: string;
    ip?: string;
    status?: number;
  }) {
    super(input.message);
    this.name = 'BindProblem';
    this.code = input.code ?? '';
    this.action = input.action ?? '';
    this.ip = input.ip ?? '';
    this.status = input.status ?? 0;
  }
}

const IPV4 = /\b(?:\d{1,3}\.){3}\d{1,3}\b/;

function asRecord(value: unknown): Record<string, unknown> {
  return value && typeof value === 'object' ? (value as Record<string, unknown>) : {};
}

function pickIp(body: Record<string, unknown>): string {
  const nested = asRecord(body.data);
  const candidates = [body.ip, body.server_ip, nested.ip, nested.server_ip, body.server_ips];
  for (const item of candidates) {
    const text = Array.isArray(item) ? item.join(' ') : String(item ?? '');
    const hit = IPV4.exec(text);
    if (hit) return hit[0];
  }
  return IPV4.exec(`${body.message ?? ''} ${body.action ?? ''}`)?.[0] ?? '';
}

function problemFromStatus(status: number): BindProblem {
  if (status === 401) {
    return new BindProblem({ status, message: '登录已经过期', action: '重新登录后再打开这个页面。' });
  }
  if (status === 403) {
    return new BindProblem({
      status,
      message: '您没有绑定公众号的权限',
      action: '请让企业管理员来操作，或请他给您开通「手机端入口」权限。',
    });
  }
  if (status === 429) {
    return new BindProblem({ status, message: '点得太快了', action: '等一分钟再试。' });
  }
  if (status === 409) {
    return new BindProblem({
      status,
      message: '刚才有别的管理员改过这里的内容',
      action: '页面已经换成最新内容，请核对一下再继续。',
    });
  }
  return new BindProblem({
    status,
    message: '我们的系统暂时没有响应',
    action: '已经完成的步骤都还在，等一会儿再试一次就行。',
  });
}

export function toBindProblem(error: unknown): BindProblem {
  if (error instanceof BindProblem) return error;
  const response = asRecord(asRecord(error).response);
  const status = Number(response.status) || 0;
  if (!status) {
    return new BindProblem({
      message: '网络没有连上，这一步还没有完成',
      action: '检查一下网络。已经完成的步骤都还在，不用重来。',
    });
  }
  const body = asRecord(response.data);
  const fallback = problemFromStatus(status);
  const firstFieldError = Object.values(asRecord(body.errors))
    .flat()
    .find((item) => isUserFacingText(item)) as string | undefined;
  const code = String(body.code ?? '');
  if (isUserFacingText(body.message) || firstFieldError) {
    return new BindProblem({
      code,
      status,
      message: firstFieldError ?? String(body.message).trim(),
      action: isUserFacingText(body.action) ? body.action.trim() : '',
      ip: pickIp(body),
    });
  }
  fallback.code = code;
  fallback.ip = pickIp(body);
  return fallback;
}

/** 「内容已经被别人改过」。MENU_EXISTS 也是 409，但那是要用户勾选确认，不算冲突 */
export function isBindConflict(problem: BindProblem): boolean {
  return problem.status === 409 && !['MENU_EXISTS', 'NO_MENU_BACKUP'].includes(problem.code);
}

async function request<T>(
  method: 'get' | 'post' | 'delete',
  path: string,
  data?: unknown,
  timeout = 40_000,
): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  try {
    const res = await axios.request<T>({
      method,
      url: `${getServiceBaseURL()}/api/v1/weixin/bind${path}`,
      data,
      headers,
      timeout,
    });
    return res.data;
  } catch (error) {
    throw toBindProblem(error);
  }
}

/** 正常返回一定带 step；老后台 / 代理错误页返回 200 时不能当成「没绑定」 */
function isBindDto(value: unknown): value is WeixinBindDto {
  const dto = asRecord(value);
  return dto.step !== undefined && typeof dto.steps === 'object' && dto.steps !== null;
}

export async function fetchWeixinBind(): Promise<WeixinBindDto> {
  const dto = await request<WeixinBindDto>('get', '', undefined, 20_000);
  if (!isBindDto(dto)) throw problemFromStatus(500);
  return dto;
}

/** 写操作不保证带回完整进度：带回来就直接用，没带就再读一次 */
async function write(method: 'post' | 'delete', path: string, data?: unknown) {
  const dto = await request<unknown>(method, path, data);
  return isBindDto(dto) ? dto : fetchWeixinBind();
}

export const saveBindAccount = (kind: BindAccountKind) => write('post', '/account', { kind });

export const saveBindCredentials = (input: {
  appid: string;
  appsecret?: string;
  version: number;
}) => write('post', '/credentials', input);

export const saveBindDomainFile = (filename: string, content: string) =>
  write('post', '/domain-file', { filename, content });

export const publishBindMenu = (input: {
  mode: 'default' | 'manual';
  confirm_replace: boolean;
  version: number;
}) => write('post', '/menu', input);

/** skipped：微信不让自动恢复、要用户自己去加的菜单名 */
export async function restoreBindMenu(): Promise<{ bind: WeixinBindDto; skipped: string[] }> {
  const bind = await write('post', '/menu/restore');
  const { skipped } = bind as WeixinBindDto & { skipped?: unknown };
  return { bind, skipped: Array.isArray(skipped) ? skipped.map(String) : [] };
}

export const saveBindLogin = (enabled: boolean) => write('post', '/login', { enabled });

export const removeWeixinBind = () => write('delete', '');

function toMenuItems(raw: unknown): BindMenuItem[] {
  if (Array.isArray(raw)) {
    return raw.map((node) => {
      const item = asRecord(node);
      return {
        name: String(item.name ?? ''),
        url: String(item.url ?? ''),
        children: toMenuItems(item.sub_button ?? item.children),
      };
    });
  }
  const box = asRecord(raw);
  const inner = box.button ?? box.items ?? box.list ?? box.menu ?? box.selfmenu_info;
  return inner === undefined ? [] : toMenuItems(inner);
}

export async function fetchBindMenu(): Promise<BindMenuDto> {
  const res = await request<Record<string, unknown>>('get', '/menu');
  return {
    current: toMenuItems(res.current),
    preview: toMenuItems(res.preview),
    readable: res.readable !== false,
    is_ours: res.is_ours === true,
    error: res.error ? toBindProblem({ response: { status: 422, data: res.error } }) : null,
  };
}

export const createBindTicket = () => request<BindTicketDto>('post', '/test-ticket');

export const fetchBindTicket = (ticket: string) =>
  request<BindTicketStatusDto>(
    'get',
    `/test-ticket/${encodeURIComponent(ticket)}`,
    undefined,
    15_000,
  );
