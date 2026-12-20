<script setup lang="ts">
import { onMounted, onUnmounted, ref, watch } from 'vue';
import { ArrowLeft, Refresh, User } from '@element-plus/icons-vue';
import keyboardSvg from '@/assets/svg-icon/wechat-menu-keyboard.svg?raw';

defineOptions({ name: 'WechatMenuRight' });

const MAX_LEVEL2_COUNT = 5;

interface WechatMenuNode {
  id: string;
  name: string;
  type: 'none' | 'link' | 'click';
  url: string;
  key: string;
  sort: number;
  enabled: boolean;
  children?: WechatMenuNode[];
}

const props = defineProps<{
  enabledLevel1Menus: WechatMenuNode[];
  previewActiveMenu: WechatMenuNode | null;
  selectedId: string | null;
  previewKey: number;
}>();

const emit = defineEmits<{
  refresh: [];
  setActive: [id: string];
}>();

function formatStatusTime(date = new Date()) {
  const hours = date.getHours();
  const minutes = date.getMinutes().toString().padStart(2, '0');
  return `${hours}:${minutes}`;
}

const statusTime = ref(formatStatusTime());
let statusTimeTimer: ReturnType<typeof setInterval> | undefined;

function syncStatusTime() {
  statusTime.value = formatStatusTime();
}

function startStatusTimeClock() {
  syncStatusTime();
  statusTimeTimer = setInterval(syncStatusTime, 60_000);
}

function stopStatusTimeClock() {
  if (statusTimeTimer) {
    clearInterval(statusTimeTimer);
    statusTimeTimer = undefined;
  }
}

onMounted(startStatusTimeClock);
onUnmounted(stopStatusTimeClock);

watch(() => props.previewKey, syncStatusTime);

function getSubMenus(item: WechatMenuNode) {
  if (!item.children?.length) return [];
  return item.children.filter((child) => child.enabled).slice(0, MAX_LEVEL2_COUNT);
}

function handleMenuClick(item: WechatMenuNode) {
  if (props.previewActiveMenu?.id === item.id) {
    emit('setActive', '');
    return;
  }
  emit('setActive', item.id);
}
</script>

<template>
  <aside class="wechat-menu-page__panel wechat-menu-page__panel--preview">
    <header class="wechat-menu-page__panel-head">
      <h4 class="wechat-menu-page__panel-title">微信预览</h4>
      <ElButton type="primary" link @click="emit('refresh')">
        <ElIcon class="mr-2px"><Refresh /></ElIcon>
        刷新预览
      </ElButton>
    </header>

    <div class="wechat-menu-page__panel-body">
      <div :key="previewKey" class="wechat-menu-preview">
        <div class="wechat-menu-preview__phone">
          <div class="wechat-menu-preview__status">
            <span>{{ statusTime }}</span>
            <span class="wechat-menu-preview__status-icons">
              <i />
              <i />
              <i />
            </span>
          </div>

          <div class="wechat-menu-preview__navbar">
            <ElIcon :size="16"><ArrowLeft /></ElIcon>
            <span class="wechat-menu-preview__navbar-title">微信公众平台</span>
            <ElIcon :size="16"><User /></ElIcon>
          </div>

          <div class="wechat-menu-preview__screen">
            <div v-if="!enabledLevel1Menus.length" class="wechat-menu-preview__empty">
              暂无启用菜单
            </div>
            <div v-else class="wechat-menu-preview__screen-body" />
          </div>

          <div v-if="enabledLevel1Menus.length" class="wechat-menu-preview__menu-bar">
            <span class="wechat-menu-preview__keyboard">
              <span class="wechat-menu-keyboard-icon" aria-hidden="true" v-html="keyboardSvg" />
            </span>

            <div
              v-for="item in enabledLevel1Menus"
              :key="item.id"
              class="wechat-menu-preview__item-wrap"
            >
              <ul
                v-if="previewActiveMenu?.id === item.id && getSubMenus(item).length"
                class="wechat-menu-preview__submenu"
              >
                <li
                  v-for="sub in getSubMenus(item)"
                  :key="sub.id"
                  class="wechat-menu-preview__submenu-item"
                  :class="{ 'is-highlight': selectedId === sub.id }"
                >
                  {{ sub.name }}
                </li>
              </ul>

              <button
                type="button"
                class="wechat-menu-preview__menu-btn"
                :class="{ 'is-active': previewActiveMenu?.id === item.id }"
                @click="handleMenuClick(item)"
              >
                {{ item.name }}
              </button>
            </div>
          </div>
        </div>
      </div>
    </div>
  </aside>
</template>

<style scoped lang="scss">
.wechat-menu-page__panel {
  display: flex;
  min-width: 0;
  min-height: 0;
  flex-direction: column;
  overflow: hidden;
  border: 1px solid var(--wcm-border);
  border-radius: var(--wcm-radius);
  background: var(--wcm-card);
  box-shadow: none;
}

.wechat-menu-page__panel--preview {
  width: var(--wcm-preview-col-width);
  min-width: var(--wcm-preview-col-width);
  max-width: var(--wcm-preview-col-width);
  flex-shrink: 0;
}

.wechat-menu-page__panel--tree .wechat-menu-page__panel-body,
.wechat-menu-page__panel--form .wechat-menu-page__panel-body {
  overflow-x: hidden;
  overflow-y: auto;
}

.wechat-menu-page__panel--preview .wechat-menu-page__panel-body {
  display: flex;
  min-height: 0;
  flex-direction: column;
  overflow: hidden;
}

.wechat-menu-page__panel-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  height: 44px;
  padding: 0 16px;
  border-bottom: 1px solid var(--wcm-border);
  background: var(--wcm-panel-head-bg);
}

.wechat-menu-page__panel-title {
  margin: 0;
  color: var(--wcm-text);
  font-size: 14px;
  font-weight: 500;
  line-height: 22px;
}

.wechat-menu-page__panel-body {
  min-height: 0;
  flex: 1;
  overflow: auto;
  background: var(--wcm-card);
}

.wechat-menu-page__panel-head :deep(.el-button.is-link) {
  height: auto;
  padding: 0;
  border: none;
  color: var(--wcm-accent);
  font-size: 13px;
  font-weight: 400;
  box-shadow: none;

  &.is-disabled {
    color: var(--wcm-text-placeholder);
  }
}

// ---- 预览（固定设备容器，等比例占满高度） ----
.wechat-menu-preview {
  display: flex;
  width: 100%;
  height: 100%;
  min-height: 0;
  flex: 1;
  flex-direction: column;
  align-items: center;
  justify-content: flex-start;
  padding: 12px 12px 8px;
  overflow: hidden;
  box-sizing: border-box;

  &::after {
    display: block;
    width: 100%;
    flex-shrink: 0;
    margin-top: 8px;
    color: var(--wcm-text-placeholder);
    font-size: 12px;
    line-height: 44px;
    text-align: center;
    content: '提示：预览效果仅供参考，请以实际发布为准';
  }
}

.wechat-menu-preview__phone {
  display: flex;
  width: var(--wcm-phone-width);
  min-width: var(--wcm-phone-width);
  max-width: var(--wcm-phone-width);
  height: 100%;
  max-height: 100%;
  min-height: 0;
  flex: 1;
  flex-direction: column;
  padding: 10px 8px 6px;
  border: 1px solid var(--wcm-border);
  border-radius: 16px;
  background: var(--wcm-card);
  box-shadow: none;
  overflow: hidden;
  box-sizing: border-box;

  &::after {
    display: block;
    width: 36%;
    height: 4px;
    flex-shrink: 0;
    margin: 4px auto 0;
    border-radius: 2px;
    background: #dcdfe6;
    content: '';
  }
}

.wechat-menu-preview__status {
  display: flex;
  align-items: center;
  justify-content: space-between;
  height: 20px;
  flex-shrink: 0;
  padding: 0 4px 6px;
  color: var(--wcm-text);
  font-size: 11px;
}

.wechat-menu-preview__status-icons {
  display: inline-flex;
  gap: 2px;
  align-items: center;

  i {
    display: block;
    width: 12px;
    height: 6px;
    border: 1px solid var(--wcm-text-placeholder);
    border-radius: 1px;
  }
}

.wechat-menu-preview__navbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  height: 36px;
  flex-shrink: 0;
  padding: 0 8px;
  border-bottom: 1px solid var(--wcm-border);
  background: var(--wcm-card);
  color: var(--wcm-text);
}

.wechat-menu-preview__navbar-title {
  font-size: 13px;
  font-weight: 500;
}

.wechat-menu-preview__screen {
  position: relative;
  min-height: 0;
  flex: 1;
  background: var(--wcm-card);
  overflow-x: hidden;
  overflow-y: auto;
  scrollbar-width: thin;
  scrollbar-color: transparent transparent;

  &:hover {
    scrollbar-color: rgb(0 0 0 / 20%) transparent;
  }

  &::-webkit-scrollbar {
    width: 6px;
  }

  &::-webkit-scrollbar-thumb {
    border-radius: 3px;
    background: transparent;
  }

  &:hover::-webkit-scrollbar-thumb {
    background: rgb(0 0 0 / 20%);
  }
}

.wechat-menu-preview__screen-body {
  width: 100%;
  height: 100%;
  min-height: 0;
  background: var(--wcm-card);
}

.wechat-menu-preview__menu-bar {
  position: relative;
  z-index: 2;
  display: flex;
  min-height: 44px;
  flex-shrink: 0;
  margin-top: auto;
  border-top: 1px solid var(--wcm-border);
  background: var(--wcm-card);
}

.wechat-menu-preview__keyboard {
  display: flex;
  width: 20%;
  min-width: 40px;
  max-width: 44px;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  border-right: 1px solid var(--wcm-border);

  :deep(.wechat-menu-keyboard-icon) {
    display: inline-flex;
    width: 26px;
    height: 26px;
    align-items: center;
    justify-content: center;
    border: 1px solid var(--wcm-border);
    border-radius: 50%;
    background: var(--wcm-card);

    svg {
      width: 16px;
      height: 16px;
    }
  }
}

.wechat-menu-preview__item-wrap {
  position: relative;
  display: flex;
  min-width: 0;
  flex: 1;

  & + & {
    border-left: 1px solid var(--wcm-border);
  }
}

.wechat-menu-preview__menu-btn {
  display: block;
  width: 100%;
  min-width: 0;
  height: 100%;
  padding: 0 4px;
  overflow: hidden;
  border: none;
  background: transparent;
  color: var(--wcm-text);
  font-size: 12px;
  line-height: 44px;
  text-align: center;
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: pointer;

  &:hover {
    background: #ededed;
  }

  &.is-active {
    color: var(--wcm-text);
    background: #ededed;
  }
}

.wechat-menu-preview__submenu {
  position: absolute;
  right: -1px;
  bottom: 100%;
  left: -1px;
  z-index: 3;
  margin: 0;
  padding: 0;
  list-style: none;
  border: 1px solid var(--wcm-border);
  border-bottom: none;
  border-radius: 4px 4px 0 0;
  background: var(--wcm-card);
  box-shadow: 0 -2px 8px rgb(0 0 0 / 6%);
}

.wechat-menu-preview__submenu-item {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 44px;
  padding: 8px 4px;
  border-bottom: 1px solid var(--wcm-border);
  color: var(--wcm-text);
  font-size: 12px;
  line-height: 1.35;
  text-align: center;
  word-break: break-all;
  white-space: normal;

  &:last-child {
    border-bottom: none;
  }

  &:hover {
    background: #ededed;
  }

  &.is-highlight {
    color: var(--wcm-accent);
    background: transparent;
    font-weight: 500;
  }
}

.wechat-menu-preview__empty {
  display: flex;
  align-items: center;
  justify-content: center;
  height: 100%;
  min-height: 0;
  color: var(--wcm-text-secondary);
  font-size: 13px;
}

.wechat-menu-keyboard-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 22px;
  height: 22px;
  color: #888888;

  :deep(svg) {
    display: block;
    width: 22px;
    height: 22px;
  }
}
</style>
