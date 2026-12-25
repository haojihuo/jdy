<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElButton } from 'element-plus';
import type { AiStudioPublishAction, AiStudioPublishFacts } from '@/service/api/ai-studio';

/**
 * 发布回答下面的按钮。
 *
 * 只画会话上最新的 publish_facts.actions：消息是几分钟前的，按钮永远是现在能点的那个。
 * 真正开始发布的只有这里和顶栏的点击，AI 说的话不会触发。
 */
defineOptions({ name: 'AiStudioPublishCard' });

const props = defineProps<{ facts: AiStudioPublishFacts; busy: boolean }>();
const emit = defineEmits<{ act: [key: AiStudioPublishAction['key']] }>();

/** 点了就锁住，等忙碌态起落或状态变了再放开：连点两下只发一次 */
const locked = ref(false);
const waiting = computed(() => ['publishing', 'syncing', 'building'].includes(props.facts.state));

watch(
  () => [props.facts, props.busy],
  () => {
    locked.value = false;
  },
);

function onClick(key: AiStudioPublishAction['key']) {
  if (locked.value || props.busy) return;
  locked.value = true;
  // 弹了确认框又取消时没有任何状态变化，过一会儿自己放开
  window.setTimeout(() => {
    locked.value = false;
  }, 1500);
  emit('act', key);
}
</script>

<template>
  <div v-if="facts.actions.length || waiting" class="publish-card">
    <ElButton
      v-for="(action, i) in facts.actions"
      :key="action.key"
      size="small"
      :type="i === 0 ? 'primary' : undefined"
      :disabled="busy || locked"
      @click="onClick(action.key)"
    >
      {{ action.label }}
    </ElButton>
    <span v-if="!facts.actions.length" class="publish-card__wait">做完后这里会出现可以点的按钮</span>
  </div>
</template>

<style scoped lang="scss">
.publish-card {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-top: 8px;

  :deep(.el-button + .el-button) {
    margin-left: 0;
  }
}

.publish-card__wait {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>
