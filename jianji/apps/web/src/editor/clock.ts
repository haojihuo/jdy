import { useSyncExternalStore } from 'react';

/** 播放头时间单独存放，避免每帧重渲染整个编辑器 */
export function createClock() {
  let t = 0;
  let playing = false;
  const subs = new Set<() => void>();
  const emit = () => subs.forEach((f) => f());
  return {
    get t() {
      return t;
    },
    get playing() {
      return playing;
    },
    set(v: number) {
      if (v !== t) {
        t = v;
        emit();
      }
    },
    setPlaying(p: boolean) {
      if (p !== playing) {
        playing = p;
        emit();
      }
    },
    subscribe(f: () => void) {
      subs.add(f);
      return () => {
        subs.delete(f);
      };
    },
  };
}
export type Clock = ReturnType<typeof createClock>;

export function useClockT(clock: Clock): number {
  return useSyncExternalStore(clock.subscribe, () => clock.t);
}
export function useClockPlaying(clock: Clock): boolean {
  return useSyncExternalStore(clock.subscribe, () => clock.playing);
}
