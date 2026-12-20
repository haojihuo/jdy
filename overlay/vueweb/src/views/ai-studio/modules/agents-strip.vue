<script setup lang="ts">
import { computed } from 'vue';

/**
 * 「谁在干活」那一条：安全生产专家 正在做 隐患排查。
 * 只显示正在工作的；都做完了就不占地方。
 */
defineOptions({ name: 'AiStudioAgentsStrip' });

interface Agent {
  expert_id: number | null;
  name: string;
  role: 'lead' | 'member';
  scope?: string | null;
  state: 'working' | 'done';
}

const props = defineProps<{ agents: Agent[] }>();

/** 同一位专家同时做好几块：合成一个，不重复摆头像 */
const working = computed(() => {
  const map = new Map<string, { key: string; name: string; lead: boolean; scopes: string[] }>();
  props.agents
    .filter((a) => a.state === 'working')
    .forEach((a) => {
      const key = String(a.expert_id ?? a.name);
      const item = map.get(key) ?? { key, name: a.name, lead: false, scopes: [] };
      item.lead = item.lead || a.role === 'lead';
      if (a.scope && !item.scopes.includes(a.scope)) item.scopes.push(a.scope);
      map.set(key, item);
    });
  return [...map.values()].sort((a, b) => Number(b.lead) - Number(a.lead));
});

function doing(scopes: string[]) {
  if (!scopes.length) return '正在工作';
  return scopes.length > 2 ? `正在做${scopes.slice(0, 2).join('、')}等 ${scopes.length} 项` : `正在做${scopes.join('、')}`;
}
</script>

<template>
  <div v-if="working.length" class="agents-strip" role="status">
    <span
      v-for="a in working"
      :key="a.key"
      class="agents-strip__item"
      :title="`${a.lead ? '主专家' : '子专家'} ${a.name}，${doing(a.scopes)}`"
    >
      <i class="agents-strip__dot" />
      <b class="agents-strip__name">{{ a.name }}</b>
      <span class="agents-strip__doing">{{ doing(a.scopes) }}</span>
    </span>
  </div>
</template>

<style scoped lang="scss">
.agents-strip {
  display: flex;
  flex-shrink: 0;
  flex-wrap: wrap;
  gap: 4px 18px;
  max-height: 60px;
  padding: 7px 14px;
  overflow: hidden;
  font-size: 12px;
  border-bottom: 1px solid var(--ai-line, var(--el-border-color-lighter));
  background: var(--el-bg-color);
}

.agents-strip__item {
  display: inline-flex;
  max-width: 100%;
  align-items: center;
  gap: 6px;
  line-height: 20px;
}

.agents-strip__dot {
  width: 7px;
  height: 7px;
  flex-shrink: 0;
  border-radius: 50%;
  background: var(--el-color-success);
  animation: agents-breathe 1.4s ease-in-out infinite;
}

.agents-strip__name {
  flex-shrink: 0;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.agents-strip__doing {
  overflow: hidden;
  color: var(--el-text-color-secondary);
  white-space: nowrap;
  text-overflow: ellipsis;
}

@keyframes agents-breathe {
  50% {
    opacity: 0.35;
  }
}

@media (prefers-reduced-motion: reduce) {
  .agents-strip__dot {
    animation: none;
  }
}
</style>
