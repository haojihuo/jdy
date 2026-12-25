<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import {
  ElButton,
  ElDropdown,
  ElDropdownItem,
  ElDropdownMenu,
  ElEmpty,
  ElIcon,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElPagination,
  ElRadioButton,
  ElRadioGroup,
  ElSkeleton,
  ElTag,
  ElTooltip,
} from 'element-plus';
import { ArrowDown, DataAnalysis, EditPen, Lock, MoreFilled, Plus, Refresh, Search, Share, User } from '@element-plus/icons-vue';
import type { SurveyBrief, SurveyMe, SurveyStatus } from '@/service/api/survey';
import {
  copySurvey,
  deleteSurvey,
  fetchSurveyMe,
  fetchSurveys,
  saveSurveyAsTemplate,
  surveyErrorMessage,
  transitionSurvey,
} from '@/service/api/survey';
import { STATUS_META, formatTime } from '../shared/question-types';
import { askExportQuestions } from '../shared/export-questions';
import ExportResponsesDialog from '../shared/export-responses-dialog.vue';
import ImportDialog from '../shared/import-dialog.vue';
import CreateDialog from './modules/create-dialog.vue';
import ShareDialog from './modules/share-dialog.vue';

/**
 * 问卷管理 → 我的问卷：卡片列表 + 状态筛选 + 搜索；新建 / 编辑 / 发布 / 分享 / 统计 / 复制 / 另存模板 / 删除。
 * 管理员看企业全部问卷（可切「只看我的」），普通成员只看自己的。
 */
defineOptions({ name: 'SurveyList' });

const router = useRouter();

const me = ref<SurveyMe | null>(null);
const loading = ref(false);
const items = ref<SurveyBrief[]>([]);
const total = ref(0);
const page = ref(1);
const pageSize = ref(12);
const status = ref<SurveyStatus | ''>('');
const keyword = ref('');
const scope = ref<'' | 'mine'>('');

const createVisible = ref(false);
const shareVisible = ref(false);
const shareTarget = ref<SurveyBrief | null>(null);
const importVisible = ref(false);
const exportVisible = ref(false);
const exportTarget = ref<SurveyBrief | null>(null);

const statusTabs: { value: SurveyStatus | ''; label: string }[] = [
  { value: '', label: '全部' },
  { value: 'draft', label: '草稿' },
  { value: 'published', label: '收集中' },
  { value: 'paused', label: '已暂停' },
  { value: 'ended', label: '已结束' },
];

async function load() {
  loading.value = true;
  try {
    const res = await fetchSurveys({
      status: status.value,
      keyword: keyword.value.trim(),
      scope: scope.value,
      page: page.value,
      page_size: pageSize.value,
    });
    items.value = res.data;
    total.value = res.meta.total;
  } catch (e) {
    ElMessage.error(surveyErrorMessage(e, '加载失败'));
  } finally {
    loading.value = false;
  }
}

onMounted(async () => {
  try {
    me.value = await fetchSurveyMe();
  } catch {
    me.value = null;
  }
  await load();
});

watch([status, scope], () => {
  page.value = 1;
  void load();
});

let searchTimer: ReturnType<typeof setTimeout> | null = null;
watch(keyword, () => {
  if (searchTimer) clearTimeout(searchTimer);
  searchTimer = setTimeout(() => {
    page.value = 1;
    void load();
  }, 350);
});

const canManageAll = computed(() => me.value?.can_manage_all ?? false);
const canImport = computed(() => me.value?.features?.import ?? false);

// ---------- 导航 ----------

function openEditor(id: number) {
  const r = router.resolve({ name: 'survey-editor', query: { id: String(id) } });
  window.open(r.href, '_blank');
}

function openStats(s: SurveyBrief) {
  router.push({ name: 'survey_stats', query: { id: String(s.id) } });
}

function openTemplates() {
  createVisible.value = false;
  router.push({ name: 'survey_template' });
}

function share(s: SurveyBrief) {
  shareTarget.value = s;
  shareVisible.value = true;
}

// ---------- 操作 ----------

async function run(action: () => Promise<unknown>, ok: string) {
  try {
    await action();
    if (ok) ElMessage.success(ok);
    await load();
  } catch (e) {
    ElMessage.error(surveyErrorMessage(e, '操作失败'));
  }
}

async function publish(s: SurveyBrief) {
  if (s.question_count === 0) {
    ElMessage.warning('问卷还没有题目，先去编辑器添加几道题吧');
    return;
  }
  if (s.status !== 'draft') {
    try {
      await ElMessageBox.confirm('发布新版本后，之后的答卷按新版本统计；已收集的答卷保留。', '发布更新', { type: 'info', confirmButtonText: '发布' });
    } catch {
      return;
    }
  }
  await run(() => transitionSurvey(s.id, 'publish'), '已发布，可以分享链接了');
}

async function remove(s: SurveyBrief) {
  try {
    await ElMessageBox.confirm(
      s.response_count > 0 ? `「${s.title}」已有 ${s.response_count} 份答卷，删除后无法恢复。` : `删除「${s.title}」？`,
      '确认删除',
      { type: 'warning', confirmButtonText: '删除', confirmButtonClass: 'el-button--danger' },
    );
  } catch {
    return;
  }
  await run(() => deleteSurvey(s.id), '已删除');
}

async function saveTemplate(s: SurveyBrief) {
  let name = '';
  try {
    const r = await ElMessageBox.prompt('模板名称', '另存为模板', { inputValue: s.title, inputPattern: /\S+/, inputErrorMessage: '请输入名称' });
    name = r.value.trim();
  } catch {
    return;
  }
  await run(() => saveSurveyAsTemplate(s.id, { name }), '已保存到模板中心');
}

function onCommand(cmd: string, s: SurveyBrief) {
  switch (cmd) {
    case 'pause':
      void run(() => transitionSurvey(s.id, 'pause'), '已暂停收集');
      break;
    case 'resume':
      void run(() => transitionSurvey(s.id, 'resume'), '已恢复收集');
      break;
    case 'end':
      void ElMessageBox.confirm('结束后将不再接收新答卷（可在菜单里重新开启）。', '结束收集', { type: 'warning' })
        .then(() => run(() => transitionSurvey(s.id, 'end'), '已结束'))
        .catch(() => undefined);
      break;
    case 'copy':
      void run(() => copySurvey(s.id), '已复制为新草稿');
      break;
    case 'template':
      void saveTemplate(s);
      break;
    case 'export-questions':
      void askExportQuestions(s, Boolean(s.is_exam));
      break;
    case 'export-responses':
      exportTarget.value = s;
      exportVisible.value = true;
      break;
    case 'delete':
      void remove(s);
      break;
    default:
  }
}

function coverStyle(s: SurveyBrief) {
  if (s.cover) return { backgroundImage: `url(${s.cover})` };
  return { background: `linear-gradient(135deg, ${s.theme_color} 0%, ${s.theme_color}99 100%)` };
}
</script>

<template>
  <div class="survey-list">
    <header class="survey-list__bar">
      <div class="survey-list__filters">
        <ElRadioGroup v-model="status" size="default">
          <ElRadioButton v-for="t in statusTabs" :key="t.value" :value="t.value">{{ t.label }}</ElRadioButton>
        </ElRadioGroup>
        <ElRadioGroup v-if="canManageAll" v-model="scope" size="default">
          <ElRadioButton value="">企业全部</ElRadioButton>
          <ElRadioButton value="mine">只看我的</ElRadioButton>
        </ElRadioGroup>
        <ElInput v-model="keyword" placeholder="搜索问卷标题" clearable :prefix-icon="Search" class="survey-list__search" />
      </div>
      <div class="survey-list__actions">
        <ElButton :icon="Refresh" circle :loading="loading" @click="load" />
        <ElButton type="primary" :icon="Plus" @click="createVisible = true">新建问卷</ElButton>
      </div>
    </header>

    <ElSkeleton v-if="loading && !items.length" :rows="6" animated class="p-16px" />

    <ElEmpty v-else-if="!items.length" description="还没有问卷" class="mt-40px">
      <ElButton type="primary" :icon="Plus" @click="createVisible = true">新建第一份问卷</ElButton>
    </ElEmpty>

    <div v-else class="survey-list__grid">
      <article v-for="s in items" :key="s.id" class="card">
        <div class="card__cover" :style="coverStyle(s)" @click="openEditor(s.id)">
          <ElTag :type="STATUS_META[s.status]?.type" size="small" effect="dark" class="card__status">
            {{ STATUS_META[s.status]?.label }}
          </ElTag>
          <ElTag v-if="s.is_exam" size="small" type="warning" effect="light" class="ml-4px">考试</ElTag>
          <ElTooltip v-if="s.access === 'login'" content="需登录填写" placement="top">
            <span class="card__lock"><ElIcon><Lock /></ElIcon></span>
          </ElTooltip>
          <span v-if="s.has_unpublished_changes && s.status !== 'draft'" class="card__dirty">有未发布的修改</span>
        </div>
        <div class="card__body">
          <h3 class="card__title" :title="s.title" @click="openEditor(s.id)">{{ s.title }}</h3>
          <div class="card__meta">
            <span>{{ s.question_count }} 题</span>
            <span class="card__dot" />
            <span>{{ s.response_count }} 份答卷</span>
            <template v-if="canManageAll && s.owner_name">
              <span class="card__dot" />
              <span class="card__owner"><ElIcon><User /></ElIcon>{{ s.owner_name }}</span>
            </template>
          </div>
          <div class="card__time">更新于 {{ formatTime(s.updated_at) }}</div>
        </div>
        <footer class="card__foot">
          <ElButton size="small" text :icon="EditPen" @click="openEditor(s.id)">编辑</ElButton>
          <ElButton size="small" text :icon="DataAnalysis" @click="openStats(s)">统计</ElButton>
          <ElButton size="small" text :icon="Share" @click="share(s)">分享</ElButton>
          <span class="flex-1" />
          <ElButton v-if="s.status === 'draft'" size="small" type="primary" @click="publish(s)">发布</ElButton>
          <ElButton v-else-if="s.has_unpublished_changes" size="small" type="warning" plain @click="publish(s)">发布更新</ElButton>
          <ElDropdown trigger="click" @command="(c: string) => onCommand(c, s)">
            <ElButton size="small" text :icon="MoreFilled" />
            <template #dropdown>
              <ElDropdownMenu>
                <ElDropdownItem v-if="s.status === 'published'" command="pause">暂停收集</ElDropdownItem>
                <ElDropdownItem v-if="s.status === 'paused' || s.status === 'ended'" command="resume">恢复收集</ElDropdownItem>
                <ElDropdownItem v-if="s.status === 'published' || s.status === 'paused'" command="end">结束收集</ElDropdownItem>
                <ElDropdownItem command="copy" divided>复制问卷</ElDropdownItem>
                <ElDropdownItem command="template">另存为模板</ElDropdownItem>
                <ElDropdownItem v-if="canImport" command="export-questions" divided>导出题目</ElDropdownItem>
                <ElDropdownItem v-if="s.response_count" command="export-responses" :divided="!canImport">导出答卷</ElDropdownItem>
                <ElDropdownItem command="delete" divided><span class="text-danger">删除</span></ElDropdownItem>
              </ElDropdownMenu>
            </template>
          </ElDropdown>
        </footer>
      </article>
    </div>

    <div v-if="total > pageSize" class="survey-list__pager">
      <ElPagination
        v-model:current-page="page"
        :page-size="pageSize"
        :total="total"
        layout="prev, pager, next, total"
        background
        @current-change="load"
      />
    </div>

    <CreateDialog
      v-model="createVisible"
      :can-import="canImport"
      @created="openEditor($event); load()"
      @templates="openTemplates"
      @import="createVisible = false; importVisible = true"
    />
    <ImportDialog v-model="importVisible" @imported="openEditor($event); load()" />
    <ExportResponsesDialog v-if="exportTarget" v-model="exportVisible" :survey="exportTarget" :advanced="me?.features?.export_v2 ?? false" />
    <ShareDialog v-model="shareVisible" :survey="shareTarget" />
  </div>
</template>

<style scoped lang="scss">
.survey-list {
  min-height: 100%;
  padding: 16px;
}
.survey-list__bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 16px;
}
.survey-list__filters {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 12px;
}
.survey-list__search {
  width: 240px;
}
.survey-list__actions {
  display: flex;
  gap: 8px;
}
.survey-list__grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
  gap: 16px;
}
.survey-list__pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 16px;
}

.card {
  display: flex;
  flex-direction: column;
  overflow: hidden;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 14px;
  background: var(--el-bg-color);
  transition: transform 0.15s, box-shadow 0.15s;

  &:hover {
    transform: translateY(-2px);
    box-shadow: 0 10px 28px rgb(15 23 42 / 10%);
  }
}
.card__cover {
  position: relative;
  height: 96px;
  background-position: center;
  background-size: cover;
  cursor: pointer;
}
.card__status {
  position: absolute;
  top: 10px;
  left: 10px;
  border: none;
}
.card__lock {
  position: absolute;
  top: 10px;
  right: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  width: 24px;
  height: 24px;
  border-radius: 50%;
  background: rgb(255 255 255 / 85%);
  color: #475569;
}
.card__dirty {
  position: absolute;
  right: 10px;
  bottom: 8px;
  padding: 2px 8px;
  border-radius: 10px;
  background: rgb(0 0 0 / 35%);
  color: #fff;
  font-size: 11px;
}
.card__body {
  padding: 12px 14px 6px;
}
.card__title {
  margin: 0 0 6px;
  overflow: hidden;
  font-size: 15px;
  font-weight: 600;
  line-height: 1.4;
  white-space: nowrap;
  text-overflow: ellipsis;
  cursor: pointer;

  &:hover {
    color: var(--el-color-primary);
  }
}
.card__meta {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 12.5px;
  color: var(--el-text-color-secondary);
}
.card__dot {
  width: 3px;
  height: 3px;
  border-radius: 50%;
  background: var(--el-border-color);
}
.card__owner {
  display: inline-flex;
  align-items: center;
  gap: 2px;
}
.card__time {
  margin-top: 4px;
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}
.card__foot {
  display: flex;
  align-items: center;
  gap: 2px;
  padding: 6px 8px 8px;
  border-top: 1px dashed var(--el-border-color-lighter);
}
.text-danger {
  color: var(--el-color-danger);
}
</style>
