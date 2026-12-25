/**
 * 一卷分段下载（契约 product/67 §18.4）：一段 8 MB，收一段核对一段，坏了只重取这一段；断了从断的地方接着取。
 * 取数、算校验值、写到哪里、等多久都由外面传进来，node 里可单测。
 */
import type { ExportPart } from './release-export-model';

export type FetchChunk = (from: number, to: number, signal: AbortSignal) => Promise<ArrayBuffer>;
export interface Sink {
  write: (buf: ArrayBuffer) => Promise<void>;
}
/** retry=false：重试也没用（没登录、没权限、过期……） */
export class DownloadError extends Error {
  retry: boolean;

  waitMs: number;

  constructor(message: string, retry: boolean, waitMs = 0) {
    super(message);
    this.name = 'DownloadError';
    this.retry = retry;
    this.waitMs = waitMs;
  }
}
export interface DownloadJob {
  part: ExportPart;
  chunk: number;
  /** 已经写好的段数；失败后带着它再来，就是接着下 */
  next: number;
}
export interface Deps {
  fetchChunk: FetchChunk;
  sha256: (buf: ArrayBuffer) => Promise<string>;
  sink: Sink;
  signal: AbortSignal;
  onProgress?: (bytes: number) => void;
  sleep?: (ms: number) => Promise<void>;
}

const TRIES = 4;

/** 段数和大小对不上就不下，免得下完才发现不对 */
export function makeJob(part: ExportPart, chunk: number): DownloadJob {
  if (chunk <= 0 || part.bytes <= 0 || part.chunks.length !== Math.ceil(part.bytes / chunk)) throw new DownloadError('这一卷的信息不完整，请关掉窗口重新打开再试', false);
  return { part, chunk, next: 0 };
}
export const doneBytes = (j: DownloadJob): number => Math.min(j.part.bytes, j.next * j.chunk);

export async function runDownload(job: DownloadJob, d: Deps): Promise<void> {
  const sleep = d.sleep ?? ((ms: number) => new Promise<void>((r) => setTimeout(r, ms)));
  const stop = () => {
    if (d.signal.aborted) throw new DownloadError('已暂停下载', false);
  };
  while (job.next < job.part.chunks.length) {
    const from = job.next * job.chunk;
    const to = Math.min(job.part.bytes, from + job.chunk) - 1;
    let buf: ArrayBuffer | null = null;
    for (let i = 1; buf === null; i += 1) {
      stop();
      try {
        const got = await d.fetchChunk(from, to, d.signal);
        if (got.byteLength !== to - from + 1) throw new DownloadError('有一段没收完整', true);
        if ((await d.sha256(got)) !== job.part.chunks[job.next]) throw new DownloadError('有一段核对不上', true);
        buf = got;
      } catch (e) {
        stop();
        const err = e instanceof DownloadError ? e : new DownloadError('网络断开了', true);
        if (!err.retry || i >= TRIES) throw err;
        await sleep(err.waitMs || 1000 * 2 ** (i - 1));
      }
    }
    stop();
    try {
      await d.sink.write(buf);
    } catch {
      throw new DownloadError('写不进文件，可能是磁盘满了或没有权限，请重新下载', false);
    }
    job.next += 1;
    d.onProgress?.(doneBytes(job));
  }
}
