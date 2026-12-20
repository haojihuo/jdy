import { onBeforeUnmount, onMounted, ref, watch } from 'vue';

const keyOf = (sid: number | null) => `jdy2-guide-draft:${sid ?? 0}`;

function read(sid: number | null): string {
  try {
    return sessionStorage.getItem(keyOf(sid)) ?? '';
  } catch {
    return '';
  }
}

function write(sid: number | null, text: string) {
  try {
    if (text.trim()) sessionStorage.setItem(keyOf(sid), text);
    else sessionStorage.removeItem(keyOf(sid));
  } catch {
    // 无痕模式或存满了：没有草稿而已
  }
}

/**
 * 写到一半的话按对话存着，刷新、切换对话都还在；只留在这个标签页，关掉就没了。
 * switching：对话编号变了是因为用户打开了另一个对话，而不是刚建好这一个。
 */
export function useDraft(currentSession: () => number | null, switching: () => boolean) {
  const draft = ref(read(currentSession()));
  let timer: number | undefined;

  function flush() {
    window.clearTimeout(timer);
    write(currentSession(), draft.value);
  }
  watch(draft, () => {
    window.clearTimeout(timer);
    timer = window.setTimeout(flush, 300);
  });
  watch(currentSession, (next, before) => {
    window.clearTimeout(timer);
    // 传第一个附件时才建好对话：正在写的话跟过去，不清掉
    if (before === null && !switching() && draft.value) {
      write(null, '');
      write(next, draft.value);
      return;
    }
    write(before, draft.value);
    draft.value = read(next);
  });

  onMounted(() => window.addEventListener('pagehide', flush));
  onBeforeUnmount(() => {
    window.removeEventListener('pagehide', flush);
    flush();
  });

  function clearDraft() {
    draft.value = '';
    flush();
  }

  return { draft, clearDraft };
}
