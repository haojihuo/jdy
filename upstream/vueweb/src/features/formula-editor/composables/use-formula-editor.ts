import { type ComponentPublicInstance, computed, nextTick, ref } from 'vue';
import {
  buildFormulaHighlightHtml,
  clampFormulaIndex,
  expandRangeToWholeFieldRefTokens,
  findCaretProtectedTokenAt,
  findFieldRefTokenAt,
  functionInnerCaretPos,
  snapCaretOutsideToken,
} from '../utils/formula-utils';
import { formatBracketFormulaRef } from '../utils/formula-atoms';
import type {
  ApplyFormulaPayload,
  FormulaColumnSource,
  FormulaFieldOption,
  FormulaTarget,
  OpenFormulaInput,
} from '../types';

type FormulaSession = Pick<OpenFormulaInput, 'getColumnSources' | 'getFieldsForSource'>;

export type FormulaCatalogItem = {
  name: string;
  group: string;
  help: string;
  insertSnippet?: string;
};

export type UseFormulaEditorOptions = {
  /** 是否允许打开公式；未传则始终允许 */
  supportsFormula?: (type: string | undefined) => boolean;
  /** 确定后回传结果，由调用方写回业务 model */
  onApply?: (payload: ApplyFormulaPayload) => void;
  validateFormula?: (payload: ApplyFormulaPayload) => boolean;
  /** 自定义函数目录；未传则使用内置字段公式目录 */
  functionCatalog?: FormulaCatalogItem[];
  /** 插入字段引用格式：花括号或方括号 */
  fieldRefFormat?: 'brace' | 'bracket';
  /** 打开弹窗时默认展开的函数分组 */
  defaultOpenGroups?: string[];
  /** 函数列表右侧类型标签 */
  resolveFnTypeLabel?: (groupName: string) => string;
};

const formulaFunctionCatalog = [
  { name: 'SUM', group: '数学函数', help: '公式编辑举例：SUM(参数1, 参数2)' },
  { name: 'COUNT', group: '数学函数', help: '返回非空参数个数。示例：COUNT(字段A, 字段B)' },
  { name: 'COUNTA', group: '数学函数', help: '统计非空值个数。示例：COUNTA(字段A, 字段B)' },
  {
    name: 'COUNTIF',
    group: '数学函数',
    help: '按条件统计满足条件的值个数。示例：COUNTIF(字段A, ">=10")',
  },
  { name: 'AVG', group: '数学函数', help: '返回多个数值的平均值。示例：AVG(字段A, 字段B)' },
  { name: 'MAX', group: '数学函数', help: '返回多个值中的最大值。示例：MAX(字段A, 字段B)' },
  { name: 'MIN', group: '数学函数', help: '返回多个数值中的最小值。示例：MIN(字段A, 字段B)' },
  { name: 'PRODUCT', group: '数学函数', help: '返回多个数值的乘积。示例：PRODUCT(字段A, 字段B)' },
  {
    name: 'SUMPRODUCT',
    group: '数学函数',
    help: '将数组间对应元素相乘并返回乘积之和。示例：SUMPRODUCT(字段A, 字段B)',
  },
  { name: 'IF', group: '逻辑函数', help: '条件判断。示例：IF(条件, 结果1, 结果2)' },
  {
    name: 'IFS',
    group: '逻辑函数',
    help: '多条件判断，按顺序返回首个满足条件的结果。示例：IFS(条件1, 结果1, 条件2, 结果2, 默认结果)',
  },
  { name: 'AND', group: '逻辑函数', help: '多个条件同时成立时返回真。示例：AND(条件1, 条件2)' },
  { name: 'OR', group: '逻辑函数', help: '多个条件任一成立时返回真。示例：OR(条件1, 条件2)' },
  { name: 'NOW', group: '时间函数', help: '返回当前日期时间。示例：NOW()' },
  { name: 'TODAY', group: '时间函数', help: '返回当前日期。示例：TODAY()' },
  {
    name: 'TIMEH',
    group: '时间函数',
    help: '返回时间差的小时数。示例：TIMEH({完成时间}-{开始维修时间})',
  },
  {
    name: 'TIMEM',
    group: '时间函数',
    help: '返回时间差的分钟数。示例：TIMEM({完成时间}-{开始维修时间})',
  },
  {
    name: 'TIMES',
    group: '时间函数',
    help: '返回时间差的秒数。示例：TIMES({完成时间}-{开始维修时间})',
  },
  {
    name: 'TIMED',
    group: '时间函数',
    help: '返回时间差的天数。示例：TIMED({完成时间}-{开始维修时间})',
  },
  { name: 'CONCAT', group: '字符串函数', help: '拼接文本。示例：CONCAT({字段A}, {字段B})' },
  { name: 'LEN', group: '字符串函数', help: '返回文本长度。示例：LEN({字段A})' },
] as const;

const defaultSupportsFormula = (): boolean => true;

export function useFormulaEditor(options: UseFormulaEditorOptions = {}) {
  const supportsFormula = options.supportsFormula ?? defaultSupportsFormula;
  const activeFunctionCatalog = computed(() =>
    options.functionCatalog?.length ? options.functionCatalog : [...formulaFunctionCatalog],
  );

  const formulaOperatorTokens = [
    '+',
    '-',
    '*',
    '/',
    '!=',
    '==',
    '<',
    '>',
    '<=',
    '>=',
    '(',
    ')',
    ',',
  ];
  const formulaDialogVisible = ref(false);
  const formulaTextDraft = ref('');
  const formulaFieldSearch = ref('');
  const formulaSourceSearch = ref('');
  const formulaDialogFieldId = ref('');
  const formulaDialogTarget = ref<FormulaTarget | null>(null);
  const formulaPendingMode = ref('auto');
  const sessionRef = ref<FormulaSession | null>(null);

  const formulaSelectedFunction = ref('SUM');
  const formulaSourceId = ref('current');
  const formulaSourcePickerOpen = ref(false);
  const formulaOpenGroups = ref<string[]>([]);
  const formulaTextareaRef = ref<HTMLTextAreaElement | null>(null);
  const formulaMirrorRef = ref<HTMLPreElement | null>(null);
  const formulaSavedSelection = ref<{ start: number; end: number } | null>(null);

  const formulaTargetField = computed(() => formulaDialogTarget.value);

  const formulaColumnSources = computed((): FormulaColumnSource[] => {
    if (!sessionRef.value) return [];
    return sessionRef.value.getColumnSources();
  });

  const formulaActiveSource = computed(
    () =>
      formulaColumnSources.value.find((item) => item.id === formulaSourceId.value) ||
      formulaColumnSources.value[0] || { id: 'current', name: '当前栏目' },
  );
  const visibleFormulaSources = computed(() => {
    const keyword = formulaSourceSearch.value.trim();
    return formulaColumnSources.value.filter((item) => !keyword || item.name.includes(keyword));
  });
  const formulaFieldCandidates = computed((): FormulaFieldOption[] => {
    const keyword = formulaFieldSearch.value.trim();
    if (!sessionRef.value || !formulaDialogFieldId.value) return [];
    return sessionRef.value
      .getFieldsForSource(formulaActiveSource.value.id, formulaDialogFieldId.value)
      .filter((item) => !keyword || item.label.includes(keyword));
  });
  const formulaFunctionGroups = computed(() => {
    const grouped = activeFunctionCatalog.value.reduce(
      (bucket, item) => {
        if (!bucket[item.group]) bucket[item.group] = [];
        bucket[item.group].push(item);
        return bucket;
      },
      {} as Record<string, FormulaCatalogItem[]>,
    );
    return Object.entries(grouped).map(([groupName, items]) => ({
      groupName,
      items,
      open: formulaOpenGroups.value.includes(groupName),
    }));
  });
  const formulaActiveFunction = computed(
    () =>
      activeFunctionCatalog.value.find((item) => item.name === formulaSelectedFunction.value) ||
      activeFunctionCatalog.value[0],
  );
  const formulaFunctionNamesForHighlight = computed(() =>
    [...new Set(activeFunctionCatalog.value.map((f) => f.name))].sort(
      (a, b) => b.length - a.length,
    ),
  );
  const formulaLineCount = computed(() => Math.max(1, formulaTextDraft.value.split('\n').length));
  const formulaHighlightHtml = computed(() =>
    buildFormulaHighlightHtml(formulaTextDraft.value, formulaFunctionNamesForHighlight.value),
  );

  function resetSession(): void {
    sessionRef.value = null;
    formulaDialogTarget.value = null;
    formulaDialogFieldId.value = '';
  }

  function open(input: OpenFormulaInput): void {
    if (!supportsFormula(input.target.type)) return;
    formulaDialogTarget.value = input.target;
    formulaDialogFieldId.value = input.target.id;
    sessionRef.value = {
      getColumnSources: input.getColumnSources,
      getFieldsForSource: input.getFieldsForSource,
    };
    formulaPendingMode.value = input.initialFormulaMode ?? 'auto';
    formulaSelectedFunction.value = activeFunctionCatalog.value[0]?.name ?? 'SUM';
    const sources = input.getColumnSources();
    formulaSourceId.value = sources[0]?.id ?? 'current';
    formulaSourceSearch.value = '';
    formulaSourcePickerOpen.value = false;
    formulaOpenGroups.value = options.defaultOpenGroups?.length
      ? [...options.defaultOpenGroups]
      : [];
    formulaTextDraft.value = String(input.initialFormulaText ?? '');
    formulaFieldSearch.value = '';
    formulaDialogVisible.value = true;
    nextTick(() => {
      const ta = formulaTextareaRef.value;
      ta?.focus();
      const len = formulaTextDraft.value.length;
      if (ta) ta.setSelectionRange(len, len);
      formulaSavedSelection.value = { start: len, end: len };
    });
  }

  function applyFormulaEditor(): void {
    const target = formulaDialogTarget.value;
    if (!target || !supportsFormula(target.type)) return;
    const payload: ApplyFormulaPayload = {
      targetFieldId: target.id,
      formulaText: formulaTextDraft.value.trim(),
      formulaMode: formulaPendingMode.value || 'auto',
    };
    if (options.validateFormula && !options.validateFormula(payload)) return;
    options.onApply?.(payload);
    formulaSourcePickerOpen.value = false;
    formulaDialogVisible.value = false;
    resetSession();
  }

  function cancelFormulaEditor(): void {
    formulaSourcePickerOpen.value = false;
    formulaDialogVisible.value = false;
    resetSession();
  }

  function getFormulaInsertRange(): { start: number; end: number } {
    const len = formulaTextDraft.value.length;
    const ta = formulaTextareaRef.value;
    if (ta && document.activeElement === ta) {
      const s = clampFormulaIndex(ta.selectionStart, len);
      const e = clampFormulaIndex(ta.selectionEnd, len);
      if (s === e) {
        const snapped = snapCaretOutsideToken(
          formulaTextDraft.value,
          s,
          formulaFunctionNamesForHighlight.value,
        );
        return { start: snapped, end: snapped };
      }
      return { start: s, end: e };
    }
    if (formulaSavedSelection.value) {
      return {
        start: clampFormulaIndex(formulaSavedSelection.value.start, len),
        end: clampFormulaIndex(formulaSavedSelection.value.end, len),
      };
    }
    return { start: len, end: len };
  }

  function updateFormulaSavedSelection(): void {
    const ta = formulaTextareaRef.value;
    if (!ta || !formulaDialogVisible.value) return;
    let start = ta.selectionStart;
    let end = ta.selectionEnd;
    if (start === end) {
      const snapped = snapCaretOutsideToken(
        formulaTextDraft.value,
        start,
        formulaFunctionNamesForHighlight.value,
      );
      if (snapped !== start) {
        ta.setSelectionRange(snapped, snapped);
        start = snapped;
        end = snapped;
      }
    }
    formulaSavedSelection.value = { start, end };
  }

  function onFormulaTextareaFocus(): void {
    updateFormulaSavedSelection();
  }

  function onFormulaTextareaBlur(): void {
    updateFormulaSavedSelection();
  }

  function setFormulaTextareaRef(el: Element | ComponentPublicInstance | null): void {
    formulaTextareaRef.value = el instanceof HTMLTextAreaElement ? el : null;
  }

  function setFormulaMirrorRef(el: Element | ComponentPublicInstance | null): void {
    formulaMirrorRef.value = el instanceof HTMLPreElement ? el : null;
  }

  function captureFormulaCaretBeforePanelInteract(event: MouseEvent): void {
    if (!formulaDialogVisible.value) return;
    const ta = formulaTextareaRef.value;
    if (!ta) return;
    const t = event.target as Node | null;
    if (t && (t === ta || ta.contains(t))) return;
    formulaSavedSelection.value = { start: ta.selectionStart, end: ta.selectionEnd };
  }

  type KeydownCtx = {
    event: KeyboardEvent;
    textarea: HTMLTextAreaElement;
    text: string;
    start: number;
    end: number;
  };

  function replaceRangeAndSetCaret(
    ctx: KeydownCtx,
    selection: { rangeStart: number; rangeEnd: number; caretPos: number },
  ): void {
    formulaTextDraft.value =
      ctx.text.slice(0, selection.rangeStart) + ctx.text.slice(selection.rangeEnd);
    nextTick(() => {
      ctx.textarea.setSelectionRange(selection.caretPos, selection.caretPos);
      formulaSavedSelection.value = { start: selection.caretPos, end: selection.caretPos };
      syncFormulaMirrorScroll();
    });
  }

  function handleBackspaceDelete(ctx: KeydownCtx, key: 'Backspace' | 'Delete'): boolean {
    if (ctx.start !== ctx.end) {
      const [nextStart, nextEnd] = expandRangeToWholeFieldRefTokens(ctx.text, ctx.start, ctx.end);
      if (nextStart !== ctx.start || nextEnd !== ctx.end) {
        ctx.event.preventDefault();
        replaceRangeAndSetCaret(ctx, {
          rangeStart: nextStart,
          rangeEnd: nextEnd,
          caretPos: nextStart,
        });
      }
      return true;
    }

    if (key === 'Backspace') {
      if (ctx.start <= 0) return true;
      const token = findFieldRefTokenAt(ctx.text, ctx.start - 1);
      if (!token) return true;
      ctx.event.preventDefault();
      replaceRangeAndSetCaret(ctx, {
        rangeStart: token.start,
        rangeEnd: token.end,
        caretPos: token.start,
      });
      return true;
    }

    if (ctx.start >= ctx.text.length) return true;
    const token = findFieldRefTokenAt(ctx.text, ctx.start);
    if (!token) return true;
    ctx.event.preventDefault();
    replaceRangeAndSetCaret(ctx, {
      rangeStart: token.start,
      rangeEnd: token.end,
      caretPos: token.start,
    });
    return true;
  }

  function handleArrowKey(ctx: KeydownCtx, key: 'ArrowLeft' | 'ArrowRight'): boolean {
    if (ctx.event.shiftKey || ctx.start !== ctx.end) return false;

    if (key === 'ArrowLeft') {
      if (ctx.start <= 0) return true;
      const token = findCaretProtectedTokenAt(
        ctx.text,
        ctx.start - 1,
        formulaFunctionNamesForHighlight.value,
      );
      if (!token) return true;
      ctx.event.preventDefault();
      ctx.textarea.setSelectionRange(token.start, token.start);
      formulaSavedSelection.value = { start: token.start, end: token.start };
      return true;
    }

    if (ctx.start >= ctx.text.length) return true;
    const token = findCaretProtectedTokenAt(
      ctx.text,
      ctx.start,
      formulaFunctionNamesForHighlight.value,
    );
    if (!token || ctx.start >= token.end) return true;
    ctx.event.preventDefault();
    let nextPos = token.end;
    if (token.kind === 'function_name') {
      nextPos = ctx.start === token.start ? ctx.start + 1 : functionInnerCaretPos(ctx.text, token);
    }
    ctx.textarea.setSelectionRange(nextPos, nextPos);
    formulaSavedSelection.value = { start: nextPos, end: nextPos };
    return true;
  }

  function onFormulaTextareaKeydown(e: KeyboardEvent): void {
    const ta = e.target as HTMLTextAreaElement;
    if (ta !== formulaTextareaRef.value) return;
    const ctx: KeydownCtx = {
      event: e,
      textarea: ta,
      text: formulaTextDraft.value,
      start: ta.selectionStart,
      end: ta.selectionEnd,
    };

    if (e.key === 'Backspace' || e.key === 'Delete') {
      const key = e.key === 'Backspace' ? 'Backspace' : 'Delete';
      if (handleBackspaceDelete(ctx, key)) return;
    }

    if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
      const key = e.key === 'ArrowLeft' ? 'ArrowLeft' : 'ArrowRight';
      handleArrowKey(ctx, key);
    }
  }

  function onFormulaBeforeInput(e: Event): void {
    if (!formulaDialogVisible.value) return;
    const ta = formulaTextareaRef.value;
    if (!ta || e.target !== ta) return;
    const ie = e as InputEvent;
    const text = formulaTextDraft.value;
    const start = ta.selectionStart;
    const end = ta.selectionEnd;

    if (ie.inputType === 'insertText' || ie.inputType === 'insertCompositionText') {
      if (start === end) {
        const tok = findCaretProtectedTokenAt(text, start, formulaFunctionNamesForHighlight.value);
        if (tok && start > tok.start && start < tok.end) ie.preventDefault();
      }
      return;
    }

    if (ie.inputType === 'insertFromPaste' && start === end) {
      const tok = findCaretProtectedTokenAt(text, start, formulaFunctionNamesForHighlight.value);
      if (tok && start > tok.start && start < tok.end) ie.preventDefault();
    }
  }

  function appendFormulaText(text: string, caretOffsetInInserted?: number): void {
    const textarea = formulaTextareaRef.value;
    const { start, end } = getFormulaInsertRange();
    const before = formulaTextDraft.value.slice(0, start);
    const after = formulaTextDraft.value.slice(end);
    formulaTextDraft.value = `${before}${text}${after}`;
    const insertedLen = text.length;
    const nextPos =
      typeof caretOffsetInInserted === 'number' &&
      Number.isFinite(caretOffsetInInserted) &&
      caretOffsetInInserted >= 0 &&
      caretOffsetInInserted <= insertedLen
        ? start + Math.floor(caretOffsetInInserted)
        : start + insertedLen;
    formulaSavedSelection.value = { start: nextPos, end: nextPos };
    nextTick(() => {
      textarea?.focus();
      textarea?.setSelectionRange(nextPos, nextPos);
      syncFormulaMirrorScroll();
    });
  }

  function insertFormulaToken(token: string): void {
    appendFormulaText(token);
  }

  function insertFormulaFunction(fnName: string): void {
    formulaSelectedFunction.value = fnName;
    const item = activeFunctionCatalog.value.find((row) => row.name === fnName);
    const snippet = item?.insertSnippet || `${fnName}()`;
    const caretPos = snippet.includes('(') ? snippet.indexOf('(') + 1 : snippet.length;
    appendFormulaText(snippet, caretPos);
  }

  function insertFormulaFieldRef(fieldLabel: string): void {
    const label = fieldLabel.trim();
    if (!label) return;
    const token =
      options.fieldRefFormat === 'bracket' ? formatBracketFormulaRef(label) : `{${label}}`;
    appendFormulaText(token);
  }

  function clearFormula(): void {
    formulaTextDraft.value = '';
    formulaSavedSelection.value = { start: 0, end: 0 };
    nextTick(() => {
      const ta = formulaTextareaRef.value;
      ta?.focus();
      ta?.setSelectionRange(0, 0);
    });
  }

  function toggleFormulaSourcePicker(): void {
    if (!formulaDialogVisible.value) return;
    formulaSourcePickerOpen.value = !formulaSourcePickerOpen.value;
  }

  function chooseFormulaSource(sourceId: string): void {
    formulaSourceId.value = sourceId;
    formulaSourcePickerOpen.value = false;
  }

  function toggleFormulaGroup(groupName: string): void {
    const exists = formulaOpenGroups.value.includes(groupName);
    formulaOpenGroups.value = exists
      ? formulaOpenGroups.value.filter((item) => item !== groupName)
      : [...formulaOpenGroups.value, groupName];
  }

  function formulaFnTypeLabel(groupName: string): string {
    if (options.resolveFnTypeLabel) return options.resolveFnTypeLabel(groupName);
    if (groupName === '数学函数') return '数字';
    if (groupName === '逻辑函数') return '逻辑';
    if (groupName === '时间函数') return '时间';
    return '文本';
  }

  function syncFormulaMirrorScroll(): void {
    const ta = formulaTextareaRef.value;
    const pre = formulaMirrorRef.value;
    if (ta && pre) {
      pre.scrollTop = ta.scrollTop;
      pre.scrollLeft = ta.scrollLeft;
    }
  }

  function onFormulaGlobalClick(event: MouseEvent): void {
    if (!formulaDialogVisible.value || !formulaSourcePickerOpen.value) return;
    const target = event.target as HTMLElement | null;
    if (!target) return;
    if (target.closest('.formula-source-wrap') || target.closest('.formula-source-switch')) return;
    formulaSourcePickerOpen.value = false;
  }

  return {
    formulaOperatorTokens,
    formulaDialogVisible,
    formulaTextDraft,
    formulaFieldSearch,
    formulaSourceSearch,
    formulaSelectedFunction,
    formulaSourcePickerOpen,
    formulaTargetField,
    formulaLineCount,
    formulaHighlightHtml,
    formulaActiveSource,
    visibleFormulaSources,
    formulaFieldCandidates,
    formulaFunctionGroups,
    formulaActiveFunction,
    setFormulaTextareaRef,
    setFormulaMirrorRef,
    captureFormulaCaretBeforePanelInteract,
    syncFormulaMirrorScroll,
    onFormulaTextareaKeydown,
    onFormulaBeforeInput,
    updateFormulaSavedSelection,
    onFormulaTextareaFocus,
    onFormulaTextareaBlur,
    clearFormula,
    insertFormulaToken,
    toggleFormulaSourcePicker,
    chooseFormulaSource,
    insertFormulaFieldRef,
    toggleFormulaGroup,
    formulaFnTypeLabel,
    insertFormulaFunction,
    applyFormulaEditor,
    cancelFormulaEditor,
    open,
    onFormulaGlobalClick,
  };
}
