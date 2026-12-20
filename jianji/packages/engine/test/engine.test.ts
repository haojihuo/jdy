import { describe, expect, it } from 'vitest';
import {
  animState,
  drawFrame,
  emptyTemplate,
  frameKey,
  layoutText,
  lintTemplate,
  parseTemplate,
  resolveInputs,
  resolveWindow,
  sanitizeText,
  type Ctx2D,
  type TemplateDoc,
  type TextLayer,
} from '../src';

/** 假画布：每个字符宽度 = 字号 × 系数（CJK 1.0，ASCII 0.5），足够验证排版逻辑 */
function fakeCtx(): Ctx2D & { calls: string[] } {
  const calls: string[] = [];
  const ctx: any = {
    font: '',
    calls,
    fillStyle: '', strokeStyle: '', lineWidth: 1, lineJoin: '', globalAlpha: 1, textAlign: '', textBaseline: '',
    shadowColor: '', shadowBlur: 0, shadowOffsetX: 0, shadowOffsetY: 0,
    measureText(s: string) {
      const px = Number(/([\d.]+)px/.exec(ctx.font)?.[1] ?? 10);
      let w = 0;
      for (const c of s) w += c.charCodeAt(0) < 128 ? px * 0.5 : px;
      return { width: w };
    },
    fillText(s: string) { calls.push('fill:' + s); },
    strokeText(s: string) { calls.push('stroke:' + s); },
  };
  for (const m of ['save', 'restore', 'translate', 'rotate', 'scale', 'beginPath', 'moveTo', 'lineTo', 'arcTo', 'arc', 'ellipse', 'bezierCurveTo', 'quadraticCurveTo', 'closePath', 'fill', 'stroke', 'clip', 'fillRect', 'strokeRect', 'setLineDash', 'drawImage'])
    ctx[m] = () => calls.push(m);
  ctx.createLinearGradient = () => ({ addColorStop: () => calls.push('stop') });
  return ctx;
}

function textLayer(over: Partial<TextLayer> = {}): TextLayer {
  return {
    id: 't1', name: '标题', type: 'text', text: '{{title}}', x: 0.5, y: 0.5, w: 0.5, opacity: 1, rotation: 0,
    time: { in: 1, out: 5, anchor: 'start' },
    enter: { type: 'fade', dur: 0.5 }, exit: { type: 'fade', dur: 0.5 }, loop: { type: 'none', speed: 1 }, sfx: null,
    font: { family: 'Noto Sans SC', weight: 700, size: 0.1, color: '#ffffff', align: 'center', line_height: 1.25 },
    stroke: { enabled: false, color: '#000000', width: 0.05 },
    shadow: { enabled: false, color: '#00000080' },
    bg: { enabled: false, color: '#000000', padding: 0.3, radius: 0.2 },
    overflow: 'shrink', min_scale: 0.6, max_lines: 2,
    ...over,
  };
}

function doc(layers = [textLayer()]): TemplateDoc {
  const d = emptyTemplate('16:9');
  d.variables = [{ key: 'title', label: '标题', type: 'text', required: true, max_len: 20 }];
  d.layers = layers;
  return d;
}

describe('模板校验', () => {
  it('合法模板通过', () => {
    expect(parseTemplate(doc()).ok).toBe(true);
  });
  it('出点早于入点、重复变量名被拒绝', () => {
    const d: any = doc([textLayer({ time: { in: 5, out: 2, anchor: 'start' } })]);
    d.variables.push({ ...d.variables[0] });
    const r = parseTemplate(d);
    expect(r.ok).toBe(false);
    if (!r.ok) {
      expect(r.issues.some((i) => i.message.includes('重复'))).toBe(true);
      expect(r.issues.some((i) => i.message.includes('出点'))).toBe(true);
    }
  });
  it('非法颜色和越界坐标被拒绝', () => {
    const d: any = doc([textLayer({ x: 2 } as any)]);
    d.layers[0].font.color = 'red; background:url(x)';
    expect(parseTemplate(d).ok).toBe(false);
  });
  it('引用不存在的变量是发布错误', () => {
    const r = lintTemplate(doc([textLayer({ text: '{{nope}}' })]));
    expect(r.errors[0].message).toContain('nope');
  });
});

describe('变量解析', () => {
  const d = doc();
  it('缺少必填变量报错', () => {
    expect(resolveInputs(d, {}).errors[0].code).toBe('missing');
  });
  it('有默认值时使用默认值', () => {
    const d2 = doc();
    d2.variables[0].default = '默认标题';
    expect(resolveInputs(d2, {}).values.title).toBe('默认标题');
  });
  it('按码点计长，emoji 算 1 个字符', () => {
    expect(resolveInputs(d, { title: '😀'.repeat(20) }).errors).toHaveLength(0);
    expect(resolveInputs(d, { title: '😀'.repeat(21) }).errors[0].code).toBe('too_long');
  });
  it('清洗双向覆盖符和零宽字符', () => {
    expect(sanitizeText('ab‮cd​ef\u0007')).toBe('abcdef');
    expect(resolveInputs(d, { title: '价格‮991' }).values.title).toBe('价格991');
  });
  it('未知变量给警告，数字转字符串，对象报错', () => {
    const r = resolveInputs(d, { title: 199, extra: 'x' });
    expect(r.values.title).toBe('199');
    expect(r.warnings[0].key).toBe('extra');
    expect(resolveInputs(d, { title: { a: 1 } }).errors[0].code).toBe('invalid_type');
  });
  it('图片变量只接受 URL 或 asset:ID', () => {
    const d3 = emptyTemplate();
    d3.variables = [{ key: 'logo', label: 'Logo', type: 'image', required: true, max_len: 50 }];
    expect(resolveInputs(d3, { logo: 'https://a.com/x.png' }).errors).toHaveLength(0);
    expect(resolveInputs(d3, { logo: 'asset:abc_123' }).errors).toHaveLength(0);
    expect(resolveInputs(d3, { logo: 'file:///etc/passwd' }).errors[0].code).toBe('invalid_image');
    expect(resolveInputs(d3, { logo: 'javascript:alert(1)' }).errors[0].code).toBe('invalid_image');
  });
});

describe('时间与动画', () => {
  it('锚定片尾时随视频时长平移', () => {
    const l = textLayer({ time: { in: 7, out: 10, anchor: 'end' } });
    const w = resolveWindow(l, 30, 10)!;
    expect(w.start).toBeCloseTo(27);
    expect(w.end).toBeCloseTo(30);
  });
  it('超出视频时长的部分被裁掉，完全在外返回 null', () => {
    expect(resolveWindow(textLayer({ time: { in: 1, out: 20, anchor: 'start' } }), 8, 10)!.end).toBe(8);
    expect(resolveWindow(textLayer({ time: { in: 9, out: 10, anchor: 'start' } }), 5, 10)).toBeNull();
  });
  it('动画时长超过显示时长时按比例压缩', () => {
    const w = resolveWindow(textLayer({ time: { in: 0, out: 1, anchor: 'start' }, enter: { type: 'fade', dur: 1 }, exit: { type: 'fade', dur: 1 } }), 10, 10)!;
    expect(w.enterDur + w.exitDur).toBeCloseTo(1);
  });
  it('淡入淡出与区间边界', () => {
    const l = textLayer();
    const w = resolveWindow(l, 10, 10)!;
    expect(animState(l, 0.99, w)).toBeNull();
    expect(animState(l, 1, w)!.alpha).toBeCloseTo(0);
    expect(animState(l, 3, w)!.alpha).toBe(1);
    expect(animState(l, 5, w)).toBeNull();
  });
  it('上滑进入从下方开始', () => {
    const l = textLayer({ enter: { type: 'slide_up', dur: 1 } });
    const w = resolveWindow(l, 10, 10)!;
    expect(animState(l, 1, w)!.dy).toBeGreaterThan(0);
    expect(animState(l, 2.5, w)!.dy).toBe(0);
  });
});

describe('文字排版', () => {
  const W = 1000, H = 1000;
  it('放得下时不缩放', () => {
    const lay = layoutText(fakeCtx(), textLayer(), '短标题', W, H);
    expect(lay.scale).toBe(1);
    expect(lay.truncated).toBe(false);
  });
  it('稍长时自动缩小字号', () => {
    // 字号 100px，框宽 500px，6 个汉字 600px → 缩到约 0.83
    const lay = layoutText(fakeCtx(), textLayer(), '六个汉字测试', W, H);
    expect(lay.scale).toBeLessThan(1);
    expect(lay.scale).toBeGreaterThanOrEqual(0.6);
    expect(lay.textWidth).toBeLessThanOrEqual(500 + 1e-6);
    expect(lay.truncated).toBe(false);
  });
  it('太长时缩到下限后截断加省略号', () => {
    const lay = layoutText(fakeCtx(), textLayer(), '这是一个非常非常非常长的标题文字', W, H);
    expect(lay.scale).toBeCloseTo(0.6);
    expect(lay.truncated).toBe(true);
    expect(lay.lines[0].endsWith('…')).toBe(true);
  });
  it('折行模式不超过最大行数', () => {
    const lay = layoutText(fakeCtx(), textLayer({ overflow: 'wrap', max_lines: 2 }), '一二三四五六七八九十', W, H);
    expect(lay.lines.length).toBeLessThanOrEqual(2);
    for (const ln of lay.lines) expect(layoutText(fakeCtx(), textLayer({ overflow: 'ellipsis' }), ln, W, H).truncated).toBe(false);
  });
  it('换行符生成多行', () => {
    const lay = layoutText(fakeCtx(), textLayer({ overflow: 'ellipsis' }), '第一行\n第二行', W, H);
    expect(lay.lines).toEqual(['第一行', '第二行']);
  });
});

describe('绘制与帧复用', () => {
  const scene = { doc: doc(), values: { title: '你好' }, images: {}, width: 1280, height: 720, duration: 10 };
  it('可见时画出文字并返回命中框', () => {
    const ctx = fakeCtx();
    const info = drawFrame(ctx, scene, 3);
    expect(ctx.calls).toContain('fill:你好');
    expect(info.boxes.t1.w).toBeGreaterThan(0);
  });
  it('不可见时不画', () => {
    const ctx = fakeCtx();
    drawFrame(ctx, scene, 0.5);
    expect(ctx.calls.filter((c) => c.startsWith('fill:'))).toHaveLength(0);
  });
  it('动画中帧键为 null，静止时帧键稳定', () => {
    expect(frameKey(scene, 1.2)).toBeNull();
    expect(frameKey(scene, 2)).toBe('t1');
    expect(frameKey(scene, 3)).toBe('t1');
    expect(frameKey(scene, 0.2)).toBe('');
  });
  it('打字机只显示部分字符', () => {
    const d = doc([textLayer({ enter: { type: 'typewriter', dur: 2 } })]);
    const ctx = fakeCtx();
    drawFrame(ctx, { ...scene, doc: d, values: { title: '一二三四' } }, 1.2);
    const fill = ctx.calls.find((c) => c.startsWith('fill:'))!;
    expect(fill.length).toBeLessThan('fill:一二三四'.length);
  });
});
