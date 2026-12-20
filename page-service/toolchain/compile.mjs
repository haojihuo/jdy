#!/usr/bin/env node
// 编译一个页面。标准输入：{"source": "…单文件组件…", "sources": ["清单里数据源的名字", …]}
// 标准输出：{"ok": bool, "errors": [{"line", "column", "rule", "message"}], "js", "css", "used_sources", "ms"}
// 不读别的文件、不连网、不执行源码。出什么事都回一段 JSON、退出码 0；退出码不是 0 说明是这个程序自己坏了。
import { compilePage } from './lib/compile-page.mjs';

const MAX_INPUT = 2 * 1024 * 1024;

async function readStdin() {
  const chunks = [];
  let size = 0;
  for await (const chunk of process.stdin) {
    size += chunk.length;
    if (size > MAX_INPUT) throw new Error('输入太大');
    chunks.push(chunk);
  }
  return Buffer.concat(chunks).toString('utf8');
}

function reply(body) {
  process.stdout.write(JSON.stringify(body), () => process.exit(0));
}

const started = Date.now();
try {
  const raw = await readStdin();
  let input;
  try {
    input = JSON.parse(raw);
  } catch {
    reply({ ok: false, errors: [{ line: null, column: null, rule: 'input', message: '编译程序收到的不是 JSON' }], js: null, css: null, used_sources: [] });
    input = null;
  }
  if (input) {
    const result = await compilePage(input);
    reply({ ...result, ms: Date.now() - started });
  }
} catch (e) {
  reply({
    ok: false,
    errors: [{ line: null, column: null, rule: 'internal', message: `编译程序出错：${String(e && e.message ? e.message : e).split('\n')[0]}` }],
    js: null,
    css: null,
    used_sources: [],
    ms: Date.now() - started,
  });
}
