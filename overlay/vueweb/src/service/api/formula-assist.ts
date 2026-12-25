import axios from 'axios';
import { getServiceBaseURL } from '@/utils/service';
import { getAuthorization } from '../request/shared';

/**
 * 表单设计器「用一句话设置」（ai-service /formula-assist/*，网关 /api/v1/ai-generator 透传）。
 *
 * parse：固定规则，不调模型、不扣点。ask：固定规则认不出时由用户点一下才调，扣「问答」的点；没给出能用的公式不扣。
 * 两个都不保存任何东西，只把公式还回来。能设计表单的人才能调。
 */

export interface AssistField {
  label: string;
  type: string;
  /** 所在明细的名字；主表字段不带 */
  group?: string;
  format?: string;
  options?: Array<{ label: string; value: string }>;
}

/** 公式用到的字段，以及样例适合填什么 */
export interface AssistRef {
  ref: string;
  label: string;
  group: string;
  kind: 'num' | 'date' | 'text' | 'choice' | 'multi';
  /** 这个数当什么用：years / quarters / months / weeks / days；空 = 普通的数 */
  unit: string;
  /** 和它比过的值（刚好、多一点、少一点），样例里要试到 */
  tries: string[];
}

export interface AssistFormula {
  formula: string;
  explanation: string;
  notes: string[];
  refs: AssistRef[];
}

export interface AssistOption {
  label: string;
  /** 点了以后改写成的整句话 */
  text: string;
  /** false = 只填进输入框，让用户接着写 */
  submit?: boolean;
}

export type AssistResult =
  | (AssistFormula & {
      status: 'ok';
      by: 'rule' | 'model';
      /** 数字没填时当 0 还是空着，两种写法都给 */
      blank: { current: 'zero' | 'empty'; zero: AssistFormula; empty: AssistFormula } | null;
    })
  | { status: 'clarify'; question: string; options: AssistOption[]; missing: Array<{ label: string; type: string }> }
  | { status: 'need_ai'; ai: { available: boolean; reason: string; points: number | null } };

export interface AssistRequest {
  sentence: string;
  target: AssistField;
  fields: AssistField[];
}

async function post(path: string, body: AssistRequest, timeout: number, signal?: AbortSignal): Promise<AssistResult> {
  const headers: Record<string, string> = { 'Content-Type': 'application/json' };
  const Authorization = getAuthorization();
  if (Authorization) headers.Authorization = Authorization;
  const res = await axios.post<{ data: AssistResult }>(`${getServiceBaseURL()}/api/v1/ai-generator/formula-assist${path}`, body, { headers, timeout, signal });
  return res.data.data;
}

export const parseFormulaSentence = (body: AssistRequest, signal?: AbortSignal) => post('/parse', body, 15_000, signal);

export const askFormulaSentence = (body: AssistRequest, signal?: AbortSignal) => post('/ask', body, 90_000, signal);

/** 服务端给的原因；断网、超时给一句通用的话 */
export function assistErrorMessage(error: unknown): string {
  if (axios.isAxiosError(error)) {
    const body = error.response?.data as { message?: unknown; errors?: Record<string, string[]> } | undefined;
    const first = body?.errors ? Object.values(body.errors)[0]?.[0] : '';
    if (first) return first;
    if (typeof body?.message === 'string' && body.message) return body.message;
    if (error.response?.status === 404) return '这个功能暂时用不了，可以先用「公式编辑」。';
  }
  return '没有连上服务器，请检查网络后再试。';
}
