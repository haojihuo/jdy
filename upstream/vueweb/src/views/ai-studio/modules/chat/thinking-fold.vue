<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElIcon } from 'element-plus';
import { ArrowRight } from '@element-plus/icons-vue';
import type { ThinkingSection } from './thread';

/**
 * 深度思考。想的时候展开，一个字一个字出；想完、开始回答了就自己收起，留一行「已深度思考（用时 x 秒）」。
 * 历史消息一进来就是收起的，点开看到的是全文，不重放。
 */
defineOptions({ name: 'AiStudioThinkingFold' });

const props = defineProps<{
  sections: ThinkingSection[];
  /** 这条消息正在进行 */
  live: boolean;
  /** 字还在往外放 */
  busy: boolean;
  /** 后面已经有回答了 */
  answered: boolean;
  seconds: number | null;
  /** F4：不是深度思考（目录阶段、没开深度思考）时标题只说「思考」 */
  deep?: boolean;
}>();
const emit = defineEmits<{ skip: [] }>();

/** 用户自己点过就听他的；没点过按进度来 */
const chosen = ref<boolean | null>(null);
const open = computed(() => chosen.value ?? (props.live && (props.busy || !props.answered)));
const several = computed(() => props.sections.length > 1 || Boolean(props.sections[0]?.label));
const title = computed(() => {
  const word = props.deep === false ? '思考' : '深度思考';
  if (props.live && (props.busy || props.seconds === null)) return `${word}中`;
  return props.seconds ? `已${word}（用时 ${props.seconds} 秒）` : `已${word}`;
});

function toggle() {
  // 边想边收起来，就是不想等了
  if (open.value && props.busy) emit('skip');
  chosen.value = !open.value;
}

/** 这条消息结束时收起；之后再点开是另一回事 */
watch(
  () => props.live,
  (now, before) => {
    if (before && !now && chosen.value) chosen.value = null;
  },
);
</script>

<template>
  <div class="thinking">
    <div class="thinking__bar">
      <button type="button" class="thinking__head" :aria-expanded="open" @click="toggle">
        <span v-if="live && busy" class="thinking__pulse" />
        <span>{{ title }}</span>
        <ElIcon :size="12" class="thinking__chevron" :class="{ 'is-open': open }"><ArrowRight /></ElIcon>
      </button>
      <button v-if="live && busy" type="button" class="thinking__skip" @click="emit('skip')">跳过</button>
    </div>

    <div v-if="open" class="thinking__body" :class="{ 'is-typing': live && busy }">
      <template v-for="section in sections" :key="section.key">
        <section v-if="section.text" class="thinking__section">
          <div v-if="several && section.label" class="thinking__who">{{ section.label }}</div>
          <p class="thinking__text">{{ section.text }}</p>
        </section>
      </template>
    </div>
  </div>
</template>

<style scoped lang="scss">
.thinking {
  color: var(--el-text-color-secondary);
}

/* 思考写得长时，标题和「跳过」留在眼前 */
.thinking__bar {
  position: sticky;
  top: 0;
  z-index: 2;
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 2px 0;
  background: var(--ai-chat-bg, var(--el-bg-color));
}

.thinking__head,
.thinking__skip {
  padding: 0;
  border: 0;
  background: none;
  color: inherit;
  font-size: 13px;
  line-height: 1.6;
  cursor: pointer;
}

.thinking__head {
  display: inline-flex;
  align-items: center;
  gap: 6px;

  &:hover {
    color: var(--el-text-color-primary);
  }
}

.thinking__skip {
  margin-left: auto;
  color: var(--el-color-primary);
}

.thinking__pulse {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: var(--el-color-primary);
  animation: thinking-pulse 1.4s ease-in-out infinite;
}

.thinking__chevron {
  transition: transform 0.15s;

  &.is-open {
    transform: rotate(90deg);
  }
}

.thinking__body {
  margin: 4px 0 2px;
  padding-left: 12px;
  border-left: 2px solid var(--el-border-color-lighter);
}

.thinking__section + .thinking__section {
  margin-top: 10px;
}

.thinking__who {
  margin-bottom: 2px;
  font-size: 12px;
  font-weight: 600;
  color: var(--el-text-color-regular);
}

.thinking__text {
  margin: 0;
  font-size: 13px;
  line-height: 1.75;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

@keyframes thinking-pulse {
  50% {
    opacity: 0.3;
  }
}

@media (prefers-reduced-motion: reduce) {
  .thinking__pulse {
    animation: none;
  }
}
</style>
