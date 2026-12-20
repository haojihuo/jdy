<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { ElIcon } from 'element-plus';
import { ArrowDown } from '@element-plus/icons-vue';

/**
 * 「深度思考」：AI 在给出结果之前的推理过程。
 *
 * 灰色、比正文小一号、可折叠。默认收着，只露一行「深度思考 · 思考中…」，想看再点开（F3：会话 63 里
 * 模型的草稿整段摊在客户面前，读起来像自言自语）；用户自己点开了，流的时候跟着滚到底。
 */
const props = withDefaults(
  defineProps<{
    /** 每组一段。专家模式规划目录时一模块一组，其余情况只有一组 */
    scopes: Array<{ scope: string; label: string; text: string }>;
    /** 还在流 */
    streaming?: boolean;
    /** 初始是否展开；不传时跟着 streaming 走 */
    defaultExpanded?: boolean;
  }>(),
  { streaming: false, defaultExpanded: undefined },
);

const expanded = ref(props.defaultExpanded ?? false);
const body = ref<HTMLElement | null>(null);

const visible = computed(() => props.scopes.filter((s) => s.text.trim() !== ''));
const chars = computed(() => visible.value.reduce((n, s) => n + s.text.length, 0));
const multi = computed(() => visible.value.length > 1);

/** 流完自动收起；又开始流（下一轮）不自动展开 */
watch(
  () => props.streaming,
  (now, before) => {
    if (!now && before) expanded.value = false;
  },
);

/** 流的时候跟着滚到底，用户不用自己拖 */
watch(
  () => chars.value,
  async () => {
    if (!props.streaming || !expanded.value) return;
    await nextTick();
    const el = body.value;
    if (el) el.scrollTop = el.scrollHeight;
  },
);
</script>

<template>
  <div v-if="visible.length || streaming" class="ai-thinking" :class="{ 'is-open': expanded }">
    <button type="button" class="ai-thinking__head" @click="expanded = !expanded">
      <span class="ai-thinking__dot" :class="{ 'is-live': streaming }" />
      <span class="ai-thinking__title">深度思考</span>
      <span class="ai-thinking__meta">
        <template v-if="streaming">思考中…</template>
        <template v-else-if="chars">{{ chars }} 字</template>
      </span>
      <ElIcon class="ai-thinking__chevron" :size="12"><ArrowDown /></ElIcon>
    </button>

    <div v-show="expanded" ref="body" class="ai-thinking__body">
      <template v-if="multi">
        <section v-for="scope in visible" :key="scope.scope" class="ai-thinking__scope">
          <div class="ai-thinking__scope-label">{{ scope.label || scope.scope }}</div>
          <p class="ai-thinking__text">{{ scope.text }}</p>
        </section>
      </template>
      <p v-else-if="visible.length" class="ai-thinking__text">{{ visible[0].text }}</p>
      <p v-else class="ai-thinking__text ai-thinking__text--empty">…</p>
    </div>
  </div>
</template>

<style scoped lang="scss">
.ai-thinking {
  border-left: 2px solid var(--el-border-color);
  padding-left: 10px;
  color: var(--el-text-color-secondary);
}

.ai-thinking__head {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 0;
  border: 0;
  background: none;
  color: inherit;
  font-size: 12px;
  cursor: pointer;
  user-select: none;

  &:hover {
    color: var(--el-text-color-regular);
  }
}

.ai-thinking__dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: var(--el-border-color-dark);

  &.is-live {
    background: var(--el-color-primary);
    animation: ai-thinking-pulse 1.2s ease-in-out infinite;
  }
}

.ai-thinking__title {
  font-weight: 500;
}

.ai-thinking__meta {
  color: var(--el-text-color-placeholder);
}

.ai-thinking__chevron {
  transition: transform 0.2s;

  .is-open & {
    transform: rotate(180deg);
  }
}

.ai-thinking__body {
  max-height: 260px;
  margin-top: 6px;
  overflow-y: auto;
}

.ai-thinking__scope + .ai-thinking__scope {
  margin-top: 8px;
}

.ai-thinking__scope-label {
  margin-bottom: 2px;
  font-size: 11px;
  font-weight: 500;
  color: var(--el-text-color-placeholder);
}

.ai-thinking__text {
  margin: 0;
  font-size: 12px;
  line-height: 1.7;
  white-space: pre-wrap;
  word-break: break-word;
}

.ai-thinking__text--empty {
  color: var(--el-text-color-placeholder);
}

@keyframes ai-thinking-pulse {
  0%,
  100% {
    opacity: 1;
    transform: scale(1);
  }

  50% {
    opacity: 0.4;
    transform: scale(0.7);
  }
}
</style>
