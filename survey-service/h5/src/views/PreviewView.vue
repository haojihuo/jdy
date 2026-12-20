<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import SurveyRunner from '../components/SurveyRunner.vue';
import type { FillSurvey } from '../types';

/**
 * 编辑器实时预览 /s/preview：
 * 就绪后向父窗口发 {type:'survey-preview-ready'}，父窗口回 {type:'survey-preview', schema, settings}；
 * 这里把 schema 转成 forFill 结构渲染。没有父窗口（直接打开）时显示提示。
 */
const survey = ref<FillSurvey | null>(null);
const standalone = computed(() => window.parent === window);
const key = ref(0);

function onMessage(ev: MessageEvent) {
  const d = ev.data;
  if (!d || d.type !== 'survey-preview' || !d.schema) return;
  const s = d.schema;
  const examOn = Boolean(s.exam?.enabled);
  // 与服务端 forFill 一致：只有设了标准答案的题才计分
  const questions = (Array.isArray(s.questions) ? s.questions : []).map((q: any) =>
    examOn && q.exam && hasAnswer(q.exam.answer) ? { ...q, exam: { score: Number(q.exam.score) || 0 } } : { ...q, exam: undefined },
  );
  const next: FillSurvey = {
    code: 'preview',
    title: s.title || '未命名问卷',
    description: s.description || '',
    cover: s.cover || null,
    theme: {
      color: s.theme?.color || '#4f6bff',
      layout: s.theme?.layout === 'flat' ? 'flat' : 'card',
      showNumber: s.theme?.showNumber !== false,
      showProgress: s.theme?.showProgress !== false,
      onePerPage: Boolean(s.theme?.onePerPage),
    },
    ending: s.ending ?? { message: '感谢您的参与！', redirectUrl: null, redirectSeconds: 3 },
    version: 0,
    requires_login: d.settings?.access === 'login',
    question_count: questions.filter((q: any) => q.type !== 'section' && q.type !== 'pagebreak').length,
    questions,
    exam: examOn
      ? {
          enabled: true,
          timeLimit: Number(s.exam.timeLimit) || 0,
          passScore: Number(s.exam.passScore) || 0,
          reveal: s.exam.reveal || 'score',
          totalScore: Math.round(questions.reduce((n: number, q: any) => n + (q.exam?.score ?? 0), 0) * 10) / 10,
        }
      : null,
  };
  // 题目增删 / 结构变化时重建 runner，保证答案状态不串；仅文案变化则就地更新
  const sig = questions.map((q: any) => `${q.id}:${q.type}:${(q.options ?? []).length}:${(q.rows ?? []).length}`).join('|') + `|${next.theme.onePerPage}`;
  if (sig !== lastSig) {
    lastSig = sig;
    key.value += 1;
  }
  survey.value = next;
}
let lastSig = '';

function hasAnswer(a: unknown): boolean {
  if (a === null || a === undefined || a === '') return false;
  if (Array.isArray(a)) return a.length > 0;
  if (typeof a === 'object') return Object.values(a as Record<string, unknown>).some(hasAnswer);
  return true;
}

watch(
  () => survey.value?.theme.color,
  (c) => c && document.documentElement.style.setProperty('--c', c),
);

onMounted(() => {
  window.addEventListener('message', onMessage);
  if (!standalone.value) window.parent.postMessage({ type: 'survey-preview-ready' }, '*');
  document.title = '问卷预览';
});
onBeforeUnmount(() => window.removeEventListener('message', onMessage));
</script>

<template>
  <div v-if="standalone" class="state">
    <div class="state__icon state__icon--muted">👀</div>
    <h1 class="state__title">预览页</h1>
    <p class="state__desc">请在问卷编辑器中打开手机预览</p>
  </div>
  <div v-else-if="!survey" class="state">
    <div class="spinner" />
  </div>
  <SurveyRunner v-else :key="key" :survey="survey" :upload="null" :max-file-mb="10" preview @submit="() => {}" />
</template>
