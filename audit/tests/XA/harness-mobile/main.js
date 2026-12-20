import { createApp, h, nextTick, ref } from 'vue';
import RichTextEditor from '@/pages/runtime/form/components/fields/RuntimeRichTextWangEditor.vue';
import { sanitizeRichHtml } from '@/utils/core/safe-url.js';
import { poke } from './poke';

const w = window;
w.uni = { getSystemInfoSync: () => ({}), showToast() {}, getStorageSync: () => '' };
w.__hits = [];
w.__x = (n) => w.__hits.push(n);
let app = null;
const model = ref('');
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
async function unmount() { app?.unmount(); app = null; await nextTick(); }
async function mountEditor(html, o = {}) {
  await unmount();
  model.value = o.late ? '<p>旧</p>' : html;
  app = createApp({ render: () => h(RichTextEditor, { modelValue: model.value, 'onUpdate:modelValue': (v) => (model.value = v), readonly: !!o.readonly, showToolbar: !o.readonly }) });
  app.config.errorHandler = (e) => (w.__err = String(e));
  app.mount('#app');
  await wait(30);
  if (o.late) { model.value = html; await wait(30); }
}
async function inject(html) { await unmount(); document.getElementById('app').innerHTML = html; await wait(20); }
w.XA = { mountEditor, unmount, inject, poke, wait, model: () => model.value, editor: () => document.querySelector('[data-slate-editor]'), safe: { sanitizeRichHtmlByWhitelist: sanitizeRichHtml, jdy2SanitizeRichHtml: sanitizeRichHtml } };
w.__ready = true;
