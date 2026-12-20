import { ref } from 'vue';

export const CUSTOM_BODY_VARIABLE_PATTERN = /\{\{([^{}]+)\}\}/g;

const HISTORY_LIMIT = 80;

export function createCustomBodyVariableChip(name: string, displayLabel?: string) {
  const chip = document.createElement('span');
  chip.className = 'message-push-custom-body-editor__chip';
  chip.contentEditable = 'false';
  chip.draggable = true;
  chip.dataset.variable = name;
  chip.setAttribute('aria-label', `锁定变量 ${name}，可拖动或剪切后粘贴调整位置`);

  const icon = document.createElement('span');
  icon.className = 'message-push-custom-body-editor__chip-icon';
  icon.setAttribute('aria-hidden', 'true');

  const label = document.createElement('span');
  label.className = 'message-push-custom-body-editor__chip-label';
  label.textContent = displayLabel?.trim() || `{{${name}}}`;

  chip.append(icon, label);
  return chip;
}

export function serializeCustomBodyNode(node: Node): string {
  if (node.nodeType === Node.TEXT_NODE) {
    return node.textContent ?? '';
  }
  if (!(node instanceof HTMLElement)) {
    return '';
  }
  if (node.dataset.variable) {
    return `{{${node.dataset.variable}}}`;
  }
  if (node.tagName === 'BR') {
    return '\n';
  }
  const childText = Array.from(node.childNodes).map(serializeCustomBodyNode).join('');
  if (node.tagName === 'DIV' || node.tagName === 'P') {
    const next = node.nextSibling;
    if (next) {
      return `${childText}\n`;
    }
  }
  return childText;
}

function getRangeFromPoint(x: number, y: number): Range | null {
  if (document.caretRangeFromPoint) {
    return document.caretRangeFromPoint(x, y);
  }
  const caret = document.caretPositionFromPoint?.(x, y);
  if (!caret) return null;
  const range = document.createRange();
  range.setStart(caret.offsetNode, caret.offset);
  range.collapse(true);
  return range;
}

function selectChip(chip: HTMLElement) {
  const range = document.createRange();
  range.selectNode(chip);
  const selection = window.getSelection();
  selection?.removeAllRanges();
  selection?.addRange(range);
}

const boundChipMoveEditors = new WeakSet<HTMLElement>();

/* eslint-disable max-params -- chip drag/content callbacks keep explicit args */
function bindEditorChipMoveHandlers(
  editor: HTMLElement,
  getDraggedChip: () => HTMLElement | null,
  setDraggedChip: (chip: HTMLElement | null) => void,
  onContentChange: () => void,
) {
  if (boundChipMoveEditors.has(editor)) return;
  boundChipMoveEditors.add(editor);

  editor.addEventListener('dragover', (event) => {
    if (!getDraggedChip()) return;
    event.preventDefault();
    if (event.dataTransfer) {
      event.dataTransfer.dropEffect = 'move';
    }
  });

  editor.addEventListener('drop', (event) => {
    const draggedChip = getDraggedChip();
    if (!draggedChip || !editor.contains(draggedChip)) return;

    event.preventDefault();
    const variableName = draggedChip.dataset.variable?.trim() ?? '';
    if (!variableName) return;

    const range = getRangeFromPoint(event.clientX, event.clientY);
    if (!range || !editor.contains(range.startContainer)) return;

    if (draggedChip.contains(range.startContainer) || range.startContainer === draggedChip) {
      return;
    }

    range.collapse(true);
    const existingLabel =
      draggedChip.querySelector('.message-push-custom-body-editor__chip-label')?.textContent ||
      undefined;
    const nextChip = createCustomBodyVariableChip(variableName, existingLabel);
    range.insertNode(nextChip);
    draggedChip.remove();
    setDraggedChip(null);
    bindChipMoveHandlers(nextChip, getDraggedChip, setDraggedChip);
    onContentChange();
  });
}

function bindChipMoveHandlers(
  chip: HTMLElement,
  getDraggedChip: () => HTMLElement | null,
  setDraggedChip: (chip: HTMLElement | null) => void,
) {
  if (chip.dataset.moveBound === 'true') return;
  chip.dataset.moveBound = 'true';

  // 不要在 mousedown 上 preventDefault，否则会打断 HTML5 拖拽
  chip.addEventListener('click', (event) => {
    event.preventDefault();
    selectChip(chip);
  });

  chip.addEventListener('dragstart', (event) => {
    setDraggedChip(chip);
    selectChip(chip);
    chip.classList.add('is-dragging');
    event.dataTransfer?.setData('text/plain', `{{${chip.dataset.variable ?? ''}}}`);
    if (event.dataTransfer) {
      event.dataTransfer.effectAllowed = 'move';
    }
  });

  chip.addEventListener('dragend', () => {
    chip.classList.remove('is-dragging');
    if (getDraggedChip() === chip) {
      setDraggedChip(null);
    }
  });
}

function enhanceEditorChips(
  editor: HTMLElement,
  getDraggedChip: () => HTMLElement | null,
  setDraggedChip: (chip: HTMLElement | null) => void,
  onContentChange: () => void,
  _getVariableDisplayLabel?: (name: string) => string,
) {
  bindEditorChipMoveHandlers(editor, getDraggedChip, setDraggedChip, onContentChange);
  editor.querySelectorAll<HTMLElement>('[data-variable]').forEach((chip) => {
    bindChipMoveHandlers(chip, getDraggedChip, setDraggedChip);
  });
}

function renderCustomBodyEditorContent(
  editor: HTMLElement,
  content: string,
  getDraggedChip: () => HTMLElement | null,
  setDraggedChip: (chip: HTMLElement | null) => void,
  onContentChange: () => void,
  getVariableDisplayLabel?: (name: string) => string,
) {
  editor.innerHTML = '';
  if (!content) return;

  let lastIndex = 0;
  for (const match of content.matchAll(CUSTOM_BODY_VARIABLE_PATTERN)) {
    const index = match.index ?? 0;
    const variableName = match[1]?.trim() ?? '';
    if (index > lastIndex) {
      editor.append(document.createTextNode(content.slice(lastIndex, index)));
    }
    if (variableName) {
      editor.append(
        createCustomBodyVariableChip(variableName, getVariableDisplayLabel?.(variableName)),
      );
    }
    lastIndex = index + match[0].length;
  }

  if (lastIndex < content.length) {
    editor.append(document.createTextNode(content.slice(lastIndex)));
  }

  enhanceEditorChips(
    editor,
    getDraggedChip,
    setDraggedChip,
    onContentChange,
    getVariableDisplayLabel,
  );
}
/* eslint-enable max-params */

function serializeCustomBodyEditorContent(editor: HTMLElement) {
  return Array.from(editor.childNodes).map(serializeCustomBodyNode).join('');
}

function createCustomBodyFragmentFromContent(
  content: string,
  getVariableDisplayLabel?: (name: string) => string,
) {
  const fragment = document.createDocumentFragment();
  let lastIndex = 0;
  for (const match of content.matchAll(CUSTOM_BODY_VARIABLE_PATTERN)) {
    const index = match.index ?? 0;
    const variableName = match[1]?.trim() ?? '';
    if (index > lastIndex) {
      fragment.append(document.createTextNode(content.slice(lastIndex, index)));
    }
    if (variableName) {
      fragment.append(
        createCustomBodyVariableChip(variableName, getVariableDisplayLabel?.(variableName)),
      );
    }
    lastIndex = index + match[0].length;
  }
  if (lastIndex < content.length) {
    fragment.append(document.createTextNode(content.slice(lastIndex)));
  }
  return fragment;
}

export function useCustomBodyEditor(
  getContent: () => string,
  setContent: (value: string) => void,
  getVariableDisplayLabel?: (name: string) => string,
) {
  const editorRef = ref<HTMLDivElement | null>(null);
  const isComposing = ref(false);
  let syncingFromModel = false;
  let applyingHistory = false;
  let savedRange: Range | null = null;
  let hadValidSelection = false;
  let draggedChip: HTMLElement | null = null;
  const historyStack: string[] = [];
  let historyIndex = -1;

  const getDraggedChip = () => draggedChip;
  const setDraggedChip = (chip: HTMLElement | null) => {
    draggedChip = chip;
  };

  function resolveChipLabel(name: string) {
    return getVariableDisplayLabel?.(name) || `{{${name}}}`;
  }

  function pushHistory(content: string) {
    if (applyingHistory) return;
    if (historyIndex >= 0 && historyStack[historyIndex] === content) return;
    historyStack.splice(historyIndex + 1);
    historyStack.push(content);
    if (historyStack.length > HISTORY_LIMIT) {
      historyStack.shift();
    }
    historyIndex = historyStack.length - 1;
  }

  function applyHistoryContent(content: string) {
    applyingHistory = true;
    setContent(content);
    const editor = editorRef.value;
    if (editor) {
      syncingFromModel = true;
      renderCustomBodyEditorContent(
        editor,
        content,
        getDraggedChip,
        setDraggedChip,
        syncModelFromEditor,
        resolveChipLabel,
      );
      syncingFromModel = false;
    }
    applyingHistory = false;
  }

  function undo() {
    if (historyIndex <= 0) return false;
    historyIndex -= 1;
    applyHistoryContent(historyStack[historyIndex] ?? '');
    return true;
  }

  function redo() {
    if (historyIndex >= historyStack.length - 1) return false;
    historyIndex += 1;
    applyHistoryContent(historyStack[historyIndex] ?? '');
    return true;
  }

  function syncModelFromEditor() {
    const editor = editorRef.value;
    if (!editor || syncingFromModel || isComposing.value) return;
    const next = serializeCustomBodyEditorContent(editor);
    if (next !== getContent()) {
      setContent(next);
      pushHistory(next);
    }
  }

  function syncEditorFromModel() {
    const editor = editorRef.value;
    if (!editor) return;
    const content = getContent();
    syncingFromModel = true;
    renderCustomBodyEditorContent(
      editor,
      content,
      getDraggedChip,
      setDraggedChip,
      syncModelFromEditor,
      resolveChipLabel,
    );
    syncingFromModel = false;
    savedRange = null;
    hadValidSelection = false;
    if (!applyingHistory) {
      pushHistory(content);
    }
  }

  /** 仅刷新 chip 展示文案（选业务场景后把系统/表单名显示出来） */
  function refreshVariableDisplayLabels() {
    const editor = editorRef.value;
    if (!editor) return;
    editor.querySelectorAll<HTMLElement>('[data-variable]').forEach((chip) => {
      const name = chip.dataset.variable?.trim() ?? '';
      if (!name) return;
      const labelEl = chip.querySelector('.message-push-custom-body-editor__chip-label');
      if (labelEl) {
        labelEl.textContent = resolveChipLabel(name);
      }
    });
  }

  function getInsertRange() {
    const editor = editorRef.value;
    if (!editor) return null;

    if (savedRange && editor.contains(savedRange.startContainer)) {
      return savedRange.cloneRange();
    }

    const selection = window.getSelection();
    if (selection && selection.rangeCount > 0) {
      const range = selection.getRangeAt(0);
      if (editor.contains(range.commonAncestorContainer)) {
        return range.cloneRange();
      }
    }

    return null;
  }

  function saveSelection() {
    const editor = editorRef.value;
    const selection = window.getSelection();
    if (!editor || !selection || selection.rangeCount === 0) {
      hadValidSelection = false;
      savedRange = null;
      return false;
    }

    const range = selection.getRangeAt(0);
    if (editor.contains(range.commonAncestorContainer) && range.collapsed) {
      savedRange = range.cloneRange();
      hadValidSelection = true;
      return true;
    }

    hadValidSelection = false;
    savedRange = null;
    return false;
  }

  function hasSavedCursor() {
    const editor = editorRef.value;
    return Boolean(hadValidSelection && savedRange && editor?.contains(savedRange.startContainer));
  }

  function insertAtCursor(content: string) {
    const editor = editorRef.value;
    if (!editor || !content) return false;

    editor.focus();
    const range = getInsertRange();
    if (!range) return false;

    range.deleteContents();
    range.insertNode(createCustomBodyFragmentFromContent(content, resolveChipLabel));
    enhanceEditorChips(
      editor,
      getDraggedChip,
      setDraggedChip,
      syncModelFromEditor,
      resolveChipLabel,
    );
    range.collapse(false);

    const selection = window.getSelection();
    selection?.removeAllRanges();
    selection?.addRange(range);
    savedRange = range.cloneRange();
    hadValidSelection = true;

    syncModelFromEditor();
    return true;
  }

  function removeAdjacentChip(direction: 'before' | 'after') {
    const selection = window.getSelection();
    if (!selection || selection.rangeCount === 0) return false;

    const range = selection.getRangeAt(0);
    if (!range.collapsed) return false;

    const container = range.startContainer;
    const offset = range.startOffset;

    if (container.nodeType === Node.TEXT_NODE) {
      const textNode = container as Text;
      if (direction === 'before' && offset === 0) {
        const prev = textNode.previousSibling;
        if (prev instanceof HTMLElement && prev.dataset.variable) {
          prev.remove();
          syncModelFromEditor();
          return true;
        }
      }
      if (direction === 'after' && offset === (textNode.textContent?.length ?? 0)) {
        const next = textNode.nextSibling;
        if (next instanceof HTMLElement && next.dataset.variable) {
          next.remove();
          syncModelFromEditor();
          return true;
        }
      }
      return false;
    }

    if (container instanceof HTMLElement) {
      const child = container.childNodes[direction === 'before' ? offset - 1 : offset];
      if (child instanceof HTMLElement && child.dataset.variable) {
        child.remove();
        syncModelFromEditor();
        return true;
      }
    }

    return false;
  }

  function handleInput() {
    syncModelFromEditor();
  }

  function handleCompositionStart() {
    isComposing.value = true;
  }

  function handleCompositionEnd() {
    isComposing.value = false;
    syncModelFromEditor();
  }

  function handlePaste(event: ClipboardEvent) {
    event.preventDefault();
    const text = event.clipboardData?.getData('text/plain') ?? '';
    if (!text) return;

    const editor = editorRef.value;
    const range = getInsertRange();
    if (editor && range) {
      range.deleteContents();
      range.insertNode(createCustomBodyFragmentFromContent(text, resolveChipLabel));
      enhanceEditorChips(
        editor,
        getDraggedChip,
        setDraggedChip,
        syncModelFromEditor,
        resolveChipLabel,
      );
      range.collapse(false);
      const selection = window.getSelection();
      selection?.removeAllRanges();
      selection?.addRange(range);
      savedRange = range.cloneRange();
      hadValidSelection = true;
      syncModelFromEditor();
      return;
    }

    document.execCommand('insertText', false, text);
    syncModelFromEditor();
  }

  function removeSelectedChips() {
    const selection = window.getSelection();
    if (!selection || selection.rangeCount === 0 || selection.isCollapsed) return false;

    const editor = editorRef.value;
    if (!editor) return false;

    const range = selection.getRangeAt(0);
    if (!editor.contains(range.commonAncestorContainer)) return false;

    const chips = Array.from(editor.querySelectorAll<HTMLElement>('[data-variable]')).filter(
      (chip) => range.intersectsNode(chip),
    );
    if (!chips.length) return false;

    chips.forEach((chip) => chip.remove());
    selection.removeAllRanges();
    syncModelFromEditor();
    return true;
  }

  function handleKeydown(event: KeyboardEvent) {
    const isMod = event.ctrlKey || event.metaKey;
    if (isMod && !event.altKey && event.key.toLowerCase() === 'z') {
      event.preventDefault();
      if (event.shiftKey) {
        redo();
      } else {
        undo();
      }
      return;
    }
    if (isMod && !event.altKey && event.key.toLowerCase() === 'y') {
      event.preventDefault();
      redo();
      return;
    }

    if (event.key === 'Backspace' || event.key === 'Delete') {
      if (removeSelectedChips()) {
        event.preventDefault();
        return;
      }
      const removed =
        event.key === 'Backspace' ? removeAdjacentChip('before') : removeAdjacentChip('after');
      if (removed) {
        event.preventDefault();
      }
    }
  }

  function syncEditorFromModelIfStale() {
    const editor = editorRef.value;
    if (!editor || syncingFromModel || isComposing.value) return;
    if (serializeCustomBodyEditorContent(editor) !== getContent()) {
      syncEditorFromModel();
    }
  }

  return {
    editorRef,
    isComposing,
    get isSyncingFromModel() {
      return syncingFromModel;
    },
    syncEditorFromModel,
    syncEditorFromModelIfStale,
    refreshVariableDisplayLabels,
    syncModelFromEditor,
    saveSelection,
    hasSavedCursor,
    insertAtCursor,
    handleInput,
    handleCompositionStart,
    handleCompositionEnd,
    handlePaste,
    handleKeydown,
    undo,
    redo,
  };
}
