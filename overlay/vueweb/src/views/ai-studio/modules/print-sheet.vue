<script setup lang="ts">
import { computed, ref } from 'vue';
import type { TemplateData } from '@/views/form-print/editor/types';
import { colName } from '@/views/form-print/editor/types';
import { type SheetCell, buildSheetModel } from './print-sheet-model';

defineOptions({ name: 'AiStudioPrintSheet' });

const props = defineProps<{
  data: TemplateData;
  /**
   * 蜂群看板在「画」这份模板：格子 key → 画它的那个 worker 的颜色。
   * 给了这个表，有内容的格子在被画到之前是空的；不给就是平常的设计视图。
   */
  painted?: Record<string, string> | null;
}>();

const rootRef = ref<HTMLElement>();

const model = computed(() => buildSheetModel(props.data));

/** 这一格还没被画到：先不出内容、不出框线 */
function isBlank(cell: SheetCell): boolean {
  return Boolean(props.painted) && cell.paintable && !props.painted?.[cell.key];
}

function cellStyle(cell: SheetCell) {
  if (isBlank(cell)) return undefined;
  const color = props.painted?.[cell.key];
  return color ? [cell.style, cell.border, { '--ai-paint': color }] : [cell.style, cell.border];
}

/** 光标层问：这一格现在在屏幕上的哪里 */
function cellRect(key: string): DOMRect | null {
  const el = rootRef.value?.querySelector<HTMLElement>(`[data-cell-key="${key}"]`);
  return el?.getBoundingClientRect() ?? null;
}

defineExpose({ cellRect });
</script>

<template>
  <div ref="rootRef" class="ai-sheet">
    <table
      class="ai-sheet__table"
      cellspacing="0"
      cellpadding="0"
      :style="{ width: `${model.tableWidth}px` }"
    >
      <colgroup>
        <col class="ai-sheet__gutter" />
        <col v-for="(w, c) in model.colWidths" :key="c" :style="{ width: `${w}px` }" />
      </colgroup>
      <thead>
        <tr>
          <th class="ai-sheet__corner" />
          <th v-for="(_, c) in model.colWidths" :key="c" class="ai-sheet__head">{{ colName(c) }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="(row, r) in model.rows" :key="r" :style="{ height: `${model.rowHeights[r]}px` }">
          <th class="ai-sheet__head ai-sheet__head--row">{{ r + 1 }}</th>
          <td
            v-for="cell in row"
            :key="cell.key"
            class="ai-sheet__cell"
            :class="{
              'ai-sheet__cell--subform': cell.inSubform && !isBlank(cell),
              'is-painted': !!painted?.[cell.key],
            }"
            :rowspan="cell.rowspan > 1 ? cell.rowspan : undefined"
            :colspan="cell.colspan > 1 ? cell.colspan : undefined"
            :style="cellStyle(cell)"
            :title="cell.inSubform ? `明细表：${cell.subformLabel}` : undefined"
            :data-cell-key="cell.key"
          >
            <template v-if="!isBlank(cell)">
              <img v-if="cell.image" :src="cell.image" class="ai-sheet__img" alt="" />
              <span
                v-else-if="cell.chip"
                class="ai-sheet__chip"
                :class="`ai-sheet__chip--${cell.chip}`"
              >
                {{ cell.text }}
              </span>
              <template v-else>{{ cell.text }}</template>
            </template>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<style scoped lang="scss">
.ai-sheet {
  display: inline-block;
  min-width: 100%;
  background: #fff;
}

.ai-sheet__table {
  table-layout: fixed;
  border-collapse: collapse;
  font-family: 'Microsoft YaHei', sans-serif;
  font-size: 12px;
  color: #202124;
}

.ai-sheet__corner,
.ai-sheet__head {
  height: 22px;
  padding: 0;
  font-size: 11px;
  font-weight: 500;
  color: #5f6368;
  text-align: center;
  background: #f1f3f4;
  border: 1px solid #dadce0;
  user-select: none;
}

.ai-sheet__gutter,
.ai-sheet__head--row {
  width: 36px;
}

.ai-sheet__cell {
  position: relative;
  box-sizing: border-box;
  padding: 2px 4px;
  line-height: 1.4;
  vertical-align: middle;
  // 淡网格线是「设计视图」的味道；真正打印出来的框线由 cell.border 内联样式盖上去
  outline: 1px solid #e8eaed;
  outline-offset: -1px;
}

/* 蜂群看板刚画到这一格：用那个 worker 的颜色亮一下，再褪成模板自己的样子 */
.ai-sheet__cell.is-painted {
  animation: ai-sheet-paint 0.6s ease-out both;
}

@keyframes ai-sheet-paint {
  from {
    background-color: color-mix(in srgb, var(--ai-paint, #409eff) 26%, #fff);
    box-shadow: inset 0 0 0 2px var(--ai-paint, #409eff);
  }

  60% {
    box-shadow: inset 0 0 0 2px color-mix(in srgb, var(--ai-paint, #409eff) 40%, transparent);
  }

  to {
    box-shadow: inset 0 0 0 2px transparent;
  }
}

.ai-sheet__cell--subform {
  background-image: repeating-linear-gradient(
    135deg,
    rgba(64, 128, 255, 0.05) 0 6px,
    transparent 6px 12px
  );
}

.ai-sheet__chip {
  display: inline-block;
  max-width: 100%;
  padding: 0 6px;
  border-radius: 3px;
  font-size: 11px;
  line-height: 18px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  vertical-align: middle;
}

.ai-sheet__chip--field {
  color: #1d4ed8;
  background: #dbeafe;
}

.ai-sheet__chip--system {
  color: #6d28d9;
  background: #ede9fe;
}

.ai-sheet__chip--formula {
  color: #047857;
  background: #d1fae5;
}

.ai-sheet__chip--qrcode {
  color: #92400e;
  background: #fef3c7;
}

.ai-sheet__img {
  display: block;
  max-width: 100%;
  max-height: 100%;
  object-fit: contain;
}
</style>
