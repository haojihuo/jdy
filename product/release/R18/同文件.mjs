// 列出每个补丁会改到哪些文件，找出两个以上补丁改同一个文件的地方。只读：补丁函数换成只记录文件名的假函数，不改任何文件。
// 用法：node 同文件.mjs <newcube 目录> <vueweb 目录> [只看名字里带这些字的补丁，逗号分隔]
import path from 'node:path'; import fs from 'node:fs'; import { fileURLToPath } from 'node:url';
const D = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../../overlay/patches.d');
const [newcube, vueweb, want = ''] = process.argv.slice(2).map((x, i) => (i < 2 ? path.resolve(x) : x)); const by = {};
const names = fs.readdirSync(D).filter((f) => f.endsWith('.mjs')).sort();
for (const n of names) {
  const rec = (o) => { if (o?.file) { const r = o.file.startsWith(newcube) ? 'newcube' + o.file.slice(newcube.length) : 'vueweb' + o.file.slice(vueweb.length); (by[r] ??= new Map()).set(n, (by[r].get(n) ?? 0) + 1); } return true; };
  const base = { path, fs, log() {}, warn() {}, fail() {}, die() {}, check: false };
  const ctx = new Proxy(base, { get: (t, k) => (k in t ? t[k] : rec) });
  for (const side of [{ newcube }, { vueweb }]) try { const m = await import(path.join(D, n)); if (typeof m.default === 'function') await m.default(new Proxy({ ...base, ...side }, { get: (t, k) => (k in t ? t[k] : k === 'newcube' || k === 'vueweb' ? undefined : rec) })); } catch (e) { console.error('看不了', n, Object.keys(side)[0], e.message.slice(0, 100)); }
}
const w = want.split(',').filter(Boolean);
for (const f of Object.keys(by).sort()) { const p = [...by[f].keys()]; if (p.length > 1 && (!w.length || p.some((x) => w.some((y) => x.includes(y))))) console.log(f, '\n   ', p.map((x) => `${x.replace('.mjs', '')}×${by[f].get(x)}`).join('  ')); }
