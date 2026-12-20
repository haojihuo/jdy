import path from 'node:path';

const env = process.env;
const num = (v: string | undefined, d: number) => (v !== undefined && v !== '' && !Number.isNaN(Number(v)) ? Number(v) : d);

export const config = {
  env: env.NODE_ENV ?? 'development',
  port: num(env.PORT, 5174),
  host: env.HOST ?? '0.0.0.0',
  role: (env.ROLE ?? 'all') as 'api' | 'worker' | 'all',
  databaseUrl: env.DATABASE_URL ?? 'postgres://zhenyin:zhenyin@localhost:5432/zhenyin',
  dataDir: path.resolve(env.DATA_DIR ?? '/data'),
  webDir: path.resolve(env.WEB_DIR ?? 'apps/web/dist'),
  fontsDir: path.resolve(env.FONTS_DIR ?? 'fonts'),
  publicBaseUrl: (env.PUBLIC_BASE_URL ?? 'http://localhost:5174').replace(/\/+$/, ''),
  /**
   * 挂在反代子路径下时的前缀（如 PUBLIC_BASE_URL=https://example.com/zhenyin → /zhenyin），从 PUBLIC_BASE_URL 的路径取。
   * 反代要把这个前缀剥掉再转给本服务；服务端写给浏览器的跳转、Cookie 路径都带上它。挂在根路径时为空串。
   */
  basePath: basePathOf(env.PUBLIC_BASE_URL ?? ''),
  /**
   * 同机调用方（不经反代、直接连本机端口）看到的签名下载链接前缀，如 http://127.0.0.1:9240。
   * 为空 = 一律用 PUBLIC_BASE_URL。经反代来的请求（带 X-Forwarded-Host）和浏览器编辑器始终用 PUBLIC_BASE_URL；
   * 回调（webhook）里的链接用它（回调接收方是调用方的服务端）。
   */
  apiBaseUrl: (env.API_BASE_URL ?? '').trim().replace(/\/+$/, ''),
  fileSecret: env.FILE_SIGNING_SECRET ?? 'dev-only-secret-change-me',
  fetchAllowHttp: env.FETCH_ALLOW_HTTP === 'true',
  fetchTimeoutMs: num(env.FETCH_TIMEOUT_MS, 120_000),
  maxVideoBytes: num(env.MAX_VIDEO_BYTES, 500 * 1024 * 1024),
  /**
   * 编辑器「示例视频」（= 模板底片）上传上限；0 / 不填 = 同 MAX_VIDEO_BYTES。
   * jdy2 部署时设成 JDY2_PROMO_UPLOAD_MB，和平台「新建模板」直传底片同一口径（F3，V2#1）。
   */
  maxSampleBytes: num(env.MAX_SAMPLE_VIDEO_BYTES, 0),
  maxVideoSeconds: num(env.MAX_VIDEO_SECONDS, 600),
  maxImageBytes: num(env.MAX_IMAGE_BYTES, 20 * 1024 * 1024),
  maxImagePixels: num(env.MAX_IMAGE_PIXELS, 4096 * 4096),
  maxOutputPixels: num(env.MAX_OUTPUT_PIXELS, 3840 * 2160),
  maxAudioBytes: num(env.MAX_AUDIO_BYTES, 50 * 1024 * 1024),
  maxAudioSeconds: num(env.MAX_AUDIO_SECONDS, 900),
  /** 视频编码器：libx264（CPU，默认）/ h264_nvenc（NVIDIA GPU） */
  videoEncoder: (env.VIDEO_ENCODER ?? 'libx264') as 'libx264' | 'h264_nvenc',
  /** 解码加速：none / cuda（仅在 h264_nvenc 可用时生效） */
  videoHwaccel: (env.VIDEO_HWACCEL ?? 'none') as 'none' | 'cuda',
  x264Preset: env.X264_PRESET ?? 'veryfast',
  workerConcurrency: num(env.WORKER_CONCURRENCY, 1),
  ffmpegThreads: num(env.FFMPEG_THREADS, 3),
  maxAttempts: num(env.MAX_ATTEMPTS, 3),
  retentionDays: num(env.RETENTION_DAYS, 7),
  editorLinkTtl: num(env.EDITOR_LINK_TTL, 7200),
  editorLinkTtlMax: num(env.EDITOR_LINK_TTL_MAX, 7 * 24 * 3600),
  outputUrlTtl: num(env.OUTPUT_URL_TTL, 7 * 24 * 3600),
  defaultRateLimit: num(env.RATE_LIMIT_PER_MIN, 300),
  webhookTimeoutMs: num(env.WEBHOOK_TIMEOUT_MS, 10_000),
  /**
   * 编辑器发布后允许跳回的调用方来源（逗号分隔的 origin，如 https://www.example.com）。
   * 为空 = 不接受 return_url。只比对 origin（协议 + 主机 + 端口），路径随调用方。
   */
  editorReturnOrigins: parseOrigins(env.EDITOR_RETURN_ORIGINS ?? ''),
  /** 前面有 HTTPS 反代时设为 true：编辑器 Cookie 加 Secure */
  cookieSecure: env.COOKIE_SECURE === 'true',
  /** 前面有反代时填反代地址（如 127.0.0.1），用于取真实客户端 IP 做限流；为空 = 不信任代理头 */
  trustProxy: (env.TRUST_PROXY ?? '').trim(),
};

/** PUBLIC_BASE_URL 的路径部分（去掉结尾的 /）；只允许字母数字和 - _ . / */
export function basePathOf(publicBaseUrl: string): string {
  try {
    const p = new URL(publicBaseUrl).pathname.replace(/\/+$/, '');
    return /^(\/[A-Za-z0-9._-]+)*$/.test(p) ? p : '';
  } catch {
    return '';
  }
}

/** 解析 origin 白名单：只收 http/https，规范化成 URL.origin；非法项丢弃 */
export function parseOrigins(raw: string): string[] {
  const out: string[] = [];
  for (const part of raw.split(',')) {
    const v = part.trim();
    if (!v) continue;
    try {
      const u = new URL(v);
      if ((u.protocol === 'https:' || u.protocol === 'http:') && !u.username && !u.password) out.push(u.origin);
    } catch {
      /* 非法项忽略 */
    }
  }
  return [...new Set(out)];
}

export function assertProductionConfig() {
  if (config.env === 'production') {
    if (!env.FILE_SIGNING_SECRET || env.FILE_SIGNING_SECRET.length < 32) {
      throw new Error('生产环境必须设置 FILE_SIGNING_SECRET（至少 32 个字符）');
    }
  }
}
