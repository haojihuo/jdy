<script setup lang="ts">
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton, ElMessage, ElMessageBox, ElTooltip } from 'element-plus';
import type { GuideAskMode, GuideFeedback, GuideRef } from '@/service/api/ai-guide';
import type { GuideCard, GuideFile } from '@/service/api/ai-guide-config';
import AttachmentChip from '@/views/ai-studio/modules/chat/attachment-chip.vue';
import { LIBRARY_PATH, isSafePath, isVideo } from '../../sys-guide/modules/guide-view';
import GuideImage from '../../sys-guide/modules/guide-image.vue';
import AnswerBody from './answer-body.vue';
import ConfigSteps from './config-steps.vue';
import SourceList from './source-list.vue';
import FileNotes from './file-notes.vue';
import PlanCard from './plan-card.vue';
import VerdictCard from './verdict-card.vue';
import { fileNotes } from './guide-files';
import {
  type GuideTurnView,
  copyText,
  isFileError,
  progressText,
  retryFiles,
  unverifiedText,
} from './guide-turn';

/** 一轮问答：结论 →（需求分析：版本、假设、要确认的问题）→ 正文 → 确认卡 → 配图 → 站内入口 → 来源 → 追问与反馈 */
const props = defineProps<{
  turn: GuideTurnView;
  /** 这条消息带的附件，最新状态 */
  files: GuideFile[];
  busy: boolean;
  /** 这一轮出的确认卡 */
  cards: GuideCard[];
  /** 正在提交的卡 */
  submitting: Set<number>;
  now: number;
}>();
const emit = defineEmits<{
  ask: [question: string, mode?: GuideAskMode, attachments?: GuideFile[]];
  fill: [text: string];
  source: [source: GuideRef];
  feedback: [value: GuideFeedback, note?: string];
  approve: [card: GuideCard];
  decline: [card: GuideCard];
  review: [];
  withdraw: [card: GuideCard];
  retryFile: [id: number];
  /** 没发成：话和附件都放回输入框 */
  edit: [];
}>();

const router = useRouter();
/** 正文还在逐字浮现时先不出后面的内容，免得下面的东西一直往下跳 */
const revealing = ref(props.turn.streaming);
const finished = computed(
  () => props.turn.status === 'done' && (!revealing.value || !props.turn.answer),
);
const refs = computed(() => props.turn.verdict?.refs ?? []);
/** 正文是 AI 设计的搭建方案，不是系统里已有的东西 */
const advice = computed(
  () => props.turn.verdict?.mode === 'plan' && Boolean(props.turn.verdict.points.length),
);
const notes = computed(() =>
  fileNotes(props.files, props.turn.status === 'running' ? 'asking' : 'answered', props.now),
);
const warning = computed(() => unverifiedText(props.turn.check));
const links = computed(() =>
  (props.turn.verdict?.nav ?? [])
    .filter((n) => isSafePath(n.path))
    .map((n) => ({ ...n, href: router.resolve(n.path).href })),
);
const libraryHref = router.resolve(LIBRARY_PATH).href;

const askAgain = () =>
  emit('ask', props.turn.question, props.turn.mode, retryFiles(props.turn));

function openSource(no: number) {
  const source = refs.value[no - 1];
  if (source) emit('source', source);
}

async function copy() {
  try {
    await navigator.clipboard.writeText(copyText(props.turn));
    ElMessage.success('已复制');
  } catch {
    ElMessage.warning('浏览器不允许复制，请手动选中文字');
  }
}

async function down() {
  try {
    const { value } = await ElMessageBox.prompt('哪里没帮上忙？可以不填。', '没帮上忙', {
      inputType: 'textarea',
      inputPlaceholder: '例如：步骤里的按钮找不到；其实是支持的',
      inputValidator: (v: string) => (v ?? '').length <= 500 || '请控制在 500 字以内',
      confirmButtonText: '提交',
      cancelButtonText: '取消',
    });
    emit('feedback', 'down', (value ?? '').trim());
  } catch {
    // 取消
  }
}
</script>

<template>
  <article class="turn">
    <div class="turn__question">{{ turn.question }}</div>
    <div v-if="files.length" class="turn__files">
      <AttachmentChip v-for="a in files" :key="a.id" :attachment="a" />
    </div>
    <FileNotes class="turn__notes" :notes="notes" @retry="emit('retryFile', $event)" />

    <div v-if="turn.status === 'running'" class="turn__progress" role="status">
      <span class="turn__dot" />{{ progressText(turn) }}
    </div>

    <!-- 有确认卡时结论里写着「还没有执行」，执行以后就不对了，状态只看卡片 -->
    <VerdictCard v-if="turn.verdict && !cards.length" :verdict="turn.verdict" @cite="openSource" />
    <PlanCard
      v-if="turn.verdict?.mode === 'plan'"
      :verdict="turn.verdict"
      :answerable="turn.status === 'done'"
      @fill="emit('fill', $event)"
    />
    <p v-if="advice && turn.answer" class="turn__advice">
      <strong>AI 建议</strong>
      下面的搭建方案是按业务常识设计的，系统里还没有这些表。带数字角标的句子有资料依据。
    </p>
    <AnswerBody
      v-if="turn.answer"
      class="mt-14px"
      :answer="turn.answer"
      :refs="refs"
      :streaming="turn.streaming"
      @cite="openSource"
      @settled="revealing = false"
    />
    <ConfigSteps
      v-if="cards.length"
      :cards="cards"
      :busy="submitting"
      :now="now"
      @approve="emit('approve', $event)"
      @decline="emit('decline', $event)"
      @review="emit('review')"
      @withdraw="emit('withdraw', $event)"
      @fill="emit('fill', $event)"
    />

    <div v-if="turn.status === 'failed'" class="turn__notice is-error" role="alert">
      <span>{{ turn.error || '回答出错了，请稍后重试' }}</span>
      <a
        v-if="turn.errorCode === 'GUIDE_KB_EMPTY'"
        :href="libraryHref"
        target="_blank"
        rel="noopener"
      >
        去教程资料库
      </a>
      <ElButton v-if="isFileError(turn.errorCode)" link type="primary" @click="emit('edit')">
        放回输入框
      </ElButton>
      <ElButton v-else link type="primary" :disabled="busy" @click="askAgain">
        重试
      </ElButton>
    </div>
    <div v-else-if="turn.status === 'cancelled'" class="turn__notice">
      <span>已停止{{ turn.answer ? '，上面是停止前写好的部分，没有核对过' : '' }}</span>
      <ElButton link type="primary" :disabled="busy" @click="askAgain">
        重新问
      </ElButton>
    </div>

    <template v-if="finished">
      <div v-if="turn.verdict?.images.length" class="turn__images">
        <GuideImage
          v-for="img in turn.verdict.images"
          :key="img.name"
          :name="img.name"
          :caption="img.caption"
          :width="isVideo(img.name) ? 480 : 360"
        />
      </div>

      <div v-if="links.length" class="turn__links">
        <ElTooltip
          v-for="n in links"
          :key="n.path"
          :disabled="n.for !== 'tenant'"
          content="这是企业使用的页面，要用有权限的企业账号打开"
          placement="top"
        >
          <a :href="n.href" target="_blank" rel="noopener" class="turn__link">打开 {{ n.label }}</a>
        </ElTooltip>
      </div>

      <p v-if="warning" class="turn__warning">{{ warning }}</p>
      <SourceList v-if="refs.length" :refs="refs" @open="openSource" />

      <div v-if="turn.verdict?.follow_ups.length" class="turn__follow">
        <ElButton
          v-for="q in turn.verdict.follow_ups"
          :key="q"
          round
          size="small"
          :disabled="busy"
          @click="emit('ask', q)"
        >
          {{ q }}
        </ElButton>
      </div>

      <div class="turn__actions">
        <ElButton
          text
          size="small"
          :type="turn.feedback === 'up' ? 'success' : undefined"
          :aria-pressed="turn.feedback === 'up'"
          @click="emit('feedback', 'up')"
        >
          有帮助
        </ElButton>
        <ElButton
          text
          size="small"
          :type="turn.feedback === 'down' ? 'warning' : undefined"
          :aria-pressed="turn.feedback === 'down'"
          @click="down"
        >
          没帮上忙
        </ElButton>
        <ElButton text size="small" @click="copy">复制</ElButton>
      </div>
    </template>
  </article>
</template>

<style scoped lang="scss">
.turn {
  padding-bottom: 28px;
}

.turn__question {
  width: fit-content;
  max-width: 80%;
  margin: 0 0 16px auto;
  padding: 8px 14px;
  border-radius: 12px;
  background: var(--el-color-primary-light-9);
  line-height: 1.7;
  overflow-wrap: anywhere;
  white-space: pre-wrap;
}

.turn__files {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 6px;
  margin: -8px 0 16px;
}

.turn__notes {
  margin: -8px 0 16px;
  justify-items: end;
}

.turn__progress {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 10px;
  color: var(--el-text-color-secondary);
  font-size: 13px;
}

.turn__dot {
  flex: none;
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: var(--el-color-primary);
  animation: turn-pulse 1.2s ease-in-out infinite;
}

.turn__notice {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-top: 12px;
  padding: 8px 12px;
  border-radius: 6px;
  background: var(--el-fill-color-light);
  color: var(--el-text-color-regular);
  font-size: 13px;

  a {
    color: var(--el-color-primary);
  }

  &.is-error {
    background: var(--el-color-danger-light-9);
    color: var(--el-color-danger);
  }
}

.turn__advice {
  margin: 14px 0 0;
  padding: 6px 12px;
  border-radius: 6px;
  background: var(--el-fill-color-light);
  color: var(--el-text-color-regular);
  font-size: 13px;
  line-height: 1.7;

  strong {
    margin-right: 6px;
  }
}

.turn__images {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  margin-top: 14px;
}

.turn__links {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 14px;
}

.turn__link {
  padding: 5px 14px;
  border: 1px solid var(--el-color-primary);
  border-radius: 6px;
  color: var(--el-color-primary);
  font-size: 13px;
  text-decoration: none;

  &:hover,
  &:focus-visible {
    background: var(--el-color-primary-light-9);
  }
}

.turn__warning {
  margin: 12px 0 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.turn__follow {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 14px;

  .el-button {
    max-width: 100%;
    margin: 0;
  }
}

.turn__actions {
  margin: 8px 0 0 -8px;

  .el-button + .el-button {
    margin-left: 0;
  }
}

@keyframes turn-pulse {
  50% {
    opacity: 0.35;
  }
}

@media (prefers-reduced-motion: reduce) {
  .turn__dot {
    animation: none;
  }
}
</style>
