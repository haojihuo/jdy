<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import type { GuideRef } from '@/service/api/ai-guide';
import { BLUR_REVEAL_DURATION_MS, createBlurRevealer } from '@/views/ai-insight/utils/blur-reveal';
import { renderGuideMarkdown } from './guide-markdown';

/** 回答正文：边收边逐字浮现；正文里的数字角标点了看对应资料 */
const props = defineProps<{ answer: string; refs: GuideRef[]; streaming: boolean }>();
const emit = defineEmits<{ cite: [no: number]; settled: [] }>();

const revealer = createBlurRevealer();
const animating = ref(props.streaming);
let timer: ReturnType<typeof setTimeout> | null = null;

function settleLater() {
  if (revealer.settled()) {
    animating.value = false;
    emit('settled');
  } else {
    timer = setTimeout(settleLater, BLUR_REVEAL_DURATION_MS);
  }
}

watch(
  () => props.streaming,
  (streaming) => {
    if (!streaming && animating.value) settleLater();
  },
  { flush: 'post' },
);
// 断线后一次补全的回答没有收流过程，直接算播完
onMounted(() => {
  if (!animating.value) emit('settled');
});
onBeforeUnmount(() => {
  if (timer) clearTimeout(timer);
});

const html = computed(() => {
  const ids = props.refs.map((r) => r.id);
  const clean = renderGuideMarkdown(props.answer, ids, props.streaming);
  return animating.value ? revealer.decorate(clean) : clean;
});

function onClick(e: MouseEvent) {
  const no = (e.target as HTMLElement | null)?.closest<HTMLElement>('.guide-cite')?.dataset.cite;
  if (no) emit('cite', Number(no));
}
</script>

<template>
  <!-- eslint-disable-next-line vue/no-v-html -- renderGuideMarkdown 已转义并过 DOMPurify 白名单 -->
  <div class="guide-md" @click="onClick" v-html="html" />
</template>

<style lang="scss">
/* 非 scoped：v-html 的内容拿不到 scoped 标记 */
.guide-md {
  line-height: 1.8;
  overflow-wrap: anywhere;

  > :first-child {
    margin-top: 0;
  }

  > :last-child {
    margin-bottom: 0;
  }

  p,
  ul,
  ol {
    margin: 0 0 10px;
  }

  h4,
  h5 {
    margin: 16px 0 6px;
    font-size: 14px;
    font-weight: 600;
  }

  ul,
  ol {
    padding-left: 22px;
  }

  ul {
    list-style: disc;
  }

  ol {
    list-style: decimal;
  }

  li {
    margin: 4px 0;
  }

  code {
    padding: 1px 5px;
    border-radius: 4px;
    background: var(--el-fill-color);
    font-size: 12.5px;
  }

  pre {
    padding: 10px 12px;
    border-radius: 6px;
    overflow-x: auto;
    background: var(--el-fill-color-light);

    code {
      padding: 0;
      background: none;
    }
  }

  blockquote {
    margin: 8px 0;
    padding: 4px 12px;
    background: var(--el-fill-color-light);
    color: var(--el-text-color-regular);
  }

  hr {
    margin: 12px 0;
    border: 0;
    border-top: 1px solid var(--el-border-color-lighter);
  }

  .guide-table {
    margin: 8px 0 12px;
    overflow-x: auto;
  }

  table {
    width: 100%;
    border-collapse: collapse;
    font-size: 13px;
  }

  th,
  td {
    padding: 7px 10px;
    border: 1px solid var(--el-border-color-lighter);
    text-align: left;
    vertical-align: top;
  }

  th {
    background: var(--el-fill-color-light);
    font-weight: 600;
  }

  .guide-cite {
    margin: 0 1px;
    padding: 0 4px;
    border-radius: 4px;
    background: var(--el-fill-color);
    color: var(--el-color-primary);
    font-size: 11px;
    cursor: pointer;
  }

  .ai-ch {
    animation: guide-ch-reveal 600ms cubic-bezier(0.22, 1, 0.36, 1) both;
  }
}

@keyframes guide-ch-reveal {
  from {
    opacity: 0;
    filter: blur(5px);
  }
}

@media (prefers-reduced-motion: reduce) {
  .guide-md .ai-ch {
    animation: none;
  }
}
</style>
