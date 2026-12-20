// 一份页面源码（一个 Vue 单文件组件）→ 自检 → 编成能在沙箱框架里跑的一个脚本文件 + 一个样式文件。
// 源码不可信：这里只解析、转换，从头到尾不执行它；打包时也不让它引到任何文件（只认白名单里的四个名字）。
import { createHash } from 'node:crypto';
import { compileScript, compileStyle, parse } from '@vue/compiler-sfc';
import * as esbuild from 'esbuild';
import { checkScript, checkStyle, checkTemplate } from './check.mjs';
import { ALLOWED_IMPORTS } from './rules.mjs';

const MAX_PROBLEMS = 50;

function lineOf(loc) {
  return loc && loc.start ? loc.start.line : null;
}

function vueError(e, rule = 'compile') {
  const loc = e && e.loc ? e.loc : null;
  return {
    line: loc && loc.start ? loc.start.line : null,
    column: loc && loc.start ? loc.start.column : null,
    rule,
    message: String(e && e.message ? e.message : e).split('\n')[0],
  };
}

function finish(result) {
  // 同一行同一句话只留一条，按行号排
  const seen = new Set();
  const errors = [];
  for (const p of result.errors) {
    const key = `${p.line}|${p.rule}|${p.message}`;
    if (seen.has(key)) continue;
    seen.add(key);
    errors.push({ line: p.line ?? null, column: p.column ?? null, rule: p.rule, message: p.message });
  }
  errors.sort((a, b) => (a.line ?? 1e9) - (b.line ?? 1e9));
  return { ...result, ok: errors.length === 0, errors: errors.slice(0, MAX_PROBLEMS) };
}

/**
 * @param {{source: string, sources?: string[], check_only?: boolean}} input
 * @returns {Promise<{ok: boolean, errors: {line: number|null, column: number|null, rule: string, message: string}[], js: string|null, css: string|null, used_sources: string[]}>}
 */
export async function compilePage(input) {
  const out = { ok: false, errors: [], js: null, css: null, used_sources: [] };
  let source = typeof input.source === 'string' ? input.source : '';
  const sources = new Set(Array.isArray(input.sources) ? input.sources.map(String) : []);
  const used = new Set();
  if (source.trim() === '') {
    out.errors.push({ line: null, column: null, rule: 'structure', message: '页面源码是空的' });
    return finish(out);
  }
  source = source.replace(/\r\n?/g, '\n');

  // ---- 1. 拆成块 ----
  let parsed = parse(source, { filename: 'page.vue', sourceMap: false });
  if (parsed.errors.length) {
    out.errors.push(...parsed.errors.map((e) => vueError(e, 'syntax')));
    return finish(out);
  }
  let d = parsed.descriptor;

  if (!d.template) {
    out.errors.push({ line: 1, column: null, rule: 'structure', message: '页面要有 <template> 块' });
  } else {
    if (d.template.lang && d.template.lang !== 'html') {
      out.errors.push({ line: lineOf(d.template.loc), column: null, rule: 'structure', message: `<template> 不能用 lang="${d.template.lang}"` });
    }
    if (d.template.src) {
      out.errors.push({ line: lineOf(d.template.loc), column: null, rule: 'structure', message: '<template> 不能用 src 引别的文件' });
    }
  }
  if (d.script) {
    out.errors.push({ line: lineOf(d.script.loc), column: null, rule: 'structure', message: '脚本只能写在 <script setup> 里，不能用普通的 <script>' });
  }
  if (d.scriptSetup) {
    const lang = d.scriptSetup.lang;
    if (lang && lang !== 'js' && lang !== 'ts') {
      out.errors.push({ line: lineOf(d.scriptSetup.loc), column: null, rule: 'structure', message: `<script setup> 的 lang 只能是 js 或 ts，不能是 ${lang}` });
    }
    if (d.scriptSetup.src) {
      out.errors.push({ line: lineOf(d.scriptSetup.loc), column: null, rule: 'structure', message: '<script setup> 不能用 src 引别的文件' });
    }
  }
  for (const s of d.styles) {
    if (s.lang && s.lang !== 'css') {
      out.errors.push({ line: lineOf(s.loc), column: null, rule: 'structure', message: `<style> 只能写普通 CSS，不能用 lang="${s.lang}"` });
    }
    if (s.src) {
      out.errors.push({ line: lineOf(s.loc), column: null, rule: 'structure', message: '<style> 不能用 src 引别的文件' });
    }
    if (s.module) {
      out.errors.push({ line: lineOf(s.loc), column: null, rule: 'structure', message: '<style> 不能用 module，要只管这个页面就写 scoped' });
    }
  }
  for (const b of d.customBlocks) {
    out.errors.push({ line: lineOf(b.loc), column: null, rule: 'structure', message: `不认识的块 <${b.type}>，页面只能有 <template>、<script setup>、<style>` });
  }
  if (out.errors.length) return finish(out);

  // 没写脚本的页面：补一个空的（补在最后，不动前面的行号）
  if (!d.scriptSetup) {
    // 空的块解析器会丢掉，所以放一行注释。源码里原来那个空的 <script setup> 留着也不碍事
    source = `${source.replace(/\s*$/, '')}\n<script setup>\n// 这个页面没有脚本\n</script>\n`;
    parsed = parse(source, { filename: 'page.vue', sourceMap: false });
    if (parsed.errors.length) {
      out.errors.push(...parsed.errors.map((e) => vueError(e, 'syntax')));
      return finish(out);
    }
    d = parsed.descriptor;
  }
  const ts = d.scriptSetup.lang === 'ts';

  // ---- 2. 自检 ----
  const ctx = { problems: out.errors, sources, used, ts };
  checkScript(d.scriptSetup.content, { ...ctx, startLine: d.scriptSetup.loc.start.line });
  if (d.template.ast) checkTemplate(d.template.ast, ctx);
  for (const s of d.styles) checkStyle(s.content, s.loc.start.line, out.errors);
  out.used_sources = [...used];
  if (out.errors.length) return finish(out);

  // ---- 3. 编译 ----
  const id = createHash('sha256').update(source).digest('hex').slice(0, 8);
  const scoped = d.styles.some((s) => s.scoped);
  let script;
  try {
    script = compileScript(d, {
      id,
      inlineTemplate: true,
      genDefaultAs: '__page__',
      sourceMap: false,
      templateOptions: { compilerOptions: { comments: false } },
    });
  } catch (e) {
    out.errors.push(vueError(e));
    return finish(out);
  }
  if (script.warnings && script.warnings.length) {
    // 编译器的提醒不拦，但「模板编译出错」是以提醒的形式给的
    for (const w of script.warnings) {
      if (/error/i.test(String(w))) out.errors.push({ line: null, column: null, rule: 'compile', message: String(w).split('\n')[0] });
    }
  }

  const cssParts = [];
  for (const s of d.styles) {
    const r = compileStyle({ source: s.content, filename: 'page.vue', id: `data-v-${id}`, scoped: !!s.scoped });
    if (r.errors.length) {
      for (const e of r.errors) {
        const line = typeof e.line === 'number' ? s.loc.start.line + e.line - 1 : lineOf(s.loc);
        out.errors.push({ line, column: null, rule: 'style', message: `样式有错：${String(e.reason ?? e.message).split('\n')[0]}` });
      }
    } else {
      cssParts.push(r.code);
    }
  }
  if (out.errors.length) return finish(out);

  // 编出来的代码再查一遍（模板已经变成了脚本）：前面按块查漏掉的写法到这里也过不去
  const net = { problems: [], sources, used: new Set(), ts, where: '', fixedLine: null };
  checkScript(script.content, net);
  for (const p of net.problems) {
    out.errors.push({ line: null, column: null, rule: p.rule, message: `模板里：${p.message}` });
  }
  if (out.errors.length) return finish(out);

  // ---- 4. 打成一个文件 ----
  const entry = `${script.content}\n${scoped ? `__page__.__scopeId = ${JSON.stringify(`data-v-${id}`)};\n` : ''}export default __page__;\n`;
  try {
    const built = await esbuild.build({
      stdin: { contents: entry, loader: ts ? 'ts' : 'js', sourcefile: 'page.vue', resolveDir: '/nonexistent' },
      bundle: true,
      write: false,
      format: 'iife',
      globalName: '__PG_PAGE__',
      target: 'es2019',
      minify: false,
      legalComments: 'none',
      charset: 'utf8',
      logLevel: 'silent',
      plugins: [
        {
          name: 'pg-globals',
          setup(build) {
            // 引入只认白名单；别的一律报错，esbuild 没有机会去读硬盘上的文件
            build.onResolve({ filter: /.*/ }, (args) => {
              if (Object.prototype.hasOwnProperty.call(ALLOWED_IMPORTS, args.path)) {
                return { path: args.path, namespace: 'pg-global' };
              }
              return { errors: [{ text: `不能引入 ${args.path}` }] };
            });
            build.onLoad({ filter: /.*/, namespace: 'pg-global' }, (args) => ({
              contents: `module.exports = window.${ALLOWED_IMPORTS[args.path]};`,
              loader: 'js',
            }));
          },
        },
      ],
    });
    out.js = built.outputFiles[0].text;
  } catch (e) {
    const list = e && Array.isArray(e.errors) && e.errors.length ? e.errors : [{ text: String(e && e.message ? e.message : e) }];
    for (const item of list) {
      out.errors.push({ line: null, column: null, rule: 'bundle', message: `打包出错：${item.text}` });
    }
    return finish(out);
  }
  out.css = cssParts.join('\n');
  return finish(out);
}
