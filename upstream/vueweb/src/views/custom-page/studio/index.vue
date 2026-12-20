<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, provide, ref } from 'vue';
import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router';
import { ElButton, ElIcon, ElMessage, ElMessageBox, ElTooltip } from 'element-plus';
import { ArrowLeft } from '@element-plus/icons-vue';
import { CustomPageError } from '@/service/api/custom-page';
import PublishScopeDialog from '@/views/basic-settings/cube-system/column-config/publish-form/index.vue';
import ChatPanel from './chat-panel.vue';
import CodeTab from './code-tab.vue';
import ManifestTab from './manifest-tab.vue';
import PlanTab from './plan-tab.vue';
import PreviewTab from './preview-tab.vue';
import PublishDialog from './publish-dialog.vue';
import TemplatePicker from './template-picker.vue'; // 平台后台 X5：从平台模板创建
import VersionsTab from './versions-tab.vue';
import { assistantKey, useAssistant } from './use-assistant';
import { type StudioTab, studioKey, useStudio } from './use-studio';
import '@/views/ai-tools/shared/ui.scss';
import './studio.scss';

/**
 * 自定义页面的设计工作台：左边跟页面助手对话，右边是 预览 / 方案 / 清单 / 代码 / 版本。
 * 从「栏目配置」里这种栏目的「设计页面」进来（地址上带系统号、栏目号）；栏目还没有页面就先建一个空的。
 * 不用助手也能用：代码和清单可以手写，保存、预览、发布都在这里。
 */
defineOptions({ name: 'CustomPageStudio' });

const route = useRoute();
const router = useRouter();

function queryText(key: string): string {
  const value = route.query[key];
  return typeof value === 'string' ? value : '';
}

const systemId = computed(() => Number(queryText('systemAppId')) || 0);
const columnId = computed(() => Number(queryText('columnId')) || 0);
const nodeId = computed(() => queryText('nodeId') || (columnId.value ? String(columnId.value) : ''));
const nodeName = computed(() => queryText('nodeName'));

const studio = useStudio({
  systemId: () => systemId.value,
  columnId: () => columnId.value,
  columnName: () => nodeName.value,
});
provide(studioKey, studio);

const assistant = useAssistant({
  pageId: () => studio.page.value?.id ?? null,
  // 助手存了新的一版：把版本取回来，预览切到最新
  onVersion: () => {
    studio.refresh({ follow: true }).catch(() => undefined);
  },
  // 有方案在等人定：切到「方案」
  onPlan: () => {
    studio.activeTab.value = 'plan';
  },
  // 一轮没结束（在干活、在等回答、在等确认方案）的时候不让手改，免得两边各存各的
  onBusy: (busy) => {
    studio.assistantBusy.value = busy;
    if (!busy) studio.refresh({ follow: false }).catch(() => undefined);
  },
});
provide(assistantKey, assistant);

const chatRef = ref<InstanceType<typeof ChatPanel> | null>(null);
const publishVisible = ref(false);
const publishVersionId = ref<number | null>(null);
const scopeVisible = ref(false);
const scopeFullscreen = ref(false);
/** 「谁能打开」的对话框用到才挂上，不用的时候不占地方 */
const scopeMounted = ref(false);
const unpublishing = ref(false);

const TABS: Array<{ key: StudioTab; label: string }> = [
  { key: 'preview', label: '预览' },
  { key: 'plan', label: '方案' },
  { key: 'manifest', label: '清单' },
  { key: 'code', label: '代码' },
  { key: 'versions', label: '版本' },
];

const pageName = computed(() => studio.page.value?.name || nodeName.value || '自定义页面');
const head = computed(() => studio.head.value);
const live = computed(() => studio.publishedVersion.value);

const stateLine = computed(() => {
  if (!head.value) return { cls: '', text: '还没有内容' };
  if (!studio.isPublished.value) return { cls: '', text: '还没有发布，系统里看不到' };
  if (studio.publishedIsLatest.value) return { cls: 'is-published', text: `已发布，线上是第 ${live.value?.version_no ?? ''} 版` };
  return {
    cls: 'is-warn',
    text: `线上是第 ${live.value?.version_no ?? ''} 版，最新的第 ${head.value.version_no} 版还没发布`,
  };
});

/** 现在为什么不能发布；能发布是空字符串 */
const publishBlock = computed(() => {
  if (!head.value) return '还没有可以发布的版本';
  if (studio.assistantBusy.value) return '页面助手这一轮还没结束，等它做完或者让它停下';
  if (studio.dirty.value) return '有没保存的修改，先保存';
  if (head.value.build_status !== 'ok') return '最新一版没有编译通过';
  if (studio.publishedIsLatest.value) return '线上已经是最新一版';
  return '';
});

const tabDots = computed<Record<StudioTab, '' | 'amber' | 'blue'>>(() => ({
  preview: '',
  plan: assistant.pendingPlan.value ? 'blue' : '',
  manifest: studio.manifestDirty.value ? 'amber' : '',
  code: studio.codeDirty.value ? 'amber' : '',
  versions: '',
}));

function startPublish(versionId?: number) {
  const id = versionId ?? head.value?.id ?? null;
  if (!id) return;
  if (versionId === undefined && publishBlock.value) {
    ElMessage.info(publishBlock.value);
    return;
  }
  publishVersionId.value = id;
  publishVisible.value = true;
}

async function unpublish() {
  try {
    await ElMessageBox.confirm(
      '撤下以后，系统里的人打开这个栏目会看到「还没有发布」。各个版本都留着，随时可以再发布。',
      '把页面从线上撤下来？',
      { confirmButtonText: '撤下', cancelButtonText: '取消', type: 'warning' },
    );
  } catch {
    return;
  }
  unpublishing.value = true;
  try {
    await studio.unpublish();
    ElMessage.success('已经撤下，系统里现在看不到这个页面');
  } catch (error) {
    ElMessage.error(error instanceof CustomPageError ? error.message : '没有撤下来，请稍后再试');
  } finally {
    unpublishing.value = false;
  }
}

function leave() {
  router
    .push({
      name: 'basic-settings_cube-system' as never,
      query: { systemAppId: String(systemId.value || ''), ...(queryText('nodeId') ? { nodeId: queryText('nodeId') } : {}) },
    })
    .catch(() => undefined);
}

/**
 * 上游的发布范围对话框只在「打开」这个变化上去取成员和现有的范围（它的 watch 不带 immediate）。
 * 头一回要先把它挂上、等一拍再打开；挂上的同时就打开，它什么也不取，对话框里是空的。
 */
async function openScope() {
  if (!scopeMounted.value) {
    scopeMounted.value = true;
    await nextTick();
  }
  scopeVisible.value = true;
}

function askAssistant() {
  chatRef.value?.focus();
}

function onTabKey(event: KeyboardEvent, index: number) {
  if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') return;
  event.preventDefault();
  const next = (index + (event.key === 'ArrowRight' ? 1 : TABS.length - 1)) % TABS.length;
  studio.activeTab.value = TABS[next].key;
  const el = (event.currentTarget as HTMLElement).parentElement?.children[next] as HTMLElement | undefined;
  el?.focus();
}

function onBeforeUnload(event: BeforeUnloadEvent) {
  if (!studio.dirty.value) return;
  event.preventDefault();
  event.returnValue = '';
}

onBeforeRouteLeave(async () => {
  if (!studio.dirty.value) return true;
  try {
    await ElMessageBox.confirm('「代码」或「清单」里有没保存的修改，离开以后就没有了。', '不保存就离开？', {
      confirmButtonText: '离开',
      cancelButtonText: '留在这里',
      type: 'warning',
    });
    return true;
  } catch {
    return false;
  }
});

onMounted(async () => {
  window.addEventListener('beforeunload', onBeforeUnload);
  await studio.init();
  if (studio.phase.value === 'ready') assistant.start().catch(() => undefined);
});

onBeforeUnmount(() => {
  window.removeEventListener('beforeunload', onBeforeUnload);
});
</script>

<template>
  <div class="pgs ai-tools">
    <header class="pgs-top">
      <button type="button" class="pgs-top__back" @click="leave">
        <ElIcon><ArrowLeft /></ElIcon>
        栏目配置
      </button>
      <i class="pgs-top__sep" aria-hidden="true" />
      <h1 class="pgs-top__name" :title="pageName">{{ pageName }}</h1>
      <div class="pgs-top__state">
        <span v-if="studio.phase.value === 'ready'" class="atx-status" :class="stateLine.cls">{{ stateLine.text }}</span>
      </div>
      <div v-if="studio.phase.value === 'ready'" class="pgs-top__actions">
        <TemplatePicker />
        <ElButton v-if="studio.isPublished.value" text @click="openScope">设置谁能打开</ElButton>
        <ElButton v-if="studio.isPublished.value" :loading="unpublishing" @click="unpublish">撤下</ElButton>
        <ElTooltip :content="publishBlock" :disabled="!publishBlock" placement="bottom">
          <!-- 包一层：禁用的按钮自己不出提示 -->
          <span>
            <ElButton type="primary" :disabled="publishBlock !== ''" @click="startPublish()">
              {{ studio.isPublished.value ? '发布最新一版' : '发布' }}
            </ElButton>
          </span>
        </ElTooltip>
      </div>
    </header>

    <!-- 正在打开 -->
    <div v-if="studio.phase.value === 'loading'" class="pgs-skeleton" aria-busy="true" aria-label="正在打开工作台">
      <div class="pgs-skeleton__col"><div class="pgs-skeleton__bar" style="width: 40%" /><div class="pgs-skeleton__bar" style="width: 72%" /></div>
      <div class="pgs-skeleton__col"><div class="pgs-skeleton__bar" style="width: 28%" /><div class="pgs-skeleton__block" /></div>
    </div>

    <!-- 打不开 -->
    <div v-else-if="studio.phase.value !== 'ready'" class="pgs-empty pgs-fail">
      <h2 class="pgs-empty__title">
        <template v-if="studio.phase.value === 'denied'">你没有这个栏目的设计权限</template>
        <template v-else-if="studio.phase.value === 'invalid'">找不到要设计的栏目</template>
        <template v-else>工作台没有打开</template>
      </h2>
      <p class="pgs-empty__desc">
        <template v-if="studio.phase.value === 'denied'">设计自定义页面要有这个系统的管理权限。需要的话请联系系统管理员。</template>
        <template v-else>{{ studio.phaseMessage.value }}</template>
      </p>
      <div class="pgs-empty__actions">
        <ElButton v-if="studio.phase.value === 'error'" type="primary" @click="studio.init()">再试一次</ElButton>
        <ElButton @click="leave">回栏目配置</ElButton>
      </div>
    </div>

    <div v-else class="pgs-body">
      <aside class="pgs-chat">
        <ChatPanel ref="chatRef" />
      </aside>

      <main class="pgs-main">
        <div class="pgs-tabs" role="tablist" aria-label="工作台">
          <button
            v-for="(tab, index) in TABS"
            :id="`pgs-tab-${tab.key}`"
            :key="tab.key"
            type="button"
            role="tab"
            class="pgs-tab"
            :class="{ 'is-active': studio.activeTab.value === tab.key }"
            :aria-selected="studio.activeTab.value === tab.key"
            :tabindex="studio.activeTab.value === tab.key ? 0 : -1"
            @click="studio.activeTab.value = tab.key"
            @keydown="onTabKey($event, index)"
          >
            {{ tab.label }}
            <i
              v-if="tabDots[tab.key]"
              class="pgs-tab__dot"
              :class="{ 'pgs-tab__dot--blue': tabDots[tab.key] === 'blue' }"
              :title="tabDots[tab.key] === 'blue' ? '有方案在等你确认' : '有没保存的修改'"
            />
          </button>
        </div>

        <!-- 预览和代码一直留着（切走不重开页面、不丢光标位置），别的用到才画 -->
        <PreviewTab v-show="studio.activeTab.value === 'preview'" role="tabpanel" @ask-assistant="askAssistant" />
        <PlanTab v-if="studio.activeTab.value === 'plan'" role="tabpanel" />
        <ManifestTab v-if="studio.activeTab.value === 'manifest'" role="tabpanel" />
        <CodeTab v-show="studio.activeTab.value === 'code'" role="tabpanel" />
        <VersionsTab v-if="studio.activeTab.value === 'versions'" role="tabpanel" @publish="startPublish" />
      </main>
    </div>

    <PublishDialog v-model:visible="publishVisible" :version-id="publishVersionId" @scope="openScope" />
    <PublishScopeDialog
      v-if="scopeMounted"
      v-model="scopeVisible"
      v-model:fullscreen="scopeFullscreen"
      kind="custom_page"
      :form-name="pageName"
      :node-name="pageName"
      :system-app-id="systemId"
      :column-id="columnId"
      :form-id="nodeId"
      :node-id="nodeId"
    />
  </div>
</template>
