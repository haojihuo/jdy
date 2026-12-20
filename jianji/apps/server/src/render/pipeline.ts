import { spawn } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { GlobalFonts, createCanvas, loadImage } from '@napi-rs/canvas';
import {
  LIBRARY_IDS, aspectRatio, audioClips, drawFrame, frameKey, layerWindow, mosaicRegions, parseAudioRef, parseImageRef, parseTemplate, resolveImageSrc,
  type Scene, type SceneImage,
} from '@zhenyin/engine';
import { config } from '../config';
import { libraryDuration, libraryFile } from '../media/library';
import { MediaError, probeAudio, probeVideo } from '../media/probe';
import { sniffImage } from '../media/sniff';
import { buildAudioGraph, type MixInput } from './audio-graph';
import { decodeArgs, encoderArgs, resolveEncoder } from './encoder';
import { FetchError, safeDownload } from '../security/ssrf';
import { getAsset } from '../services/assets';
import type { RenderRow } from '../services/renders';
import { absPath, cacheDir, moveFile, tmpDir } from '../storage';
import { randomToken, sha256 } from '../util';

export class RenderError extends Error {
  constructor(public code: string, message: string, public retryable = false) {
    super(message);
  }
}

export const FONT_FILES: [string, string][] = [
  ['NotoSansSC-Regular.otf', 'Noto Sans SC'],
  ['NotoSansSC-Medium.otf', 'Noto Sans SC'],
  ['NotoSansSC-Bold.otf', 'Noto Sans SC'],
  ['NotoSerifSC-Regular.otf', 'Noto Serif SC'],
  ['NotoSerifSC-Bold.otf', 'Noto Serif SC'],
];

/** 注册与浏览器编辑器完全相同的字体文件 */
export function registerFonts(): string[] {
  const missing: string[] = [];
  for (const [file, family] of FONT_FILES) {
    const p = path.join(config.fontsDir, file);
    if (!fs.existsSync(p) || !GlobalFonts.registerFromPath(p, family)) missing.push(file);
  }
  return missing;
}

export function toRenderError(e: unknown): RenderError {
  if (e instanceof RenderError) return e;
  if (e instanceof MediaError) return new RenderError(e.code, e.message);
  if (e instanceof FetchError) return new RenderError(e.code, e.message, e.retryable);
  return new RenderError('internal_error', '渲染时发生内部错误', true);
}

const inflight = new Map<string, Promise<string>>();

/** 远程底片：按 URL 缓存 10 分钟，同一 URL 并发只下载一次 */
async function fetchSource(url: string): Promise<string> {
  const dest = path.join(cacheDir(), `${sha256(url)}.src`);
  try {
    if (Date.now() - fs.statSync(dest).mtimeMs < 10 * 60_000) return dest;
  } catch {
    /* 无缓存 */
  }
  let p = inflight.get(dest);
  if (!p) {
    p = (async () => {
      const tmp = `${dest}.${randomToken(4)}`;
      await safeDownload(url, tmp, { maxBytes: config.maxVideoBytes });
      fs.renameSync(tmp, dest);
      return dest;
    })().finally(() => inflight.delete(dest));
    inflight.set(dest, p);
  }
  return p;
}

async function loadSceneImages(r: RenderRow, work: string): Promise<Record<string, SceneImage>> {
  const out: Record<string, SceneImage> = {};
  const bySrc = new Map<string, SceneImage>();
  let n = 0;
  for (const l of r.doc.layers) {
    if (l.type !== 'image') continue;
    const src = resolveImageSrc(l.src, r.input.values);
    if (!src) continue;
    let img = bySrc.get(src);
    if (!img) {
      const ref = parseImageRef(src);
      let buf: Buffer;
      if (!ref) throw new RenderError('invalid_image', `图层「${l.name}」的图片来源无效`);
      if (ref.kind === 'asset') {
        const a = await getAsset(r.tenant_id, ref.id);
        if (!a || a.kind !== 'image') throw new RenderError('invalid_image', `图层「${l.name}」引用的素材不存在`);
        buf = fs.readFileSync(absPath(a.storage_key));
      } else {
        const f = path.join(work, `img${n++}`);
        await safeDownload(ref.url, f, { maxBytes: config.maxImageBytes, timeoutMs: 30_000 });
        buf = fs.readFileSync(f);
      }
      const head = sniffImage(buf);
      if (!head) throw new RenderError('invalid_image', `图层「${l.name}」的图片不是 PNG / JPG / WebP`);
      if (head.width * head.height > config.maxImagePixels) throw new RenderError('image_too_large', `图层「${l.name}」的图片尺寸 ${head.width}x${head.height} 超过上限`);
      const im = await loadImage(buf);
      img = { img: im, width: im.width, height: im.height };
      bySrc.set(src, img);
    }
    out[l.id] = img;
  }
  return out;
}

export interface RenderResult {
  outputKey: string;
  size: number;
  meta: { width: number; height: number; duration: number; fps: number; has_audio: boolean; encoder: string };
  warnings: { code: string; message: string }[];
}

/** 单次出片最多混入的声音段数（音频轨 + 图层音效） */
const MAX_AUDIO_CLIPS = 24;

/** 把音频轨 / 音效的来源落到本地文件，作为 FFmpeg 的额外输入（同一文件只输入一次） */
async function loadAudioInputs(r: RenderRow, scene: Scene, work: string, firstInput: number) {
  const clips = audioClips(scene);
  const warnings: { code: string; message: string }[] = [];
  if (clips.length > MAX_AUDIO_CLIPS) throw new RenderError('too_many_audio', `音频轨与音效合计 ${clips.length} 段，超过上限 ${MAX_AUDIO_CLIPS}`);
  const args: string[] = [];
  const inputs: MixInput[] = [];
  const byKey = new Map<string, { input: number; duration: number }>();
  const files = new Map<string, { file: string; duration: number }>();
  let n = 0;
  for (const c of clips) {
    let f = files.get(c.src);
    if (!f) {
      const ref = parseAudioRef(c.src);
      if (!ref) throw new RenderError('invalid_audio', `音频来源无效：${c.src.slice(0, 60)}`);
      if (ref.kind === 'lib') {
        if (!LIBRARY_IDS.has(ref.id)) throw new RenderError('invalid_audio', `内置音频 ${ref.id} 不存在`);
        const file = await libraryFile(ref.id);
        f = { file, duration: libraryDuration(ref.id) };
      } else if (ref.kind === 'asset') {
        const a = await getAsset(r.tenant_id, ref.id);
        if (!a || a.kind !== 'audio') throw new RenderError('invalid_audio', `引用的音频素材 ${ref.id} 不存在`);
        f = { file: absPath(a.storage_key), duration: a.duration ?? 0 };
      } else {
        const file = path.join(work, `aud${n++}`);
        await safeDownload(ref.url, file, { maxBytes: config.maxAudioBytes, timeoutMs: 60_000 });
        const info = await probeAudio(file);
        f = { file, duration: info.duration };
      }
      files.set(c.src, f);
    }
    const key = `${f.file}|${c.loop}`;
    let inp = byKey.get(key);
    if (!inp) {
      inp = { input: firstInput + byKey.size, duration: f.duration };
      byKey.set(key, inp);
      args.push('-protocol_whitelist', 'file', ...(c.loop ? ['-stream_loop', '-1'] : []), '-i', f.file);
    }
    inputs.push({ clip: c, input: inp.input, fileDuration: inp.duration });
  }
  if (clips.some((c) => c.duck) && !scene.doc.audio.base_volume) warnings.push({ code: 'duck_without_base', message: '原视频音量为 0，“自动压低”不起作用' });
  return { args, inputs, warnings };
}

export async function executeRender(r: RenderRow, ctx: { signal: AbortSignal; onProgress: (p: number) => void }): Promise<RenderResult> {
  const work = tmpDir(r.id);
  const warnings: { code: string; message: string }[] = [];
  try {
    // 1. 底片
    let srcPath: string;
    if (r.input.source.asset_id) {
      const a = await getAsset(r.tenant_id, r.input.source.asset_id);
      if (!a || a.kind !== 'video') throw new RenderError('invalid_source', '底片素材不存在');
      srcPath = absPath(a.storage_key);
    } else {
      srcPath = await fetchSource(r.input.source.video_url!);
    }
    if (ctx.signal.aborted) throw new RenderError('canceled', '任务已取消');
    const info = await probeVideo(srcPath);
    if (info.hdr) warnings.push({ code: 'hdr_not_tonemapped', message: 'HDR 视频已按 SDR 输出，颜色可能偏灰' });

    // 2. 画面尺寸与比例策略（旧版本模板补齐新字段的默认值）
    const parsed = parseTemplate(r.doc);
    if (!parsed.ok) throw new RenderError('invalid_template', `模板结构不合法：${parsed.issues[0]?.message ?? ''}`);
    const doc = parsed.doc;
    const ratio = aspectRatio(doc.canvas.aspect);
    const vr = info.width / info.height;
    let W = info.width;
    let H = info.height;
    let geo: 'none' | 'pad' | 'crop' = 'none';
    if (Math.abs(vr - ratio) / ratio > 0.02) {
      const policy = doc.canvas.aspect_policy;
      if (policy === 'reject')
        throw new RenderError('aspect_mismatch', `视频画面 ${info.width}x${info.height} 与模板比例 ${doc.canvas.aspect} 不符（模板设置为拒绝不同比例）`);
      geo = policy;
      if (policy === 'pad') {
        if (vr > ratio) H = Math.round(info.width / ratio);
        else W = Math.round(info.height * ratio);
      } else {
        if (vr > ratio) W = Math.round(info.height * ratio);
        else H = Math.round(info.width / ratio);
      }
      warnings.push({ code: 'aspect_adapted', message: `视频比例与模板不同，已${policy === 'pad' ? '加黑边' : '裁切'}到 ${doc.canvas.aspect}` });
    }
    if (geo === 'pad') {
      W += W % 2;
      H += H % 2;
    } else {
      W -= W % 2;
      H -= H % 2;
    }
    if (W * H > config.maxOutputPixels) throw new RenderError('video_too_large', `输出分辨率 ${W}x${H} 超过上限`);

    // 3. 时间范围
    const fps = Math.round(Math.min(60, info.fps) * 1000) / 1000;
    const start = r.input.trim ? Math.min(Math.max(0, r.input.trim.start), Math.max(0, info.duration - 0.1)) : 0;
    const dur = r.input.trim ? Math.min(r.input.trim.duration, info.duration - start) : info.duration;
    const frames = Math.max(1, Math.round(dur * fps));

    // 4. 图层素材
    const images = await loadSceneImages(r, work);
    const scene: Scene = { doc, values: r.input.values, images, width: W, height: H, duration: info.duration };
    const outOfRange = doc.layers.filter((l) => !layerWindow(scene, l)).map((l) => l.name);
    if (outOfRange.length) warnings.push({ code: 'layer_out_of_range', message: `以下图层不在视频时长内，已跳过：${outOfRange.join('、')}` });

    // 5. 声音：音频轨、图层音效
    const audio = await loadAudioInputs(r, scene, work, 2);
    const graph = buildAudioGraph({
      hasBase: info.hasAudio,
      baseVolume: doc.audio.base_volume,
      normalize: doc.audio.normalize,
      start,
      dur,
      inputs: audio.inputs,
    });
    warnings.push(...audio.warnings);

    // 6. FFmpeg：底片（比例处理 → 打码）+ 透明叠加层（经管道逐帧送入）+ 混音
    let base = `[0:v]setpts=PTS-STARTPTS,fps=${fps}`;
    if (geo === 'crop') base += `,crop=${W}:${H}:(iw-${W})/2:(ih-${H})/2`;
    else if (geo === 'pad') base += `,pad=${W}:${H}:(ow-iw)/2:(oh-ih)/2:color=black`;
    else if (W !== info.width || H !== info.height) base += `,crop=${W}:${H}:0:0`;
    const vparts = [`${base},setsar=1,format=yuv420p[b0]`];
    let cur = 'b0';
    let mi = 0;
    for (const m of mosaicRegions(scene)) {
      const rs = Math.max(0, m.start - start);
      const re = m.end - start;
      if (re <= 0 || rs >= dur) continue;
      const fx = m.mode === 'blur' ? `gblur=sigma=${m.sigma.toFixed(2)}` : `pixelize=w=${Math.min(1024, m.block)}:h=${Math.min(1024, m.block)}`;
      vparts.push(
        `[${cur}]split=2[m${mi}a][m${mi}b]`,
        `[m${mi}b]crop=${m.w}:${m.h}:${m.x}:${m.y},${fx}[m${mi}c]`,
        `[m${mi}a][m${mi}c]overlay=${m.x}:${m.y}:enable='gte(t,${rs.toFixed(3)})*lt(t,${re.toFixed(3)})'[m${mi}o]`,
      );
      cur = `m${mi}o`;
      mi++;
    }
    vparts.push(`[1:v]setpts=PTS-STARTPTS[ov]`, `[${cur}][ov]overlay=0:0:eof_action=pass:format=auto,format=yuv420p[v]`);
    if (graph) vparts.push(graph.filter);
    const filter = vparts.join(';');
    const enc = await resolveEncoder();
    const outTmp = path.join(work, 'out.mp4');
    const args = [
      '-hide_banner', '-loglevel', 'error', '-nostats', '-progress', 'pipe:2',
      ...decodeArgs(enc), '-protocol_whitelist', 'file', ...(start > 0 ? ['-ss', start.toFixed(3)] : []), '-i', srcPath,
      '-protocol_whitelist', 'pipe', '-f', 'rawvideo', '-pix_fmt', 'rgba', '-s', `${W}x${H}`, '-r', String(fps), '-i', 'pipe:0',
      ...audio.args,
      '-filter_complex', filter, '-map', '[v]', ...(graph ? ['-map', `[${graph.label}]`] : ['-map', '0:a:0?']),
      ...encoderArgs(enc, r.input.quality), '-c:a', 'aac', '-b:a', graph ? '192k' : '160k',
      '-t', dur.toFixed(3), '-movflags', '+faststart', '-y', outTmp,
    ];
    const ff = spawn('ffmpeg', args, { stdio: ['pipe', 'ignore', 'pipe'] });
    let stderrTail = '';
    let exited = false;
    const exit = new Promise<number>((resolve) => {
      ff.on('close', (code) => {
        exited = true;
        resolve(code ?? -1);
      });
      ff.on('error', () => {
        exited = true;
        resolve(-1);
      });
    });
    ff.stdin.on('error', () => {
      /* ffmpeg 提前退出时的 EPIPE，结果由退出码判断 */
    });
    ff.stderr.on('data', (d: Buffer) => {
      const s = d.toString();
      const m = /out_time_(?:us|ms)=(\d+)/.exec(s);
      if (m) ctx.onProgress(Math.min(0.99, Number(m[1]) / 1e6 / dur));
      for (const line of s.split('\n')) {
        if (line && !/^[a-z_0-9]+=/.test(line)) stderrTail = (stderrTail + line + '\n').slice(-2000);
      }
    });
    const timeoutMs = (60 + dur * 10) * 1000;
    const killer = setTimeout(() => ff.kill('SIGKILL'), timeoutMs);
    const onAbort = () => ff.kill('SIGKILL');
    ctx.signal.addEventListener('abort', onAbort);

    try {
      const canvas = createCanvas(W, H);
      const g = canvas.getContext('2d') as any;
      const empty = Buffer.alloc(W * H * 4);
      let prevKey: string | null = '\u0000';
      let prevBuf = empty;
      for (let i = 0; i < frames && !exited && !ctx.signal.aborted; i++) {
        const t = start + i / fps;
        const key = frameKey(scene, t);
        let buf: Buffer;
        if (key === '') buf = empty;
        else if (key !== null && key === prevKey) buf = prevBuf;
        else {
          g.clearRect(0, 0, W, H);
          drawFrame(g, scene, t);
          const d = g.getImageData(0, 0, W, H).data as Uint8ClampedArray;
          buf = Buffer.from(d.buffer, d.byteOffset, d.byteLength);
        }
        prevKey = key;
        prevBuf = buf;
        if (!ff.stdin.write(buf)) await Promise.race([new Promise((res) => ff.stdin.once('drain', res)), exit]);
      }
      ff.stdin.end();
      const code = await exit;
      if (ctx.signal.aborted) throw new RenderError('canceled', '任务已取消');
      if (code !== 0) {
        const msg = stderrTail.replaceAll(config.dataDir, '').trim().split('\n').slice(-3).join(' | ');
        throw new RenderError('ffmpeg_failed', `视频合成失败${msg ? `：${msg.slice(0, 300)}` : '（可能超时）'}`);
      }
    } finally {
      clearTimeout(killer);
      ctx.signal.removeEventListener('abort', onAbort);
      if (!exited) ff.kill('SIGKILL');
    }

    // 7. 校验并入库
    const outInfo = await probeVideo(outTmp).catch(() => null);
    if (!outInfo) throw new RenderError('ffmpeg_failed', '输出文件无法解析');
    const key = `outputs/${r.tenant_id}/${r.id}.mp4`;
    const size = fs.statSync(outTmp).size;
    moveFile(outTmp, absPath(key));
    return {
      outputKey: key,
      size,
      meta: { width: outInfo.width, height: outInfo.height, duration: Math.round(outInfo.duration * 1000) / 1000, fps, has_audio: outInfo.hasAudio, encoder: enc },
      warnings,
    };
  } finally {
    fs.rmSync(work, { recursive: true, force: true });
  }
}
