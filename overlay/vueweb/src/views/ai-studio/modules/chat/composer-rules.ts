/** 输入框的规矩：什么算发送、什么要变成附件、什么文件能传。全是纯函数，方便测。 */

/** 粘贴超过这么多字就变成附件 */
export const PASTE_LIMIT = 1000;
/** 上传的地方都要让人看到这句 */
export const THIRD_PARTY_NOTICE = '附件会发送给第三方大模型（如 Kimi）分析';
export const TEXT_MAX = 20000;
export const DRAFT_TTL_MS = 14 * 24 * 60 * 60 * 1000;

/** 回车换行；Ctrl（苹果上 ⌘）+回车发送；输入法拼字时不发。规则在 utils/jdy2-send-key.ts */
export { isSendKey } from '@/utils/jdy2-send-key';

/** 按字数算，表情算一个字 */
export function charCount(text: string): number {
  return [...text].length;
}

export function shouldBecomeAttachment(text: string): boolean {
  return text.length > PASTE_LIMIT && charCount(text) > PASTE_LIMIT;
}

function stamp(now: Date): string {
  return [now.getHours(), now.getMinutes(), now.getSeconds()]
    .map((n) => String(n).padStart(2, '0'))
    .join('');
}

export function pasteFilename(now = new Date()): string {
  return `粘贴的文字-${stamp(now)}.txt`;
}

/** 截图粘进来都叫 image.png，重命名一下才分得清 */
export function imageFilename(original: string, mime: string, index = 0, now = new Date()): string {
  if (original && !/^image\.\w+$/i.test(original)) return original;
  const ext = (mime.split('/')[1] ?? 'png').replace('jpeg', 'jpg');
  return `粘贴的图片-${stamp(now)}${index > 0 ? `-${index + 1}` : ''}.${ext}`;
}

/** 从 Excel、Word 复制时剪贴板里文字和图片都有：要文字；只有图片 / 文件时才当附件 */
export function pastedFiles(data: Pick<DataTransfer, 'files' | 'getData'> | null): File[] {
  if (!data || !data.files.length) return [];
  return data.getData('text/plain').trim() ? [] : Array.from(data.files);
}

export interface FileLimits {
  ext: string[];
  maxMb: number;
  /** 一条消息最多带几个 */
  max: number;
  /** 这条消息还能再放几个 */
  room: number;
}

export interface FileCheck {
  accepted: File[];
  /** 没收下的，每条一句人话 */
  rejected: string[];
}

export function extOf(name: string): string {
  const dot = name.lastIndexOf('.');
  return dot > 0 ? name.slice(dot + 1).toLowerCase() : '';
}

export function checkFiles(files: File[], limits: FileLimits): FileCheck {
  const accepted: File[] = [];
  const rejected: string[] = [];
  const allowed = limits.ext.map((e) => e.replace(/^\./, '').toLowerCase());

  files.forEach((file) => {
    if (allowed.length && !allowed.includes(extOf(file.name))) {
      rejected.push(`「${file.name}」这种格式读不了，可以传：${allowed.join('、')}`);
    } else if (file.size === 0) {
      rejected.push(`「${file.name}」是空文件`);
    } else if (file.size > limits.maxMb * 1024 * 1024) {
      rejected.push(`「${file.name}」超过 ${limits.maxMb} MB`);
    } else if (accepted.length >= limits.room) {
      rejected.push(`「${file.name}」没收下：一条消息最多带 ${limits.max} 个附件，先发送这些再传`);
    } else {
      accepted.push(file);
    }
  });

  return { accepted, rejected };
}

export function sizeText(bytes: number): string {
  if (bytes >= 1024 * 1024) return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
  return `${Math.max(1, Math.round(bytes / 1024))} KB`;
}

// ---------- 草稿 ----------

type Store = Pick<Storage, 'getItem' | 'setItem' | 'removeItem'>;

const draftKey = (sessionId: number) => `jdy2-studio-draft:${sessionId}`;

export function loadDraft(store: Store, sessionId: number, now = Date.now()): string {
  try {
    const raw = store.getItem(draftKey(sessionId));
    if (!raw) return '';
    const saved = JSON.parse(raw) as { text?: unknown; at?: unknown };
    if (typeof saved.text !== 'string' || now - Number(saved.at ?? 0) > DRAFT_TTL_MS) {
      store.removeItem(draftKey(sessionId));
      return '';
    }
    return saved.text;
  } catch {
    return '';
  }
}

export function saveDraft(store: Store, sessionId: number, text: string, now = Date.now()) {
  try {
    if (text.trim()) store.setItem(draftKey(sessionId), JSON.stringify({ text, at: now }));
    else store.removeItem(draftKey(sessionId));
  } catch {
    // 无痕模式 / 存满了：没有草稿而已，不打扰
  }
}

const sendsKey = (sessionId: number) => `jdy2-studio-unsent:${sessionId}`;

/** 没发出去的消息也存一份：刷新页面后还在，还能重新发送 */
export function loadUnsent<T extends { createdAt: string }>(
  store: Store,
  sessionId: number,
  now = Date.now(),
): T[] {
  try {
    const list = JSON.parse(store.getItem(sendsKey(sessionId)) ?? '[]') as T[];
    if (!Array.isArray(list)) return [];
    return list.filter((s) => now - Date.parse(s.createdAt) < DRAFT_TTL_MS);
  } catch {
    return [];
  }
}

export function saveUnsent<T>(store: Store, sessionId: number, list: T[]) {
  try {
    if (list.length) store.setItem(sendsKey(sessionId), JSON.stringify(list));
    else store.removeItem(sendsKey(sessionId));
  } catch {
    // 同上
  }
}

export function newClientId(): string {
  const uuid = globalThis.crypto?.randomUUID?.();
  return uuid ?? `c${Date.now().toString(36)}${Math.random().toString(36).slice(2, 12)}`;
}
