/**
 * 深度思考的打字机。
 *
 * 模型吐字常常一阵一阵：两秒吐完八百字，用户一个字都没看清，问题卡就糊上来了。
 * 所以到达的文字先进积压，再按人能读的速度一个个放出来；放完之前，后面的内容（回答、问题卡、
 * 目录卡）都在 {@link Typewriter.whenCaughtUp} 里排队。
 *
 * 这里只有纯逻辑：时钟和定时器都能换掉，测试里直接调 tick(毫秒)。
 */

/** 读得舒服的速度，字 / 秒 */
export const BASE_CPS = 50;
/** 还在思考时，积压再多也不超过这个速度 */
export const LIVE_MAX_CPS = 110;
/** 思考已经结束、只剩补放时的上限 */
export const TAIL_MAX_CPS = 220;
/** 积压在这个字数以内不加速 */
const BACKLOG_FREE = 120;
/** 结束后按「大约这么多秒放完」来定速度 */
const TAIL_SECONDS = 10;
/** 最后一个字放完之后再停一下，别让下一块内容贴着字尾蹦出来 */
export const SETTLE_MS = 450;
const TICK_MS = 33;

/** 积压多少字、思考结束没有 → 现在该放多快 */
export function charsPerSecond(backlog: number, ended: boolean): number {
  const live =
    backlog <= BACKLOG_FREE
      ? BASE_CPS
      : Math.min(LIVE_MAX_CPS, BASE_CPS + (backlog - BACKLOG_FREE) * 0.15);
  if (!ended) return live;
  return Math.max(live, Math.min(TAIL_MAX_CPS, backlog / TAIL_SECONDS));
}

/** 截断点落在一个字的半截上（表情、生僻字占两个码元）就往后挪一位 */
export function safeCut(text: string, at: number): number {
  if (at <= 0) return 0;
  if (at >= text.length) return text.length;
  const code = text.charCodeAt(at - 1);
  return code >= 0xd800 && code <= 0xdbff ? at + 1 : at;
}

export interface TypeSection {
  key: string;
  label: string;
  /** 已经到达的全文 */
  full: string;
  /** 放出来了几个字 */
  shown: number;
}

interface Waiter {
  need: Map<string, number>;
  run: () => void;
}

export interface TypewriterOptions {
  /** 放出来的字变了（或者忙闲变了） */
  onChange?: () => void;
  now?: () => number;
  setTimer?: (run: () => void, ms: number) => unknown;
  clearTimer?: (id: unknown) => void;
  /** 为真时不逐字放（减少动态效果 / 页签在后台） */
  instant?: () => boolean;
}

export class Typewriter {
  sections: TypeSection[] = [];

  /** 思考流已经结束，不会再有新字 */
  ended = false;

  /** 用户点了跳过：这一回合后面的也不再逐字放 */
  skipped = false;

  private credit = 0;

  private current = '';

  private waiters: Waiter[] = [];

  /** 追平之后还要停多久 */
  private settle = 0;

  private timer: unknown = null;

  private last = 0;

  private readonly opts: Required<TypewriterOptions>;

  constructor(options: TypewriterOptions = {}) {
    this.opts = {
      onChange: () => undefined,
      now: () => Date.now(),
      setTimer: (run, ms) => setTimeout(run, ms),
      clearTimer: (id) => clearTimeout(id as ReturnType<typeof setTimeout>),
      instant: () => false,
      ...options,
    };
  }

  /** 还没放出来的字数 */
  get backlog(): number {
    return this.sections.reduce((n, s) => n + s.full.length - s.shown, 0);
  }

  /** 还有字没放完，或者后面还有内容在等 */
  get busy(): boolean {
    return this.backlog > 0 || this.waiters.length > 0;
  }

  /** instant：这段是刷新页面时补回来的旧内容，直接摆出来 */
  push(key: string, label: string, text: string, instant = false) {
    let section = this.sections.find((s) => s.key === key);
    if (!section) {
      section = { key, label, full: '', shown: 0 };
      this.sections.push(section);
    } else if (label && !section.label) {
      section.label = label;
    }
    if (!text) return;

    // 开头的空行不占打字时间
    const part = section.full === '' ? text.replace(/^\s+/, '') : text;
    if (!part) return;
    section.full += part;

    if (instant) section.shown = section.full.length;
    else this.settle = SETTLE_MS;

    this.opts.onChange();
    this.wake();
  }

  /** 思考流结束了 */
  end() {
    this.ended = true;
    this.wake();
  }

  /** 到目前为止的思考都放完以后再执行；没有积压就立刻执行 */
  whenCaughtUp(run: () => void) {
    if (!this.waiters.length && this.backlog === 0 && this.settle <= 0) {
      run();
      return;
    }
    this.waiters.push({ need: new Map(this.sections.map((s) => [s.key, s.full.length])), run });
    this.opts.onChange();
    this.wake();
  }

  /** 全部放出来，后面的也不再等 */
  skip() {
    this.skipped = true;
    this.flush();
  }

  /** 把已经到的立刻放完（页签回到前台时补齐用）；不影响之后到的 */
  flush() {
    this.sections.forEach((s) => {
      s.shown = s.full.length;
    });
    this.settle = 0;
    this.credit = 0;
    this.stop();
    this.drain();
    this.opts.onChange();
  }

  /** 换下一个回合。还在等的也要有个交代，否则等它的人永远醒不过来 */
  reset() {
    this.stop();
    const { waiters } = this;
    this.sections = [];
    this.waiters = [];
    this.ended = false;
    this.skipped = false;
    this.credit = 0;
    this.settle = 0;
    this.current = '';
    waiters.forEach((w) => w.run());
  }

  /** 往前走 ms 毫秒 */
  tick(ms: number) {
    const { backlog } = this;

    if (backlog === 0) {
      this.settle -= ms;
      this.credit = 0;
      this.drain();
      return;
    }

    this.credit += (charsPerSecond(backlog, this.ended) * ms) / 1000;
    let budget = Math.floor(this.credit);
    this.credit -= budget;

    while (budget > 0) {
      const section = this.pick();
      if (!section) break;
      const to = safeCut(section.full, Math.min(section.full.length, section.shown + budget));
      budget -= to - section.shown;
      section.shown = to;
    }

    this.drain();
    this.opts.onChange();
  }

  dispose() {
    this.reset();
  }

  /** 多位专家同时在想时，一段放空了再换下一段，免得两段字交替蹦 */
  private pick(): TypeSection | undefined {
    const now = this.sections.find((s) => s.key === this.current && s.shown < s.full.length);
    if (now) return now;
    const next = this.sections.find((s) => s.shown < s.full.length);
    if (next) this.current = next.key;
    return next;
  }

  /** 水位到了的，按到达顺序放行 */
  private drain() {
    while (this.waiters.length) {
      const { need, run } = this.waiters[0];
      const reached = [...need].every(([key, length]) => {
        const section = this.sections.find((s) => s.key === key);
        return !section || section.shown >= length;
      });
      if (!reached) return;
      // 后面没有别的字了才需要停顿；还在继续想就直接放行
      if (this.backlog === 0 && this.settle > 0) return;
      this.waiters.shift();
      run();
    }
  }

  private wake() {
    if (this.timer !== null) return;
    if (this.backlog === 0 && !this.waiters.length) return;
    if (this.skipped || this.opts.instant()) {
      this.flush();
      return;
    }
    this.last = this.opts.now();
    this.arm();
  }

  private arm() {
    this.timer = this.opts.setTimer(() => {
      this.timer = null;
      const now = this.opts.now();
      const elapsed = now - this.last;
      this.last = now;

      if (this.skipped || this.opts.instant()) {
        this.flush();
        return;
      }

      // 主线程卡了一下也别一次蹦出一大段
      this.tick(Math.min(elapsed, 250));
      if (this.backlog > 0 || this.waiters.length) this.arm();
      else this.opts.onChange();
    }, TICK_MS);
  }

  private stop() {
    if (this.timer !== null) this.opts.clearTimer(this.timer);
    this.timer = null;
  }
}
