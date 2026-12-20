<script setup lang="ts">
import type { AiCustomPagesView } from '@/service/api/ai-rules';
import CustomPageCards from '../custom-page-cards.vue';
import DockEmpty from './dock-empty.vue';

/** 标准表单、报表做不到的部分，单独交给页面 AI 做成的页面 */
defineOptions({ name: 'AiStudioDockPages' });

defineProps<{ sessionId: number; view: AiCustomPagesView | null; readonly?: boolean }>();
const emit = defineEmits<{ (e: 'changed'): void }>();
</script>

<template>
  <DockEmpty
    v-if="!view?.items.length"
    title="没有自定义页面"
    hint="表单、报表和看板就能满足时不需要它。遇到标准能力做不了的画面，AI 会在这里写一份页面需求书，发布系统时一起做出来。"
  />
  <CustomPageCards v-else :session-id="sessionId" :view="view" :readonly="readonly" @changed="emit('changed')" />
</template>
