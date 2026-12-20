<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElIcon } from 'element-plus';
import { ArrowDown } from '@element-plus/icons-vue';
import type { AiInsightSource } from '@/service/api/ai-insight';
import { sourceParts, toolLabel } from '../utils/source';

/**
 * 口径卡：回答结尾那行「> 口径：…」不再当普通引用，而是一张可展开的小卡。
 * 收起时一句话（模型写的口径，或者按服务端口径合成的一句）；展开后按步骤列出：
 * 表 / 时间 / 范围 / 筛选 / 是否含草稿 / 分组。下面给几颗「换口径」chip，点了直接重新问。
 */
const props = defineProps<{
  /** 模型写在结尾的口径原文（可能没有） */
  caliber: string | null;
  /** 服务端每一步的口径，键是步骤号 */
  sources?: Record<string, AiInsightSource> | null;
  scopeLabel?: string | null;
  /** 允许点 chip 发起新提问 */
  canAsk?: boolean;
  question: string;
}>();
const emit = defineEmits<{ ask: [question: string] }>();

const open = ref(false);

const DATA_TOOLS = new Set(['aggregate', 'query_rows', 'compare_periods']);

const steps = computed(() =>
  Object.entries(props.sources ?? {})
    .map(([k, src]) => ({ step: Number(k), src }))
    .filter((s) => Number.isFinite(s.step) && DATA_TOOLS.has(s.src.tool))
    .sort((a, b) => a.step - b.step),
);

const summary = computed(() => {
  if (props.caliber) return props.caliber;
  const first = steps.value[0]?.src;
  const parts = sourceParts(first);
  if (props.scopeLabel && !parts.some((p) => p.startsWith('范围'))) parts.push(props.scopeLabel);
  return parts.join(' · ');
});

/** 「换口径」：按第一步数据口径给几个最常见的改法 */
const chips = computed(() => {
  const first = steps.value[0]?.src;
  if (!first) return [];
  const out: string[] = [];
  if (first.drafts_included) out.push('不含草稿再算一次');
  if (first.filters?.length) out.push('去掉筛选条件再算一次');
  // 台账类「全部时间」没有时间口径可换；两期对比的时间也不在这儿换
  if (first.time && !/vs|全部时间/.test(first.time)) {
    out.push('同样的问题，改成看上个月');
    out.push('同样的问题，改成看最近 7 天');
  }
  return out.slice(0, 3);
});

function ask(chip: string) {
  // 把原问题带上，模型才知道「同样的问题」是哪个
  emit('ask', `${chip}：${props.question}`);
}
</script>

<template>
  <div v-if="summary || steps.length" class="ai-caliber" :class="{ 'is-open': open }">
    <button type="button" class="ai-caliber__head" @click="open = !open">
      <span class="ai-caliber__tag">口径</span>
      <span class="ai-caliber__summary">{{ summary }}</span>
      <ElIcon v-if="steps.length" class="ai-caliber__chevron" :size="12"><ArrowDown /></ElIcon>
    </button>

    <div v-show="open && steps.length" class="ai-caliber__body">
      <ol class="ai-caliber__list">
        <li v-for="s in steps" :key="s.step" class="ai-caliber__item">
          <span class="ai-caliber__step">第 {{ s.step }} 步</span>
          <span class="ai-caliber__tool">{{ toolLabel(s.src.tool) }}</span>
          <span v-for="(p, i) in sourceParts(s.src)" :key="i" class="ai-caliber__part">{{ p }}</span>
        </li>
      </ol>
      <div v-if="scopeLabel" class="ai-caliber__scope">数据范围按你的权限：{{ scopeLabel }}</div>
      <div v-if="canAsk && chips.length" class="ai-caliber__chips">
        <span class="ai-caliber__chips-label">换个口径</span>
        <button v-for="c in chips" :key="c" type="button" class="ai-caliber__chip" @click="ask(c)">
          {{ c }}
        </button>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.ai-caliber {
  margin-top: 10px;
  padding: 6px 10px;
  border-left: 3px solid var(--el-color-primary-light-5);
  border-radius: 0 8px 8px 0;
  background: var(--el-fill-color-lighter);
  font-size: 12.5px;
  color: var(--el-text-color-secondary);
}

.ai-caliber__head {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  width: 100%;
  padding: 0;
  border: 0;
  background: none;
  color: inherit;
  text-align: left;
  cursor: pointer;
  line-height: 1.6;

  &:hover .ai-caliber__summary {
    color: var(--el-text-color-regular);
  }
}

.ai-caliber__tag {
  flex-shrink: 0;
  padding: 0 6px;
  border-radius: 4px;
  background: var(--el-color-primary-light-9);
  color: var(--el-color-primary);
  font-weight: 500;
  font-size: 11.5px;
  line-height: 20px;
}

.ai-caliber__summary {
  flex: 1;
  min-width: 0;
}

.ai-caliber__chevron {
  flex-shrink: 0;
  margin-top: 4px;
  transition: transform 0.2s;

  .is-open & {
    transform: rotate(180deg);
  }
}

.ai-caliber__body {
  margin-top: 6px;
  padding-top: 6px;
  border-top: 1px dashed var(--el-border-color-lighter);
}

.ai-caliber__list {
  margin: 0;
  padding: 0;
  list-style: none;
}

.ai-caliber__item {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 8px;
  padding: 2px 0;
  color: var(--el-text-color-placeholder);
}

.ai-caliber__step {
  color: var(--el-text-color-secondary);
  font-variant-numeric: tabular-nums;
}

.ai-caliber__tool {
  color: var(--el-text-color-regular);
}

.ai-caliber__scope {
  margin-top: 4px;
  color: var(--el-text-color-placeholder);
}

.ai-caliber__chips {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  margin-top: 8px;
}

.ai-caliber__chips-label {
  color: var(--el-text-color-placeholder);
}

.ai-caliber__chip {
  padding: 2px 10px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 999px;
  background: #fff;
  color: var(--el-text-color-regular);
  font-size: 12px;
  cursor: pointer;
  transition:
    border-color 0.15s,
    color 0.15s;

  &:hover {
    border-color: var(--el-color-primary-light-5);
    color: var(--el-color-primary);
  }
}
</style>
