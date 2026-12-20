<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { getCaretOffsetAfterInsert } from '../../../constants/formulaFunctionCatalog';
import {
  classifyFormulaBracket,
  formulaBracketChip,
  rewriteFormulaBracketsForDisplay,
  rewriteFormulaBracketsForPersist,
} from '../../../utils/previewColumnTokens';

const props = defineProps<{
  modelValue: string;
  /** preview key → display label；缺省时 display === persist（多表联查等调用方） */
  tokenLabels?: Record<string, string> | null;
}>();

const emit = defineEmits<{
  'update:modelValue': [v: string];
}>();

const edRef = ref<HTMLDivElement | null>(null);
/** 避免 watch 与本地更新互相打架 */
let syncingFromProp = false;

/** 字段 Token：不可编辑。dataset.token = persist key；textContent = 中文展示 */
const TOKEN_CLASS = 'fe__tok';

/** 编辑器失焦后仍用于插入的最近一次选区（纯文本偏移） */
const lastSelectionRange = ref({ start: 0, end: 0 });

const isEmptyPlain = computed(() => (props.modelValue ?? '').trim() === '');

/**
 * 将公式纯文本渲染为「普通文本节点 + 字段 Token」混合 DOM。
 * 每个 Token 后追加一个空文本节点，保证光标能落在 Token 之后继续输入 >=、中文、引号串等。
 */
function renderFromPlain(root: HTMLElement, plain: string): void {
  root.replaceChildren();
  const re = /\[[^\]]+\]/g;
  let last = 0;
  let m: RegExpExecArray | null;
  while ((m = re.exec(plain)) !== null) {
    if (m.index > last) {
      root.appendChild(document.createTextNode(plain.slice(last, m.index)));
    }
    const span = document.createElement('span');
    span.className = TOKEN_CLASS;
    span.contentEditable = 'false';
    span.setAttribute('spellcheck', 'false');
    const chip = formulaBracketChip(m[0], props.tokenLabels);
    if (props.tokenLabels) {
      const persist = chip.persistToken.trim();
      const inner =
        persist.startsWith('[') && persist.endsWith(']') ? persist.slice(1, -1).trim() : persist;
      const classified = classifyFormulaBracket(
        inner,
        Object.keys(props.tokenLabels),
        props.tokenLabels,
      );
      if (!classified.ok) span.classList.add('fe__tok--bad');
    }
    span.dataset.token = chip.persistToken;
    span.textContent = chip.displayText;
    root.appendChild(span);
    root.appendChild(document.createTextNode(''));
    last = m.index + m[0].length;
  }
  if (last < plain.length) {
    root.appendChild(document.createTextNode(plain.slice(last)));
  }
}

/**
 * 从编辑器根节点还原持久化公式（chip 必须读 data-token，禁止用可见中文当 identity）。
 */
function serialize(root: HTMLElement): string {
  let expression = '';
  for (const node of Array.from(root.childNodes)) {
    if (node.nodeType === Node.ELEMENT_NODE) {
      const el = node as HTMLElement;
      if (el.classList.contains(TOKEN_CLASS)) {
        expression += el.dataset.token ?? '';
      } else {
        expression += el.textContent ?? '';
      }
    } else if (node.nodeType === Node.TEXT_NODE) {
      expression += node.textContent ?? '';
    }
  }
  return rewriteFormulaBracketsForPersist(expression.replace(/\u00A0/g, ' '), props.tokenLabels);
}

function getDisplayExpression(): string {
  const el = edRef.value;
  const persist = el ? serialize(el) : (props.modelValue ?? '');
  return rewriteFormulaBracketsForDisplay(persist, props.tokenLabels);
}

function tokenText(node: HTMLElement): string {
  return node.dataset.token ?? '';
}

/** 将 DOM 内某节点+字符偏移映射为公式纯文本偏移 */
function getPlainOffsetAt(root: HTMLElement, caretNode: Node, charOffset: number): number {
  let offset = 0;
  let found = false;

  function walk(node: Node): void {
    if (found) return;
    if (node === caretNode) {
      if (node.nodeType === Node.TEXT_NODE) {
        offset += Math.min(charOffset, (node.textContent ?? '').length);
      } else {
        offset += charOffset;
      }
      found = true;
      return;
    }
    if (node.nodeType === Node.TEXT_NODE) {
      offset += (node.textContent ?? '').length;
      return;
    }
    if (node instanceof HTMLElement && node.classList.contains(TOKEN_CLASS)) {
      const el = node;
      const tok = tokenText(el);
      if (node.contains(caretNode)) {
        offset += tok.length;
        found = true;
        return;
      }
      offset += tok.length;
      return;
    }
    if (node instanceof HTMLElement && node.tagName === 'BR') {
      if (caretNode === node) {
        offset += charOffset > 0 ? 1 : 0;
        found = true;
        return;
      }
      offset += 1;
      return;
    }
    for (const c of Array.from(node.childNodes)) {
      walk(c);
      if (found) return;
    }
  }
  walk(root);
  return offset;
}

function isSelectionInEditor(): boolean {
  const el = edRef.value;
  const sel = window.getSelection();
  if (!el || !sel || sel.rangeCount === 0) return false;
  const anchor = sel.anchorNode;
  const focus = sel.focusNode;
  return Boolean(anchor && el.contains(anchor)) || Boolean(focus && el.contains(focus));
}

/** 当前选区在纯文本公式中的起止偏移；编辑器外则使用上次保存的选区 */
function getPlainSelectionRange(root: HTMLElement): { start: number; end: number } {
  const sel = window.getSelection();
  if (!sel || sel.rangeCount === 0 || !isSelectionInEditor()) {
    return { ...lastSelectionRange.value };
  }
  const a = getPlainOffsetAt(root, sel.anchorNode!, sel.anchorOffset);
  const f = getPlainOffsetAt(root, sel.focusNode!, sel.focusOffset);
  const start = Math.min(a, f);
  const end = Math.max(a, f);
  lastSelectionRange.value = { start, end };

  return { start, end };
}

function persistSelectionFromEditor(): void {
  const el = edRef.value;
  if (!el || !isSelectionInEditor()) return;
  lastSelectionRange.value = getPlainSelectionRange(el);
}

function setPlainCaretOffset(root: HTMLElement, target: number): void {
  const sel = window.getSelection();
  if (!sel) return;
  let remain = Math.max(0, target);
  let anchorNode: Node | null = null;
  let anchorOffset = 0;

  function walk(node: Node): boolean {
    if (node.nodeType === Node.TEXT_NODE) {
      const len = (node.textContent ?? '').length;
      if (remain <= len) {
        anchorNode = node;
        anchorOffset = remain;
        return true;
      }
      remain -= len;
      return false;
    }
    if (node instanceof HTMLElement && node.classList.contains(TOKEN_CLASS)) {
      const len = tokenText(node).length;
      if (remain <= len) {
        const tn = node.firstChild;
        if (tn && tn.nodeType === Node.TEXT_NODE) {
          anchorNode = tn;
          anchorOffset = Math.min(remain, (tn.textContent ?? '').length);
        } else {
          anchorNode = node;
          anchorOffset = 0;
        }
        return true;
      }
      remain -= len;
      return false;
    }
    if (node instanceof HTMLElement && node.tagName === 'BR') {
      if (remain === 0) {
        anchorNode = node.parentNode;
        anchorOffset = Array.prototype.indexOf.call(node.parentNode?.childNodes ?? [], node);
        return true;
      }
      remain -= 1;
      return false;
    }
    for (const c of Array.from(node.childNodes)) {
      if (walk(c)) return true;
    }
    return false;
  }

  if (!walk(root) || !anchorNode) {
    const last = root.lastChild;
    if (last?.nodeType === Node.TEXT_NODE) {
      anchorNode = last;
      anchorOffset = (last.textContent ?? '').length;
    } else {
      anchorNode = root;
      anchorOffset = root.childNodes.length;
    }
  }
  const range = document.createRange();
  try {
    if (anchorNode.nodeType === Node.TEXT_NODE) {
      range.setStart(anchorNode, Math.min(anchorOffset, (anchorNode.textContent ?? '').length));
    } else {
      range.setStart(root, Math.min(anchorOffset, root.childNodes.length));
    }
    range.collapse(true);
    sel.removeAllRanges();
    sel.addRange(range);
  } catch {
    /* ignore */
  }
  lastSelectionRange.value = { start: target, end: target };
}

function applyRender(plain: string, restoreOffset?: number): void {
  const el = edRef.value;
  if (!el) return;
  syncingFromProp = true;
  const caret = restoreOffset !== undefined ? restoreOffset : getPlainSelectionRange(el).start;
  renderFromPlain(el, plain);
  nextTick(() => {
    setPlainCaretOffset(el, Math.min(caret, plain.length));
    syncingFromProp = false;
  });
}

function syncFromDom(): void {
  if (syncingFromProp) return;
  const el = edRef.value;
  if (!el) return;
  const plain = serialize(el);
  if (plain !== (props.modelValue ?? '')) {
    emit('update:modelValue', plain);
  }
  persistSelectionFromEditor();
  if (hasTypedFormulaBracketsInText(el)) {
    applyRender(plain);
  }
}

function hasTypedFormulaBracketsInText(root: HTMLElement): boolean {
  for (const node of Array.from(root.childNodes)) {
    if (node.nodeType === Node.TEXT_NODE && /\[[^\]]+\]/.test(node.textContent ?? '')) {
      return true;
    }
  }
  return false;
}

function onInput(): void {
  syncFromDom();
}

function onCompositionEnd(): void {
  syncFromDom();
}

function onPaste(e: ClipboardEvent): void {
  e.preventDefault();
  const text = e.clipboardData?.getData('text/plain') ?? '';
  if (document.queryCommandSupported?.('insertText')) {
    document.execCommand('insertText', false, text);
  } else {
    const sel = window.getSelection();
    if (sel?.rangeCount) {
      const r = sel.getRangeAt(0);
      r.deleteContents();
      r.insertNode(document.createTextNode(text));
      r.collapse(false);
      sel.removeAllRanges();
      sel.addRange(r);
    }
  }
  syncFromDom();
}

function onKeydown(e: KeyboardEvent): void {
  if (e.key !== 'Backspace') return;
  const sel = window.getSelection();
  if (!sel || sel.rangeCount === 0) return;
  const range = sel.getRangeAt(0);
  if (!range.collapsed) return;
  const node = range.startContainer;
  if (node.nodeType !== Node.TEXT_NODE || range.startOffset !== 0) return;
  const prev = node.previousSibling;
  if (!(prev instanceof HTMLElement) || !prev.classList.contains(TOKEN_CLASS)) return;
  e.preventDefault();
  prev.remove();
  syncFromDom();
}

function onEditorPointerUp(): void {
  persistSelectionFromEditor();
}

function onEditorBlur(): void {
  persistSelectionFromEditor();
}

function onDocumentSelectionChange(): void {
  if (isSelectionInEditor()) {
    persistSelectionFromEditor();
  }
}

/**
 * 在光标/选区处插入文本（严格按纯文本偏移，支持替换选中内容）。
 * 点击侧栏函数/字段前应用 mousedown.prevent 保留焦点；若已失焦则使用 lastSelectionRange。
 */
function insert(snippet: string): void {
  const el = edRef.value;
  const cur = el ? serialize(el) : (props.modelValue ?? '');
  const { start, end } = el ? getPlainSelectionRange(el) : { ...lastSelectionRange.value };
  const safeStart = Math.max(0, Math.min(start, cur.length));
  const safeEnd = Math.max(safeStart, Math.min(end, cur.length));
  const after = cur.slice(0, safeStart) + snippet + cur.slice(safeEnd);
  const caret = getCaretOffsetAfterInsert(safeStart, snippet);

  syncingFromProp = true;
  emit('update:modelValue', after);
  lastSelectionRange.value = { start: caret, end: caret };

  if (!el) {
    syncingFromProp = false;
    return;
  }

  el.focus();
  applyRender(after, caret);
}

watch(
  () => props.modelValue,
  (v) => {
    const el = edRef.value;
    if (!el || syncingFromProp) return;
    if (serialize(el) === v) return;
    const len = (v ?? '').length;
    applyRender(v ?? '', len);
    lastSelectionRange.value = { start: len, end: len };
  },
);

watch(
  () => JSON.stringify(props.tokenLabels ?? {}),
  () => {
    const el = edRef.value;
    if (!el || syncingFromProp) return;
    applyRender(props.modelValue ?? '', lastSelectionRange.value.start);
  },
);

onMounted(() => {
  const len = (props.modelValue ?? '').length;
  lastSelectionRange.value = { start: len, end: len };
  if (edRef.value) {
    applyRender(props.modelValue ?? '', len);
  }
  document.addEventListener('selectionchange', onDocumentSelectionChange);
});

onBeforeUnmount(() => {
  document.removeEventListener('selectionchange', onDocumentSelectionChange);
});

defineExpose({ insert, getDisplayExpression });
</script>

<template>
  <div class="fe">
    <div
      ref="edRef"
      class="fe__surface"
      :class="{ 'fe--empty': isEmptyPlain }"
      contenteditable="true"
      spellcheck="false"
      role="textbox"
      aria-multiline="true"
      data-placeholder="输入公式，如 IF([语文] >= 60, '及格', '不及格')"
      @input="onInput"
      @compositionend="onCompositionEnd"
      @keydown="onKeydown"
      @paste="onPaste"
      @keyup="persistSelectionFromEditor"
      @mouseup="onEditorPointerUp"
      @blur="onEditorBlur"
    />
  </div>
</template>

<style scoped>
.fe {
  width: 100%;
}
.fe__surface {
  width: 100%;
  box-sizing: border-box;
  min-height: 132px;
  max-height: 280px;
  overflow-y: auto;
  padding: 12px 14px;
  border-radius: 8px;
  border: 1px solid #dcdfe6;
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 13px;
  line-height: 1.75;
  color: #303133;
  background: #fff;
  transition:
    border-color 0.15s,
    box-shadow 0.15s;
  word-break: break-word;
  white-space: pre-wrap;
}
.fe__surface:hover {
  border-color: #c0c4cc;
}
.fe__surface:focus {
  outline: none;
  border-color: #409eff;
  box-shadow: 0 0 0 2px rgba(64, 158, 255, 0.18);
}
.fe__surface.fe--empty::before {
  content: attr(data-placeholder);
  color: #a8abb2;
  pointer-events: none;
}
.fe__surface :deep(.fe__tok) {
  display: inline-block;
  margin: 0 2px;
  padding: 2px 8px;
  border-radius: 4px;
  background: #f0f2f5;
  border: 1px solid #e4e7ed;
  color: #303133;
  font-size: 12px;
  font-weight: 500;
  vertical-align: baseline;
  user-select: all;
  cursor: default;
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
}
.fe__surface :deep(.fe__tok.fe__tok--bad) {
  background: #fde2e2;
  border-color: #f56c6c;
  color: #c45656;
}
</style>
