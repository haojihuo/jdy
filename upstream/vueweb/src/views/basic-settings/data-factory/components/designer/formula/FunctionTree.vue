<script setup lang="ts">
import { computed, ref } from 'vue';
import type {
  FormulaFunctionCategoryId,
  FormulaFunctionDef,
} from '../../../constants/formulaFunctionCatalog';
import {
  DATA_FACTORY_FUNCTION_CATALOG as FORMULA_FUNCTION_CATALOG, // jdy2-g6: 只列后端算得了的函数
  getFormulaInsertTemplate,
  getFormulaListSubtitle,
  matchesFormulaFunctionSearch,
} from '../../../constants/formulaFunctionCatalog';

const emit = defineEmits<{
  /** 悬停或点击行时更新右侧说明（不插入） */
  select: [fn: FormulaFunctionDef];
  /** 点击整行或「+」时插入模板（与 select 配合：先说明后插入由父组件顺序处理） */
  insert: [snippet: string];
}>();

const openId = ref<FormulaFunctionCategoryId | null>('math');
/** 函数名 / 中文说明 / 用法等 */
const searchQuery = ref('');

const searchTrim = computed(() => searchQuery.value.trim());

/**
 * 有搜索词时：按关键词过滤各分类下的函数；
 * 无搜索词时：展示完整目录（折叠行为由 openId 控制）。
 */
const filteredCatalog = computed(() => {
  const q = searchTrim.value;
  if (!q) {
    return FORMULA_FUNCTION_CATALOG;
  }
  return FORMULA_FUNCTION_CATALOG.map((cat) => ({
    ...cat,
    items: cat.items.filter((fn) => matchesFormulaFunctionSearch(fn, cat.title, q)),
  })).filter((c) => c.items.length > 0);
});

function toggle(id: FormulaFunctionCategoryId): void {
  openId.value = openId.value === id ? null : id;
}

/** 某分类下的函数列表是否展开（搜索时全部展开便于浏览） */
function isCategoryOpen(catId: FormulaFunctionCategoryId): boolean {
  if (searchTrim.value !== '') {
    return true;
  }

  return openId.value === catId;
}

/** 有搜索关键词时分类标题点击不折叠，避免干扰浏览筛选结果 */
function onCategoryHeadClick(catId: FormulaFunctionCategoryId): void {
  if (searchTrim.value !== '') {
    return;
  }
  toggle(catId);
}

/** 仅更新右侧函数说明，不插入公式 */
function onFunctionHover(fn: FormulaFunctionDef): void {
  emit('select', fn);
}

/** 插入模板并同步选中说明（整行点击与「+」共用，+ 上使用 @click.stop 避免重复触发） */
function handleInsertFunction(fn: FormulaFunctionDef): void {
  emit('select', fn);
  emit('insert', getFormulaInsertTemplate(fn));
}
</script>

<template>
  <div class="ft">
    <div class="ft__head">函数</div>
    <div class="ft__search-wrap">
      <input
        v-model="searchQuery"
        type="search"
        class="ft__search"
        placeholder="搜索函数名、中文说明、用法…"
        autocomplete="off"
        aria-label="搜索函数"
      />
    </div>
    <div class="ft__body">
      <div v-if="filteredCatalog.length === 0" class="ft__empty">无匹配函数，请尝试其他关键词</div>
      <div v-for="cat in filteredCatalog" :key="cat.id" class="ft__cat">
        <button
          type="button"
          class="ft__cat-head"
          :class="{ 'ft__cat-head--open': isCategoryOpen(cat.id) }"
          @click="onCategoryHeadClick(cat.id)"
        >
          <span class="ft__chev" aria-hidden="true">{{ isCategoryOpen(cat.id) ? '▼' : '▶' }}</span>
          {{ cat.title }}
        </button>
        <div v-show="isCategoryOpen(cat.id)" class="ft__cat-body">
          <!-- 整行可点插入；悬停即预览右侧说明；「+」保留为显式插入入口 -->
          <div
            v-for="fn in cat.items"
            :key="fn.name"
            class="ft__function-item"
            role="button"
            tabindex="0"
            @mousedown.prevent
            @click="handleInsertFunction(fn)"
            @mouseenter="onFunctionHover(fn)"
            @keydown.enter.prevent="handleInsertFunction(fn)"
            @keydown.space.prevent="handleInsertFunction(fn)"
          >
            <div class="ft__function-main">
              <span class="ft__function-name">{{ fn.name }}</span>
              <button
                type="button"
                class="ft__function-add-btn"
                title="插入函数模板"
                aria-label="插入函数模板"
                @mousedown.prevent.stop
                @click.stop="handleInsertFunction(fn)"
              >
                +
              </button>
            </div>
            <div class="ft__function-desc">{{ getFormulaListSubtitle(fn) }}</div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.ft {
  display: flex;
  flex-direction: column;
  min-height: 0;
  height: 100%;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  background: #fff;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
  overflow: hidden;
}
.ft__head {
  padding: 11px 14px;
  font-size: 12px;
  font-weight: 600;
  color: #334155;
  letter-spacing: 0.02em;
  border-bottom: 1px solid #eef2f7;
  flex-shrink: 0;
  background: linear-gradient(180deg, #fafbfc, #fff);
}
.ft__search-wrap {
  padding: 8px 10px 6px;
  border-bottom: 1px solid #f1f5f9;
  flex-shrink: 0;
}
.ft__search {
  width: 100%;
  box-sizing: border-box;
  padding: 8px 10px;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  font-size: 12px;
  color: #0f172a;
  background: #f8fafc;
  transition:
    border-color 0.15s,
    background 0.15s;
}
.ft__search::placeholder {
  color: #94a3b8;
}
.ft__search:hover {
  border-color: #cbd5e1;
  background: #fff;
}
.ft__search:focus {
  outline: none;
  border-color: #3b82f6;
  background: #fff;
  box-shadow: 0 0 0 2px rgba(59, 130, 246, 0.12);
}
.ft__body {
  padding: 8px 6px 10px;
  overflow-y: auto;
  flex: 1;
  min-height: 0;
}
.ft__empty {
  padding: 20px 12px;
  font-size: 12px;
  color: #94a3b8;
  text-align: center;
  line-height: 1.5;
}
.ft__cat {
  margin-bottom: 4px;
}
.ft__cat-head {
  width: 100%;
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 8px 10px;
  border: none;
  border-radius: 8px;
  background: #f1f5f9;
  font-size: 13px;
  font-weight: 600;
  color: #334155;
  cursor: pointer;
  text-align: left;
}
.ft__cat-head:hover {
  background: #e2e8f0;
}
.ft__cat-head--open {
  background: #e0e7ff;
  color: #312e81;
}
.ft__chev {
  font-size: 10px;
  width: 14px;
  color: #64748b;
}
.ft__cat-body {
  padding: 6px 2px 4px 10px;
}
.ft__function-item {
  padding: 8px 10px;
  margin-bottom: 4px;
  border-radius: 6px;
  cursor: pointer;
  transition: background 0.15s ease;
  outline: none;
}
.ft__function-item:hover,
.ft__function-item:focus-visible {
  background: #f1f5f9;
}
.ft__function-item:focus-visible {
  box-shadow: 0 0 0 2px rgba(59, 130, 246, 0.25);
}
.ft__function-main {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}
.ft__function-name {
  font-family: ui-monospace, Menlo, Consolas, monospace;
  font-size: 13px;
  font-weight: 600;
  color: #1f2937;
  min-width: 0;
}
.ft__function-desc {
  margin-top: 3px;
  font-size: 12px;
  color: #8a94a6;
  line-height: 1.45;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}
.ft__function-add-btn {
  flex-shrink: 0;
  width: 28px;
  height: 28px;
  padding: 0;
  border: 1px dashed #cbd5e1;
  border-radius: 8px;
  background: #fff;
  font-size: 16px;
  line-height: 1;
  cursor: pointer;
  color: #64748b;
  opacity: 0;
  transition:
    opacity 0.15s ease,
    border-color 0.15s,
    color 0.15s;
}
.ft__function-item:hover .ft__function-add-btn,
.ft__function-item:focus-visible .ft__function-add-btn {
  opacity: 1;
}
.ft__function-add-btn:hover {
  border-color: #3b82f6;
  color: #2563eb;
  border-style: solid;
}
</style>
