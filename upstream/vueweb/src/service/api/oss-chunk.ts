/**
 * 大文件分片上传（overlay 新增文件）。
 *
 * 正式站前面的 CDN / 防火墙会拦十几 MB 以上的请求，超过 8MB 的文件切成小片传，收齐后由服务端拼好，
 * 返回的文件记录和直接上传一样。接口见网关 Jdy2ChunkUploadController。
 * 由补丁 99n-chunk-upload.mjs 接进 service/api/oss.ts、company-cert.ts 和数据工厂的 api/oss.ts。
 */
import axios from 'axios';

/** 超过这个大小才分片；小文件照旧一次传完 */
export const CHUNK_THRESHOLD = 8 * 1024 * 1024;

/** 整个页面同时在传的片数：一次选很多文件时也不会把带宽和服务端占满 */
const MAX_PARALLEL = 3;
const RETRY_DELAYS = [1000, 2000, 4000, 8000, 15000];

let running = 0;
const waiting: Array<() => void> = [];

async function withSlot<T>(job: () => Promise<T>): Promise<T> {
  if (running >= MAX_PARALLEL) {
    await new Promise<void>(resolve => {
      waiting.push(resolve);
    });
  } else {
    running += 1;
  }
  try {
    return await job();
  } finally {
    const next = waiting.shift();
    // 有人排队就把名额直接交给它，running 不变
    if (next) next();
    else running -= 1;
  }
}

/** 断网、超时、服务端临时出错、限流：等一会儿再试；额度不足、类型不允许这些重试没有意义 */
function canRetry(error: unknown): boolean {
  if (!axios.isAxiosError(error)) return false;
  const status = error.response?.status;
  return status === undefined || status === 408 || status === 429 || status >= 500;
}

async function withRetry<T>(job: () => Promise<T>, delays: number[]): Promise<T> {
  for (let i = 0; ; i += 1) {
    try {
      // eslint-disable-next-line no-await-in-loop
      return await job();
    } catch (error) {
      if (i >= delays.length || !canRetry(error)) throw error;
      // eslint-disable-next-line no-await-in-loop
      await new Promise(resolve => {
        setTimeout(resolve, delays[i]);
      });
    }
  }
}

export interface ChunkUploadOptions {
  /** 网关地址，不带 /api/v1 */
  baseUrl: string;
  /** 每次请求现取：传得久时登录凭证可能已经换过 */
  headers: () => Record<string, string>;
  bizDomain: string;
  bizId?: string;
  visibility?: 'private' | 'public';
  onProgress?: (percent: number) => void;
  /** 测试用 */
  retryDelays?: number[];
}

export async function uploadFileInChunks<T>(file: File, options: ChunkUploadOptions): Promise<T> {
  const root = `${options.baseUrl}/api/v1/oss/uploads`;
  const delays = options.retryDelays ?? RETRY_DELAYS;

  const { data: started } = await axios.post<{ upload_id: string; part_size: number; parts: number }>(
    root,
    {
      filename: file.name,
      size: file.size,
      biz_domain: options.bizDomain,
      ...(options.bizId ? { biz_id: options.bizId } : {}),
      ...(options.visibility ? { visibility: options.visibility } : {})
    },
    { headers: options.headers() }
  );
  const url = `${root}/${started.upload_id}`;

  const sent = new Map<number, number>();
  const report = () => {
    let bytes = 0;
    sent.forEach(value => {
      bytes += value;
    });
    options.onProgress?.(Math.min(100, Math.round((bytes / file.size) * 100)));
  };

  let failed = false;
  const sendPart = (n: number) =>
    withSlot(async () => {
      if (failed) return; // 前面有一片彻底失败了，剩下的不用再传
      const blob = file.slice((n - 1) * started.part_size, Math.min(n * started.part_size, file.size));
      try {
        await withRetry(async () => {
          const form = new FormData();
          form.append('part', blob, 'part.bin');
          await axios.post(`${url}/parts/${n}`, form, {
            headers: options.headers(),
            timeout: 300000,
            onUploadProgress: event => {
              // loaded 含表单头，不能超过这一片本身的大小
              sent.set(n, Math.min(event.loaded, blob.size));
              report();
            }
          });
        }, delays);
        sent.set(n, blob.size);
        report();
      } catch (error) {
        failed = true;
        throw error;
      }
    });

  try {
    await Promise.all(Array.from({ length: started.parts }, (_, i) => sendPart(i + 1)));
    // 「完成」可以重复调：第一次其实成功、只是回应丢了，再调会拿到同一条记录
    const { data } = await withRetry(
      () => axios.post<T>(`${url}/complete`, {}, { headers: options.headers(), timeout: 300000 }),
      delays
    );
    return data;
  } catch (error) {
    axios.delete(url, { headers: options.headers() }).catch(() => undefined);
    throw error;
  }
}
