// 真浏览器走查用的小页面：直接引用真实组件和真实清理函数，不复制代码。
import { createApp, h, nextTick, reactive, ref, shallowRef } from 'vue';
import RichTextEditor from '@/views/form-designer/modules/canvas/rich-text-editor.vue';
import * as safeUrl from '@/utils/jdy2-safe-url';
import { sanitizeMarketHtml } from '@/components/market/market-rich-text';
import * as md from '@/views/ai-insight/utils/markdown';
import DOMPurify from 'dompurify';
import { poke } from './poke';

const { renderMarkdown, traceNumbers } = md;
// 改动前的代码里没有新文件：用 glob 引，老代码也能构建
const extra = Object.assign({}, ...Object.values(import.meta.glob(['../src/utils/jdy2-rich-html.ts', './mobile-rich-html.js'], { eager: true }) as any)) as any;
const safe = { ...safeUrl, ...extra } as any;
const w = window as any;
w.__hits = [];
w.__x = (n: unknown) => w.__hits.push(n);

let app: any = null;
const model = ref('');
const comp = shallowRef<any>(null);
const wait = (ms: number) => new Promise((r) => setTimeout(r, ms));

async function unmount() {
  app?.unmount();
  app = null;
  await nextTick();
}
async function mountEditor(html: string, o: { late?: boolean; readonly?: boolean } = {}) {
  await unmount();
  model.value = o.late ? '<p>旧</p>' : html;
  const opts = reactive({ readonly: Boolean(o.readonly), showToolbar: !o.readonly });
  app = createApp({ render: () => h(RichTextEditor as any, { ref: comp, modelValue: model.value, 'onUpdate:modelValue': (v: string) => (model.value = v), ...opts }) });
  app.config.errorHandler = (e: unknown) => (w.__err = String(e));
  app.mount('#app');
  await wait(30);
  if (o.late) {
    model.value = html;
    await wait(30);
  }
}
/** 往页面里塞一段 HTML（等同 v-html），看它会不会执行 */
async function inject(html: string) {
  await unmount();
  const box = document.getElementById('app')!;
  box.innerHTML = html;
  await wait(20);
}
w.XA = { editor: () => document.querySelector('[data-slate-editor]'), sanitizeHtml: (md as any).sanitizeHtml, shared: DOMPurify, mountEditor, unmount, inject, poke, wait, model: () => model.value, safe, sanitizeMarketHtml, renderMarkdown, traceNumbers, setModel: (v: string) => (model.value = v) };
w.__ready = true;
