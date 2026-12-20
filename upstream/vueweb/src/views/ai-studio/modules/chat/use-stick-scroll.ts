import { type Ref, onBeforeUnmount, onMounted, ref } from 'vue';

/** 离底这么近就算「在看最新的」 */
const NEAR = 24;

/** 问题卡上面留一点空，看得出它是接着上一条来的 */
const ASK_GAP = 12;

/** 滚动之后还要不要跟着最新内容走。往上翻了就不跟，翻回底部再跟上 */
export function nextStick(
  stick: boolean,
  at: { top: number; lastTop: number; distance: number; shrunk?: boolean },
): boolean {
  if (at.distance <= NEAR) return true;
  // 内容变短时浏览器会自己把位置往上挪，那不是用户在翻
  if (at.shrunk) return stick;
  return at.top < at.lastTop - 1 ? false : stick;
}

/**
 * 跟到哪里。平时跟到最底下；有一张等用户回答的长卡时停在卡的开头，
 * 不然问题卡一出来，眼前是它的尾巴，还得自己往回翻才知道在问什么。已经看到后面去的不往回拉。
 */
export function followTop(
  at: { top: number; height: number; view: number; askTop: number | null },
): number {
  const bottom = at.height - at.view;
  if (at.askTop === null) return bottom;
  return Math.min(bottom, Math.max(at.top, at.askTop - ASK_GAP));
}

/** 内容里标了这个属性的，是正等着用户拿主意的卡 */
const ASK = '[data-ask]';

/**
 * 对话区的滚动：在看最新的就跟着走；用户往上翻历史时绝不把他拽回来。
 */
export function useStickScroll(scroller: Ref<HTMLElement | undefined>, content: Ref<HTMLElement | undefined>) {
  const stick = ref(true);
  let lastTop = 0;
  let lastHeight = 0;
  let observer: ResizeObserver | null = null;

  function distance() {
    const el = scroller.value;
    return el ? el.scrollHeight - el.scrollTop - el.clientHeight : 0;
  }

  function follow() {
    const el = scroller.value;
    if (!el || !stick.value) return;
    const asks = Array.from(el.querySelectorAll<HTMLElement>(ASK)).filter((e) => e.offsetParent !== null && e.offsetHeight > 0);
    const ask = asks[asks.length - 1];
    el.scrollTop = followTop({
      top: el.scrollTop,
      height: el.scrollHeight,
      view: el.clientHeight,
      askTop: ask ? ask.getBoundingClientRect().top - el.getBoundingClientRect().top + el.scrollTop : null,
    });
    lastTop = el.scrollTop;
    lastHeight = el.scrollHeight;
  }

  function onScroll() {
    const el = scroller.value;
    if (!el) return;
    stick.value = nextStick(stick.value, {
      top: el.scrollTop,
      lastTop,
      distance: distance(),
      shrunk: el.scrollHeight < lastHeight,
    });
    lastTop = el.scrollTop;
    lastHeight = el.scrollHeight;
  }

  function toLatest() {
    stick.value = true;
    follow();
  }

  onMounted(() => {
    observer = new ResizeObserver(follow);
    if (content.value) observer.observe(content.value);
    if (scroller.value) observer.observe(scroller.value);
    follow();
  });
  onBeforeUnmount(() => observer?.disconnect());

  return { stick, follow, onScroll, toLatest };
}
