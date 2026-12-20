/**
 * 计时。页面切到后台后浏览器把定时器放慢到每秒一次、停掉动画帧，
 * 这里换成后台线程计时，搭建才能接着走。页面在前台时就是普通的定时器和动画帧。
 */
let worker: Worker | null = null;
let seq = 0;
const waiting = new Map<number, () => void>();

function workerTimeout(fn: () => void, ms: number): void {
  if (!worker) {
    const code = 'onmessage=e=>setTimeout(()=>postMessage(e.data[0]),e.data[1])';
    const url = URL.createObjectURL(new Blob([code], { type: 'text/javascript' }));
    try {
      worker = new Worker(url);
    } catch {
      setTimeout(fn, ms);
      return;
    } finally {
      URL.revokeObjectURL(url);
    }
    worker.onmessage = (e: MessageEvent<number>) => {
      const f = waiting.get(e.data);
      waiting.delete(e.data);
      f?.();
    };
    // 后台线程起不来（被安全策略拦下）：退回普通定时器，慢一点但不会卡死
    worker.onerror = () => {
      const left = [...waiting.values()];
      waiting.clear();
      left.forEach((f) => setTimeout(f, 50));
    };
  }
  seq += 1;
  waiting.set(seq, fn);
  worker.postMessage([seq, ms]);
}

export function sleep(ms: number): Promise<void> {
  return new Promise((r) => {
    if (document.hidden) workerTimeout(r, ms);
    else setTimeout(r, ms);
  });
}

export function frame(): Promise<void> {
  return new Promise((r) => {
    if (document.hidden) {
      workerTimeout(r, 16);
      return;
    }
    let done = false;
    const once = () => {
      if (done) return;
      done = true;
      r();
    };
    requestAnimationFrame(once);
    // 等帧的时候页面被切走，动画帧不会再来
    setTimeout(once, 200);
  });
}

let original: typeof window.requestAnimationFrame | null = null;

/** 搭建期间让弹窗、下拉的动画在后台也能走完，否则它们会一直停在「正在关闭」 */
export function keepFrames(on: boolean): void {
  if (on && !original) {
    const raf = window.requestAnimationFrame.bind(window);
    original = window.requestAnimationFrame;
    window.requestAnimationFrame = (cb) => {
      if (!document.hidden) return raf(cb);
      workerTimeout(() => cb(performance.now()), 16);
      return 0;
    };
  } else if (!on && original) {
    window.requestAnimationFrame = original;
    original = null;
  }
}
