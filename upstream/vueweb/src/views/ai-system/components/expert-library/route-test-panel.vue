<script setup lang="ts">
import { computed, ref } from 'vue';
import type { AiExpert, AiRouteResult } from '@/service/api/ai-expert';
import { routeTest } from '@/service/api/ai-expert';

defineOptions({ name: 'AiWorkflowRouteTestPanel' });

const props = defineProps<{ experts: AiExpert[] }>();

const SAMPLES = [
  '我是一家化工厂，要一套安全生产管理系统',
  '我是一家服装厂，主要对客户的需求进行备件的采买及缝合一套衣服',
  '帮我做个请假审批',
];

const requirement = ref('');
const running = ref(false);
const result = ref<AiRouteResult | null>(null);
const error = ref('');

/** 低于这个分就退回通用生成，和后端阈值保持一致 */
const CONFIDENCE_FLOOR = 0.6;

/** 停用的专家不参与路由，写清楚参赛名单，免得对着一个停用的专家调线索 */
const candidates = computed(() => props.experts.filter((e) => e.status === 'active'));

const matched = computed(() => result.value !== null && result.value.expert_code !== null);

const confidenceColor = computed(() => {
  const value = result.value?.confidence ?? 0;
  if (value >= 0.8) return '#16a34a';
  if (value >= CONFIDENCE_FLOOR) return '#d97706';
  return '#94a3b8';
});

async function run() {
  const text = requirement.value.trim();
  if (!text) return;

  running.value = true;
  error.value = '';
  result.value = null;

  try {
    result.value = await routeTest(text);
  } catch (err) {
    const detail = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
    error.value = detail || (err as Error).message || '试验失败';
  } finally {
    running.value = false;
  }
}
</script>

<template>
  <div class="route-test">
    <p class="route-test__intro">
      用户在工作台里说的第一句话会先过一遍意图路由：判断这属于哪类系统、该不该交给某位专家。
      这里可以拿一句需求空跑一次，看看路由线索配得准不准 —— 不会建会话，也不消耗生成预算。
    </p>

    <p class="route-test__candidates">
      参与判断的专家（{{ candidates.length }}）：
      <template v-if="candidates.length">{{ candidates.map((e) => e.name).join('、') }}</template>
      <template v-else>没有已启用的专家，任何需求都会退回通用生成。</template>
    </p>

    <ElInput
      v-model="requirement"
      type="textarea"
      :rows="3"
      maxlength="1000"
      show-word-limit
      placeholder="像真实客户那样，只说一句话"
      @keydown.ctrl.enter="run"
    />

    <div class="route-test__bar">
      <div class="route-test__samples">
        <span class="route-test__samples-label">试试：</span>
        <ElButton
          v-for="sample in SAMPLES"
          :key="sample"
          link
          type="primary"
          @click="requirement = sample"
        >
          {{ sample.length > 18 ? `${sample.slice(0, 18)}…` : sample }}
        </ElButton>
      </div>
      <ElButton type="primary" :loading="running" :disabled="!requirement.trim()" @click="run">
        开始试验
      </ElButton>
    </div>

    <ElAlert v-if="error" type="error" :closable="false" :title="error" class="route-test__error" />

    <div v-if="result" class="route-test__result">
      <div class="route-test__verdict">
        <template v-if="matched">
          <span class="route-test__label">交给</span>
          <span class="route-test__expert">{{ result.expert_name ?? result.expert_code }}</span>
        </template>
        <template v-else>
          <span class="route-test__label">没有匹配到专家</span>
          <span class="route-test__fallback">走通用生成</span>
        </template>
        <span class="route-test__confidence" :style="{ color: confidenceColor }">
          置信度 {{ (result.confidence * 100).toFixed(0) }}%
        </span>
      </div>

      <div v-if="matched && result.confidence < CONFIDENCE_FLOOR" class="route-test__warn">
        置信度低于 {{ CONFIDENCE_FLOOR * 100 }}%，实际生成时会退回通用流程。
        想让它稳定命中，就把这句话里的说法补进该专家的关键词或典型场景。
      </div>

      <dl class="route-test__detail">
        <div v-if="result.system_type">
          <dt>判定系统类型</dt>
          <dd>{{ result.system_type }}</dd>
        </div>
        <div>
          <dt>判断依据</dt>
          <dd>{{ result.reason }}</dd>
        </div>
      </dl>
    </div>
  </div>
</template>

<style scoped lang="scss">
.route-test__intro {
  margin: 0 0 8px;
  font-size: 13px;
  line-height: 1.7;
  color: #64748b;
}

.route-test__candidates {
  margin: 0 0 12px;
  font-size: 12px;
  line-height: 1.6;
  color: #94a3b8;
}

.route-test__bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  margin-top: 10px;
}

.route-test__samples {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 4px;
}

.route-test__samples-label {
  font-size: 12px;
  color: #94a3b8;
}

.route-test__error {
  margin-top: 14px;
}

.route-test__result {
  margin-top: 16px;
  padding: 14px 16px;
  border: 1px solid #e6eaf0;
  border-radius: 10px;
  background: #f8fafc;
}

.route-test__verdict {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 8px;
}

.route-test__label {
  font-size: 13px;
  color: #64748b;
}

.route-test__expert {
  font-size: 16px;
  font-weight: 600;
  color: #1f2937;
}

.route-test__fallback {
  font-size: 13px;
  color: #94a3b8;
}

.route-test__confidence {
  margin-left: auto;
  font-size: 13px;
  font-weight: 600;
}

.route-test__warn {
  margin-top: 10px;
  padding: 8px 10px;
  border-radius: 6px;
  background: #fffbeb;
  font-size: 12px;
  line-height: 1.6;
  color: #b45309;
}

.route-test__detail {
  margin: 12px 0 0;
}

.route-test__detail > div {
  display: flex;
  gap: 10px;
  padding: 4px 0;
}

.route-test__detail dt {
  flex-shrink: 0;
  width: 84px;
  font-size: 12px;
  color: #94a3b8;
}

.route-test__detail dd {
  margin: 0;
  font-size: 12px;
  line-height: 1.7;
  color: #475569;
}
</style>
