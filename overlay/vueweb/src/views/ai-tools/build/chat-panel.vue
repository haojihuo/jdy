<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { ElButton, ElImage, ElInput, ElMessage } from 'element-plus';
import type { ExtAsk, ExtTarget, ExtTurn } from '@/service/api/ext-build';
import { sendKeyHint, trySend } from '@/utils/jdy2-send-key';
import { extName } from '@/utils/ext-name';
import { SAMPLE_MAX_COUNT, useSamplePhotos } from '../shared/sample-image';
import type { BuildSession } from './use-build-session';
import AskForm from './ask-form.vue';
import PhotoStrip from './photo-strip.vue';
import NoSecret from '../shared/no-secret.vue';
import { costText, pointText, turnPhotos } from './view-model';

/** 左边的对话：说一句、点选项、传照片；没发出去的留着，能再试 */
defineOptions({ name: 'ExtChatPanel' });

const props = defineProps<{ flow: BuildSession; closed: boolean }>();
const text = defineModel<string>('text', { required: true });
const emit = defineEmits<{
  (e: 'send', v: { text: string; photos: string[] }): void;
  (e: 'answer', v: { answers: Record<string, string>; target?: ExtTarget; label: string }): void;
  (e: 'try-photo', urls: string[]): void;
}>();

const EXAMPLES = ['拍营业执照，填好企业名称和信用代码', '拍发票，读出号码、开票日期和金额', '看隐患描述，写出整改措施和期限'];

const { photos, add, upload, remove, clear } = useSamplePhotos(() => SAMPLE_MAX_COUNT);
const strip = ref<InstanceType<typeof PhotoStrip> | null>(null);
const list = ref<HTMLElement | null>(null);
const box = ref<InstanceType<typeof ElInput> | null>(null);

const session = computed(() => props.flow.session.value);
const working = computed(() => props.flow.working.value);
const problem = computed(() => props.flow.problem.value);
const busy = computed(() => props.flow.busy.value);
const turns = computed(() => session.value?.turns ?? []);

const blocked = computed(() => problem.value?.kind === 'secret');
/** 因为密钥被拦下过几次：每次都把选项里自己写的字也清掉 */
const wiped = ref(0);
watch(blocked, (on) => {
  if (on) wiped.value += 1;
});

/** 正在发、或者没发成的那一句 */
const pending = computed(() => {
  const op = working.value ?? props.flow.failed.value;
  if (!op || (op.kind !== 'message' && op.kind !== 'create')) return null;
  const said = op.kind === 'message' ? (op.label ?? op.body.text ?? '') : (op.body.text ?? '');
  const pics = op.kind === 'message' ? (op.body.sample_images ?? []) : [];
  if (!said && !pics.length && working.value) return null;
  // 后台回话以前不显示原文：万一里面有密钥，截图、投屏就带出去了
  if (working.value) return { text: '正在发送…', photos: pics, failed: false };
  if (blocked.value) return { text: `这句话里有密钥，没有${problem.value?.local ? '发送' : '保存'}`, photos: [], failed: true };
  return { text: said || '（开始）', photos: pics, failed: !working.value };
});

const thinking = computed(() => {
  if (working.value) return ['message', 'create'].includes(working.value.kind);
  return session.value?.busy === true;
});

/** 已经答过的问题：把选的那一项标出来 */
function answered(index: number): { ask: ExtAsk; choice: string }[] {
  const turn = turns.value[index];
  const asks = (turn.payload?.asks as ExtAsk[] | undefined) ?? [];
  if (turn.kind !== 'ask' || isOpen(index)) return [];
  const reply = turns.value.slice(index + 1).find((t) => t.role === 'user');
  const answers = (reply?.payload?.answers ?? {}) as Record<string, string>;
  return asks.map((ask) => {
    const v = answers[ask.key];
    if (ask.key === 'target' && v === 'form') return { ask, choice: session.value?.target?.form_name ?? '选好的表' };
    return { ask, choice: ask.options.find((o) => o.value === v)?.label ?? '' };
  });
}

function isOpen(index: number): boolean {
  return Boolean(session.value?.asks.length) && !props.closed && index === turns.value.length - 1;
}

const canTryPhoto = computed(() => session.value?.can.trial === true && session.value.card?.inputs.some((p) => p.type === 'image' || p.type === 'images') === true);
const uploading = computed(() => photos.value.some((p) => p.state === 'uploading'));
/** 只传了照片、没写字，而且已经能试：直接拿这张去试 */
const willTry = computed(() => canTryPhoto.value && photos.value.length > 0 && !text.value.trim());
const canSend = computed(() => !busy.value && !props.closed && !uploading.value && (text.value.trim() !== '' || photos.value.length > 0) && !photos.value.some((p) => p.state === 'failed'));

const sendText = computed(() => (willTry.value ? '试一次' : '发送'));
const costHint = computed(() => {
  if (willTry.value) return `用这张照片试，${costText(session.value?.next_cost?.trial)}`;
  return session.value ? `说一句${costText(session.value.next_cost?.message)}` : '';
});

function send() {
  if (!canSend.value) return;
  const urls = photos.value.map((p) => p.url);
  if (willTry.value) emit('try-photo', urls);
  else emit('send', { text: text.value.trim(), photos: urls });
  clear();
}

function onAdd(files: File[]) {
  const why = add(files);
  if (why) ElMessage.warning(why);
}

/** 不想再试了：把字放回输入框，照片要重新选 */
function putBack() {
  const op = props.flow.dropFailed();
  if (!op || (op.kind !== 'message' && op.kind !== 'create')) return;
  if (!text.value.trim() && op.body.text) text.value = op.body.text;
  focus();
}

function focus(prefill?: string) {
  if (prefill && !text.value.includes(prefill)) text.value = text.value ? `${text.value}\n${prefill}` : prefill;
  nextTick(() => box.value?.focus());
}

function bottom() {
  nextTick(() => {
    if (list.value) list.value.scrollTop = list.value.scrollHeight;
  });
}
watch(() => [turns.value.length, pending.value, thinking.value, problem.value], bottom, { immediate: true, flush: 'post' });

function photoOf(t: ExtTurn) {
  return turnPhotos(t);
}

defineExpose({ focus });
</script>

<template>
  <section class="cp" aria-label="对话">
    <header class="cp-head">
      <h2>说说您想要什么</h2>
      <span>对话会保存，可以下次接着说</span>
    </header>

    <div ref="list" class="cp-list" role="log" aria-live="polite">
      <div v-if="!turns.length && !pending" class="cp-hello">
        <p>说清楚三件事就行：给它什么、要它认出或算出什么、填到哪张表。</p>
        <button v-for="e in EXAMPLES" :key="e" type="button" class="cp-eg" @click="focus(e)">{{ e }}</button>
      </div>

      <div v-for="(t, i) in turns" :key="t.id" class="cp-turn" :class="`is-${t.role}`">
        <span v-if="t.role === 'assistant'" class="cp-ai" aria-hidden="true">AI</span>
        <div class="cp-bubble">
          <span class="cp-sr">{{ t.role === 'user' ? '您说：' : 'AI：' }}</span>
          <p v-if="t.text">{{ t.text }}</p>
          <div v-if="photoOf(t).length" class="cp-photos">
            <ElImage v-for="u in photoOf(t)" :key="u" :src="u" fit="contain" :preview-src-list="photoOf(t)" preview-teleported alt="发过的照片">
              <template #error><span class="cp-gone">照片已过期</span></template>
            </ElImage>
          </div>
          <AskForm v-if="isOpen(i)" :key="wiped" :asks="session?.asks ?? []" :busy="busy" @answer="(v) => $emit('answer', v)" />
          <dl v-else-if="answered(i).length" class="cp-done">
            <template v-for="(a, n) in answered(i)" :key="a.ask.key">
              <dt>{{ answered(i).length > 1 ? `${n + 1}. ` : '' }}{{ a.ask.title }}</dt>
              <dd v-if="a.choice">✓ {{ a.choice }}</dd>
            </template>
          </dl>
          <small v-if="t.role === 'assistant' && t.points">用了 {{ pointText(t.points) }} 点</small>
        </div>
      </div>

      <div v-if="pending" class="cp-turn is-user" :class="{ 'is-failed': pending.failed }">
        <div class="cp-bubble">
          <p>{{ pending.text }}</p>
          <div v-if="pending.photos.length" class="cp-photos">
            <ElImage v-for="u in pending.photos" :key="u" :src="u" fit="contain" alt="要发的照片" />
          </div>
        </div>
      </div>
      <div v-if="pending?.failed && problem" class="cp-fail" role="alert">
        <span>{{ problem.message }}{{ problem.kind === 'lost' && !problem.unreached ? '。再试不会重复扣点' : '' }}</span>
        <span class="cp-fail__btns">
          <button v-if="problem.retry" type="button" class="atx-link" @click="flow.retry()">再试一次</button>
          <button type="button" class="atx-link" @click="putBack">{{ blocked ? '重新说' : '改一改再发' }}</button>
        </span>
      </div>
      <div v-if="thinking" class="cp-turn is-assistant" role="status">
        <span class="cp-ai" aria-hidden="true">AI</span>
        <div class="cp-bubble cp-wait"><p>正在想，可能要几十秒…</p></div>
      </div>
    </div>

    <footer v-if="!closed" class="cp-foot">
      <PhotoStrip v-show="photos.length" ref="strip" :photos="photos" :can-add="photos.length < SAMPLE_MAX_COUNT" :disabled="busy" @add="onAdd" @remove="remove" @retry="upload" />
      <div class="cp-row">
        <ElInput
          ref="box"
          v-model="text"
          type="textarea"
          :autosize="{ minRows: 1, maxRows: 5 }"
          maxlength="2000"
          :placeholder="turns.length ? '不对的地方接着说，比如「地址也要」' : '比如：拍营业执照，填好企业名称和信用代码'"
          :aria-label="`说说想要什么样的${extName.item}`"
          aria-describedby="ext-chat-no-secret"
          @keydown="(e: Event) => trySend(e, send)"
        />
        <ElButton :disabled="busy || photos.length >= SAMPLE_MAX_COUNT" @click="strip?.pick()">传照片</ElButton>
        <ElButton type="primary" :disabled="!canSend" @click="send">{{ sendText }}</ElButton>
      </div>
      <NoSecret id="ext-chat-no-secret" class="cp-safe" />
      <p class="cp-tip">
        <span>{{ costHint }}</span>
        <span class="cp-key">{{ sendKeyHint() }}</span>
      </p>
    </footer>
  </section>
</template>

<style scoped lang="scss">
.cp {
  display: flex;
  flex-direction: column;
  min-width: 0;
  min-height: 0;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius);
}

.cp-head {
  display: flex;
  flex-wrap: wrap;
  gap: 2px 12px;
  align-items: baseline;
  justify-content: space-between;
  padding: 12px 16px;
  border-bottom: 1px solid var(--at-line-soft);

  h2 {
    margin: 0;
    font-size: 15px;
    font-weight: 600;
    color: var(--at-ink);
  }

  span {
    font-size: 12px;
    color: var(--at-muted);
  }
}

.cp-list {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 12px;
  min-height: 0;
  padding: 16px;
  overflow-y: auto;
}

.cp-hello {
  display: grid;
  gap: 8px;
  justify-items: start;

  p {
    margin: 0 0 4px;
    color: var(--at-muted);
  }
}

.cp-eg {
  padding: 6px 12px;
  font: inherit;
  font-size: 13px;
  color: var(--at-text);
  text-align: left;
  cursor: pointer;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: 8px;

  &:hover {
    color: var(--at-blue-ink);
    border-color: var(--at-blue-line);
  }
}

.cp-turn {
  display: flex;
  gap: 8px;
  align-items: flex-start;
  max-width: 100%;

  &.is-user {
    align-self: flex-end;
    max-width: 86%;

    .cp-bubble {
      color: #fff;
      background: var(--at-blue);
      border-radius: 10px 10px 2px;
    }
  }

  &.is-assistant {
    align-self: stretch;

    .cp-bubble {
      flex: 1;
    }
  }

  &.is-failed .cp-bubble {
    opacity: 0.6;
  }
}

.cp-ai {
  display: flex;
  flex: 0 0 28px;
  align-items: center;
  justify-content: center;
  height: 28px;
  font-size: 12px;
  font-weight: 600;
  color: var(--at-blue-ink);
  background: var(--at-blue-soft);
  border-radius: 8px;
}

.cp-bubble {
  min-width: 0;
  padding: 8px 12px;
  color: var(--at-ink);
  overflow-wrap: anywhere;
  background: var(--at-fill);
  border-radius: 2px 10px 10px;

  p {
    margin: 0;
    white-space: pre-wrap;
  }

  small {
    display: block;
    margin-top: 4px;
    font-size: 12px;
    color: var(--at-faint);
  }
}

.cp-wait p {
  color: var(--at-muted);
}

.cp-photos {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 6px;

  .el-image {
    width: 120px;
    height: 84px;
    background: #5a6270;
    border-radius: 6px;
  }
}

.cp-gone {
  display: flex;
  align-items: center;
  justify-content: center;
  height: 100%;
  font-size: 12px;
  color: #fff;
}

.cp-done {
  margin: 4px 0 0;

  dt {
    font-weight: 600;
  }

  dd {
    display: inline-block;
    padding: 2px 10px;
    margin: 4px 0 6px;
    font-size: 13px;
    color: var(--at-blue-ink);
    background: var(--at-blue-soft);
    border: 1px solid var(--at-blue-line);
    border-radius: 13px;
  }
}

.cp-fail {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 12px;
  align-items: center;
  align-self: flex-end;
  justify-content: flex-end;
  max-width: 86%;
  font-size: 13px;
  color: #b42318;
}

.cp-fail__btns {
  display: flex;
  gap: 12px;
}

.cp-foot {
  display: grid;
  gap: 8px;
  padding: 12px 16px;
  border-top: 1px solid var(--at-line-soft);
}

.cp-row {
  display: flex;
  gap: 8px;
  align-items: flex-end;

  .el-textarea {
    flex: 1;
    min-width: 0;
  }

  .el-button {
    margin-left: 0;
  }
}

.cp-safe {
  margin: 0;
}

.cp-tip {
  display: flex;
  flex-wrap: wrap;
  gap: 0 12px;
  justify-content: space-between;
  margin: 0;
  font-size: 12px;
  color: var(--at-faint);
}

.cp-sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
}

@media (max-width: 600px) {
  .cp-row {
    flex-wrap: wrap;
    justify-content: flex-end;

    .el-textarea {
      flex-basis: 100%;
    }
  }

  .cp-key {
    display: none;
  }
}
</style>
