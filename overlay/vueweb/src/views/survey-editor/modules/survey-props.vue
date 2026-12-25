<script setup lang="ts">
import { computed } from 'vue';
import {
  ElAlert,
  ElColorPicker,
  ElDatePicker,
  ElDivider,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElRadioButton,
  ElRadioGroup,
  ElSwitch,
} from 'element-plus';
import type { SurveySchema, SurveySettings } from '@/service/api/survey';
import {
  THEME_PRESETS,
  defaultExamConfig,
  defaultQuestionExam,
  examTotalScore,
  hasExamAnswer,
  isScorable,
} from '@/views/survey/shared/question-types';

/** 右栏「问卷设置」：外观主题 / 考试 / 结束页 / 收集规则（settings 即时生效，无需重新发布） */
const props = defineProps<{ schema: SurveySchema; settings: SurveySettings; section: 'theme' | 'ending' | 'collect' | 'all' }>();

const show = (s: 'theme' | 'ending' | 'collect' | 'exam') => props.section === 'all' || props.section === s || (s === 'exam' && props.section === 'theme');

const examEnabled = computed({
  get: () => Boolean(props.schema.exam?.enabled),
  set: (v: boolean) => {
    if (!props.schema.exam) props.schema.exam = defaultExamConfig();
    props.schema.exam.enabled = v;
    if (v) {
      props.schema.questions.forEach((q) => {
        if (isScorable(q.type) && !q.exam) q.exam = defaultQuestionExam();
      });
    }
  },
});
const scorable = computed(() => props.schema.questions.filter((q) => isScorable(q.type)));
const answered = computed(() => scorable.value.filter(hasExamAnswer).length);
const totalScore = computed(() => examTotalScore(props.schema.questions));

/** ElDatePicker 以字符串绑定；后端接受 'YYYY-MM-DD HH:mm:ss' 或 null */
const startAt = computed({
  get: () => props.settings.start_at ?? '',
  set: (v: string) => {
    props.settings.start_at = v || null;
  },
});
const endAt = computed({
  get: () => props.settings.end_at ?? '',
  set: (v: string) => {
    props.settings.end_at = v || null;
  },
});
const redirectUrl = computed({
  get: () => props.schema.ending.redirectUrl ?? '',
  set: (v: string) => {
    props.schema.ending.redirectUrl = v.trim() || null;
  },
});
const cover = computed({
  get: () => props.schema.cover ?? '',
  set: (v: string) => {
    props.schema.cover = v.trim() || null;
  },
});
</script>

<template>
  <ElForm label-position="top" size="small" class="sp" @submit.prevent>
    <template v-if="show('theme')">
      <ElDivider content-position="left">外观</ElDivider>
      <ElFormItem label="主题色">
        <div class="sp__colors">
          <button
            v-for="c in THEME_PRESETS"
            :key="c"
            type="button"
            class="sp__color"
            :class="{ 'is-active': schema.theme.color.toLowerCase() === c }"
            :style="{ background: c }"
            @click="schema.theme.color = c"
          />
          <ElColorPicker v-model="schema.theme.color" size="small" />
        </div>
      </ElFormItem>
      <ElFormItem label="版式">
        <ElRadioGroup v-model="schema.theme.layout">
          <ElRadioButton value="card">卡片式（每题一张卡）</ElRadioButton>
          <ElRadioButton value="flat">简洁式</ElRadioButton>
        </ElRadioGroup>
      </ElFormItem>
      <ElFormItem label="封面图 URL">
        <ElInput v-model="cover" placeholder="https://…（可选，显示在标题上方）" maxlength="500" clearable />
      </ElFormItem>
      <div class="sp__switches">
        <ElSwitch v-model="schema.theme.showNumber" active-text="显示题号" />
        <ElSwitch v-model="schema.theme.showProgress" active-text="显示进度条" />
        <ElSwitch v-model="schema.theme.onePerPage" active-text="手机上每题一页（滑动作答）" />
      </div>
    </template>

    <template v-if="show('exam')">
      <ElDivider content-position="left">考试模式</ElDivider>
      <ElSwitch v-model="examEnabled" active-text="开启考试（自动判分）" />
      <template v-if="examEnabled && schema.exam">
        <div class="sp__exam-sum">
          <div>
            <b>{{ totalScore }}</b>
            <span>试卷总分</span>
          </div>
          <div>
            <b>{{ answered }}/{{ scorable.length }}</b>
            <span>已设答案</span>
          </div>
        </div>
        <div class="sp__inline">
          <ElFormItem label="及格分">
            <ElInputNumber v-model="schema.exam.passScore" :min="0" :max="100000" :precision="1" controls-position="right" />
          </ElFormItem>
          <ElFormItem label="限时（分钟，0 不限）">
            <ElInputNumber v-model="schema.exam.timeLimit" :min="0" :max="600" controls-position="right" />
          </ElFormItem>
        </div>
        <ElFormItem label="交卷后">
          <ElRadioGroup v-model="schema.exam.reveal" class="sp__access">
            <ElRadioButton value="none">不显示成绩</ElRadioButton>
            <ElRadioButton value="score">显示分数</ElRadioButton>
            <ElRadioButton value="answers">分数 + 解析</ElRadioButton>
          </ElRadioGroup>
        </ElFormItem>
        <p class="sp__tip">
          在每道单选 / 多选 / 下拉 / 判断 / 文本 / 数字 / 多项填空题的「题目设置」里设分值和正确答案。限时考试从答题者点击「开始答题」起计时，到时自动交卷。
        </p>
        <ElAlert v-if="schema.exam.passScore > totalScore" class="mt-8px" type="warning" :closable="false" show-icon title="及格分高于试卷总分" />
      </template>
    </template>

    <template v-if="show('ending')">
      <ElDivider content-position="left">结束页</ElDivider>
      <ElFormItem label="提交成功后显示">
        <ElInput v-model="schema.ending.message" type="textarea" :autosize="{ minRows: 2, maxRows: 5 }" maxlength="500" />
      </ElFormItem>
      <ElFormItem label="自动跳转链接（可选）">
        <ElInput v-model="redirectUrl" placeholder="https://…" maxlength="500" clearable />
      </ElFormItem>
      <ElFormItem v-if="schema.ending.redirectUrl" label="几秒后跳转">
        <ElInputNumber v-model="schema.ending.redirectSeconds" :min="0" :max="60" controls-position="right" />
      </ElFormItem>
    </template>

    <template v-if="show('collect')">
      <ElDivider content-position="left">谁可以填写</ElDivider>
      <ElRadioGroup v-model="settings.access" class="sp__access">
        <ElRadioButton value="public">公开匿名填写</ElRadioButton>
        <ElRadioButton value="login">需登录平台账号</ElRadioButton>
      </ElRadioGroup>
      <p class="sp__tip">
        {{ settings.access === 'login' ? '打开链接需先登录平台账号（仅限本企业成员），答卷记录填写人。' : '任何拿到链接的人都可以填写，答卷匿名。' }}
      </p>

      <ElDivider content-position="left">收集限制</ElDivider>
      <ElFormItem label="每人只能填一次（去重方式）">
        <ElRadioGroup v-model="settings.limit_per">
          <ElRadioButton value="none">不限制</ElRadioButton>
          <ElRadioButton value="device">按设备</ElRadioButton>
          <ElRadioButton value="ip">按 IP</ElRadioButton>
          <ElRadioButton value="user" :disabled="settings.access !== 'login'">按账号</ElRadioButton>
        </ElRadioGroup>
      </ElFormItem>
      <ElFormItem label="最多收集份数（0 不限）">
        <ElInputNumber v-model="settings.max_responses" :min="0" :max="1000000" controls-position="right" />
      </ElFormItem>
      <div class="sp__inline">
        <ElFormItem label="开始时间（可选）">
          <ElDatePicker v-model="startAt" type="datetime" value-format="YYYY-MM-DD HH:mm:ss" placeholder="立即开始" clearable />
        </ElFormItem>
        <ElFormItem label="截止时间（可选）">
          <ElDatePicker v-model="endAt" type="datetime" value-format="YYYY-MM-DD HH:mm:ss" placeholder="不截止" clearable />
        </ElFormItem>
      </div>
      <div class="sp__switches">
        <ElSwitch v-model="settings.collect_meta" active-text="记录 IP / 设备信息" />
        <ElSwitch v-model="settings.allow_preview_draft" active-text="允许未发布时用链接预览" />
      </div>
      <p class="sp__tip">没登录填的答卷，任何地方都不显示 IP 和设备标识。关掉「记录」后，新答卷也不再保存它们；「限填一次」照常有效。</p>
      <ElAlert class="mt-10px" type="info" :closable="false" show-icon title="收集设置保存后即时生效，不需要重新发布。" />
    </template>
  </ElForm>
</template>

<style scoped lang="scss">
.sp {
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
  :deep(.el-input-number),
  :deep(.el-date-editor) {
    width: 100% !important;
  }
}
.sp__colors {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}
.sp__color {
  width: 22px;
  height: 22px;
  border: 2px solid transparent;
  border-radius: 50%;
  cursor: pointer;
  transition: transform 0.1s;

  &:hover {
    transform: scale(1.1);
  }
  &.is-active {
    border-color: var(--el-text-color-primary);
    box-shadow: 0 0 0 2px var(--el-bg-color) inset;
  }
}
.sp__switches {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin-top: 4px;
}
.sp__access {
  width: 100%;
  :deep(.el-radio-button) {
    flex: 1;
  }
  :deep(.el-radio-button__inner) {
    width: 100%;
  }
}
.sp__tip {
  margin: 6px 0 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.sp__exam-sum {
  display: grid;
  grid-template-columns: 1fr 1fr;
  margin: 10px 0 12px;
  padding: 10px 0;
  border-radius: 8px;
  background: color-mix(in srgb, #f59e0b 8%, transparent);

  > div {
    display: flex;
    flex-direction: column;
    align-items: center;
  }
  > div + div {
    border-left: 1px solid color-mix(in srgb, #f59e0b 25%, transparent);
  }
  b {
    font-size: 20px;
    color: #b45309;
  }
  span {
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }
}
.sp__inline {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 8px;
}
</style>
