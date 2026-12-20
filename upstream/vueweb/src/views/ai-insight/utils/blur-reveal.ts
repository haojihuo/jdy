/**
 * 流式回答的「逐字高斯模糊浮现」。
 *
 * 回答每来一块就整段重渲染一次 Markdown（v-html 整体替换），所以动画不能挂在 DOM 上等它播完。
 * 这里按「渲染后的纯文本下标」记住每个字的到达时刻：每次渲染只把还在动画窗口里的字包成
 * <span class="ai-ch">，并用 animation-delay 把进度接上（已经播了 200ms 的字给 -200ms），
 * 重渲染后动画是连续的；一次到达的一串字依次错开（逐 token 时 18ms / 字，整段到达时约 2.2 秒铺完），
 * 还没轮到的字靠 animation-fill-mode: both 停在模糊透明的首帧，看起来是一个字一个字浮出来。
 */

/** 与样式里 .ai-ch 的动画时长一致 */
export const BLUR_REVEAL_DURATION_MS = 600;

/** 逐 token 流式时相邻两个字的间隔 */
const STEP_MS = 18;
/** 一次到达一大段（问数的结论常是整段一次推过来）时，按字依次浮现、整段约这么久播完 */
const BATCH_SPREAD_MS = 2200;
/** 一大段时的最小字间隔，几千字的回答也不会慢到读不下去 */
const MIN_STEP_MS = 3;
/** 后到的字排在前一批后面，但最多比当前时刻晚这么久开始，流很快时不至于越拖越远 */
const MAX_QUEUE_LAG_MS = 1500;

export interface BlurRevealer {
  /** 给已过 DOMPurify 的 HTML 加上逐字动画标记（只包文本节点里的字，不碰标签和属性） */
  decorate: (html: string) => string;
  /** 最后一个字的动画是否已经播完 */
  settled: () => boolean;
}

/** 表格、代码块、占位骨架里的字不做逐字动画：表格整块出现，逐字会让列宽一直抖 */
const SKIP_INSIDE = 'table, pre, .md-table-pending';

function collectTextNodes(root: Node): Text[] {
  const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
  const nodes: Text[] = [];
  while (walker.nextNode()) {
    const node = walker.currentNode as Text;
    if (!node.parentElement?.closest(SKIP_INSIDE)) nodes.push(node);
  }
  return nodes;
}

export function createBlurRevealer(): BlurRevealer {
  const arrivals: number[] = [];
  let queueEnd = 0;

  function record(total: number, now: number) {
    if (total < arrivals.length) {
      // Markdown 语法闭合后（如 **粗体**）纯文本会变短，截掉多出来的下标即可
      arrivals.length = total;
      return;
    }
    const added = total - arrivals.length;
    if (!added) return;
    const step = Math.max(MIN_STEP_MS, Math.min(STEP_MS, BATCH_SPREAD_MS / added));
    const start = Math.max(now, Math.min(queueEnd, now + MAX_QUEUE_LAG_MS));
    for (let i = 0; i < added; i += 1) arrivals.push(start + i * step);
    queueEnd = start + added * step;
  }

  function wrap(node: Text, offset: number, now: number) {
    const text = node.data;
    const last = arrivals[offset + text.length - 1];
    if (last === undefined || now - last > BLUR_REVEAL_DURATION_MS) return;

    const frag = document.createDocumentFragment();
    let plain = '';
    for (let k = 0; k < text.length; k += 1) {
      const ch = text[k];
      const age = now - (arrivals[offset + k] ?? 0);
      if (age > BLUR_REVEAL_DURATION_MS || /\s/.test(ch)) {
        plain += ch;
      } else {
        if (plain) {
          frag.append(plain);
          plain = '';
        }
        const span = document.createElement('span');
        span.className = 'ai-ch';
        span.style.animationDelay = `${Math.round(-age)}ms`;
        span.textContent = ch;
        frag.append(span);
      }
    }
    if (plain) frag.append(plain);
    node.replaceWith(frag);
  }

  return {
    decorate(html) {
      if (!html) return html;
      const tpl = document.createElement('template');
      tpl.innerHTML = html;
      const nodes = collectTextNodes(tpl.content);
      const now = performance.now();
      record(
        nodes.reduce((n, t) => n + t.data.length, 0),
        now,
      );
      let offset = 0;
      nodes.forEach((node) => {
        const len = node.data.length;
        wrap(node, offset, now);
        offset += len;
      });
      const box = document.createElement('div');
      box.append(tpl.content);
      return box.innerHTML;
    },
    settled() {
      return performance.now() - queueEnd > BLUR_REVEAL_DURATION_MS;
    },
  };
}
