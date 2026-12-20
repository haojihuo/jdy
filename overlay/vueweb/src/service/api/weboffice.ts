import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * WPS WebOffice 在线文档（weboffice-service）。
 *
 * 流程：业务侧把一份 docx / xlsx / pptx / pdf 登记成「文档」拿到 file_id + token，
 * 前端用官方 JS-SDK 在 views/weboffice 页面打开；WPS 集群再带签名回调 weboffice-service 取文件 / 存回新版本。
 * 接口经网关 /api/v1/weboffice/* 透传（鉴权复用登录态）。
 */

export type WebOfficeType = 'w' | 's' | 'p' | 'f';

export interface WebOfficeConfig {
  enabled: boolean;
  app_id: string;
  endpoint: string;
  token_ttl: number;
  max_file_mb: number;
  extensions: string[];
}

export interface WebOfficeToken {
  token: string;
  expires_at: string;
  /** SDK tokenData.timeout，毫秒 */
  timeout_ms: number;
  can_edit: boolean;
}

export interface WebOfficeDocument {
  file_id: string;
  name: string;
  office_type: WebOfficeType;
  office_type_name: 'Writer' | 'Spreadsheet' | 'Presentation' | 'Pdf';
  source_type: string;
  /** 只有自己登记的文档才返回 */
  dedupe_key: string | null;
  /** 能不能设置分享（创建人、企业超级管理员） */
  can_share?: boolean;
  /** 页脚已锁定（见 CreateWebOfficeDocumentInput.lockFooter） */
  lock_footer: boolean;
  version: number;
  size: number;
  creator_id: string;
  modifier_id: string;
  created_at: string | null;
  updated_at: string | null;
  versions?: {
    version: number;
    size: number;
    modifier_id: string;
    is_manual: boolean;
    created_at: string | null;
  }[];
}

export type WebOfficeDocumentWithToken = WebOfficeDocument & { token: WebOfficeToken };

function headers(extra: Record<string, string> = {}): Record<string, string> {
  const result: Record<string, string> = { ...extra };
  const Authorization = getAuthorization();
  if (Authorization) result.Authorization = Authorization;
  return result;
}

function url(path: string) {
  return `${getServiceBaseURL()}/api/v1/weboffice${path}`;
}

export async function fetchWebOfficeConfig() {
  const res = await axios.get<{ data: WebOfficeConfig }>(url('/config'), { headers: headers() });
  return res.data.data;
}

export interface CreateWebOfficeDocumentInput {
  /** 直接上传文件（二选一） */
  file?: Blob | File;
  /** 让服务端去拉：相对路径 /storage/... 走网关，绝对地址要在白名单 */
  url?: string;
  /** 文件名（带扩展名）；传 file 时不填就用 file.name */
  name?: string;
  /** 去重键：同一企业同一个 key 复用同一份文档（例如 `ai-report:12`） */
  key?: string;
  /**
   * 源文件修订号（可选）。同一个 key 再次登记时：rev 没变就复用（保住在线编辑），rev 变了就叠新版本。
   * 不传则按文件 sha1 判断；docx 这种每次渲染字节都不同的要传。
   */
  sourceRev?: string;
  /**
   * 页脚锁（只对 docx 生效）：以后每次在线保存，服务端都把登记这版的页脚（含二维码图片）原样套回去，
   * 编辑器里改 / 删页脚都不会落到版本里。报告 Word 的「二维码 + 扫码查看详情」靠它锁住。
   */
  lockFooter?: boolean;
  /** 本次 token 是否可编辑，默认 true */
  editable?: boolean;
}

export async function createWebOfficeDocument(input: CreateWebOfficeDocumentInput) {
  let res;
  if (input.file) {
    const form = new FormData();
    const name = input.name || (input.file instanceof File ? input.file.name : 'document.docx');
    form.append('file', input.file, name);
    form.append('name', name);
    if (input.key) form.append('key', input.key);
    if (input.sourceRev) form.append('source_rev', input.sourceRev);
    if (input.lockFooter) form.append('lock_footer', '1');
    form.append('editable', input.editable === false ? '0' : '1');
    res = await axios.post<{ data: WebOfficeDocumentWithToken }>(url('/documents'), form, {
      headers: headers(),
      timeout: 120 * 1000,
    });
  } else {
    res = await axios.post<{ data: WebOfficeDocumentWithToken }>(
      url('/documents'),
      {
        url: input.url,
        name: input.name,
        key: input.key,
        editable: input.editable !== false,
      },
      { headers: headers({ 'Content-Type': 'application/json' }), timeout: 120 * 1000 },
    );
  }
  return res.data.data;
}

export async function fetchWebOfficeDocuments() {
  const res = await axios.get<{ data: WebOfficeDocument[] }>(url('/documents'), {
    headers: headers(),
  });
  return res.data.data;
}

export async function fetchWebOfficeDocument(fileId: string) {
  const res = await axios.get<{ data: WebOfficeDocument }>(url(`/documents/${fileId}`), {
    headers: headers(),
  });
  return res.data.data;
}

/** 重新签一个打开用的 token（首次打开 / SDK refreshToken 都走这里） */
export async function issueWebOfficeToken(fileId: string, editable = true) {
  const res = await axios.post<{ data: WebOfficeDocumentWithToken }>(
    url(`/documents/${fileId}/token`),
    { editable },
    { headers: headers({ 'Content-Type': 'application/json' }) },
  );
  return res.data.data;
}

export interface WebOfficeGrant {
  user_id: number;
  user_name: string;
  can_edit: boolean;
  /** shared 创建人分享；source 这个人手里有同一份源文件，自动只读 */
  basis: string;
}

export async function fetchWebOfficeGrants(fileId: string) {
  const res = await axios.get<{ data: WebOfficeGrant[] }>(url(`/documents/${fileId}/grants`), {
    headers: headers(),
  });
  return res.data.data;
}

export async function saveWebOfficeGrants(
  fileId: string,
  users: { id: number; name: string }[],
  canEdit: boolean,
) {
  const res = await axios.put<{ data: WebOfficeGrant[] }>(
    url(`/documents/${fileId}/grants`),
    { user_ids: users.map((u) => u.id), names: users.map((u) => u.name), can_edit: canEdit },
    { headers: headers({ 'Content-Type': 'application/json' }) },
  );
  return res.data.data;
}

export async function removeWebOfficeGrant(fileId: string, userId: number) {
  const res = await axios.delete<{ data: WebOfficeGrant[] }>(
    url(`/documents/${fileId}/grants/${userId}`),
    { headers: headers() },
  );
  return res.data.data;
}

export async function deleteWebOfficeDocument(fileId: string) {
  const res = await axios.delete<{ data: { deleted: boolean } }>(url(`/documents/${fileId}`), {
    headers: headers(),
  });
  return res.data.data;
}

/** 下载某个版本（默认最新） */
export async function downloadWebOfficeDocument(doc: WebOfficeDocument, version?: number) {
  const res = await axios.get<Blob>(url(`/documents/${doc.file_id}/download`), {
    headers: headers(),
    params: version ? { v: version } : undefined,
    responseType: 'blob',
    timeout: 120 * 1000,
  });
  const href = URL.createObjectURL(res.data);
  const a = document.createElement('a');
  a.href = href;
  a.download = doc.name;
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(href), 1000);
}
