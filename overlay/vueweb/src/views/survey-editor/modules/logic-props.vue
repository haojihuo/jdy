<script setup lang="ts">
import { computed } from 'vue';
import { ElAlert, ElButton, ElDivider, ElForm, ElFormItem, ElOption, ElSelect, ElSwitch } from 'element-plus';
import type { SurveyQuestion, SurveySchema } from '@/service/api/survey';
import { questionNumbers, typeMeta } from '@/views/survey/shared/question-types';

/**
 * 右栏「逻辑设置」：
 * - 显示逻辑：当「前面某选择题」选中「某些选项」时才显示本题；
 * - 跳题逻辑（单选 / 下拉）：选中某选项 → 跳到后面某题或直接结束。
 * 与后端 SchemaNormalizer / h5 logic.ts 约束一致：来源在前、目标在后。
 */
const props = defineProps<{ q: SurveyQuestion; schema: SurveySchema }>();

const meta = computed(() => typeMeta(props.q.type));
const numbers = computed(() => questionNumbers(props.schema.questions));
const index = computed(() => props.schema.questions.findIndex((x) => x.id === props.q.id));

function label(q: SurveyQuestion) {
  const n = numbers.value.get(q.id);
  const t = q.title || typeMeta(q.type).label;
  return `${n ? `${n}. ` : ''}${t.length > 28 ? `${t.slice(0, 28)}…` : t}`;
}

/** 可作为显示条件来源的题：在本题之前的选择题 */
const sources = computed(() =>
  props.schema.questions.filter((x, i) => i < index.value && typeMeta(x.type).logicSource && (x.options?.length ?? 0) > 0),
);
const sourceQuestion = computed(() => sources.value.find((x) => x.id === props.q.logic.show?.qid) ?? null);

const showEnabled = computed({
  get: () => Boolean(props.q.logic.show),
  set: (v: boolean) => {
    if (v) {
      const first = sources.value[0];
      props.q.logic.show = first ? { qid: first.id, values: [] } : null;
    } else {
      props.q.logic.show = null;
    }
  },
});

function onSourceChange(qid: string) {
  props.q.logic.show = { qid, values: [] };
}

/** 跳题目标：本题之后的任意题（含段落），或结束 */
const targets = computed(() => props.schema.questions.filter((x, i) => i > index.value && x.type !== 'pagebreak'));

function jumpOf(optionId: string): string {
  return props.q.logic.jumps.find((j) => j.optionId === optionId)?.to ?? '';
}
function setJump(optionId: string, to: string) {
  props.q.logic.jumps = props.q.logic.jumps.filter((j) => j.optionId !== optionId);
  if (to) props.q.logic.jumps.push({ optionId, to });
}
</script>

<template>
  <ElForm label-position="top" size="small" class="lp" @submit.prevent>
    <template v-if="q.type === 'pagebreak'">
      <ElAlert type="info" :closable="false" show-icon title="分页符不参与逻辑" />
    </template>
    <template v-else>
      <!-- 显示逻辑 -->
      <ElDivider content-position="left">显示条件</ElDivider>
      <ElSwitch v-model="showEnabled" :disabled="!sources.length" active-text="仅在满足条件时显示本题" />
      <p v-if="!sources.length" class="lp__tip">本题前面没有选择题，无法设置显示条件。</p>
      <template v-else-if="q.logic.show">
        <ElFormItem label="当这道题" class="mt-10px">
          <ElSelect :model-value="q.logic.show.qid" @update:model-value="onSourceChange">
            <ElOption v-for="s in sources" :key="s.id" :value="s.id" :label="label(s)" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="选中了以下任一选项">
          <ElSelect v-model="q.logic.show.values" multiple collapse-tags collapse-tags-tooltip placeholder="选择选项">
            <ElOption v-for="o in sourceQuestion?.options ?? []" :key="o.id" :value="o.id" :label="o.label" />
          </ElSelect>
        </ElFormItem>
        <p v-if="!q.logic.show.values.length" class="lp__tip lp__tip--warn">未选择任何选项时条件视为不成立（本题将不显示）。</p>
      </template>

      <!-- 跳题逻辑 -->
      <template v-if="meta.jumpSource">
        <ElDivider content-position="left">跳题（选中选项后）</ElDivider>
        <p v-if="!targets.length" class="lp__tip">本题已是最后一题，只能跳到结束。</p>
        <div v-for="o in q.options" :key="o.id" class="lp__jump">
          <span class="lp__jump-opt" :title="o.label">{{ o.label }}</span>
          <ElSelect :model-value="jumpOf(o.id)" clearable placeholder="不跳转（顺序作答）" @update:model-value="setJump(o.id, $event)">
            <ElOption v-for="t in targets" :key="t.id" :value="t.id" :label="`跳到 ${label(t)}`" />
            <ElOption value="__end" label="直接结束问卷" />
          </ElSelect>
        </div>
        <p class="lp__tip mt-8px">跳转时，本题到目标题之间的题目会被跳过（不作答、不校验必答）。</p>
      </template>
      <template v-else-if="meta.answerable">
        <ElDivider content-position="left">跳题</ElDivider>
        <p class="lp__tip">只有单选题和下拉题支持跳题。</p>
      </template>

      <ElDivider v-if="q.logic.show || q.logic.jumps.length" />
      <ElButton v-if="q.logic.show || q.logic.jumps.length" text type="danger" @click="q.logic.show = null; q.logic.jumps = []">
        清除本题全部逻辑
      </ElButton>
    </template>
  </ElForm>
</template>

<style scoped lang="scss">
.lp {
  :deep(.el-form-item) {
    margin-bottom: 12px;
  }
  :deep(.el-form-item__label) {
    padding-bottom: 2px;
    font-size: 12.5px;
  }
  :deep(.el-divider--horizontal) {
    margin: 14px 0 10px;
  }
  :deep(.el-divider__text) {
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }
  :deep(.el-select) {
    width: 100%;
  }
}
.lp__tip {
  margin: 6px 0 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);

  &--warn {
    color: var(--el-color-warning-dark-2);
  }
}
.lp__jump {
  display: grid;
  grid-template-columns: minmax(60px, 90px) 1fr;
  gap: 8px;
  align-items: center;
  margin-bottom: 8px;
}
.lp__jump-opt {
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
  font-size: 12.5px;
}
</style>
