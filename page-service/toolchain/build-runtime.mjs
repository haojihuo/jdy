#!/usr/bin/env node
// 构建沙箱框架里的运行库：dist/pg/rt/<版本>/{runtime.js, runtime.css, frame.html, shell.html, shell.js}，
// 再把现在用哪个版本写进 dist/current.json（页面服务读它）。
// runtime.js = Vue（只有运行时，不带模板编译）+ ECharts + 页面 SDK + 组件包 + 装页面的那段代码，版本都在 package.json 里钉死。
// 版本号 = runtime/VERSION + 内容摘要的前 8 位：内容一变地址就变，浏览器不会用到旧的缓存。
// 安装时跑一次（22-page-service.sh）；可以重复跑，内容没变版本号不变。
import { createHash } from 'node:crypto';
import { existsSync, mkdirSync, readdirSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { compileScript, parse } from '@vue/compiler-sfc';
import * as esbuild from 'esbuild';

const here = dirname(fileURLToPath(import.meta.url));
const src = join(here, 'runtime');
const dist = join(here, 'dist');
const KEEP_VERSIONS = 3;

const GLOBALS = { vue: 'Vue', echarts: 'echarts' };

const vuePlugin = {
  name: 'kit-vue',
  setup(build) {
    build.onResolve({ filter: /^(vue|echarts)$/ }, (args) => ({ path: args.path, namespace: 'rt-global' }));
    build.onLoad({ filter: /.*/, namespace: 'rt-global' }, (args) => ({ contents: `module.exports = window.${GLOBALS[args.path]};`, loader: 'js' }));
    build.onLoad({ filter: /\.vue$/ }, (args) => {
      const code = readFileSync(args.path, 'utf8');
      const { descriptor, errors } = parse(code, { filename: args.path, sourceMap: false });
      if (errors.length) throw errors[0];
      if (descriptor.styles.length) throw new Error(`${args.path}: 组件包的样式都写在 kit/kit.css 里`);
      const id = createHash('sha256').update(args.path).digest('hex').slice(0, 8);
      const script = compileScript(descriptor, { id, inlineTemplate: true, genDefaultAs: '__c__', sourceMap: false, templateOptions: { compilerOptions: { comments: false } } });
      return { contents: `${script.content}\nexport default __c__;\n`, loader: 'js' };
    });
  },
};

const bundle = await esbuild.build({
  entryPoints: [join(src, 'index.js')],
  bundle: true,
  write: false,
  format: 'iife',
  target: 'es2019',
  minify: true,
  legalComments: 'none',
  charset: 'utf8',
  logLevel: 'warning',
  plugins: [vuePlugin],
});

const modules = join(here, 'node_modules');
const vue = readFileSync(join(modules, 'vue', 'dist', 'vue.runtime.global.prod.js'), 'utf8');
const echarts = readFileSync(join(modules, 'echarts', 'dist', 'echarts.min.js'), 'utf8');
const pkg = (name) => JSON.parse(readFileSync(join(modules, name, 'package.json'), 'utf8')).version;

const runtimeJs = [`/* vue ${pkg('vue')} */`, vue, ';', `/* echarts ${pkg('echarts')} */`, echarts, ';', '/* page sdk + kit */', bundle.outputFiles[0].text].join('\n');
const runtimeCss = (await esbuild.transform(readFileSync(join(src, 'kit', 'kit.css'), 'utf8'), { loader: 'css', minify: true, charset: 'utf8' })).code;
const shellJs = (await esbuild.transform(readFileSync(join(src, 'shell.js'), 'utf8'), { loader: 'js', minify: true, charset: 'utf8', target: 'es2019' })).code;
const frameHtml = readFileSync(join(src, 'frame.html'), 'utf8');
const shellHtml = readFileSync(join(src, 'shell.html'), 'utf8');

const files = { 'runtime.js': runtimeJs, 'runtime.css': runtimeCss, 'shell.js': shellJs, 'frame.html': frameHtml, 'shell.html': shellHtml };
const digest = createHash('sha256');
for (const name of Object.keys(files).sort()) digest.update(name).update('\0').update(files[name]).update('\0');
const base = readFileSync(join(src, 'VERSION'), 'utf8').trim();
if (!/^[0-9]+\.[0-9]+\.[0-9]+$/.test(base)) throw new Error('runtime/VERSION 要是 1.2.3 这样的');
const version = `${base}-${digest.digest('hex').slice(0, 8)}`;

const rt = join(dist, 'pg', 'rt');
const out = join(rt, version);
mkdirSync(out, { recursive: true });
for (const [name, text] of Object.entries(files)) writeFileSync(join(out, name), text);

const current = { version, vue: pkg('vue'), echarts: pkg('echarts'), bytes: Buffer.byteLength(runtimeJs) };
const currentPath = join(dist, 'current.json');
const before = existsSync(currentPath) ? readFileSync(currentPath, 'utf8') : '';
const after = `${JSON.stringify(current, null, 2)}\n`;
if (before !== after) writeFileSync(currentPath, after);

// 旧版本留最近几个（有人的浏览器里可能还开着用旧版本的页面），再老的删掉
const others = readdirSync(rt)
  .filter((name) => name !== version && statSync(join(rt, name)).isDirectory())
  .map((name) => ({ name, at: statSync(join(rt, name)).mtimeMs }))
  .sort((a, b) => b.at - a.at);
for (const old of others.slice(KEEP_VERSIONS - 1)) rmSync(join(rt, old.name), { recursive: true, force: true });

console.log(`runtime ${version}: runtime.js ${(Buffer.byteLength(runtimeJs) / 1024).toFixed(0)} KB, runtime.css ${(Buffer.byteLength(runtimeCss) / 1024).toFixed(1)} KB`);
