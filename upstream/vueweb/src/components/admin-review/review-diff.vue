<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElButton, ElTag } from 'element-plus';
import {
  type CollapsedLine,
  type ReviewDiffItem,
  collapseSame,
  diffKind,
  diffStats,
  formatValue,
  lineDiff,
  listDiff,
  toText,
} from './review-model';

/** 通用双审组件：逐项 diff。value 显示「旧 → 新」；text / json 按行 diff（未变段折叠）；list 显示增删 */
const props = withDefaults(defineProps<{ items: ReviewDiffItem[]; maxLines?: number }>(), { maxLines: 40 });

const expanded = ref<Record<string, boolean>>({});

const rows = computed(() =>
  props.items.map(item => {
    const kind = diffKind(item);
    if (kind === 'text' || kind === 'json') {
      const lines = lineDiff(toText(item.before, kind), toText(item.after, kind));
      const collapsed = collapseSame(lines);
      return { item, kind, lines: collapsed, stats: diffStats(lines), list: null };
    }
    if (kind === 'list') return { item, kind, lines: [] as CollapsedLine[], stats: null, list: listDiff(item.before, item.after) };
    return { item, kind, lines: [] as CollapsedLine[], stats: null, list: null };
  }),
);

function visible(key: string, lines: CollapsedLine[]) {
  return expanded.value[key] ? lines : lines.slice(0, props.maxLines);
}
</script>

<template>
  <div class="review-diff">
    <div v-if="!items.length" class="review-diff__empty">没有逐项改动</div>
    <div v-for="row in rows" :key="row.item.key" class="review-diff__row">
      <div class="review-diff__label">
        {{ row.item.label }}
        <span v-if="row.stats" class="review-diff__stats">
          <span class="add">+{{ row.stats.added }}</span>
          <span class="del">-{{ row.stats.removed }}</span>
        </span>
      </div>
      <div v-if="row.kind === 'value'" class="review-diff__value">
        <span class="del-text">{{ formatValue(row.item.before) }}</span>
        <span class="arrow">→</span>
        <span class="add-text">{{ formatValue(row.item.after) }}</span>
      </div>
      <div v-else-if="row.kind === 'list' && row.list" class="review-diff__list">
        <ElTag v-for="v in row.list.removed" :key="`r-${v}`" type="danger" size="small" effect="plain">- {{ v }}</ElTag>
        <ElTag v-for="v in row.list.added" :key="`a-${v}`" type="success" size="small" effect="plain">+ {{ v }}</ElTag>
        <ElTag v-for="v in row.list.kept" :key="`k-${v}`" type="info" size="small" effect="plain">{{ v }}</ElTag>
        <span v-if="!row.list.added.length && !row.list.removed.length && !row.list.kept.length" class="muted">（空）</span>
      </div>
      <div v-else class="review-diff__text">
        <template v-for="(l, i) in visible(row.item.key, row.lines)" :key="i">
          <div v-if="l.type === 'skip'" class="line skip">… 省略 {{ l.count }} 行未变 …</div>
          <div v-else class="line" :class="l.type">
            <span class="sign">{{ l.type === 'add' ? '+' : l.type === 'del' ? '-' : ' ' }}</span>{{ l.text || ' ' }}
          </div>
        </template>
        <ElButton
          v-if="row.lines.length > maxLines"
          link
          type="primary"
          size="small"
          @click="expanded[row.item.key] = !expanded[row.item.key]"
        >
          {{ expanded[row.item.key] ? '收起' : `展开全部（${row.lines.length} 段）` }}
        </ElButton>
      </div>
    </div>
  </div>
</template>

<style scoped>
.review-diff__row {
  padding: 6px 0;
  border-bottom: 1px dashed var(--el-border-color-lighter);
}
.review-diff__label {
  font-size: 12px;
  font-weight: 600;
  margin-bottom: 4px;
}
.review-diff__stats {
  margin-left: 8px;
  font-weight: 400;
}
.review-diff__stats .add {
  color: var(--el-color-success);
  margin-right: 6px;
}
.review-diff__stats .del {
  color: var(--el-color-danger);
}
.review-diff__value {
  font-size: 13px;
}
.review-diff__value .arrow {
  margin: 0 6px;
  color: var(--el-text-color-secondary);
}
.del-text {
  color: var(--el-color-danger);
  text-decoration: line-through;
}
.add-text {
  color: var(--el-color-success);
}
.review-diff__list {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;
}
.review-diff__text {
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 12px;
  line-height: 1.5;
  max-height: 480px;
  overflow: auto;
  background: var(--el-fill-color-lighter);
  border-radius: 4px;
  padding: 4px 0;
}
.review-diff__text .line {
  white-space: pre-wrap;
  word-break: break-all;
  padding: 0 8px;
}
.review-diff__text .line.add {
  background: var(--el-color-success-light-9);
}
.review-diff__text .line.del {
  background: var(--el-color-danger-light-9);
}
.review-diff__text .line.skip {
  color: var(--el-text-color-secondary);
  text-align: center;
}
.review-diff__text .sign {
  display: inline-block;
  width: 14px;
  color: var(--el-text-color-secondary);
}
.review-diff__empty,
.muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
</style>
