<script setup lang="ts">
import { computed } from 'vue';
import { ElButton } from 'element-plus';
import type { GuideVerdict } from '@/service/api/ai-guide';
import { PLAN_OPTIONS, labelsOf } from '../../sys-guide/modules/guide-view';

/** 需求分析的补充信息：需要的版本、按什么假设分析的、想再确认的问题 */
const props = defineProps<{ verdict: GuideVerdict; answerable: boolean }>();
const emit = defineEmits<{ fill: [text: string] }>();

const plan = computed(() => props.verdict.plan);
/** 按版本归并：基础版起才有的功能有哪些 */
const needs = computed(() => {
  const groups = new Map<string, string[]>();
  plan.value?.needs.forEach((n) =>
    groups.set(n.edition, [...(groups.get(n.edition) ?? []), n.title]),
  );
  return [...groups].map(([edition, titles]) => ({
    edition: labelsOf([edition], PLAN_OPTIONS),
    titles: titles.join('、'),
  }));
});

const reply = (q: string, option: string) => `${q.replace(/[？?：:\s]+$/, '')}：${option}`;
</script>

<template>
  <dl v-if="plan || verdict.assumptions?.length || verdict.questions?.length" class="plan">
    <template v-if="plan">
      <dt>建议版本</dt>
      <dd>
        <strong>{{ labelsOf([plan.edition], PLAN_OPTIONS) }}</strong>
        {{ plan.why }}
        <p v-for="n in needs" :key="n.edition">{{ n.edition }}起才有：{{ n.titles }}</p>
        <p>额度和价格以「费用中心」为准。</p>
      </dd>
    </template>
    <template v-if="verdict.assumptions?.length">
      <dt>分析前提</dt>
      <dd>
        <p v-for="a in verdict.assumptions" :key="a">{{ a }}</p>
      </dd>
    </template>
    <template v-if="verdict.questions?.length">
      <dt>想确认</dt>
      <dd>
        <div v-for="item in verdict.questions" :key="item.q" class="plan__ask">
          <div>{{ item.q }}</div>
          <div v-if="answerable && item.options.length" class="plan__options">
            <ElButton
              v-for="o in item.options"
              :key="o"
              size="small"
              round
              @click="emit('fill', reply(item.q, o))"
            >
              {{ o }}
            </ElButton>
          </div>
        </div>
      </dd>
    </template>
  </dl>
</template>

<style scoped lang="scss">
.plan {
  display: grid;
  grid-template-columns: 72px minmax(0, 1fr);
  gap: 10px 12px;
  margin: 12px 0 0;
  padding: 12px 14px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  font-size: 13px;
  line-height: 22px;

  dt {
    color: var(--el-text-color-secondary);
  }

  dd {
    min-width: 0;
    margin: 0;
    overflow-wrap: anywhere;
  }

  strong {
    margin-right: 6px;
    font-weight: 600;
  }

  p {
    margin: 0;
    color: var(--el-text-color-regular);
  }
}

.plan__ask + .plan__ask {
  margin-top: 8px;
}

.plan__options {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 4px;

  .el-button {
    max-width: 100%;
    margin: 0;
  }
}
</style>
