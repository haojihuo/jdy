<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCheckbox,
  ElCheckboxGroup,
  ElDescriptions,
  ElDescriptionsItem,
  ElMessage,
  ElMessageBox,
  ElProgress,
  ElRadio,
  ElRadioGroup,
  ElResult,
  ElTag,
} from 'element-plus';
import {
  answerExam,
  confirmTraining,
  reportTrainingProgress,
  showPartnerError,
  startExam,
  submitExam,
} from '@/service/api/partner-flow';
import { safeOpenUrl } from '@/utils/jdy2-safe-url';

/**
 * 「考试 / 培训」节点的固定页面（P2 §3.3 exam，一期简版：单选 / 多选 / 判断 + 培训资料确认）。
 * 考试：说明 → 开始作答（后端出题、记开始时间）→ 倒计时 → 交卷 → 成绩；判分全在后端。
 * 培训：资料列表 → 打开学习（页面可见时计时，每 15 秒上报一次）→ 都学满 → 结业确认。
 */
defineOptions({ name: 'PartnerNodeExam' });

const props = defineProps<{ no: string; page: Api.PartnerFlow.NodePage }>();
const emit = defineEmits<{ done: [] }>();

// page.exam 已由 nodePageOf 按 B 的 examInfo 转成 ExamState（试卷参数、已考次数、培训进度）；作答状态由「开始考试」接口返回
const exam = reactive<Api.PartnerFlow.ExamState>({ ...((props.page.config ?? {}) as Api.PartnerFlow.ExamState), ...(props.page.exam ?? {}) });
const isTraining = computed(() => exam.mode === 'training');

// ---------------- 考试 ----------------
const answers = reactive<Record<string, string | string[]>>({ ...(exam.answers ?? {}) });
const starting = ref(false);
const submitting = ref(false);
const result = ref<{ score: number; passed: boolean; remaining_attempts?: number } | null>(null);
const now = ref(Date.now());
let clock: ReturnType<typeof setInterval> | null = null;

const inProgress = computed(() => Boolean(exam.questions?.length) && !result.value);
const remainSec = computed(() => (exam.deadline_at ? Math.max(0, Math.floor((new Date(exam.deadline_at).getTime() - now.value) / 1000)) : null));
const remainText = computed(() => {
  const s = remainSec.value;
  if (s === null) return '';
  return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;
});
const attemptsLeft = computed(() => (exam.max_attempts ? exam.max_attempts - (exam.used_attempts ?? 0) : null));

function startClock() {
  if (clock) clearInterval(clock);
  clock = setInterval(() => {
    now.value = Date.now();
    if (remainSec.value === 0 && inProgress.value && !submitting.value) doSubmit(true);
  }, 1000);
}

if (inProgress.value) startClock();

async function begin() {
  starting.value = true;
  try {
    // 引擎按节点开考：有未交卷的作答就续上，否则新开一次
    const s = await startExam(props.no, props.page.run_id);
    Object.assign(exam, s);
    (s.questions ?? []).forEach((q) => {
      if (answers[String(q.id)] === undefined) answers[String(q.id)] = q.type === 'multiple' ? [] : '';
    });
    startClock();
  } catch (e) {
    showPartnerError(e, '开始考试失败');
  } finally {
    starting.value = false;
  }
}

/** 每答一题就存一次，断网 / 刷新后作答不丢（失败不打扰用户，交卷时会整卷提交） */
function setAnswer(q: Api.PartnerFlow.ExamQuestion, v: string | string[]) {
  answers[String(q.id)] = v;
  if (exam.attempt_id) answerExam(exam.attempt_id, { ...answers }).catch(() => undefined);
}

async function doSubmit(auto = false) {
  if (!exam.attempt_id) return;
  if (!auto) {
    const blank = (exam.questions ?? []).filter((q) => {
      const a = answers[String(q.id)];
      return a === undefined || a === '' || (Array.isArray(a) && !a.length);
    }).length;
    try {
      await ElMessageBox.confirm(blank ? `还有 ${blank} 题没答，确定交卷？` : '确定交卷？交卷后不能修改。', '交卷', { type: 'warning' });
    } catch {
      return;
    }
  }
  submitting.value = true;
  try {
    result.value = await submitExam(exam.attempt_id, { ...answers });
    exam.used_attempts = (exam.used_attempts ?? 0) + 1;
    if (clock) clearInterval(clock);
  } catch (e) {
    showPartnerError(e, '交卷失败');
  } finally {
    submitting.value = false;
  }
}

// ---------------- 培训 ----------------
const trainings = reactive((exam.trainings ?? []).map((t) => ({ ...t, seconds: t.seconds ?? 0 })));
const studying = ref<Api.PartnerFlow.Id | null>(null);
let studyTimer: ReturnType<typeof setInterval> | null = null;
let unreported = 0;

const allStudied = computed(() => trainings.every((t) => t.done || (t.seconds ?? 0) >= (t.min_seconds ?? 0)));

function study(t: (typeof trainings)[number]) {
  if (t.url) safeOpenUrl(t.url);
  stopStudy();
  studying.value = t.id;
  unreported = 0;
  studyTimer = setInterval(() => {
    if (document.visibilityState === 'hidden' && !t.url) return;
    t.seconds = (t.seconds ?? 0) + 1;
    unreported += 1;
    if (unreported >= 15) flush(t);
  }, 1000);
}

/** 上报学习时长；用 B 返回的服务端累计秒数校正本地计数（B 单次最多记 10 分钟） */
function flush(t: (typeof trainings)[number]): Promise<void> {
  const add = unreported;
  unreported = 0;
  if (add <= 0) return Promise.resolve();
  return reportTrainingProgress(props.no, props.page.run_id, t.id, add)
    .then((r) => {
      const it = r?.items?.find((x) => String(x.id) === String(t.id));
      if (it?.seconds !== undefined) t.seconds = Math.max(t.seconds ?? 0, Number(it.seconds));
      if (it?.confirmed) t.done = true;
    })
    .catch(() => undefined);
}

function stopStudy(): Promise<void> {
  const t = trainings.find((x) => x.id === studying.value);
  if (studyTimer) clearInterval(studyTimer);
  studyTimer = null;
  studying.value = null;
  return t ? flush(t) : Promise.resolve();
}

async function finishTraining() {
  submitting.value = true;
  try {
    // 先等最后一次时长上报落库，否则确认会被 B 以「学习时长不够」拒绝（R3 P1-1）
    await stopStudy();
    // 逐份确认；最后一份确认后引擎自动完成本节点
    for (const t of trainings) {
      if (!t.confirmed_at && !t.done) {
        await confirmTraining(props.no, props.page.run_id, t.id);
        t.done = true;
      }
    }
    ElMessage.success('已确认结业');
    emit('done');
  } catch (e) {
    showPartnerError(e, '确认失败');
  } finally {
    submitting.value = false;
  }
}

onBeforeUnmount(() => {
  if (clock) clearInterval(clock);
  stopStudy();
});

const TYPE_TEXT: Record<string, string> = { single: '单选', multiple: '多选', judge: '判断' };
</script>

<template>
  <div class="pne">
    <p v-if="page.description" class="pne-desc">{{ page.description }}</p>

    <!-- 培训 -->
    <template v-if="isTraining">
      <div v-for="t in trainings" :key="t.id" class="pne-train">
        <div class="pne-train__main">
          <b>{{ t.title }}</b>
          <ElTag v-if="t.done || (t.seconds ?? 0) >= (t.min_seconds ?? 0)" size="small" type="success">已学完</ElTag>
          <span class="pne-muted">至少学习 {{ Math.ceil((t.min_seconds ?? 0) / 60) }} 分钟</span>
        </div>
        <ElProgress
          :percentage="t.min_seconds ? Math.min(100, Math.round(((t.seconds ?? 0) / t.min_seconds) * 100)) : 100"
          :stroke-width="6"
          class="pne-train__bar"
        />
        <ElButton v-if="page.editable" size="small" :type="studying === t.id ? 'warning' : 'primary'" plain @click="studying === t.id ? stopStudy() : study(t)">
          {{ studying === t.id ? '暂停计时' : '打开学习' }}
        </ElButton>
      </div>
      <div v-if="page.editable" class="pne-actions">
        <ElButton type="primary" :disabled="!allStudied" :loading="submitting" @click="finishTraining">结业确认</ElButton>
      </div>
    </template>

    <!-- 考试：成绩 -->
    <template v-else-if="result">
      <ElResult
        :icon="result.passed ? 'success' : 'error'"
        :title="result.passed ? `考试通过：${result.score} 分` : `未通过：${result.score} 分`"
        :sub-title="result.passed ? '流程将进入下一步' : result.remaining_attempts ? `还可以再考 ${result.remaining_attempts} 次` : '考试次数已用完'"
      >
        <template #extra>
          <ElButton type="primary" @click="emit('done')">{{ !result.passed && result.remaining_attempts ? '再考一次' : '继续' }}</ElButton>
        </template>
      </ElResult>
    </template>

    <!-- 考试：作答中 -->
    <template v-else-if="inProgress">
      <div class="pne-bar">
        <span>{{ exam.paper_name }}</span>
        <span v-if="remainText" class="pne-clock" :class="{ 'is-urgent': (remainSec ?? 999) < 60 }">剩余 {{ remainText }}</span>
      </div>
      <div v-for="(q, idx) in exam.questions" :key="q.id" class="pne-q">
        <div class="pne-q__stem">
          <span class="pne-q__no">{{ idx + 1 }}.</span>
          <ElTag size="small" effect="plain">{{ TYPE_TEXT[q.type] ?? q.type }}</ElTag>
          <span>{{ q.stem }}</span>
          <span v-if="q.score" class="pne-muted">（{{ q.score }} 分）</span>
        </div>
        <ElCheckboxGroup
          v-if="q.type === 'multiple'"
          :model-value="answers[String(q.id)] as string[]"
          class="pne-q__opts"
          @update:model-value="(v: any) => setAnswer(q, (v ?? []).map(String))"
        >
          <ElCheckbox v-for="o in q.options ?? []" :key="o.key" :value="o.key">{{ o.key }}. {{ o.text }}</ElCheckbox>
        </ElCheckboxGroup>
        <ElRadioGroup v-else :model-value="answers[String(q.id)] as string" class="pne-q__opts" @update:model-value="(v: any) => setAnswer(q, String(v ?? ''))">
          <template v-if="q.type === 'judge' && !q.options?.length">
            <ElRadio value="T">正确</ElRadio>
            <ElRadio value="F">错误</ElRadio>
          </template>
          <template v-else>
            <ElRadio v-for="o in q.options ?? []" :key="o.key" :value="o.key">{{ o.key }}. {{ o.text }}</ElRadio>
          </template>
        </ElRadioGroup>
      </div>
      <div class="pne-actions">
        <ElButton type="primary" :loading="submitting" @click="doSubmit()">交卷</ElButton>
      </div>
    </template>

    <!-- 考试：说明 -->
    <template v-else>
      <ElDescriptions :column="2" border size="small" class="mb-12px">
        <ElDescriptionsItem label="试卷">{{ exam.paper_name || '-' }}</ElDescriptionsItem>
        <ElDescriptionsItem label="及格分">{{ exam.pass_score ?? '-' }}</ElDescriptionsItem>
        <ElDescriptionsItem label="限时">{{ exam.time_limit_minutes ? `${exam.time_limit_minutes} 分钟` : '不限' }}</ElDescriptionsItem>
        <ElDescriptionsItem label="次数">
          已考 {{ exam.used_attempts ?? 0 }} 次{{ exam.max_attempts ? ` / 共 ${exam.max_attempts} 次` : '' }}
        </ElDescriptionsItem>
        <ElDescriptionsItem v-if="exam.last_score !== null && exam.last_score !== undefined" label="上次成绩" :span="2">
          {{ exam.last_score }} 分 {{ exam.passed ? '（通过）' : '（未通过）' }}
        </ElDescriptionsItem>
      </ElDescriptions>
      <ElAlert v-if="attemptsLeft === 0" type="error" :closable="false" show-icon title="考试次数已用完" />
      <div v-else-if="page.editable" class="pne-actions">
        <ElButton type="primary" :loading="starting" @click="begin">开始考试</ElButton>
      </div>
    </template>
  </div>
</template>

<style scoped>
.pne-desc {
  margin: 0 0 12px;
  font-size: 13px;
  line-height: 1.6;
  white-space: pre-wrap;
}

.pne-muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.pne-train {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 10px 12px;
  margin-bottom: 8px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
}

.pne-train__main {
  display: flex;
  flex: 1;
  align-items: center;
  gap: 8px;
}

.pne-train__bar {
  width: 180px;
}

.pne-bar {
  position: sticky;
  top: 0;
  z-index: 1;
  display: flex;
  justify-content: space-between;
  padding: 8px 12px;
  margin-bottom: 10px;
  font-weight: 600;
  border-radius: 6px;
  background: var(--el-fill-color-light);
}

.pne-clock {
  font-variant-numeric: tabular-nums;
}

.pne-clock.is-urgent {
  color: var(--el-color-danger);
}

.pne-q {
  padding: 10px 0;
  border-bottom: 1px dashed var(--el-border-color-lighter);
}

.pne-q__stem {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  margin-bottom: 6px;
}

.pne-q__no {
  font-weight: 600;
}

.pne-q__opts {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 2px;
  padding-left: 18px;
}

.pne-actions {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
  padding-top: 12px;
}
</style>
