<script setup lang="ts">
import { computed } from 'vue';
import type { GuideCard } from '@/service/api/ai-guide-config';
import ConfigCard from './config-card.vue';
import { progressOf, stateLabel, stepViews } from './config-card';

/** 一次要改好几处时的步骤：上面一条总进度，下面一步一张卡，逐步同意 */
const props = defineProps<{ cards: GuideCard[]; busy: Set<number>; now: number }>();
const emit = defineEmits<{
  approve: [card: GuideCard];
  decline: [card: GuideCard];
  fill: [text: string];
  review: [];
  withdraw: [card: GuideCard];
}>();

const steps = computed(() => stepViews(props.cards, props.now));
const many = computed(() => steps.value.length > 1);
</script>

<template>
  <div class="steps">
    <div v-if="many" class="steps__bar">
      <strong aria-live="polite">{{ progressOf(steps) }}</strong>
      <span>一步一步来，每一步都要你同意才会执行</span>
      <ol>
        <li
          v-for="s in steps"
          :key="s.card.id"
          :class="[`is-${s.state}`, { 'is-current': s.current }]"
          :title="`第 ${s.card.step} 步：${stateLabel(s.card, s.state)}`"
        >
          <i />
        </li>
      </ol>
    </div>
    <ConfigCard
      v-for="s in steps"
      :key="s.card.id"
      :view="s"
      :many="many"
      :busy="busy.has(s.card.id)"
      :now="now"
      @approve="emit('approve', s.card)"
      @decline="emit('decline', s.card)"
      @fill="emit('fill', $event)"
      @review="emit('review')"
      @withdraw="emit('withdraw', s.card)"
    />
  </div>
</template>

<style scoped lang="scss">
.steps {
  display: flex;
  flex-direction: column;
  gap: 10px;
  margin-top: 14px;
}

.steps__bar {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 4px 10px;
  font-size: 13px;

  strong {
    font-size: 14px;
    font-weight: 600;
  }

  span {
    color: var(--el-text-color-secondary);
  }

  ol {
    display: flex;
    flex-basis: 100%;
    gap: 4px;
    margin: 2px 0 0;
    padding: 0;
    list-style: none;
  }

  li {
    flex: 1;
  }

  i {
    display: block;
    height: 4px;
    border-radius: 2px;
    background: var(--el-fill-color-dark);
  }

  .is-current i {
    background: var(--el-color-primary);
  }

  .is-done i {
    background: var(--el-color-success);
  }

  .is-reviewing i {
    background: var(--el-color-warning);
  }

  .is-failed i,
  .is-review_rejected i {
    background: var(--el-color-danger);
  }
}
</style>
