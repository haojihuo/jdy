<script setup lang="ts">
import { nextTick, ref, useTemplateRef, watch } from 'vue';
import { usePopupZIndex } from '@/hooks/common/popup-z-index';
import type { UnionEmptyFillMode, UnionResultField } from '../../../utils/unionNodeConfig';

export type UnionBranchPickerState = {
  rfId: string;
  branchIndex: number;
  left: number;
  top: number;
  width: number;
  maxHeight: number;
  placement: 'below' | 'above';
};

const props = defineProps<{
  selectedUnionIncomingCount: number;
  unionValidationErrors: string[];
  unionDedupeFieldOptions: string[];
  unionDedupeFieldKeys: string[];
  unionResultFields: UnionResultField[];
  unionBranchFieldMaps: Record<string, string>[];
  unionBranchHeaders: string[];
  unionColumnDragId: string | null;
  unionResultEditingId: string | null;
  unionBranchPicker: UnionBranchPickerState | null;
  toggleUnionDedupeField: (key: string, checked: boolean) => void;
  unionPostProcessChange: () => void;
  unionColumnDragOver: (ev: DragEvent) => void;
  unionColumnDrop: (id: string, ev: DragEvent) => void;
  unionColumnDragStart: (id: string, ev: DragEvent) => void;
  unionColumnDragEnd: () => void;
  unionMappingColumnInferredType: (rf: UnionResultField) => string;
  unionFieldTypeDataKind: (rawType: string) => string;
  unionResultFieldTooltip: (rf: UnionResultField, type: string) => string;
  unionFieldTypeBadgeShort: (rawType: string) => string;
  finishUnionResultNameEdit: (rf: UnionResultField) => void;
  startUnionResultNameEdit: (rf: UnionResultField, ev?: MouseEvent | KeyboardEvent) => void;
  moveUnionResultColumn: (id: string, delta: number) => void;
  removeUnionColumnMappingRow: (id: string) => void;
  addUnionColumnMappingRow: () => void;
  unionBranchCellTooltip: (branchIndex: number, rf: UnionResultField) => string;
  openUnionBranchPicker: (
    rf: UnionResultField,
    branchIndex: number,
    ev: MouseEvent | KeyboardEvent,
  ) => void;
  unionBranchCellFieldType: (branchIndex: number, rf: UnionResultField) => string;
  clearUnionBranchMappingForCell: (rf: UnionResultField, branchIndex: number) => void;
  closeUnionBranchPicker: () => void;
  pickUnionBranchOption: (value: string) => void;
  unionBranchColumnOptions: (branchIndex: number) => string[];
  unionBranchColumnLabel?: (branchIndex: number, col: string) => string;
}>();

const unionErrorsFabOpen = defineModel<boolean>('unionErrorsFabOpen', { required: true });
const unionEmptyFill = defineModel<UnionEmptyFillMode>('unionEmptyFill', { required: true });
const unionDedupeEnabled = defineModel<boolean>('unionDedupeEnabled', { required: true });

const unionResultNameEditInput = useTemplateRef<HTMLInputElement>('unionResultNameEditInput');
const { allocatePopupZIndex } = usePopupZIndex();
/** 打开时向 Element Plus 取号，关闭后随 v-if 卸掉，不留遮罩。 */
const pickerLayerZIndex = ref<{ backdrop: number; panel: number } | null>(null);

watch(
  () => props.unionBranchPicker,
  (picker) => {
    if (!picker) {
      pickerLayerZIndex.value = null;
      return;
    }
    const backdrop = allocatePopupZIndex();
    pickerLayerZIndex.value = { backdrop, panel: allocatePopupZIndex() };
  },
  { immediate: true },
);

watch(
  () => props.unionResultEditingId,
  (id) => {
    if (!id) return;
    nextTick(() => {
      unionResultNameEditInput.value?.focus();
      unionResultNameEditInput.value?.select();
    });
  },
);

function branchColLabel(branchIndex: number, col: string): string {
  const k = String(col ?? '').trim();
  if (!k) return '';
  const fn = props.unionBranchColumnLabel;
  if (!fn) return k;
  const hit = fn(branchIndex, k);
  return hit && hit.trim() !== '' ? hit.trim() : k;
}
</script>

<template>
  <div class="union-merge-panel">
    <aside class="union-merge-panel__nav" aria-label="合并配置分区">
      <div class="union-merge-panel__nav-item union-merge-panel__nav-item--active">
        <span class="union-merge-panel__nav-bar" />
        合并结果
      </div>
    </aside>
    <div class="union-merge-panel__body">
      <template v-if="selectedUnionIncomingCount < 2">
        <div class="union-merge-empty">
          <p class="union-merge-empty__title">至少需要2个前置节点连接至本节点</p>
          <p class="union-merge-empty__desc">
            合并用于将多张结构相似的数据表按字段对应关系上下拼接。请在画布上从至少两个上游节点向本节点连线，再配置各分支字段与合并结果列的对应关系。
          </p>
        </div>
        <div v-if="unionValidationErrors.length > 0" class="inspector-err-fab">
          <button
            type="button"
            class="inspector-err-fab__btn"
            :aria-expanded="unionErrorsFabOpen"
            aria-label="查看合并节点校验错误"
            title="校验错误"
            @click="unionErrorsFabOpen = !unionErrorsFabOpen"
          >
            <span class="inspector-err-fab__glyph" aria-hidden="true">!</span>
            <span class="inspector-err-fab__badge">
              {{ unionValidationErrors.length }}
            </span>
          </button>
          <div
            v-show="unionErrorsFabOpen"
            class="inspector-err-fab__panel"
            role="region"
            aria-label="错误详情"
          >
            <ul class="inspector-err-fab__list">
              <li
                v-for="(msg, idx) in unionValidationErrors"
                :key="idx"
                class="inspector-err-fab__item"
              >
                <span class="inspector-err-fab__ico" aria-hidden="true">!</span>
                <span>{{ msg }}</span>
              </li>
            </ul>
          </div>
        </div>
      </template>
      <template v-else>
        <p class="union-merge-panel__hint">
          合并结果列为输出字段名（点击可编辑，↑↓
          调整顺序）；各分支行展示来源字段映射（别名即输出列名）。点击单元格选择上游字段；预览区可确认合并结果。
        </p>
        <div class="union-merge-options">
          <label class="union-merge-options__item">
            <span class="union-merge-options__label">空值填充</span>
            <select
              v-model="unionEmptyFill"
              class="union-merge-options__select"
              @change="unionPostProcessChange"
            >
              <option value="null">NULL</option>
              <option value="empty_string">空字符串</option>
            </select>
          </label>
          <label class="union-merge-options__item union-merge-options__item--check">
            <input v-model="unionDedupeEnabled" type="checkbox" @change="unionPostProcessChange" />
            <span>输出去重（按选定输出列保留首行）</span>
          </label>
          <div
            v-if="unionDedupeEnabled && unionDedupeFieldOptions.length > 0"
            class="union-merge-options__dedupe-fields"
          >
            <span class="union-merge-options__label">去重字段</span>
            <label
              v-for="col in unionDedupeFieldOptions"
              :key="'dedupe_' + col"
              class="union-merge-options__dedupe-chip"
            >
              <input
                type="checkbox"
                :checked="unionDedupeFieldKeys.includes(col)"
                @change="toggleUnionDedupeField(col, ($event.target as HTMLInputElement).checked)"
              />
              {{ col }}
            </label>
          </div>
        </div>
        <div class="union-merge-grid-wrap">
          <table class="union-merge-grid" cellspacing="0">
            <tbody>
              <tr class="union-merge-grid__row union-merge-grid__row--result">
                <th scope="row" class="union-merge-grid__row-label">
                  <span
                    class="union-merge-grid__row-label-inner union-merge-grid__row-label-inner--result"
                  >
                    合并结果
                  </span>
                </th>
                <td
                  v-for="rf in unionResultFields"
                  :key="rf.id"
                  class="union-merge-grid__cell union-merge-grid__cell--header union-merge-grid__cell--field-cell"
                  :class="{
                    'union-merge-grid__cell--drag-target':
                      unionColumnDragId && unionColumnDragId !== rf.id,
                  }"
                  @dragover="unionColumnDragOver"
                  @drop="unionColumnDrop(rf.id, $event)"
                >
                  <div
                    v-if="unionResultEditingId === rf.id"
                    class="union-field-cell union-field-cell--result union-field-cell--editing"
                    @mousedown.stop
                  >
                    <span
                      v-if="unionMappingColumnInferredType(rf)"
                      class="union-ft-badge"
                      :data-kind="unionFieldTypeDataKind(unionMappingColumnInferredType(rf))"
                      :title="unionResultFieldTooltip(rf, unionMappingColumnInferredType(rf))"
                    >
                      {{ unionFieldTypeBadgeShort(unionMappingColumnInferredType(rf)) }}
                    </span>
                    <input
                      ref="unionResultNameEditInput"
                      v-model="rf.key"
                      class="union-field-cell__input"
                      type="text"
                      maxlength="128"
                      placeholder="输出列名"
                      @blur="finishUnionResultNameEdit(rf)"
                      @keydown.enter.prevent="finishUnionResultNameEdit(rf)"
                    />
                  </div>
                  <div
                    v-else
                    class="union-field-cell union-field-cell--result"
                    :class="{
                      empty: !String(rf.key ?? '').trim(),
                      'union-field-cell--dragging': unionColumnDragId === rf.id,
                    }"
                    :title="unionResultFieldTooltip(rf, unionMappingColumnInferredType(rf))"
                    role="button"
                    tabindex="0"
                    @click="startUnionResultNameEdit(rf, $event)"
                    @keydown.enter.prevent="startUnionResultNameEdit(rf, $event)"
                  >
                    <span
                      class="union-field-cell__drag"
                      draggable="true"
                      title="拖动调整列顺序"
                      aria-label="拖动调整列顺序"
                      @dragstart.stop="unionColumnDragStart(rf.id, $event)"
                      @dragend="unionColumnDragEnd"
                      @click.stop
                    >
                      ⋮⋮
                    </span>
                    <span
                      v-if="unionMappingColumnInferredType(rf)"
                      class="union-ft-badge"
                      :data-kind="unionFieldTypeDataKind(unionMappingColumnInferredType(rf))"
                      :title="unionResultFieldTooltip(rf, unionMappingColumnInferredType(rf))"
                    >
                      {{ unionFieldTypeBadgeShort(unionMappingColumnInferredType(rf)) }}
                    </span>
                    <span class="union-field-cell__name">
                      {{ String(rf.key ?? '').trim() || '空' }}
                    </span>
                    <span class="union-field-cell__order">
                      <button
                        type="button"
                        class="union-field-cell__order-btn"
                        title="左移（提前）"
                        aria-label="左移合并列"
                        :disabled="unionResultFields.findIndex((x) => x.id === rf.id) <= 0"
                        @click.stop="moveUnionResultColumn(rf.id, -1)"
                      >
                        ↑
                      </button>
                      <button
                        type="button"
                        class="union-field-cell__order-btn"
                        title="右移（靠后）"
                        aria-label="右移合并列"
                        :disabled="
                          unionResultFields.findIndex((x) => x.id === rf.id) >=
                          unionResultFields.length - 1
                        "
                        @click.stop="moveUnionResultColumn(rf.id, 1)"
                      >
                        ↓
                      </button>
                    </span>
                    <button
                      type="button"
                      class="union-field-cell__delete"
                      title="删除该合并列及全部映射"
                      aria-label="删除该合并列及全部映射"
                      @click.stop="removeUnionColumnMappingRow(rf.id)"
                    >
                      🗑
                    </button>
                  </div>
                </td>
                <td class="union-merge-grid__cell union-merge-grid__cell--add">
                  <button
                    type="button"
                    class="union-merge-add-col"
                    title="添加合并列"
                    @click="addUnionColumnMappingRow"
                  >
                    +
                  </button>
                </td>
              </tr>
              <tr
                v-for="(branchName, bi) in unionBranchHeaders"
                :key="branchName + '_' + bi"
                class="union-merge-grid__row"
              >
                <th scope="row" class="union-merge-grid__row-label">
                  <span
                    class="union-merge-grid__row-label-inner union-merge-grid__row-label-inner--branch"
                  >
                    {{ branchName }}
                  </span>
                </th>
                <td
                  v-for="rf in unionResultFields"
                  :key="rf.id + '_' + bi"
                  class="union-merge-grid__cell union-merge-grid__cell--field-cell"
                >
                  <div
                    class="union-field-cell"
                    :class="{
                      empty: !String(
                        unionBranchFieldMaps[bi]?.[String(rf.key).trim()] ?? '',
                      ).trim(),
                    }"
                    :title="unionBranchCellTooltip(bi, rf)"
                    role="button"
                    tabindex="0"
                    @click="openUnionBranchPicker(rf, bi, $event)"
                    @keydown.enter.prevent="openUnionBranchPicker(rf, bi, $event)"
                  >
                    <span
                      v-if="unionBranchCellFieldType(bi, rf)"
                      class="union-ft-badge"
                      :data-kind="unionFieldTypeDataKind(unionBranchCellFieldType(bi, rf))"
                      :title="unionBranchCellTooltip(bi, rf)"
                    >
                      {{ unionFieldTypeBadgeShort(unionBranchCellFieldType(bi, rf)) }}
                    </span>
                    <span class="union-field-cell__name">
                      {{
                        branchColLabel(
                          bi,
                          String(unionBranchFieldMaps[bi]?.[String(rf.key).trim()] ?? '').trim(),
                        ) || '空'
                      }}
                    </span>
                    <button
                      type="button"
                      class="union-field-cell__delete"
                      title="清空该分支在此列的映射"
                      aria-label="清空该分支在此列的映射"
                      @click.stop="clearUnionBranchMappingForCell(rf, bi)"
                    >
                      🗑
                    </button>
                  </div>
                </td>
                <td class="union-merge-grid__cell union-merge-grid__cell--pad" />
              </tr>
            </tbody>
          </table>
        </div>
        <div
          v-if="unionValidationErrors.length > 0"
          class="inspector-err-fab inspector-err-fab--merge"
        >
          <button
            type="button"
            class="inspector-err-fab__btn"
            :aria-expanded="unionErrorsFabOpen"
            aria-label="查看合并节点校验错误"
            title="校验错误"
            @click="unionErrorsFabOpen = !unionErrorsFabOpen"
          >
            <span class="inspector-err-fab__glyph" aria-hidden="true">!</span>
            <span class="inspector-err-fab__badge">
              {{ unionValidationErrors.length }}
            </span>
          </button>
          <div
            v-show="unionErrorsFabOpen"
            class="inspector-err-fab__panel"
            role="region"
            aria-label="错误详情"
          >
            <ul class="inspector-err-fab__list">
              <li
                v-for="(msg, idx) in unionValidationErrors"
                :key="idx"
                class="inspector-err-fab__item"
              >
                <span class="inspector-err-fab__ico" aria-hidden="true">!</span>
                <span>{{ msg }}</span>
              </li>
            </ul>
          </div>
        </div>
      </template>
    </div>
  </div>
  <Teleport to="body">
    <template v-if="unionBranchPicker && pickerLayerZIndex">
      <div
        class="union-picker-backdrop"
        :style="{ zIndex: pickerLayerZIndex.backdrop }"
        @mousedown="closeUnionBranchPicker"
      />
      <div
        class="union-picker-panel"
        :class="{
          'union-picker-panel--above': unionBranchPicker.placement === 'above',
        }"
        role="listbox"
        :style="{
          position: 'fixed',
          left: unionBranchPicker.left + 'px',
          top: unionBranchPicker.top + 'px',
          width: unionBranchPicker.width + 'px',
          maxHeight: unionBranchPicker.maxHeight + 'px',
          zIndex: pickerLayerZIndex.panel,
        }"
        @mousedown.stop
      >
        <button
          type="button"
          class="union-picker-item union-picker-item--muted"
          role="option"
          @click="pickUnionBranchOption('')"
        >
          空
        </button>
        <button
          v-for="opt in unionBranchColumnOptions(unionBranchPicker.branchIndex)"
          :key="'pick_' + String(opt)"
          type="button"
          class="union-picker-item"
          role="option"
          @click="pickUnionBranchOption(String(opt))"
        >
          {{ branchColLabel(unionBranchPicker.branchIndex, String(opt)) }}
        </button>
      </div>
    </template>
  </Teleport>
</template>

<style scoped src="../../../styles/flow-designer.css"></style>
