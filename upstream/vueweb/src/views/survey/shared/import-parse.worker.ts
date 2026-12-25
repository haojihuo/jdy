import { parseImport } from './import-parse';

globalThis.onmessage = (e: MessageEvent<ArrayBuffer>) => {
  try {
    globalThis.postMessage({ ok: true, data: parseImport(e.data) });
  } catch (err) {
    globalThis.postMessage({ ok: false, message: err instanceof Error ? err.message : '文件读不了' });
  }
};
