/**
 * 第二批能力的端到端测试：真实出片后抽帧 / 测音量检查
 * 形状、贴纸、二维码（解码校验）、打码、循环动画、数字滚动、音频轨、音效、自动压低、响度统一、音频变量。
 */
import fs from 'node:fs';
import path from 'node:path';
import jsQR from 'jsqr';
import {
  HOOK_BASE, OUT, TENANTS, api, assert, audioTrack, bareDoc, download, eq, frameAt, integratedLoudness, meanVolume, metrics, mosaicLayer, probe,
  publishedTemplate, qrLayer, regionDiff, run, shapeLayer, startHookServer, stickerLayer, test, textLayer, uploadAsset, waitRender,
} from './lib';

const K = TENANTS.b.api_key;
const hook = startHookServer();
const dir = path.join(OUT, 'features');
fs.mkdirSync(dir, { recursive: true });
const W = 1280;
const H = 720;
const timings: Record<string, number> = {};

let black = '';
let h720 = '';
let voice = '';
let toneMp3: any = null;

async function render(tpl: string, body: Record<string, any>, label: string) {
  const t0 = Date.now();
  const r = await api('POST', '/v1/renders', { key: K, body: { template_id: tpl, ...body } });
  assert(r.status === 202 || r.status === 200, `提交失败 ${r.status} ${r.text}`);
  const d = await waitRender(K, r.json.id, 300_000);
  timings[label] = Date.now() - t0;
  return d;
}
async function out(d: any, name: string) {
  eq(d.status, 'succeeded', `出片失败 ${JSON.stringify(d.error)}`);
  const f = path.join(dir, name);
  await download(d.output.url, f);
  return f;
}
/** 区域内水平方向相邻像素差（衡量细节 / 锐度） */
function detail(fr: Buffer, rect: { x: number; y: number; w: number; h: number }) {
  let s = 0;
  let n = 0;
  for (let y = rect.y; y < rect.y + rect.h; y++)
    for (let x = rect.x; x < rect.x + rect.w - 1; x++) {
      const i = (y * W + x) * 3;
      s += Math.abs(fr[i] - fr[i + 3]) + Math.abs(fr[i + 1] - fr[i + 4]) + Math.abs(fr[i + 2] - fr[i + 5]);
      n++;
    }
  return s / n;
}
function decodeQr(fr: Buffer): string | null {
  const rgba = new Uint8ClampedArray(W * H * 4);
  for (let i = 0; i < W * H; i++) {
    rgba[i * 4] = fr[i * 3];
    rgba[i * 4 + 1] = fr[i * 3 + 1];
    rgba[i * 4 + 2] = fr[i * 3 + 2];
    rgba[i * 4 + 3] = 255;
  }
  return jsQR(rgba, W, H)?.data ?? null;
}

test('准备素材', async () => {
  black = (await uploadAsset(K, 'black720.mp4')).id;
  h720 = (await uploadAsset(K, 'h720.mp4')).id;
  voice = (await uploadAsset(K, 'voice_half.mp4')).id;
  toneMp3 = await uploadAsset(K, 'tone.mp3');
  eq(toneMp3.kind, 'audio', 'mp3 识别为音频');
  assert(Math.abs(toneMp3.duration - 4) < 0.1, `mp3 时长 ${toneMp3.duration}`);
});

test('二维码：出片后用解码器扫出的内容与变量一致（含中文）', async () => {
  const doc = bareDoc({
    variables: [{ key: 'link', label: '链接', type: 'text', required: true, max_len: 300 }],
    layers: [qrLayer('q', '{{link}}', { x: 0.3, y: 0.5 }), qrLayer('q2', '帧印 · 中文二维码', { x: 0.75, y: 0.5, w: 0.2 })],
  });
  const tpl = (await publishedTemplate(K, doc, '二维码')).id;
  const link = `https://example.com/signup?org=${Date.now()}&from=zhenyin`;
  const f = await out(await render(tpl, { source: { asset_id: black }, variables: { link } }, 'qr'), 'qr.mp4');
  const fr = frameAt(f, 2, W, H);
  // 只保留左半边，分别解码两个码
  const left = Buffer.from(fr);
  const right = Buffer.from(fr);
  for (let y = 0; y < H; y++) {
    left.fill(0, (y * W + 640) * 3, (y * W + W) * 3);
    right.fill(0, y * W * 3, (y * W + 640) * 3);
  }
  eq(decodeQr(left), link, '变量二维码内容');
  eq(decodeQr(right), '帧印 · 中文二维码', '中文二维码内容');
});

test('二维码：变量内容超出容量时提交即返回 422', async () => {
  const doc = bareDoc({
    variables: [{ key: 'link', label: '链接', type: 'text', required: true, max_len: 500 }],
    layers: [qrLayer('q', '{{link}}', { ecl: 'H' })],
  });
  const tpl = (await publishedTemplate(K, doc, '二维码容量')).id;
  const r = await api('POST', '/v1/renders', { key: K, body: { template_id: tpl, source: { asset_id: black }, variables: { link: '码'.repeat(500) } } });
  eq(r.status, 422, `状态 ${r.text}`);
  assert(r.json.error.message.includes('二维码'), r.json.error.message);
});

test('形状与贴纸：出现在设定位置，渐变两端颜色不同', async () => {
  const doc = bareDoc({
    variables: [{ key: 'tag', label: '角标', type: 'text', required: false, default: '限时优惠', max_len: 8 }],
    layers: [
      shapeLayer('bar', { x: 0.5, y: 0.85, w: 0.8, h: 0.1, radius: 0, fill: { enabled: true, color: '#ff0000', color2: '#0000ff', angle: 0 } }),
      stickerLayer('stk', { x: 0.85, y: 0.25, w: 0.18, label: '{{tag}}' }),
    ],
  });
  const tpl = (await publishedTemplate(K, doc, '形状贴纸')).id;
  const f = await out(await render(tpl, { source: { asset_id: black }, variables: {} }, 'shape_sticker'), 'shape.mp4');
  const fr = frameAt(f, 2, W, H);
  const px = (x: number, y: number) => [fr[(y * W + x) * 3], fr[(y * W + x) * 3 + 1], fr[(y * W + x) * 3 + 2]];
  const l = px(200, 612);
  const r = px(1080, 612);
  metrics.gradient_ends = { left: l, right: r };
  assert(l[0] > 180 && l[2] < 80, `渐变左端应接近红色 ${l}`);
  assert(r[2] > 180 && r[0] < 80, `渐变右端应接近蓝色 ${r}`);
  const blank = Buffer.alloc(fr.length);
  assert(regionDiff(fr, blank, W, { x: 1010, y: 110, w: 160, h: 140 }) > 40, '贴纸区域有内容');
  assert(regionDiff(fr, blank, W, { x: 100, y: 100, w: 300, h: 200 }) < 2, '其他区域仍为黑色');
});

test('打码：区域内细节被抹掉，区域外与时间窗外与原片一致', async () => {
  const doc = bareDoc({
    layers: [
      mosaicLayer('pix', { x: 0.25, y: 0.5, w: 0.3, h: 0.4, mode: 'pixelate', strength: 60, time: { in: 2, out: 8, anchor: 'start' } }),
      mosaicLayer('blur', { x: 0.75, y: 0.5, w: 0.3, h: 0.4, mode: 'blur', strength: 60, time: { in: 2, out: 8, anchor: 'start' } }),
    ],
  });
  const tpl = (await publishedTemplate(K, doc, '打码')).id;
  // 满屏细节的底片（生命游戏图案），保证两个区域原本都有足够细节
  const detailVid = (await uploadAsset(K, 'detail720.mp4')).id;
  const f = await out(await render(tpl, { source: { asset_id: detailVid }, variables: {} }, 'mosaic'), 'mosaic.mp4');
  const src = '/opt/zhenyin/fixtures/detail720.mp4';
  const pixRect = { x: 220, y: 230, w: 150, h: 260 };
  const blurRect = { x: 860, y: 230, w: 150, h: 260 };
  const o5 = frameAt(f, 5, W, H);
  const s5 = frameAt(src, 5, W, H);
  const m = {
    pix_detail_src: detail(s5, pixRect), pix_detail_out: detail(o5, pixRect),
    blur_detail_src: detail(s5, blurRect), blur_detail_out: detail(o5, blurRect),
    outside_diff: regionDiff(o5, s5, W, { x: 420, y: 40, w: 440, h: 120 }),
    before_diff: regionDiff(frameAt(f, 1, W, H), frameAt(src, 1, W, H), W, pixRect),
  };
  metrics.mosaic = m;
  assert(m.pix_detail_out < m.pix_detail_src * 0.35, `马赛克区域细节应大幅降低 ${JSON.stringify(m)}`);
  assert(m.blur_detail_out < m.blur_detail_src * 0.35, `模糊区域细节应大幅降低 ${JSON.stringify(m)}`);
  // 满屏细节的底片重新编码后压缩噪声约 4~6（区域内被打码时差异是几十），阈值取 10
  assert(m.outside_diff < 10, `区域外应与原片一致 ${m.outside_diff}`);
  assert(m.before_diff < 10, `入点前应与原片一致 ${m.before_diff}`);
});

test('循环动画：闪烁贴纸在显示期间明暗交替；数字滚动逐步变大', async () => {
  const doc = bareDoc({
    layers: [
      stickerLayer('blink', { x: 0.3, y: 0.5, w: 0.2, loop: { type: 'blink', speed: 1 } }),
      textLayer('num', '12800', { x: 0.75, y: 0.5, w: 0.4, enter: { type: 'count_up', dur: 3 }, stroke: { enabled: false, color: '#000000', width: 0 }, loop: { type: 'none', speed: 1 }, sfx: null }),
    ],
  });
  const tpl = (await publishedTemplate(K, doc, '循环动画')).id;
  const f = await out(await render(tpl, { source: { asset_id: black }, variables: {} }, 'loop'), 'loop.mp4');
  const blank = Buffer.alloc(W * H * 3);
  const rect = { x: 300, y: 280, w: 160, h: 160 };
  const lv = [0.1, 0.3, 0.5, 0.7, 0.9, 1.1, 1.3].map((t) => regionDiff(frameAt(f, t, W, H), blank, W, rect));
  metrics.blink_levels = lv.map((v) => +v.toFixed(1));
  assert(Math.max(...lv) > Math.min(...lv) * 2, `闪烁应有明显明暗变化 ${lv}`);
  // 数字滚动：滚动期间与结束后的画面不同（数字在变）
  const nrect = { x: 740, y: 300, w: 440, h: 120 };
  const a = frameAt(f, 0.8, W, H);
  const b = frameAt(f, 4, W, H);
  assert(regionDiff(a, b, W, nrect) > 3, '滚动中与结束后的数字画面应不同');
  // 底片只有 6 秒，取 4 秒与 5.5 秒比较
  const still = regionDiff(frameAt(f, 4, W, H), frameAt(f, 5.5, W, H), W, nrect);
  metrics.count_still_diff = still;
  assert(still < 1, `滚动结束后保持不变 ${still}`);
});

test('音频轨：无声底片 + 内置背景音乐 + 贴纸音效，输出带音轨且音效准时', async () => {
  const doc = bareDoc({
    layers: [stickerLayer('s', { time: { in: 3, out: 6, anchor: 'start' }, sfx: { src: 'lib:sfx_ding', volume: 1 } })],
  });
  const tpl = (await publishedTemplate(K, doc, '音效')).id;
  const f = await out(await render(tpl, { source: { asset_id: black }, variables: {} }, 'sfx'), 'sfx.mp4');
  const p = probe(f);
  const a = p.streams.find((s: any) => s.codec_type === 'audio');
  assert(a, '应有音轨');
  eq(Number(a.sample_rate), 48000, '采样率');
  const before = meanVolume(f, 1, 1.5);
  const at = meanVolume(f, 3, 0.6);
  metrics.sfx_db = { before, at };
  assert(before < -70, `音效前应几乎无声 ${before}dB`);
  assert(at > -35, `音效时刻应有声音 ${at}dB`);

  const doc2 = bareDoc({ audio: { base_volume: 1, normalize: true, tracks: [audioTrack('bgm', 'lib:bgm_bright', { loop: true, fade_in: 1, fade_out: 1 })] } });
  const tpl2 = (await publishedTemplate(K, doc2, '背景音乐')).id;
  const f2 = await out(await render(tpl2, { source: { asset_id: black }, variables: {} }, 'bgm_normalize'), 'bgm.mp4');
  const lufs = integratedLoudness(f2);
  metrics.bgm_lufs = lufs;
  assert(Math.abs(lufs - -16) < 1.5, `响度统一后应约为 -16 LUFS，实际 ${lufs}`);
  assert(Math.abs(Number(probe(f2).format.duration) - 6) < 0.2, '时长与底片一致（音乐不会拉长视频）');
});

test('自动压低：原声出现后背景音乐被压低，原声消失前不受影响', async () => {
  const mk = async (duck: boolean) => {
    const doc = bareDoc({ audio: { base_volume: 1, normalize: false, tracks: [audioTrack('bgm', 'lib:bgm_tech', { loop: true, volume: 0.8, duck })] } });
    const tpl = (await publishedTemplate(K, doc, `压低-${duck}`)).id;
    return out(await render(tpl, { source: { asset_id: voice }, variables: {} }, `duck_${duck}`), `duck_${duck}.mp4`);
  };
  const on = await mk(true);
  const off = await mk(false);
  // 前 5 秒没有原声：两者一样；后 5 秒有原声：压低版本整体更小（原声相同，差别来自音乐）
  const m = {
    on_first: meanVolume(on, 1, 3), off_first: meanVolume(off, 1, 3),
    on_second: meanVolume(on, 6, 3.5), off_second: meanVolume(off, 6, 3.5),
  };
  metrics.duck = m;
  assert(Math.abs(m.on_first - m.off_first) < 1, `无原声时不应压低 ${JSON.stringify(m)}`);
  assert(m.off_second - m.on_second > 1, `有原声时应压低音乐 ${JSON.stringify(m)}`);
});

test('音频变量：上传的音频、URL 音频都能用；非音频文件给出明确错误', async () => {
  const doc = bareDoc({
    variables: [{ key: 'music', label: '音乐', type: 'audio', required: true, max_len: 50 }],
    audio: { base_volume: 0, normalize: false, tracks: [audioTrack('m', '{{music}}', { time: { in: 1, out: 6, anchor: 'start' } })] },
  });
  const p = await publishedTemplate(K, doc, '音频变量');
  const vs = await api('GET', `/v1/templates/${p.id}`, { key: K });
  eq(vs.json.variables[0].type, 'audio', '对外变量说明里是音频类型');
  const d1 = await render(p.id, { source: { asset_id: h720 }, variables: { music: `asset:${toneMp3.id}` } }, 'audio_asset');
  const f1 = await out(d1, 'audio_asset.mp4');
  // 原声音量设为 0：开头静音，1 秒后是 4 秒的 660Hz，5 秒后结束（文件只有 4 秒）
  const m = { silent: meanVolume(f1, 0.1, 0.7), tone: meanVolume(f1, 2, 2), after: meanVolume(f1, 5.3, 2) };
  metrics.audio_asset = m;
  assert(m.silent < -70 && m.tone > -30 && m.after < -70, `音频应在 1~5 秒播放 ${JSON.stringify(m)}`);
  const d2 = await render(p.id, { source: { asset_id: h720 }, variables: { music: `${HOOK_BASE}/fixtures/tone.m4a` } }, 'audio_url');
  await out(d2, 'audio_url.mp4');
  const d3 = await render(p.id, { source: { asset_id: h720 }, variables: { music: `${HOOK_BASE}/fixtures/logo.png` } }, 'audio_bad');
  eq(d3.status, 'failed', '图片当音频应失败');
  eq(d3.error.code, 'unsupported_audio', `错误码 ${JSON.stringify(d3.error)}`);
  const r4 = await api('POST', '/v1/renders', { key: K, body: { template_id: p.id, source: { asset_id: h720 }, variables: { music: 'ftp://example.com/a.mp3' } } });
  eq(r4.status, 422, '非法协议 422');
});

test('试渲染片段：音频按片段起点对齐', async () => {
  const doc = bareDoc({ audio: { base_volume: 0, normalize: false, tracks: [audioTrack('t', 'lib:sfx_ding', { time: { in: 4, out: 6, anchor: 'start' } })] } });
  const p = await publishedTemplate(K, doc, '片段对齐');
  const fd = new FormData();
  fd.append('purpose', 'sample');
  fd.append('file', new Blob([fs.readFileSync('/opt/zhenyin/fixtures/h720.mp4')]), 'h720.mp4');
  const up = await api('POST', `/api/editor/${p.id}/assets`, { cookie: p.session.cookie, form: fd, headers: { 'x-zhenyin-editor': '1' } });
  eq(up.status, 201, `示例视频 ${up.text}`);
  const pr = await api('POST', `/api/editor/${p.id}/preview`, { cookie: p.session.cookie, headers: { 'x-zhenyin-editor': '1' }, body: { doc, values: {}, start: 3, duration: 3 } });
  eq(pr.status, 202, `试渲染 ${pr.text}`);
  let r = pr.json;
  for (let i = 0; i < 120 && (r.status === 'queued' || r.status === 'running'); i++) {
    await new Promise((res) => setTimeout(res, 700));
    r = (await api('GET', `/api/editor/${p.id}/renders/${r.id}`, { cookie: p.session.cookie })).json;
  }
  const f = await out(r, 'preview_audio.mp4');
  const m = { before: meanVolume(f, 0.1, 0.7), at: meanVolume(f, 1.0, 0.5) };
  metrics.preview_audio = m;
  assert(m.before < -70 && m.at > -35, `片段第 1 秒（原片第 4 秒）应响起 ${JSON.stringify(m)}`);
});

test('图层音效数量超过上限时任务失败并说明原因', async () => {
  const layers = Array.from({ length: 26 }, (_, i) => stickerLayer(`s${i}`, { sfx: { src: 'lib:sfx_click', volume: 1 }, time: { in: i * 0.2, out: i * 0.2 + 1, anchor: 'start' } }));
  const tpl = (await publishedTemplate(K, bareDoc({ layers }), '音效过多')).id;
  const d = await render(tpl, { source: { asset_id: black }, variables: {} }, 'too_many');
  eq(d.status, 'failed', '失败');
  eq(d.error.code, 'too_many_audio', '错误码');
});

test('预览一致性素材（图形）：形状 + 贴纸 + 二维码', async () => {
  const doc = bareDoc({
    canvas: { aspect: '16:9', aspect_policy: 'reject', ref_duration: 6 },
    layers: [
      shapeLayer('bar', { x: 0.5, y: 0.82, w: 0.7, h: 0.12, radius: 0.3, fill: { enabled: true, color: '#2b58dc', color2: '#c03cff', angle: 20 }, stroke: { enabled: true, color: '#ffffff', width: 0.004 }, time: { in: 0, out: 6, anchor: 'start' } }),
      shapeLayer('dot', { shape: 'ellipse', x: 0.15, y: 0.3, w: 0.12, h: 0.2, fill: { enabled: true, color: '#ffd23f', color2: null, angle: 0 }, time: { in: 0, out: 6, anchor: 'start' } }),
      stickerLayer('star', { sticker: 'star', x: 0.4, y: 0.3, w: 0.15, time: { in: 0, out: 6, anchor: 'start' } }),
      stickerLayer('heart', { sticker: 'heart', x: 0.6, y: 0.3, w: 0.13, time: { in: 0, out: 6, anchor: 'start' } }),
      qrLayer('qr', 'https://example.com/consistency', { x: 0.85, y: 0.35, w: 0.18, time: { in: 0, out: 6, anchor: 'start' } }),
    ],
  });
  const p = await publishedTemplate(K, doc, '一致性-图形');
  const d = await render(p.id, { source: { asset_id: black }, variables: {} }, 'consistency_gfx');
  const f = await out(d, 'consistency-gfx.mp4');
  fs.mkdirSync(path.join(OUT, 'functional'), { recursive: true });
  fs.writeFileSync(path.join(OUT, 'functional', 'consistency-gfx-server.rgb'), frameAt(f, 3, W, H));
  const link = await api('POST', `/v1/templates/${p.id}/editor-sessions`, { key: K, body: { expires_in: 3600 } });
  const fd = new FormData();
  fd.append('purpose', 'sample');
  fd.append('file', new Blob([fs.readFileSync('/opt/zhenyin/fixtures/black720.webm')]), 'black720.webm');
  const up = await api('POST', `/api/editor/${p.id}/assets`, { cookie: p.session.cookie, form: fd, headers: { 'x-zhenyin-editor': '1' } });
  eq(up.status, 201, `上传示例视频 ${up.text}`);
  fs.writeFileSync(path.join(OUT, 'functional', 'consistency-gfx.json'), JSON.stringify({ template_id: p.id, editor_url: link.json.url, t: 3, values: {} }));
});

run('features').then(async (ok) => {
  metrics.timings_ms = timings;
  fs.writeFileSync(path.join(OUT, 'features-metrics.json'), JSON.stringify(metrics, null, 2));
  await hook.close();
  process.exit(ok ? 0 : 1);
});
