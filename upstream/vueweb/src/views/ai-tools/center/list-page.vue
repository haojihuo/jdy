<script setup lang="ts">
import { computed, defineAsyncComponent, onMounted, ref, watch } from 'vue';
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
  ElTabPane,
  ElTabs,
} from 'element-plus';
import { ChatDotRound, EditPen, Files, MoreFilled, Plus, Search } from '@element-plus/icons-vue';
import {
  type AiConsentState,
  type AiTool,
  type AiToolDraftResult,
  type AiToolStatus,
  type AiToolsMeta,
  deleteAiTool,
  fetchAiTool,
  fetchAiTools,
  setAiToolStatus,
  toolErrorMessage,
} from '@/service/api/ai-tools';
import { type ExtSessionBrief, listExtSessions } from '@/service/api/ext-build';
import { extName } from '@/utils/ext-name';
import { invalidateResolvedTools } from '../runtime/use-resolved-tools';
import TemplatePicker from './template-picker.vue';
import ToolBuilder from './tool-builder.vue';
import AiDraftDialog from './ai-draft-dialog.vue';
import { cardColor, cardGlyph, cardStatus, howText, monthText, usedText } from './card-facts';
import ConsentPanel from './consent-panel.vue';
import '../shared/ui.scss';

/**
 * 扩展中心（原「AI 小工具」）：企业自己的扩展列表 + 说一句话做一个 / 从模板建 / 自己动手搭 + 发布 / 停用 / 删除。
 * 能搭建的人（AI 工作台 editor 以上，meta.can_build）看到全部含草稿；其他成员只看已发布、可见的。
 *
 * 卡片按设计图：干什么 → 用在哪 → 怎么做的 → 本月用了几次。后台没给的数据写「暂时没有」，不编。
 * 说话做扩展是同一个网址带 ?build=（new 或会话编号），这样刷新、关掉再回来都能接着做；
 * 路由名和网址 /ai-tools 不变，旧链接、收藏照常能打开。
 */

defineOptions({ name: 'ExtListPage' });
/** entry：网址里要打开的那一个，由 index.vue 记着；处理过就交回 entryDone，不会开第二次 */
const props = defineProps<{ entry?: { id: number; test: boolean } | null }>();
const emit = defineEmits<{ (e: 'entryDone'): void }>();

const loading = ref(true);
const loadError = ref('');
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
const builderTab = ref<'params' | 'test'>('params');
const attaching = ref<AiTool | null>(null);

/** 企业还没授权外部 AI：列表上方也要提醒，不只放在「外部 AI 授权」页签里 */
const consentMissing = computed(() => {
  const c = meta.value?.consent;
  return Boolean(c && !c.allow_external_ai && !(c.default_allow && !c.exists));
});

const canBuild = computed(() => Boolean(meta.value?.can_build));
/** 说话生成单独一个开关：没开时「新建」直接走模板，不出现说话那一项 */
const canTalk = computed(() => canBuild.value && extName.chat);
const route = useRoute();
const router = useRouter();

const AttachDialog = defineAsyncComponent(() => import('../build/attach-dialog.vue'));
const BuildPage = defineAsyncComponent(() => import('../build/build-page.vue'));

/** ?build=new | 会话编号：显示说话做扩展的页面 */
const building = computed(() => {
  const v = route.query.build;
  return typeof v === 'string' && /^(new|\d+)$/.test(v) ? v : '';
});

const tab = computed({
  get: () => (route.query.tab === 'consent' ? 'consent' : 'mine'),
  set: (v: string) => {
    router
      .replace({ query: { ...route.query, tab: v === 'mine' ? undefined : v } })
      .catch(() => undefined);
  },
});

function startTalk() {
  router.push({ query: { build: 'new' } }).catch(() => undefined);
}

function goMarket() {
  router
    .push({ name: 'app-market_search' as never, query: { type: 'AI_TOOL' } })
    .catch(() => undefined);
}

const hasMarket = computed(() => router.hasRoute('app-market_search'));

const SOURCE_LABELS: Record<string, string> = {
  builtin: '内置模板',
  custom: '手工搭建',
  ai: 'AI 生成',
  form: '表单反推',
  market: '市场',
};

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
    return {
      value: k,
      label: SOURCE_LABELS[k] ?? k,
      note: s ? `${count} 个 · 采纳 ${rate}` : `${count} 个`,
    };
  });
});

const STATUS_TABS: { value: 'all' | AiToolStatus; label: string }[] = [
  { value: 'all', label: `全部${extName.item}` },
  { value: 'published', label: '使用中' },
  { value: 'draft', label: '没发布' },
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

const filtering = computed(
  () => statusFilter.value !== 'all' || sourceFilter.value !== 'all' || keyword.value.trim() !== '',
);

function clearFilters() {
  statusFilter.value = 'all';
  sourceFilter.value = 'all';
  keyword.value = '';
}

// ---- 数据 ----

/** 没做完的对话：列在最上面，点了接着做。读不到不打扰，列表照常用 */
const unfinished = ref<ExtSessionBrief[]>([]);
const STAGE_TEXT: Record<string, string> = {
  ask: '还没说完',
  card: '说明卡写好了，还没试',
  tested: '试过了，还没发布',
  published: '已发布，还没挂上',
};

async function loadUnfinished() {
  if (!canTalk.value) return;
  unfinished.value = await listExtSessions().catch(() => []);
}

async function load() {
  loading.value = true;
  loadError.value = '';
  try {
    const r = await fetchAiTools({ include_drafts: true });
    tools.value = r.tools;
    meta.value = r.meta;
    loadUnfinished();
  } catch (error) {
    loadError.value = toolErrorMessage(error, '没读到，请再试一次');
  } finally {
    loading.value = false;
  }
}

function onConsentChanged(consent: AiConsentState) {
  if (meta.value) meta.value = { ...meta.value, consent };
}

function createBlank() {
  builderTab.value = 'params';
  editing.value = null;
  prefill.value = null;
  builderVisible.value = true;
}

function onCreate(command: string) {
  if (command === 'talk') startTalk();
  else if (command === 'template') pickerVisible.value = true;
  else if (command === 'ai') draftVisible.value = true;
  else createBlank();
}

/** AI 生成的草稿：直接进搭建器，人改完再保存 */
function onDrafted(result: AiToolDraftResult) {
  builderTab.value = 'params';
  editing.value = null;
  prefill.value = result;
  builderVisible.value = true;
}

async function edit(t: Pick<AiTool, 'id'>, at: 'params' | 'test' = 'params') {
  try {
    builderTab.value = at;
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
    builderTab.value = 'test';
    prefill.value = null;
    builderVisible.value = true;
  }
}

async function toggle(t: AiTool) {
  const disable = t.status === 'published';
  try {
    if (disable)
      await ElMessageBox.confirm(
        `停用「${t.name}」后，挂了它的表单按钮会提示已停用，不再扣额度。`,
        `停用${extName.item}`,
        { type: 'warning', confirmButtonText: '停用' },
      );
    upsert(await setAiToolStatus(t.id, disable ? 'disabled' : 'published'));
    ElMessage.success(disable ? '已停用' : '已启用');
  } catch (error) {
    if (error === 'cancel' || error === 'close') return;
    ElMessage.error(toolErrorMessage(error, '操作失败'));
  }
}

async function remove(t: AiTool) {
  try {
    await ElMessageBox.confirm(
      `删除「${t.name}」及其全部版本？挂了它的表单会提示「${extName.item}不存在」。建议先停用观察几天。`,
      `删除${extName.item}`,
      {
        type: 'warning',
        confirmButtonText: '删除',
        confirmButtonClass: 'el-button--danger',
      },
    );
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
  else if (command === 'attach') attaching.value = t;
  else if (command === 'remove') remove(t);
}

/** 设计器「从表单反推」/ 其它入口带 ?edit=<id> 进来：读到列表就打开搭建器，打不开要说一声 */
async function openEntry() {
  const e = props.entry;
  // 列表没读到：编号留着，「再读一次」读到了再开
  if (!e || !extName.enabled || !meta.value || loadError.value) return;
  emit('entryDone');
  const hit = tools.value.find((t) => t.id === e.id);
  if (hit && canBuild.value) await edit(hit, e.test ? 'test' : 'params');
  else ElMessage.warning(`要打开的${extName.item}不存在或你没有权限`);
  router
    .replace({ query: { ...route.query, edit: undefined, at: undefined } })
    .catch(() => undefined);
}

async function reload() {
  await load();
  await openEntry();
}

/** 主按钮：能说话生成就去说，否则选模板 */
function onNew() {
  if (canTalk.value) startTalk();
  else pickerVisible.value = true;
}

/** 说话页里点「自己动手改」：搭建器盖在上面，关掉以后说明卡取最新的 */
const buildPage = ref<{ refresh: () => void } | null>(null);
watch(builderVisible, (v) => {
  if (!v && building.value) buildPage.value?.refresh();
});

function leaveBuild() {
  router.push({ path: route.path }).catch(() => undefined);
}

// 从说话页回来：列表重新读一遍，刚发布的要能看到
watch(building, (now, before) => {
  if (!now && before) load();
});

onMounted(reload);
</script>

<template>
  <!-- 外面要有一层：页面切换的动画和间距都加在最外面这一层上 -->
  <div class="at-page">
    <div v-if="building" class="at-build">
      <p v-if="!loading && !loadError && !canTalk" class="at-off" role="status">
        {{
          canBuild
            ? '说话生成还没有开放，可以从模板选一个，或者自己动手搭。'
            : '您没有新建的权限，请联系企业管理员。'
        }}
        <button type="button" class="atx-link" @click="leaveBuild">回到列表</button>
      </p>
      <BuildPage v-else ref="buildPage" @back="leaveBuild" @edit="(id: number) => edit({ id })" />
    </div>
    <div v-else class="ai-tools">
      <header class="at-head">
        <div class="at-heading">
          <h1 class="at-title">{{ extName.center }}</h1>
          <p class="at-lede">给表单加识别、查询、判断的本事</p>
        </div>
        <div v-if="canBuild" class="at-head__actions">
          <ElButton v-if="hasMarket" @click="goMarket">去应用市场找</ElButton>
          <ElDropdown
            split-button
            type="primary"
            trigger="click"
            placement="bottom-end"
            @click="onNew"
            @command="onCreate"
          >
            <ElIcon class="el-icon--left"><Plus /></ElIcon>
            新建{{ extName.item }}
            <template #dropdown>
              <ElDropdownMenu>
                <ElDropdownItem v-if="canTalk" command="talk" :icon="ChatDotRound">
                  说一句话做一个
                </ElDropdownItem>
                <ElDropdownItem command="template" :icon="Files">从模板选一个</ElDropdownItem>
                <ElDropdownItem v-if="!canTalk" command="ai" :icon="ChatDotRound">
                  让 AI 写一份草稿
                </ElDropdownItem>
                <ElDropdownItem command="blank" :icon="EditPen">自己动手搭</ElDropdownItem>
              </ElDropdownMenu>
            </template>
          </ElDropdown>
        </div>
      </header>

      <ElTabs v-model="tab" class="at-tabs">
        <ElTabPane :label="`我的${extName.item}`" name="mine" />
        <ElTabPane label="外部 AI 授权" name="consent" />
      </ElTabs>

      <ConsentPanel
        v-show="tab === 'consent' || consentMissing"
        :full="tab === 'consent'"
        @changed="onConsentChanged"
      />

      <template v-if="tab === 'mine'">
        <section v-if="unfinished.length && !loading" class="at-more" aria-label="没做完的">
          <h2>没做完的</h2>
          <ul>
            <li v-for="s in unfinished" :key="s.id">
              <span class="at-more__name">{{ s.title || `新${extName.item}` }}</span>
              <span class="at-more__stage">{{ STAGE_TEXT[s.stage] ?? '还没做完' }}</span>
              <RouterLink
                class="atx-link"
                :to="{ path: route.path, query: { build: String(s.id) } }"
              >
                接着做
              </RouterLink>
            </li>
          </ul>
        </section>

        <div class="at-toolbar">
          <div v-if="canBuild" class="atx-seg" role="group" aria-label="按状态筛选">
            <button
              v-for="s in STATUS_TABS"
              :key="s.value"
              type="button"
              class="atx-seg__item"
              :class="{ 'is-active': statusFilter === s.value }"
              :aria-pressed="statusFilter === s.value"
              @click="statusFilter = s.value"
            >
              {{ s.label }}
              <span class="at-count">{{ counts[s.value] }}</span>
            </button>
          </div>
          <span v-else class="at-toolbar__note">
            可以用的{{ extName.item }} {{ counts.all }} 个
          </span>

          <div class="at-toolbar__right">
            <ElInput
              v-model="keyword"
              :prefix-icon="Search"
              placeholder="搜名称或用途"
              clearable
              class="at-search"
            />
            <ElSelect
              v-if="canBuild"
              v-model="sourceFilter"
              class="at-source"
              aria-label="按来源筛选"
            >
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

        <div v-else-if="loadError" class="at-empty" role="alert">
          <h2 class="atx-h3">没读到{{ extName.item }}</h2>
          <p class="atx-sub">{{ loadError }}</p>
          <ElButton @click="reload">再读一次</ElButton>
        </div>

        <div v-else-if="!filtered.length" class="at-empty">
          <template v-if="!filtering">
            <h2 class="atx-h3">还没有{{ extName.item }}</h2>
            <p v-if="canBuild && canTalk" class="atx-sub">
              说一句话就能做一个，比如「识别营业执照，自动填企业名称和信用代码」。
            </p>
            <p v-else-if="canBuild" class="atx-sub">
              从模板开始最快：铭牌识别、证书识别、隐患识别，建好就能挂到表单上。
            </p>
            <p v-else class="atx-sub">企业还没有启用的{{ extName.item }}，请联系管理员。</p>
            <ElButton v-if="canBuild" type="primary" @click="onNew">
              新建{{ extName.item }}
            </ElButton>
          </template>
          <template v-else>
            <h2 class="atx-h3">没有符合条件的{{ extName.item }}</h2>
            <p class="atx-sub">换个词，或者清除条件再看。</p>
            <ElButton @click="clearFilters">清除条件</ElButton>
          </template>
        </div>

        <div v-else class="at-grid">
          <article
            v-for="t in filtered"
            :key="t.id"
            class="at-card"
            :class="{ 'is-disabled': t.status === 'disabled' }"
          >
            <div class="at-card__top">
              <span class="at-card__icon" :style="{ background: cardColor(t) }" aria-hidden="true">
                {{ cardGlyph(t.name) }}
              </span>
              <div class="at-card__main">
                <h3 class="at-card__name" :title="t.name">
                  <button v-if="canBuild" type="button" class="at-card__open" @click="edit(t)">
                    {{ t.name }}
                  </button>
                  <template v-else>{{ t.name }}</template>
                </h3>
                <p class="at-card__desc">{{ t.description || '还没有写它干什么' }}</p>
              </div>
              <span class="at-card__status" :class="`is-${cardStatus(t).tone}`">
                {{ cardStatus(t).text }}
              </span>
            </div>

            <dl class="at-card__facts">
              <div v-if="usedText(t)">
                <dt>用在：</dt>
                <dd :title="usedText(t)">{{ usedText(t) }}</dd>
              </div>
              <div>
                <dt>怎么做的：</dt>
                <dd>{{ howText(t) }}</dd>
              </div>
              <div>
                <dt>本月：</dt>
                <dd>{{ monthText(t) }}</dd>
              </div>
            </dl>

            <footer v-if="canBuild" class="at-card__foot">
              <span v-if="t.status === 'published' && t.draft_dirty" class="at-card__note">
                有改动还没发布
              </span>
              <span v-else-if="t.status === 'draft'" class="at-card__note">
                {{ t.trial?.ok ? '试过了，可以发布' : '还没试过' }}
              </span>
              <button type="button" class="atx-link at-card__edit" @click="edit(t)">打开</button>
              <ElDropdown
                trigger="click"
                placement="bottom-end"
                @command="(c: string) => onMore(c, t)"
              >
                <button type="button" class="atx-icon-btn" :aria-label="`「${t.name}」的更多操作`">
                  <ElIcon><MoreFilled /></ElIcon>
                </button>
                <template #dropdown>
                  <ElDropdownMenu>
                    <ElDropdownItem v-if="t.status === 'published'" command="attach">
                      挂到表单上
                    </ElDropdownItem>
                    <ElDropdownItem v-if="t.version > 0" command="toggle">
                      {{ t.status === 'published' ? '停用' : '启用' }}
                    </ElDropdownItem>
                    <ElDropdownItem command="remove" :divided="t.version > 0">
                      <span class="at-menu-danger">删除</span>
                    </ElDropdownItem>
                  </ElDropdownMenu>
                </template>
              </ElDropdown>
            </footer>
          </article>
        </div>
      </template>
    </div>

    <TemplatePicker v-model:visible="pickerVisible" @created="onCreated" />
    <AiDraftDialog v-model:visible="draftVisible" @drafted="onDrafted" />
    <ToolBuilder
      v-model:visible="builderVisible"
      :tool="editing"
      :meta="meta"
      :prefill="prefill"
      :initial-tab="builderTab"
      @saved="upsert"
    />
    <AttachDialog
      v-if="attaching"
      visible
      :tool-id="attaching.id"
      :target="null"
      :hints="[]"
      @update:visible="attaching = null"
    />
  </div>
</template>

<style scoped lang="scss">
/* 布局会给最外层加一圈间距，里面自己有，不要两份 */
.at-page {
  padding: 0;
}

.ai-tools {
  padding: 24px;
}

.at-head {
  display: flex;
  gap: 24px;
  align-items: flex-start;
  justify-content: space-between;
  margin-bottom: 8px;
}

.at-title {
  margin: 0;
  font-size: 22px;
  font-weight: 700;
  line-height: 1.25;
  color: var(--at-ink);
}

.at-heading {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 12px;
  align-items: baseline;
  min-width: 0;
}

.at-lede {
  margin: 0;
  font-size: 14px;
  color: var(--at-muted);
}

.at-head__actions {
  display: flex;
  flex: 0 0 auto;
  gap: 12px;
}

.at-build {
  min-height: 100%;
}

.at-off {
  padding: 48px 16px;
  text-align: center;
}

.at-more {
  padding: 12px 16px;
  margin-bottom: 16px;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: 10px;

  h2 {
    margin: 0 0 4px;
    font-size: 14px;
    font-weight: 600;
    color: var(--at-ink);
  }

  ul {
    padding: 0;
    margin: 0;
    list-style: none;
  }

  li {
    display: flex;
    gap: 12px;
    align-items: baseline;
    padding: 4px 0;
  }
}

.at-more__name {
  min-width: 0;
  overflow: hidden;
  color: var(--at-ink);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.at-more__stage {
  flex: 1;
  font-size: 13px;
  color: var(--at-muted);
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

.at-tabs {
  margin-bottom: 8px;
}

.at-card {
  display: flex;
  flex-direction: column;
  min-width: 0;
  padding: 16px;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: 10px;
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
  grid-template-columns: 40px minmax(0, 1fr) auto;
  gap: 0 12px;
  align-items: start;
  min-height: 78px;
}

.at-card__icon {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 40px;
  height: 40px;
  font-size: 18px;
  font-weight: 700;
  color: #fff;
  border-radius: 10px;

  .is-disabled & {
    filter: grayscale(1);
    opacity: 0.55;
  }
}

.at-card__main {
  min-width: 0;
}

.at-card__name {
  margin: 0;
  overflow: hidden;
  font-size: 16px;
  font-weight: 600;
  line-height: 1.5;
  color: var(--at-ink);
  text-overflow: ellipsis;
  white-space: nowrap;

  .is-disabled & {
    color: var(--at-muted);
  }
}

.at-card__open {
  max-width: 100%;
  padding: 0;
  overflow: hidden;
  font: inherit;
  color: inherit;
  text-align: left;
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: pointer;
  background: none;
  border: none;

  &:hover {
    color: var(--at-blue);
  }

  &:focus-visible {
    outline: 2px solid var(--at-blue);
    outline-offset: 2px;
  }
}

.at-card__desc {
  display: -webkit-box;
  margin: 0;
  overflow: hidden;
  font-size: 13px;
  line-height: 1.6;
  color: var(--at-muted);
  -webkit-line-clamp: 2;
  -webkit-box-orient: vertical;
}

.at-card__status {
  padding: 3px 8px;
  font-size: 12px;
  line-height: 18px;
  color: var(--at-muted);
  white-space: nowrap;
  background: var(--at-fill);
  border-radius: 6px;

  &.is-ok {
    color: var(--at-green);
    background: var(--at-green-soft);
  }

  &.is-warn {
    color: var(--at-amber);
    background: var(--at-amber-soft);
  }
}

.at-card__facts {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding-top: 12px;
  margin: 0;
  font-size: 13px;
  border-top: 1px solid var(--at-line-soft);

  > div {
    display: flex;
    min-width: 0;
  }

  dt {
    flex: 0 0 auto;
  }

  dd {
    min-width: 0;
    margin: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}

.at-card__foot {
  display: flex;
  gap: 10px;
  align-items: center;
  min-height: 28px;
  padding-top: 8px;
  margin-top: auto;
}

.at-card__note {
  font-size: 12px;
  color: var(--at-amber);
}

.at-card__edit {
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
    gap: 12px;
  }

  .at-toolbar__right {
    flex-wrap: wrap;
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
