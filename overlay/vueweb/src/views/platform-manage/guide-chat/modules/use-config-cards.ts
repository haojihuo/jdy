import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import {
  type GuideCard,
  approveGuideCard,
  declineGuideCard,
  fetchGuideCard,
  fetchGuideCards,
  withdrawGuideCard,
} from '@/service/api/ai-guide-config';
import { guideErrorCode } from '@/service/api/ai-guide';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { cardState, isMoving, mergeCards } from './config-card';
import { isCancelled, withIdentity } from './guide-verify';

const FAST_MS = 2_000;
/** 等别人审核可能要很久，查得慢一点 */
const SLOW_MS = 15_000;
/** 5xx 里明确说了「没有改动」的，不用当成结果不明 */
const NOT_DONE = ['PLATFORM_UNAVAILABLE', 'GUIDE_CONFIG_DISABLED'];

/**
 * 当前对话里的确认卡：同意、不做、等结果、等审核。
 * 状态只认服务端的：刷新、换标签页、别人审核通过以后，都靠重新查对上。
 */
export function useConfigCards(currentSession: () => number | null) {
  const cards = ref<GuideCard[]>([]);
  /** 正在提交的卡：提交期间按钮锁住 */
  const busy = ref(new Set<number>());
  /** 到点自动变成「已过期」，不用等刷新 */
  const now = ref(Date.now());
  let timer: number | undefined;
  let clock: number | undefined;
  let disposed = false;
  /** 只认最后一次发出的查询：先发的晚到了，会把后面步骤又显示成不能点 */
  let asked = 0;

  const byTurn = computed(() => {
    const map = new Map<number, GuideCard[]>();
    cards.value.forEach((c) => map.set(c.turn_id, [...(map.get(c.turn_id) ?? []), c]));
    return map;
  });

  function merge(fresh: GuideCard[]) {
    const sid = currentSession();
    cards.value = mergeCards(cards.value, fresh.filter((c) => c.session_id === sid));
    schedule();
  }

  function schedule() {
    window.clearTimeout(timer);
    if (disposed || document.hidden) return;
    const moving = cards.value.filter((c) => isMoving(c.status));
    if (!moving.length) return;
    const slow = moving.every((c) => c.status === 'reviewing');
    timer = window.setTimeout(reload, slow ? SLOW_MS : FAST_MS);
  }

  async function reload() {
    const sid = currentSession();
    if (!sid) return;
    asked += 1;
    const mine = asked;
    try {
      const fresh = await fetchGuideCards(sid);
      if (disposed || mine !== asked || sid !== currentSession()) return;
      merge(fresh);
    } catch {
      if (mine === asked) schedule();
    }
  }

  function reset() {
    window.clearTimeout(timer);
    cards.value = [];
  }

  function lock(id: number, on: boolean) {
    const next = new Set(busy.value);
    if (on) next.add(id);
    else next.delete(id);
    busy.value = next;
  }

  /** 交上去没拿到明确答复：可能已经执行了，只查结果，绝不再交一次 */
  async function settleUnknown(card: GuideCard) {
    merge([{ ...card, status: 'unknown' }]);
    try {
      merge([await fetchGuideCard(card.id)]);
    } catch {
      schedule();
    }
  }

  async function submit(
    card: GuideCard,
    run: () => Promise<GuideCard>,
    failed: string,
    from: GuideCard['status'] = 'pending',
  ) {
    if (busy.value.has(card.id) || cardState(card) !== from) return;
    lock(card.id, true);
    try {
      merge([await run()]);
      // 这一步的结果会影响后面几步能不能点、什么时候过期，整组重新查
      await reload();
    } catch (e) {
      if (isCancelled(e)) return;
      const status = (e as { response?: { status?: number } } | null)?.response?.status;
      const plain = e instanceof Error && !(e as { isAxiosError?: boolean }).isAxiosError;
      const unsure = !plain && (status === undefined || status >= 500);
      if (unsure && !NOT_DONE.includes(guideErrorCode(e))) {
        await settleUnknown(card);
        await reload();
        return;
      }
      ElMessage.warning(jdy2ErrorMessage(e, failed));
      // 被拒绝多半是卡片已经变了（别的页面点过、现状变了、过期）：以服务端为准
      await reload();
    } finally {
      lock(card.id, false);
    }
  }

  const approve = (card: GuideCard) =>
    submit(
      card,
      () => withIdentity(card.verify, card.title, (h) => approveGuideCard(card.id, card.version, h)),
      '没有提交成功，请重试',
    );
  const decline = (card: GuideCard) =>
    submit(card, () => declineGuideCard(card.id, card.version), '没有提交成功，请重试');

  /** 撤回还没审核的改动；和审核通过撞上时只有一个成功，以服务端为准 */
  async function withdraw(card: GuideCard) {
    const reviewId = card.review?.id;
    if (!reviewId || busy.value.has(card.id)) return;
    const sure = await ElMessageBox.confirm(
      '撤回后这项改动就不做了，原来的设置不变。',
      `撤回：${card.title}`,
      { confirmButtonText: '撤回', cancelButtonText: '先不撤', type: 'info' },
    ).catch(() => null);
    if (!sure) return;
    const run = async () => {
      await withdrawGuideCard(reviewId);
      return fetchGuideCard(card.id);
    };
    await submit(card, run, '没有撤回成功，请重试', 'reviewing');
  }

  function onVisible() {
    if (document.hidden) window.clearTimeout(timer);
    else if (cards.value.length) reload();
  }

  onMounted(() => {
    document.addEventListener('visibilitychange', onVisible);
    clock = window.setInterval(() => {
      now.value = Date.now();
    }, 15_000);
  });
  onBeforeUnmount(() => {
    disposed = true;
    document.removeEventListener('visibilitychange', onVisible);
    window.clearTimeout(timer);
    window.clearInterval(clock);
  });

  return { cards, byTurn, busy, now, merge, reload, reset, approve, decline, withdraw };
}
