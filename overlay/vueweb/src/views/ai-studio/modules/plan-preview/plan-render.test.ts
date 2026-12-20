import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import * as nodeModule from 'node:module';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { transformSync } from 'esbuild';
import { compileScript, parse } from 'vue/compiler-sfc';
import type { AiStudioPlanPreview } from '@/service/api/ai-studio';

/**
 * 原型弹窗用样例 JSON 画出来（服务端渲染成字符串）看各状态：图例、页签角标、删除线、挪、会失效的三个办法、
 * 「看技术细节」、第 2 版只标有变化的、/impact 没回来时的「正在查」。
 * .vue 在这里现编译（compiler-sfc + esbuild），element-plus 换成一个只画按钮的假组件，样式不管。
 */

const EL_STUB = `
import { h } from 'vue';
const pass = (tag, cls) => ({
  inheritAttrs: false,
  props: ['type', 'size', 'disabled', 'title', 'loading', 'text', 'plain'],
  setup(p, { slots }) {
    return () => h(tag, { class: [cls, p.type ? 'is-' + p.type : ''], disabled: p.disabled || undefined, title: p.title }, slots.default ? slots.default() : []);
  },
});
export const ElButton = pass('button', 'el-button');
`;

type Hooks = {
  resolve: (s: string, c: { parentURL?: string }, n: (s: string, c: unknown) => unknown) => unknown;
  load: (u: string, c: unknown, n: (u: string, c: unknown) => unknown) => unknown;
};
(nodeModule as unknown as { registerHooks: (hooks: Hooks) => void }).registerHooks({
  resolve(specifier, context, next) {
    if (specifier === 'element-plus') {
      return { url: `data:text/javascript,${encodeURIComponent(EL_STUB)}`, format: 'module', shortCircuit: true };
    }
    // 假组件是 data: 地址，它 import 的 vue 按本文件的位置找
    if (context.parentURL?.startsWith('data:')) return next(specifier, { ...context, parentURL: import.meta.url });
    return next(specifier, context);
  },
  load(url, context, next) {
    if (!url.startsWith('file:') || !url.endsWith('.vue')) return next(url, context);
    const filename = fileURLToPath(url);
    const { descriptor } = parse(readFileSync(filename, 'utf8'), { filename });
    const id = createHash('sha1').update(filename).digest('hex').slice(0, 8);
    const script = compileScript(descriptor, {
      id,
      inlineTemplate: true,
      templateOptions: { ssr: true, ssrCssVars: [], compilerOptions: {} },
    });
    const js = transformSync(script.content, { loader: 'ts', format: 'esm', sourcefile: filename }).code;
    return { format: 'module', source: js, shortCircuit: true };
  },
});

// 弹窗打开时挂 Esc 监听；服务端渲染没有 window，给一个空的
Object.assign(globalThis, { window: { addEventListener() {}, removeEventListener() {} } });

function sample(): AiStudioPlanPreview {
  return JSON.parse(readFileSync(new URL('./fixtures/preview.sample.json', import.meta.url), 'utf8')).data;
}

async function render(props: Record<string, unknown>): Promise<string> {
  const { createSSRApp, h } = await import('vue');
  const { renderToString } = await import('vue/server-renderer');
  const Dialog = (await import('./plan-preview-dialog.vue')).default;
  const app = createSSRApp({
    render: () =>
      h(Dialog, { open: true, loading: false, error: '', busy: false, tech: false, tab: 'overview', preview: sample(), ...props }),
  });
  const ctx: { teleports?: Record<string, string> } = {};
  await renderToString(app, ctx);
  return ctx.teleports?.body ?? '';
}

/** 有几个元素同时带着这几个 class（服务端渲染时 class 的先后和浏览器里不一样，按词比） */
const withClasses = (html: string, ...names: string[]) =>
  [...html.matchAll(/class="([^"]*)"/g)].filter((m) => names.every((n) => m[1].split(/\s+/).includes(n))).length;

const text = (html: string) => html.replace(/<!--[\s\S]*?-->/g, '').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ');

test('总览：标题、图例、第几版和比上一版、页签角标、要你定提醒、连线标签', async () => {
  const html = await render({});
  const t = text(html);
  assert.ok(t.includes('原型图 · 只是预览，系统还没改'));
  assert.ok(t.includes('第 2 版方案'));
  assert.ok(t.includes('比上一版：只动了整改单'));
  ['绿框 新增', '蓝框 修改', '红框 删除 / 断开', '灰色虚线 有关联，这次不改', '紫色虚线箭头 挪过去', '橙色虚线框 会失效，要你定'].forEach((label) =>
    assert.ok(t.includes(label), label),
  );
  assert.ok(t.includes('全局总览'));
  assert.match(t, /巡检单 3 处/);
  assert.match(t, /整改单 这版有变化/);
  assert.match(t, /复查单 新的/);
  assert.match(t, /门店档案 关联 · 不改/);
  assert.ok(t.includes('会失效，要你定：'));
  assert.ok(t.includes('一起删掉（推荐）'));
  assert.ok(t.includes('店名从这里选'), '连线标签');
  assert.ok(html.includes('stroke-dasharray="8 4"'), '挪过去的紫虚线');
  assert.ok(t.includes('不要了') && t.includes('我还要改') && t.includes('就这样做'));
  assert.ok(t.includes('还有会失效的项要你定'), '底部说明换成要你定');
  // 只有整改单那张卡挂「这版有变化」并闪
  assert.equal(withClasses(html, 'gcard', 'is-flash'), 1);
  assert.equal(withClasses(html, 'gcard', 'is-rel'), 1, '门店档案灰虚线');
  // 不出现 key / id
  assert.ok(!/col_inspect|fld_|inv_e_/.test(t), '给客户看的字里不出现 key、id');
});

test('单据页：改前 → 改后、删除线、挪、会失效的三个办法；看技术细节才出平台叫法', async () => {
  const inspect = text(await render({ tab: 'col_inspect' }));
  assert.ok(inspect.includes('手写一行字 → 从「门店档案」里选'));
  assert.ok(!inspect.includes('单行文本'), '没开技术细节不出平台叫法');
  assert.ok(inspect.includes('挪到整改单 →'));
  assert.ok(inspect.includes('老数据不会自动搬过去'));
  assert.ok(inspect.includes('正在查已有数据…'), '/impact 没回来时显示正在查');
  assert.ok(inspect.includes('检查项'), '子表画成表格');

  const html = await render({ tab: 'col_inspect', tech: true });
  assert.ok(text(html).includes('手写一行字（单行文本）'));
  assert.match(html, /class="([^"]*\bis-del\b[^"]*)" data-item="col_inspect:fld_ins_remark"/, '删除项是红框删除线');

  const fix = await render({ tab: 'col_fix' });
  const ft = text(fix);
  assert.ok(ft.includes('因为巡检单的「店名」改了'), '跟着变的首行写原因');
  assert.ok(ft.includes('一起删掉（推荐）') && ft.includes('留着，改成手填') && ft.includes('巡检单的备注不删了'));
  assert.ok(ft.includes('← 从巡检单挪来'));
  assert.ok(ft.includes('现在有 4 张在流程里'));
  assert.ok(ft.includes('「整改期限」只能看'), '审批步骤下列出这一步看哪几项');
  assert.equal(withClasses(fix, 'f', 'is-pend', 'is-flash'), 1, '会失效项这版有变化，闪');
  assert.equal(withClasses(fix, 'f', 'is-flash'), 1, '没变的项不闪');

  const recheck = text(await render({ tab: 'col_recheck' }));
  assert.ok(recheck.includes('预计'));
  assert.ok(recheck.includes('新的单据 · 整张新增'));
});

test('过期的方案：只剩〔重新出一版〕〔不要了〕，顶上说清楚', async () => {
  const preview = sample();
  preview.plan.status = 'expired';
  preview.plan.expired_reason = 'ops_unappliable';
  const t = text(await render({ preview }));
  assert.ok(t.includes('这版方案对不上了'));
  assert.ok(t.includes('重新出一版'));
  assert.ok(!t.includes('就这样做'));
});

test('断开的线：红色、线中打 ✕', async () => {
  const preview = sample();
  preview.links[1].status = 'removed';
  const html = await render({ preview });
  assert.ok(html.includes('✕'));
  assert.ok(html.includes('stroke="#dc2626"'));
});
