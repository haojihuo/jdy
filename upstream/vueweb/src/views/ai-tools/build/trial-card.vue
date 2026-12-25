<script setup lang="ts">
import { computed, reactive, ref, shallowReactive, watch } from 'vue';
import { ElButton, ElCheckbox, ElImage, ElInput, ElMessage } from 'element-plus';
import type { ExtCard } from '@/service/api/ext-build';
import type { AiToolCheckLevel } from '@/service/api/ai-tools';
import { SAMPLE_MAX_COUNT, useSamplePhotos } from '../shared/sample-image';
import { MISSING_NOTE, RIGHT_PART_TEXT, RIGHT_TEXT } from '../shared/checks';
import PhotoStrip from './photo-strip.vue';
import NoSecret from '../shared/no-secret.vue';
import { type TrialView, costText, isFileInput, isPhotoInput } from './view-model';

/** 试跑：传照片试一次，照片和认出来的放在一起，由人来说对不对。试的结果不会写进任何表单 */
defineOptions({ name: 'ExtTrialCard' });

const props = defineProps<{
  card: ExtCard | null;
  trial: TrialView | null;
  canTry: boolean;
  running: boolean;
  judging: boolean;
  /** 别的一步正在做 */
  busy: boolean;
  /** 刚才没试成的原因 */
  error: string;
  cost: number | null | undefined;
  formName: string;
  /** 刚在对话里发过的照片：先帮忙放上 */
  suggest: string[];
  published: boolean;
}>();
const emit = defineEmits<{ (e: 'try', inputs: Record<string, unknown>): void; (e: 'right'): void; (e: 'wrong', keys: string[]): void; (e: 'edit'): void; (e: 'doubt', on: boolean): void }>();

type PhotoBox = ReturnType<typeof useSamplePhotos>;
const boxes = shallowReactive(new Map<string, PhotoBox>());
const values = reactive<Record<string, string>>({});
const strips: Record<string, InstanceType<typeof PhotoStrip> | null> = {};

const inputs = computed(() => props.card?.inputs ?? []);
const photoInputs = computed(() => inputs.value.filter((p) => isPhotoInput(p.type)));
const textInputs = computed(() => inputs.value.filter((p) => !isPhotoInput(p.type) && !isFileInput(p.type)));
/** 要传文件的（不是照片）这里试不了，到搭建页里试 */
const needsFile = computed(() => inputs.value.some((p) => isFileInput(p.type)));

const limitOf = (type: string) => (type === 'image' ? 1 : SAMPLE_MAX_COUNT);

watch(
  photoInputs,
  (list) => {
    list.forEach((p) => {
      if (!boxes.has(p.key)) boxes.set(p.key, useSamplePhotos(() => limitOf(p.type)));
    });
  },
  { immediate: true },
);

function photosOfKey(key: string) {
  return boxes.get(key)?.photos.value ?? [];
}

function usePhotos(urls: string[]) {
  const first = photoInputs.value[0];
  if (first && urls.length) boxes.get(first.key)?.setUrls(urls.slice(0, limitOf(first.type)));
}

const hasPhoto = () => photoInputs.value.some((p) => photosOfKey(p.key).length > 0);

watch(
  () => [photoInputs.value.map((p) => p.key).join(), props.suggest.join()].join('|'),
  () => {
    if (!hasPhoto()) usePhotos(props.suggest);
  },
  { immediate: true },
);

function onAdd(key: string, type: string, files: File[]) {
  const b = boxes.get(key);
  if (!b) return;
  // 只要一张的：选了新的就换掉旧的
  if (type === 'image' && b.photos.value.length) b.clear();
  const problem = b.add(files);
  if (problem) ElMessage.warning(problem);
}

const uploading = computed(() => photoInputs.value.some((p) => photosOfKey(p.key).some((x) => x.state === 'uploading')));

function missing(): string {
  for (const p of photoInputs.value) {
    const list = photosOfKey(p.key);
    if (list.some((x) => x.state === 'failed')) return '有照片没传上，点照片重传，或者移除它';
    if (p.required !== false && !list.length) return `先放一张「${p.label}」`;
  }
  const empty = textInputs.value.find((p) => p.required && !(values[p.key] ?? '').trim());
  return empty ? `先填「${empty.label}」` : '';
}

function run() {
  if (props.busy || props.running || uploading.value) return;
  const why = missing();
  if (why) {
    ElMessage.warning(why);
    return;
  }
  const out: Record<string, unknown> = {};
  photoInputs.value.forEach((p) => {
    const urls = photosOfKey(p.key).map((x) => x.url);
    if (urls.length) out[p.key] = p.type === 'image' ? urls[0] : urls;
  });
  textInputs.value.forEach((p) => {
    const v = (values[p.key] ?? '').trim();
    if (v) out[p.key] = v;
  });
  emit('try', out);
}

const runText = computed(() => {
  if (uploading.value) return '照片还在传…';
  return `${props.trial ? '再试一次' : '试一次'}（${costText(props.cost)}）`;
});

const someMissing = computed(() => props.trial?.rows.some((r) => r.level === 'missing') === true);

/** 点了「有不对的」：先勾是哪几项 */
const marking = ref(false);
const wrong = ref<string[]>([]);
watch(
  () => props.trial?.runId,
  () => {
    marking.value = false;
    wrong.value = [];
  },
);

function toggleWrong(key: string, on: boolean) {
  wrong.value = on ? [...wrong.value, key] : wrong.value.filter((k) => k !== key);
}

/** 一点「有不对的」就不让发布了；取消才还原 */
function mark(on: boolean) {
  marking.value = on;
  emit('doubt', on);
}

function submitWrong() {
  emit('wrong', wrong.value);
  marking.value = false;
}

const TONE: Record<AiToolCheckLevel, string> = { ok: 'atx-tag--green', unknown: '', review: 'atx-tag--amber', missing: 'tc-red' };

const emptyText = computed(() => (props.card ? '还没试过。放一张照片试一次，结果会和照片放在一起给您对。' : '说明卡写好以后，就可以拿照片来试。'));

function setStrip(key: string, el: unknown) {
  strips[key] = el as InstanceType<typeof PhotoStrip> | null;
}

/** 对话里点「传照片试」「换一张」时，直接打开选照片 */
function pickPhoto() {
  const first = photoInputs.value[0];
  if (first) strips[first.key]?.pick();
}

defineExpose({ pickPhoto, run, usePhotos });
</script>

<template>
  <section class="bp-card" aria-label="试跑结果" :aria-busy="running">
    <header class="bp-card__head">
      <h2 class="bp-card__title">试跑结果</h2>
      <span v-if="trial && !running" class="tc-facts"><span v-for="f in trial.facts" :key="f">{{ f }}</span></span>
    </header>

    <p v-if="running" class="bp-empty" role="status">正在试，请稍等。可以离开这一页，回来还能看到结果。</p>
    <template v-else>
      <p v-if="error || trial?.error" class="tc-note" role="alert">{{ error || trial?.error }}</p>
      <p v-if="!trial" class="bp-empty">{{ emptyText }}</p>
      <template v-else>
        <p v-if="trial.stale" class="tc-note">试过以后内容又改了，这次结果不算数，请再试一次。</p>
        <div v-if="!trial.error" class="tc-body">
          <figure v-if="trial.photos.length" class="tc-photo">
            <ElImage :src="trial.photos[0]" fit="contain" :preview-src-list="trial.photos" preview-teleported alt="试跑用的照片，点开看大图">
              <template #error><span class="tc-photo__gone">照片已过期，看不到了</span></template>
            </ElImage>
            <figcaption>只用来试，不会写进表单</figcaption>
          </figure>
          <div class="tc-main">
            <table class="tc-table">
              <thead>
                <tr>
                  <th v-if="marking" scope="col" class="tc-pick"><span class="tc-sr">哪里不对</span></th>
                  <th scope="col">{{ formName ? `填到${formName}的` : '名称' }}</th>
                  <th scope="col">认出来的</th>
                  <th scope="col"><span class="tc-sr">检查</span></th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="r in trial.rows" :key="r.key">
                  <td v-if="marking" class="tc-pick">
                    <ElCheckbox :model-value="wrong.includes(r.key)" :aria-label="`「${r.label}」不对`" @change="(v: unknown) => toggleWrong(r.key, Boolean(v))" />
                  </td>
                  <td>{{ r.label }}</td>
                  <td class="tc-value" :class="{ 'is-none': !r.value }">{{ r.value || '—' }}</td>
                  <td>
                    <span class="atx-tag tc-tag" :class="TONE[r.level]">{{ r.levelText }}</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
        <ul v-if="trial.warnings.length" class="tc-warn">
          <li v-for="w in trial.warnings" :key="w">{{ w }}</li>
        </ul>
        <footer v-if="!trial.error && !trial.stale && !published" class="tc-foot">
          <span>
            {{ marking ? '勾上不对的，再说说对的应该是什么' : '和照片上的对得上吗？' }}
            <small v-if="someMissing && !marking">{{ MISSING_NOTE }}</small>
          </span>
          <div class="tc-foot__btns">
            <template v-if="marking">
              <ElButton @click="mark(false)">取消</ElButton>
              <ElButton type="primary" :loading="judging" @click="submitWrong">去说哪里不对</ElButton>
            </template>
            <template v-else>
              <ElButton
                :type="trial.verdict === 'wrong' ? undefined : 'primary'"
                plain
                :loading="judging"
                :disabled="busy && !judging"
                :aria-pressed="trial.verdict === 'right'"
                @click="trial.verdict !== 'right' && $emit('right')"
              >
                {{ `${trial.verdict === 'right' ? '✓ ' : ''}${someMissing ? RIGHT_PART_TEXT : RIGHT_TEXT}` }}
              </ElButton>
              <ElButton :type="trial.verdict === 'wrong' ? 'warning' : undefined" plain :disabled="busy" :aria-pressed="trial.verdict === 'wrong'" @click="mark(true)">有不对的</ElButton>
            </template>
          </div>
        </footer>
      </template>
    </template>

    <div v-if="card && !published && !running" class="tc-try">
      <p v-if="needsFile" class="tc-hint">这个要传文件，在这里试不了。请点<button type="button" class="atx-link" @click="$emit('edit')">自己动手改</button>，到「测试」里试。</p>
      <template v-else>
        <div v-for="p in photoInputs" :key="p.key" class="tc-row">
          <span class="tc-row__label">{{ p.label }}</span>
          <PhotoStrip
            :ref="(el) => setStrip(p.key, el)"
            :photos="photosOfKey(p.key)"
            :can-add="p.type === 'image' || photosOfKey(p.key).length < SAMPLE_MAX_COUNT"
            :add-text="p.type === 'image' && photosOfKey(p.key).length ? '换一张' : '选照片'"
            :disabled="busy"
            @add="(files) => onAdd(p.key, p.type, files)"
            @remove="(uid) => boxes.get(p.key)?.remove(uid)"
            @retry="(uid) => boxes.get(p.key)?.upload(uid)"
          />
        </div>
        <label v-for="p in textInputs" :key="p.key" class="tc-row">
          <span class="tc-row__label">{{ p.label }}</span>
          <ElInput v-model="values[p.key]" :type="p.type === 'long_text' ? 'textarea' : 'text'" :rows="2" maxlength="2000" :disabled="busy" />
        </label>
        <NoSecret v-if="textInputs.length" class="tc-safe" />
        <div class="tc-go">
          <span class="tc-hint">{{ photoInputs.length ? 'JPG、PNG、WEBP，单张不超过 10MB。' : '' }}</span>
          <ElButton :type="trial && !trial.stale && !trial.error ? undefined : 'primary'" :disabled="!canTry || busy || uploading" @click="run">{{ runText }}</ElButton>
        </div>
      </template>
    </div>
  </section>
</template>

<style scoped lang="scss">
.tc-facts {
  display: flex;
  flex-wrap: wrap;
  gap: 2px 12px;
  font-size: 13px;
  color: var(--at-muted);
}

.tc-body {
  display: flex;
  gap: 12px;
  align-items: flex-start;
}

.tc-photo {
  flex: 0 0 172px;
  margin: 0;

  .el-image {
    display: block;
    width: 172px;
    height: 120px;
    background: #5a6270;
    border-radius: 8px;
  }

  figcaption {
    margin-top: 4px;
    font-size: 12px;
    color: var(--at-muted);
  }
}

.tc-photo__gone {
  display: flex;
  align-items: center;
  justify-content: center;
  height: 100%;
  font-size: 12px;
  color: #fff;
}

.tc-main {
  flex: 1;
  min-width: 0;
}

.tc-table {
  width: 100%;
  font-size: 13px;
  border-collapse: collapse;

  th {
    padding: 8px 10px;
    font-weight: 500;
    color: var(--at-muted);
    text-align: left;
    background: var(--at-fill);
  }

  td {
    padding: 9px 10px;
    color: var(--at-ink);
    vertical-align: top;
    border-bottom: 1px solid var(--at-line-soft);
  }

  tr:last-child td {
    border-bottom: none;
  }
}

.tc-value {
  overflow-wrap: anywhere;

  &.is-none {
    color: var(--at-faint);
  }
}

.tc-sr {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
}

.tc-note {
  padding: 8px 12px;
  margin: 0 0 12px;
  font-size: 13px;
  color: var(--at-amber);
  background: var(--at-amber-soft);
  border-radius: 8px;
}

.tc-warn {
  padding-left: 18px;
  margin: 8px 0 0;
  font-size: 13px;
  color: var(--at-amber);
}

.tc-foot {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 12px;
  align-items: center;
  justify-content: space-between;
  padding-top: 12px;
  margin-top: 12px;
  color: var(--at-ink);
  border-top: 1px solid var(--at-line-soft);
}

.tc-foot small {
  display: block;
  color: var(--at-muted);
  font-size: 12px;
}

.tc-foot__btns {
  display: flex;
}

.tc-pick {
  width: 32px;
}

.tc-tag {
  height: auto;
  min-height: 22px;
  padding: 3px 8px;
  line-height: 1.35;
  white-space: normal;

  &.tc-red {
    color: #b42318;
    background: #fef0ee;
  }
}

.tc-try {
  display: grid;
  gap: 12px;
  padding-top: 12px;
  margin-top: 12px;
  border-top: 1px solid var(--at-line-soft);
}

.tc-row {
  display: grid;
  gap: 6px;
}

.tc-safe {
  margin: -8px 0 0;
}

.tc-row__label {
  font-size: 13px;
  color: var(--at-muted);
}

.tc-go {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 12px;
  align-items: center;
  justify-content: space-between;
}

.tc-hint {
  margin: 0;
  font-size: 12px;
  color: var(--at-faint);
}

@media (max-width: 600px) {
  .tc-body {
    flex-direction: column;
  }

  .tc-main {
    width: 100%;
  }

  .tc-photo {
    flex-basis: auto;
  }
}
</style>
