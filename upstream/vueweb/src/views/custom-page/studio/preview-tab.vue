<script setup lang="ts">
import { computed, inject, onBeforeUnmount, onMounted, ref } from 'vue';
import { ElButton, ElMessage, ElMessageBox, ElTooltip } from 'element-plus';
import { FullScreen, Refresh } from '@element-plus/icons-vue';
import { useAuthStore } from '@/store/modules/auth';
import CustomPageHost from '../host.vue';
import { authorText, shortTime, studioKey } from './use-studio';

/**
 * 「预览」：把正在看的那一版用真数据打开（和系统里看到的是同一个东西，只是不用先发布）。
 * 没编译通过的版本打不开，这里把出错的地方列出来，而不是留一片白。
 */
defineOptions({ name: 'CustomPageStudioPreview' });

const emit = defineEmits<{
  /** 想让助手来做：把输入框点亮 */
  'ask-assistant': [];
}>();

const studio = inject(studioKey)!;
const auth = useAuthStore();

type WidthMode = 'fit' | '1440' | '1920';
const WIDTHS: Array<{ value: WidthMode; label: string; tip: string }> = [
  { value: 'fit', label: '自适应', tip: '跟着这块区域的宽度走' },
  { value: '1440', label: '1440', tip: '按 1440 像素宽的屏幕看（常见的笔记本）' },
  { value: '1920', label: '1920', tip: '按 1920 像素宽的屏幕看（大屏、外接显示器）' },
];

const widthMode = ref<WidthMode>('fit');
const stageRef = ref<HTMLElement | null>(null);
const hostRef = ref<InstanceType<typeof CustomPageHost> | null>(null);
const stageSize = ref({ width: 0, height: 0 });
let observer: ResizeObserver | null = null;

const version = computed(() => studio.viewing.value);
const built = computed(() => version.value?.build_status === 'ok');
const errors = computed(() => version.value?.build_errors ?? []);
/** 往前找最近一个能打开的版本 */
const lastGood = computed(() => {
  const current = version.value;
  if (!current) return null;
  return (
    studio.versions.value
      .filter((item) => item.build_status === 'ok' && item.version_no < current.version_no)
      .sort((a, b) => b.version_no - a.version_no)[0] ?? null
  );
});

const targetWidth = computed(() => (widthMode.value === 'fit' ? 0 : Number(widthMode.value)));
const scale = computed(() => {
  const want = targetWidth.value;
  const have = stageSize.value.width - 32;
  if (!want || have <= 0) return 1;
  return Math.min(1, have / want);
});
const frameStyle = computed(() => {
  const want = targetWidth.value;
  if (!want) return { width: '100%', height: '100%' };
  const s = scale.value;
  const height = Math.max(200, (stageSize.value.height - 32) / s);
  return {
    width: `${want}px`,
    height: `${height}px`,
    transform: s < 1 ? `scale(${s})` : undefined,
    transformOrigin: 'top left',
  };
});
/** 缩小以后占的地方（transform 不改变布局占位，外面这层替它占） */
const holderStyle = computed(() => {
  const want = targetWidth.value;
  if (!want) return { width: '100%', height: '100%' };
  const s = scale.value;
  return { width: `${want * s}px`, height: `${Math.max(200, stageSize.value.height - 32)}px` };
});
const scaleText = computed(() => {
  if (!targetWidth.value) return '';
  return scale.value < 1 ? `按 ${Math.round(scale.value * 100)}% 缩小显示` : '原样大小';
});

const versionLine = computed(() => {
  const v = version.value;
  if (!v) return '';
  const who = authorText(v, auth.userInfo.userId);
  return [`第 ${v.version_no} 版`, who ? `${who}存的` : '', shortTime(v.created_at)].filter(Boolean).join(' · ');
});

function measure() {
  const el = stageRef.value;
  if (!el) return;
  stageSize.value = { width: el.clientWidth, height: el.clientHeight };
}

function refreshData() {
  hostRef.value?.refreshData();
}

function goFullscreen() {
  hostRef.value?.setFullscreen(true).catch(() => undefined);
}

function writeMyself() {
  studio.useStarter();
  studio.activeTab.value = 'code';
}

async function restoreViewing() {
  const v = version.value;
  if (!v) return;
  if (studio.dirty.value) {
    try {
      await ElMessageBox.confirm(
        '「代码」或「清单」里有没保存的修改。恢复以后这些修改就没有了。',
        `恢复成第 ${v.version_no} 版？`,
        { confirmButtonText: '恢复', cancelButtonText: '先不恢复', type: 'warning' },
      );
    } catch {
      return;
    }
  }
  const outcome = await studio.restore(v.id);
  if (outcome.result === 'saved') ElMessage.success(outcome.message);
  else ElMessage.error(outcome.message);
}

onMounted(() => {
  measure();
  if (stageRef.value && typeof ResizeObserver !== 'undefined') {
    observer = new ResizeObserver(measure);
    observer.observe(stageRef.value);
  }
});

onBeforeUnmount(() => {
  observer?.disconnect();
  observer = null;
});
</script>

<template>
  <div class="pgs-pane pgs-preview">
    <div class="pgs-bar">
      <div class="pgs-bar__info">
        <template v-if="version">
          <span class="pgs-preview__version">{{ versionLine }}</span>
          <span v-if="version.is_published" class="atx-status is-published">线上正在用这一版</span>
          <span v-else-if="!built" class="atx-status is-danger">没有编译通过</span>
          <span v-if="scaleText" class="atx-hint">{{ scaleText }}</span>
        </template>
        <span v-else>还没有可以预览的版本</span>
      </div>
      <div class="pgs-bar__actions">
        <div class="atx-seg" role="group" aria-label="预览宽度">
          <ElTooltip v-for="item in WIDTHS" :key="item.value" :content="item.tip" placement="bottom" :show-after="400">
            <button
              type="button"
              class="atx-seg__item atx-seg__item--sm"
              :class="{ 'is-active': widthMode === item.value }"
              :aria-pressed="widthMode === item.value"
              @click="widthMode = item.value"
            >
              {{ item.label }}
            </button>
          </ElTooltip>
        </div>
        <ElTooltip content="重新取一次数据，页面不重开" placement="bottom" :show-after="400">
          <ElButton size="small" :icon="Refresh" :disabled="!version || !built" @click="refreshData">刷新数据</ElButton>
        </ElTooltip>
        <ElButton size="small" :icon="FullScreen" :disabled="!version || !built" @click="goFullscreen">全屏</ElButton>
      </div>
    </div>

    <div v-if="version && !studio.viewingLatest.value" class="pgs-note pgs-note--amber">
      <span>
        你在看第 {{ version.version_no }} 版，不是最新的（最新是第 {{ studio.head.value?.version_no }} 版）。
      </span>
      <button type="button" class="atx-link" :disabled="studio.saving.value || studio.assistantBusy.value" @click="restoreViewing">
        恢复成这一版
      </button>
      <button type="button" class="atx-link" @click="studio.view(null)">回到最新</button>
    </div>
    <div v-else-if="studio.dirty.value && studio.hasVersion.value" class="pgs-note">
      <span>「代码」或「清单」里有没保存的修改，这里看到的还是上次保存的内容。</span>
      <button type="button" class="atx-link" @click="studio.activeTab.value = studio.codeDirty.value ? 'code' : 'manifest'">
        去保存
      </button>
    </div>

    <div ref="stageRef" class="pgs-preview__stage" :class="{ 'is-fixed': targetWidth > 0 }">
      <!-- 一版都没有 -->
      <div v-if="!version" class="pgs-empty">
        <h3 class="pgs-empty__title">这个页面还是空的</h3>
        <p v-if="!studio.hasDraft.value" class="pgs-empty__desc">
          在左边跟页面助手说说你想要什么样的页面——给谁看、看哪些数据、大概怎么排。它会先给一份方案，你点头以后才动手做。
        </p>
        <p v-else class="pgs-empty__desc">空白模板已经放进「代码」页了。保存并编译以后，这里就能看到页面。</p>
        <div class="pgs-empty__actions">
          <template v-if="!studio.hasDraft.value">
            <ElButton @click="emit('ask-assistant')">跟助手说</ElButton>
            <ElButton @click="writeMyself">自己写，从空白模板开始</ElButton>
          </template>
          <ElButton v-else @click="studio.activeTab.value = 'code'">去「代码」页</ElButton>
        </div>
      </div>

      <!-- 这一版没编译通过 -->
      <div v-else-if="!built" class="pgs-preview__broken">
        <h3 class="pgs-empty__title">第 {{ version.version_no }} 版没有编译通过，预览不了</h3>
        <p class="pgs-empty__desc">
          <template v-if="version.build_status === 'pending'">这一版还没有编译。到「代码」页点一次「保存并编译」。</template>
          <template v-else>下面是编译时发现的问题{{ studio.viewingLatest.value ? '，点一条可以跳到那一行' : '' }}。</template>
        </p>
        <ul v-if="errors.length" class="pgs-errors pgs-preview__errors">
          <li v-for="(item, index) in errors.slice(0, 30)" :key="index">
            <button
              type="button"
              class="pgs-errors__item"
              :class="{ 'is-link': studio.viewingLatest.value }"
              :disabled="!studio.viewingLatest.value"
              @click="studio.gotoLine(item)"
            >
              <span class="pgs-errors__line">{{ item.line ? `第 ${item.line} 行` : '整个文件' }}</span>
              <span>{{ item.message }}</span>
            </button>
          </li>
        </ul>
        <div class="pgs-empty__actions">
          <ElButton v-if="studio.viewingLatest.value" @click="studio.activeTab.value = 'code'">去「代码」页改</ElButton>
          <ElButton v-if="lastGood" @click="studio.view(lastGood.id)">
            看第 {{ lastGood.version_no }} 版（上一个能打开的）
          </ElButton>
        </div>
      </div>

      <!-- 能打开 -->
      <div v-else class="pgs-preview__holder" :style="holderStyle">
        <div class="pgs-preview__frame" :style="frameStyle">
          <CustomPageHost
            ref="hostRef"
            :key="`${version.id}-${studio.previewNonce.value}`"
            :system-app-id="studio.systemId()"
            :column-id="studio.columnId()"
            :node-name="studio.page.value?.name ?? ''"
            view="draft"
            :version-id="version.id"
            bare
          />
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.pgs-preview__version {
  font-weight: 500;
  color: var(--at-ink);
}

.pgs-preview__stage {
  position: relative;
  display: flex;
  flex: 1;
  flex-direction: column;
  min-height: 0;
  overflow: hidden;
  background: var(--at-canvas);

  &.is-fixed {
    align-items: center;
    padding: 16px;
    overflow: auto;
  }
}

.pgs-preview__holder {
  flex: none;
  min-height: 0;
  overflow: hidden;
}

.pgs-preview__stage:not(.is-fixed) .pgs-preview__holder {
  flex: 1;
}

.pgs-preview__stage.is-fixed .pgs-preview__holder {
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius-sm);
  box-shadow: var(--at-shadow);
}

.pgs-preview__frame {
  overflow: hidden;
}

.pgs-preview__broken {
  display: flex;
  flex-direction: column;
  gap: 8px;
  width: 100%;
  max-width: 760px;
  margin: 0 auto;
  padding: 40px 24px;
  overflow: auto;
}

.pgs-preview__errors {
  margin-top: 8px;
  padding: 6px;
  background: var(--at-surface);
  border: 1px solid var(--at-line);
  border-radius: var(--at-radius-sm);
}
</style>
