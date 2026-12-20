// 给原型截图，用来和真功能对比。node proto.mjs 原型.html 输出目录
import { createRequire } from 'node:module';
import fs from 'node:fs';
const { chromium } = createRequire('/opt/jdy2-e2e/pw/')('playwright');
const [file, out] = process.argv.slice(2); fs.mkdirSync(out, { recursive: true });
const b = await chromium.launch({ args: ['--no-sandbox'] }); const p = await b.newPage({ viewport: { width: 1440, height: 900 } });
await p.goto('file://' + file);
for (let i = 0; i < 34; i += 1) { await p.waitForTimeout(2000); await p.screenshot({ path: `${out}/p${String(i).padStart(2, '0')}.png` }); }
await b.close();
