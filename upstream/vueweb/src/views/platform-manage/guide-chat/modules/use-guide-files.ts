import { computed, onBeforeUnmount, ref } from 'vue';
import { ElMessage } from 'element-plus';
import {
  type GuideFile,
  type GuideFileRules,
  deleteGuideFile,
  fetchGuideFiles,
  retryGuideFile,
  uploadGuideFile,
  uploadGuideText,
} from '@/service/api/ai-guide-config';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import type { StudioUpload } from '@/views/ai-studio/composables/use-studio';
import { isReading, latestFiles } from './guide-files';
import { checkFiles, newClientId, pasteFilename } from '@/views/ai-studio/modules/chat/composer-rules';

const POLL_MS = 2_500;

/** 没拿到后台的限制时先按这个，真正的限制由服务端把关 */
export const DEFAULT_RULES: GuideFileRules = {
  enabled: true,
  reason: '',
  ext: ['png', 'jpg', 'jpeg', 'webp', 'pdf', 'docx', 'xlsx', 'xls', 'csv', 'txt', 'md'],
  maxMb: 10,
  max: 10,
};

/**
 * 输入框里还没发出去的附件：上传、识别进度、重试、移除。
 * 存在服务端，刷新后还在；发出去以后跟着那条消息走，不再归这里管。
 */
export function useGuideFiles(opts: {
  /** 没有对话时先建一个：附件要挂在对话上 */
  ensureSession: () => Promise<number>;
  currentSession: () => number | null;
}) {
  const files = ref<GuideFile[]>([]);
  /** 这个对话里所有附件的最新状态，已经发出去的也在 */
  const known = ref(new Map<number, GuideFile>());
  const uploads = ref<StudioUpload[]>([]);
  const rules = ref<GuideFileRules>(DEFAULT_RULES);
  /** 粘贴的原文留一份，「恢复到输入框」时不用再取 */
  const pasted = new Map<number, string>();
  /** 已经随消息交出去的：服务端还没绑上时查到也不放回输入框 */
  const sent = new Set<number>();
  let timer: number | undefined;
  let disposed = false;

  const uploading = computed(() => uploads.value.some((u) => u.state === 'uploading'));
  /** 能跟着消息一起发的：没读出来的不发 */
  const sendable = computed(() => files.value.filter((f) => f.status !== 'failed'));
  const room = () => rules.value.max - files.value.length - uploads.value.length;

  function schedule() {
    window.clearTimeout(timer);
    const reading = [...files.value, ...known.value.values()].some((f) => isReading(f));
    if (!disposed && reading) timer = window.setTimeout(reload, POLL_MS);
  }

  async function reload() {
    window.clearTimeout(timer);
    const sid = opts.currentSession();
    if (!sid || disposed) return;
    try {
      const next = await fetchGuideFiles(sid);
      if (disposed || sid !== opts.currentSession()) return;
      rules.value = next.rules ?? rules.value;
      known.value = new Map(next.files.map((f) => [f.id, f]));
      files.value = next.files.filter((f) => !f.message_id && !sent.has(f.id));
    } catch {
      // 查不到就保留现状，下一次再试
    }
    schedule();
  }

  function reset() {
    window.clearTimeout(timer);
    files.value = [];
    known.value = new Map();
    uploads.value = [];
    pasted.clear();
  }

  async function run(item: StudioUpload) {
    try {
      const sid = await opts.ensureSession();
      const saved =
        item.text === undefined
          ? await uploadGuideFile(sid, item.file as File)
          : await uploadGuideText(sid, item.name, item.text);
      if (disposed || sid !== opts.currentSession()) return;
      if (item.text !== undefined) pasted.set(saved.id, item.text);
      files.value = [...files.value.filter((f) => f.id !== saved.id), saved];
      uploads.value = uploads.value.filter((u) => u.key !== item.key);
    } catch (e) {
      const error = jdy2ErrorMessage(e, '没传上去');
      uploads.value = uploads.value.map((u) =>
        u.key === item.key ? { ...u, state: 'failed', error } : u,
      );
    }
  }

  async function add(items: StudioUpload[]) {
    if (!items.length) return;
    uploads.value = [...uploads.value, ...items];
    for (const item of items) {
      // eslint-disable-next-line no-await-in-loop -- 一个一个传，几个大文件同时读会卡住页面
      await run(item);
    }
    await reload();
  }

  function addFiles(list: File[]) {
    const r = rules.value;
    if (!r.enabled) {
      ElMessage.warning(r.reason || '现在不能传附件');
      return;
    }
    const { accepted, rejected } = checkFiles(list, {
      ext: r.ext,
      maxMb: r.maxMb,
      max: r.max,
      room: room(),
    });
    if (rejected.length) {
      const more = rejected.length > 3 ? `；还有 ${rejected.length - 3} 个没收下` : '';
      ElMessage.warning(rejected.slice(0, 3).join('；') + more);
    }
    add(
      accepted.map((file) => ({
        key: newClientId(),
        name: file.name,
        size: file.size,
        state: 'uploading',
        error: '',
        file,
      })),
    );
  }

  /** 长文字变成附件；放不下就返回 false，照常粘贴 */
  function addText(text: string): boolean {
    if (!rules.value.enabled || room() <= 0) return false;
    const size = new TextEncoder().encode(text).length;
    add([
      { key: newClientId(), name: pasteFilename(), size, state: 'uploading', error: '', text },
    ]);
    return true;
  }

  async function retryUpload(key: string) {
    const item = uploads.value.find((u) => u.key === key);
    if (item?.state !== 'failed') return;
    uploads.value = uploads.value.map((u) =>
      u.key === key ? { ...u, state: 'uploading', error: '' } : u,
    );
    await run(item);
    await reload();
  }

  function dropUpload(key: string) {
    uploads.value = uploads.value.filter((u) => u.key !== key);
  }

  async function remove(id: number): Promise<boolean> {
    const sid = opts.currentSession();
    if (!sid) return false;
    try {
      await deleteGuideFile(sid, id);
      files.value = files.value.filter((f) => f.id !== id);
      return true;
    } catch (e) {
      ElMessage.error(jdy2ErrorMessage(e, '没有移除成功'));
      return false;
    }
  }

  async function retry(id: number) {
    const sid = opts.currentSession();
    if (!sid) return;
    try {
      await retryGuideFile(sid, id);
    } catch (e) {
      ElMessage.error(jdy2ErrorMessage(e, '重试没有成功'));
    }
    await reload();
  }

  const textOf = (id: number) => pasted.get(id);

  /** 随消息发出：先从输入框拿走；没发出去时原样放回 */
  function take(): GuideFile[] {
    const taken = sendable.value;
    taken.forEach((f) => sent.add(f.id));
    files.value = files.value.filter((f) => f.status === 'failed');
    return taken;
  }
  /** 放回输入框；其实已经绑在别的消息上的，重新查过以后会自己消失 */
  function putBack(list: GuideFile[]) {
    list.forEach((f) => sent.delete(f.id));
    const ids = new Set(files.value.map((f) => f.id));
    files.value = [...list.filter((f) => !ids.has(f.id)), ...files.value];
    reload();
  }
  const latest = (list: GuideFile[]) => latestFiles(list, known.value);

  onBeforeUnmount(() => {
    disposed = true;
    window.clearTimeout(timer);
  });

  return {
    files,
    uploads,
    rules,
    uploading,
    latest,
    reload,
    reset,
    addFiles,
    addText,
    retryUpload,
    dropUpload,
    remove,
    retry,
    textOf,
    take,
    putBack,
  };
}
