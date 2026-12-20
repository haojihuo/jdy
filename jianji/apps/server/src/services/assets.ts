import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import type { Readable } from 'node:stream';
import { config } from '../config';
import { q1 } from '../db';
import { MediaError, probeAudio, probeVideo } from '../media/probe';
import { readHead, sniffAudio, sniffImage, sniffVideo } from '../media/sniff';
import { absPath, moveFile, signedUrl, tmpDir } from '../storage';
import { ApiError, newId } from '../util';

export interface AssetRow {
  id: string;
  tenant_id: string;
  kind: 'image' | 'video' | 'audio';
  mime: string;
  storage_key: string;
  size_bytes: number;
  sha256: string;
  width: number | null;
  height: number | null;
  duration: number | null;
  original_name: string | null;
  created_at: Date;
}

export function assetView(a: AssetRow, fileBase?: string) {
  return {
    id: a.id,
    kind: a.kind,
    mime: a.mime,
    size_bytes: a.size_bytes,
    width: a.width,
    height: a.height,
    duration: a.duration,
    original_name: a.original_name,
    created_at: a.created_at,
    ref: `asset:${a.id}`,
    url: signedUrl(a.storage_key, 24 * 3600, fileBase).url,
  };
}

/** 校验一个本地文件是图片（只看文件头）还是视频（魔数 + ffprobe） */
export async function inspectFile(file: string, size: number) {
  const head = readHead(file);
  const img = sniffImage(head);
  if (img) {
    if (size > config.maxImageBytes) throw new ApiError(413, 'too_large', `图片超过 ${Math.round(config.maxImageBytes / 1048576)}MB 上限`);
    if (!img.width || !img.height || img.width * img.height > config.maxImagePixels)
      throw new ApiError(422, 'image_too_large', `图片尺寸 ${img.width}x${img.height} 超过上限`);
    return { kind: 'image' as const, mime: img.mime, ext: img.format === 'jpeg' ? 'jpg' : img.format, width: img.width, height: img.height, duration: null };
  }
  const asAudio = async () => {
    if (size > config.maxAudioBytes) throw new ApiError(413, 'too_large', `音频超过 ${Math.round(config.maxAudioBytes / 1048576)}MB 上限`);
    const a = await probeAudio(file);
    return { kind: 'audio' as const, mime: a.mime, ext: a.format, width: null, height: null, duration: a.duration };
  };
  try {
    if (sniffVideo(head)) {
      try {
        const v = await probeVideo(file);
        return { kind: 'video' as const, mime: v.container === 'mp4' ? 'video/mp4' : 'video/webm', ext: v.container, width: v.width, height: v.height, duration: v.duration };
      } catch (e) {
        // ftyp 容器里只有音轨：按 M4A 音频处理
        if (e instanceof MediaError && e.code === 'no_video_stream' && sniffAudio(head)) return await asAudio();
        throw e;
      }
    }
    if (sniffAudio(head)) return await asAudio();
  } catch (e) {
    if (e instanceof MediaError) throw new ApiError(422, e.code, e.message);
    throw e;
  }
  throw new ApiError(415, 'unsupported_media', '只支持 PNG / JPG / WebP 图片、MP4 / MOV / WebM 视频和 MP3 / WAV / M4A / AAC / OGG / FLAC 音频（不支持 SVG、GIF、播放列表）');
}

const KIND_LABEL = { image: '图片', video: '视频', audio: '音频' } as const;

/** 视频格式不对时的提示：直接告诉用户转成 MP4（AVI / MKV 等常见情况） */
export const VIDEO_ONLY_MESSAGE = '这里只能上传视频：只支持 MP4 / MOV / WebM，AVI、MKV 等格式请先转成 MP4 再上传';

export async function ingestStream(
  tenantId: string,
  stream: Readable & { truncated?: boolean },
  originalName: string,
  expect?: 'image' | 'video' | 'audio',
  maxBytes = 0,
): Promise<AssetRow> {
  const id = newId('ast');
  const tmp = path.join(tmpDir('uploads'), id);
  const hash = crypto.createHash('sha256');
  let size = 0;
  const out = fs.createWriteStream(tmp);
  try {
    for await (const chunk of stream) {
      size += chunk.length;
      hash.update(chunk);
      if (!out.write(chunk)) await new Promise((r) => out.once('drain', r));
    }
    await new Promise<void>((resolve, reject) => out.end((err?: Error | null) => (err ? reject(err) : resolve())));
    if (stream.truncated) throw new ApiError(413, 'too_large', `文件超过 ${Math.round(config.maxVideoBytes / 1048576)}MB 上限`);
    if (maxBytes > 0 && size > maxBytes) throw new ApiError(413, 'too_large', `${expect === 'video' ? '视频' : '文件'}不能超过 ${Math.round(maxBytes / 1048576)}MB`);
    if (size === 0) throw new ApiError(400, 'empty_file', '文件为空');
    let info: Awaited<ReturnType<typeof inspectFile>>;
    try {
      info = await inspectFile(tmp, size);
    } catch (e) {
      if (expect === 'video' && e instanceof ApiError && e.status === 415) throw new ApiError(415, 'unsupported_media', VIDEO_ONLY_MESSAGE);
      throw e;
    }
    if (expect && info.kind !== expect) throw new ApiError(415, 'unsupported_media', expect === 'video' ? VIDEO_ONLY_MESSAGE : `这里只能上传${KIND_LABEL[expect]}`);
    const key = `assets/${tenantId}/${id}.${info.ext}`;
    moveFile(tmp, absPath(key));
    const row = await q1<AssetRow>(
      `INSERT INTO assets (id, tenant_id, kind, mime, storage_key, size_bytes, sha256, width, height, duration, original_name)
       VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11) RETURNING *`,
      [id, tenantId, info.kind, info.mime, key, size, hash.digest('hex'), info.width, info.height, info.duration, originalName.slice(0, 200)],
    );
    return row!;
  } finally {
    out.destroy();
    fs.rmSync(tmp, { force: true });
  }
}

export async function getAsset(tenantId: string, id: string): Promise<AssetRow | null> {
  if (!/^[A-Za-z0-9_-]{1,64}$/.test(id)) return null;
  return q1<AssetRow>('SELECT * FROM assets WHERE id = $1 AND tenant_id = $2', [id, tenantId]);
}
