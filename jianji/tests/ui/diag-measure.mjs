// 诊断：浏览器端 measureText 宽度（与服务端 tests/diag-measure.ts 对照）
import { chromium } from '@playwright/test';

const strings = ['帧印 一致性 Test 123', 'Test', 'T', 'e', 'AV', '帧印', '思源宋体 Serif 测试'];
const browser = await chromium.launch();
const page = await browser.newPage();
await page.goto(process.env.UI_BASE ?? 'http://64.83.42.197:5174/');
const out = await page.evaluate(async (strings) => {
  await document.fonts.load('700 72px "Noto Sans SC"', '帧');
  await document.fonts.load('400 50.4px "Noto Serif SC"', '帧');
  const c = document.createElement('canvas').getContext('2d');
  const res = {};
  for (const [font, k] of [['700 72.00px "Noto Sans SC"', 'sans'], ['400 50.40px "Noto Serif SC"', 'serif']]) {
    c.font = font;
    res[k] = Object.fromEntries(strings.map((s) => [s, c.measureText(s).width]));
    c.fontKerning = 'none';
    res[k + '_nokern'] = Object.fromEntries(strings.map((s) => [s, c.measureText(s).width]));
    c.fontKerning = 'auto';
  }
  return res;
}, strings);
console.log(JSON.stringify(out, null, 1));
await browser.close();
