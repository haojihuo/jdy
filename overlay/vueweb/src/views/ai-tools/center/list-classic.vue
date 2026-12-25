<script setup lang="ts">
import { type Component, computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElButton,
  ElDropdown,
  ElDropdownItem,
  ElDropdownMenu,
  ElIcon,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElSelect,
  ElSkeleton,
} from 'element-plus';
import {
  ArrowDown,
  ArrowRight,
  Camera,
  CollectionTag,
  Cpu,
  CreditCard,
  Document,
  DocumentChecked,
  EditPen,
  Files,
  Grid,
  MagicStick,
  MoreFilled,
  OfficeBuilding,
  Picture,
  PictureFilled,
  Plus,
  Postcard,
  Search,
  Ticket,
  Van,
  WarningFilled,
} from '@element-plus/icons-vue';
import {
  AI_TOOL_CATEGORY_LABELS,
  type AiTool,
  type AiToolCategory,
  type AiToolDraftResult,
  type AiToolStatus,
  type AiToolsMeta,
  deleteAiTool,
  fetchAiTool,
  fetchAiTools,
  setAiToolStatus,
  toolErrorMessage,
} from '@/service/api/ai-tools';
import { invalidateResolvedTools } from '../runtime/use-resolved-tools';
import TemplatePicker from './template-picker.vue';
import ToolBuilder from './tool-builder.vue';
import AiDraftDialog from './ai-draft-classic.vue';
import ConsentPanel from './consent-panel.vue';
import '../shared/ui.scss';
import { extName } from '@/utils/ext-name';

/**
 * 总开关 EXT_CENTER_ENABLED 关着时用的旧列表页，和改版前一样；开着时用 list-page.vue。
 *
 * AI 小工具中心：企业自己的工具列表 + 从模板创建 / AI 生成 / 空白搭建 + 发布 / 停用 / 删除。
 * 能搭建的人（AI 工作台 editor 以上，meta.can_build）看到全部含草稿；其他成员只看已发布、可见的工具。
 *
 * 卡片固定四段：图标与名称 → 用途说明 → 输入输出摘要 → 状态与编辑入口；停用 / 删除收在「更多」里。
 */

defineOptions({ name: 'AiToolsClassic' });
const emit = defineEmits<{ (e: 'entryDone'): void }>();

const loading = ref(true);
const tools = ref<AiTool[]>([]);
const meta = ref<AiToolsMeta | null>(null);
const keyword = ref('');
const statusFilter = ref<'all' | AiToolStatus>('all');
const sourceFilter = ref('all');

const pickerVisible = ref(false);
const draftVisible = ref(false);
const builderVisible = ref(false);
const editing = ref<AiTool | null>(null);
const prefill = ref<AiToolDraftResult | null>(null);

const canBuild = computed(() => Boolean(meta.value?.can_build));
const route = useRoute();
const router = useRouter();

const SOURCE_LABELS: Record<string, string> = { builtin: '内置模板', custom: '手工搭建', ai: 'AI 生成', form: '表单反推', market: '市场' };

/** 「全部来源」下拉：每个来源带工具数与采纳率（采纳 = 对照卡上至少写入了一项） */
const sourceOptions = computed(() => {
  const stats = meta.value?.source_stats ?? {};
  const keys = new Set<string>(tools.value.map((t) => t.source));
  Object.keys(stats).forEach((k) => {
    if (stats[k].tools > 0) keys.add(k);
  });
  return [...keys].map((k) => {
    const s = stats[k];
    const count = s?.tools ?? tools.value.filter((t) => t.source === k).length;
    const rate = s && s.accept_rate !== null ? `${s.accept_rate}%` : '—';
    return { value: k, label: SOURCE_LABELS[k] ?? k, note: s ? `${count} 个 · 采纳 ${rate}` : `${count} 个` };
  });
});

const STATUS_TABS: { value: 'all' | AiToolStatus; label: string }[] = [
  { value: 'all', label: `全部${extName.tool}` },
  { value: 'published', label: '已发布' },
  { value: 'draft', label: '草稿' },
  { value: 'disabled', label: '已停用' },
];

const counts = computed<Record<'all' | AiToolStatus, number>>(() => ({
  all: tools.value.length,
  published: tools.value.filter((t) => t.status === 'published').length,
  draft: tools.value.filter((t) => t.status === 'draft').length,
  disabled: tools.value.filter((t) => t.status === 'disabled').length,
}));

const filtered = computed(() => {
  const k = keyword.value.trim().toLowerCase();
  return tools.value.filter((t) => {
    if (statusFilter.value !== 'all' && t.status !== statusFilter.value) return false;
    if (sourceFilter.value !== 'all' && t.source !== sourceFilter.value) return false;
    return !k || t.name.toLowerCase().includes(k) || t.description.toLowerCase().includes(k);
  });
});

const filtering = computed(() => statusFilter.value !== 'all' || sourceFilter.value !== 'all' || keyword.value.trim() !== '');

function clearFilters() {
  statusFilter.value = 'all';
  sourceFilter.value = 'all';
  keyword.value = '';
}

// ---- 卡片展示 ----

/** 后端存的是 Element Plus 图标名；只收用得到的，认不出的按分类给 */
const ICONS: Record<string, Component> = {
  Camera,
  CollectionTag,
  Cpu,
  CreditCard,
  Document,
  DocumentChecked,
  EditPen,
  Grid,
  MagicStick,
  OfficeBuilding,
  Picture,
  PictureFilled,
  Postcard,
  Stethoscope: DocumentChecked,
  Ticket,
  Van,
  WarningFilled,
};

const CATEGORY_ICONS: Record<AiToolCategory, Component> = {
  recognize: Picture,
  extract: Camera,
  classify: CollectionTag,
  generate: EditPen,
  check: DocumentChecked,
  custom: MagicStick,
};

function toolIcon(t: AiTool): Component {
  return ICONS[t.icon] ?? CATEGORY_ICONS[t.category] ?? MagicStick;
}

/** 名称后面的标记：分类在前，其余只在有意义时出现 */
function marks(t: AiTool): { text: string; title?: string }[] {
  const out: { text: string; title?: string }[] = [{ text: AI_TOOL_CATEGORY_LABELS[t.category] ?? t.category }];
  if (t.mode === 'ocr') out.push({ text: '证照 OCR' });
  if (t.mode === 'workflow') out.push({ text: '工作流', title: '处理方式是工作流：分几步完成，中间按规则分支、计算' });
  if (t.mode === 'hazard') out.push({ text: '隐患识别', title: '调专门的隐患识别服务：识别隐患并给出法规和标准依据' });
  if (t.source === 'ai') out.push({ text: 'AI 生成' });
  if (t.source === 'form') out.push({ text: '表单反推' });
  if (t.visibility === 'private') out.push({ text: '仅自己' });
  if (t.personal_data) out.push({ text: '个人信息', title: '涉及个人信息：需要企业授权「个人信息处理」' });
  return out;
}

function ioText(list: { label: string }[], max = 2): string {
  if (!list.length) return '—';
  const names = list.map((p) => p.label);
  return names.length > max ? `${names.slice(0, max).join('、')}等 ${names.length} 项` : names.join('、');
}

function inputText(t: AiTool): string {
  return ioText(t.definition?.inputs ?? t.draft?.inputs ?? []);
}

function outputText(t: AiTool): string {
  if (t.definition?.dynamic_outputs ?? t.draft?.dynamic_outputs) return '挂到表单时按目标字段决定';
  return ioText(t.definition?.outputs ?? t.draft?.outputs ?? []);
}

function statusText(t: AiTool): string {
  if (t.status === 'published') return '已发布';
  if (t.status === 'disabled') return '已停用';
  return '草稿';
}

/** 状态右边的一小段：版本号、运行次数、未发布的修改 */
function footNote(t: AiTool): string {
  const parts: string[] = [];
  if (t.version > 0) parts.push(`v${t.version}`);
  const runs = t.stats?.runs ?? t.run_count ?? 0;
  if (runs > 0) parts.push(`运行 ${runs} 次`);
  if (t.status === 'published' && t.draft_dirty) parts.push('有未发布的修改');
  return parts.join(' · ');
}

// ---- 数据 ----

async function load() {
  loading.value = true;
  try {
    const r = await fetchAiTools({ include_drafts: true });
    tools.value = r.tools;
    meta.value = r.meta;
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, '加载失败'));
  } finally {
    loading.value = false;
  }
}

function createBlank() {
  editing.value = null;
  prefill.value = null;
  builderVisible.value = true;
}

function onCreate(command: string) {
  if (command === 'template') pickerVisible.value = true;
  else if (command === 'ai') draftVisible.value = true;
  else createBlank();
}

/** AI 生成的草稿：直接进搭建器，人改完再保存 */
function onDrafted(result: AiToolDraftResult) {
  editing.value = null;
  prefill.value = result;
  builderVisible.value = true;
}

async function edit(t: AiTool) {
  try {
    editing.value = await fetchAiTool(t.id);
    prefill.value = null;
    builderVisible.value = true;
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, '打开失败'));
  }
}

function upsert(tool: AiTool) {
  const idx = tools.value.findIndex((x) => x.id === tool.id);
  if (idx >= 0) tools.value[idx] = { ...tools.value[idx], ...tool };
  else tools.value.unshift(tool);
  invalidateResolvedTools();
}

function onCreated(tool: AiTool, openBuilder: boolean) {
  upsert(tool);
  if (openBuilder) {
    editing.value = tool;
    prefill.value = null;
    builderVisible.value = true;
  }
}

async function toggle(t: AiTool) {
  const disable = t.status === 'published';
  try {
    if (disable) await ElMessageBox.confirm(`停用「${t.name}」后，挂了它的表单按钮会提示已停用，不再扣额度。`, `停用${extName.tool}`, { type: 'warning', confirmButtonText: '停用' });
    upsert(await setAiToolStatus(t.id, disable ? 'disabled' : 'published'));
    ElMessage.success(disable ? '已停用' : '已启用');
  } catch (error) {
    if (error === 'cancel' || error === 'close') return;
    ElMessage.error(toolErrorMessage(error, '操作失败'));
  }
}

async function remove(t: AiTool) {
  try {
    await ElMessageBox.confirm(`删除「${t.name}」及其全部版本？挂了它的表单会提示「${extName.tool}不存在」。建议先停用观察几天。`, `删除${extName.tool}`, {
      type: 'warning',
      confirmButtonText: '删除',
      confirmButtonClass: 'el-button--danger',
    });
  } catch {
    return;
  }
  try {
    await deleteAiTool(t.id);
    tools.value = tools.value.filter((x) => x.id !== t.id);
    invalidateResolvedTools();
    ElMessage.success('已删除');
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, '删除失败'));
  }
}

function onMore(command: string, t: AiTool) {
  if (command === 'toggle') toggle(t);
  else if (command === 'remove') remove(t);
}

/** 设计器「从表单反推」/ 其它入口带 ?edit=<id> 进来：加载完直接打开搭建器 */
async function openFromQuery() {
  const id = Number(route.query.edit);
  if (!Number.isFinite(id) || id <= 0) return;
  const hit = tools.value.find((t) => t.id === id);
  if (hit && canBuild.value) await edit(hit);
  else if (!hit) ElMessage.warning(`要打开的${extName.item}不存在或你没有权限`);
  router.replace({ query: { ...route.query, edit: undefined } }).catch(() => undefined);
}

onMounted(async () => {
  await load();
  // 总开关刚知道是开着的：这一页马上换成新页面，网址里的编号留给它打开
  if (extName.enabled) return;
  await openFromQuery();
  if (meta.value && !extName.enabled) emit('entryDone');
});
</script>

<template>
  <div class="ai-tools">
    <header class="at-head">
      <div>
        <h1 class="at-title">{{ extName.center }}</h1>
        <p class="at-lede">将图片、文字和表单转化为可用的业务信息</p>
      </div>
      <div v-if="canBuild" class="at-head__actions">
        <ElButton @click="pickerVisible = true">浏览模板</ElButton>
        <ElDropdown trigger="click" placement="bottom-end" @command="onCreate">
          <ElButton type="primary">
            创建{{ extName.tool }}
            <ElIcon class="el-icon--right"><ArrowDown /></ElIcon>
          </ElButton>
          <template #dropdown>
            <ElDropdownMenu>
              <ElDropdownItem command="template" :icon="Files">从模板创建</ElDropdownItem>
              <ElDropdownItem command="ai" :icon="MagicStick">AI 生成</ElDropdownItem>
              <ElDropdownItem command="blank" :icon="Plus">空白搭建</ElDropdownItem>
            </ElDropdownMenu>
          </template>
        </ElDropdown>
      </div>
    </header>

    <ConsentPanel />

    <div class="at-toolbar">
      <div v-if="canBuild" class="atx-seg" role="tablist" aria-label="按状态筛选">
        <button
          v-for="s in STATUS_TABS"
          :key="s.value"
          type="button"
          role="tab"
          class="atx-seg__item"
          :class="{ 'is-active': statusFilter === s.value }"
          :aria-selected="statusFilter === s.value"
          @click="statusFilter = s.value"
        >
          {{ s.label }}
          <span class="at-count">{{ counts[s.value] }}</span>
        </button>
      </div>
      <span v-else class="at-toolbar__note">可用的{{ extName.item }} {{ counts.all }} 个</span>

      <div class="at-toolbar__right">
        <ElInput v-model="keyword" :prefix-icon="Search" :placeholder="`搜索${extName.tool}名称或用途`" clearable class="at-search" />
        <ElSelect v-if="canBuild" v-model="sourceFilter" class="at-source" aria-label="按来源筛选">
          <ElOption value="all" label="全部来源" />
          <ElOption v-for="s in sourceOptions" :key="s.value" :value="s.value" :label="s.label">
            <span class="at-source-opt">
              {{ s.label }}
              <small>{{ s.note }}</small>
            </span>
          </ElOption>
        </ElSelect>
      </div>
    </div>

    <div v-if="loading" class="at-grid" aria-busy="true">
      <div v-for="n in 3" :key="n" class="at-card">
        <ElSkeleton :rows="4" animated />
      </div>
    </div>

    <div v-else-if="!filtered.length" class="at-empty">
      <template v-if="!filtering">
        <h2 class="atx-h3">还没有{{ extName.item }}</h2>
        <p v-if="canBuild" class="atx-sub">从模板开始最快：铭牌识别、证书识别、隐患照片识别，创建后就能挂到表单上。</p>
        <p v-else class="atx-sub">企业还没有启用的{{ extName.item }}，请联系管理员。</p>
        <ElButton v-if="canBuild" type="primary" @click="pickerVisible = true">浏览模板</ElButton>
      </template>
      <template v-else>
        <h2 class="atx-h3">没有符合条件的{{ extName.tool }}</h2>
        <p class="atx-sub">换个关键词，或者清除筛选条件再看。</p>
        <ElButton @click="clearFilters">清除筛选</ElButton>
      </template>
    </div>

    <div v-else class="at-grid">
      <article v-for="t in filtered" :key="t.id" class="at-card" :class="{ 'is-disabled': t.status === 'disabled' }">
        <div class="at-card__top">
          <span class="at-card__icon" aria-hidden="true">
            <ElIcon><component :is="toolIcon(t)" /></ElIcon>
          </span>
          <div class="at-card__heading">
            <h3 class="at-card__name" :title="t.name">{{ t.name }}</h3>
            <span v-for="m in marks(t)" :key="m.text" class="atx-tag" :title="m.title">{{ m.text }}</span>
          </div>
          <ElDropdown v-if="canBuild" trigger="click" placement="bottom-end" @command="(c: string) => onMore(c, t)">
            <button type="button" class="atx-icon-btn" :aria-label="`「${t.name}」的更多操作`">
              <ElIcon><MoreFilled /></ElIcon>
            </button>
            <template #dropdown>
              <ElDropdownMenu>
                <ElDropdownItem v-if="t.version > 0" command="toggle">{{ t.status === 'published' ? '停用' : '启用' }}</ElDropdownItem>
                <ElDropdownItem command="remove" :divided="t.version > 0">
                  <span class="at-menu-danger">删除</span>
                </ElDropdownItem>
              </ElDropdownMenu>
            </template>
          </ElDropdown>
          <p class="at-card__desc">{{ t.description || '还没有填写用途说明' }}</p>
        </div>

        <dl class="at-card__io">
          <div>
            <dt>输入</dt>
            <dd :title="inputText(t)">{{ inputText(t) }}</dd>
          </div>
          <div>
            <dt>输出</dt>
            <dd :title="outputText(t)">{{ outputText(t) }}</dd>
          </div>
        </dl>

        <footer class="at-card__foot">
          <span class="atx-status" :class="`is-${t.status}`">{{ statusText(t) }}</span>
          <span v-if="footNote(t)" class="at-card__note">{{ footNote(t) }}</span>
          <button v-if="canBuild" type="button" class="atx-link at-card__edit" @click="edit(t)">
            编辑{{ extName.tool }}
            <ElIcon><ArrowRight /></ElIcon>
          </button>
        </footer>
      </article>
    </div>

    <TemplatePicker v-model:visible="pickerVisible" @created="onCreated" />
    <AiDraftDialog v-model:visible="draftVisible" @drafted="onDrafted" />
    <ToolBuilder v-model:visible="builderVisible" :tool="editing" :meta="meta" :prefill="prefill" @saved="upsert" />
  </div>
</template>

<style scoped lang="scss">
.ai-tools {
  padding: 24px;
}

.at-head {
  display: flex;
  gap: 24px;
  align-items: flex-start;
  justify-content: space-between;
  margin-bottom: 20px;
}

.at-title {
  margin: 0;
  font-size: 26px;
  font-weight: 700;
  line-height: 1.25;
  color: var(--at-ink);
}

.at-lede {
  margin: 6px 0 0;
  font-size: 14px;
  color: var(--at-muted);
}

.at-head__actions {
  display: flex;
  flex: 0 0 auto;
  gap: 12px;
}

.at-toolbar {
  display: flex;
  flex-wrap: wrap;
  gap: 12px 16px;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 16px;
}

.at-toolbar__note {
  font-size: 13px;
  color: var(--at-muted);
}

.at-toolbar__right {
  display: flex;
  gap: 12px;
  align-items: center;
  margin-left: auto;
}

.at-count {
  font-size: 13px;
  color: var(--at-faint);

  .is-active & {
    color: inherit;
  }
}

.at-search {
  width: 280px;
}

.at-source {
  width: 148px;
}

.at-source-opt {
  display: flex;
  gap: 16px;
  align-items: baseline;
  justify-content: space-between;

  small {
    font-size: 12px;
    font-weight: 400;
    color: var(--el-text-color-secondary);
  }
}

.at-menu-danger {
  color: var(--el-color-danger);
}

.at-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 16px;
}

.at-card {
  display: flex;
  flex-direction: column;
  min-width: 0;
  padding: 20px;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius);
  box-shadow: var(--at-shadow);
  transition:
    border-color 0.18s,
    box-shadow 0.25s var(--at-ease);

  &:hover,
  &:focus-within {
    border-color: var(--at-blue-line);
    box-shadow: var(--at-shadow-raised);
  }
}

.at-card__top {
  display: grid;
  grid-template-columns: 44px minmax(0, 1fr) 28px;
  gap: 4px 12px;
  align-items: start;
}

.at-card__icon {
  display: flex;
  grid-row: 1 / span 2;
  align-items: center;
  justify-content: center;
  width: 44px;
  height: 44px;
  font-size: 22px;
  color: var(--at-blue);
  background: var(--at-blue-soft);
  border-radius: 10px;

  .is-disabled & {
    color: var(--at-faint);
    background: var(--at-fill);
  }
}

.at-card__heading {
  display: flex;
  flex-wrap: wrap;
  gap: 6px 8px;
  align-items: center;
  min-width: 0;
  min-height: 28px;
}

.at-card__name {
  min-width: 0;
  max-width: 100%;
  margin: 0;
  overflow: hidden;
  font-size: 16px;
  font-weight: 600;
  line-height: 1.4;
  color: var(--at-ink);
  text-overflow: ellipsis;
  white-space: nowrap;

  .is-disabled & {
    color: var(--at-muted);
  }
}

.at-card__desc {
  display: -webkit-box;
  grid-column: 2 / span 2;
  min-height: 42px;
  margin: 0;
  overflow: hidden;
  font-size: 13px;
  line-height: 1.6;
  color: var(--at-muted);
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
}

.at-card__io {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin: 16px 0;

  > div {
    display: flex;
    gap: 10px;
    align-items: center;
    min-width: 0;
  }

  dt {
    flex: 0 0 auto;
    padding: 1px 8px;
    font-size: 12px;
    color: var(--at-muted);
    background: var(--at-fill);
    border-radius: 4px;
  }

  dd {
    min-width: 0;
    margin: 0;
    overflow: hidden;
    font-size: 13px;
    color: var(--at-text);
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}

.at-card__foot {
  display: flex;
  gap: 10px;
  align-items: center;
  min-height: 24px;
  padding-top: 14px;
  margin-top: auto;
  border-top: 1px solid var(--at-line-soft);
}

.at-card__note {
  min-width: 0;
  padding-left: 10px;
  overflow: hidden;
  font-size: 13px;
  color: var(--at-faint);
  text-overflow: ellipsis;
  white-space: nowrap;
  border-left: 1px solid var(--at-line);
}

.at-card__edit {
  flex: 0 0 auto;
  margin-left: auto;
}

.at-empty {
  display: flex;
  flex-direction: column;
  gap: 4px;
  align-items: center;
  padding: 56px 24px;
  text-align: center;
  background: var(--at-surface);
  border: 1px dashed var(--at-line);
  border-radius: var(--at-radius);

  .el-button {
    margin-top: 16px;
  }
}

@media (max-width: 1180px) {
  .at-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 760px) {
  .ai-tools {
    padding: 16px;
  }

  .at-head {
    flex-direction: column;
    gap: 16px;
  }

  .at-grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .at-toolbar__right {
    width: 100%;
    margin-left: 0;
  }

  .at-search {
    flex: 1;
    width: auto;
  }
}
</style>
