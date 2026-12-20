import { type CubeAiHold, type CubeAiTransport, CubeAiTransportError } from '../contract';
import { you } from './words';
import { type CubeError, type Lease, cubeApi, cubeError } from './api';

/**
 * 引擎和搭建接口之间的一层：带上执行权、断网重试、把出错的原因变成「停下 + 一句话」。
 * 引擎只管动鼠标，不知道这里发生了什么。
 */
export interface TransportHost {
  runId: string;
  lease: () => Lease | null;
  /** 刚刷新过：第一次领取告诉后台画布是空的 */
  fresh: boolean;
  /** 停手并说明原因。code 用来决定给哪几个按钮 */
  halt: (hold: CubeAiHold, code: string) => void;
  /** 后台还在画图纸 */
  onWait: (say: string) => void;
  /** 重排以后：人改了什么，搭完清单里要说一声 */
  onChanges: (changes: string[]) => void;
  /** 这一张已经放进待处理 */
  onParked: () => void;
  /** 用户按了停止，别再等了 */
  ended: () => boolean;
}

const RETRY_MS = [1000, 3000];

const sleep = (ms: number) =>
  new Promise<void>((resolve) => {
    setTimeout(resolve, ms);
  });

/** 领保存凭证失败时说清楚：这张还没保存、画布没丢、接下来怎么办 */
const TICKET_WORDS: Record<string, string> = {
  CUBE_CHECK_FAILED: '暂时核对不了你的权限，这一步还没保存。画布上的内容都在，过一会儿点「再试一次」',
  CUBE_FORBIDDEN: '你的搭建权限被收回了，这一步没有保存',
  AI_FORBIDDEN: '你的 AI 搭建权限被收回了，这一步没有保存。要接着搭，请找企业管理员重新授权',
  CUBE_STEP_INVALID: '这一步和后台的进度对不上，没有保存。点「再试一次」会重新核对',
  CUBE_RATE_LIMITED: '保存得太密了，歇几秒再点「再试一次」',
  CUBE_SYSTEM_PUBLISHED: '这个系统刚刚发布了，AI 不能再改它。已经保存的都在',
};

export function holdOf(e: CubeError, step: 'ticket' | 'other'): CubeAiHold {
  if (e.code === 'OFFLINE') return { kind: 'offline', text: e.message };
  if (e.code === 'CUBE_LEASE_LOST' || e.code === 'CUBE_LEASE_HELD') {
    return { kind: 'lost', text: '这个系统换到别处在搭了，我先停手' };
  }
  if (e.code === 'CUBE_SYSTEM_PUBLISHED') return { kind: 'lost', text: TICKET_WORDS.CUBE_SYSTEM_PUBLISHED };
  if (step === 'ticket') {
    return { kind: 'failed', text: TICKET_WORDS[e.code] ?? '没拿到保存许可，这一步还没保存。画布上的内容都在，点「再试一次」' };
  }
  return { kind: 'failed', text: e.message };
}

/** 后台把这次搭建停掉了（权限被收回、别处点了停止）：不能再试，只能看看搭了什么 */
export const ENDED = 'ENDED';

/** 这几种情况后台已经把这一张放进待处理，再试没有用，只能搭下一张 */
export const PARKED = 'PARKED';

export function createTransport(host: TransportHost): CubeAiTransport {
  let fresh = host.fresh;

  function stopWith(text: string, code: string): never {
    if (!host.ended()) host.halt({ kind: 'failed', text }, code);
    throw new CubeAiTransportError(code || 'FAILED', text);
  }

  /** 只有没连上和服务器忙才重试；业务上的拒绝重试也没用 */
  async function call<T>(work: (lease: Lease) => Promise<T>, step: 'ticket' | 'other' = 'other'): Promise<T> {
    for (let i = 0; ; i += 1) {
      const lease = host.lease();
      if (!lease) {
        const hold = holdOf({ code: 'CUBE_LEASE_LOST', message: '', status: 409, holder: '' }, step);
        host.halt(hold, 'CUBE_LEASE_LOST');
        throw new CubeAiTransportError('CUBE_LEASE_LOST', hold.text);
      }
      try {
        // eslint-disable-next-line no-await-in-loop -- 就是要一次一次试
        return await work(lease);
      } catch (error) {
        const e = cubeError(error);
        const transient = (e.code === 'OFFLINE' && e.status === 0) || [429, 502, 503, 504].includes(e.status);
        // 别人刚存过这一张：不是失败，引擎会看一眼现在的样子再接着搭
        if (e.code === 'CUBE_BASE_STALE') throw new CubeAiTransportError(e.code, e.message);
        if (transient && i < RETRY_MS.length && !host.ended()) {
          // eslint-disable-next-line no-await-in-loop
          await sleep(RETRY_MS[i]);
        } else {
          const hold = holdOf(e, step);
          if (e.code === 'CUBE_REPLAN_LIMIT') stopWith('重新安排了几次还是没做成，这一张先放进待处理', PARKED);
          if (!host.ended()) host.halt(hold, e.code);
          throw new CubeAiTransportError(e.code || 'FAILED', hold.text);
        }
      }
    }
  }

  return {
    async next() {
      while (!host.ended()) {
        // eslint-disable-next-line no-await-in-loop
        const got = await call((lease) => cubeApi.claim(host.runId, lease, fresh));
        fresh = false;
        if (got.batch) return got.batch;
        if (!got.wait || got.wait.reason === 'done') return null;
        if (got.wait.reason === 'paused') {
          host.halt({ kind: 'pause', text: got.wait.say || '搭建停着' }, '');
          throw new CubeAiTransportError('PAUSED', got.wait.say || '搭建停着');
        }
        host.onWait(got.wait.say || '正在准备下一张，好了马上接着搭');
        // eslint-disable-next-line no-await-in-loop
        await sleep(Math.min(Math.max(got.wait.retry_ms ?? 2500, 500), 15000));
      }
      return null;
    },
    ticket: (stepId, base) => call((lease) => cubeApi.ticket(host.runId, stepId, lease, base), 'ticket'),
    async report(receipts) {
      if (!receipts.length) return { results: [], next: { action: 'continue' } };
      const got = await call((lease) => cubeApi.receipts(host.runId, lease, receipts));
      if (got.next?.action === 'next_batch') host.onParked();
      return got;
    },
    verify: (stepId) => call((lease) => cubeApi.verify(host.runId, stepId, lease)),
    async replan({ batchId, reason, current }) {
      const got = await call((lease) => cubeApi.replan(host.runId, lease, { batch_id: batchId, reason, current }));
      const changes = (got.changes ?? []).map(you);
      if (reason !== 'failed') host.onChanges(changes);
      // 后台拿不准，要人先定：把问题原样说出来，不自己往下做
      if (got.question) stopWith(you(got.question), 'ASK');
      if (!got.batch && got.next?.action === 'next_batch') stopWith(changes[0] || '这一张先放进待处理，搭完再一起看', PARKED);
      return { batch: got.batch ?? null, changes };
    },
    retract: (batchId) => call((lease) => cubeApi.retract(host.runId, batchId, lease)),
  };
}
