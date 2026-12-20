<script setup lang="ts">
import { computed, inject } from 'vue';
import PlanView from './plan-view.vue';
import { assistantKey } from './use-assistant';
import { shortTime } from './use-studio';

/**
 * 「方案」：页面助手动手之前写的方案。有一份在等人定的时候，工作台会自己切到这一页。
 * 只显示最近的一份；更早的在对话里。
 */
defineOptions({ name: 'CustomPageStudioPlan' });

const assistant = inject(assistantKey)!;
const plan = computed(() => assistant.latestPlan.value);
</script>

<template>
  <div class="pgs-pane pgs-plan-tab">
    <div v-if="!plan" class="pgs-empty">
      <h3 class="pgs-empty__title">还没有方案</h3>
      <p class="pgs-empty__desc">
        <template v-if="assistant.enabled.value">
          页面助手动手之前，会先把打算怎么做写成一份方案放在这里：页面分几块、读哪些数据、谁看得到。你点了「照这个做」它才开始写。
        </template>
        <template v-else>
          方案是页面助手写的。{{ assistant.reason.value || '现在用不了页面助手' }}——页面可以直接在「代码」「清单」里手写。
        </template>
      </p>
    </div>

    <div v-else class="pgs-scroll">
      <div class="pgs-plan-tab__inner">
        <p class="atx-hint">页面助手 {{ shortTime(plan.at) }} 出的方案</p>
        <PlanView :plan="plan" />
        <p v-if="plan.status === 'accepted'" class="atx-hint">
          方案定了以后，实际读哪些数据以「清单」页为准；发布的时候还会再让你过一遍。
        </p>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.pgs-plan-tab__inner {
  display: flex;
  flex-direction: column;
  gap: 10px;
  max-width: 820px;
  margin: 0 auto;
}
</style>
