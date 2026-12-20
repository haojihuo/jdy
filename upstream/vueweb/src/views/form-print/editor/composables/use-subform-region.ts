import { type ComputedRef, type Ref } from 'vue';
import { ElMessage } from 'element-plus';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import type { SubformRegionV2 } from '../types';
import { SHEET_DEFAULTS, makeSubformRegionId } from '../types';
import { buildPlainFieldBinding, fieldPlaceholderText } from '../utils/place-field-on-grid';
import {
  SUBFORM_CHILD_SKIP,
  appendSubformColumn,
  clearSubformFromMainGrid,
  findNextEmptyDataCol,
  findRegionBySubformId,
  findSubformPlacementConflict,
  findSubformRegionAt,
  initSubformCells,
  restoreFillWidthBandsToMainCols,
  subformRowsOverlapOthers,
  syncSubformToMainGrid,
  writeSubformFieldToColumn,
} from '../utils/subform-region-core';
import type { SubformGridRect } from '../utils/subform-region-core';
import type { useSheetState } from './use-sheet-state';
import type { useSheetSelection } from './use-sheet-selection';
import type { useSheetPersist } from './use-sheet-persist';
import type { useSheetHistory } from './use-sheet-history';

type SheetApi = ReturnType<typeof useSheetState>;
type HistoryApi = ReturnType<typeof useSheetHistory>;
type SelectionApi = ReturnType<typeof useSheetSelection>;
type PersistApi = ReturnType<typeof useSheetPersist>;

export function useSubformRegion(deps: {
  sheet: SheetApi;
  history: HistoryApi;
  selection: SelectionApi;
  persist: PersistApi;
  fields: () => PersistedFieldSchema[];
  activeSubformRegionId: Ref<string | null>;
  activeSubformRegion: ComputedRef<SubformRegionV2 | null>;
  maybeAutoFitCells: () => void;
  missingFieldRefs: Ref<unknown[]>;
  refreshFieldMismatch: () => void;
}) {
  const { state, cellAt } = deps.sheet;

  function syncRegion(region: SubformRegionV2): void {
    syncSubformToMainGrid(cellAt, region);
  }

  function findPlacementConflict(rect: SubformGridRect, sourceRect?: SubformGridRect): boolean {
    if (findSubformPlacementConflict(state.cells, state.merges, rect, sourceRect)) return true;
    return (state.looseSideLabels ?? []).some(
      (entry) =>
        rect.r1 <= entry.bandR2 &&
        rect.r2 >= entry.bandR1 &&
        rect.c1 <= Math.max(entry.labelCol, entry.contentCol) &&
        rect.c2 >= Math.min(entry.labelCol, entry.contentCol),
    );
  }

  function placeSubformTableAt(payload: {
    r: number;
    c: number;
    subformFieldId: string;
    subformLabel: string;
  }): void {
    const { r, c, subformFieldId } = payload;
    if (findSubformRegionAt(state.subformRegions, r, c)) {
      ElMessage.warning('请拖到空白单元格，不要叠在已有明细表上');
      return;
    }
    if (findRegionBySubformId(state.subformRegions, subformFieldId)) {
      ElMessage.warning('该子表已有明细表，请直接编辑或删后再拖');
      return;
    }

    const children = deps
      .fields()
      .filter((f) => f.parentId === subformFieldId && !SUBFORM_CHILD_SKIP.has(f.type));
    if (!children.length) {
      ElMessage.warning('该子表暂无可用字段');
      return;
    }

    const spanCols = children.length;
    const spanRows = 2;
    if (r + spanRows - 1 >= SHEET_DEFAULTS.rows || c + spanCols - 1 >= SHEET_DEFAULTS.cols) {
      ElMessage.warning('此处空间不足，请选择更靠上/靠左的单元格');
      return;
    }
    if (subformRowsOverlapOthers(state.subformRegions, null, r, spanRows)) {
      ElMessage.warning('不能与其他明细表占用相同行，请放到下方空白行');
      return;
    }
    if (findPlacementConflict({ r1: r, c1: c, r2: r + spanRows - 1, c2: c + spanCols - 1 })) {
      ElMessage.warning('目标区域已有主表内容、格式或合并单元格，请拖到空白区域；现有内容未修改');
      return;
    }

    deps.history.pushHistory();
    const parent = deps.fields().find((f) => f.id === subformFieldId);
    const region: SubformRegionV2 = {
      id: makeSubformRegionId(),
      mode: 'single',
      displayDirection: 'row',
      showHeaders: true,
      tables: [
        {
          subformFieldId,
          subformFieldCode: parent?.code ?? subformFieldId,
          subformLabel: payload.subformLabel || parent?.label || '子表单',
          isPrimary: true,
        },
      ],
      cells: [],
      rowHeights: [],
      colWidths: [],
      merges: [],
      anchorRow: r,
      anchorCol: c,
      spanRows,
      spanCols,
      dataRangeMode: 'all',
      pageBreakMode: 'auto',
      repeatHeaderOnNewPage: true,
      preventRowSplit: true,
      summaryScope: 'all',
    };
    initSubformCells(region, state.rowHeights, state.colWidths);
    children.forEach((child, col) => {
      writeSubformFieldToColumn(region, col, {
        fieldCode: child.code ?? child.id,
        fieldLabel: child.label,
        schemaFieldType: child.type,
        subformFieldId,
        subformLabel: payload.subformLabel || parent?.label || '子表单',
      });
    });
    state.subformRegions.push(region);
    syncRegion(region);
    deps.activeSubformRegionId.value = region.id;
    deps.selection.selectCell(r + 1, c);
    deps.maybeAutoFitCells();
    restoreFillWidthBandsToMainCols(state.fillWidthBands, state.colWidths);
    deps.persist.scheduleAutoSave();
  }

  function placeSubformFieldAt(payload: {
    r: number;
    c: number;
    fieldCode: string;
    fieldLabel: string;
    schemaFieldType?: string;
    subformFieldId: string;
    subformLabel: string;
  }): void {
    const { r, c, subformFieldId } = payload;
    const hit = findSubformRegionAt(state.subformRegions, r, c);

    if (hit) {
      const primaryId =
        hit.tables.find((t) => t.isPrimary)?.subformFieldId ?? hit.tables[0]?.subformFieldId;
      if (primaryId !== subformFieldId) {
        ElMessage.warning('不能将其他子表的字段放入此明细表');
        return;
      }
      deps.history.pushHistory();
      const dataRow = hit.showHeaders ? 1 : 0;
      const dropLocal = c - hit.anchorCol;
      let col = -1;
      if (dropLocal >= 0 && dropLocal < hit.spanCols && !hit.cells[dataRow]?.[dropLocal]?.binding) {
        col = dropLocal;
      } else {
        col = findNextEmptyDataCol(hit);
        if (col < 0) {
          clearSubformFromMainGrid(cellAt, hit);
          col = appendSubformColumn(hit, state.colWidths[hit.anchorCol + hit.spanCols - 1]);
        }
      }
      writeSubformFieldToColumn(hit, col, payload);
      syncRegion(hit);
      deps.activeSubformRegionId.value = hit.id;
      deps.selection.selectCell(hit.anchorRow + (hit.showHeaders ? 1 : 0), hit.anchorCol + col);
      deps.maybeAutoFitCells();
      deps.persist.scheduleAutoSave();
      return;
    }

    if (
      state.subformRegions.some(
        (region) => r >= region.anchorRow && r < region.anchorRow + region.spanRows,
      )
    ) {
      ElMessage.warning('字段不能与明细表放在同一行，请放到其他空白行');
      return;
    }

    deps.history.pushHistory();
    const binding = buildPlainFieldBinding({
      fieldCode: payload.fieldCode,
      fieldLabel: payload.fieldLabel,
      schemaFieldType: payload.schemaFieldType,
      subformFieldId,
    });
    const display = fieldPlaceholderText(payload.fieldLabel, payload.subformLabel);
    deps.sheet.setCellValue(r, c, display, binding as any);
    deps.selection.selectCell(r, c);
    deps.maybeAutoFitCells();
    deps.persist.scheduleAutoSave();
    if (deps.missingFieldRefs.value.length) deps.refreshFieldMismatch();
  }

  function doRemoveSubformRegion(regionId: string): void {
    const idx = state.subformRegions.findIndex((r) => r.id === regionId);
    if (idx < 0) return;
    const region = state.subformRegions[idx]!;
    clearSubformFromMainGrid(cellAt, region);
    state.subformRegions.splice(idx, 1);
    if (deps.activeSubformRegionId.value === regionId) deps.activeSubformRegionId.value = null;
    deps.persist.scheduleAutoSave();
  }

  function onSubformRegionUpdated(regionId: string): void {
    const region = state.subformRegions.find((r) => r.id === regionId);
    if (!region) return;
    syncRegion(region);
    deps.activeSubformRegionId.value = regionId;
    deps.maybeAutoFitCells();
    deps.persist.scheduleAutoSave();
  }

  function onRegionPropertyUpdate(regionId: string, patch: Partial<SubformRegionV2>): void {
    const region = state.subformRegions.find((r) => r.id === regionId);
    if (!region) return;
    deps.history.pushHistory();
    Object.assign(region, patch);
    region.showHeaders = true;
    syncRegion(region);
    deps.persist.scheduleAutoSave();
  }

  function onMoveSubformRegion(regionId: string, newAnchorRow: number, newAnchorCol: number): void {
    const region = state.subformRegions.find((r) => r.id === regionId);
    if (!region) return;
    if (
      newAnchorRow < 0 ||
      newAnchorCol < 0 ||
      newAnchorRow + region.spanRows > state.cells.length ||
      newAnchorCol + region.spanCols > (state.cells[0]?.length ?? 0)
    ) {
      ElMessage.warning('子表不能移出模板网格范围');
      return;
    }
    if (subformRowsOverlapOthers(state.subformRegions, regionId, newAnchorRow, region.spanRows)) {
      ElMessage.warning('不能与其他明细表占用相同行，请改为上下排列');
      return;
    }
    const sourceRect = {
      r1: region.anchorRow,
      c1: region.anchorCol,
      r2: region.anchorRow + region.spanRows - 1,
      c2: region.anchorCol + region.spanCols - 1,
    };
    const targetRect = {
      r1: newAnchorRow,
      c1: newAnchorCol,
      r2: newAnchorRow + region.spanRows - 1,
      c2: newAnchorCol + region.spanCols - 1,
    };
    if (findPlacementConflict(targetRect, sourceRect)) {
      ElMessage.warning('目标区域已有主表内容、格式或合并单元格，子表未移动');
      return;
    }
    deps.history.pushHistory();
    clearSubformFromMainGrid(cellAt, region);
    region.anchorRow = newAnchorRow;
    region.anchorCol = newAnchorCol;
    syncRegion(region);
    deps.persist.scheduleAutoSave();
  }

  return {
    placeSubformTableAt,
    placeSubformFieldAt,
    syncRegion,
    doRemoveSubformRegion,
    onSubformRegionUpdated,
    onRegionPropertyUpdate,
    onMoveSubformRegion,
  };
}
