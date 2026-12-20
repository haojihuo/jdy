<script setup lang="ts">
import { reactive, watch } from 'vue';
import {
  ElButton,
  ElCheckbox,
  ElCheckboxGroup,
  ElForm,
  ElFormItem,
  ElInput,
  ElOption,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
} from 'element-plus';
import type { GuideConfidence, GuideEntryPayload } from '@/service/api/ai-guide';
import EntryImages from './entry-images.vue';
import {
  AUDIENCE_LABEL,
  CONFIDENCE_LABEL,
  PLAN_OPTIONS,
  ROLE_OPTIONS,
  SUPPORT_OPTIONS,
  linesToList,
  wordsToList,
} from './guide-view';

/**
 * 资料编辑表单。列表类字段用「每行一条」的文本框；表单里没有的字段（相关资料、平台开关、依据）原样保留。
 * 父组件换一条资料时用 :key 重建本组件。
 */
const props = defineProps<{
  modules: { module: string; module_label: string }[];
  creating: boolean;
}>();
const payload = defineModel<GuideEntryPayload>({ required: true });
const module = defineModel<string>('module', { default: '' });

type TextKey = 'can' | 'cannot' | 'steps' | 'alternatives' | 'questions' | 'keywords';

const texts = reactive<Record<TextKey, string>>({
  can: payload.value.can.join('\n'),
  cannot: payload.value.cannot.join('\n'),
  steps: payload.value.steps.join('\n'),
  alternatives: payload.value.alternatives.join('\n'),
  questions: payload.value.questions.join('\n'),
  keywords: payload.value.keywords.join('、'),
});

watch(texts, (t) => {
  (['can', 'cannot', 'steps', 'alternatives', 'questions'] as const).forEach((k) => {
    payload.value[k] = linesToList(t[k]);
  });
  payload.value.keywords = wordsToList(t.keywords);
});

const CONFIDENCES = Object.entries(CONFIDENCE_LABEL) as [GuideConfidence, string][];
</script>

<template>
  <ElForm label-position="top" class="entry-form" @submit.prevent>
    <ElFormItem v-if="props.creating" label="所属模块" required>
      <ElSelect v-model="module" placeholder="请选择" filterable>
        <ElOption v-for="m in modules" :key="m.module" :value="m.module" :label="m.module_label" />
      </ElSelect>
    </ElFormItem>
    <ElFormItem label="能力名称" required>
      <ElInput
        v-model="payload.title"
        maxlength="120"
        placeholder="例如：用 Excel 批量导入表单数据"
      />
    </ElFormItem>
    <ElFormItem label="支持程度" required>
      <ElRadioGroup v-model="payload.support">
        <ElRadioButton v-for="o in SUPPORT_OPTIONS" :key="o.value" :value="o.value">
          {{ o.label }}
        </ElRadioButton>
      </ElRadioGroup>
    </ElFormItem>
    <ElFormItem label="一句话结论" required>
      <ElInput
        v-model="payload.summary"
        type="textarea"
        :autosize="{ minRows: 2, maxRows: 5 }"
        maxlength="500"
        placeholder="能直接念给客户听的一两句话"
      />
    </ElFormItem>
    <ElFormItem label="能做什么（每行一条）" :required="payload.support === 'partial'">
      <ElInput v-model="texts.can" type="textarea" :autosize="{ minRows: 2, maxRows: 10 }" />
    </ElFormItem>
    <ElFormItem label="不能做什么（每行一条）" :required="payload.support !== 'yes'">
      <ElInput v-model="texts.cannot" type="textarea" :autosize="{ minRows: 2, maxRows: 10 }" />
    </ElFormItem>
    <ElFormItem label="操作步骤（每行一步，菜单和按钮名用「」括起来）">
      <ElInput v-model="texts.steps" type="textarea" :autosize="{ minRows: 3, maxRows: 14 }" />
    </ElFormItem>
    <ElFormItem label="替代做法（每行一条）" :required="payload.support !== 'yes'">
      <ElInput
        v-model="texts.alternatives"
        type="textarea"
        :autosize="{ minRows: 2, maxRows: 8 }"
      />
    </ElFormItem>
    <ElFormItem label="用户会怎么问（每行一个，写得越多越容易查到）" required>
      <ElInput v-model="texts.questions" type="textarea" :autosize="{ minRows: 3, maxRows: 12 }" />
    </ElFormItem>
    <ElFormItem label="关键词（用顿号或逗号隔开）">
      <ElInput v-model="texts.keywords" type="textarea" :autosize="{ minRows: 1, maxRows: 4 }" />
    </ElFormItem>

    <ElFormItem label="使用范围">
      <ElRadioGroup v-model="payload.audience">
        <ElRadioButton v-for="(label, k) in AUDIENCE_LABEL" :key="k" :value="k">
          {{ label }}
        </ElRadioButton>
      </ElRadioGroup>
    </ElFormItem>
    <ElFormItem label="谁能操作">
      <ElCheckboxGroup v-model="payload.roles">
        <ElCheckbox v-for="o in ROLE_OPTIONS" :key="o.value" :value="o.value">
          {{ o.label }}
        </ElCheckbox>
      </ElCheckboxGroup>
    </ElFormItem>
    <ElFormItem label="适用版本（不选表示不限）">
      <ElCheckboxGroup v-model="payload.plans">
        <ElCheckbox v-for="o in PLAN_OPTIONS" :key="o.value" :value="o.value">
          {{ o.label }}
        </ElCheckbox>
      </ElCheckboxGroup>
      <ElInput
        v-model="payload.plan_note"
        maxlength="500"
        placeholder="版本或额度说明，不要写具体价格"
      />
    </ElFormItem>
    <ElFormItem label="核实程度">
      <ElRadioGroup v-model="payload.confidence">
        <ElRadioButton v-for="[k, label] in CONFIDENCES" :key="k" :value="k">
          {{ label }}
        </ElRadioButton>
      </ElRadioGroup>
    </ElFormItem>

    <ElFormItem label="站内入口">
      <div v-for="(n, i) in payload.nav" :key="i" class="entry-form__nav">
        <ElInput v-model="n.label" maxlength="40" placeholder="名称，如：数据工厂" />
        <ElInput v-model="n.path" placeholder="站内地址，以 / 开头" />
        <ElButton link type="danger" @click="payload.nav.splice(i, 1)">移除</ElButton>
      </div>
      <ElButton
        size="small"
        :disabled="payload.nav.length >= 6"
        @click="payload.nav.push({ label: '', path: '' })"
      >
        添加入口
      </ElButton>
    </ElFormItem>
    <ElFormItem label="配图和视频">
      <EntryImages v-model="payload.images" />
    </ElFormItem>
  </ElForm>
</template>

<style scoped lang="scss">
.entry-form__nav {
  display: grid;
  grid-template-columns: 1fr 1.4fr auto;
  gap: 8px;
  width: 100%;
  margin-bottom: 8px;
}
</style>
