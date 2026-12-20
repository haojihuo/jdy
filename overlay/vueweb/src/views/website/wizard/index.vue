<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElDialog,
  ElInput,
  ElMessage,
  ElOption,
  ElResult,
  ElSelect,
  ElSkeleton,
  ElTag,
} from 'element-plus';
import { type PreviewResult, extractWebsiteErrorMessage, websiteApi, websiteErrorCode } from '@/service/api/website';
import {
  type AiDraftPlan,
  type AiDraftState,
  type AiOptions,
  applyAiPlan,
  fetchAiDraft,
  fetchAiOptions,
  startAiDraft,
  uploadWizardAsset,
} from '@/service/api/website-ai';
import { handleBillingError } from '@/components/billing/billing-guard';
import PreviewFrame from '../components/preview-frame.vue';
import { useWebsite } from '../components/use-website';
import { WEBSITE_ROUTES } from '../components/website-view';
import PlanThumb from './plan-thumb.vue';
import { emptyWizardForm, toDraftInput, wizardProblem } from './wizard-model';

/**
 * 企业官网 S4：开通向导（原型画面①）。左边填公司信息 → AI 生成 3 套方案（同样的内容、不同主题和首页组合）
 * → 右边看进度、三套缩略图并排 → 选一套写进站点（没开通就开通）→ 进页面编辑。
 * 起稿每次 30 AI 点，失败（含退回行业默认方案）不扣；点数不够弹统一的额度对话框。
 */
defineOptions({ name: 'WebsiteWizard' });

const router = useRouter();
const { refresh } = useWebsite();

const options = ref<AiOptions | null>(null);
const optionsError = ref('');
const form = reactive(emptyWizardForm());
const formError = ref('');

const logoFile = ref<File | null>(null);
const photoFiles = ref<File[]>([]);
const MAX_PHOTOS = 6;
const MAX_BYTES = 10 * 1024 * 1024;

const draft = ref<AiDraftState | null>(null);
const running = ref(false);
const round = ref(1);
const picked = ref(0);
const applying = ref(false);
let timer: ReturnType<typeof setTimeout> | null = null;
let pollUntil = 0;
let alive = true;

const plans = computed<AiDraftPlan[]>(() => draft.value?.plans || []);
const draftPoints = computed(() => options.value?.points.draft ?? 30);

onMounted(async () => {
  try {
    options.value = await fetchAiOptions();
    const first = options.value.industries[0];
    if (first && !form.industry) pickIndustry(first.key);
  } catch (e) {
    if (!handleBillingError(e)) optionsError.value = extractWebsiteErrorMessage(e, '向导加载失败，请稍后再试');
  }
});

onBeforeUnmount(() => {
  alive = false;
  if (timer) clearTimeout(timer);
});

function pickIndustry(key: string): void {
  form.industry = key;
  const ind = options.value?.industries.find((i) => i.key === key);
  if (ind) {
    form.columns = [...ind.default_columns];
    if (ind.style && options.value?.styles.some((s) => s.key === ind.style)) form.style = ind.style;
  }
}

function toggleColumn(key: string): void {
  const i = form.columns.indexOf(key);
  if (i >= 0) form.columns.splice(i, 1);
  else form.columns.push(key);
}

function pickFiles(ev: Event, kind: 'logo' | 'photo'): void {
  const input = ev.target as HTMLInputElement;
  const files = Array.from(input.files || []);
  input.value = '';
  const ok = files.filter((f) => /^image\/(png|jpe?g|webp|gif)$/.test(f.type) && f.size <= MAX_BYTES);
  if (ok.length < files.length) ElMessage.warning('只支持 png / jpg / webp / gif 图片，每张不超过 10MB');
  if (kind === 'logo') logoFile.value = ok[0] || logoFile.value;
  else photoFiles.value = [...photoFiles.value, ...ok].slice(0, MAX_PHOTOS);
}

function removePhoto(i: number): void {
  photoFiles.value.splice(i, 1);
}

/** 素材先传到站点素材库（S1），拿 asset:<id> 给 AI；传不上就不带素材继续 */
async function uploadAssets(): Promise<{ kind: 'logo' | 'photo'; url: string }[]> {
  const out: { kind: 'logo' | 'photo'; url: string }[] = [];
  const jobs: { kind: 'logo' | 'photo'; file: File }[] = [
    ...(logoFile.value ? [{ kind: 'logo' as const, file: logoFile.value }] : []),
    ...photoFiles.value.map((file) => ({ kind: 'photo' as const, file })),
  ];
  for (const job of jobs) {
    try {
      out.push({ kind: job.kind, url: await uploadWizardAsset(job.file) });
    } catch (e) {
      if (handleBillingError(e)) throw e;
      ElMessage.warning(`「${job.file.name}」没传上，先不用它：${extractWebsiteErrorMessage(e, '上传失败')}`);
    }
  }
  return out;
}

async function generate(again = false): Promise<void> {
  formError.value = wizardProblem(form);
  if (formError.value) return;
  if (running.value) return;
  running.value = true;
  if (again) round.value += 1;
  picked.value = 0;
  draft.value = { id: '', status: 'running', steps: [{ key: 'prepare', label: '准备素材与公司信息', state: 'run' }] };
  try {
    const assets = await uploadAssets();
    const started = await startAiDraft(toDraftInput(form, assets, round.value));
    draft.value = started;
    if (started.status === 'running') {
      pollUntil = Date.now() + 6 * 60_000;
      schedulePoll(started.id);
    } else {
      running.value = false;
    }
  } catch (e) {
    running.value = false;
    draft.value = null;
    if (handleBillingError(e)) return;
    const code = websiteErrorCode(e);
    const msg = extractWebsiteErrorMessage(e, '生成没成功，请稍后再试');
    if (code === 'SITE_AI_REFERENCE_REJECTED') formError.value = msg;
    else ElMessage.error(msg);
  }
}

function schedulePoll(id: string): void {
  if (timer) clearTimeout(timer);
  timer = setTimeout(() => poll(id), 2000);
}

async function poll(id: string): Promise<void> {
  if (!alive) return;
  try {
    const s = await fetchAiDraft(id);
    draft.value = s;
    if (s.status === 'running') {
      if (Date.now() < pollUntil) schedulePoll(id);
      else {
        running.value = false;
        ElMessage.error('生成时间太长了，请稍后重试（没有生成出结果不扣点）');
      }
      return;
    }
    running.value = false;
    if (s.status === 'failed') ElMessage.error(s.error || '生成没成功，请稍后再试');
  } catch (e) {
    // 网络抖动：继续问，到时间为止
    if (Date.now() < pollUntil && alive) schedulePoll(id);
    else {
      running.value = false;
      ElMessage.error(extractWebsiteErrorMessage(e, '查询生成进度失败'));
    }
  }
}

const stepIcon: Record<string, string> = { wait: '○', run: '…', done: '✓', skip: '–', fail: '✕' };

// ---------------------------------------------------------------- 预览

const previewOpen = ref(false);
const previewPlan = ref<AiDraftPlan | null>(null);
const previewResult = ref<PreviewResult | null>(null);
const previewLoading = ref(false);
const previewError = ref('');

async function openPreview(p: AiDraftPlan): Promise<void> {
  previewPlan.value = p;
  previewOpen.value = true;
  previewResult.value = null;
  previewError.value = '';
  previewLoading.value = true;
  try {
    const api = await websiteApi();
    previewResult.value = await api.preview({ page: 'home', config: p.config });
  } catch {
    // 还没开通站点时 S1 预览接口不可用：用缩略图放大代替
    previewError.value = 'unavailable';
  } finally {
    previewLoading.value = false;
  }
}

// ---------------------------------------------------------------- 选定

async function usePlan(): Promise<void> {
  const p = plans.value[picked.value];
  if (!p || applying.value) return;
  applying.value = true;
  try {
    await applyAiPlan(p.config);
    await refresh(true);
    ElMessage.success(`已用「${p.name}」建好官网草稿，接着可以逐块调整`);
    router.push({ name: WEBSITE_ROUTES.editor as never }).catch(() => undefined);
  } catch (e) {
    if (!handleBillingError(e)) ElMessage.error(extractWebsiteErrorMessage(e, '保存方案没成功，请稍后再试'));
  } finally {
    applying.value = false;
  }
}
</script>

<template>
  <div class="wz">
    <div class="wz-head">
      <h2>创建官网</h2>
      <ElTag type="primary" effect="plain" size="small">每个企业 1 个官网</ElTag>
      <span class="flex-1" />
      <span class="wz-muted">本次起稿约消耗 {{ draftPoints }} AI 点（没生成出 AI 方案不扣）</span>
    </div>

    <ElResult v-if="optionsError" icon="warning" title="向导暂时打不开" :sub-title="optionsError" />
    <ElResult v-else-if="options && !options.enabled" icon="info" title="AI 起稿暂不可用" sub-title="平台暂时关闭了 AI 起稿，可以先到「页面编辑」手动搭建官网。">
      <template #extra>
        <ElButton type="primary" @click="router.push({ name: WEBSITE_ROUTES.editor as never })">去页面编辑</ElButton>
      </template>
    </ElResult>
    <div v-else-if="!options" class="wz-body p-20px"><ElSkeleton :rows="8" animated /></div>

    <div v-else class="wz-body">
      <!-- 左：公司信息 -->
      <div class="wz-l">
        <ElAlert v-if="!options.model_ready" type="info" :closable="false" show-icon class="mb-12px" title="AI 模型暂时不可用：会先给出行业默认方案（不扣点），之后可以再生成。" />
        <div class="wz-f">
          <label>公司名称 <i>*</i></label>
          <ElInput v-model="form.company" maxlength="40" placeholder="例如：天津海川安全卫生评价有限公司" />
        </div>
        <div class="wz-f">
          <label>行业 <i>*</i></label>
          <ElSelect :model-value="form.industry" class="w-full" @update:model-value="pickIndustry">
            <ElOption v-for="ind in options.industries" :key="ind.key" :label="ind.name" :value="ind.key" />
          </ElSelect>
        </div>
        <div class="wz-f">
          <label>主营业务（几句话就行）</label>
          <ElInput v-model="form.business" type="textarea" :rows="3" maxlength="500" show-word-limit placeholder="做什么、服务哪些客户、有什么特点" />
        </div>
        <div class="wz-f wz-two">
          <div>
            <label>所在城市</label>
            <ElInput v-model="form.city" maxlength="20" placeholder="天津" />
          </div>
          <div>
            <label>联系电话</label>
            <ElInput v-model="form.phone" maxlength="30" placeholder="022-0000 0000" />
          </div>
        </div>
        <div class="wz-f wz-two">
          <div>
            <label>地址（可选）</label>
            <ElInput v-model="form.address" maxlength="100" />
          </div>
          <div>
            <label>邮箱（可选）</label>
            <ElInput v-model="form.email" maxlength="60" />
          </div>
        </div>
        <div class="wz-f">
          <label>风格偏好</label>
          <div class="wz-chips">
            <span v-for="s in options.styles" :key="s.key" class="wz-chip" :class="{ on: form.style === s.key }" @click="form.style = s.key">{{ s.label }}</span>
          </div>
        </div>
        <div class="wz-f">
          <label>需要哪些栏目（已按行业预选）</label>
          <div class="wz-chips">
            <span v-for="c in options.columns" :key="c.key" class="wz-chip" :class="{ on: form.columns.includes(c.key) }" @click="toggleColumn(c.key)">{{ c.label }}</span>
          </div>
        </div>
        <div v-if="options.reference_enabled" class="wz-f">
          <label>参考网站（可选，只参考栏目结构，不复制文字图片）</label>
          <ElInput v-model="form.referenceUrl" maxlength="500" placeholder="https://" />
        </div>
        <div class="wz-f">
          <label>Logo 与现场照片（可选）</label>
          <div class="wz-files">
            <label class="wz-pick">
              <input type="file" accept="image/png,image/jpeg,image/webp,image/gif" hidden @change="pickFiles($event, 'logo')" />
              {{ logoFile ? `Logo：${logoFile.name}` : '选 Logo' }}
            </label>
            <label v-if="photoFiles.length < MAX_PHOTOS" class="wz-pick">
              <input type="file" accept="image/png,image/jpeg,image/webp,image/gif" multiple hidden @change="pickFiles($event, 'photo')" />
              加现场照片（{{ photoFiles.length }}/{{ MAX_PHOTOS }}）
            </label>
          </div>
          <div v-if="photoFiles.length" class="wz-file-list">
            <ElTag v-for="(f, i) in photoFiles" :key="f.name + i" closable size="small" @close="removePhoto(i)">{{ f.name }}</ElTag>
          </div>
        </div>
        <ElAlert v-if="formError" type="error" :closable="false" :title="formError" class="mb-10px" />
        <ElButton class="wz-go" :loading="running" @click="generate(plans.length > 0)">
          ✦ {{ plans.length ? '重新生成 3 套方案' : '生成 3 套方案' }}
        </ElButton>
      </div>

      <!-- 右：进度与方案 -->
      <div class="wz-r">
        <div v-if="!draft" class="wz-empty">
          <p>左边填好公司信息，AI 会生成 3 套方案：同样的内容，不同的主题和首页组合。</p>
          <p class="wz-muted">AI 只决定用哪些区块、什么顺序、写什么文案，不写代码；生成后每一块都能再改。</p>
        </div>
        <template v-else>
          <div class="wz-log">
            <div v-for="s in draft.steps" :key="s.key" class="wz-step" :class="s.state">
              <b>{{ stepIcon[s.state] || '·' }}</b> {{ s.label }}<span v-if="s.note" class="wz-muted">（{{ s.note }}）</span>
            </div>
            <template v-if="draft.status === 'done' && draft.summary">
              <div class="wz-step done">
                <b>✓</b> 已生成导航：{{ draft.summary.nav.join(' / ') }}
              </div>
              <div class="wz-step done">
                <b>✓</b> 已生成首页 {{ draft.summary.home_sections }} 个区块、{{ draft.summary.pages }} 个页面、文案 {{ draft.summary.chars.toLocaleString() }} 字{{ draft.summary.seo ? '、SEO 标题与描述' : '' }}
              </div>
              <div class="wz-step" :class="draft.charged_points ? 'done' : 'skip'">
                <b>{{ draft.charged_points ? '✓' : '–' }}</b>
                {{ draft.charged_points ? `本次消耗 ${draft.charged_points} AI 点` : '本次没有生成出 AI 方案，不扣点' }}
              </div>
            </template>
          </div>
          <ElAlert v-for="(w, i) in draft.warnings || []" :key="i" type="warning" :closable="false" :title="w" class="mt-8px" />

          <div v-if="draft.status === 'running'" class="wz-plans">
            <div v-for="k in 3" :key="k" class="wz-plan skeleton"><ElSkeleton :rows="5" animated /></div>
          </div>
          <div v-else-if="plans.length" class="wz-plans">
            <div v-for="(p, i) in plans" :key="p.key" class="wz-plan" :class="{ on: picked === i }" @click="picked = i">
              <PlanThumb :config="p.config" :scale="0.27" :height="250" />
              <div class="wz-pi">
                <h5>
                  {{ p.name }}
                  <ElTag v-if="i === 0" type="success" size="small">推荐</ElTag>
                  <ElTag v-if="p.source === 'fallback'" type="info" size="small">行业默认</ElTag>
                </h5>
                <span class="wz-muted">{{ p.summary }}</span>
                <ElButton link type="primary" size="small" @click.stop="openPreview(p)">预览</ElButton>
              </div>
            </div>
          </div>

          <div v-if="plans.length && draft.status === 'done'" class="wz-actions">
            <ElButton :disabled="running" @click="generate(true)">都不满意，换一批</ElButton>
            <ElButton type="primary" :loading="applying" @click="usePlan">用{{ plans[picked]?.name.split('·')[0] || '这套方案' }}开始编辑 →</ElButton>
          </div>
        </template>
      </div>
    </div>

    <ElDialog v-model="previewOpen" :title="previewPlan ? `预览 · ${previewPlan.name}` : '预览'" width="1100px" top="4vh" append-to-body destroy-on-close>
      <div class="wz-preview">
        <PreviewFrame v-if="!previewError" :result="previewResult" :loading="previewLoading" device="pc" />
        <PlanThumb v-else-if="previewPlan" :config="previewPlan.config" :scale="1" :height="640" class="wz-preview-thumb" />
      </div>
      <template #footer>
        <span v-if="previewError" class="wz-muted mr-12px">站点还没开通，先看示意图；开通后在编辑器里看真实效果。</span>
        <ElButton @click="previewOpen = false">关闭</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
.wz {
  display: flex;
  flex-direction: column;
  height: 100%;
  min-height: 0;
  background: var(--el-bg-color);
}
.wz-head {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 14px 20px;
  border-bottom: 1px solid var(--el-border-color-lighter);
  h2 {
    font-size: 16px;
    font-weight: 600;
    margin: 0;
  }
}
.flex-1 {
  flex: 1;
}
.wz-muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}
.wz-body {
  display: flex;
  flex: 1;
  min-height: 0;
}
.wz-l {
  width: 380px;
  flex-shrink: 0;
  padding: 16px 20px;
  overflow-y: auto;
  border-right: 1px solid var(--el-border-color-lighter);
}
.wz-r {
  flex: 1;
  min-width: 0;
  padding: 16px 20px;
  overflow-y: auto;
  background: var(--el-fill-color-lighter);
}
.wz-f {
  margin-bottom: 14px;
  label {
    display: block;
    font-size: 13px;
    color: var(--el-text-color-regular);
    margin-bottom: 6px;
    i {
      color: var(--el-color-danger);
      font-style: normal;
    }
  }
}
.wz-two {
  display: flex;
  gap: 10px;
  > div {
    flex: 1;
  }
}
.wz-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}
.wz-chip {
  border: 1px solid var(--el-border-color);
  border-radius: 16px;
  padding: 3px 13px;
  font-size: 13px;
  cursor: pointer;
  user-select: none;
  &.on {
    border-color: var(--el-color-primary);
    color: var(--el-color-primary);
    background: var(--el-color-primary-light-9);
  }
}
.wz-files {
  display: flex;
  gap: 8px;
  flex-wrap: wrap;
}
.wz-pick {
  display: inline-block !important;
  border: 1px dashed var(--el-border-color);
  border-radius: 6px;
  padding: 5px 12px;
  cursor: pointer;
  font-size: 13px;
  margin: 0 !important;
}
.wz-file-list {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-top: 8px;
}
.wz-go {
  width: 100%;
  height: 40px;
  border: 0;
  color: #fff;
  background: linear-gradient(90deg, #7b5cff, #3370ff);
  &:hover,
  &:focus {
    color: #fff;
    opacity: 0.92;
  }
}
.wz-empty {
  padding: 60px 20px;
  text-align: center;
  line-height: 2;
}
.wz-log {
  background: var(--el-bg-color);
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  padding: 10px 14px;
  font-size: 13px;
  line-height: 1.9;
}
.wz-step {
  b {
    display: inline-block;
    width: 16px;
    color: var(--el-text-color-placeholder);
  }
  &.done b {
    color: var(--el-color-success);
  }
  &.run b {
    color: var(--el-color-primary);
  }
  &.fail b {
    color: var(--el-color-danger);
  }
}
.wz-plans {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 14px;
  margin-top: 14px;
}
.wz-plan {
  background: var(--el-bg-color);
  border: 2px solid transparent;
  border-radius: 10px;
  padding: 8px;
  cursor: pointer;
  box-shadow: 0 1px 6px rgba(0, 0, 0, 0.06);
  &.on {
    border-color: var(--el-color-primary);
  }
  &.skeleton {
    min-height: 300px;
    cursor: default;
  }
}
.wz-pi {
  padding: 8px 4px 2px;
  h5 {
    margin: 0 0 4px;
    font-size: 14px;
    display: flex;
    align-items: center;
    gap: 6px;
  }
}
.wz-actions {
  text-align: right;
  margin-top: 18px;
}
.wz-preview {
  height: 70vh;
  display: flex;
  flex-direction: column;
}
.wz-preview-thumb {
  overflow-y: auto;
}
</style>
