<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElIcon } from 'element-plus';
import { ArrowRight, Check, Close, Loading } from '@element-plus/icons-vue';
import type { AiStudioStatusLine } from '@/service/api/ai-studio';
import { plainText } from '../../composables/plain-words';
import { useTechDetails } from '../../composables/use-tech-details';
import { type StudioAgent, agentsSummary, expertTitle, processText, uniqueExperts } from './thread';

/**
 * 过程，只占一行。在干活时说此刻在干什么、哪几位专家在忙；干完收成一句，点开能看每一步。
 */
defineOptions({ name: 'AiStudioProcessLine' });

const props = defineProps<{
  live: boolean;
  lines: AiStudioStatusLine[];
  agents: StudioAgent[];
  /** 还没有任何动静时说什么 */
  fallback: string;
  /** 有进度条在说做到哪了，这里只报哪几位专家在忙 */
  agentsOnly?: boolean;
}>();

const emit = defineEmits<{ experts: [] }>();

const open = ref(false);
/** 进度提示说业务话（「正在设计每张单据要填的内容」）；打开「看技术细节」时照原话 */
const { on: tech } = useTechDetails();
const say = (text: string) => (tech.value ? text : plainText(text));

const working = computed(() => {
  if (!props.live) return [];
  const now = props.agents.filter((a) => a.state === 'working');
  // 同一位专家同时做几张表单：并成一行
  return uniqueExperts(now).map((expert) => ({
    ...expert,
    scopes: now
      .filter((a) => a.name === expert.name && a.scope)
      .map((a) => a.scope)
      .slice(0, 3),
  }));
});

const failed = computed(() => props.lines.some((l) => l.state === 'failed'));
const running = computed(() => props.live && !failed.value);
const summary = computed(() => {
  const text = say(processText(props.lines));
  if (props.live) return text || props.fallback;
  return [text.replace(/[…。.]+$/, ''), agentsSummary(props.agents)].filter(Boolean).join('，');
});
const steps = computed(() => (props.live ? props.lines.slice(0, -1) : props.lines));
const experts = computed(() => (props.live ? [] : uniqueExperts(props.agents)));
const expandable = computed(() => steps.value.length + experts.value.length > (props.live ? 0 : 1));
</script>

<template>
  <div class="process" :class="{ 'is-failed': failed }">
    <ul v-if="working.length" class="process__agents">
      <li v-for="agent in working" :key="agent.name" class="process__agent">
        <span class="process__pulse" />
        <span class="process__agent-text">
          <b>{{ expertTitle(agent.name) }}</b>正在工作<template v-if="agent.scopes.length">：{{ agent.scopes.join('、') }}</template>
        </span>
        <span class="process__role" :class="`is-${agent.role}`">{{ agent.role === 'lead' ? '主专家' : '子专家' }}</span>
      </li>
    </ul>

    <component
      v-if="!agentsOnly"
      :is="expandable ? 'button' : 'div'"
      :type="expandable ? 'button' : undefined"
      :aria-expanded="expandable ? open : undefined"
      class="process__head"
      @click="expandable && (open = !open)"
    >
      <ElIcon v-if="running" :size="14" class="process__icon is-spin"><Loading /></ElIcon>
      <ElIcon v-else :size="14" class="process__icon"><Close v-if="failed" /><Check v-else /></ElIcon>
      <span class="process__text" aria-live="polite">{{ summary }}</span>
      <ElIcon v-if="expandable" :size="12" class="process__more" :class="{ 'is-open': open }"><ArrowRight /></ElIcon>
    </component>

    <div v-if="open && expandable && !agentsOnly" class="process__detail">
      <div v-for="line in steps" :key="line.key">{{ say(line.text) }}</div>
      <div v-for="expert in experts" :key="expert.name">
        {{ expert.role === 'lead' ? '主专家' : '子专家' }}：{{ expert.name }}
      </div>
      <button v-if="experts.length" type="button" class="process__link" @click="emit('experts')">看专家分工</button>
    </div>
  </div>
</template>

<style scoped lang="scss">
.process {
  font-size: 13px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
}

.process__agents {
  margin: 0 0 4px;
  padding: 0;
  list-style: none;
}

.process__agent {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  padding: 2px 0;
  color: var(--el-text-color-regular);

  b {
    margin-right: 2px;
    font-weight: 600;
    color: var(--el-text-color-primary);
  }
}

.process__agent-text {
  min-width: 0;
  overflow-wrap: anywhere;
}

.process__role {
  flex-shrink: 0;
  font-size: 12px;
  line-height: 21px;
  color: var(--el-text-color-secondary);

  &.is-lead {
    color: var(--el-color-primary);
  }
}

.process__pulse {
  width: 7px;
  height: 7px;
  flex-shrink: 0;
  margin: 7px 3px 0 4px;
  border-radius: 50%;
  background: var(--el-color-success);
  animation: process-pulse 1.4s ease-in-out infinite;
}

.process__head {
  display: flex;
  max-width: 100%;
  align-items: flex-start;
  gap: 6px;
  padding: 0;
  border: 0;
  background: none;
  color: inherit;
  font: inherit;
  text-align: left;
}

button.process__head {
  cursor: pointer;

  &:hover {
    color: var(--el-text-color-primary);
  }
}

.process__icon {
  flex-shrink: 0;
  margin-top: 3px;

  &.is-spin {
    color: var(--el-color-primary);
    animation: process-spin 1s linear infinite;
  }

  .process.is-failed & {
    color: var(--el-color-danger);
  }
}

.process__text {
  min-width: 0;
  overflow-wrap: anywhere;
}

.process__more {
  flex-shrink: 0;
  margin-top: 4px;
  transition: transform 0.15s;

  &.is-open {
    transform: rotate(90deg);
  }
}

.process__detail {
  margin-top: 2px;
  padding-left: 20px;
  font-size: 12px;
  line-height: 1.8;
}

.process__link {
  padding: 0;
  border: 0;
  background: none;
  color: var(--el-color-primary);
  font: inherit;
  cursor: pointer;
}

@keyframes process-spin {
  to {
    transform: rotate(360deg);
  }
}

@keyframes process-pulse {
  50% {
    opacity: 0.3;
  }
}

@media (prefers-reduced-motion: reduce) {
  .process__pulse {
    animation: none;
  }

  .process__icon.is-spin {
    animation-duration: 3s;
  }
}
</style>
