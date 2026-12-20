<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElButton } from 'element-plus';
import { formatValue } from './review-utils';

/**
 * 属性值单元格：对象 / 数组按缩进 JSON 显示；太长的先截断，点「展开」再看全文。
 * 为什么要截断：选项列表、打印模板单元格这类属性动辄几百行，不截断一行就把整张表撑满了。
 */
defineOptions({ name: 'DelegationReviewValueCell' });

const props = defineProps<{ value: unknown; tone?: 'before' | 'after' }>();

const LIMIT_CHARS = 160;
const LIMIT_LINES = 6;

const text = computed(() => formatValue(props.value));
const empty = computed(() => props.value === undefined || props.value === null || props.value === '');
const long = computed(() => text.value.length > LIMIT_CHARS || text.value.split('\n').length > LIMIT_LINES);
const expanded = ref(false);

const shown = computed(() => {
  if (!long.value || expanded.value) return text.value;
  const lines = text.value.split('\n').slice(0, LIMIT_LINES).join('\n');
  return lines.length > LIMIT_CHARS ? `${lines.slice(0, LIMIT_CHARS)}…` : `${lines}\n…`;
});
</script>

<template>
  <div class="dr-val" :class="[tone ? `is-${tone}` : '', { 'is-empty': empty }]">
    <pre>{{ shown }}</pre>
    <ElButton v-if="long" link type="primary" size="small" @click="expanded = !expanded">
      {{ expanded ? '收起' : '展开' }}
    </ElButton>
  </div>
</template>

<style scoped lang="scss">
.dr-val {
  pre {
    margin: 0;
    padding: 4px 8px;
    border-radius: 6px;
    font-family: var(--el-font-family-mono, ui-monospace, SFMono-Regular, Menlo, monospace);
    font-size: 12px;
    line-height: 1.6;
    white-space: pre-wrap;
    word-break: break-all;
  }

  &.is-before pre {
    background: var(--el-color-danger-light-9);
  }

  &.is-after pre {
    background: var(--el-color-success-light-9);
  }

  &.is-empty pre {
    background: transparent;
    color: var(--el-text-color-placeholder);
  }
}
</style>
