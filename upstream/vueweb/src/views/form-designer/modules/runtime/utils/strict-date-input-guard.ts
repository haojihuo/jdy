import {
  type InjectionKey,
  type Ref,
  inject,
  nextTick,
  onBeforeUnmount,
  onMounted,
  ref,
} from 'vue';
import { ElMessage } from 'element-plus';
import {
  incompleteDateRangeMessage,
  invalidDateInputMessage,
  isDateRangeOutOfOrder,
  parseStrictDateInput,
  reversedDateRangeMessage,
} from '@/views/form-designer/utils/date-input';
import type { RuntimeValidateError } from './validate-runtime';

export type StrictDatePickerExpose = {
  handleClose?: () => void;
};

type DateInputGuard = {
  flush: () => RuntimeValidateError | null;
};

export type StrictDateInputScope = {
  flush: () => RuntimeValidateError[];
  size: () => number;
  add: (guard: DateInputGuard) => void;
  delete: (guard: DateInputGuard) => void;
};

export const STRICT_DATE_INPUT_SCOPE_KEY: InjectionKey<StrictDateInputScope> =
  Symbol('strict-date-input-scope');

/** 每个 FormRuntime 持有自己的范围，避免另一张表单的日期被一起清空。 */
export function createStrictDateInputScope(): StrictDateInputScope {
  const guards = new Set<DateInputGuard>();
  return {
    add(guard) {
      guards.add(guard);
    },
    delete(guard) {
      guards.delete(guard);
    },
    size() {
      return guards.size;
    },
    flush() {
      const errors: RuntimeValidateError[] = [];
      guards.forEach((guard) => {
        const error = guard.flush();
        if (error) errors.push(error);
      });
      return errors;
    },
  };
}

type GuardOptions = {
  pickerRef: Ref<StrictDatePickerExpose | null>;
  fieldId: () => string;
  label: () => string;
  format: () => string;
  disabled: () => boolean;
  multiple: boolean;
  getModel: () => unknown;
  setModel: (value: string | string[]) => void;
};

function listInputs(root: HTMLElement): HTMLInputElement[] {
  return [...root.querySelectorAll('input')].filter(
    (node): node is HTMLInputElement => node instanceof HTMLInputElement,
  );
}

function inputIndex(root: HTMLElement, input: HTMLInputElement): number {
  const index = listInputs(root).indexOf(input);
  return index < 0 ? 0 : index;
}

function eventInput(event: Event): HTMLInputElement | null {
  const target = event.target;
  if (!(target instanceof HTMLInputElement)) return null;
  return target;
}

function isEmptyValue(value: unknown): boolean {
  return value === null || value === undefined || value === '';
}

function isEmptyPickerValue(value: unknown): boolean {
  if (isEmptyValue(value)) return true;
  if (!Array.isArray(value)) return false;
  return value.every((item) => isEmptyValue(item));
}

function isPickerPanelTarget(target: EventTarget | null): boolean {
  if (!(target instanceof Element)) return false;
  return Boolean(target.closest('.el-picker__popper, .el-date-picker, .el-date-range-picker'));
}

function readRange(value: unknown): string[] {
  if (!Array.isArray(value)) return ['', ''];
  return [0, 1].map((index) => {
    const item = value[index];
    return isEmptyValue(item) ? '' : String(item);
  });
}

function normalizeSingle(value: unknown): string {
  if (isEmptyValue(value)) return '';
  return String(value);
}

/**
 * 日期面板在 change / blur / Enter 时会先把原文宽松解析成合法日期再写回模型。
 * 这里在捕获阶段读原文：非法则拦住这次回写，清空该侧已提交值，并留下一次提交拦截。
 * 日历点选走面板回写，不按输入框里尚未刷掉的旧原文拒绝。
 */
export function useStrictDateInputGuard(options: GuardOptions) {
  const rootRef = ref<HTMLElement | null>(null);
  const drafts: string[] = [];
  let panelHold = false;
  let pendingInvalid = false;
  let pendingIndex = -1;
  let pendingMessage = '';
  let blockedMessage: string | null = null;
  let acceptGeneration = 0;
  let ignoreLiveUntilTick = false;
  let lastWarnText = '';
  let lastWarnAt = 0;

  function currentFormat(): string {
    return options.format();
  }

  function warn(message: string) {
    const now = Date.now();
    if (message === lastWarnText && now - lastWarnAt < 500) return;
    lastWarnText = message;
    lastWarnAt = now;
    ElMessage.warning({ message, grouping: true });
  }

  function closePicker() {
    options.pickerRef.value?.handleClose?.();
  }

  function readSide(index: number): string {
    if (!options.multiple) return normalizeSingle(options.getModel());
    return readRange(options.getModel())[index] ?? '';
  }

  function writeModel(value: string | string[]) {
    options.setModel(value);
  }

  function clearSide(index: number) {
    if (!options.multiple) {
      if (normalizeSingle(options.getModel()) !== '') writeModel('');
      return;
    }
    const next = readRange(options.getModel());
    next[index] = '';
    writeModel(next.every((item) => item === '') ? [] : next);
  }

  function writeSide(index: number, value: string) {
    if (!options.multiple) {
      if (normalizeSingle(options.getModel()) !== value) writeModel(value);
      return;
    }
    const next = readRange(options.getModel());
    if (next[index] === value) return;
    next[index] = value;
    writeModel(next);
  }

  function rememberDraft(input: HTMLInputElement) {
    const root = rootRef.value;
    if (!root) return;
    drafts[inputIndex(root, input)] = input.value;
  }

  function invalidDraftIndex(): number {
    for (let index = 0; index < drafts.length; index += 1) {
      const text = drafts[index];
      if (text !== undefined && !parseStrictDateInput(text, currentFormat()).ok) return index;
    }
    return -1;
  }

  function makeError(message: string): RuntimeValidateError {
    const fieldId = options.fieldId();
    const label = String(options.label() || '').trim() || fieldId;
    return { fieldId, label, message };
  }

  function resetBlock() {
    blockedMessage = null;
    pendingInvalid = false;
    pendingIndex = -1;
    pendingMessage = '';
    panelHold = false;
  }

  function rejectAt(index: number, message: string) {
    const root = rootRef.value;
    const rejectedText = root ? listInputs(root)[index]?.value : drafts[index];
    if (rejectedText !== undefined) drafts[index] = rejectedText;
    clearSide(index);
    blockedMessage = message;
    pendingInvalid = false;
    pendingIndex = index;
    pendingMessage = message;
    panelHold = false;
    warn(message);
    closePicker();
    nextTick(() => {
      if (drafts[index] === rejectedText) drafts[index] = '';
    });
  }

  function holdInvalid(index: number, message: string) {
    pendingInvalid = true;
    pendingIndex = index;
    pendingMessage = message;
  }

  function acceptPickerValue(value: unknown) {
    acceptGeneration += 1;
    ignoreLiveUntilTick = true;
    nextTick(() => {
      ignoreLiveUntilTick = false;
    });
    resetBlock();
    drafts.length = 0;
    if (options.multiple) {
      if (isEmptyPickerValue(value)) {
        writeModel([]);
        return;
      }
      writeModel(readRange(value));
      return;
    }
    writeModel(isEmptyPickerValue(value) ? '' : normalizeSingle(value));
  }

  function draftStillPending(): boolean {
    return drafts.some((text) => {
      if (text === undefined) return false;
      const parsed = parseStrictDateInput(text, currentFormat());
      if (!parsed.ok) return text.trim() !== '';
      return parsed.value !== '';
    });
  }

  function onPickerModel(value: unknown) {
    if (options.disabled()) return;
    if (panelHold) {
      acceptPickerValue(value);
      return;
    }
    if (isEmptyPickerValue(value)) {
      if (draftStillPending()) return;
      acceptPickerValue(value);
      return;
    }
    const invalidIndex = invalidDraftIndex();
    if (invalidIndex >= 0) {
      if (!panelHold) return;
      acceptPickerValue(value);
      return;
    }
    acceptPickerValue(value);
  }

  function onVisibleChange(visible: boolean) {
    if (visible) return;
    const generation = acceptGeneration;
    nextTick(() => {
      panelHold = false;
      if (acceptGeneration !== generation) return;
      if (!pendingInvalid) return;
      rejectAt(
        pendingIndex < 0 ? 0 : pendingIndex,
        pendingMessage || invalidDateInputMessage(currentFormat()),
      );
    });
  }

  function draftAt(input: HTMLInputElement): string | undefined {
    const root = rootRef.value;
    if (!root) return undefined;
    return drafts[inputIndex(root, input)];
  }

  function onInput(event: Event) {
    const input = eventInput(event);
    if (!input || options.disabled() || input.disabled) return;
    // 捕获的是输入框的原生 input：逐字输入、粘贴和纠错都必须更新草稿。
    // 面板归一化走 onPickerModel，不能用旧草稿无效来拒绝后续用户输入。
    rememberDraft(input);
    const parsed = parseStrictDateInput(input.value, currentFormat());
    if (!parsed.ok || parsed.value === '') return;
    blockedMessage = null;
    pendingInvalid = false;
    pendingMessage = '';
  }

  function blockNativeCommit(event: Event, input: HTMLInputElement) {
    const root = rootRef.value;
    if (!root) return;
    const prior = drafts[inputIndex(root, input)];
    const priorInvalid = prior !== undefined && !parseStrictDateInput(prior, currentFormat()).ok;
    const source = priorInvalid ? prior : input.value;
    if (!priorInvalid) rememberDraft(input);
    const parsed = parseStrictDateInput(source, currentFormat());
    if (parsed.ok) return;
    event.preventDefault();
    event.stopPropagation();
    const index = inputIndex(root, input);
    if (
      panelHold ||
      isPickerPanelTarget(event instanceof FocusEvent ? event.relatedTarget : null)
    ) {
      panelHold = true;
      holdInvalid(index, parsed.message);
      return;
    }
    rejectAt(index, parsed.message);
  }

  function onChange(event: Event) {
    const input = eventInput(event);
    if (!input || options.disabled() || input.disabled) return;
    blockNativeCommit(event, input);
  }

  function onBlur(event: FocusEvent) {
    const input = eventInput(event);
    if (!input || options.disabled() || input.disabled) return;
    if (isPickerPanelTarget(event.relatedTarget)) panelHold = true;
    blockNativeCommit(event, input);
  }

  function onKeydown(event: KeyboardEvent) {
    if (event.key !== 'Enter' && event.code !== 'NumpadEnter') return;
    const input = eventInput(event);
    if (!input || options.disabled() || input.disabled) return;
    const prior = draftAt(input);
    const source = prior !== undefined ? prior : input.value;
    const parsed = parseStrictDateInput(source, currentFormat());
    if (parsed.ok) return;
    event.preventDefault();
    event.stopPropagation();
    const root = rootRef.value;
    if (!root) return;
    if (prior === undefined) rememberDraft(input);
    rejectAt(inputIndex(root, input), parsed.message);
  }

  function onDocumentPointerDown(event: MouseEvent) {
    const root = rootRef.value;
    const target = event.target;
    if (!root || !(target instanceof Element) || root.contains(target)) return;
    if (!isPickerPanelTarget(target)) return;
    const active = document.activeElement;
    if (!(active instanceof HTMLInputElement) || !root.contains(active)) return;
    panelHold = true;
  }

  function sideFromText(
    text: string,
    index: number,
    trustEmpty: boolean,
  ):
    | { type: 'invalid'; message: string }
    | { type: 'clear' }
    | { type: 'write'; value: string }
    | { type: 'keep' } {
    const parsed = parseStrictDateInput(text, currentFormat());
    if (!parsed.ok) return { type: 'invalid', message: parsed.message };
    if (parsed.value === '' && trustEmpty && readSide(index) !== '') return { type: 'clear' };
    if (parsed.value !== '' && readSide(index) !== parsed.value) {
      return { type: 'write', value: parsed.value };
    }
    return { type: 'keep' };
  }

  function inspectIndex(
    input: HTMLInputElement,
    index: number,
  ):
    | { type: 'invalid'; message: string }
    | { type: 'clear' }
    | { type: 'write'; value: string }
    | { type: 'keep' } {
    const draftText = drafts[index];
    if (draftText !== undefined) return sideFromText(draftText, index, true);
    const focused = document.activeElement === input;
    const live = parseStrictDateInput(input.value, currentFormat());
    if (!live.ok) {
      if (focused) return { type: 'invalid', message: live.message };
      return { type: 'keep' };
    }
    if (!focused && live.value === '') return { type: 'keep' };
    return sideFromText(input.value, index, focused);
  }

  function sameRange(next: string[], current: unknown): boolean {
    if (next.length === 0) {
      return isEmptyPickerValue(current) || readRange(current).every((item) => item === '');
    }
    const committed = readRange(current);
    return committed[0] === next[0] && committed[1] === next[1];
  }

  function writeRange(next: string[]) {
    const normalized = next.length === 0 || next.every((item) => item === '') ? [] : next;
    if (sameRange(normalized, options.getModel())) return;
    writeModel(normalized);
  }

  type RangeSide =
    | { kind: 'invalid'; message: string }
    | { kind: 'empty' }
    | { kind: 'value'; text: string };

  function resolveRangeSide(input: HTMLInputElement | undefined, index: number): RangeSide {
    const draftText = drafts[index];
    if (draftText !== undefined) {
      const parsed = parseStrictDateInput(draftText, currentFormat());
      if (!parsed.ok) return { kind: 'invalid', message: parsed.message };
      if (!parsed.value) return { kind: 'empty' };
      return { kind: 'value', text: parsed.value };
    }
    if (input && document.activeElement === input) {
      const live = parseStrictDateInput(input.value, currentFormat());
      if (!live.ok) return { kind: 'invalid', message: live.message };
    }
    const committed = readSide(index);
    if (committed) return { kind: 'value', text: committed };
    if (!input) return { kind: 'empty' };
    const shown = parseStrictDateInput(input.value, currentFormat());
    if (shown.ok && shown.value) return { kind: 'value', text: shown.value };
    return { kind: 'empty' };
  }

  function finishError(message: string): RuntimeValidateError {
    warn(message);
    closePicker();
    const error = makeError(message);
    drafts.length = 0;
    resetBlock();
    return error;
  }

  function flushRange(root: HTMLElement): RuntimeValidateError | null {
    const inputs = listInputs(root).filter((input) => !input.disabled);
    const sides = [0, 1].map((index) => resolveRangeSide(inputs[index], index));
    const invalid = sides.find((side) => side.kind === 'invalid');
    if (invalid && invalid.kind === 'invalid') {
      writeRange(
        sides.map((side) => {
          if (side.kind === 'value') return side.text;
          return '';
        }),
      );
      return finishError(invalid.message);
    }

    const left = sides[0]?.kind === 'value' ? sides[0].text : '';
    const right = sides[1]?.kind === 'value' ? sides[1].text : '';
    if (!left && !right) {
      writeRange([]);
      if (blockedMessage || pendingInvalid) {
        return finishError(
          blockedMessage || pendingMessage || invalidDateInputMessage(currentFormat()),
        );
      }
      return null;
    }
    if (!left || !right) {
      writeRange([left, right]);
      return finishError(incompleteDateRangeMessage(currentFormat()));
    }
    if (isDateRangeOutOfOrder(left, right, currentFormat())) {
      return finishError(reversedDateRangeMessage(currentFormat()));
    }
    writeRange([left, right]);
    if (blockedMessage || pendingInvalid) {
      return finishError(
        blockedMessage || pendingMessage || invalidDateInputMessage(currentFormat()),
      );
    }
    return null;
  }

  function flush(): RuntimeValidateError | null {
    if (options.disabled()) {
      resetBlock();
      return null;
    }
    if (ignoreLiveUntilTick) return null;
    const root = rootRef.value;
    if (!root) {
      if (!blockedMessage && !pendingInvalid) return null;
      const message = blockedMessage || pendingMessage || invalidDateInputMessage(currentFormat());
      resetBlock();
      return makeError(message);
    }
    if (options.multiple) return flushRange(root);

    let message = '';
    listInputs(root).forEach((input, index) => {
      if (input.disabled) return;
      const outcome = inspectIndex(input, index);
      if (outcome.type === 'invalid') {
        message ||= outcome.message;
        clearSide(index);
        return;
      }
      if (outcome.type === 'clear') clearSide(index);
      if (outcome.type === 'write') writeSide(index, outcome.value);
    });

    if (!message && (pendingInvalid || blockedMessage)) {
      message = blockedMessage || pendingMessage || invalidDateInputMessage(currentFormat());
      clearSide(pendingIndex < 0 ? 0 : pendingIndex);
    }
    if (!message) return null;

    warn(message);
    closePicker();
    const error = makeError(message);
    drafts.length = 0;
    resetBlock();
    return error;
  }

  const guard: DateInputGuard = { flush };
  const scope = inject(STRICT_DATE_INPUT_SCOPE_KEY, null);

  onMounted(() => {
    scope?.add(guard);
    document.addEventListener('mousedown', onDocumentPointerDown, true);
  });

  onBeforeUnmount(() => {
    scope?.delete(guard);
    document.removeEventListener('mousedown', onDocumentPointerDown, true);
  });

  return {
    rootRef,
    onPickerModel,
    onVisibleChange,
    onInput,
    onChange,
    onBlur,
    onKeydown,
  };
}
