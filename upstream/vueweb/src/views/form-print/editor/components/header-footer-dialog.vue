<script setup lang="ts">
import { computed, nextTick, reactive, ref, watch } from 'vue';
import StandardDialog from '@/components/common/standard-dialog.vue';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import type { Cell, CellStyle, PageHeaderFooter } from '../types';
import { makeCell } from '../types';
import { headerFooterCellText, insertHeaderFooterField } from '../utils/header-footer-insert';

defineOptions({ name: 'HeaderFooterDialog' });

const props = defineProps<{
  fields: PersistedFieldSchema[];
  colCount: number;
  pageHeader: PageHeaderFooter | null;
  pageFooter: PageHeaderFooter | null;
}>();

const emit = defineEmits<{
  save: [header: PageHeaderFooter | null, footer: PageHeaderFooter | null];
}>();

const visible = defineModel<boolean>({ required: true });

const HF_COLS = 3;

function makeEmptyHFCells(): Cell[][] {
  return [Array.from({ length: HF_COLS }, makeCell)];
}

function makeEmptyHF(): PageHeaderFooter {
  return {
    enabled: true,
    height: 15,
    cells: makeEmptyHFCells(),
    rowHeights: [32],
    colWidths: [],
    merges: [],
  };
}

const headerCells = reactive<Cell[]>(Array.from({ length: HF_COLS }, makeCell));
const footerCells = reactive<Cell[]>(Array.from({ length: HF_COLS }, makeCell));
const firstPageExcluded = ref(false);

const activeZone = ref<'header' | 'footer'>('header');
const activeCol = ref(0);

watch(visible, (v) => {
  if (!v) return;
  const h = props.pageHeader;
  const f = props.pageFooter;
  for (let i = 0; i < HF_COLS; i += 1) {
    Object.assign(
      headerCells[i],
      h?.cells?.[0]?.[i] ? JSON.parse(JSON.stringify(h.cells[0][i])) : makeCell(),
    );
    Object.assign(
      footerCells[i],
      f?.cells?.[0]?.[i] ? JSON.parse(JSON.stringify(f.cells[0][i])) : makeCell(),
    );
  }
  firstPageExcluded.value = Boolean(h?.excludeFirstPage || f?.excludeFirstPage);
  activeZone.value = 'header';
  activeCol.value = 0;
});

const activeCell = computed(() => {
  return activeZone.value === 'header'
    ? headerCells[activeCol.value]
    : footerCells[activeCol.value];
});

function onCellFocus(zone: 'header' | 'footer', col: number): void {
  activeZone.value = zone;
  activeCol.value = col;
}

const editingKey = ref<string | null>(null);

function onCellClick(zone: 'header' | 'footer', col: number, event: MouseEvent): void {
  onCellFocus(zone, col);
  editingKey.value = `${zone}-${col}`;
  if (event.target instanceof HTMLInputElement) return;
  nextTick(() => {
    const el = document.querySelector(
      `.hf-cell-input[data-key="${zone}-${col}"]`,
    ) as HTMLInputElement;
    el?.focus();
    const cells = zone === 'header' ? headerCells : footerCells;
    const end = headerFooterCellText(cells[col]).length;
    el?.setSelectionRange(end, end);
  });
}

function onCellInput(zone: 'header' | 'footer', col: number, value: string): void {
  const cells = zone === 'header' ? headerCells : footerCells;
  cells[col].value = value;
  cells[col].binding = null;
}

function insertField(code: string, label: string, type: 'system' | 'field'): void {
  const cell = activeCell.value;
  if (!cell) return;
  const defaultAlign = activeCol.value === 0 ? 'left' : activeCol.value === 2 ? 'right' : 'center';
  const input = document.querySelector(
    `.hf-cell-input[data-key="${activeZone.value}-${activeCol.value}"]`,
  ) as HTMLInputElement | null;
  const selection =
    input?.selectionStart != null && input.selectionEnd != null
      ? { start: input.selectionStart, end: input.selectionEnd }
      : null;
  const binding =
    type === 'system'
      ? ({ type: 'system', systemKey: code, label } as const)
      : ({ type: 'field', fieldCode: code, fieldLabel: label } as const);
  const inserted = insertHeaderFooterField(cell, binding, selection);
  cell.value = inserted.value;
  cell.binding = inserted.binding;
  if (!cell.style.align) {
    cell.style = { ...cell.style, align: defaultAlign };
  }
  nextTick(() => {
    input?.focus();
    input?.setSelectionRange(inserted.caret, inserted.caret);
  });
}

function applyStyle(patch: Partial<CellStyle>): void {
  const cell = activeCell.value;
  if (!cell) return;
  cell.style = { ...cell.style, ...patch };
}

function toggleBold(): void {
  applyStyle({ bold: !activeCell.value?.style.bold });
}

function toggleItalic(): void {
  applyStyle({ italic: !activeCell.value?.style.italic });
}

function toggleUnderline(): void {
  applyStyle({ underline: !activeCell.value?.style.underline });
}

const SYSTEM_FIELDS = [
  { code: 'page_number', label: '页码' },
  { code: 'total_pages', label: '总页数' },
  { code: 'print_date', label: '打印日期' },
  { code: 'created_by', label: '创建人' },
];

function cellDisplayText(cell: Cell): string {
  return headerFooterCellText(cell);
}

function onSave(): void {
  const normalizeRow = (cells: Cell[]) =>
    cells.map((c, i) => {
      const clone = JSON.parse(JSON.stringify(c)) as Cell;
      const defaultAlign = i === 0 ? 'left' : i === 2 ? 'right' : 'center';
      if (!clone.style.align) clone.style = { ...clone.style, align: defaultAlign };
      if (!String(clone.value || '').trim()) {
        clone.value = '';
        clone.binding = null;
      }
      return clone;
    });

  const buildHF = (cells: Cell[]): PageHeaderFooter => ({
    enabled: true,
    height: 15,
    cells: [normalizeRow(cells)],
    rowHeights: [32],
    colWidths: [1, 1, 1],
    merges: [],
    excludeFirstPage: firstPageExcluded.value,
  });

  emit('save', buildHF(headerCells), buildHF(footerCells));
  // 延后关窗，避免与 Element Plus 下拉/选择器卸载竞态（emitsOptions null）
  nextTick(() => {
    visible.value = false;
  });
}
</script>

<template>
  <StandardDialog
    v-model="visible"
    title="页眉页脚设置"
    width="860px"
    :show-fullscreen="false"
    :destroy-on-close="false"
  >
    <!-- Toolbar -->
    <div class="hf-toolbar">
      <ElDropdown trigger="click" size="small">
        <ElButton size="small">
          <svg viewBox="0 0 20 20" style="width: 14px; height: 14px; margin-right: 4px">
            <rect
              x="2"
              y="2"
              width="16"
              height="5"
              rx="1"
              fill="none"
              stroke="currentColor"
              stroke-width="1.2"
            />
            <rect
              x="2"
              y="10"
              width="16"
              height="8"
              rx="1"
              fill="none"
              stroke="currentColor"
              stroke-width="1.2"
            />
          </svg>
          插入·模板字段
        </ElButton>
        <template #dropdown>
          <ElDropdownMenu>
            <ElDropdownItem
              v-for="sf in SYSTEM_FIELDS"
              :key="sf.code"
              @click="insertField(sf.code, sf.label, 'system')"
            >
              {{ sf.label }}
            </ElDropdownItem>
            <ElDropdownItem v-if="fields.length" divided disabled>表单字段</ElDropdownItem>
            <ElDropdownItem
              v-for="f in fields.slice(0, 20)"
              :key="f.code"
              @click="insertField(f.code, f.label, 'field')"
            >
              {{ f.label }}
            </ElDropdownItem>
          </ElDropdownMenu>
        </template>
      </ElDropdown>

      <div class="hf-toolbar__sep" />

      <ElTooltip content="加粗" :show-after="300">
        <button class="hf-tb-btn" :class="{ active: activeCell?.style.bold }" @click="toggleBold">
          <svg viewBox="0 0 24 24" class="hf-tb-icon">
            <path
              d="M15.6 10.79c.97-.67 1.65-1.77 1.65-2.79 0-2.26-1.75-4-4-4H7v14h7.04c2.09 0 3.71-1.7 3.71-3.79 0-1.52-.86-2.82-2.15-3.42zM10 6.5h3c.83 0 1.5.67 1.5 1.5s-.67 1.5-1.5 1.5h-3v-3zm3.5 9H10v-3h3.5c.83 0 1.5.67 1.5 1.5s-.67 1.5-1.5 1.5z"
              fill="currentColor"
            />
          </svg>
        </button>
      </ElTooltip>
      <ElTooltip content="斜体" :show-after="300">
        <button
          class="hf-tb-btn"
          :class="{ active: activeCell?.style.italic }"
          @click="toggleItalic"
        >
          <svg viewBox="0 0 24 24" class="hf-tb-icon">
            <path d="M10 4v3h2.21l-3.42 8H6v3h8v-3h-2.21l3.42-8H18V4z" fill="currentColor" />
          </svg>
        </button>
      </ElTooltip>
      <ElTooltip content="下划线" :show-after="300">
        <button
          class="hf-tb-btn"
          :class="{ active: activeCell?.style.underline }"
          @click="toggleUnderline"
        >
          <svg viewBox="0 0 24 24" class="hf-tb-icon">
            <path
              d="M12 17c3.31 0 6-2.69 6-6V3h-2.5v8c0 1.93-1.57 3.5-3.5 3.5S8.5 12.93 8.5 11V3H6v8c0 3.31 2.69 6 6 6zm-7 2v2h14v-2H5z"
              fill="currentColor"
            />
          </svg>
        </button>
      </ElTooltip>

      <div class="hf-toolbar__sep" />

      <ElTooltip content="左对齐" :show-after="300">
        <button class="hf-tb-btn" @click="applyStyle({ align: 'left' })">
          <svg viewBox="0 0 24 24" class="hf-tb-icon">
            <path
              d="M15 15H3v2h12v-2zm0-8H3v2h12V7zM3 13h18v-2H3v2zM3 21h18v-2H3v2zM3 3v2h18V3H3z"
              fill="currentColor"
            />
          </svg>
        </button>
      </ElTooltip>
      <ElTooltip content="居中" :show-after="300">
        <button class="hf-tb-btn" @click="applyStyle({ align: 'center' })">
          <svg viewBox="0 0 24 24" class="hf-tb-icon">
            <path
              d="M7 15v2h10v-2H7zm-4 6h18v-2H3v2zm0-8h18v-2H3v2zm4-6v2h10V7H7zM3 3v2h18V3H3z"
              fill="currentColor"
            />
          </svg>
        </button>
      </ElTooltip>
      <ElTooltip content="右对齐" :show-after="300">
        <button class="hf-tb-btn" @click="applyStyle({ align: 'right' })">
          <svg viewBox="0 0 24 24" class="hf-tb-icon">
            <path
              d="M3 21h18v-2H3v2zm6-4h12v-2H9v2zm-6-4h18v-2H3v2zm6-4h12V7H9v2zM3 3v2h18V3H3z"
              fill="currentColor"
            />
          </svg>
        </button>
      </ElTooltip>

      <div class="hf-toolbar__sep" />

      <ElButton size="small" @click="insertField('page_number', '页码', 'system')">
        插入页码
      </ElButton>
      <ElButton size="small" @click="insertField('total_pages', '总页数', 'system')">
        插入总页数
      </ElButton>

      <div class="hf-toolbar__sep" />

      <ElCheckbox v-model="firstPageExcluded" size="small">首页不显示页眉页脚</ElCheckbox>
      <span class="hf-toolbar__hint">勾选后第 1 页不出现页眉/页脚（含页码）</span>
    </div>

    <!-- Paper preview area -->
    <div class="hf-paper-wrapper">
      <div class="hf-paper">
        <!-- Top margin area with header -->
        <div class="hf-margin-top">
          <div class="hf-margin-label">↕ 上边距</div>
          <div class="hf-zone">
            <div
              v-for="col in 3"
              :key="`h-${col - 1}`"
              class="hf-cell"
              :class="{ active: activeZone === 'header' && activeCol === col - 1 }"
              @click="onCellClick('header', col - 1, $event)"
            >
              <input
                class="hf-cell-input"
                :data-key="`header-${col - 1}`"
                :value="cellDisplayText(headerCells[col - 1])"
                :placeholder="col === 1 ? '左侧页眉' : col === 2 ? '居中页眉' : '右侧页眉'"
                :style="{
                  fontWeight: headerCells[col - 1].style.bold ? 'bold' : undefined,
                  fontStyle: headerCells[col - 1].style.italic ? 'italic' : undefined,
                  textDecoration: headerCells[col - 1].style.underline ? 'underline' : undefined,
                  textAlign:
                    headerCells[col - 1].style.align ??
                    (col === 1 ? 'left' : col === 2 ? 'center' : 'right'),
                }"
                @focus="onCellFocus('header', col - 1)"
                @input="onCellInput('header', col - 1, ($event.target as HTMLInputElement).value)"
              />
            </div>
          </div>
        </div>

        <!-- Content area (with left/right margin indication) -->
        <div class="hf-content-area">
          <div class="hf-margin-side hf-margin-side--left">
            <span class="hf-margin-side-label">左边距</span>
          </div>
          <div class="hf-content-inner" />
          <div class="hf-margin-side hf-margin-side--right">
            <span class="hf-margin-side-label">右边距</span>
          </div>
        </div>

        <!-- Bottom margin area with footer -->
        <div class="hf-margin-bottom">
          <div class="hf-zone">
            <div
              v-for="col in 3"
              :key="`f-${col - 1}`"
              class="hf-cell"
              :class="{ active: activeZone === 'footer' && activeCol === col - 1 }"
              @click="onCellClick('footer', col - 1, $event)"
            >
              <input
                class="hf-cell-input"
                :data-key="`footer-${col - 1}`"
                :value="cellDisplayText(footerCells[col - 1])"
                :placeholder="col === 1 ? '左侧页脚' : col === 2 ? '居中页脚' : '右侧页脚'"
                :style="{
                  fontWeight: footerCells[col - 1].style.bold ? 'bold' : undefined,
                  fontStyle: footerCells[col - 1].style.italic ? 'italic' : undefined,
                  textDecoration: footerCells[col - 1].style.underline ? 'underline' : undefined,
                  textAlign:
                    footerCells[col - 1].style.align ??
                    (col === 1 ? 'left' : col === 2 ? 'center' : 'right'),
                }"
                @focus="onCellFocus('footer', col - 1)"
                @input="onCellInput('footer', col - 1, ($event.target as HTMLInputElement).value)"
              />
            </div>
          </div>
          <div class="hf-margin-label">↕ 下边距</div>
        </div>
      </div>
    </div>

    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton type="primary" @click="onSave">保存</ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.hf-toolbar {
  display: flex;
  align-items: center;
  gap: 4px;
  padding: 8px 12px;
  background: var(--el-fill-color-lighter);
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px 6px 0 0;
  flex-wrap: wrap;
}

.hf-toolbar__sep {
  width: 1px;
  height: 20px;
  background: var(--el-border-color-lighter);
  margin: 0 4px;
}

.hf-toolbar__hint {
  font-size: 12px;
  color: var(--el-text-color-placeholder);
  margin-left: 4px;
}

.hf-tb-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 30px;
  height: 30px;
  border: none;
  border-radius: 4px;
  background: transparent;
  cursor: pointer;
  color: var(--el-text-color-primary);

  &:hover {
    background: var(--el-fill-color);
  }
  &.active {
    background: var(--el-color-primary-light-8);
    color: var(--el-color-primary);
  }
}

.hf-tb-icon {
  width: 18px;
  height: 18px;
}

.hf-paper-wrapper {
  background: #e8e8e8;
  padding: 24px 40px;
  border: 1px solid var(--el-border-color-lighter);
  border-top: none;
  border-radius: 0 0 6px 6px;
  display: flex;
  justify-content: center;
  overflow: auto;
  max-height: calc(100vh - 220px);
}

.hf-paper {
  width: 100%;
  max-width: 720px;
  min-height: 580px;
  background: #fff;
  box-shadow: 0 1px 8px rgba(0, 0, 0, 0.1);
  display: flex;
  flex-direction: column;
}

.hf-margin-top {
  background: #f7f8fa;
  border-bottom: 1px dashed #bbb;
  display: flex;
  flex-direction: column;
}

.hf-margin-bottom {
  background: #f7f8fa;
  border-top: 1px dashed #bbb;
  display: flex;
  flex-direction: column;
}

.hf-margin-label {
  font-size: 11px;
  color: #aaa;
  text-align: center;
  padding: 4px 0;
  user-select: none;
}

.hf-zone {
  display: flex;
  flex-shrink: 0;
  background: #fff;
}

.hf-cell {
  flex: 1;
  min-height: 36px;
  position: relative;
  border: 1px dashed transparent;

  & + & {
    border-left-color: #ddd;
  }

  &.active {
    border-color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
    z-index: 1;
  }
}

.hf-cell-input {
  width: 100%;
  height: 100%;
  min-height: 36px;
  border: none;
  outline: none;
  padding: 6px 10px;
  font-size: 13px;
  font-family: inherit;
  background: transparent;
  color: var(--el-text-color-primary);
  box-sizing: border-box;

  &::placeholder {
    color: #ccc;
    font-size: 12px;
  }
}

.hf-content-area {
  flex: 1;
  min-height: 360px;
  display: flex;
}

.hf-margin-side {
  width: 36px;
  flex-shrink: 0;
  background: #f7f8fa;
  display: flex;
  align-items: center;
  justify-content: center;
  position: relative;
}

.hf-margin-side--left {
  border-right: 1px dashed #bbb;
}

.hf-margin-side--right {
  border-left: 1px dashed #bbb;
}

.hf-margin-side-label {
  writing-mode: vertical-lr;
  font-size: 11px;
  color: #aaa;
  user-select: none;
  letter-spacing: 2px;
}

.hf-content-inner {
  flex: 1;
}
</style>
