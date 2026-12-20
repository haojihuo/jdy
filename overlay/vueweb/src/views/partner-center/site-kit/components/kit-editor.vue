<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElDialog,
  ElDrawer,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElTable,
  ElTableColumn,
  ElTag,
  ElTooltip,
} from 'element-plus';
import type { KitIssue, KitMe, KitPackageDetail, KitReport, KitVersion } from '@/service/api/site-kit';
import {
  OFFICIAL_THEMES,
  THEME_TEXT,
  VERSION_STATUS,
  canResend,
  imageDataUri,
  isBinaryPath,
  kitErrorText,
  marketProductLink,
  needsListing,
  siteKitApi,
  toKitError,
} from '@/service/api/site-kit';
import KitPreviewFrame from './kit-preview-frame.vue';
import { type ListingGate, undeliveredText } from './listing-gate';
import KitIssueList from './kit-issue-list.vue';
import { fmtBytes, fmtTime, groupFiles, langOf, newFilePathError } from './kit-view';

/**
 * 素材编辑器：左文件树 / 中代码 / 右实时预览 + 检查结果。
 * 文本文件在本地改（dirty），「保存」一次性 PUT；预览带上没保存的改动（服务端不落库）。
 * 图片只能经「上传图片」进包，服务端按文件内容认类型（不收 SVG）。
 */
const props = defineProps<{ id: number; me: KitMe | null; gate?: ListingGate | null }>();
const router = useRouter();
const emit = defineEmits<{ close: [] }>();

const pkg = ref<KitPackageDetail | null>(null);
const files = ref<Record<string, string>>({});
/** 本地改动：path → 新内容；null = 删除 */
const dirty = ref<Record<string, string | null>>({});
const current = ref('manifest.json');
const saving = ref(false);

const paths = computed(() => {
  const set = new Set(Object.keys(files.value));
  for (const [p, c] of Object.entries(dirty.value)) {
    if (c === null) set.delete(p);
    else set.add(p);
  }
  return [...set];
});
const groups = computed(() => groupFiles(paths.value));
const isDirty = computed(() => Object.keys(dirty.value).length > 0);
const content = computed<string>({
  get: () => (current.value in dirty.value ? (dirty.value[current.value] ?? '') : (files.value[current.value] ?? '')),
  set: v => {
    if (files.value[current.value] === v) {
      const { [current.value]: _drop, ...rest } = dirty.value;
      dirty.value = rest;
    } else {
      dirty.value = { ...dirty.value, [current.value]: v };
    }
  },
});
const currentIsImage = computed(() => isBinaryPath(current.value));

async function load(): Promise<void> {
  try {
    const p = await siteKitApi.get(props.id);
    pkg.value = p;
    files.value = { ...p.files };
    dirty.value = {};
    if (!paths.value.includes(current.value)) current.value = paths.value[0] || 'manifest.json';
    refreshPreview();
  } catch (e) {
    ElMessage.error(kitErrorText(e));
    emit('close');
  }
}

async function save(): Promise<boolean> {
  if (!pkg.value || !isDirty.value) return true;
  saving.value = true;
  try {
    const r = await siteKitApi.putFiles(pkg.value.id, dirty.value, pkg.value.revision);
    for (const [p, c] of Object.entries(dirty.value)) {
      if (c === null) delete files.value[p];
      else files.value[p] = c;
    }
    dirty.value = {};
    pkg.value = { ...pkg.value, ...r.package, files: files.value };
    ElMessage.success('已保存');
    return true;
  } catch (e) {
    const err = toKitError(e);
    const list = (err.data as { errors?: { path?: string; message: string }[] } | null)?.errors;
    ElMessage.error(list?.length ? list.map(x => `${x.path ?? ''} ${x.message}`).join('；') : kitErrorText(err));
    return false;
  } finally {
    saving.value = false;
  }
}

function confirmLeave(): void {
  if (!isDirty.value) return void emit('close');
  ElMessageBox.confirm('有没保存的改动，确定离开？', '离开编辑器', { type: 'warning' })
    .then(() => emit('close'))
    .catch(() => undefined);
}

// ---------------------------------------------------------------- 新建 / 删除文件
async function addFile(): Promise<void> {
  if (!pkg.value) return;
  let path = '';
  try {
    path = (await ElMessageBox.prompt('文件路径，例如 templates/wide.mustache', '新建文件', { inputPlaceholder: 'templates/xxx.mustache' })).value?.trim() || '';
  } catch {
    return;
  }
  const err = newFilePathError(pkg.value.kind, path);
  if (err) return void ElMessage.warning(err);
  if (paths.value.includes(path)) return void ElMessage.warning('文件已存在');
  dirty.value = { ...dirty.value, [path]: '' };
  current.value = path;
}

function removeFile(path: string): void {
  if (path === 'manifest.json') return void ElMessage.warning('manifest.json 不能删');
  ElMessageBox.confirm(`删除 ${path}？保存后生效。`, '删除文件', { type: 'warning' })
    .then(() => {
      if (path in files.value) dirty.value = { ...dirty.value, [path]: null };
      else {
        const { [path]: _drop, ...rest } = dirty.value;
        dirty.value = rest;
      }
      if (current.value === path) current.value = 'manifest.json';
    })
    .catch(() => undefined);
}

// ---------------------------------------------------------------- 上传图片
const imgInput = ref<HTMLInputElement | null>(null);
const imgDir = ref<'images' | 'screenshots'>('images');

function pickImage(dir: 'images' | 'screenshots'): void {
  imgDir.value = dir;
  imgInput.value?.click();
}

async function onImage(ev: Event): Promise<void> {
  const input = ev.target as HTMLInputElement;
  const f = input.files?.[0];
  input.value = '';
  if (!f || !pkg.value) return;
  if (f.size > 1024 * 1024) return void ElMessage.warning('单张图片不能超过 1MB');
  let name = '';
  try {
    const def = imgDir.value === 'screenshots' ? 'desktop' : f.name.replace(/\.[^.]+$/, '').toLowerCase().replace(/[^a-z0-9_-]/g, '-').replace(/^[^a-z0-9]+/, '').slice(0, 60);
    const tip = imgDir.value === 'screenshots' ? '截图名：desktop（电脑，建议 1280 宽）或 mobile（手机，建议 375 宽）' : '图片名（小写字母、数字、_、-，不带扩展名）';
    name = (await ElMessageBox.prompt(tip, '上传图片', { inputValue: def })).value?.trim() || '';
  } catch {
    return;
  }
  if (!(await save())) return;
  try {
    const r = await siteKitApi.uploadImage(pkg.value.id, f, name, imgDir.value, pkg.value.revision);
    ElMessage.success(`已上传 ${r.path}`);
    await load();
    current.value = r.path;
  } catch (e) {
    const err = toKitError(e);
    const list = (err.data as { errors?: { message: string }[] } | null)?.errors;
    ElMessage.error(list?.[0]?.message || kitErrorText(err));
  }
}

// ---------------------------------------------------------------- 预览
const theme = ref<string>('steady-blue');
const device = ref<'desktop' | 'mobile'>('desktop');
const previewHtml = ref('');
const previewIssues = ref<KitIssue[]>([]);
const previewErrCount = ref(0);
const previewing = ref(false);
let timer: ReturnType<typeof setTimeout> | undefined;
let seq = 0;

const themeOptions = computed(() => {
  if (pkg.value?.kind === 'theme') return ['theme'];
  try {
    const m = JSON.parse(dirty.value['manifest.json'] ?? files.value['manifest.json'] ?? '{}') as { themes?: unknown };
    const list = Array.isArray(m.themes) ? m.themes.filter((t): t is string => (OFFICIAL_THEMES as readonly string[]).includes(String(t))) : [];
    return list.length ? list : [...OFFICIAL_THEMES];
  } catch {
    return [...OFFICIAL_THEMES];
  }
});

async function refreshPreview(): Promise<void> {
  if (!pkg.value) return;
  const my = ++seq;
  previewing.value = true;
  try {
    const t = pkg.value.kind === 'theme' ? undefined : theme.value;
    const r = await siteKitApi.preview(pkg.value.id, t, isDirty.value ? dirty.value : undefined);
    if (my !== seq) return;
    previewIssues.value = [...r.errors, ...r.warnings];
    previewErrCount.value = r.errors.length;
    const key = pkg.value.kind === 'theme' ? 'theme' : theme.value;
    previewHtml.value = r.html[key] ?? '';
  } catch (e) {
    if (my === seq) ElMessage.error(kitErrorText(e));
  } finally {
    if (my === seq) previewing.value = false;
  }
}

watch(dirty, () => {
  clearTimeout(timer);
  timer = setTimeout(refreshPreview, 900);
});
watch(theme, () => refreshPreview());
watch(themeOptions, list => {
  if (!list.includes(theme.value)) theme.value = list[0];
});

// ---------------------------------------------------------------- 检查 / 提交 / 版本
const report = ref<KitReport | null>(null);
const checking = ref(false);
const reportOpen = ref(false);

async function runCheck(): Promise<void> {
  if (!pkg.value || !(await save())) return;
  checking.value = true;
  try {
    report.value = await siteKitApi.validate(pkg.value.id);
    reportOpen.value = true;
  } catch (e) {
    ElMessage.error(kitErrorText(e));
  } finally {
    checking.value = false;
  }
}

const submitOpen = ref(false);
const submitNote = ref('');
const submitting = ref(false);

async function openSubmit(): Promise<void> {
  // F3：开关关 / 没有上架资格时不让提交（提交了也只会「未送达」），原因直接说清楚
  if (props.gate?.blocked) {
    ElMessage.warning(`${props.gate.title}。${props.gate.detail}`);
    return;
  }
  await runCheck();
  if (report.value?.ok) submitOpen.value = true;
}

async function doSubmit(): Promise<void> {
  if (!pkg.value) return;
  submitting.value = true;
  try {
    const v = await siteKitApi.submit(pkg.value.id, submitNote.value.trim());
    submitOpen.value = false;
    reportOpen.value = false;
    submitNote.value = '';
    afterSend(v);
    openVersions();
  } catch (e) {
    const err = toKitError(e);
    if (err.code === 'KIT_CHECK_FAILED' && err.data && report.value) {
      const d = err.data as { errors?: KitIssue[]; warnings?: KitIssue[] };
      report.value = { ...report.value, ok: false, errors: d.errors ?? [], warnings: d.warnings ?? [] };
      reportOpen.value = true;
    }
    ElMessage.error(kitErrorText(err));
  } finally {
    submitting.value = false;
  }
}

/** 提交 / 重新发送之后的提示；NEEDS_LISTING 单独弹框引导去补资料 */
const listingTip = ref<KitVersion | null>(null);

function afterSend(v: KitVersion): void {
  if (needsListing(v)) listingTip.value = v;
  else if (v.status === 'review') ElMessage.success(`已提交审核（${v.installed_key}）`);
  else if (v.status === 'rejected') ElMessage.error(`应用市场未通过：${v.reason || ''}`);
  else if (props.gate?.blocked) ElMessage.warning(`已保存为 ${v.installed_key}，但没有送达应用市场：${props.gate.title}`);
  else ElMessage.warning(`已保存为 ${v.installed_key}，但没有送达应用市场（市场暂时不通或没有上架资格），稍后在「版本」里点「重新发送」`);
}

function goListing(v: KitVersion): void {
  listingTip.value = null;
  if (props.gate?.listingClosed) {
    ElMessage.warning(props.gate.title);
    return;
  }
  router.push(marketProductLink(v));
}

async function resend(v: KitVersion): Promise<void> {
  if (!pkg.value) return;
  try {
    const nv = await siteKitApi.resend(pkg.value.id, v.id);
    afterSend(nv);
    await openVersions();
  } catch (e) {
    ElMessage.error(kitErrorText(e));
  }
}

function marketText(v: KitVersion): string {
  const m = v.market_live || v.market;
  if (!m) return v.status === 'submitted' ? undeliveredText(props.gate ?? null) : '-';
  if (m.status === 'NEEDS_LISTING') return '待补资料';
  const parts = [m.product_code, m.review_status, m.product_status].filter(Boolean);
  return parts.join(' · ') || m.status || '-';
}

const versionsOpen = ref(false);
const versions = ref<KitVersion[]>([]);

async function openVersions(): Promise<void> {
  if (!pkg.value) return;
  versionsOpen.value = true;
  try {
    versions.value = (await siteKitApi.versions(pkg.value.id)).items;
  } catch (e) {
    ElMessage.error(kitErrorText(e));
  }
}

async function exportZip(): Promise<void> {
  if (!pkg.value || !(await save())) return;
  try {
    await siteKitApi.exportZip(pkg.value.id, `${pkg.value.kind}-${pkg.value.key}.zip`);
  } catch (e) {
    ElMessage.error(kitErrorText(e));
  }
}

function jump(issue: KitIssue): void {
  if (issue.file && paths.value.includes(issue.file)) current.value = issue.file;
  reportOpen.value = false;
}

function onKeydown(e: KeyboardEvent): void {
  if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
    e.preventDefault();
    save();
  }
}

function onTab(e: KeyboardEvent): void {
  const ta = e.target as HTMLTextAreaElement;
  const { selectionStart: s, selectionEnd: end } = ta;
  content.value = `${content.value.slice(0, s)}  ${content.value.slice(end)}`;
  requestAnimationFrame(() => ta.setSelectionRange(s + 2, s + 2));
}

onMounted(() => {
  load();
  window.addEventListener('keydown', onKeydown);
});
onBeforeUnmount(() => {
  clearTimeout(timer);
  window.removeEventListener('keydown', onKeydown);
});
</script>

<template>
  <div v-if="pkg" class="kit-editor">
    <div class="bar">
      <ElButton link @click="confirmLeave">← 返回</ElButton>
      <b class="title">{{ pkg.name }}</b>
      <ElTag size="small" type="info">{{ pkg.kind === 'theme' ? '主题' : '区块' }} · {{ pkg.key }}</ElTag>
      <ElTag v-if="isDirty" size="small" type="warning">未保存</ElTag>
      <span class="grow" />
      <ElButton :loading="saving" :disabled="!isDirty" @click="save">保存</ElButton>
      <ElButton :loading="checking" @click="runCheck">检查</ElButton>
      <ElButton @click="exportZip">导出 zip</ElButton>
      <ElButton @click="openVersions">版本</ElButton>
      <ElTooltip v-if="gate?.blocked" :content="gate.detail" placement="bottom">
        <span><ElButton type="primary" disabled>提交上架</ElButton></span>
      </ElTooltip>
      <ElButton v-else type="primary" :loading="checking" @click="openSubmit">提交上架</ElButton>
    </div>

    <ElAlert
      v-if="gate"
      :type="gate.blocked ? 'warning' : 'info'"
      :closable="false"
      show-icon
      :title="gate.title"
      :description="gate.detail"
      style="margin-bottom: 8px"
    />
    <div class="body">
      <!-- 文件树 -->
      <aside class="tree">
        <div v-for="g in groups" :key="g.label" class="grp">
          <div class="grp-hd">
            <span>{{ g.label }}</span>
            <ElButton v-if="g.label === 'images'" link size="small" @click="pickImage('images')">上传</ElButton>
            <ElButton v-if="g.label === 'screenshots'" link size="small" @click="pickImage('screenshots')">上传</ElButton>
            <ElButton v-if="g.label === 'templates' && pkg.kind === 'section'" link size="small" @click="addFile">新建</ElButton>
          </div>
          <div
            v-for="p in g.files"
            :key="p"
            class="file"
            :class="{ on: p === current, dirty: p in dirty }"
            @click="current = p"
          >
            <span class="name">{{ p.includes('/') ? p.split('/').slice(1).join('/') : p }}</span>
            <span class="x" title="删除" @click.stop="removeFile(p)">×</span>
          </div>
        </div>
        <ElButton link size="small" @click="addFile">+ 新建文件</ElButton>
        <input ref="imgInput" type="file" accept="image/png,image/jpeg,image/webp,image/gif" hidden @change="onImage" />
      </aside>

      <!-- 编辑区 -->
      <section class="code">
        <div class="code-hd">
          <span>{{ current }}</span>
          <ElTag v-if="langOf(current)" size="small" type="info">{{ langOf(current) }}</ElTag>
        </div>
        <div v-if="currentIsImage" class="img-view">
          <img :src="imageDataUri(current, content)" alt="" />
          <p>图片只能通过「上传」替换；服务端按文件内容判断类型。</p>
        </div>
        <textarea
          v-else
          v-model="content"
          class="ta"
          spellcheck="false"
          autocomplete="off"
          @keydown.tab.prevent="onTab"
        />
      </section>

      <!-- 预览 -->
      <section class="pv">
        <div class="pv-hd">
          <ElSelect v-if="pkg.kind === 'section'" v-model="theme" size="small" style="width: 120px">
            <ElOption v-for="t in themeOptions" :key="t" :label="THEME_TEXT[t] || t" :value="t" />
          </ElSelect>
          <ElRadioGroup v-model="device" size="small">
            <ElRadioButton value="desktop">电脑</ElRadioButton>
            <ElRadioButton value="mobile">手机</ElRadioButton>
          </ElRadioGroup>
          <ElButton size="small" :loading="previewing" @click="refreshPreview">刷新</ElButton>
        </div>
        <KitPreviewFrame :html="previewHtml" :device="device" :loading="previewing" />
        <KitIssueList v-if="previewIssues.length" :issues="previewIssues" :warn-from="previewErrCount" compact @jump="jump" />
      </section>
    </div>

    <!-- 检查结果 -->
    <ElDrawer v-model="reportOpen" title="检查结果" size="520px">
      <template v-if="report">
        <p>
          <ElTag :type="report.ok ? 'success' : 'danger'">{{ report.ok ? '通过' : '没通过' }}</ElTag>
          <span class="meta">版本 {{ report.version || '-' }} · {{ report.file_count }} 个文件 · {{ fmtBytes(report.bytes) }}</span>
        </p>
        <p v-if="report.installed_key" class="meta">上架后的标识：{{ report.installed_key.replace('<n>', '（提交时编号）') }}</p>
        <div v-if="report.render" class="render">
          <span v-for="(r, t) in report.render" :key="t">
            <ElTag size="small" :type="r.ok ? 'success' : 'danger'">{{ THEME_TEXT[t] || t }} {{ r.ok ? `✓ ${r.ms ?? 0}ms` : '✗' }}</ElTag>
          </span>
        </div>
        <KitIssueList :issues="[...report.errors, ...report.warnings]" :warn-from="report.errors.length" @jump="jump" />
        <div v-if="report.ok" class="ok-tip">检查通过，可以「提交上架」。</div>
      </template>
    </ElDrawer>

    <!-- 提交 -->
    <ElDialog v-model="submitOpen" title="提交上架" width="460px">
      <p>
        将提交 <b>{{ report?.version }}</b> 版本到应用市场审核。提交后包内容冻结；之后的修改需要改大
        <code>manifest.json</code> 的 version 再提交，已购买的客户不会被强制升级。
      </p>
      <ElInput v-model="submitNote" type="textarea" :rows="3" maxlength="500" placeholder="更新说明（可选）" />
      <template #footer>
        <ElButton @click="submitOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="submitting" @click="doSubmit">提交</ElButton>
      </template>
    </ElDialog>

    <!-- 首次提交：市场商品待补资料 -->
    <ElDialog :model-value="Boolean(listingTip)" title="已送到应用市场，还差一步" width="480px" @close="listingTip = null">
      <template v-if="listingTip">
        <p>
          素材包已通过检查并送到应用市场（{{ listingTip.installed_key }}）。这是这个素材第一次上架，市场里的商品还缺资料，
          <b>请去伙伴中心「商品管理」补齐截图和价格后提审</b>，审核结果会自动同步回这里。
        </p>
        <ul v-if="listingTip.market?.blocked?.length" class="blocked">
          <li v-for="(b, i) in listingTip.market.blocked" :key="i">{{ b }}</li>
        </ul>
      </template>
      <template #footer>
        <ElButton @click="listingTip = null">稍后</ElButton>
        <ElButton v-if="listingTip && !gate?.listingClosed" type="primary" @click="goListing(listingTip)">去补齐截图和价格</ElButton>
      </template>
    </ElDialog>

    <!-- 版本 -->
    <ElDrawer v-model="versionsOpen" title="提交过的版本" size="720px">
      <ElAlert
        type="info"
        :closable="false"
        show-icon
        title="官网主题 / 区块请只在素材工具里提交：在应用市场「商品管理」里直接上传包，版本标识会冲突，也不会装进官网渲染器。"
        style="margin-bottom: 8px"
      />
      <ElTable :data="versions" size="small">
        <ElTableColumn prop="version" label="版本" width="80" />
        <ElTableColumn prop="installed_key" label="上架标识" min-width="150" />
        <ElTableColumn label="状态" width="150">
          <template #default="{ row }">
            <ElTag size="small" :type="VERSION_STATUS[row.status as keyof typeof VERSION_STATUS]?.type || 'info'">
              {{ VERSION_STATUS[row.status as keyof typeof VERSION_STATUS]?.text || row.status }}
            </ElTag>
            <div v-if="row.reason" class="reason">{{ row.reason }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="提交时间" width="140">
          <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="应用市场" min-width="150">
          <template #default="{ row }">
            <span class="mk">{{ marketText(row) }}</span>
            <div v-if="row.market_live?.reason" class="reason">{{ row.market_live.reason }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn prop="note" label="说明" min-width="100" show-overflow-tooltip />
        <ElTableColumn label="操作" width="120">
          <template #default="{ row }">
            <ElButton v-if="canResend(row)" link type="primary" :disabled="Boolean(gate?.blocked)" @click="resend(row)">重新发送</ElButton>
            <template v-else-if="!gate?.listingClosed">
              <ElButton v-if="needsListing(row)" link type="warning" @click="goListing(row)">补齐资料</ElButton>
              <ElButton v-else-if="row.market_product_id" link @click="goListing(row)">去商品</ElButton>
            </template>
          </template>
        </ElTableColumn>
      </ElTable>
    </ElDrawer>
  </div>
</template>

<style scoped>
.kit-editor { display: flex; flex-direction: column; height: calc(100vh - 120px); min-height: 560px; background: var(--el-bg-color); border: 1px solid var(--el-border-color-lighter); }
.bar { display: flex; align-items: center; gap: 8px; padding: 8px 12px; border-bottom: 1px solid var(--el-border-color-lighter); }
.bar .title { font-size: 15px; }
.grow { flex: 1; }
.body { flex: 1; display: grid; grid-template-columns: 200px minmax(320px, 1fr) minmax(380px, 1.1fr); min-height: 0; }
.tree { overflow: auto; padding: 8px; border-right: 1px solid var(--el-border-color-lighter); font-size: 13px; }
.grp { margin-bottom: 8px; }
.grp-hd { display: flex; justify-content: space-between; align-items: center; color: var(--el-text-color-secondary); font-size: 12px; }
.file { display: flex; justify-content: space-between; padding: 3px 6px; border-radius: 4px; cursor: pointer; }
.file:hover { background: var(--el-fill-color-light); }
.file.on { background: var(--el-color-primary-light-9); color: var(--el-color-primary); }
.file.dirty .name::after { content: ' •'; color: var(--el-color-warning); }
.file .x { visibility: hidden; color: var(--el-text-color-secondary); }
.file:hover .x { visibility: visible; }
.code { display: flex; flex-direction: column; min-width: 0; border-right: 1px solid var(--el-border-color-lighter); }
.code-hd, .pv-hd { display: flex; align-items: center; gap: 8px; padding: 6px 10px; border-bottom: 1px solid var(--el-border-color-lighter); font-size: 13px; }
.ta { flex: 1; width: 100%; resize: none; border: 0; outline: 0; padding: 10px; font: 13px/1.6 ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; tab-size: 2; background: var(--el-fill-color-blank); color: var(--el-text-color-primary); }
.img-view { padding: 16px; overflow: auto; }
.img-view img { max-width: 100%; border: 1px solid var(--el-border-color-lighter); }
.img-view p { color: var(--el-text-color-secondary); font-size: 12px; }
.pv { display: flex; flex-direction: column; min-width: 0; }
.meta { margin-left: 8px; color: var(--el-text-color-secondary); font-size: 13px; }
.render { display: flex; flex-wrap: wrap; gap: 6px; margin: 8px 0; }
.ok-tip { margin-top: 12px; color: var(--el-color-success); }
.reason { color: var(--el-color-danger); font-size: 12px; }
.mk { font-size: 12px; color: var(--el-text-color-secondary); }
.blocked { margin: 8px 0 0; padding-left: 20px; color: var(--el-color-warning-dark-2); }
</style>
