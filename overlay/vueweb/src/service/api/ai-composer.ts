import axios from 'axios';
import { ElMessageBox } from 'element-plus';
import { getServiceBaseURL } from '@/utils/service';
import type {
  ApproverGap,
  MenuGroup,
  Person,
} from '@/views/ai-studio/modules/chat/capability/mention-text';
import {
  closeGap,
  markPlain,
  noteUnsure,
  openGap,
  wireFor,
} from '@/views/ai-studio/modules/chat/capability/mention-store';
import { getAuthorization } from '../request/shared';

/** 工作台输入框的「/」菜单、「@」选人（E4）。菜单里有什么、谁能用，全由服务端说了算。 */

async function get<T>(
  path: string,
  params?: Record<string, string>,
  signal?: AbortSignal,
): Promise<T> {
  const Authorization = getAuthorization();
  const res = await axios.get<{ data: T }>(`${getServiceBaseURL()}/api/v1/ai-generator${path}`, {
    params,
    signal,
    headers: Authorization ? { Authorization } : {},
    timeout: 20 * 1000,
  });
  return res.data.data;
}

export const fetchComposerMenu = (sessionId: number) =>
  get<{ groups: MenuGroup[] }>(`/sessions/${sessionId}/composer/menu`, { client: 'pc' });

export const searchPeople = (q: string, signal?: AbortSignal) =>
  get<{ items: Person[]; more: boolean }>('/composer/people', { q }, signal);

export async function fixApprover(
  sessionId: number,
  step: ApproverGap,
  choice: 'person' | 'admin' | 'remove',
  person?: Person,
) {
  const Authorization = getAuthorization();
  const res = await axios.post<{ data: { message: string } }>(
    `${getServiceBaseURL()}/api/v1/ai-generator/sessions/${sessionId}/composer/approver-fix`,
    {
      form: step.form,
      node: step.node,
      choice,
      ...(person ? { user_id: person.user_id, iam_user_id: person.iam_user_id } : {}),
    },
    { headers: Authorization ? { Authorization } : {}, timeout: 60 * 1000 },
  );
  return res.data.data;
}

export interface SessionMentions {
  people: Array<{ user_id: number; iam_user_id: number; name: string; labels: string[] }>;
  messages: Record<string, Array<{ user_id: number; name: string; at: number; len: number }>>;
}
export const fetchSessionMentions = (sessionId: number) =>
  get<SessionMentions>(`/sessions/${sessionId}/composer/mentions`);

interface GateBody {
  code?: string;
  message?: string;
  names?: Array<{ name: string; candidates: Person[] }>;
  can_ignore?: boolean;
  steps?: ApproverGap[];
}
function bodyOf(error: unknown): GateBody | null {
  return axios.isAxiosError(error) &&
    error.response?.data &&
    typeof error.response.data === 'object'
    ? (error.response.data as GateBody)
    : null;
}

/** 说话的接口都从这里过：带上这句话里 @ 的人；服务端问「是哪位」时记下候选，气泡下面让用户选 */
export async function withMentions<T>(
  text: string,
  send: (extra: Record<string, unknown>) => Promise<T>,
): Promise<T> {
  try {
    const result = await send(wireFor(text));
    markPlain(text, false);
    return result;
  } catch (error) {
    const body = bodyOf(error);
    if (body?.code === 'MENTION_AMBIGUOUS' && body.names?.length) noteUnsure(text, body.names);
    throw error;
  }
}

/** 发布 / 同步从这里过：@ 了人却没设上时先问一声，用户说不要了才继续 */
export async function withApproverCheck<T>(
  sessionId: number,
  send: (extra: Record<string, unknown>) => Promise<T>,
): Promise<T> {
  closeGap(sessionId);
  try {
    return await send({});
  } catch (error) {
    const body = bodyOf(error);
    // 输入框上面会出现三个按钮：选一个人 / 企业管理员审批 / 去掉这一步
    if (body?.code === 'APPROVER_INVALID' && body.steps?.length) openGap(sessionId, body.steps);
    if (body?.code !== 'MENTION_UNMET' || !body.can_ignore) throw error;
    try {
      await ElMessageBox.confirm(body.message ?? '', '有审批人还没设上', {
        confirmButtonText: '不需要了，继续发布',
        cancelButtonText: '先不发布',
        type: 'warning',
      });
    } catch {
      throw error;
    }
    return send({ ignore_mentions: true });
  }
}
