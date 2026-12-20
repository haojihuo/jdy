<script setup lang="ts">
import { computed, ref } from 'vue';
import type { BuildPlan } from './types';
import { duration, pointsText } from './words';

/** 搭建清单：几张表单、几条审批流、要多久、要多少点。点了「开始搭」才动手 */
defineOptions({ name: 'CubeAiPlanCard' });

const props = defineProps<{ plan: BuildPlan; busy: boolean }>();
const emit = defineEmits<{ start: [limit: number | null]; change: []; plans: []; studio: [] }>();

const SHOWN = 8;
const expanded = ref(false);
const shown = computed(() => (expanded.value ? props.plan.items : props.plan.items.slice(0, SHOWN)));
const points = computed(() => pointsText(props.plan.pointsMin, props.plan.pointsMax));
</script>

<template>
  <div class="cai-m">
    我打算这样搭，你看行不行：
    <div class="cai-box">
      <ul>
        <li v-for="item in shown" :key="item.key">
          <span>{{ item.name }}<template v-if="item.kind === 'flow_form'">（要审批）</template></span>
          <em>{{ item.detail }}</em>
        </li>
      </ul>
      <button v-if="plan.items.length > SHOWN" type="button" class="cai-link" :aria-expanded="expanded" @click="expanded = !expanded">
        {{ expanded ? '收起' : `一共 ${plan.items.length} 项，看全部` }}
      </button>
    </div>

    <p v-for="(note, i) in plan.notes" :key="i" class="cai-meta">{{ note }}</p>

    <template v-if="plan.tooMany">
      <p class="cai-tip is-warn">一共 {{ plan.forms }} 张表单，这里一次最多搭 {{ plan.limit }} 张。去 AI 工作台更合适：先看到全貌，再一次建好。</p>
      <div class="cai-acts">
        <button type="button" class="cai-btn is-sm is-ai" @click="emit('studio')">去工作台继续</button>
        <button type="button" class="cai-btn is-sm" @click="emit('change')">我想少搭几张</button>
      </div>
    </template>

    <template v-else>
      <p class="cai-meta">
        <template v-if="plan.seconds !== null">演示大约 {{ duration(plan.seconds).replace('约 ', '') }}，可以随时快进。</template>
        <template v-if="points">预计再用 {{ points }}，<template v-if="plan.remaining === null">你的套餐不限点数</template><template v-else>你还有 {{ plan.remaining.toLocaleString('zh-CN') }} 点</template>；</template>看演示、暂停、撤销都不花点数。
      </p>

      <template v-if="!plan.enough">
        <p class="cai-tip is-warn">
          点数不够搭完全部。<template v-if="plan.affordable > 0">可以先搭前 {{ plan.affordable }} 张，剩下的等有点数了接着搭。</template><template v-else>去套餐中心加点数，这份清单会留着。</template>
        </p>
        <div class="cai-acts">
          <button v-if="plan.affordable > 0" type="button" class="cai-btn is-sm is-ai" data-cube-ai-confirm :disabled="busy" @click="emit('start', plan.affordable)">
            {{ busy ? '正在准备' : `先搭前 ${plan.affordable} 张` }}
          </button>
          <button type="button" class="cai-btn is-sm" :class="{ 'is-ai': plan.affordable === 0 }" @click="emit('plans')">去套餐中心</button>
          <button type="button" class="cai-btn is-sm is-txt" :disabled="busy" @click="emit('change')">我想改一改</button>
        </div>
      </template>
      <div v-else class="cai-acts">
        <button type="button" class="cai-btn is-sm is-ai" data-cube-ai-confirm :disabled="busy" @click="emit('start', null)">
          {{ busy ? '正在准备' : '开始搭' }}
        </button>
        <button type="button" class="cai-btn is-sm" :disabled="busy" @click="emit('change')">我想改一改</button>
      </div>
    </template>
  </div>
</template>
