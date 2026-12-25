<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElAlert, ElButton, ElDropdown, ElDropdownItem, ElDropdownMenu, ElEmpty, ElIcon, ElSkeleton, ElTabPane, ElTabs, ElTag, ElTooltip } from 'element-plus';
import { ArrowDown, ArrowLeft, Check, Iphone, Loading, Share, Warning } from '@element-plus/icons-vue';
import ShareDialog from '@/views/survey/list/modules/share-dialog.vue';
import ImportDialog from '@/views/survey/shared/import-dialog.vue';
import { askExportQuestions } from '@/views/survey/shared/export-questions';
import { STATUS_META } from '@/views/survey/shared/question-types';
import { useEditor } from './composables/use-editor';
import Canvas from './modules/canvas.vue';
import LogicProps from './modules/logic-props.vue';
import PhonePreview from './modules/phone-preview.vue';
import QuestionProps from './modules/question-props.vue';
import SurveyProps from './modules/survey-props.vue';
import TypePanel from './modules/type-panel.vue';

/**
 * 问卷可视化编辑器（blank 布局，独立页签打开）：/survey-editor?id=<问卷id>
 * 左：题型库 ｜ 中：画布 ｜ 右：属性（题目 / 逻辑 / 问卷） ｜ 可选：手机实时预览
 */
defineOptions({ name: 'SurveyEditor' });

const route = useRoute();
const router = useRouter();
const surveyId = (() => {
  const raw = route.query.id;
  const n = Number(Array.isArray(raw) ? raw[0] : raw);
  return Number.isInteger(n) && n > 0 ? n : 0;
})();

const editor = useEditor(surveyId);
const { survey, schema, settings, selected, saveState, saveError, publishing } = editor;

type Focus = 'question' | 'header' | 'ending';
const focus = ref<Focus>('question');
const tab = ref<'question' | 'logic' | 'survey'>('question');
const previewOpen = ref(true);
const shareVisible = ref(false);
const importVisible = ref(false);
/** 这次打开页面后刚导入过：顶部给一条可撤销的提示 */
const justImported = ref(false);

watch(
  () => editor.selectedId.value,
  (v) => {
    if (v) {
      focus.value = 'question';
      if (tab.value === 'survey') tab.value = 'question';
    }
  },
);

function selectHeader() {
  focus.value = 'header';
  editor.selectedId.value = null;
  tab.value = 'survey';
}
function selectEnding() {
  focus.value = 'ending';
  editor.selectedId.value = null;
  tab.value = 'survey';
}

const surveySection = computed<'theme' | 'ending' | 'all'>(() => (focus.value === 'ending' ? 'ending' : focus.value === 'header' ? 'theme' : 'all'));

const previewUrl = computed(() => (editor.previewBase.value ? `${editor.previewBase.value.replace(/\/$/, '')}/preview` : ''));

const saveLabel = computed(() => {
  switch (saveState.value) {
    case 'dirty':
      return '有改动，稍后自动保存';
    case 'saving':
      return '保存中…';
    case 'saved':
      return editor.lastSavedAt.value ? `已保存 ${editor.lastSavedAt.value.toLocaleTimeString().slice(0, 5)}` : '已保存';
    case 'conflict':
      return '在别处改过了，已停止保存';
    case 'error':
      return `保存失败：${saveError.value}`;
    default:
      return '所有更改已保存';
  }
});

const publishLabel = computed(() => {
  if (!survey.value) return '发布';
  if (survey.value.published_version === 0) return '发布';
  return survey.value.has_unpublished_changes || saveState.value !== 'idle' ? '发布更新' : '已是最新';
});

function onStatusCommand(cmd: string | number | object) {
  if (cmd === 'pause' || cmd === 'resume' || cmd === 'end') void editor.transition(cmd);
}

async function onIoCommand(cmd: string | number | object) {
  if (cmd === 'undo') {
    await editor.undoImport();
    if (!survey.value?.last_import) justImported.value = false;
    return;
  }
  // 导入和导出都以服务器上的草稿为准，先把手上的改动存好
  await editor.flush();
  if (editor.saveBlocked()) return;
  if (cmd === 'import') importVisible.value = true;
  if (cmd === 'export' && survey.value) await askExportQuestions(survey.value, Boolean(schema.exam?.enabled));
}

async function onImported() {
  await editor.load();
  justImported.value = true;
}

async function onPublish() {
  const res = await editor.publish();
  if (res) shareVisible.value = true;
}

async function back() {
  await editor.flush();
  if (window.history.length > 1 && document.referrer.includes(location.host)) {
    router.back();
  } else {
    window.close();
    setTimeout(() => router.push({ name: 'survey_list' }), 200);
  }
}

onMounted(() => editor.load());

document.title = '问卷编辑器';
watch(
  () => schema.title,
  (t) => {
    document.title = t ? `${t} - 问卷编辑器` : '问卷编辑器';
  },
);
</script>

<template>
  <div class="ed">
    <!-- 顶栏 -->
    <header class="ed__top">
      <div class="ed__left">
        <ElButton text :icon="ArrowLeft" @click="back">返回</ElButton>
        <div class="ed__divider" />
        <span class="ed__name" :title="schema.title">{{ schema.title || '未命名问卷' }}</span>
        <ElTag v-if="survey" :type="STATUS_META[survey.status]?.type" size="small" effect="light">{{ STATUS_META[survey.status]?.label }}</ElTag>
        <ElTag v-if="survey && survey.published_version > 0" size="small" type="info" effect="plain">v{{ survey.published_version }}</ElTag>
      </div>
      <div class="ed__center">
        <span class="ed__save" :class="`is-${saveState}`">
          <ElIcon v-if="saveState === 'saving'" class="is-loading"><Loading /></ElIcon>
          <ElIcon v-else-if="saveState === 'error' || saveState === 'conflict'"><Warning /></ElIcon>
          <ElIcon v-else-if="saveState === 'saved' || saveState === 'idle'"><Check /></ElIcon>
          {{ saveLabel }}
        </span>
        <ElButton v-if="saveState === 'error' || saveState === 'dirty'" text size="small" type="primary" @click="editor.flush()">立即保存</ElButton>
        <ElButton v-if="saveState === 'conflict'" text size="small" type="primary" @click="editor.askReload()">刷新</ElButton>
      </div>
      <div class="ed__right">
        <ElTooltip :content="previewOpen ? '收起手机预览' : '展开手机预览'">
          <ElButton :icon="Iphone" :type="previewOpen ? 'primary' : 'default'" plain @click="previewOpen = !previewOpen" />
        </ElTooltip>
        <ElDropdown v-if="survey && editor.me.value?.features?.import" trigger="click" @command="onIoCommand">
          <ElButton>
            导入 / 导出
            <ElIcon class="ml-4px"><ArrowDown /></ElIcon>
          </ElButton>
          <template #dropdown>
            <ElDropdownMenu>
              <ElDropdownItem command="import">从 Excel 导入题目</ElDropdownItem>
              <ElDropdownItem command="export">导出题目</ElDropdownItem>
              <ElDropdownItem v-if="survey.last_import" command="undo" divided>撤销最近一次导入（{{ survey.last_import.count }} 题）</ElDropdownItem>
            </ElDropdownMenu>
          </template>
        </ElDropdown>
        <ElButton :icon="Share" :disabled="!survey" @click="shareVisible = true">分享</ElButton>
        <ElDropdown v-if="survey && survey.status !== 'draft'" trigger="click" @command="onStatusCommand">
          <ElButton>
            状态
            <ElIcon class="ml-4px"><ArrowDown /></ElIcon>
          </ElButton>
          <template #dropdown>
            <ElDropdownMenu>
              <ElDropdownItem v-if="survey.status === 'published'" command="pause">暂停收集</ElDropdownItem>
              <ElDropdownItem v-if="survey.status === 'paused'" command="resume">恢复收集</ElDropdownItem>
              <ElDropdownItem v-if="survey.status !== 'ended'" command="end" divided>结束收集</ElDropdownItem>
              <ElDropdownItem v-else command="resume">重新开启</ElDropdownItem>
            </ElDropdownMenu>
          </template>
        </ElDropdown>
        <ElButton type="primary" :loading="publishing" :disabled="!survey || publishLabel === '已是最新'" @click="onPublish">
          {{ publishLabel }}
        </ElButton>
      </div>
    </header>

    <ElAlert v-if="justImported && survey?.last_import" type="success" class="ed__imported" @close="justImported = false">
      <template #title>
        刚从 Excel 导入了 {{ survey.last_import.count }} 题，现在还是草稿，发布后才对外生效。
        <ElButton link type="primary" size="small" @click="onIoCommand('undo')">撤销这次导入</ElButton>
      </template>
    </ElAlert>

    <!-- 主体 -->
    <ElSkeleton v-if="editor.loading.value" :rows="10" animated class="p-24px" />
    <ElEmpty v-else-if="editor.loadError.value" :description="editor.loadError.value" class="mt-80px">
      <ElButton @click="editor.load()">重试</ElButton>
    </ElEmpty>

    <div v-else class="ed__body" :class="{ 'has-preview': previewOpen }">
      <TypePanel class="ed__pane ed__pane--types" @add="editor.addQuestion($event)" />

      <Canvas
        class="ed__pane ed__pane--canvas"
        :editor="editor"
        :header-selected="focus === 'header'"
        :ending-selected="focus === 'ending'"
        @select-header="selectHeader"
        @select-ending="selectEnding"
      />

      <aside class="ed__pane ed__pane--props">
        <ElTabs v-model="tab" class="ed__tabs" stretch>
          <ElTabPane name="question" label="题目设置" :disabled="!selected">
            <QuestionProps v-if="selected" :key="selected.id" :q="selected" :exam="schema.exam?.enabled" @change-type="editor.changeType(selected.id, $event)" />
          </ElTabPane>
          <ElTabPane name="logic" label="逻辑设置" :disabled="!selected">
            <LogicProps v-if="selected" :key="selected.id" :q="selected" :schema="schema" />
          </ElTabPane>
          <ElTabPane name="survey" label="问卷设置">
            <SurveyProps :schema="schema" :settings="settings" :section="surveySection" />
          </ElTabPane>
        </ElTabs>
        <div v-if="!selected && tab !== 'survey'" class="ed__props-empty">点击画布中的题目进行设置</div>
      </aside>

      <PhonePreview v-if="previewOpen && previewUrl" class="ed__pane ed__pane--preview" :schema="schema" :settings="settings" :preview-url="previewUrl" />
    </div>

    <ShareDialog v-if="survey" v-model="shareVisible" :survey="survey" />
    <ImportDialog v-if="survey" v-model="importVisible" :survey="survey" @imported="onImported" />
  </div>
</template>

<style scoped lang="scss">
.ed {
  display: flex;
  flex-direction: column;
  height: 100vh;
  overflow: hidden;
  background: var(--el-fill-color-light);
}
.ed__top {
  display: grid;
  grid-template-columns: 1fr auto 1fr;
  align-items: center;
  height: 52px;
  padding: 0 12px;
  border-bottom: 1px solid var(--el-border-color-lighter);
  background: var(--el-bg-color);
  flex-shrink: 0;
}
.ed__imported {
  flex-shrink: 0;
  border-radius: 0;
}
.ed__left,
.ed__right {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
}
.ed__right {
  justify-content: flex-end;
}
.ed__divider {
  width: 1px;
  height: 18px;
  background: var(--el-border-color);
}
.ed__name {
  max-width: 320px;
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
  font-size: 14px;
  font-weight: 600;
}
.ed__center {
  display: flex;
  align-items: center;
  gap: 4px;
}
.ed__save {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  font-size: 12.5px;
  color: var(--el-text-color-secondary);

  &.is-saved,
  &.is-idle {
    color: var(--el-color-success);
  }
  &.is-error,
  &.is-conflict {
    color: var(--el-color-danger);
  }
}
.ed__body {
  display: grid;
  flex: 1;
  grid-template-columns: 220px 1fr 340px;
  min-height: 0;

  &.has-preview {
    grid-template-columns: 220px 1fr 340px 360px;
  }
}
.ed__pane {
  min-height: 0;
  border-right: 1px solid var(--el-border-color-lighter);
  background: var(--el-bg-color);

  &:last-child {
    border-right: none;
  }
  &--canvas {
    background: var(--el-fill-color-light);
  }
  &--props {
    position: relative;
    display: flex;
    flex-direction: column;
    overflow: hidden;
  }
}
.ed__tabs {
  display: flex;
  flex-direction: column;
  height: 100%;

  :deep(.el-tabs__header) {
    margin: 0;
    padding: 0 8px;
    flex-shrink: 0;
  }
  :deep(.el-tabs__content) {
    flex: 1;
    overflow: auto;
    padding: 12px 14px 40px;
  }
}
.ed__props-empty {
  position: absolute;
  inset: 48px 0 0;
  display: flex;
  align-items: center;
  justify-content: center;
  background: var(--el-bg-color);
  color: var(--el-text-color-placeholder);
  font-size: 13px;
  pointer-events: none;
}
</style>
