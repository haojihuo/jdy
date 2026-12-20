import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '@/service/request/shared';
import type { ReviewApi } from './review-model';
import { type ReviewRequest, createReviewClient } from './review-client';

/**
 * 通用双审组件的请求层：后端同形接口 GET {base}/changes、POST {base}/changes/{id}/approve|reject|withdraw
 * （product/admin-handoff/X4-双审组件.md §1）。base 例：'/api/v1/ai-generator/platform-content/prompts'。
 */
export type { ReviewRequest } from './review-client';

export interface ReviewApiOptions {
  /** 换成业务自己的请求函数（返回响应体里的 data）；默认 axios + 网关地址 + Authorization */
  request?: ReviewRequest;
}

const defaultRequest: ReviewRequest = async (method, url, body) => {
  const headers: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  const res = await axios.request<{ data?: unknown }>({
    method,
    url: `${getServiceBaseURL()}${url}`,
    data: method === 'post' ? (body ?? {}) : undefined,
    headers,
    timeout: 60 * 1000,
  });
  return res.data?.data;
};

export function createReviewApi(base: string, opts: ReviewApiOptions = {}): ReviewApi {
  return createReviewClient(base, opts.request ?? defaultRequest);
}
