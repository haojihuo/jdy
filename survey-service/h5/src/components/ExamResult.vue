<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import type { ExamResult, ExamStatus } from '../types';

/** 交卷后的成绩页：分数环 + 及格判定 + 对错统计 +（reveal=answers 时）逐题解析 */
const props = defineProps<{ result: ExamResult; title: string; timedOut?: boolean }>();

const R = 54;
const CIRC = 2 * Math.PI * R;
const ratio = computed(() => (props.result.total > 0 ? Math.min(1, props.result.score / props.result.total) : 0));
const shown = ref(0);
const shownScore = ref(0);

onMounted(() => {
  const target = props.result.score;
  const start = performance.now();
  const dur = 900;
  const step = (t: number) => {
    const k = Math.min(1, (t - start) / dur);
    const e = 1 - Math.pow(1 - k, 3);
    shown.value = ratio.value * e;
    shownScore.value = Math.round(target * e * 10) / 10;
    if (k < 1) requestAnimationFrame(step);
  };
  requestAnimationFrame(step);
});

const fmt = (n: number) => (Number.isInteger(n) ? String(n) : n.toFixed(1));

const STATUS: Record<ExamStatus, { label: string; cls: string }> = {
  right: { label: '正确', cls: 'is-right' },
  partial: { label: '部分正确', cls: 'is-partial' },
  wrong: { label: '错误', cls: 'is-wrong' },
  blank: { label: '未作答', cls: 'is-blank' },
};

const stats = computed(() => [
  { key: 'right', label: '答对', n: props.result.counts?.right ?? 0 },
  { key: 'partial', label: '部分对', n: props.result.counts?.partial ?? 0 },
  { key: 'wrong', label: '答错', n: props.result.counts?.wrong ?? 0 },
  { key: 'blank', label: '未答', n: props.result.counts?.blank ?? 0 },
]);

const onlyWrong = ref(false);
const items = computed(() => (props.result.items ?? []).filter((i) => !onlyWrong.value || i.status !== 'right'));
</script>

<template>
  <div class="exr">
    <section class="exr__hero" :class="result.passed ? 'is-pass' : 'is-fail'">
      <p class="exr__title">{{ title }}</p>
      <div class="exr__ring">
        <svg viewBox="0 0 128 128" width="168" height="168">
          <circle cx="64" cy="64" :r="R" fill="none" stroke="rgb(255 255 255 / 22%)" stroke-width="10" />
          <circle
            cx="64"
            cy="64"
            :r="R"
            fill="none"
            stroke="#fff"
            stroke-width="10"
            stroke-linecap="round"
            :stroke-dasharray="CIRC"
            :stroke-dashoffset="CIRC * (1 - shown)"
            transform="rotate(-90 64 64)"
          />
        </svg>
        <div class="exr__score">
          <b>{{ fmt(shownScore) }}</b>
          <span>满分 {{ fmt(result.total) }}</span>
        </div>
      </div>
      <div class="exr__verdict">
        <svg v-if="result.passed" viewBox="0 0 24 24" width="18" height="18"><path d="M5 12.5l4.5 4.5L19 7.5" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" /></svg>
        <svg v-else viewBox="0 0 24 24" width="18" height="18"><path d="M7 7l10 10M17 7L7 17" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" /></svg>
        {{ result.passed ? '恭喜，考试通过' : '未达到及格线' }}
      </div>
      <p class="exr__sub">及格分 {{ fmt(result.pass_score) }}<template v-if="timedOut"> · 已超时自动交卷</template></p>
    </section>

    <section class="exr__stats">
      <div v-for="s in stats" :key="s.key" class="exr__stat" :class="`is-${s.key}`">
        <b>{{ s.n }}</b>
        <span>{{ s.label }}</span>
      </div>
    </section>

    <section v-if="result.items?.length" class="exr__review">
      <header class="exr__review-head">
        <h2>答题解析</h2>
        <label class="exr__toggle">
          <input v-model="onlyWrong" type="checkbox" />
          <span>只看错题</span>
        </label>
      </header>
      <article v-for="it in items" :key="it.id" class="exr__item" :class="STATUS[it.status].cls">
        <div class="exr__item-top">
          <span class="exr__tag">{{ STATUS[it.status].label }}</span>
          <span class="exr__pts">{{ fmt(it.score) }} / {{ fmt(it.max) }} 分</span>
        </div>
        <h3 class="exr__q"><span v-if="it.number">{{ it.number }}. </span>{{ it.title }}</h3>
        <dl class="exr__ans">
          <div>
            <dt>你的答案</dt>
            <dd :class="{ 'is-empty': !it.your }">{{ it.your || '未作答' }}</dd>
          </div>
          <div v-if="it.status !== 'right'">
            <dt>正确答案</dt>
            <dd class="is-correct">{{ it.correct }}</dd>
          </div>
        </dl>
        <p v-if="it.explanation" class="exr__exp"><b>解析</b>{{ it.explanation }}</p>
      </article>
      <p v-if="!items.length" class="exr__empty">全部答对，太棒了！</p>
    </section>
  </div>
</template>

<style scoped>
.exr {
  min-height: 100vh;
  min-height: 100dvh;
  padding-bottom: calc(28px + var(--safe-b));
}
.exr__hero {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: calc(30px + var(--safe-t)) 24px 56px;
  overflow: hidden;
  color: #fff;
  text-align: center;
  background: linear-gradient(165deg, color-mix(in srgb, var(--c) 85%, #fff) 0%, var(--c) 45%, color-mix(in srgb, var(--c) 55%, #000) 100%);
}
.exr__hero.is-fail {
  background: linear-gradient(165deg, #8a94a8 0%, #5b6478 55%, #3b4252 100%);
}
.exr__hero::before {
  content: '';
  position: absolute;
  inset: 0;
  background-image: radial-gradient(rgb(255 255 255 / 14%) 1px, transparent 1.3px);
  background-size: 20px 20px;
  mask-image: linear-gradient(180deg, #000, transparent 70%);
  -webkit-mask-image: linear-gradient(180deg, #000, transparent 70%);
}
.exr__title {
  position: relative;
  max-width: 100%;
  margin: 0 0 18px;
  overflow: hidden;
  font-size: 15px;
  opacity: 0.85;
  white-space: nowrap;
  text-overflow: ellipsis;
}
.exr__ring {
  position: relative;
  width: 168px;
  height: 168px;
}
.exr__score {
  position: absolute;
  inset: 0;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
}
.exr__score b {
  font-size: 46px;
  font-weight: 800;
  line-height: 1;
  font-variant-numeric: tabular-nums;
}
.exr__score span {
  margin-top: 6px;
  font-size: 13px;
  opacity: 0.8;
}
.exr__verdict {
  position: relative;
  display: inline-flex;
  align-items: center;
  gap: 6px;
  margin-top: 18px;
  padding: 7px 16px;
  border-radius: 999px;
  background: rgb(255 255 255 / 18%);
  font-size: 16px;
  font-weight: 700;
  animation: pop 0.45s ease 0.6s both;
}
.exr__sub {
  position: relative;
  margin: 10px 0 0;
  font-size: 13px;
  opacity: 0.8;
}
.exr__stats {
  position: relative;
  display: grid;
  grid-template-columns: repeat(4, 1fr);
  margin: -30px 16px 0;
  padding: 16px 0;
  border-radius: 18px;
  background: var(--card);
  box-shadow: 0 10px 30px rgb(20 30 60 / 10%);
}
.exr__stat {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 2px;
}
.exr__stat + .exr__stat {
  border-left: 1px solid var(--line-2);
}
.exr__stat b {
  font-size: 22px;
  font-weight: 800;
}
.exr__stat span {
  font-size: 12px;
  color: var(--text-3);
}
.exr__stat.is-right b {
  color: var(--success);
}
.exr__stat.is-partial b {
  color: #d97706;
}
.exr__stat.is-wrong b {
  color: var(--danger);
}
.exr__stat.is-blank b {
  color: var(--text-3);
}
.exr__review {
  margin: 22px 16px 0;
}
.exr__review-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 12px;
}
.exr__review-head h2 {
  margin: 0;
  font-size: 17px;
  font-weight: 700;
}
.exr__toggle {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  font-size: 13px;
  color: var(--text-2);
}
.exr__toggle input {
  width: 16px;
  height: 16px;
  accent-color: var(--c);
}
.exr__item {
  position: relative;
  margin-bottom: 12px;
  padding: 14px 16px 14px 18px;
  overflow: hidden;
  border-radius: var(--radius);
  background: var(--card);
  box-shadow: 0 2px 10px rgb(20 30 60 / 5%);
}
.exr__item::before {
  content: '';
  position: absolute;
  top: 0;
  bottom: 0;
  left: 0;
  width: 4px;
  background: var(--accent);
}
.exr__item.is-right {
  --accent: var(--success);
}
.exr__item.is-partial {
  --accent: #d97706;
}
.exr__item.is-wrong {
  --accent: var(--danger);
}
.exr__item.is-blank {
  --accent: #b6bcc9;
}
.exr__item-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
}
.exr__tag {
  padding: 1px 8px;
  border-radius: 6px;
  background: color-mix(in srgb, var(--accent) 12%, transparent);
  color: var(--accent);
  font-size: 12px;
  font-weight: 600;
  line-height: 20px;
}
.exr__pts {
  font-size: 13px;
  font-weight: 600;
  color: var(--text-2);
  font-variant-numeric: tabular-nums;
}
.exr__q {
  margin: 10px 0 8px;
  font-size: 15px;
  font-weight: 600;
  line-height: 1.55;
}
.exr__ans {
  margin: 0;
}
.exr__ans > div {
  display: flex;
  gap: 10px;
  padding: 4px 0;
  font-size: 14px;
  line-height: 1.6;
}
.exr__ans dt {
  flex-shrink: 0;
  width: 64px;
  color: var(--text-3);
}
.exr__ans dd {
  margin: 0;
  min-width: 0;
  word-break: break-word;
}
.exr__ans dd.is-empty {
  color: var(--text-3);
}
.exr__ans dd.is-correct {
  color: var(--success);
  font-weight: 600;
}
.exr__exp {
  margin: 8px 0 0;
  padding: 10px 12px;
  border-radius: var(--radius-sm);
  background: var(--c-soft);
  font-size: 13.5px;
  line-height: 1.65;
  color: var(--text-2);
}
.exr__exp b {
  margin-right: 6px;
  color: var(--c);
}
.exr__empty {
  padding: 24px 0;
  text-align: center;
  color: var(--text-3);
}
</style>
