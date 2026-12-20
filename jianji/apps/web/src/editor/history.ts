import { useCallback, useRef, useState } from 'react';
import type { TemplateDoc } from '@zhenyin/engine';

/** 撤销 / 重做：连续拖动等同一来源的修改在 600ms 内合并成一步 */
export function useDocHistory() {
  const [doc, setDoc] = useState<TemplateDoc | null>(null);
  const cur = useRef<TemplateDoc | null>(null);
  const past = useRef<TemplateDoc[]>([]);
  const future = useRef<TemplateDoc[]>([]);
  const last = useRef<{ key: string; at: number } | null>(null);

  const apply = (d: TemplateDoc) => {
    cur.current = d;
    setDoc(d);
  };

  const commit = useCallback((next: TemplateDoc | ((d: TemplateDoc) => TemplateDoc), key = '') => {
    const c = cur.current;
    if (!c) return;
    const n = typeof next === 'function' ? next(c) : next;
    if (n === c) return;
    const now = Date.now();
    const merge = key !== '' && last.current?.key === key && now - last.current.at < 600;
    if (!merge) {
      past.current.push(c);
      if (past.current.length > 100) past.current.shift();
    }
    future.current = [];
    last.current = { key, at: now };
    apply(n);
  }, []);

  const undo = useCallback(() => {
    const prev = past.current.pop();
    if (!prev || !cur.current) return;
    future.current.push(cur.current);
    last.current = null;
    apply(prev);
  }, []);

  const redo = useCallback(() => {
    const nxt = future.current.pop();
    if (!nxt || !cur.current) return;
    past.current.push(cur.current);
    last.current = null;
    apply(nxt);
  }, []);

  const reset = useCallback((d: TemplateDoc) => {
    past.current = [];
    future.current = [];
    last.current = null;
    apply(d);
  }, []);

  return { doc, docRef: cur, commit, undo, redo, reset, canUndo: past.current.length > 0, canRedo: future.current.length > 0 };
}
