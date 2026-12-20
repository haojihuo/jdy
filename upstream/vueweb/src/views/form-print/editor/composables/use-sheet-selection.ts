import { ElMessage, ElMessageBox } from 'element-plus';
import { SHEET_DEFAULTS } from '../types';
import type { CellBinding, CellStyle } from '../types';
import {
  enrichFieldBindingFromSchema,
  resolveBindingFromPlaceholderText,
} from '../utils/resolve-placeholder-binding';
import type { PlaceholderFieldSource } from '../utils/resolve-placeholder-binding';
import type { useSheetState } from './use-sheet-state';
import type { useSheetHistory } from './use-sheet-history';

export function useSheetSelection(
  sheet: ReturnType<typeof useSheetState>,
  history: ReturnType<typeof useSheetHistory>,
  onDataChange?: () => void,
  getFields?: () => PlaceholderFieldSource[] | null | undefined,
) {
  const { state, normalizeCell, expandSelectionForMerges, cellAt } = sheet;

  function schemaFields(): PlaceholderFieldSource[] {
    const list = getFields?.();
    return Array.isArray(list) ? list : [];
  }

  /** 粘贴后保证 binding 与侧栏拖入等价（含 fieldType / 图片铺满配置） */
  function normalizePastedBinding(value: string, binding: CellBinding | null): CellBinding | null {
    if (binding?.type === 'field') {
      const next = JSON.parse(JSON.stringify(binding)) as CellBinding;
      enrichFieldBindingFromSchema(next, schemaFields());
      return next;
    }
    if (binding) return binding;
    return resolveBindingFromPlaceholderText(value, schemaFields());
  }

  function selectCell(r: number, c: number, extend = false): void {
    r = Math.max(0, Math.min(SHEET_DEFAULTS.rows - 1, r));
    c = Math.max(0, Math.min(SHEET_DEFAULTS.cols - 1, c));
    const a = normalizeCell(r, c);
    state.active = { r: a.r, c: a.c };
    if (extend) {
      state.selection = expandSelectionForMerges({
        r1: state.selection.r1,
        c1: state.selection.c1,
        r2: r,
        c2: c,
      });
    } else if (a.merge) {
      state.selection = { r1: a.merge.r1, c1: a.merge.c1, r2: a.merge.r2, c2: a.merge.c2 };
    } else {
      state.selection = { r1: r, c1: c, r2: r, c2: c };
    }
  }

  function selectColumns(c1: number, c2 = c1, extend = false): void {
    const start = extend ? state.selection.c1 : c1;
    const sel = expandSelectionForMerges({
      r1: 0,
      c1: start,
      r2: SHEET_DEFAULTS.rows - 1,
      c2,
    });
    state.selection = sel;
    state.active = { r: 0, c: Math.min(start, c2) };
  }

  function selectRows(r1: number, r2 = r1, extend = false): void {
    const start = extend ? state.selection.r1 : r1;
    const sel = expandSelectionForMerges({
      r1: start,
      c1: 0,
      r2,
      c2: SHEET_DEFAULTS.cols - 1,
    });
    state.selection = sel;
    state.active = { r: Math.min(start, r2), c: 0 };
  }

  function selectAll(): void {
    state.selection = { r1: 0, c1: 0, r2: SHEET_DEFAULTS.rows - 1, c2: SHEET_DEFAULTS.cols - 1 };
    state.active = { r: 0, c: 0 };
  }

  function selectedCellCoords(): [number, number][] {
    const s = sheet.normalizedSelection();
    const list: [number, number][] = [];
    for (let r = s.r1; r <= s.r2; r += 1) {
      for (let c = s.c1; c <= s.c2; c += 1) {
        list.push([r, c]);
      }
    }
    return list;
  }

  function findSubformRegionAt(r: number, c: number) {
    return (
      state.subformRegions.find(
        (sr) =>
          r >= sr.anchorRow &&
          r < sr.anchorRow + sr.spanRows &&
          c >= sr.anchorCol &&
          c < sr.anchorCol + sr.spanCols,
      ) ?? null
    );
  }

  /** 样式/清除等：子表写 region.cells 并回写主表格子，主表区直接改 state.cells */
  function applyToSelection(
    fn: (cell: ReturnType<typeof cellAt>, r: number, c: number) => void,
  ): void {
    history.pushHistory();
    for (const [r, c] of selectedCellCoords()) {
      const region = findSubformRegionAt(r, c);
      if (region) {
        const subR = r - region.anchorRow;
        const subC = c - region.anchorCol;
        const subCell = region.cells[subR]?.[subC];
        const mainCell = cellAt(r, c);
        if (!subCell) continue;
        // 合并从格跳过（与主表 normalize 一致）
        if (subCell.merge && 'parent' in subCell.merge) continue;
        fn(subCell, r, c);
        if (mainCell) {
          mainCell.value = subCell.value;
          mainCell.binding = subCell.binding
            ? ({ ...subCell.binding } as typeof mainCell.binding)
            : null;
          mainCell.style = { ...subCell.style };
        }
        continue;
      }
      const a = normalizeCell(r, c);
      if (a.r !== r || a.c !== c) continue;
      fn(cellAt(r, c), r, c);
    }
    onDataChange?.();
  }

  function clearSelectionContents(): void {
    const s = sheet.normalizedSelection();
    history.pushHistory();

    // 先记下静态图所在合并，避免只清掉图却留下大块合并白区
    const imageMergeAnchors: Array<{ r: number; c: number }> = [];
    for (let r = s.r1; r <= s.r2; r += 1) {
      for (let c = s.c1; c <= s.c2; c += 1) {
        const cell = cellAt(r, c);
        if (cell?.binding?.type !== 'static_image') continue;
        const m = sheet.getMergeAt(r, c);
        if (m) imageMergeAnchors.push({ r: m.r1, c: m.c1 });
      }
    }
    const activeImage = cellAt(state.active.r, state.active.c);
    if (activeImage?.binding?.type === 'static_image') {
      const m = sheet.getMergeAt(state.active.r, state.active.c);
      if (m) imageMergeAnchors.push({ r: m.r1, c: m.c1 });
    }

    // 删内容时拆开选区内合并；静态图所在合并强制拆，恢复成独立格子
    const mergesHit = [...state.merges].filter(
      (m) => !(m.r2 < s.r1 || m.r1 > s.r2 || m.c2 < s.c1 || m.c1 > s.c2),
    );
    const activeMerge = sheet.getMergeAt(state.active.r, state.active.c);
    if (activeMerge && !mergesHit.includes(activeMerge)) mergesHit.push(activeMerge);
    for (const a of imageMergeAnchors) {
      const m = sheet.getMergeAt(a.r, a.c);
      if (m && !mergesHit.includes(m)) mergesHit.push(m);
    }
    let didUnmerge = false;
    for (const m of mergesHit) {
      if (sheet.unmergeAt(m.r1, m.c1, false)) didUnmerge = true;
    }
    // 侧栏元数据若覆盖被清区域，一并去掉，避免 gutter 列继续 display:none
    if (state.looseSideLabels?.length) {
      state.looseSideLabels = state.looseSideLabels.filter(
        (e) => e.bandR2 < s.r1 || e.bandR1 > s.r2 || e.labelCol < s.c1 || e.labelCol > s.c2,
      );
    }

    // Delete：内容 + 边框/格式；整表选中的明细带一并删掉
    const regionsToRemove = state.subformRegions.filter(
      (sr) =>
        s.r1 <= sr.anchorRow &&
        s.c1 <= sr.anchorCol &&
        s.r2 >= sr.anchorRow + sr.spanRows - 1 &&
        s.c2 >= sr.anchorCol + sr.spanCols - 1,
    );

    for (const [r, c] of selectedCellCoords()) {
      const region = findSubformRegionAt(r, c);
      if (region) {
        const subR = r - region.anchorRow;
        const subC = c - region.anchorCol;
        const subCell = region.cells[subR]?.[subC];
        if (subCell) {
          subCell.value = '';
          subCell.binding = null;
          subCell.style = {};
          subCell.merge = null;
        }
        const mainCell = cellAt(r, c);
        if (mainCell) {
          mainCell.value = '';
          mainCell.binding = null;
          mainCell.style = {};
          mainCell.merge = null;
        }
      } else {
        const cell = cellAt(r, c);
        if (!cell) continue;
        cell.value = '';
        cell.binding = null;
        cell.style = {};
        cell.merge = null;
      }
    }

    if (regionsToRemove.length) {
      for (const region of regionsToRemove) {
        for (let r = 0; r < region.spanRows; r += 1) {
          for (let c = 0; c < region.spanCols; c += 1) {
            const mainCell = cellAt(region.anchorRow + r, region.anchorCol + c);
            if (!mainCell) continue;
            mainCell.value = '';
            mainCell.binding = null;
            mainCell.style = {};
            mainCell.merge = null;
          }
        }
        const idx = state.subformRegions.findIndex((x) => x.id === region.id);
        if (idx >= 0) state.subformRegions.splice(idx, 1);
      }
      state.fillWidthBands = state.fillWidthBands.filter((b) =>
        regionsToRemove.every((sr) => b.r2 < sr.anchorRow || b.r1 >= sr.anchorRow + sr.spanRows),
      );
    }

    // 无论本次是否拆过，都按 merges 重建标记，避免残留 parent 导致大块空白
    sheet.rebuildMergeMarkers();
    if (didUnmerge || imageMergeAnchors.length) {
      const ar = state.active.r;
      const ac = state.active.c;
      state.selection = { r1: ar, c1: ac, r2: ar, c2: ac };
    }
    onDataChange?.();
  }

  function clearSelectionFormats(): void {
    applyToSelection((cell) => {
      if (cell) cell.style = {};
    });
  }

  function handleKeydown(e: KeyboardEvent): void {
    if (state.editing) return;
    const tag = (e.target as HTMLElement)?.tagName ?? '';
    if (['INPUT', 'SELECT', 'TEXTAREA'].includes(tag)) return;

    const { r, c } = state.active;
    const ctrl = e.ctrlKey || e.metaKey;

    if (e.key === 'Escape') return;

    if (ctrl && e.key.toLowerCase() === 'z') {
      e.preventDefault();
      history.undo();
      return;
    }
    if (ctrl && e.key.toLowerCase() === 'y') {
      e.preventDefault();
      history.redo();
      return;
    }
    if (ctrl && e.key.toLowerCase() === 'a') {
      e.preventDefault();
      selectAll();
      return;
    }
    // Ctrl+C: copy cells (value + binding + style)
    if (ctrl && e.key.toLowerCase() === 'c') {
      e.preventDefault();
      copySelectionToClipboard();
      return;
    }
    // Ctrl+X: cut cells (preserve binding on paste)
    if (ctrl && e.key.toLowerCase() === 'x') {
      e.preventDefault();
      cutSelectionToClipboard();
      return;
    }
    // Ctrl+V: paste from clipboard
    if (ctrl && e.key.toLowerCase() === 'v') {
      e.preventDefault();
      pasteFromClipboard();
      return;
    }
    if (ctrl && ['b', 'i', 'u'].includes(e.key.toLowerCase())) {
      e.preventDefault();
      const propMap: Record<string, string> = { b: 'bold', i: 'italic', u: 'underline' };
      const prop = propMap[e.key.toLowerCase()];
      applyToSelection((cell) => {
        if (cell)
          (cell.style as Record<string, unknown>)[prop] = !(cell.style as Record<string, unknown>)[
            prop
          ];
      });
      return;
    }

    if (e.key === 'ArrowUp') {
      e.preventDefault();
      selectCell(r - 1, c, e.shiftKey);
      return;
    }
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      selectCell(r + 1, c, e.shiftKey);
      return;
    }
    if (e.key === 'ArrowLeft') {
      e.preventDefault();
      selectCell(r, c - 1, e.shiftKey);
      return;
    }
    if (e.key === 'ArrowRight') {
      e.preventDefault();
      selectCell(r, c + 1, e.shiftKey);
      return;
    }
    if (e.key === 'Tab') {
      e.preventDefault();
      selectCell(r, c + (e.shiftKey ? -1 : 1));
      return;
    }
    if (e.key === 'Home') {
      e.preventDefault();
      selectCell(ctrl ? 0 : r, 0, e.shiftKey);
      return;
    }
    if (e.key === 'Delete' || e.key === 'Backspace') {
      e.preventDefault();
      clearSelectionContents();
    }
  }

  // --- Copy / Cut / Paste（内部保留 binding，避免 {{图片}} 剪切后变成纯文字） ---
  type ClipboardCell = {
    value: string;
    binding: CellBinding | null;
    style: CellStyle;
  };

  let internalClipboard: ClipboardCell[][] | null = null;
  let lastCopiedPlainText = '';

  function cloneJson<T>(v: T): T {
    return JSON.parse(JSON.stringify(v)) as T;
  }

  function normalizePlainText(text: string): string {
    return text.replace(/\r\n/g, '\n').replace(/\r/g, '\n').replace(/\n+$/g, '');
  }

  function softNormalizePlain(text: string): string {
    return normalizePlainText(text)
      .replace(/\u00A0/g, ' ')
      .replace(/[ \t]+$/gm, '')
      .trim();
  }

  function resolveSubformLabelForClipboard(subformFieldId: string): string | null {
    for (const region of state.subformRegions) {
      const t = region.tables.find((x) => x.subformFieldId === subformFieldId);
      if (t?.subformLabel) return t.subformLabel;
    }
    return null;
  }

  function readCellForClipboard(r: number, c: number): ClipboardCell {
    const region = findSubformRegionAt(r, c);
    const cell = region ? region.cells[r - region.anchorRow]?.[c - region.anchorCol] : cellAt(r, c);
    return {
      value: cell?.value ?? '',
      binding: cell?.binding ? cloneJson(cell.binding) : null,
      style: cell?.style ? cloneJson(cell.style) : {},
    };
  }

  function matrixToPlainText(matrix: ClipboardCell[][]): string {
    return matrix
      .map((row) =>
        row
          .map((cell) => {
            if ((cell.value ?? '').trim()) return cell.value;
            const b = cell.binding;
            if (b?.type === 'field') {
              const field = b.fieldLabel || b.fieldCode || '';
              if (b.subformFieldId) {
                const sf = resolveSubformLabelForClipboard(b.subformFieldId);
                return sf ? `{{${sf}.${field}}}` : `{{${field}}}`;
              }
              return `{{${field}}}`;
            }
            if (b?.type === 'system') return `{{${b.label || b.systemKey || ''}}}`;
            if (b?.type === 'qrcode') return b.label || '{二维码}';
            if (b?.type === 'formula') return `[=${b.expression}]`;
            return cell.value ?? '';
          })
          .join('\t'),
      )
      .join('\n');
  }

  function writePlainTextToSystemClipboard(text: string): void {
    lastCopiedPlainText = text;
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).catch(() => {});
    } else {
      const ta = document.createElement('textarea');
      ta.value = text;
      ta.style.position = 'fixed';
      ta.style.left = '-9999px';
      document.body.appendChild(ta);
      ta.select();
      document.execCommand('copy');
      document.body.removeChild(ta);
    }
  }

  function snapshotSelectionMatrix(): ClipboardCell[][] {
    const s = sheet.normalizedSelection();
    const rows: ClipboardCell[][] = [];
    for (let r = s.r1; r <= s.r2; r += 1) {
      const cols: ClipboardCell[] = [];
      for (let c = s.c1; c <= s.c2; c += 1) {
        cols.push(readCellForClipboard(r, c));
      }
      rows.push(cols);
    }
    return rows;
  }

  function copySelectionToClipboard(): void {
    internalClipboard = snapshotSelectionMatrix();
    writePlainTextToSystemClipboard(matrixToPlainText(internalClipboard));
  }

  function cutSelectionToClipboard(): void {
    copySelectionToClipboard();
    // 剪切：清掉源格内容与绑定（与 Delete 一致），粘贴时从内部剪贴板恢复
    clearSelectionContents();
  }

  function applyClipboardCell(
    tr: number,
    tc: number,
    src: ClipboardCell,
    opts: { preserveStyle: boolean },
  ): { hitSubform: boolean; hitMain: boolean } {
    let hitSubform = false;
    let hitMain = false;

    // 粘贴到合并区：先拆开，避免写进子格被静默跳过
    const merge = sheet.getMergeAt(tr, tc);
    if (merge && (merge.r2 > merge.r1 || merge.c2 > merge.c1)) {
      sheet.unmergeAt(merge.r1, merge.c1, false);
    }

    const region = findSubformRegionAt(tr, tc);
    if (region) {
      hitSubform = true;
      const subR = tr - region.anchorRow;
      const subC = tc - region.anchorCol;
      const subCell = region.cells[subR]?.[subC];
      const mainCell = cellAt(tr, tc);
      if (!subCell) return { hitSubform, hitMain };
      if (subCell.merge && 'parent' in subCell.merge) return { hitSubform, hitMain };
      const nextBinding = normalizePastedBinding(src.value, src.binding);
      subCell.value =
        src.value ||
        (nextBinding?.type === 'field'
          ? `{{${nextBinding.fieldLabel || nextBinding.fieldCode}}}`
          : src.value);
      // 子表占位：尽量保留 {{子表.字段}} 文案
      if (
        nextBinding?.type === 'field' &&
        nextBinding.subformFieldId &&
        !(src.value || '').trim()
      ) {
        const sf = resolveSubformLabelForClipboard(nextBinding.subformFieldId);
        subCell.value = sf
          ? `{{${sf}.${nextBinding.fieldLabel || nextBinding.fieldCode}}}`
          : `{{${nextBinding.fieldLabel || nextBinding.fieldCode}}}`;
      }
      subCell.binding = nextBinding;
      if (opts.preserveStyle) subCell.style = cloneJson(src.style);
      if (mainCell) {
        mainCell.value = subCell.value;
        mainCell.binding = subCell.binding
          ? ({ ...subCell.binding } as typeof mainCell.binding)
          : null;
        if (opts.preserveStyle) mainCell.style = { ...subCell.style };
      }
    } else {
      hitMain = true;
      // 子表字段不能落到其它明细表占用的行上（与拖入规则一致）
      if (
        src.binding?.type === 'field' &&
        src.binding.subformFieldId &&
        state.subformRegions.some((sr) => tr >= sr.anchorRow && tr < sr.anchorRow + sr.spanRows)
      ) {
        return { hitSubform, hitMain };
      }
      const cell = cellAt(tr, tc);
      if (cell) {
        if (cell.merge && 'parent' in cell.merge) return { hitSubform, hitMain };
        const nextBinding = normalizePastedBinding(src.value, src.binding);
        cell.value =
          (src.value || '').trim() ||
          (nextBinding?.type === 'field'
            ? `{{${nextBinding.fieldLabel || nextBinding.fieldCode}}}`
            : src.value);
        cell.binding = nextBinding;
        if (opts.preserveStyle) cell.style = cloneJson(src.style);
      }
    }
    return { hitSubform, hitMain };
  }

  function pasteRichMatrix(matrix: ClipboardCell[][]): void {
    history.pushHistory();
    let hitSubform = false;
    let hitMain = false;
    let blockedLooseOnRegionRow = false;
    const { r: ar, c: ac } = state.active;
    for (let i = 0; i < matrix.length; i += 1) {
      const row = matrix[i]!;
      for (let j = 0; j < row.length; j += 1) {
        const tr = ar + i;
        const tc = ac + j;
        if (tr >= SHEET_DEFAULTS.rows || tc >= SHEET_DEFAULTS.cols) continue;
        const src = row[j]!;
        if (
          src.binding?.type === 'field' &&
          src.binding.subformFieldId &&
          !findSubformRegionAt(tr, tc) &&
          state.subformRegions.some((sr) => tr >= sr.anchorRow && tr < sr.anchorRow + sr.spanRows)
        ) {
          blockedLooseOnRegionRow = true;
          continue;
        }
        const flags = applyClipboardCell(tr, tc, src, { preserveStyle: true });
        hitSubform ||= flags.hitSubform;
        hitMain ||= flags.hitMain;
      }
    }
    if (blockedLooseOnRegionRow) {
      ElMessage.warning('子表字段不能与明细表放在同一行，请粘贴到其它空白行');
    }
    if (hitSubform && hitMain) {
      ElMessage.warning('粘贴区域跨越主表与子表，请核对两边内容是否正确');
    }
    onDataChange?.();
  }

  function pasteFromClipboard(): void {
    const readClipboard = () => {
      if (navigator.clipboard && navigator.clipboard.readText) {
        return navigator.clipboard.readText();
      }
      return Promise.resolve('');
    };
    readClipboard()
      .then(async (text) => {
        // 本编辑器内复制/剪切：优先富粘贴保留 binding（系统剪贴板常被改写导致误走纯文本）
        if (internalClipboard?.length) {
          const got = softNormalizePlain(text || '');
          const last = softNormalizePlain(lastCopiedPlainText);
          const recomputed = softNormalizePlain(matrixToPlainText(internalClipboard));
          const compact = (s: string) => s.replace(/\s+/g, '');
          const looksSameSession =
            !got ||
            got === last ||
            got === recomputed ||
            compact(got) === compact(last) ||
            compact(got) === compact(recomputed);
          if (looksSameSession) {
            pasteRichMatrix(internalClipboard);
            return;
          }
        }
        if (!softNormalizePlain(text || '')) {
          if (internalClipboard?.length) pasteRichMatrix(internalClipboard);
          return;
        }
        const normalized = normalizePlainText(text || '');
        const lines = normalized.split('\n').map((l) => l.split('\t'));
        if (lines.length === 0) return;

        const { r: ar, c: ac } = state.active;
        let clearsBinding = false;
        for (let i = 0; i < lines.length; i += 1) {
          for (let j = 0; j < lines[i]!.length; j += 1) {
            const tr = ar + i;
            const tc = ac + j;
            if (tr >= SHEET_DEFAULTS.rows || tc >= SHEET_DEFAULTS.cols) continue;
            const region = findSubformRegionAt(tr, tc);
            const plain = lines[i]![j] ?? '';
            // 能从 {{标签}} 还原 binding 的纯文本，不算「清除绑定」
            const canRebind = Boolean(resolveBindingFromPlaceholderText(plain, schemaFields()));
            if (region) {
              const subCell = region.cells[tr - region.anchorRow]?.[tc - region.anchorCol];
              if (subCell?.binding && !canRebind) clearsBinding = true;
            } else if (cellAt(tr, tc)?.binding && !canRebind) {
              clearsBinding = true;
            }
            if (clearsBinding) break;
          }
          if (clearsBinding) break;
        }

        if (clearsBinding) {
          try {
            await ElMessageBox.confirm(
              '粘贴将清除单元格上的字段绑定，变为普通文字，打印时不再取表单数据。是否继续？',
              '清除字段绑定',
              {
                type: 'warning',
                confirmButtonText: '仍要粘贴',
                cancelButtonText: '取消',
                closeOnClickModal: false,
              },
            );
          } catch {
            return;
          }
        }

        history.pushHistory();
        let hitSubform = false;
        let hitMain = false;
        let rebound = 0;

        for (let i = 0; i < lines.length; i += 1) {
          for (let j = 0; j < lines[i]!.length; j += 1) {
            const tr = ar + i;
            const tc = ac + j;
            if (tr >= SHEET_DEFAULTS.rows || tc >= SHEET_DEFAULTS.cols) continue;
            const plain = lines[i]![j] ?? '';
            const reboundBinding = resolveBindingFromPlaceholderText(plain, schemaFields());
            if (reboundBinding) rebound += 1;
            const flags = applyClipboardCell(
              tr,
              tc,
              {
                value: plain,
                binding: reboundBinding,
                style: {},
              },
              { preserveStyle: false },
            );
            hitSubform ||= flags.hitSubform;
            hitMain ||= flags.hitMain;
          }
        }
        if (hitSubform && hitMain) {
          ElMessage.warning('粘贴区域跨越主表与子表，请核对两边内容是否正确');
        } else if (rebound > 0) {
          ElMessage.success(`已识别 ${rebound} 个字段绑定，预览可正常取数`);
        }
        onDataChange?.();
      })
      .catch(() => {
        // 读系统剪贴板失败时，若有内部剪贴板仍可粘贴
        if (internalClipboard?.length) pasteRichMatrix(internalClipboard);
      });
  }

  return {
    selectCell,
    selectColumns,
    selectRows,
    selectAll,
    selectedCellCoords,
    applyToSelection,
    clearSelectionContents,
    clearSelectionFormats,
    handleKeydown,
  };
}
