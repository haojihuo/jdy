import type { ComputedRef, InjectionKey } from 'vue';
import type { StudioAgent } from '../chat/thread';

/** 这一回合里的专家。useStudio 提供，看板和光标自己取，中间的页面不用逐层传 */
export const STUDIO_AGENTS: InjectionKey<ComputedRef<StudioAgent[]>> = Symbol('studio-agents');

/** 正在做这一件的是谁：有专家负责就说专家名，没有就是「智能体 n」 */
export function seatName(worker: { index: number; name: string }, agents: readonly StudioAgent[]): string {
  const mine = worker.name ? agents.filter((a) => a.scope === worker.name) : [];
  const owner = mine.find((a) => a.state === 'working') ?? mine[mine.length - 1];
  return owner?.name || `智能体 ${worker.index + 1}`;
}
