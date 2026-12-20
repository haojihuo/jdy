<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDialog,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElRadioButton,
  ElRadioGroup,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import {
  type PreviewResult,
  type PublishCheckResult,
  type VersionDto,
  extractWebsiteErrorMessage,
  websiteApi,
} from '@/service/api/website';
import SiteGate from '../components/site-gate.vue';
import PreviewFrame from '../components/preview-frame.vue';
import { markPublished, useWebsite } from '../components/use-website';
import {
  WEBSITE_ROUTES,
  canRollbackTo,
  countSampleImages,
  formatTime,
  icpError,
  navDeadPages,
  previewUrlForSlug,
  reasonError,
  siteStatus,
  slugError,
  versionStatus,
} from '../components/website-view';

/**
 * 企业官网 S3：发布与版本（原型画面⑤）。
 *   访问地址（H1：开发服是路径模式 /site/<slug>/）与 slug 修改（旧地址 301 一个月）、撤回上线；
 *   发布前检查（S1 GET /publish/check + 前端补充：ICP、示例图、SEO、导航死链）、发布（备注）；
 *   版本记录：预览任一版本、回滚到历史版本（写原因）。
 */
defineOptions({ name: 'WebsitePublish' });

const router = useRouter();
const { state, refresh, applyWrite, pageKeys } = useWebsite();

const status = computed(() => siteStatus(state.site));

// ------------------------------------------------------------------ 检查

const check = ref<PublishCheckResult | null>(null);
const checking = ref(false);
const checkError = ref('');

interface CheckRow {
  title: string;
  level: 'pass' | 'warn' | 'fail';
  message: string;
  fix?: string;
}

const localRows = computed<CheckRow[]>(() => {
  const c = state.config;
  if (!c) return [];
  const rows: CheckRow[] = [];
  const icp = icpError(c.info.icp);
  rows.push({ title: 'ICP 备案号已填写', level: c.info.icp.trim() ? (icp ? 'warn' : 'pass') : 'fail', message: c.info.icp.trim() ? icp || c.info.icp : '没填，不能发布', fix: WEBSITE_ROUTES.settings });
  const samples = countSampleImages({ pages: c.pages, header: c.header, footer: c.footer, brand: c.brand });
  rows.push({ title: '图片都已换成自有图片', level: samples ? 'warn' : 'pass', message: samples ? `还有 ${samples} 张平台示例图` : '通过', fix: WEBSITE_ROUTES.editor });
  const seoOk = Boolean(c.seo.title.trim() && c.seo.description.trim());
  rows.push({ title: 'SEO 标题与描述', level: seoOk ? 'pass' : 'warn', message: seoOk ? '已填写' : '建议填写，搜索引擎更容易收录', fix: WEBSITE_ROUTES.settings });
  const dead = navDeadPages(c.nav, pageKeys.value);
  rows.push({ title: '导航链接有效', level: dead.length ? 'warn' : 'pass', message: dead.length ? `指向已删除页面：${dead.join('、')}` : '通过', fix: WEBSITE_ROUTES.settings });
  const usesLead = c.pages.some((p) => p.visible && p.sections.some((s) => s.visible && s.type === 'lead_form'));
  if (usesLead) {
    rows.push({ title: '留言表单已关联到企业表单', level: c.lead_form ? 'pass' : 'fail', message: c.lead_form ? '已关联' : '页面里有留言区块，但没绑定接收表单', fix: WEBSITE_ROUTES.settings });
  }
  return rows;
});

// 服务端的 message 已是中文，放在标题里；code（required、invalid 这类）是给程序看的英文代码，不显示（RT3 第三轮，OB 交接单第十四节）
const serverRows = computed<CheckRow[]>(() =>
  (check.value?.problems || []).map((p) => ({ title: p.message || '有一项没通过，请按「去处理」检查', level: p.level === 'warn' ? 'warn' : 'fail', message: '', fix: fixRouteFor(p.path || '') })),
);

/** 服务端说的为准：同一件事本地也报了（ICP / 留言），只留服务端那条 */
const rows = computed<CheckRow[]>(() => {
  const codes = (check.value?.problems || []).map((p) => `${p.code} ${p.path || ''}`).join(' ');
  const local = localRows.value.filter((r) => {
    if (r.title.startsWith('ICP') && /icp/i.test(codes)) return false;
    if (r.title.startsWith('留言') && /lead/i.test(codes)) return false;
    return true;
  });
  return [...serverRows.value, ...local];
});
const blocked = computed(() => rows.value.some((r) => r.level === 'fail') || (check.value ? !check.value.ok : false));

function fixRouteFor(path: string): string {
  if (/^(info|nav|seo|analytics|lead_form)/.test(path)) return WEBSITE_ROUTES.settings;
  if (/^(theme|brand)/.test(path)) return WEBSITE_ROUTES.style;
  if (/^pages|^header|^footer/.test(path)) return WEBSITE_ROUTES.editor;
  return '';
}

async function runCheck(): Promise<void> {
  checking.value = true;
  checkError.value = '';
  try {
    const api = await websiteApi();
    check.value = await api.publishCheck();
  } catch (error) {
    checkError.value = extractWebsiteErrorMessage(error, '发布前检查失败');
  } finally {
    checking.value = false;
  }
}

// ------------------------------------------------------------------ 版本

const versions = ref<VersionDto[]>([]);
const versionsLoading = ref(false);
async function loadVersions(): Promise<void> {
  versionsLoading.value = true;
  try {
    const api = await websiteApi();
    versions.value = await api.versions();
  } catch (error) {
    ElMessage.error(extractWebsiteErrorMessage(error, '版本记录加载失败'));
  } finally {
    versionsLoading.value = false;
  }
}

watch(
  () => state.phase,
  (phase) => {
    if (phase === 'ready') {
      runCheck();
      loadVersions();
    }
  },
  { immediate: true },
);

// ------------------------------------------------------------------ 发布 / 撤回

const publishVisible = ref(false);
const note = ref('');
const publishing = ref(false);

async function openPublish(): Promise<void> {
  await runCheck();
  if (blocked.value) {
    ElMessage.warning('发布前检查还有必须处理的问题');
    return;
  }
  note.value = '';
  publishVisible.value = true;
}

async function doPublish(): Promise<void> {
  if (Array.from(note.value).length > 200) {
    ElMessage.warning('说明最多 200 字');
    return;
  }
  publishing.value = true;
  try {
    const api = await websiteApi();
    const v = await api.publish(note.value.trim());
    publishVisible.value = false;
    markPublished();
    if (v && v.status === 'pending_review') ElMessage.info(`已提交 v${v.version}，等平台内容审核通过后自动上线`);
    else ElMessage.success(v ? `v${v.version} 已发布上线` : '已发布');
    await Promise.all([refresh(true), loadVersions(), runCheck()]);
  } catch (error) {
    ElMessage.error(extractWebsiteErrorMessage(error, '发布失败'));
    runCheck();
  } finally {
    publishing.value = false;
  }
}

async function unpublish(): Promise<void> {
  try {
    await ElMessageBox.confirm('撤回后访客打开官网地址会看到「网站暂未开放」，内容和版本都保留，随时可以重新发布。确定撤回？', '撤回上线', {
      type: 'warning',
      confirmButtonText: '撤回',
      cancelButtonText: '取消',
    });
  } catch {
    return;
  }
  try {
    const api = await websiteApi();
    await api.unpublish();
    ElMessage.success('已撤回');
    await Promise.all([refresh(true), loadVersions()]);
  } catch (error) {
    ElMessage.error(extractWebsiteErrorMessage(error, '撤回失败'));
  }
}

// ------------------------------------------------------------------ 回滚 / 版本预览

const rollbackTarget = ref<VersionDto | null>(null);
const rollbackReason = ref('');
const rollingBack = ref(false);
const rollbackErr = computed(() => (rollbackReason.value ? reasonError(rollbackReason.value) : ''));

function openRollback(v: VersionDto): void {
  rollbackTarget.value = v;
  rollbackReason.value = '';
}
async function doRollback(): Promise<void> {
  const v = rollbackTarget.value;
  if (!v) return;
  const e = reasonError(rollbackReason.value);
  if (e) {
    ElMessage.warning(e);
    return;
  }
  rollingBack.value = true;
  try {
    const api = await websiteApi();
    await api.rollback(v.version, rollbackReason.value.trim());
    rollbackTarget.value = null;
    markPublished();
    ElMessage.success(`已回滚到 v${v.version}，线上立即生效`);
    await Promise.all([refresh(true), loadVersions()]);
  } catch (error) {
    ElMessage.error(extractWebsiteErrorMessage(error, '回滚失败'));
  } finally {
    rollingBack.value = false;
  }
}

const viewVisible = ref(false);
const viewVersion = ref<VersionDto | null>(null);
const viewPage = ref('home');
const viewDevice = ref<'pc' | 'mobile'>('pc');
const viewResult = ref<PreviewResult | null>(null);
const viewLoading = ref(false);
const viewError = ref('');
const viewPages = computed(() => viewVersion.value?.config?.pages.map((p) => ({ key: p.key, title: p.title })) || []);

async function openView(v: VersionDto): Promise<void> {
  viewVisible.value = true;
  viewVersion.value = null;
  viewResult.value = null;
  viewError.value = '';
  viewPage.value = 'home';
  viewLoading.value = true;
  try {
    const api = await websiteApi();
    viewVersion.value = await api.version(v.version);
    await renderView();
  } catch (error) {
    viewError.value = extractWebsiteErrorMessage(error, '版本加载失败');
    viewLoading.value = false;
  }
}
async function renderView(): Promise<void> {
  const cfg = viewVersion.value?.config;
  if (!cfg) {
    viewError.value = '这个版本没有可预览的快照';
    viewLoading.value = false;
    return;
  }
  viewLoading.value = true;
  try {
    const api = await websiteApi();
    viewResult.value = await api.preview({ page: viewPage.value, config: cfg });
    viewError.value = '';
  } catch (error) {
    viewError.value = `预览失败：${extractWebsiteErrorMessage(error)}`;
  } finally {
    viewLoading.value = false;
  }
}
watch(viewPage, () => {
  if (viewVisible.value && viewVersion.value) renderView();
});

// ------------------------------------------------------------------ slug

const slugEditing = ref(false);
const newSlug = ref('');
const slugChecking = ref(false);
const slugRemote = ref<{ slug: string; ok: boolean; reason: string } | null>(null);
const slugLocalErr = computed(() => slugError(newSlug.value));
const slugPreview = computed(() => previewUrlForSlug(state.site?.url || null, state.site?.slug || '', newSlug.value.trim()));

function startSlug(): void {
  newSlug.value = state.site?.slug || '';
  slugRemote.value = null;
  slugEditing.value = true;
}
async function checkSlug(): Promise<boolean> {
  const s = newSlug.value.trim();
  if (slugLocalErr.value || s === state.site?.slug) return false;
  slugChecking.value = true;
  try {
    const api = await websiteApi();
    const r = await api.checkSlug(s);
    slugRemote.value = { slug: s, ok: r.available, reason: r.reason || (r.available ? '' : '不可用') };
    return r.available;
  } catch (error) {
    slugRemote.value = { slug: s, ok: false, reason: extractWebsiteErrorMessage(error) };
    return false;
  } finally {
    slugChecking.value = false;
  }
}
async function saveSlug(): Promise<void> {
  const s = newSlug.value.trim();
  if (!(await checkSlug())) return;
  try {
    await ElMessageBox.confirm(
      `访问地址改成「${s}」后，旧地址会自动跳转到新地址一个月，之后失效；旧名字一个月内别人也用不了。已经发出去的链接、二维码请尽快更新。`,
      '修改访问地址',
      { type: 'warning', confirmButtonText: '确认修改', cancelButtonText: '取消' },
    );
  } catch {
    return;
  }
  try {
    const api = await websiteApi();
    applyWrite(await api.changeSlug(s));
    slugEditing.value = false;
    ElMessage.success('访问地址已修改');
    await refresh(true);
  } catch (error) {
    ElMessage.error(extractWebsiteErrorMessage(error, '修改失败'));
  }
}

async function copyUrl(): Promise<void> {
  const url = state.site?.url;
  if (!url) return;
  try {
    await navigator.clipboard.writeText(url);
    ElMessage.success('已复制');
  } catch {
    ElMessage.info(url);
  }
}

function go(name: string): void {
  if (name) router.push({ name: name as never }).catch(() => undefined);
}
</script>

<template>
  <SiteGate title="发布与版本">
    <template #tags>
      <ElTag :type="status.type" size="small">{{ status.text }}</ElTag>
    </template>
    <template #actions>
      <ElButton v-if="state.site && state.site.status === 'published'" @click="unpublish">撤回上线</ElButton>
      <ElButton type="primary" :loading="checking" :disabled="!!state.site?.offline" @click="openPublish">发布当前修改</ElButton>
    </template>

    <div class="pb">
      <ElCard shadow="never">
        <template #header><b>访问地址</b></template>
        <div v-if="state.site" class="pb-addr">
          <div class="pb-url">
            <a v-if="state.site.url && state.site.status === 'published' && !state.site.offline" :href="state.site.url" target="_blank" rel="noopener noreferrer">{{ state.site.url }}</a>
            <span v-else>{{ state.site.url || '—' }}</span>
            <ElButton size="small" text @click="copyUrl">复制</ElButton>
          </div>
          <p class="pb-muted">
            {{ state.site.status === 'published' ? '已上线，访客现在能打开。' : '还没上线：发布后这个地址才能访问。' }}
            当前只提供平台地址，绑定自有域名在二期开放。
          </p>
          <template v-if="!slugEditing">
            <div class="pb-slug">
              地址标识：<code>{{ state.site.slug }}</code>
              <ElButton size="small" text type="primary" :disabled="state.site.offline" @click="startSlug">修改</ElButton>
            </div>
          </template>
          <template v-else>
            <div class="pb-slug">
              <ElInput v-model="newSlug" class="w-220px" maxlength="32" placeholder="3–32 位小写字母、数字、-" @change="slugRemote = null" />
              <ElButton size="small" :loading="slugChecking" :disabled="!!slugLocalErr" @click="checkSlug">检查</ElButton>
              <ElButton size="small" type="primary" :disabled="!!slugLocalErr || newSlug.trim() === state.site.slug" @click="saveSlug">保存</ElButton>
              <ElButton size="small" text @click="slugEditing = false">取消</ElButton>
            </div>
            <p v-if="slugLocalErr" class="pb-err">{{ slugLocalErr }}</p>
            <p v-else-if="slugRemote && slugRemote.slug === newSlug.trim()" :class="slugRemote.ok ? 'pb-ok' : 'pb-err'">
              {{ slugRemote.ok ? '可以使用' : slugRemote.reason }}
            </p>
            <p v-if="slugPreview" class="pb-muted">新地址：{{ slugPreview }}</p>
          </template>
          <p v-if="state.site.old_slug" class="pb-muted">旧地址 {{ state.site.old_slug }} 跳转到 {{ formatTime(String(state.site.old_slug_until || '')) }}</p>
        </div>
      </ElCard>

      <ElCard shadow="never">
        <template #header>
          <div class="flex items-center">
            <b>发布前检查</b>
            <span class="flex-1" />
            <ElButton size="small" text :loading="checking" @click="runCheck">重新检查</ElButton>
          </div>
        </template>
        <ElAlert v-if="checkError" type="warning" :title="checkError" :closable="false" class="mb-8px" />
        <div v-for="(r, i) in rows" :key="i" class="pb-check">
          <span class="pb-check__t">{{ r.title }}</span>
          <span class="pb-check__m">{{ r.level === 'pass' ? '' : r.message }}</span>
          <ElTag :type="r.level === 'pass' ? 'success' : r.level === 'warn' ? 'warning' : 'danger'" size="small">
            {{ r.level === 'pass' ? '通过' : r.level === 'warn' ? '建议处理' : '必须处理' }}
          </ElTag>
          <ElButton v-if="r.level !== 'pass' && r.fix" size="small" text type="primary" @click="go(r.fix)">去处理</ElButton>
        </div>
        <p class="pb-muted mt-8px">发布时平台还会做敏感词与外链检查，命中的会转人工审核，审核通过后自动上线。</p>
      </ElCard>

      <ElCard shadow="never" class="pb-wide">
        <template #header><b>发布记录</b></template>
        <ElTable v-loading="versionsLoading" :data="versions" size="small" empty-text="还没发布过">
          <ElTableColumn label="版本" width="70">
            <template #default="{ row }">v{{ row.version }}</template>
          </ElTableColumn>
          <ElTableColumn label="时间" width="150">
            <template #default="{ row }">{{ formatTime(row.published_at || row.created_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="操作人" prop="operator" width="110" />
          <ElTableColumn label="说明" min-width="200">
            <template #default="{ row }">
              {{ row.note || '—' }}
              <span v-if="row.error" class="pb-err">（{{ row.error }}）</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="90">
            <template #default="{ row }">
              <ElTag :type="versionStatus(row.status).type" size="small">{{ versionStatus(row.status).text }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="" width="170" align="right">
            <template #default="{ row }">
              <ElButton size="small" text type="primary" @click="openView(row)">预览</ElButton>
              <ElButton v-if="canRollbackTo(row.status)" size="small" text type="warning" :disabled="!!state.site?.offline" @click="openRollback(row)">回滚到此版</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElCard>
    </div>

    <ElDialog v-model="publishVisible" title="发布官网" width="480px" append-to-body>
      <p class="pb-muted mb-8px">发布 = 生成一版静态网页并切换上线，留一个版本可随时回滚。</p>
      <ElInput v-model="note" type="textarea" :rows="3" maxlength="200" show-word-limit placeholder="这次改了什么（选填），例如：首页新增项目公示区块" />
      <template #footer>
        <ElButton @click="publishVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="publishing" @click="doPublish">发布</ElButton>
      </template>
    </ElDialog>

    <ElDialog :model-value="!!rollbackTarget" :title="`回滚到 v${rollbackTarget?.version || ''}`" width="480px" append-to-body @close="rollbackTarget = null">
      <p class="pb-muted mb-8px">线上立即换成这个版本的内容；当前编辑中的草稿不受影响。</p>
      <ElInput v-model="rollbackReason" type="textarea" :rows="3" maxlength="200" show-word-limit placeholder="回滚原因（必填）" />
      <p v-if="rollbackErr" class="pb-err">{{ rollbackErr }}</p>
      <template #footer>
        <ElButton @click="rollbackTarget = null">取消</ElButton>
        <ElButton type="warning" :loading="rollingBack" @click="doRollback">确认回滚</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="viewVisible" :title="`预览 v${viewVersion?.version || ''}`" width="88%" top="4vh" append-to-body>
      <div class="pb-view-tool">
        <ElRadioGroup v-model="viewPage" size="small">
          <ElRadioButton v-for="p in viewPages" :key="p.key" :value="p.key">{{ p.title }}</ElRadioButton>
        </ElRadioGroup>
        <span class="flex-1" />
        <ElRadioGroup v-model="viewDevice" size="small">
          <ElRadioButton value="pc">电脑</ElRadioButton>
          <ElRadioButton value="mobile">手机</ElRadioButton>
        </ElRadioGroup>
      </div>
      <div class="pb-view">
        <PreviewFrame :result="viewResult" :device="viewDevice" :loading="viewLoading" :error="viewError" />
      </div>
    </ElDialog>
  </SiteGate>
</template>

<style scoped lang="scss">
.pb {
  padding: 16px 20px 24px;
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 16px;
  @media (max-width: 1100px) {
    grid-template-columns: 1fr;
  }
}
.pb-wide {
  grid-column: 1 / -1;
}
.pb-url {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 15px;
  word-break: break-all;
  a {
    color: var(--el-color-primary);
  }
}
.pb-slug {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-top: 10px;
  font-size: 13px;
  code {
    padding: 1px 6px;
    border-radius: 4px;
    background: var(--el-fill-color);
  }
}
.pb-muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
  line-height: 1.7;
  margin-top: 6px;
}
.pb-err {
  font-size: 12px;
  color: var(--el-color-danger);
  margin-top: 4px;
}
.pb-ok {
  font-size: 12px;
  color: var(--el-color-success);
  margin-top: 4px;
}
.pb-check {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 0;
  border-bottom: 1px dashed var(--el-border-color-lighter);
  font-size: 13px;
}
.pb-check__t {
  /* 服务端的检查项（数据来源、隐藏字段、草稿等）整句放在标题里，可能很长：允许换行，不再撑出卡片被截断（XK） */
  flex: 0 1 auto;
  min-width: 0;
  overflow-wrap: anywhere;
  line-height: 1.5;
}
.pb-check > .el-tag,
.pb-check > .el-button {
  flex-shrink: 0;
}
.pb-check__m {
  flex: 1;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  text-align: right;
}
.pb-view-tool {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 8px;
  flex-wrap: wrap;
}
.pb-view {
  height: 72vh;
  display: flex;
}
</style>
