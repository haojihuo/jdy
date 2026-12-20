import crypto from 'node:crypto';
import { describe, expect, it } from 'vitest';
import { AUDIO_LIBRARY, type AudioClip } from '@zhenyin/engine';
import { synthesize } from '../src/media/library';
import { sniffAudio, sniffImage, sniffVideo } from '../src/media/sniff';
import { buildAudioGraph } from '../src/render/audio-graph';
import { validKey } from '../src/storage';

const clip = (over: Partial<AudioClip> = {}): AudioClip => ({
  id: 'a1', kind: 'track', src: 'lib:bgm_bright', start: 0, end: 10, offset: 0, volume: 1, fadeIn: 0, fadeOut: 0, loop: false, duck: false, ...over,
});

describe('音频魔数', () => {
  const b = (...xs: (number | string)[]) => Buffer.concat(xs.map((x) => (typeof x === 'string' ? Buffer.from(x, 'latin1') : Buffer.from([x]))));
  it('识别 WAV / MP3 / AAC / OGG / FLAC / M4A', () => {
    expect(sniffAudio(b('RIFF', 0, 0, 0, 0, 'WAVE', 'fmt '))?.format).toBe('wav');
    expect(sniffAudio(b('ID3', 4, 0, 0, 0, 0, 0, 0, 0, 0))?.format).toBe('mp3');
    expect(sniffAudio(b(0xff, 0xfb, 0x90, 0x64))?.format).toBe('mp3');
    expect(sniffAudio(b(0xff, 0xf1, 0x50, 0x80))?.format).toBe('aac');
    expect(sniffAudio(b('OggS', 0, 2))?.format).toBe('ogg');
    expect(sniffAudio(b('fLaC', 0, 0, 0, 0x22))?.format).toBe('flac');
    expect(sniffAudio(b(0, 0, 0, 0x20, 'ftypM4A ', 0, 0, 0, 0))?.format).toBe('m4a');
  });
  it('拒绝播放列表、脚本、图片伪装', () => {
    expect(sniffAudio(Buffer.from('#EXTM3U\nhttp://127.0.0.1/a.mp3\n'))).toBeNull();
    expect(sniffAudio(Buffer.from("ffconcat version 1.0\nfile '/etc/passwd'"))).toBeNull();
    expect(sniffAudio(Buffer.from('<svg onload=alert(1)>'))).toBeNull();
    expect(sniffAudio(b(0xff, 0xd8, 0xff, 0xe0))).toBeNull();
    expect(sniffAudio(b(0xff, 0xff, 0xff, 0xff))).toBeNull();
  });
  it('图片与视频嗅探不受影响', () => {
    expect(sniffImage(b('RIFF', 0, 0, 0, 0, 'WAVE', 'fmt '))).toBeNull();
    expect(sniffVideo(b('RIFF', 0, 0, 0, 0, 'WAVE'))).toBeNull();
  });
});

describe('存储路径白名单', () => {
  it('音频扩展名允许，播放列表 / 脚本扩展名与穿越不允许', () => {
    for (const ext of ['mp3', 'wav', 'm4a', 'aac', 'ogg', 'flac']) expect(validKey(`assets/tnt_a/ast_b.${ext}`)).toBe(true);
    for (const k of ['assets/tnt_a/ast_b.m3u8', 'assets/tnt_a/ast_b.sh', 'assets/../ast_b.mp3', 'library/v1/sfx_ding.wav']) expect(validKey(k)).toBe(false);
  });
});

describe('内置音频合成', () => {
  it.each(AUDIO_LIBRARY.map((a) => [a.id, a.kind]))('%s 生成合法的 48k 立体声 WAV', (id, kind) => {
    const w = synthesize(id);
    expect(w.toString('ascii', 0, 4)).toBe('RIFF');
    expect(w.toString('ascii', 8, 12)).toBe('WAVE');
    expect(w.readUInt16LE(22)).toBe(2);
    expect(w.readUInt32LE(24)).toBe(48000);
    const seconds = (w.length - 44) / (48000 * 4);
    if (kind === 'bgm') expect(seconds).toBeGreaterThan(14);
    else expect(seconds).toBeLessThan(3);
    // 有声音且不削波
    let peak = 0;
    for (let i = 44; i < w.length; i += 2) peak = Math.max(peak, Math.abs(w.readInt16LE(i)));
    expect(peak).toBeGreaterThan(8000);
    expect(peak).toBeLessThan(32767);
  });
  it('结果确定（同一输入两次合成完全相同，可缓存）', () => {
    const h = (b: Buffer) => crypto.createHash('sha256').update(b).digest('hex');
    expect(h(synthesize('sfx_sparkle'))).toBe(h(synthesize('sfx_sparkle')));
  });
  it('背景音乐首尾无缝：循环接缝处没有突变', () => {
    const w = synthesize('bgm_warm');
    const n = (w.length - 44) / 4;
    const first = w.readInt16LE(44);
    const last = w.readInt16LE(44 + (n - 1) * 4);
    expect(Math.abs(first - last)).toBeLessThan(4000);
  });
});

describe('混音滤镜', () => {
  const base = { hasBase: true, baseVolume: 1, normalize: false, start: 0, dur: 10 };
  it('没有任何声音处理时走直接拷贝原声的快速路径', () => {
    expect(buildAudioGraph({ ...base, inputs: [] })).toBeNull();
    expect(buildAudioGraph({ ...base, hasBase: false, inputs: [] })).toBeNull();
  });
  it('只调原声音量 / 响度统一也生成滤镜', () => {
    expect(buildAudioGraph({ ...base, baseVolume: 0.5, inputs: [] })!.filter).toContain('volume=0.5');
    expect(buildAudioGraph({ ...base, normalize: true, inputs: [] })!.filter).toContain('loudnorm=I=-16');
  });
  it('音频轨裁剪、淡入淡出、延时，叠加不归一化，最后限幅', () => {
    const g = buildAudioGraph({ ...base, inputs: [{ clip: clip({ start: 2, end: 8, offset: 1.5, volume: 0.6, fadeIn: 1, fadeOut: 2 }), input: 2, fileDuration: 30 }] })!;
    expect(g.filter).toContain('[2:a]');
    expect(g.filter).toContain('atrim=start=1.5:duration=6');
    expect(g.filter).toContain('afade=t=in:st=0:d=1');
    expect(g.filter).toContain('afade=t=out:st=4:d=2');
    expect(g.filter).toContain('adelay=2000|2000');
    expect(g.filter).toContain('amix=inputs=2:duration=first:dropout_transition=0:normalize=0');
    expect(g.filter).toContain('alimiter=limit=0.97:level=0');
  });
  it('不循环的音频按文件长度截止；循环则填满区间', () => {
    const short = buildAudioGraph({ ...base, inputs: [{ clip: clip({ end: 10 }), input: 2, fileDuration: 3 }] })!;
    expect(short.filter).toContain('duration=3');
    const looped = buildAudioGraph({ ...base, inputs: [{ clip: clip({ end: 10, loop: true }), input: 2, fileDuration: 3 }] })!;
    expect(looped.filter).toContain('atrim=start=0:duration=10');
  });
  it('试渲染片段：只取落在片段内的部分并重新对齐', () => {
    const g = buildAudioGraph({ ...base, start: 5, dur: 3, inputs: [{ clip: clip({ start: 4, end: 20, fadeIn: 0.5 }), input: 2, fileDuration: 60 }, { clip: clip({ id: 'x', start: 0, end: 2 }), input: 3, fileDuration: 60 }] })!;
    expect(g.filter).toContain('atrim=start=1:duration=3');
    expect(g.filter).not.toContain('afade=t=in');
    expect(g.filter).not.toContain('[3:a]');
    expect(g.used).toHaveLength(1);
  });
  it('自动压低：以原声为侧链压缩；没有原声时不压', () => {
    const inputs = [{ clip: clip({ duck: true }), input: 2, fileDuration: 60 }, { clip: clip({ id: 'b', duck: true }), input: 3, fileDuration: 60 }];
    const g = buildAudioGraph({ ...base, inputs })!;
    expect(g.filter).toContain('asplit=3[base0][sc0][sc1]');
    expect(g.filter.match(/sidechaincompress/g)).toHaveLength(2);
    const noBase = buildAudioGraph({ ...base, hasBase: false, inputs })!;
    expect(noBase.filter).not.toContain('sidechaincompress');
    expect(noBase.filter).toContain('anullsrc');
  });
  it('同一文件被多段使用时先 asplit', () => {
    const g = buildAudioGraph({ ...base, inputs: [{ clip: clip({ start: 1, end: 2 }), input: 2, fileDuration: 1 }, { clip: clip({ id: 'b', start: 5, end: 6 }), input: 2, fileDuration: 1 }] })!;
    expect(g.filter).toContain('[2:a]asplit=2[i2_0][i2_1]');
  });
});
