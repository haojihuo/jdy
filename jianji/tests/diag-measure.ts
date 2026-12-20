// 诊断：服务端 @napi-rs/canvas measureText 宽度
import path from 'node:path';
import { GlobalFonts, createCanvas } from '@napi-rs/canvas';

const fonts = '/repo/fonts';
for (const [f, fam] of [['NotoSansSC-Bold.otf', 'Noto Sans SC'], ['NotoSerifSC-Regular.otf', 'Noto Serif SC']]) GlobalFonts.registerFromPath(path.join(fonts, f), fam);
const strings = ['帧印 一致性 Test 123', 'Test', 'T', 'e', 'AV', '帧印', '思源宋体 Serif 测试'];
const c = createCanvas(10, 10).getContext('2d') as any;
const res: any = {};
for (const [font, k] of [['700 72.00px "Noto Sans SC"', 'sans'], ['400 50.40px "Noto Serif SC"', 'serif']]) {
  c.font = font;
  res[k] = Object.fromEntries(strings.map((s) => [s, c.measureText(s).width]));
  try {
    c.fontKerning = 'none';
    res[k + '_nokern'] = Object.fromEntries(strings.map((s) => [s, c.measureText(s).width]));
    c.fontKerning = 'auto';
  } catch (e) {
    res[k + '_nokern'] = String(e);
  }
}
console.log(JSON.stringify(res, null, 1));
