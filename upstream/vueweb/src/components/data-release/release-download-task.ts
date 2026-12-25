import { reactive } from 'vue';
import { chunkFetcher, fetchExport } from '@/service/api/release-export';
import { DownloadError, type DownloadJob, type Sink, doneBytes, makeJob, runDownload } from './release-download';
import type { ExportItem, ExportPart } from './release-export-model';

/**
 * 正在进行的下载。放在模块里，不跟着窗口走：窗口关掉、横幅重画都不会断。同时只下一卷。
 * 能边下边写盘的浏览器（电脑上的 Chrome、Edge）直接写文件；其他浏览器先放内存，太大的不下。
 */
export const MEMORY_MAX = 500 * 1024 * 1024;

export interface TaskView {
  exportId: number;
  no: number;
  total: number;
  done: number;
  state: 'preparing' | 'running' | 'paused' | 'done';
  error: string;
  /** 还能不能从断的地方接着下 */
  resumable: boolean;
}
export const task = reactive<{ view: TaskView | null }>({ view: null });

interface Writable {
  write: (b: ArrayBuffer) => Promise<void>;
  close: () => Promise<void>;
  abort: () => Promise<void>;
}
type Picker = (o: object) => Promise<{ createWritable: () => Promise<Writable> }>;
interface Live {
  job: DownloadJob;
  sink: Sink;
  finish: () => Promise<void>;
  drop: () => void;
}
let live: Live | null = null;
let ctl: AbortController | null = null;
let seq = 0;

const picker = (): Picker | undefined => (window as unknown as { showSaveFilePicker?: Picker }).showSaveFilePicker?.bind(window);
export const canSaveToDisk = (): boolean => picker() !== undefined;
export const isBusy = (): boolean => task.view !== null && task.view.state !== 'done';

async function sha256(buf: ArrayBuffer): Promise<string> {
  return Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', buf)), (b) => b.toString(16).padStart(2, '0')).join('');
}
const warnLeave = (e: BeforeUnloadEvent) => e.preventDefault();

function memorySink(name: string): Omit<Live, 'job'> {
  let bufs: ArrayBuffer[] = [];
  return {
    sink: { write: async (b) => void bufs.push(b) },
    drop: () => void (bufs = []),
    finish: async () => {
      const href = URL.createObjectURL(new Blob(bufs, { type: 'application/zip' }));
      bufs = [];
      const a = document.createElement('a');
      a.href = href;
      a.download = name;
      a.click();
      setTimeout(() => URL.revokeObjectURL(href), 60_000);
    },
  };
}

/** 返回 null = 客户自己取消了选文件 */
async function openSink(name: string, bytes: number): Promise<Omit<Live, 'job'> | null> {
  const pick = picker();
  if (pick) {
    try {
      const w = await (await pick({ suggestedName: name, types: [{ description: '压缩包', accept: { 'application/zip': ['.zip'] } }] })).createWritable();
      return { sink: { write: (b) => w.write(b) }, finish: () => w.close(), drop: () => void w.abort().catch(() => undefined) };
    } catch (e) {
      if ((e as { name?: string })?.name === 'AbortError') return null;
    }
  }
  if (bytes > MEMORY_MAX) throw new DownloadError('这一卷太大，这个浏览器下不了。请在电脑上用 Chrome 或 Edge 打开再下载。', false);
  return memorySink(name);
}

/** 停掉并丢掉已经下的部分：换企业、退出登录、客户点「不下了」 */
export function dropDownload() {
  seq += 1;
  ctl?.abort();
  ctl = null;
  live?.drop();
  live = null;
  task.view = null;
  window.removeEventListener('beforeunload', warnLeave);
}
export function pauseDownload() {
  if (task.view?.state === 'running') ctl?.abort();
}

async function go(mine: number) {
  const v = task.view;
  const l = live;
  if (!v || !l) return;
  ctl = new AbortController();
  v.state = 'running';
  v.error = '';
  try {
    await runDownload(l.job, { fetchChunk: chunkFetcher(v.exportId, v.no), sha256, sink: l.sink, signal: ctl.signal, onProgress: (b) => void (mine === seq && (v.done = b)) });
    if (mine !== seq) return;
    try {
      await l.finish();
    } catch {
      throw new DownloadError('文件没存成功，可能是磁盘满了，请重新下载', false);
    }
    if (mine !== seq) return;
    v.state = 'done';
    live = null;
    window.removeEventListener('beforeunload', warnLeave);
  } catch (e) {
    if (mine !== seq) return;
    const err = e instanceof DownloadError ? e : new DownloadError('下载没成功，请重试', true);
    v.state = 'paused';
    v.done = doneBytes(l.job);
    v.error = err.message;
    // 写文件出错后，已经写的那份不能再用
    v.resumable = ctl.signal.aborted || !/没存成功|写不进/.test(err.message);
  }
}

export async function startDownload(item: ExportItem, part: ExportPart): Promise<void> {
  if (isBusy()) return;
  if (typeof crypto === 'undefined' || !crypto.subtle) throw new DownloadError('这个浏览器不能核对文件，请换电脑上的 Chrome 或 Edge，并用 https 地址打开。', false);
  dropDownload();
  const mine = seq;
  task.view = { exportId: item.id, no: part.no, total: part.bytes, done: 0, state: 'preparing', error: '', resumable: true };
  try {
    // 选文件必须紧跟在点击后面，所以先选，再去取分段校验值
    const out = await openSink(`整包导出-${item.id}-第${part.no}卷.zip`, part.bytes);
    if (mine !== seq) return void out?.drop();
    if (!out) return void (task.view = null);
    try {
      const full = await fetchExport(item.id);
      const p = full.parts.find((x) => x.no === part.no);
      if (!p || p.sha256 !== part.sha256 || p.bytes !== part.bytes) throw new DownloadError('这一卷已经变了，请关掉窗口重新打开再试', false);
      const job = makeJob(p, full.chunk_bytes);
      if (mine !== seq) return void out.drop();
      live = { ...out, job };
    } catch (e) {
      out.drop();
      throw e;
    }
  } catch (e) {
    if (mine === seq) task.view = null;
    throw e;
  }
  window.addEventListener('beforeunload', warnLeave);
  await go(mine);
}
export async function resumeDownload(): Promise<void> {
  if (task.view?.state === 'paused' && task.view.resumable) await go(seq);
}
