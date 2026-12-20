/** 第二批能力：形状 / 贴纸 / 二维码 / 打码 / 循环动画 / 数字滚动 / 音频轨 */
import { describe, expect, it } from 'vitest';
import {
  animState, audioClips, countText, drawFrame, emptyTemplate, frameKey, lintTemplate, mosaicRegions, parseTemplate, qrMatrix,
  referencedKeys, resolveInputs, resolveWindow, type Ctx2D, type Layer, type TemplateDoc,
} from '../src';

function fakeCtx(): Ctx2D & { calls: string[] } {
  const calls: string[] = [];
  const ctx: any = {
    font: '', calls, fillStyle: '', strokeStyle: '', lineWidth: 1, lineJoin: '', lineCap: '', globalAlpha: 1, textAlign: '', textBaseline: '',
    shadowColor: '', shadowBlur: 0, shadowOffsetX: 0, shadowOffsetY: 0,
    measureText: (s: string) => ({ width: [...s].length * 10 }),
    fillText: (s: string) => calls.push('fill:' + s),
    strokeText: (s: string) => calls.push('stroke:' + s),
    createLinearGradient: () => ({ addColorStop: () => calls.push('stop') }),
  };
  for (const m of ['save', 'restore', 'translate', 'rotate', 'scale', 'beginPath', 'moveTo', 'lineTo', 'arcTo', 'arc', 'ellipse', 'bezierCurveTo', 'quadraticCurveTo', 'closePath', 'fill', 'stroke', 'clip', 'fillRect', 'strokeRect', 'setLineDash', 'drawImage'])
    ctx[m] = () => calls.push(m);
  return ctx;
}

const base = {
  x: 0.5, y: 0.5, w: 0.2, opacity: 1, rotation: 0, time: { in: 0, out: 5, anchor: 'start' as const },
  enter: { type: 'none' as const, dur: 0 }, exit: { type: 'none' as const, dur: 0 }, loop: { type: 'none' as const, speed: 1 }, sfx: null,
};
const shape = (over: any = {}): Layer => ({ ...base, id: 's1', name: '底板', type: 'shape', shape: 'rect', h: 0.1, radius: 0.2, fill: { enabled: true, color: '#ff0000', color2: '#0000ff', angle: 0 }, stroke: { enabled: true, color: '#ffffff', width: 0.004 }, ...over });
const sticker = (over: any = {}): Layer => ({ ...base, id: 'k1', name: '贴纸', type: 'sticker', sticker: 'burst', color: '#ff3b5c', color2: '#ffd23f', label: '{{tag}}', label_color: '#ffffff', ...over });
const qr = (over: any = {}): Layer => ({ ...base, id: 'q1', name: '二维码', type: 'qrcode', content: '{{link}}', fg: '#000000', bg: '#ffffff', margin: 2, ecl: 'M', ...over });
const mosaic = (over: any = {}): Layer => ({ ...base, id: 'm1', name: '打码', type: 'mosaic', h: 0.2, mode: 'pixelate', strength: 50, ...over });

function doc(layers: Layer[], extra: Partial<TemplateDoc> = {}): TemplateDoc {
  const d = emptyTemplate('16:9');
  d.variables = [
    { key: 'tag', label: '角标', type: 'text', required: false, default: '热卖', max_len: 8 },
    { key: 'link', label: '链接', type: 'text', required: false, default: 'https://example.com/a', max_len: 300 },
    { key: 'bgm', label: '音乐', type: 'audio', required: false, max_len: 50 },
  ];
  d.layers = layers;
  return { ...d, ...extra };
}
const scene = (d: TemplateDoc, values: Record<string, string> = { tag: '热卖', link: 'https://example.com/a' }, duration = 10) => ({ doc: d, values, images: {}, width: 1280, height: 720, duration });

describe('兼容旧模板', () => {
  it('没有 audio / loop / sfx 字段的旧模板照常解析并补默认值', () => {
    const old = {
      schema_version: 1, canvas: { aspect: '16:9', aspect_policy: 'reject', ref_duration: 10 }, variables: [],
      layers: [{ id: 't', name: 't', type: 'text', text: 'hi', x: 0.5, y: 0.5, w: 0.5, time: { in: 0, out: 2 }, enter: { type: 'fade', dur: 0.3 }, exit: { type: 'none', dur: 0 },
        font: { family: 'Noto Sans SC', weight: 700, size: 0.05, color: '#ffffff' }, stroke: { enabled: false, color: '#000000', width: 0 }, shadow: { enabled: false, color: '#000000' }, bg: { enabled: false, color: '#000000', padding: 0, radius: 0 } }],
    };
    const r = parseTemplate(old);
    expect(r.ok).toBe(true);
    if (r.ok) {
      expect(r.doc.audio).toEqual({ base_volume: 1, normalize: false, tracks: [] });
      expect(r.doc.layers[0].loop.type).toBe('none');
      expect(r.doc.layers[0].sfx).toBeNull();
    }
  });
});

describe('校验', () => {
  it('新图层类型通过校验', () => {
    expect(parseTemplate(doc([shape(), sticker(), qr(), mosaic()])).ok).toBe(true);
  });
  it('不存在的内置音频、图层与音频轨 ID 冲突被拒绝', () => {
    const d = doc([shape()], { audio: { base_volume: 1, normalize: false, tracks: [{ id: 's1', name: '冲突', src: 'lib:nope', time: { in: 0, out: 3, anchor: 'start' }, offset: 0, volume: 1, fade_in: 0, fade_out: 0, loop: false, duck: false }] } });
    const r = parseTemplate(d);
    expect(r.ok).toBe(false);
    if (!r.ok) {
      expect(r.issues.some((i) => i.message.includes('不存在的内置音频'))).toBe(true);
      expect(r.issues.some((i) => i.message.includes('ID s1 重复'))).toBe(true);
    }
  });
  it('音频来源不允许任意字符串（路径穿越、URL 直接写进模板）', () => {
    for (const src of ['lib:../../etc/passwd', 'file:///etc/passwd', 'https://evil/x.mp3', '{{a}}{{b}}']) {
      const d: any = doc([]);
      d.audio.tracks = [{ id: 'a1', name: 'x', src, time: { in: 0, out: 1, anchor: 'start' } }];
      expect(parseTemplate(d).ok, src).toBe(false);
    }
  });
  it('变量类型错配是发布错误：文字里用音频变量、音频轨用文本变量', () => {
    const d = doc([sticker({ label: '{{bgm}}' })]);
    d.audio.tracks = [{ id: 'a1', name: '背景', src: '{{tag}}', time: { in: 0, out: 3, anchor: 'start' }, offset: 0, volume: 1, fade_in: 0, fade_out: 0, loop: false, duck: false }];
    const r = lintTemplate(d);
    expect(r.errors.some((e) => e.message.includes('需要文本变量'))).toBe(true);
    expect(r.errors.some((e) => e.message.includes('需要音频变量'))).toBe(true);
  });
  it('固定内容过长的二维码是发布错误', () => {
    // 500 个汉字 = 1500 字节，超过 H 级最大容量 1273 字节
    const r = lintTemplate(doc([qr({ content: '码'.repeat(500), ecl: 'H' })]));
    expect(r.errors.some((e) => e.message.includes('超出二维码容量'))).toBe(true);
  });
  it('引用统计包含贴纸文字、二维码、音效和音频轨', () => {
    const d = doc([sticker(), qr({ sfx: { src: '{{bgm}}', volume: 1 } })]);
    expect([...referencedKeys(d)].sort()).toEqual(['bgm', 'link', 'tag']);
  });
});

describe('音频变量', () => {
  const d = doc([]);
  it('接受 URL、asset:ID、lib:内置，拒绝其他协议', () => {
    expect(resolveInputs(d, { bgm: 'https://a.com/x.mp3' }).errors).toHaveLength(0);
    expect(resolveInputs(d, { bgm: 'asset:ast_123' }).errors).toHaveLength(0);
    expect(resolveInputs(d, { bgm: 'lib:bgm_warm' }).errors).toHaveLength(0);
    expect(resolveInputs(d, { bgm: 'file:///etc/passwd' }).errors[0].code).toBe('invalid_audio');
    expect(resolveInputs(d, { bgm: 'data:audio/wav;base64,AAAA' }).errors[0].code).toBe('invalid_audio');
  });
});

describe('数字滚动与新动画', () => {
  it('按进度滚动数字，保留千分位和小数位', () => {
    expect(countText('已服务 12,800 位学员', 0.5)).toBe('已服务 6,400 位学员');
    expect(countText('评分 4.80 分', 0)).toBe('评分 0.00 分');
    expect(countText('第 3 期 共 100 人', 1)).toBe('第 3 期 共 100 人');
    expect(countText('没有数字', 0.3)).toBe('没有数字');
  });
  it('数字滚动的文字在动画中逐帧变化，结束后显示原值', () => {
    const t: any = { ...base, id: 'c', name: 'c', type: 'text', text: '¥{{tag}}', enter: { type: 'count_up', dur: 2 },
      font: { family: 'Noto Sans SC', weight: 700, size: 0.1, color: '#fff', align: 'center', line_height: 1.25 }, stroke: { enabled: false, color: '#000000', width: 0 },
      shadow: { enabled: false, color: '#000000' }, bg: { enabled: false, color: '#000000', padding: 0, radius: 0 }, overflow: 'shrink', min_scale: 0.6, max_lines: 2 };
    const s = scene(doc([t]), { tag: '1000' });
    const at = (time: number) => { const c = fakeCtx(); drawFrame(c, s, time); return c.calls.find((x) => x.startsWith('fill:'))!; };
    expect(at(0)).toBe('fill:¥0');
    expect(Number(at(0.5).slice(6))).toBeGreaterThan(0);
    expect(Number(at(0.5).slice(6))).toBeLessThan(1000);
    expect(at(3)).toBe('fill:¥1000');
    expect(frameKey(s, 1)).toBeNull();
    expect(frameKey(s, 3)).toBe('c');
  });
  it('回弹弹出会略超过原尺寸再回落', () => {
    const l = sticker({ enter: { type: 'pop', dur: 1 } });
    const w = resolveWindow(l, 10, 10)!;
    const scales = [0.2, 0.5, 0.7, 0.9].map((t) => animState(l, t, w)!.scale);
    expect(Math.max(...scales)).toBeGreaterThan(1);
    expect(animState(l, 1.5, w)!.scale).toBe(1);
  });
  it('循环动画：闪烁改透明度、旋转改角度，期间帧不可复用', () => {
    const blink = sticker({ loop: { type: 'blink', speed: 1 } });
    const w = resolveWindow(blink, 10, 10)!;
    const alphas = new Set([0, 0.2, 0.4, 0.6, 0.8].map((t) => animState(blink, t, w)!.alpha));
    expect(alphas.size).toBeGreaterThan(1);
    const spin = sticker({ loop: { type: 'spin', speed: 1 } });
    expect(animState(spin, 1, resolveWindow(spin, 10, 10)!)!.rot).toBeCloseTo(180);
    expect(frameKey(scene(doc([blink])), 3)).toBeNull();
    expect(frameKey(scene(doc([sticker()])), 3)).toBe('k1');
  });
});

describe('二维码', () => {
  it('编码 URL 与中文，尺寸符合 QR 规格，左上角是定位图案', () => {
    for (const s of ['https://example.com/a?b=1', '帧印 二维码 测试']) {
      const m = qrMatrix(s, 'M')!;
      expect(m).not.toBeNull();
      expect((m.size - 17) % 4).toBe(0);
      for (let i = 0; i < 7; i++) {
        expect(m.dark[i]).toBe(1);
        expect(m.dark[6 * m.size + i]).toBe(1);
        expect(m.dark[i * m.size]).toBe(1);
      }
      expect(m.dark[1 * m.size + 1]).toBe(0);
    }
  });
  it('超出容量返回 null，空内容返回 null', () => {
    expect(qrMatrix('x'.repeat(3000), 'H')).toBeNull();
    expect(qrMatrix('', 'M')).toBeNull();
  });
  it('绘制时按行合并深色模块，静止时模块边长为整数像素', () => {
    const c = fakeCtx();
    const info = drawFrame(c, scene(doc([qr()])), 1);
    const rects = c.calls.filter((x) => x === 'fillRect').length;
    expect(rects).toBeGreaterThan(20);
    expect(Number.isInteger(info.boxes.q1.w)).toBe(true);
  });
});

describe('形状、贴纸、打码', () => {
  it('形状渐变填充 + 描边；贴纸带变量文字', () => {
    const c = fakeCtx();
    const info = drawFrame(c, scene(doc([shape(), sticker()])), 1);
    expect(c.calls.filter((x) => x === 'stop')).toHaveLength(2);
    expect(c.calls).toContain('stroke');
    expect(c.calls).toContain('fill:热卖');
    expect(info.boxes.s1.w).toBe(256);
    expect(info.boxes.s1.h).toBe(72);
    expect(info.boxes.k1.w).toBeCloseTo(256);
  });
  it('打码不在叠加层上绘制（出片时由 FFmpeg 处理），编辑器里只画轮廓', () => {
    const c = fakeCtx();
    const info = drawFrame(c, scene(doc([mosaic()])), 1);
    expect(c.calls.filter((x) => x !== 'save' && x !== 'restore' && x !== 'translate')).toHaveLength(0);
    expect(info.boxes.m1).toBeTruthy();
    const c2 = fakeCtx();
    drawFrame(c2, scene(doc([mosaic()])), 1, { placeholder: true });
    expect(c2.calls).toContain('strokeRect');
    expect(frameKey(scene(doc([mosaic()])), 1)).toBe('');
  });
  it('打码区域像素矩形为偶数并限制在画面内', () => {
    const r = mosaicRegions(scene(doc([mosaic({ x: 0.99, y: 0.01, w: 0.3, h: 0.3 })])))[0];
    for (const v of [r.x, r.y, r.w, r.h]) expect(v % 2).toBe(0);
    expect(r.x + r.w).toBeLessThanOrEqual(1280);
    expect(r.y).toBeGreaterThanOrEqual(0);
    expect(r.block).toBeGreaterThanOrEqual(2);
  });
});

describe('音频段', () => {
  it('音频轨按锚点换算、变量解析；音效跟随图层出现时刻', () => {
    const d = doc([sticker({ time: { in: 2, out: 4, anchor: 'start' }, sfx: { src: 'lib:sfx_pop', volume: 0.8 } })]);
    d.audio.tracks = [
      { id: 'a1', name: '背景', src: '{{bgm}}', time: { in: 0, out: 10, anchor: 'start' }, offset: 1, volume: 0.5, fade_in: 1, fade_out: 2, loop: true, duck: true },
      { id: 'a2', name: '片尾', src: 'lib:sfx_ding', time: { in: 8, out: 10, anchor: 'end' }, offset: 0, volume: 1, fade_in: 0, fade_out: 0, loop: false, duck: false },
    ];
    const clips = audioClips(scene(d, { tag: 'x', link: 'y', bgm: 'lib:bgm_warm' }, 30));
    const bg = clips.find((c) => c.id === 'a1')!;
    expect(bg.src).toBe('lib:bgm_warm');
    expect([bg.start, bg.end, bg.offset, bg.loop, bg.duck]).toEqual([0, 10, 1, true, true]);
    const end = clips.find((c) => c.id === 'a2')!;
    expect([end.start, end.end]).toEqual([28, 30]);
    const sfx = clips.find((c) => c.kind === 'sfx')!;
    expect([sfx.start, sfx.volume, sfx.src]).toEqual([2, 0.8, 'lib:sfx_pop']);
  });
  it('变量没传时跳过该音频轨', () => {
    const d = doc([]);
    d.audio.tracks = [{ id: 'a1', name: '背景', src: '{{bgm}}', time: { in: 0, out: 10, anchor: 'start' }, offset: 0, volume: 1, fade_in: 0, fade_out: 0, loop: false, duck: false }];
    expect(audioClips(scene(d, {}))).toHaveLength(0);
  });
  it('锚定片尾、出片视频更短时，开头被截掉的部分从对应位置续播', () => {
    const d = doc([]);
    d.audio.tracks = [{ id: 'a1', name: '片尾曲', src: 'lib:bgm_warm', time: { in: 2, out: 10, anchor: 'end' }, offset: 0, volume: 1, fade_in: 0, fade_out: 0, loop: false, duck: false }];
    const c = audioClips(scene(d, {}, 5))[0];
    expect([c.start, c.end, c.offset]).toEqual([0, 5, 3]);
  });
});
