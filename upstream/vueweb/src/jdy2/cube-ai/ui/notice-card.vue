<script setup lang="ts">
import type { NoticeAction } from './types';

/** 说明现在是什么情况、可以怎么办。恢复、别人正在搭、没权限、已发布、断网、失败都用它 */
defineOptions({ name: 'CubeAiNotice' });

withDefaults(
  defineProps<{ title: string; text?: string; tone?: 'plain' | 'warn'; actions?: NoticeAction[]; busy?: string }>(),
  { text: '', tone: 'plain', actions: () => [], busy: '' },
);
const emit = defineEmits<{ act: [key: string] }>();
</script>

<template>
  <section class="cai-notice" :class="`is-${tone}`" :role="tone === 'warn' ? 'alert' : 'status'">
    <b>{{ title }}</b>
    <p v-if="text">{{ text }}</p>
    <slot />
    <div v-if="actions.length" class="cai-acts">
      <button
        v-for="a in actions"
        :key="a.key"
        type="button"
        class="cai-btn is-sm"
        :class="{ 'is-ai': a.main }"
        :disabled="Boolean(busy)"
        :data-cube-ai-confirm="a.confirm ? '' : undefined"
        @click="emit('act', a.key)"
      >
        {{ busy === a.key ? '请稍等' : a.label }}
      </button>
    </div>
  </section>
</template>
